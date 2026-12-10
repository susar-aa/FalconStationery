<?php
class DriverDashboardController extends Controller {
    private $routeModel;

    public function __construct() {
        $url = $_GET['url'] ?? '';
        $isApi = (strpos($url, 'api_sync_') !== false);
        if (!$isApi && !isset($_SESSION['user_id'])) {
            header('Location: ' . APP_URL . '/driver/auth/login');
            exit;
        }
        $this->routeModel = $this->model('DriverRoute');
    }

    private function validate_api_token() {
        $token = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            if (preg_match('/Bearer\s(\S+)/i', $_SERVER['HTTP_AUTHORIZATION'], $matches)) {
                $token = $matches[1];
            }
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
            if (preg_match('/Bearer\s(\S+)/i', $authHeader, $matches)) {
                $token = $matches[1];
            }
        }
        
        if (empty($token)) {
            return 0;
        }

        $db = new \Core\Database();
        $db->query("SELECT id FROM users WHERE api_token = :token AND api_token_expires_at > NOW() AND status = 'Active'");
        $db->bind(':token', $token);
        $user = $db->single();
        
        return $user ? intval($user->id) : 0;
    }

    public function index() {
        $activeDelivery = $this->routeModel->getAssignedDelivery($_SESSION['user_id']);
        
        $shops = [];
        $employees = [];
        $todayCashCollected = 0.0;
        $routeCreditBills = [];

        if ($activeDelivery) {
            if ($activeDelivery->status === 'In Transit') {
                $shops = $this->routeModel->getDeliveryShops($activeDelivery->rep_route_id);
                
                // Fetch today's cash collections
                $db = new Database();
                $db->query("SELECT COALESCE(SUM(amount), 0) as cash_total 
                            FROM customer_payments 
                            WHERE rep_route_id = :rid AND payment_method = 'Cash'");
                $db->bind(':rid', $activeDelivery->rep_route_id);
                $row = $db->single();
                $todayCashCollected = $row ? floatval($row->cash_total) : 0.0;

                // Heal invoice payment statuses dynamically before fetching
                $db->query("SELECT DISTINCT customer_id FROM invoices WHERE status = 'Unpaid'");
                $custs = $db->resultSet();
                foreach ($custs as $c) {
                    $this->autoApplyPaymentsToInvoices($c->customer_id);
                }

                // Fetch all previous credit bills for the active delivery (or fall back to territory-wide)
                $selectedIds = [];
                if ($activeDelivery && !empty($activeDelivery->selected_credit_invoices)) {
                    $selectedIds = json_decode($activeDelivery->selected_credit_invoices, true);
                }

                if (!empty($selectedIds) && is_array($selectedIds)) {
                    $idList = implode(',', array_map('intval', $selectedIds));
                    $db->query("
                        SELECT i.customer_id, c.name as customer_name, MIN(i.invoice_number) as invoice_number, MIN(i.invoice_date) as invoice_date,
                            SUM(i.total_amount - COALESCE(CASE WHEN i.global_discount_type = '%' THEN (i.total_amount * i.global_discount_val / 100) ELSE i.global_discount_val END, 0) + COALESCE(i.tax_amount, 0)) as true_grand_total
                        FROM invoices i
                        JOIN customers c ON i.customer_id = c.id
                        WHERE i.id IN ($idList) AND i.status = 'Unpaid'
                        GROUP BY i.customer_id, c.name
                        ORDER BY c.name ASC
                    ");
                } else {
                    // Do not show territory-wide fallback outstanding credit bills anymore
                    // Only show checked/ticked ones. If none checked, show empty.
                    $db->query("SELECT 1 FROM invoices WHERE 1=0");
                }
                $routeCreditBills = $db->resultSet();
                foreach ($routeCreditBills as $bill) {
                    $db->query("SELECT COUNT(*) as cnt FROM customer_payments WHERE customer_id = :cid AND rep_route_id = :rid");
                    $db->bind(':cid', $bill->customer_id);
                    $db->bind(':rid', $activeDelivery->rep_route_id);
                    $row = $db->single();
                    $bill->is_completed = ($row && intval($row->cnt) > 0);
                }
            }
            $employees = $this->routeModel->getActiveEmployees();
        }

        $data = [
            'title' => 'Driver Hub',
            'content_view' => 'dashboard',
            'active_delivery' => $activeDelivery,
            'shops' => $shops,
            'employees' => $employees,
            'today_cash_collected' => $todayCashCollected,
            'route_credit_bills' => $routeCreditBills,
            'success' => $_GET['success'] ?? '',
            'error' => $_GET['error'] ?? ''
        ];
        
        $this->view('layout', $data);
    }

    public function accept() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $deliveryId = intval($_POST['delivery_id'] ?? 0);
            if ($deliveryId > 0) {
                $this->routeModel->acceptRoute($deliveryId);
                header('Location: ' . APP_URL . '/driver?success=Delivery route accepted.');
                exit;
            }
        }
        header('Location: ' . APP_URL . '/driver');
    }

    public function start_trip() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $deliveryId = intval($_POST['delivery_id'] ?? 0);
            $startMeter = floatval($_POST['start_meter'] ?? 0);
            $driverName = trim($_POST['driver_name'] ?? '');
            $partnerName = trim($_POST['partner_name'] ?? '');

            if ($deliveryId <= 0 || $startMeter <= 0 || empty($driverName)) {
                header('Location: ' . APP_URL . '/driver?error=Invalid odometer reading or driver selection.');
                exit;
            }

            if ($this->routeModel->startTrip($deliveryId, $startMeter, $driverName, $partnerName)) {
                header('Location: ' . APP_URL . '/driver?success=Trip started successfully! Drive safely.');
                exit;
            }
        }
        header('Location: ' . APP_URL . '/driver');
    }

    public function end_trip() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $deliveryId = intval($_POST['delivery_id'] ?? 0);
            $endMeter = floatval($_POST['end_meter'] ?? 0);

            if ($deliveryId <= 0 || $endMeter <= 0) {
                header('Location: ' . APP_URL . '/driver?error=Invalid ending odometer reading.');
                exit;
            }

            $delivery = $this->routeModel->getDeliveryById($deliveryId);
            if (!$delivery) {
                header('Location: ' . APP_URL . '/driver?error=Delivery route not found.');
                exit;
            }

            if ($endMeter < floatval($delivery->start_meter)) {
                header('Location: ' . APP_URL . '/driver?error=Ending odometer cannot be less than starting odometer (' . $delivery->start_meter . ').');
                exit;
            }

            $denoms = $_POST['denom'] ?? [];
            $cashDenomJson = json_encode($denoms);

            if ($this->routeModel->endTrip($deliveryId, $endMeter, $cashDenomJson)) {
                header('Location: ' . APP_URL . '/driver/trip_summary/' . $deliveryId);
                exit;
            } else {
                header('Location: ' . APP_URL . '/driver?error=Failed to end trip due to database error.');
                exit;
            }
        }
        header('Location: ' . APP_URL . '/driver');
    }

    public function trip_summary($deliveryId = null) {
        if (!$deliveryId) {
            header('Location: ' . APP_URL . '/driver');
            exit;
        }

        $delivery = $this->routeModel->getDeliveryById($deliveryId);
        if (!$delivery) {
            die("Invalid trip summary ID.");
        }

        // Fetch collections for this specific route session
        $db = new Database();
        $db->query("SELECT payment_method, COUNT(*) as tx_count, COALESCE(SUM(amount), 0) as total_collected 
                    FROM customer_payments 
                    WHERE rep_route_id = :rid
                    GROUP BY payment_method");
        $db->bind(':rid', $delivery->rep_route_id);
        $collections = $db->resultSet();

        $data = [
            'title' => 'Trip Completion Summary',
            'content_view' => 'trip_summary',
            'delivery' => $delivery,
            'collections' => $collections
        ];

        $this->view('layout', $data);
    }

    public function vehicle_stock() {
        $activeDelivery = $this->routeModel->getAssignedDelivery($_SESSION['user_id']);
        $stockItems = [];

        if ($activeDelivery) {
            $db = new Database();
            $db->query("
                SELECT 
                    MAX(ii.item_id) as item_id, 
                    MAX(ii.variation_option_id) as variation_option_id,
                    TRIM(ii.description) as item_name,
                    SUM(ii.loaded_quantity) as loaded_qty,
                    SUM(CASE WHEN i.delivery_status = 'Delivered' THEN ii.quantity ELSE 0 END) as delivered_qty,
                    (SUM(ii.loaded_quantity) - SUM(CASE WHEN i.delivery_status = 'Delivered' THEN ii.quantity ELSE 0 END)) as remaining_qty
                FROM invoice_items ii
                JOIN invoices i ON ii.invoice_id = i.id
                WHERE i.rep_route_id = :rid AND i.status != 'Voided'
                GROUP BY TRIM(ii.description)
                ORDER BY TRIM(ii.description) ASC
            ");
            $db->bind(':rid', $activeDelivery->rep_route_id);
            $stockItems = $db->resultSet();
        }

        $data = [
            'title' => 'Vehicle Stock Balance',
            'content_view' => 'vehicle_stock',
            'active_delivery' => $activeDelivery,
            'stock_items' => $stockItems
        ];
        
        $this->view('layout', $data);
    }

    // JSON API for Native Mobile App Pull Synchronization
    public function api_sync_pull() {
        ini_set('memory_limit', '512M');
        header('Content-Type: application/json');
        try {
            $userId = $this->validate_api_token();
            if ($userId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid User ID.']);
                exit;
            }
            
            $activeDelivery = $this->routeModel->getAssignedDelivery($userId);
            
            $shops = [];
            $invoices = [];
            $invoiceItems = [];
            $employees = [];
            
            $creditInvoices = [];
            if ($activeDelivery) {
                $shops = $this->routeModel->getDeliveryShops($activeDelivery->rep_route_id);
                $employees = $this->routeModel->getActiveEmployees();
                
                $billingModel = $this->model('DriverInvoice');
                foreach ($shops as $shop) {
                    $shopInvs = $billingModel->getCustomerInvoices($shop->id, $activeDelivery->rep_route_id);
                    foreach ($shopInvs as $inv) {
                        $invoices[] = $inv;
                        $items = $billingModel->getInvoiceItems($inv->id);
                        foreach ($items as $item) {
                            $invoiceItems[] = $item;
                        }
                    }
                }
            }

            // Heal invoice payment statuses dynamically before fetching
            $db = new Database();
            $db->query("SELECT DISTINCT customer_id FROM invoices WHERE status = 'Unpaid'");
            $custs = $db->resultSet();
            foreach ($custs as $c) {
                $this->autoApplyPaymentsToInvoices($c->customer_id);
            }

            // Fetch outstanding credit invoices: ONLY selected/ticked ones for the active delivery if specified
            $selectedIds = [];
            if ($activeDelivery && !empty($activeDelivery->selected_credit_invoices)) {
                $selectedIds = json_decode($activeDelivery->selected_credit_invoices, true);
            }

            if ($activeDelivery && !empty($selectedIds) && is_array($selectedIds)) {
                $idList = implode(',', array_map('intval', $selectedIds));
                $db->query("
                    SELECT i.id, i.invoice_number, i.customer_id, i.invoice_date, i.status,
                           (i.total_amount - COALESCE(CASE WHEN i.global_discount_type = '%' THEN (i.total_amount * i.global_discount_val / 100) ELSE i.global_discount_val END, 0) + COALESCE(i.tax_amount, 0)) as true_grand_total,
                           c.name as customer_name, c.address as customer_address
                    FROM invoices i
                    JOIN customers c ON i.customer_id = c.id
                    WHERE i.status = 'Unpaid' AND i.id IN ($idList)
                    ORDER BY i.invoice_date ASC
                ");
            } else {
                // Default fallback if no specific invoices were selected: return empty
                $db->query("SELECT 1 FROM invoices WHERE 1=0");
            }
            $creditInvoices = $db->resultSet();
            
            // Fetch visual catalog and categories for driver app local catalog support
            $products = [];
            $categories = [];
            try {
                require_once __DIR__ . '/../Models/RepCatalog.php';
                $catalogModel = new RepCatalog();
                $products = $catalogModel->getVisualCatalog(false);
                
                $db->query("SELECT id, name FROM item_categories ORDER BY name ASC");
                $categories = $db->resultSet() ?: [];
            } catch (Exception $e) {
                error_log("Failed to fetch products/categories in driver api_sync_pull: " . $e->getMessage());
            }

            // Debug helper: fetch ALL active deliveries (status != 'Completed') in the DB to see why none matched
            $db = new Database();
            $db->query("SELECT d.id, d.rep_route_id, d.vehicle_number, d.driver_name, d.partner_name, d.status FROM deliveries d WHERE d.status != 'Completed'");
            $allActive = $db->resultSet();
            
            $db->query("SELECT id, username, employee_id, email, role FROM users");
            $allUsers = $db->resultSet();
            
            $userDetails = $this->routeModel->getUserDetails($userId);
            
            echo json_encode([
                'success' => true,
                'assigned_delivery' => $activeDelivery ?: null,
                'shops' => $shops,
                'invoices' => $invoices,
                'invoice_items' => $invoiceItems,
                'employees' => $employees,
                'credit_invoices' => $creditInvoices,
                'products' => $products,
                'categories' => $categories,
                'debug' => [
                    'user_id' => $userId,
                    'user_details' => $userDetails,
                    'search_full_name' => $userDetails ? ($userDetails->full_name ?: $userDetails->username) : null,
                    'search_username' => $userDetails ? $userDetails->username : null,
                    'all_active_deliveries_in_db' => $allActive,
                    'all_users_in_db' => $allUsers
                ]
            ], JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        } catch (Throwable $e) {
            $correlationId = 'ERR-DRVPULL-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)) . '-' . time();
            $errMessage = "[Correlation ID: {$correlationId}] Internal server error during driver pull sync: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine();
            error_log($errMessage . "\n" . $e->getTraceAsString());
            
            $logFile = dirname(dirname(__DIR__)) . '/app_errors.log';
            $logContent = "[" . date('Y-m-d H:i:s') . "] " . $errMessage . "\n" . $e->getTraceAsString() . "\n\n";
            @file_put_contents($logFile, $logContent, FILE_APPEND);

            http_response_code(500);
            echo json_encode([
                'success' => false,
                'status' => 'error',
                'correlation_id' => $correlationId,
                'message' => 'Internal server error during driver sync pull. (Correlation ID: ' . $correlationId . ')'
            ]);
            exit;
        }
    }

    // JSON API for Native Mobile App Push Synchronization
    public function api_sync_push() {
        header('Content-Type: application/json');
        
        $logPath = dirname(dirname(__DIR__)) . '/sync_debug.log';
        
        $rawInput = file_get_contents('php://input');
        file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] PUSH SYNC REQUEST:\nRAW: " . $rawInput . "\n\n", FILE_APPEND);
        
        $postData = json_decode($rawInput, true) ?: [];
        file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] DECODED PAYLOAD:\n" . print_r($postData, true) . "\n\n", FILE_APPEND);
        
        $userId = $this->validate_api_token();
        $routeId = intval($postData['route_id'] ?? 0);
        
        if ($userId <= 0 || $routeId <= 0) {
            file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] VALIDATION FAILED: userId=$userId, routeId=$routeId\n\n", FILE_APPEND);
            echo json_encode(['success' => false, 'message' => 'Missing route or user parameters.']);
            exit;
        }
        
        try {
            $billingModel = $this->model('DriverInvoice');
            $db = $billingModel->db;
            $db->beginTransaction();
            file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Successfully loaded DriverInvoice model\n\n", FILE_APPEND);
            
            // 1. Process trip odometer & status updates
            if (isset($postData['trip_details'])) {
                file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Processing trip details...\n", FILE_APPEND);
                $td = $postData['trip_details'];
                $status = $td['status'] ?? '';
                $deliveryId = intval($td['id'] ?? 0);
                
                if ($deliveryId > 0) {
                    if ($status === 'Accepted') {
                        $this->routeModel->acceptRoute($deliveryId);
                        $this->logActivity('Accept Route', 'Delivery Route', "Driver accepted Delivery Route ID {$deliveryId} via Driver Mobile App Sync.", $deliveryId, null, $td);
                    } elseif ($status === 'In Transit') {
                        $startMeter = floatval($td['start_meter'] ?? 0);
                        $driverName = $td['driver_name'] ?? '';
                        $partnerName = $td['partner_name'] ?? '';
                        $this->routeModel->startTrip($deliveryId, $startMeter, $driverName, $partnerName);
                        $this->logActivity('Start Trip', 'Delivery Route', "Driver started trip for Delivery Route ID {$deliveryId} with Odometer {$startMeter} via Driver Mobile App Sync.", $deliveryId, null, $td);
                    } elseif ($status === 'Completed') {
                        $startMeter = floatval($td['start_meter'] ?? 0);
                        $driverName = $td['driver_name'] ?? '';
                        $partnerName = $td['partner_name'] ?? '';
                        $this->routeModel->startTrip($deliveryId, $startMeter, $driverName, $partnerName);
                        
                        $endMeter = floatval($td['end_meter'] ?? 0);
                        $cashDenoms = isset($td['cash_denominations']) ? json_encode($td['cash_denominations']) : null;
                        $this->routeModel->endTrip($deliveryId, $endMeter, $cashDenoms);
                        $this->logActivity('End Trip', 'Delivery Route', "Driver completed trip for Delivery Route ID {$deliveryId} with Ending Odometer {$endMeter} via Driver Mobile App Sync.", $deliveryId, null, $td);
                    }
                }
            }
            
            // 2. Process invoice item quantity modifications
            if (isset($postData['deliveries']) && is_array($postData['deliveries'])) {
                file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Processing " . count($postData['deliveries']) . " deliveries...\n", FILE_APPEND);
                foreach ($postData['deliveries'] as $del) {
                    $invoiceId = intval($del['invoice_id'] ?? 0);
                    $status = $del['delivery_status'] ?? 'Delivered';
                    if ($invoiceId <= 0) continue;

                    // Idempotency / Immutability Guard: Skip if invoice is already Paid, Voided, Cancelled, or already Delivered
                    $existingInv = $billingModel->getInvoiceDetails($invoiceId);
                    if (!$existingInv) continue;
                    if (in_array($existingInv->status ?? '', ['Paid', 'Voided', 'Cancelled'], true) || in_array($existingInv->delivery_status ?? '', ['Delivered', 'Cancelled'], true)) {
                        file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Skipping delivery update for Invoice ID {$invoiceId} (already {$existingInv->status} / {$existingInv->delivery_status})\n", FILE_APPEND);
                        continue;
                    }
                    
                    $oldValues = null;
                    try {
                        $oldValues = [
                            'invoice' => $existingInv,
                            'items' => $billingModel->getInvoiceItems($invoiceId)
                        ];
                    } catch (Exception $e) {}

                    // Update overall invoice delivery status
                    $billingModel->updateInvoiceDeliveryStatus($invoiceId, $status);
                    
                    if (isset($del['items']) && is_array($del['items']) && $status !== 'Cancelled') {
                        foreach ($del['items'] as $item) {
                            $itemId = intval($item['server_item_id'] ?? 0);
                            $qty = floatval($item['delivered_qty'] ?? 0);
                            if ($itemId > 0) {
                                if ($qty <= 0) {
                                    $billingModel->deleteInvoiceItem($itemId);
                                } else {
                                    $billingModel->updateInvoiceItemQty($itemId, $qty);
                                }
                            }
                        }
                    }

                    $newValues = null;
                    try {
                        $newValues = [
                            'invoice' => $billingModel->getInvoiceDetails($invoiceId),
                            'items' => $billingModel->getInvoiceItems($invoiceId)
                        ];
                    } catch (Exception $e) {}

                    $this->logActivity('Edit Invoice', 'Billing', "Delivery status set to '{$status}' for Invoice ID {$invoiceId} via Driver Mobile App Sync.", $invoiceId, $oldValues, $newValues);
                }
            }
            
            // 3. Process payment collections
            if (isset($postData['payments']) && is_array($postData['payments'])) {
                file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Processing " . count($postData['payments']) . " payments...\n", FILE_APPEND);
                foreach ($postData['payments'] as $idx => $pmt) {
                    file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Payment #$idx: " . print_r($pmt, true) . "\n", FILE_APPEND);
                    
                    $customerId = intval($pmt['customer_id'] ?? 0);
                    $method = $pmt['payment_method'] ?? 'Cash';
                    $amount = floatval($pmt['amount'] ?? 0);
                    
                    if ($customerId > 0 && $amount > 0) {
                        // Idempotency Guard: Prevent duplicate payment creation on mobile network retries
                        $db->query("SELECT id FROM pending_collections WHERE customer_id = :cid AND route_id = :rid AND payment_method = :pm AND ABS(amount - :amt) < 0.01 AND DATE(created_at) = CURDATE() LIMIT 1");
                        $db->bind(':cid', $customerId);
                        $db->bind(':rid', $routeId);
                        $db->bind(':pm', $method);
                        $db->bind(':amt', $amount);
                        if ($db->single()) {
                            file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Idempotency Guard: Skipping duplicate driver payment for customer={$customerId}, route={$routeId}, method={$method}, amount={$amount}\n", FILE_APPEND);
                            continue;
                        }

                        $collections = [
                            'cash' => $method === 'Cash' ? $amount : 0,
                            'bank' => ($method === 'Bank' || $method === 'Bank Transfer') ? $amount : 0,
                            'cheque' => $method === 'Cheque' ? $amount : 0,
                            'cheque_bank' => $pmt['bank_name'] ?? '',
                            'cheque_number' => $pmt['cheque_number'] ?? '',
                            'cheque_date' => $pmt['cheque_date'] ?? ''
                        ];
                        
                        file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Calling checkoutShop: cust=$customerId, route=$routeId, user=$userId, collections=" . print_r($collections, true) . "\n", FILE_APPEND);
                        $billingModel->checkoutShop($customerId, $routeId, $userId, $collections, $db);
                        $this->autoApplyPaymentsToInvoices($customerId, $db);
                        $this->logActivity('Collection Received', 'Billing', "Collected Rs. " . number_format($amount, 2) . " via {$method} from Customer ID {$customerId} (Route ID: {$routeId}) via Driver Mobile App Sync.", null, null, $pmt);
                        file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] checkoutShop succeeded and invoice payment statuses healed\n", FILE_APPEND);
                    } else {
                        file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] Skipping payment: customerId=$customerId, amount=$amount\n", FILE_APPEND);
                    }
                }
            }
            
            $db->commit();
            file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] PUSH SYNC COMPLETED SUCCESSFULLY\n\n", FILE_APPEND);
            echo json_encode(['success' => true, 'message' => 'Offline driver changes synchronized successfully!']);
            exit;
        } catch (Exception $e) {
            if (isset($db) && $db->inTransaction()) {
                $db->rollBack();
            }
            file_put_contents($logPath, "[" . date('Y-m-d H:i:s') . "] FATAL ERROR DURING PUSH: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\n", FILE_APPEND);
            echo json_encode(['success' => false, 'message' => 'Server sync processing error: ' . $e->getMessage()]);
            exit;
        }
    }

    // Helper to safely sync invoice statuses based on actual payment allocations (never blindly overwrite)
    private function autoApplyPaymentsToInvoices($customerId, $db = null) {
        $dbToUse = $db ?: new Database();

        $dbToUse->query("
            SELECT i.id,
                   (i.total_amount - COALESCE(CASE WHEN i.global_discount_type = '%' THEN (i.total_amount * i.global_discount_val / 100) ELSE i.global_discount_val END, 0) + COALESCE(i.tax_amount, 0)) as true_grand_total,
                   i.status,
                   i.delivery_status,
                   COALESCE((SELECT SUM(cpa.amount) FROM customer_payment_allocations cpa WHERE cpa.invoice_id = i.id AND cpa.is_reversed = 0), 0) as allocated_paid
            FROM invoices i
            WHERE i.customer_id = :cid AND i.status NOT IN ('Voided', 'Cancelled')
            ORDER BY i.invoice_date ASC, i.id ASC
        ");
        $dbToUse->bind(':cid', $customerId);
        $invoices = $dbToUse->resultSet() ?: [];

        foreach ($invoices as $inv) {
            if ($inv->delivery_status === 'Cancelled' || $inv->delivery_status === 'Postponed') {
                $newStatus = 'Unpaid';
            } else {
                $grandTotal = floatval($inv->true_grand_total);
                $allocated = floatval($inv->allocated_paid);
                if ($grandTotal > 0 && $allocated >= $grandTotal - 0.01) {
                    $newStatus = 'Paid';
                } elseif ($allocated > 0.01) {
                    $newStatus = 'Partially Paid';
                } else {
                    $newStatus = 'Unpaid';
                }
            }
            if ($inv->status !== $newStatus) {
                $dbToUse->query("UPDATE invoices SET status = :status WHERE id = :id");
                $dbToUse->bind(':status', $newStatus);
                $dbToUse->bind(':id', $inv->id);
                $dbToUse->execute();
            }
        }
    }
}
