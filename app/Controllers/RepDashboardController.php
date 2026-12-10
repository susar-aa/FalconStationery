<?php
class RepDashboardController extends Controller {
    private $userModel;
    private $itemModel;
    private $customerModel;
    private $trackingModel;
    private $discountModel;
    private $invoiceModel;
    private $db;

    public function __construct() {
        $this->userModel = $this->model('User');
        $this->itemModel = $this->model('Item');
        $this->customerModel = $this->model('Customer');
        $this->trackingModel = $this->model('RepTracking');
        $this->discountModel = $this->model('DiscountRule');
        $this->invoiceModel = $this->model('Invoice');
        $this->db = new Database();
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

        $this->db->query("SELECT id FROM users WHERE api_token = :token AND api_token_expires_at > NOW() AND status = 'Active'");
        $this->db->bind(':token', $token);
        $user = $this->db->single();
        
        return $user ? intval($user->id) : 0;
    }


    public function index() {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => false,
            'message' => 'API endpoint not found on server. Please ensure RepDashboardController.php and RepPerformance.php are updated on your live server.'
        ]);
        exit;
    }

    public function api_login() {
        header('Content-Type: application/json');
        
        $json = file_get_contents('php://input');
        $data = json_decode($json, true);
        
        if (!$data || !isset($data['username']) || !isset($data['password'])) {
            echo json_encode(['success' => false, 'message' => 'Missing username or password.']);
            exit;
        }
        
        $username = trim($data['username']);
        $password = trim($data['password']);
        
        $user = $this->userModel->login($username, $password);
        if ($user) {
            // Check if user has representative role (either directly in users.role or via user_roles table)
            $isRep = (strtolower($user->role) === 'rep' || strpos(strtolower($user->role), 'rep') !== false);
            if (!$isRep) {
                $userRoles = $this->userModel->getUserRoles($user->id);
                foreach ($userRoles as $r) {
                    if (strpos(strtolower($r->name), 'rep') !== false) {
                        $isRep = true;
                        break;
                    }
                }
            }
            
            if (!$isRep) {
                echo json_encode(['success' => false, 'message' => 'Access denied: not a representative account.']);
                exit;
            }
            
            // Get employee first and last name if possible
            $this->db->query("SELECT first_name, last_name FROM employees WHERE id = :id");
            $this->db->bind(':id', $user->employee_id);
            $emp = $this->db->single();
            
            $firstName = $emp ? $emp->first_name : $user->username;
            $lastName = $emp ? $emp->last_name : '';
            
            // Generate secure API token
            $apiToken = bin2hex(random_bytes(32));
            $expiresAt = date('Y-m-d H:i:s', strtotime('+30 days'));
            
            $this->db->query("UPDATE users SET api_token = :token, api_token_expires_at = :expires WHERE id = :id");
            $this->db->bind(':token', $apiToken);
            $this->db->bind(':expires', $expiresAt);
            $this->db->bind(':id', $user->id);
            $this->db->execute();
            
            echo json_encode([
                'success' => true,
                'token' => $apiToken,
                'user' => [
                    'id' => intval($user->id),
                    'employee_id' => intval($user->employee_id),
                    'first_name' => $firstName,
                    'last_name' => $lastName
                ]
            ]);
            exit;
        } else {
            echo json_encode(['success' => false, 'message' => 'Invalid username or password.']);
            exit;
        }
    }

    public function update_fcm_token() {
        header('Content-Type: application/json');
        $userId = $this->validate_api_token();
        
        if ($userId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
            return;
        }
        
        $input = json_decode(file_get_contents('php://input'), true);
        if (!isset($input['fcm_token'])) {
            echo json_encode(['status' => 'error', 'message' => 'Missing FCM token']);
            return;
        }
        
        $token = $input['fcm_token'];
        
        // Add column if it doesn't exist
        try {
            $this->db->query("SHOW COLUMNS FROM users LIKE 'fcm_token'");
            if (empty($this->db->resultSet())) {
                $this->db->query("ALTER TABLE users ADD COLUMN fcm_token VARCHAR(255) NULL");
                $this->db->execute();
            }
        } catch (\Exception $e) {
            // Ignore if error occurs checking/adding column
        }
        
        $this->db->query("UPDATE users SET fcm_token = :token WHERE id = :id");
        $this->db->bind(':token', $token);
        $this->db->bind(':id', $userId);
        
        if ($this->db->execute()) {
            echo json_encode(['status' => 'success', 'message' => 'Token updated successfully']);
        } else {
            echo json_encode(['status' => 'error', 'message' => 'Failed to update token']);
        }
    }

    

    public function sync_pull() {
        ini_set('memory_limit', '512M');
        header('Content-Type: application/json');
        
        date_default_timezone_set('UTC');
        
        try {
            $this->db->query("SET time_zone = '+00:00'");
            $this->db->execute();
            
            $userId = 0;
            if (isset($_SERVER['HTTP_X_USER_ID'])) {
                $userId = intval($_SERVER['HTTP_X_USER_ID']);
            } elseif (function_exists('getallheaders')) {
                $headers = getallheaders();
                if (isset($headers['X-User-ID'])) {
                    $userId = intval($headers['X-User-ID']);
                } elseif (isset($headers['x-user-id'])) {
                    $userId = intval($headers['x-user-id']);
                }
            }
            if ($userId <= 0 && isset($_GET['user_id'])) {
                $userId = intval($_GET['user_id']);
            }

            if ($userId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid user ID.']);
                exit;
            }

            // Validate that user exists and is active
            $this->db->query("SELECT id, status FROM users WHERE id = :id");
            $this->db->bind(':id', $userId);
            $userRow = $this->db->single();
            if (!$userRow) {
                echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'Unauthorized: User ID does not exist on server.']);
                exit;
            }
            if (isset($userRow->status) && strtolower($userRow->status) !== 'active') {
                echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'Unauthorized: User account is blocked/inactive.']);
                exit;
            }

            $lastSync = '';
            if (isset($_GET['lastSync'])) {
                $lastSync = trim($_GET['lastSync']);
            } elseif (isset($_GET['last_sync'])) {
                $lastSync = trim($_GET['last_sync']);
            } elseif (isset($_GET['last_sync_timestamp'])) {
                $lastSync = trim($_GET['last_sync_timestamp']);
            }

            static $columnsCache = [];
            $columnExists = function($table, $column) use (&$columnsCache) {
                $table = strtolower($table);
                $column = strtolower($column);
                if (!isset($columnsCache[$table])) {
                    try {
                        $this->db->query("SHOW COLUMNS FROM `$table`");
                        $cols = $this->db->resultSet() ?: [];
                        $columnsCache[$table] = [];
                        foreach ($cols as $col) {
                            $field = is_object($col) ? ($col->Field ?? $col->field ?? '') : ($col['Field'] ?? $col['field'] ?? '');
                            if ($field) {
                                $columnsCache[$table][strtolower($field)] = true;
                            }
                        }
                    } catch (Exception $e) {
                        $columnsCache[$table] = [];
                    }
                }
                return isset($columnsCache[$table][$column]);
            };

            $getDeltaFilter = function($table, $lastSync, $hasWhere = false, $alias = null) use ($columnExists) {
                if (empty($lastSync)) {
                    return '';
                }
                $col = null;
                if ($columnExists($table, 'updated_at')) {
                    $col = 'updated_at';
                } elseif ($columnExists($table, 'created_at')) {
                    $col = 'created_at';
                }
                if ($col) {
                    $target = $alias ? $alias : $table;
                    return ($hasWhere ? " AND " : " WHERE ") . "`$target`.`$col` > :last_sync";
                }
                return '';
            };
            
            // 1. Get products (items)
            $items = $this->itemModel->getItemsDelta($lastSync);
            $productsJson = [];
            
            // Bulk-load variation details to avoid N+1 query overhead
            $itemIds = array_map(function($item) { return intval($item->id); }, $items);
            $variationsMap = [];
            
            // Bulk-load active soft reservations for calculation of Available to Sell (ATS)
            $resMap = [];
            try {
                $this->db->query("SELECT item_id, variation_option_id, SUM(reserved_qty) AS total_res FROM stock_reservations WHERE status = 'active' GROUP BY item_id, variation_option_id");
                $resRows = $this->db->resultSet() ?: [];
                foreach ($resRows as $rr) {
                    $key = intval($rr->item_id) . '_' . intval($rr->variation_option_id ?? 0);
                    $resMap[$key] = floatval($rr->total_res ?? 0);
                }
            } catch (Exception $e) {
                $resMap = [];
            }

            if (!empty($itemIds)) {
                $idsPlaceholder = implode(',', $itemIds);
                $this->db->query("
                    SELECT ivo.id, ivo.item_id, ivo.sku, ivo.price, ivo.wholesale_price, ivo.cost, ivo.quantity_on_hand, ivo.image_path, vv.value_name AS attribute
                    FROM item_variation_options ivo
                    LEFT JOIN variation_values vv ON ivo.variation_value_id = vv.id
                    WHERE ivo.item_id IN ($idsPlaceholder)
                ");
                $dbVars = $this->db->resultSet() ?: [];
                foreach ($dbVars as $v) {
                    $itemId = intval($v->item_id);
                    $varId = intval($v->id);
                    if (!isset($variationsMap[$itemId])) {
                        $variationsMap[$itemId] = [];
                    }
                    $resKey = $itemId . '_' . $varId;
                    $reservedQty = $resMap[$resKey] ?? 0;
                    $physicalQty = intval($v->quantity_on_hand);
                    $atsQty = max(0, $physicalQty - intval($reservedQty));

                    $variationsMap[$itemId][] = [
                        'id' => $varId,
                        'sku' => $v->sku,
                        'price' => floatval($v->price),
                        'wholesale_price' => floatval($v->wholesale_price ?? 0),
                        'cost' => floatval($v->cost),
                        'qty' => $atsQty,
                        'quantity_on_hand' => $atsQty,
                        'physical_stock' => $physicalQty,
                        'attribute' => $v->attribute ?? '',
                        'image_path' => $v->image_path ?? ''
                    ];
                }
            }

            foreach ($items as $item) {
                $wholesalePrice = floatval($item->wholesale_price ?? 0);
                if ($wholesalePrice <= 0) {
                    $wholesalePrice = floatval($item->selling_price ?? 0);
                }
                
                $itemId = intval($item->id);
                $varsArray = $variationsMap[$itemId] ?? [];
                $variationsJsonStr = !empty($varsArray) ? json_encode($varsArray) : '[]';

                $itemResKey = $itemId . '_0';
                $itemReserved = $resMap[$itemResKey] ?? 0;
                $itemPhysical = intval($item->qty ?? $item->quantity_on_hand ?? 0);
                $itemAtsQty = max(0, $itemPhysical - intval($itemReserved));

                $productsJson[] = [
                    'id' => $itemId,
                    'name' => $item->name,
                    'category_name' => $item->category_name ?? 'General',
                    'selling_price' => floatval($item->selling_price ?? 0),
                    'wholesale_price' => $wholesalePrice,
                    'cost_price' => floatval($item->cost_price ?? 0),
                    'qty' => $itemAtsQty,
                    'physical_stock' => $itemPhysical,
                    'quantity_reserved' => intval($itemReserved),
                    'image_path' => $this->sanitizeImagePath($item->image_path ?? ''),
                    'sku' => $item->item_code ?? $item->sku ?? '',
                    'sample_code' => $item->sample_code ?? '',
                    'variations_json' => $variationsJsonStr,
                    'brand' => $item->brand ?? '',
                    'description' => $item->description ?? '',
                    'status' => $item->status ?? 'active'
                ];
            }
            
            // 2. Get categories
            $deltaCat = $getDeltaFilter('item_categories', $lastSync, false);
            $this->db->query("SELECT id, name, status FROM item_categories $deltaCat ORDER BY name ASC");
            if (!empty($deltaCat)) {
                $this->db->bind(':last_sync', $lastSync);
            }
            $cats = $this->db->resultSet() ?: [];
            $categoriesJson = [];
            foreach ($cats as $cat) {
                $categoriesJson[] = [
                    'id' => intval($cat->id),
                    'name' => $cat->name,
                    'status' => $cat->status ?? 'active'
                ];
            }
            
            // 3. Get customers
            $balances = [];
            try {
                $this->db->query("
                    SELECT customer_id, SUM(bal) as balance
                    FROM (
                        SELECT customer_id, SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as bal
                        FROM invoices 
                        WHERE status != 'Voided'
                        GROUP BY customer_id
                        
                        UNION ALL
                        
                        SELECT customer_id, -SUM(amount) as bal
                        FROM customer_payments 
                        WHERE status = 'Active'
                        GROUP BY customer_id
                        
                        UNION ALL
                        
                        SELECT customer_id, -SUM(total_amount) as bal
                        FROM credit_notes
                        GROUP BY customer_id
                    ) t
                    GROUP BY customer_id
                ");
                $balRows = $this->db->resultSet() ?: [];
                foreach ($balRows as $r) {
                    $balances[intval($r->customer_id)] = floatval($r->balance);
                }
            } catch (Exception $ex) {
                // Fallback silently if table / column issues occur during migrations
            }

            $deltaCust = $getDeltaFilter('customers', $lastSync, true, 'c');
            
            // 4. Get server routes (territories)
            $routesJson = null;
            $hasRouteChanges = true;
            if (!empty($lastSync)) {
                $this->db->query("SELECT COUNT(*) as cnt FROM mca_areas WHERE updated_at > :last_sync OR created_at > :last_sync");
                $this->db->bind(':last_sync', $lastSync);
                $cnt = intval($this->db->single()->cnt ?? 0);
                if ($cnt === 0) {
                    $hasRouteChanges = false;
                }
            }
            if ($hasRouteChanges) {
                $this->db->query("SELECT mca.id, mca.name, mca.main_area_id, mca.status, ma.name as main_area_name 
                                  FROM mca_areas mca 
                                  LEFT JOIN main_areas ma ON mca.main_area_id = ma.id 
                                  ORDER BY mca.name ASC");
                $routes = $this->db->resultSet() ?: [];
                $routesJson = [];
                foreach ($routes as $r) {
                    $routesJson[] = [
                        'id' => intval($r->id),
                        'name' => $r->name,
                        'main_area_id' => intval($r->main_area_id ?? 0),
                        'main_area_name' => $r->main_area_name ?? '',
                        'status' => $r->status ?? 'active'
                    ];
                }
            }
            
            // 5. Get representatives (Only active ones)
            $repsJson = null;
            $hasRepChanges = true;
            if (!empty($lastSync)) {
                $repChangesCount = 0;
                // Check users table
                $this->db->query("SELECT COUNT(*) as cnt FROM users WHERE role = 'rep' AND (updated_at > :last_sync OR created_at > :last_sync)");
                $this->db->bind(':last_sync', $lastSync);
                $repChangesCount += intval($this->db->single()->cnt ?? 0);

                // Check employees table
                $this->db->query("SELECT COUNT(*) as cnt FROM employees WHERE created_at > :last_sync");
                $this->db->bind(':last_sync', $lastSync);
                $repChangesCount += intval($this->db->single()->cnt ?? 0);

                if ($repChangesCount === 0) {
                    $hasRepChanges = false;
                }
            }
            if ($hasRepChanges) {
                $this->db->query("SELECT DISTINCT u.id, u.username, u.employee_id, e.first_name, e.last_name 
                            FROM users u 
                            INNER JOIN employees e ON u.employee_id = e.id OR (e.email IS NOT NULL AND e.email != '' AND LOWER(u.email) = LOWER(e.email))
                            WHERE (e.job_title = 'Rep' OR u.role = 'rep') AND e.status = 'Active' AND (u.status IS NULL OR u.status = 'Active')");
                $reps = $this->db->resultSet() ?: [];
                $repsJson = [];
                foreach ($reps as $rep) {
                    $repsJson[] = [
                        'id' => intval($rep->id),
                        'username' => $rep->username,
                        'employee_id' => intval($rep->employee_id),
                        'first_name' => $rep->first_name ?? $rep->username,
                        'last_name' => $rep->last_name ?? ''
                    ];
                }
            }
            
            // 6. Get payment terms
            $termsJson = null;
            $hasTermChanges = true;
            if (!empty($lastSync)) {
                $this->db->query("SELECT COUNT(*) as cnt FROM payment_terms WHERE created_at > :last_sync");
                $this->db->bind(':last_sync', $lastSync);
                $cnt = intval($this->db->single()->cnt ?? 0);
                if ($cnt === 0) {
                    $hasTermChanges = false;
                }
            }
            if ($hasTermChanges) {
                $this->db->query("SELECT id, name, days_due FROM payment_terms ORDER BY days_due ASC");
                $terms = $this->db->resultSet() ?: [];
                $termsJson = [];
                foreach ($terms as $t) {
                    $termsJson[] = [
                        'id' => intval($t->id),
                        'name' => $t->name,
                        'days_due' => intval($t->days_due)
                    ];
                }
            }
            
            // 7. Get outstanding credit invoices for the customers
            $creditInvsJson = null;
            $hasInvoiceChanges = true;
            if (!empty($lastSync)) {
                $this->db->query("SELECT COUNT(*) as cnt FROM invoices WHERE updated_at > :last_sync OR created_at > :last_sync");
                $this->db->bind(':last_sync', $lastSync);
                $cnt = intval($this->db->single()->cnt ?? 0);
                if ($cnt === 0) {
                    $hasInvoiceChanges = false;
                }
            }
            if ($hasInvoiceChanges) {
                $this->db->query("SELECT i.id, i.invoice_number, i.customer_id, i.invoice_date, 
                                   (i.total_amount - COALESCE(CASE WHEN i.global_discount_type = '%' THEN (i.total_amount * i.global_discount_val / 100) ELSE i.global_discount_val END, 0) + COALESCE(i.tax_amount, 0)) as true_grand_total,
                                   c.name as customer_name, c.address as customer_address
                            FROM invoices i
                            JOIN customers c ON i.customer_id = c.id
                            WHERE (i.status = 'Unpaid' OR i.status = 'Partially Paid')
                            ORDER BY i.invoice_date ASC");
                $creditInvs = $this->db->resultSet() ?: [];
                $creditInvsJson = [];
                foreach ($creditInvs as $ci) {
                    $creditInvsJson[] = [
                        'id' => intval($ci->id),
                        'invoice_number' => $ci->invoice_number,
                        'customer_id' => intval($ci->customer_id),
                        'invoice_date' => $ci->invoice_date,
                        'true_grand_total' => floatval($ci->true_grand_total),
                        'customer_name' => $ci->customer_name,
                        'customer_address' => $ci->customer_address
                    ];
                }
            }
        
        // 8. Get ongoing active route for this rep
        $this->db->query("SELECT * FROM rep_daily_routes WHERE user_id = :uid AND status = 'Active' ORDER BY id DESC LIMIT 1");
        $this->db->bind(':uid', $userId);
        $activeRoute = $this->db->single();
        $activeRouteJson = null;
        $activeRouteInvsJson = [];
        $activeRouteItemsJson = [];
        
        if ($activeRoute) {
            $activeRouteJson = [
                'id' => intval($activeRoute->id),
                'route_name' => $activeRoute->route_name,
                'start_meter' => floatval($activeRoute->start_meter),
                'start_time' => $activeRoute->start_time,
                'start_lat' => floatval($activeRoute->start_lat),
                'start_lng' => floatval($activeRoute->start_lng),
                'status' => $activeRoute->status
            ];
            
            // Invoices on this route
            $this->db->query("SELECT * FROM invoices WHERE rep_route_id = :rid AND status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')");
            $this->db->bind(':rid', $activeRoute->id);
            $invs = $this->db->resultSet() ?: [];
            foreach ($invs as $inv) {
                $activeRouteInvsJson[] = [
                    'id' => intval($inv->id),
                    'invoice_number' => $inv->invoice_number,
                    'customer_id' => intval($inv->customer_id),
                    'invoice_date' => $inv->invoice_date,
                    'due_date' => $inv->due_date,
                    'payment_term_id' => $inv->payment_term_id ? intval($inv->payment_term_id) : 0,
                    'total_amount' => floatval($inv->total_amount),
                    'global_discount_val' => floatval($inv->global_discount_val),
                    'tax_amount' => floatval($inv->tax_amount),
                    'global_discount_type' => $inv->global_discount_type
                ];
                
                // Invoice items
                $this->db->query("SELECT * FROM invoice_items WHERE invoice_id = :iid");
                $this->db->bind(':iid', $inv->id);
                $items = $this->db->resultSet() ?: [];
                foreach ($items as $item) {
                    $activeRouteItemsJson[] = [
                        'invoice_id' => intval($item->invoice_id),
                        'item_id' => intval($item->item_id),
                        'variation_option_id' => intval($item->variation_option_id ?? 0),
                        'description' => $item->description,
                        'quantity' => intval($item->quantity),
                        'unit_price' => floatval($item->unit_price),
                        'discount_value' => floatval($item->discount_value),
                        'discount_type' => $item->discount_type ?? 'Rs',
                        'total' => floatval($item->total)
                    ];
                }
            }
        }
        
        // 9. Fetch active discount rules and tiers
        $activeRules = $this->discountModel->getActiveRules();
        $discountRulesJson = [];
        foreach ($activeRules as $rule) {
            $tiersJson = [];
            foreach ($rule->tiers as $t) {
                $tiersJson[] = [
                    'id' => intval($t->id),
                    'rule_id' => intval($t->rule_id),
                    'min_threshold' => floatval($t->min_threshold),
                    'max_threshold' => $t->max_threshold !== null ? floatval($t->max_threshold) : null,
                    'reward_val' => floatval($t->reward_val)
                ];
            }
            $discountRulesJson[] = [
                'id' => intval($rule->id),
                'name' => $rule->name,
                'rule_type' => $rule->rule_type,
                'target_item_id' => $rule->target_item_id !== null ? intval($rule->target_item_id) : null,
                'status' => $rule->status,
                'tiers' => $tiersJson
            ];
        }

            // Calculate total customer count for progress tracking
            $this->db->query("
                SELECT COUNT(*) as cnt
                FROM customers c 
                WHERE 1=1 $deltaCust
            ");
            if (!empty($deltaCust)) {
                $this->db->bind(':last_sync', $lastSync);
            }
            $totalCustomers = intval($this->db->single()->cnt ?? 0);

            // Fetch all active/existing product IDs
            $this->db->query("SELECT id FROM items");
            $allServerItems = $this->db->resultSet() ?: [];
            $activeProductIds = array_map(function($item) {
                return intval($item->id);
            }, $allServerItems);

            // Fetch all active/existing customer IDs
            $this->db->query("SELECT id FROM customers");
            $allServerCustomers = $this->db->resultSet() ?: [];
            $activeCustomerIds = array_map(function($c) {
                return intval($c->id);
            }, $allServerCustomers);

            $responsePayload = [
                'success' => true,
                'total_customers' => $totalCustomers,
                'products' => $productsJson,
                'categories' => $categoriesJson,
                'active_product_ids' => $activeProductIds,
                'active_customer_ids' => $activeCustomerIds
            ];
            if ($routesJson !== null) {
                $responsePayload['routes'] = $routesJson;
            }
            if ($repsJson !== null) {
                $responsePayload['reps'] = $repsJson;
            }
            if ($termsJson !== null) {
                $responsePayload['payment_terms'] = $termsJson;
            }
            if ($creditInvsJson !== null) {
                $responsePayload['credit_invoices'] = $creditInvsJson;
            }

            // Stream response to dramatically reduce memory footprint
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            header('Content-Type: application/json');
            
            // Encode main payload and strip trailing "}"
            $jsonStart = json_encode($responsePayload);
            $jsonStart = substr($jsonStart, 0, -1);
            echo $jsonStart;
            
            // Stream customers array
            echo ',"customers":[' . "\n";
            
            $this->db->query("
                SELECT c.id, c.name, c.phone, c.whatsapp, c.address, c.territory, c.latitude, c.longitude, c.mca_id, m.name as mca_name, c.updated_at,
                       c.email, c.credit_limit, c.customer_type, c.notes, c.status
                FROM customers c 
                LEFT JOIN mca_areas m ON c.mca_id = m.id
                WHERE 1=1 $deltaCust
                ORDER BY c.name ASC
            ");
            if (!empty($deltaCust)) {
                $this->db->bind(':last_sync', $lastSync);
            }
            $this->db->execute();
            
            $stmt = $this->db->stmt;
            $first = true;
            while ($c = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!$first) {
                    echo ",\n";
                }
                $first = false;
                $customerId = intval($c['id']);
                
                $custData = [
                    'id' => $customerId,
                    'name' => $c['name'],
                    'phone' => $c['phone'] ?? '',
                    'whatsapp' => $c['whatsapp'] ?? '',
                    'address' => $c['address'] ?? '',
                    'territory' => $c['territory'] ?? '',
                    'latitude' => floatval($c['latitude'] ?? 0.0),
                    'longitude' => floatval($c['longitude'] ?? 0.0),
                    'outstanding' => floatval($balances[$customerId] ?? 0.0),
                    'mca_id' => intval($c['mca_id'] ?? 0),
                    'mca_name' => $c['mca_name'] ?? '',
                    'email' => $c['email'] ?? '',
                    'credit_limit' => floatval($c['credit_limit'] ?? 0.00),
                    'customer_type' => $c['customer_type'] ?? 'Standard',
                    'notes' => $c['notes'] ?? '',
                    'status' => strtolower($c['status'] ?? 'active'),
                    'updated_at' => $c['updated_at'] ?? ''
                ];
                echo json_encode($custData);
                flush();
            }
            $stmt->closeCursor();
            
            echo ']';
            echo ',"active_route":' . json_encode($activeRouteJson);
            echo ',"active_route_invoices":' . json_encode($activeRouteInvsJson);
            echo ',"active_route_invoice_items":' . json_encode($activeRouteItemsJson);
            echo ',"discount_rules":' . json_encode($discountRulesJson);
            echo ',"system_date":' . json_encode(gmdate('Y-m-d H:i:s'));
            echo '}';
            exit;
        } catch (Throwable $e) {
            $correlationId = 'ERR-PULL-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)) . '-' . time();
            $errMessage = "[Correlation ID: {$correlationId}] Internal server error during pull sync: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine();
            error_log($errMessage . "\n" . $e->getTraceAsString());
            
            $logFile = dirname(dirname(__DIR__)) . '/app_errors.log';
            $logContent = "[" . date('Y-m-d H:i:s') . "] " . $errMessage . "\n" . $e->getTraceAsString() . "\n\n";
            @file_put_contents($logFile, $logContent, FILE_APPEND);

            http_response_code(200);
            echo json_encode([
                'success' => false,
                'status' => 'error',
                'correlation_id' => $correlationId,
                'message' => 'Internal server error during sync pull. (Correlation ID: ' . $correlationId . ')'
            ]);
            exit;
        }
    }

    public function sync_push() {
        header('Content-Type: application/json');
        
        $userId = 0;
        if (isset($_SERVER['HTTP_X_USER_ID'])) {
            $userId = intval($_SERVER['HTTP_X_USER_ID']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['X-User-ID'])) {
                $userId = intval($headers['X-User-ID']);
            } elseif (isset($headers['x-user-id'])) {
                $userId = intval($headers['x-user-id']);
            }
        }

        $json = file_get_contents('php://input');
        $payload = json_decode($json, true);
        
        if ($userId <= 0 && $payload && isset($payload['user_id'])) {
            $userId = intval($payload['user_id']);
        }

        if (!$payload) {
            echo json_encode(['success' => false, 'message' => 'Invalid JSON payload.']);
            exit;
        }

        // Log incoming payload details for tracing
        $routesCount = isset($payload['routes']) ? count($payload['routes']) : 0;
        $invoicesCount = isset($payload['invoices']) ? count($payload['invoices']) : 0;
        $paymentsCount = isset($payload['payments']) ? count($payload['payments']) : 0;
        $customersCount = isset($payload['customers']) ? count($payload['customers']) : 0;
        error_log("SyncPush Received Payload: User ID = {$userId}, Raw Length = " . strlen($json) . " bytes. customers={$customersCount}, routes={$routesCount}, invoices={$invoicesCount}, payments={$paymentsCount}");

        if ($userId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Missing or invalid user ID.']);
            exit;
        }

        // Validate that user exists in database and is active
        $this->db->query("SELECT id, status FROM users WHERE id = :id");
        $this->db->bind(':id', $userId);
        $userRow = $this->db->single();
        if (!$userRow) {
            echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'Unauthorized: User ID does not exist on server.']);
            exit;
        }
        if (isset($userRow->status) && strtolower($userRow->status) !== 'active') {
            echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'Unauthorized: User account is blocked/inactive.']);
            exit;
        }

        // Set session user ID temporarily for audit log tracking
        $_SESSION['user_id'] = $userId;

        // Idempotency check via batch_uuid or idempotency_key
        $batchUuid = $payload['batch_uuid'] ?? $payload['idempotency_key'] ?? $_SERVER['HTTP_X_SYNC_BATCH_ID'] ?? null;
        if (!empty($batchUuid)) {
            try {
                $this->db->query("SELECT details FROM mobile_sync_batches WHERE batch_uuid = :uuid AND user_id = :uid AND status IN ('success', 'partial_success') LIMIT 1");
                $this->db->bind(':uuid', $batchUuid);
                $this->db->bind(':uid', $userId);
                $existingBatch = $this->db->single();
                if ($existingBatch && !empty($existingBatch->details)) {
                    $cachedResponse = json_decode($existingBatch->details, true);
                    if ($cachedResponse) {
                        $cachedResponse['idempotent_replay'] = true;
                        echo json_encode($cachedResponse);
                        exit;
                    }
                }
            } catch (Exception $e) {
                // Ignore if table does not exist yet
            }
        }

        $mappings = [
            'customers' => [],
            'routes' => [],
            'invoices' => [],
            'payments' => [],
            'unproductive_visits' => [],
            'errors' => []
        ];

        // 1. Process Customers
            if (isset($payload['customers']) && is_array($payload['customers'])) {
                $processCustomerUpdate = function($c, $serverId) {
                    $existingCust = $this->customerModel->getCustomerById($serverId);
                    
                    $mcaName = !empty($c['mca_name']) ? $c['mca_name'] : (!empty($c['territory']) ? $c['territory'] : '');
                    $mcaId = null;
                    if (!empty($mcaName)) {
                        $this->db->query("SELECT id FROM mca_areas WHERE name = :name LIMIT 1");
                        $this->db->bind(':name', $mcaName);
                        $areaRow = $this->db->single();
                        if ($areaRow) {
                            $mcaId = $areaRow->id;
                        }
                    }
                    if (!$mcaId && $existingCust) {
                        $mcaId = $existingCust->mca_id;
                    }

                    $territory = $c['territory'] ?? ($existingCust ? $existingCust->territory : null);

                    $source = (isset($c['sync_source']) && $c['sync_source'] == 'Billing Customer Information Completion') 
                        ? 'Billing Customer Information Completion' 
                        : 'Mobile Sync';

                    $updateData = [
                        'id' => $serverId,
                        'name' => $c['name'],
                        'email' => $c['email'] ?? ($existingCust ? $existingCust->email : null),
                        'phone' => $c['phone'] ?? ($existingCust ? $existingCust->phone : null),
                        'whatsapp' => $c['whatsapp'] ?? ($existingCust ? $existingCust->whatsapp : null),
                        'address' => $c['address'] ?? ($existingCust ? $existingCust->address : null),
                        'lat' => (floatval($c['latitude'] ?? 0) != 0.0) ? floatval($c['latitude']) : ($existingCust ? $existingCust->latitude : null),
                        'lng' => (floatval($c['longitude'] ?? 0) != 0.0) ? floatval($c['longitude']) : ($existingCust ? $existingCust->longitude : null),
                        'mca_id' => $mcaId,
                        'territory' => $territory,
                        'credit_limit' => isset($c['credit_limit']) ? floatval($c['credit_limit']) : ($existingCust ? floatval($existingCust->credit_limit) : 0.00),
                        'customer_type' => $c['customer_type'] ?? ($existingCust ? $existingCust->customer_type : 'Standard'),
                        'notes' => $c['notes'] ?? ($existingCust ? $existingCust->notes : null),
                        'uuid' => $c['uuid'] ?? ($existingCust ? $existingCust->uuid : null)
                    ];

                    if ($existingCust && $source === 'Billing Customer Information Completion') {
                        // SAFEGUARD: If this is an automatic checkout sync, DO NOT overwrite fields that the Admin already populated on the server!
                        if (!empty(trim($existingCust->name))) $updateData['name'] = $existingCust->name;
                        if (!empty(trim($existingCust->email))) $updateData['email'] = $existingCust->email;
                        if (!empty(trim($existingCust->phone))) $updateData['phone'] = $existingCust->phone;
                        if (!empty(trim($existingCust->whatsapp))) $updateData['whatsapp'] = $existingCust->whatsapp;
                        if (!empty(trim($existingCust->address))) $updateData['address'] = $existingCust->address;
                        if (!empty(trim($existingCust->territory))) $updateData['territory'] = $existingCust->territory;
                        if (!empty($existingCust->mca_id)) $updateData['mca_id'] = $existingCust->mca_id;
                        
                        $oldLat = floatval($existingCust->latitude ?? 0);
                        $oldLng = floatval($existingCust->longitude ?? 0);
                        if ($oldLat != 0.0 || $oldLng != 0.0) {
                            $updateData['lat'] = $oldLat;
                            $updateData['lng'] = $oldLng;
                        }
                    }

                    $oldValues = [];
                    $newValues = [];
                    $changes = [];

                    if ($existingCust) {
                        $fieldsToCompare = [
                            'name' => 'Shop Name',
                            'phone' => 'Phone Number',
                            'whatsapp' => 'WhatsApp Number',
                            'address' => 'Address',
                            'territory' => 'Route',
                            'mca_id' => 'MCA'
                        ];

                        // Location comparison
                        $oldLat = floatval($existingCust->latitude ?? 0);
                        $oldLng = floatval($existingCust->longitude ?? 0);
                        $newLat = floatval($updateData['lat'] ?? 0);
                        $newLng = floatval($updateData['lng'] ?? 0);

                        if ($newLat != 0.0 || $newLng != 0.0) {
                            $oldLoc = ($oldLat != 0.0 || $oldLng != 0.0) ? "{$oldLat}, {$oldLng}" : "None";
                            $newLoc = "{$newLat}, {$newLng}";
                            if ($oldLoc !== $newLoc) {
                                $oldValues['location'] = $oldLoc;
                                $newValues['location'] = $newLoc;
                                $changes[] = "Location changed from '{$oldLoc}' to '{$newLoc}'";
                            }
                        }

                        foreach ($fieldsToCompare as $dbKey => $label) {
                            $oldVal = $existingCust->$dbKey ?? null;
                            $newVal = $updateData[$dbKey] ?? null;

                            if ($newVal !== null && trim(strval($oldVal ?? '')) !== trim(strval($newVal ?? ''))) {
                                $oldValues[$dbKey] = $oldVal;
                                $newValues[$dbKey] = $newVal;
                                $changes[] = "$label changed from '" . ($oldVal ?: 'None') . "' to '" . ($newVal ?: 'None') . "'";
                            }
                        }
                    }

                    $this->customerModel->updateCustomer($updateData);

                    $actionName = ($source == 'Billing Customer Information Completion') ? 'Update Customer (Billing Completion)' : 'Update Customer';
                    $desc = ($source == 'Billing Customer Information Completion')
                        ? "Completed missing profile details via billing customer info completion: {$updateData['name']}"
                        : "Updated customer profile via mobile sync: {$updateData['name']}";

                    if (!empty($changes)) {
                        $desc .= ". Changes: " . implode(', ', $changes);
                    }
                    if (!empty($changes) || $source != 'Billing Customer Information Completion') {
                        $this->logActivity($actionName, 'Customer', $desc, $serverId, $oldValues, $newValues);
                    }
                };

                foreach ($payload['customers'] as $c) {
                    $localId = intval($c['local_id']);
                    try {
                        $this->db->beginTransaction();
                    $serverId = isset($c['server_id']) ? intval($c['server_id']) : 0;
                    
                    $existsOnServer = false;
                    if ($serverId > 0) {
                        $this->db->query("SELECT id FROM customers WHERE id = :id LIMIT 1");
                        $this->db->bind(':id', $serverId);
                        if ($this->db->single()) {
                            $existsOnServer = true;
                        }
                    }
                    
                    if ($serverId > 0 && $existsOnServer) {
                        // This is an update to an existing customer
                        $processCustomerUpdate($c, $serverId);
                    } else {
                        // Check if customer with same UUID or same name and phone already exists
                        $existingCust = null;
                        if (!empty($c['uuid'])) {
                            $this->db->query("SELECT id FROM customers WHERE uuid = :uuid LIMIT 1");
                            $this->db->bind(':uuid', $c['uuid']);
                            $existingCust = $this->db->single();
                        }
                        if (!$existingCust) {
                            $this->db->query("SELECT id FROM customers WHERE name = :name AND phone = :phone LIMIT 1");
                            $this->db->bind(':name', $c['name']);
                            $this->db->bind(':phone', $c['phone'] ?? null);
                            $existingCust = $this->db->single();
                        }

                        if ($existingCust) {
                            $serverId = $existingCust->id;
                            $processCustomerUpdate($c, $serverId);
                        } else {
                            $mcaName = !empty($c['mca_name']) ? $c['mca_name'] : (!empty($c['territory']) ? $c['territory'] : '');
                            $mcaId = null;
                            if (!empty($mcaName)) {
                                $this->db->query("SELECT id FROM mca_areas WHERE name = :name LIMIT 1");
                                $this->db->bind(':name', $mcaName);
                                $areaRow = $this->db->single();
                                if ($areaRow) {
                                    $mcaId = $areaRow->id;
                                }
                            }

                            $this->customerModel->addCustomer([
                                'name' => $c['name'],
                                'email' => $c['email'] ?? null,
                                'phone' => $c['phone'] ?? null,
                                'whatsapp' => $c['whatsapp'] ?? null,
                                'address' => $c['address'] ?? null,
                                'lat' => $c['latitude'] ?? null,
                                'lng' => $c['longitude'] ?? null,
                                'mca_id' => $mcaId,
                                'territory' => $c['territory'] ?? null,
                                'credit_limit' => isset($c['credit_limit']) ? floatval($c['credit_limit']) : 0.00,
                                'customer_type' => $c['customer_type'] ?? 'Standard',
                                'notes' => $c['notes'] ?? null,
                                'uuid' => $c['uuid'] ?? null,
                                'review_status' => 'New',
                                'created_by_user_id' => $userId
                            ]);
                            $serverId = $this->customerModel->getLastInsertId();
                            $this->logActivity('Add Customer', 'Customer', "Registered new customer profile via mobile sync: {$c['name']}", $serverId);
                        }
                    }
                    
                    $mappings['customers'][] = [
                        'local_id' => $localId,
                        'server_id' => intval($serverId)
                    ];
                        $this->db->commit();
                    } catch (Exception $e) {
                        $this->db->rollBack();
                        $mappings['errors'][] = [
                            'local_id' => $localId,
                            'type' => 'customer',
                            'error' => 'Customer Sync Failed: ' . $e->getMessage()
                        ];
                    }
                }
            }

            // 2. Process Routes
            if (isset($payload['routes']) && is_array($payload['routes'])) {
                foreach ($payload['routes'] as $r) {
                    $localId = intval($r['local_id']);
                    try {
                        $this->db->beginTransaction();
                    
                    // Check if a route with the same UUID or user_id, route_name and start_time already exists to prevent duplicate
                    $existingRoute = null;
                    if (!empty($r['uuid'])) {
                        $this->db->query("SELECT id, user_id FROM rep_daily_routes WHERE uuid = :uuid LIMIT 1");
                        $this->db->bind(':uuid', $r['uuid']);
                        $match = $this->db->single();
                        if ($match) {
                            if (intval($match->user_id) === intval($userId)) {
                                $existingRoute = $match;
                            } else {
                                $this->logActivity('Sync Collision Avoided', 'RepTracking', "UUID collision on route. Stripping UUID for new creation.", null);
                                $r['uuid'] = '';
                            }
                        }
                    }
                    if (!$existingRoute) {
                        $this->db->query("SELECT id FROM rep_daily_routes WHERE user_id = :user_id AND route_name = :route_name AND start_time = :start_time LIMIT 1");
                        $this->db->bind(':user_id', $userId);
                        $this->db->bind(':route_name', $r['route_name']);
                        $this->db->bind(':start_time', $r['start_time']);
                        $existingRoute = $this->db->single();
                    }

                    // Determine route status on end-route sync
                    $routeStatus = $r['status'] ?? 'Active';
                    if ($routeStatus === 'Completed') {
                        $hasCollections = false;
                        
                        // Check if this route has any collections in the database already
                        if ($existingRoute) {
                            $this->db->query("SELECT COUNT(*) as cnt FROM pending_collections WHERE route_id = :rid");
                            $this->db->bind(':rid', $existingRoute->id);
                            $dbCountRow = $this->db->single();
                            if ($dbCountRow && intval($dbCountRow->cnt) > 0) {
                                $hasCollections = true;
                            }
                        }
                        
                        // Check if this route has any collections in the sync payload
                        if (!$hasCollections && isset($payload['payments']) && is_array($payload['payments'])) {
                            foreach ($payload['payments'] as $p) {
                                $pLocalRouteId = intval($p['local_route_id'] ?? 0);
                                $pServerRouteId = intval($p['server_route_id'] ?? 0);
                                $pRouteUuid = $p['route_uuid'] ?? '';
                                
                                if (($pServerRouteId > 0 && $existingRoute && $pServerRouteId === intval($existingRoute->id)) || 
                                    ($pLocalRouteId > 0 && $pLocalRouteId === $localId) || 
                                    (!empty($pRouteUuid) && $pRouteUuid === ($r['uuid'] ?? ''))) {
                                    $hasCollections = true;
                                    break;
                                }
                            }
                        }
                        
                        $routeStatus = $hasCollections ? 'Pending GL' : 'Adjustments';
                    }

                    if ($existingRoute) {
                        $serverId = $existingRoute->id;
                        $this->db->query("UPDATE rep_daily_routes SET 
                                          end_meter = :end_meter, 
                                          end_time = :end_time, 
                                          end_lat = :end_lat, 
                                          end_lng = :end_lng, 
                                          status = :status,
                                          uuid = :uuid 
                                          WHERE id = :id");
                        $this->db->bind(':end_meter', isset($r['end_meter']) && $r['end_meter'] !== '' ? $r['end_meter'] : null);
                        $this->db->bind(':end_time', $r['end_time'] ?? null);
                        $this->db->bind(':end_lat', $r['end_lat'] ?? null);
                        $this->db->bind(':end_lng', $r['end_lng'] ?? null);
                        $this->db->bind(':status', $routeStatus);
                        $this->db->bind(':uuid', $r['uuid'] ?? null);
                        $this->db->bind(':id', $serverId);
                        $this->db->execute();
                        $this->logActivity('Update Route', 'RepTracking', "Finalized and closed daily representative route via mobile sync: {$r['route_name']}", $serverId);
                    } else {
                        $this->db->query("INSERT INTO rep_daily_routes (user_id, route_name, start_meter, start_time, start_lat, start_lng, end_meter, end_time, end_lat, end_lng, status, uuid) 
                                          VALUES (:user_id, :route_name, :start_meter, :start_time, :start_lat, :start_lng, :end_meter, :end_time, :end_lat, :end_lng, :status, :uuid)");
                        $this->db->bind(':user_id', $userId);
                        $this->db->bind(':route_name', $r['route_name']);
                        $this->db->bind(':start_meter', $r['start_meter']);
                        $this->db->bind(':start_time', $r['start_time']);
                        $this->db->bind(':start_lat', $r['start_lat']);
                        $this->db->bind(':start_lng', $r['start_lng']);
                        $this->db->bind(':end_meter', isset($r['end_meter']) && $r['end_meter'] !== '' ? $r['end_meter'] : null);
                        $this->db->bind(':end_time', $r['end_time'] ?? null);
                        $this->db->bind(':end_lat', $r['end_lat'] ?? null);
                        $this->db->bind(':end_lng', $r['end_lng'] ?? null);
                        $this->db->bind(':status', $routeStatus);
                        $this->db->bind(':uuid', $r['uuid'] ?? null);
                        $this->db->execute();
                        $serverId = $this->db->lastInsertId();
                        $this->logActivity('Create Route', 'RepTracking', "Created daily representative route via mobile sync: {$r['route_name']}", $serverId);
                    }

                    $mappings['routes'][] = [
                        'local_id' => $localId,
                        'server_id' => intval($serverId)
                    ];
                        $this->db->commit();
                    } catch (Exception $e) {
                        $this->db->rollBack();
                        $mappings['errors'][] = [
                            'local_id' => $localId,
                            'type' => 'route',
                            'error' => 'Route Sync Failed: ' . $e->getMessage()
                        ];
                    }
                }
            }

            // Helpers to find mapped customer/route server IDs
            $getCustomerServerId = function($localCustId) use (&$mappings) {
                foreach ($mappings['customers'] as $map) {
                    if ($map['local_id'] == $localCustId) return $map['server_id'];
                }
                return $localCustId;
            };

            $getRouteServerId = function($localRouteId) use (&$mappings) {
                foreach ($mappings['routes'] as $map) {
                    if ($map['local_id'] == $localRouteId) return $map['server_id'];
                }
                return 0; // Return 0 instead of falling back to $localRouteId directly
            };

            // Enforce strict route resolution and audit logging (no active route / date guessing fallbacks)
            $resolveRouteId = function($serverRouteIdFromApp, $routeUuid, $localRouteId, $userId, $itemDate = null) use (&$mappings, $getRouteServerId) {
                $resolvedId = null;
                $method = 'none';

                // 1. Try server route ID from app if it actually exists on the server and belongs to this user
                if ($serverRouteIdFromApp > 0) {
                    $this->db->query("SELECT id FROM rep_daily_routes WHERE id = :id AND user_id = :user_id LIMIT 1");
                    $this->db->bind(':id', $serverRouteIdFromApp);
                    $this->db->bind(':user_id', $userId);
                    $checkRow = $this->db->single();
                    if ($checkRow) {
                        $resolvedId = intval($checkRow->id);
                        $method = 'server_route_id';
                    }
                }

                // 2. Try route UUID if not empty and belongs to this user
                if (!$resolvedId && !empty($routeUuid)) {
                    $this->db->query("SELECT id FROM rep_daily_routes WHERE uuid = :uuid AND user_id = :user_id LIMIT 1");
                    $this->db->bind(':uuid', $routeUuid);
                    $this->db->bind(':user_id', $userId);
                    $rRow = $this->db->single();
                    if ($rRow) {
                        $resolvedId = intval($rRow->id);
                        $method = 'route_uuid';
                    }
                }

                // 3. Try mappings from this sync payload
                if (!$resolvedId && $localRouteId > 0) {
                    $mappedId = $getRouteServerId($localRouteId);
                    if ($mappedId > 0) {
                        $resolvedId = $mappedId;
                        $method = 'payload_mapping';
                    }
                }

                // Strictly NO automatic fallback to date range or active route.
                // An unmatched record must NOT be blindly posted to another day's route.
                if (!$resolvedId && ($serverRouteIdFromApp > 0 || !empty($routeUuid) || $localRouteId > 0)) {
                    error_log("SyncPush Route Resolution Warning: Could not match route (server_id:{$serverRouteIdFromApp}, uuid:{$routeUuid}, local_id:{$localRouteId}) for User {$userId}. Record posted without route binding.");
                }

                error_log("SyncPush Route Resolution: user_id={$userId}, local_route_id={$localRouteId}, server_route_id_from_app={$serverRouteIdFromApp}, route_uuid={$routeUuid}, item_date={$itemDate}, resolved_id=" . ($resolvedId ?: 'NULL') . " via method={$method}");
                return $resolvedId;
            };

            // Resolve AR (1200) and Revenue (4000) accounting accounts strictly
            $this->db->query("SELECT id FROM chart_of_accounts 
                              WHERE account_type = :type_asset 
                                AND (account_code = :ar OR account_code LIKE :ar_prefix OR account_name LIKE '%Receivable%' OR account_name LIKE '%Debtors%')
                                AND account_code NOT LIKE :cash_hand
                              ORDER BY CASE 
                                         WHEN account_code = :ar THEN 1 
                                         WHEN account_name LIKE '%Receivable%' THEN 2 
                                         ELSE 3 
                                       END ASC 
                              LIMIT 1");
            $this->db->bind(':type_asset', COA_TYPE_ASSET);
            $this->db->bind(':ar', COA_CODE_AR);
            $this->db->bind(':ar_prefix', COA_CODE_AR . '%');
            $this->db->bind(':cash_hand', COA_CODE_CASH_HAND . '%');
            $arRow = $this->db->single();
            $arAccountId = $arRow ? intval($arRow->id) : null;

            $this->db->query("SELECT id FROM chart_of_accounts 
                              WHERE account_type = :type_revenue 
                                AND (account_code = :sales OR account_code LIKE :sales_prefix OR account_name LIKE '%Sales%' OR account_name LIKE '%Revenue%')
                              ORDER BY CASE 
                                         WHEN account_code = :sales THEN 1 
                                         WHEN account_name LIKE '%Sales%' THEN 2 
                                         ELSE 3 
                                       END ASC 
                              LIMIT 1");
            $this->db->bind(':type_revenue', COA_TYPE_REVENUE);
            $this->db->bind(':sales', COA_CODE_SALES);
            $this->db->bind(':sales_prefix', COA_CODE_SALES . '%');
            $revRow = $this->db->single();
            $revenueAccountId = $revRow ? intval($revRow->id) : null;

            if (!$arAccountId) {
                throw new Exception("Accounting resolution failed: Accounts Receivable account (Code " . COA_CODE_AR . ") is missing in Chart of Accounts.");
            }
            if (!$revenueAccountId) {
                throw new Exception("Accounting resolution failed: Sales Revenue account (Code " . COA_CODE_SALES . ") is missing in Chart of Accounts.");
            }

            // 3. Process Invoices
            if (isset($payload['invoices']) && is_array($payload['invoices'])) {
                foreach ($payload['invoices'] as $inv) {
                    $localId = intval($inv['local_id']);
                    $maxRetries = 3;
                    for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
                        try {
                        $this->db->beginTransaction();
                    
                        $custServerId = $getCustomerServerId(intval($inv['customer_id']));
                        
                        // Validate customer ID on the server, fallback if not found
                        $this->db->query("SELECT id FROM customers WHERE id = :id");
                        $this->db->bind(':id', $custServerId);
                        $custRow = $this->db->single();
                        if (!$custRow) {
                            throw new Exception("Customer ID {$custServerId} not found on server. Cannot process invoice.");
                        }
                    
                    $localRouteId = intval($inv['local_route_id'] ?? 0);
                    $serverRouteIdFromApp = intval($inv['server_route_id'] ?? 0);
                    $routeUuid = $inv['route_uuid'] ?? '';
                    $invoiceDate = $inv['invoice_date'] ?? null;
                    
                    $routeServerId = $resolveRouteId($serverRouteIdFromApp, $routeUuid, $localRouteId, $userId, $invoiceDate);
                    
                    // Generate new invoice number if sequence is used or keep what mobile generated
                    $invNo = $inv['invoice_number'];

                    // Deterministic invoice lookup (UUID first, then exact invoice_number)
                    // Never renumber, suffix, or mutate the invoice number
                    $existingInv = null;
                    if (!empty($inv['uuid'])) {
                        $this->db->query("SELECT id, invoice_number, invoice_date, stock_status, status, delivery_status, rep_route_id, tax_rate_id, tax_amount, rep_name, notes, customer_vat_number, uuid, created_by FROM invoices WHERE uuid = :uuid LIMIT 1");
                        $this->db->bind(':uuid', $inv['uuid']);
                        $existingInv = $this->db->single();
                    }

                    if (!$existingInv && !empty($invNo)) {
                        $this->db->query("SELECT id, invoice_number, invoice_date, stock_status, status, delivery_status, rep_route_id, tax_rate_id, tax_amount, rep_name, notes, customer_vat_number, uuid, created_by FROM invoices WHERE invoice_number = :invoice_number LIMIT 1");
                        $this->db->bind(':invoice_number', $invNo);
                        $existingInv = $this->db->single();
                    }

                    if ($existingInv) {
                        // ── OWNERSHIP GUARD: Never allow updates across user boundaries ────────
                        // Verify that this invoice actually belongs to the syncing user before
                        // allowing any mutation. This is the final firewall against overwrites.
                        if (isset($existingInv->created_by) && intval($existingInv->created_by) !== intval($userId)) {
                            $this->logActivity('Sync Collision Blocked', 'Billing', "BLOCKED: User {$userId} attempted to update Invoice {$existingInv->invoice_number} (ID:{$existingInv->id}) owned by User {$existingInv->created_by}.", $existingInv->id);
                            $this->db->rollBack();
                            continue; // Skip this invoice entirely — it belongs to another rep
                        }

                        // Update existing invoice's UUID if it is empty/different
                        if (!empty($inv['uuid']) && (empty($existingInv->uuid) || $existingInv->uuid !== $inv['uuid'])) {
                            $this->db->query("UPDATE invoices SET uuid = :uuid WHERE id = :id AND created_by = :user_id");
                            $this->db->bind(':uuid', $inv['uuid']);
                            $this->db->bind(':id', $existingInv->id);
                            $this->db->bind(':user_id', $userId);
                            $this->db->execute();
                            $existingInv->uuid = $inv['uuid'];
                        }
                        // Immutability Guard: Never overwrite Paid, Partially Paid, Delivered, Cancelled, Voided, or Closed-Route invoices on mobile sync retries
                        $routeIsOpen = true;
                        if (!empty($existingInv->rep_route_id)) {
                            $this->db->query("SELECT status FROM rep_daily_routes WHERE id = :rid LIMIT 1");
                            $this->db->bind(':rid', intval($existingInv->rep_route_id));
                            $rStatusRow = $this->db->single();
                            if ($rStatusRow && !in_array($rStatusRow->status, ['Active', 'Pending'], true)) {
                                $routeIsOpen = false;
                            }
                        }
                        $isEditable = (
                            isset($existingInv->stock_status) && in_array($existingInv->stock_status, ['reserved', 'deducted'], true)
                            && !in_array($existingInv->status ?? '', ['Paid', 'Partially Paid', 'Voided', 'Cancelled'], true)
                            && !in_array($existingInv->delivery_status ?? '', ['Delivered', 'Cancelled'], true)
                            && $routeIsOpen
                        );
                        if ($isEditable) {
                            // Invoice exists but is not finalized in a way that prevents edits, allow updating it
                            $itemsPayload = [];
                            if (isset($inv['items']) && is_array($inv['items'])) {
                                foreach ($inv['items'] as $item) {
                                    $prodId = intval($item['product_id']);
                                    $prodName = $item['product_name'];
                                    
                                    // Check if product ID exists on the server
                                    $this->db->query("SELECT id FROM items WHERE id = :id");
                                    $this->db->bind(':id', $prodId);
                                    $pRow = $this->db->single();
                                    if (!$pRow) {
                                        // Try to look up by exact name
                                        $this->db->query("SELECT id FROM items WHERE name = :name LIMIT 1");
                                        $this->db->bind(':name', $prodName);
                                        $pByName = $this->db->single();
                                        if ($pByName) {
                                            $prodId = intval($pByName->id);
                                        } else {
                                            // Reject unmapped products; never silently substitute first product
                                            $errMsg = "Product mapping failed: Unknown product '{$prodName}' (ID: {$prodId}) on invoice {$invNo}.";
                                            $mappings['errors'][] = $errMsg;
                                            $this->logActivity('Product Mapping Error', 'Billing', $errMsg, null);
                                            throw new Exception($errMsg);
                                        }
                                    }

                                    $itemDiscountType = isset($item['discount_type']) ? trim($item['discount_type']) : 'Rs';
                                    if ($itemDiscountType !== '%' && $itemDiscountType !== 'Rs') {
                                        $itemDiscountType = 'Rs';
                                    }

                                    $varId = intval($item['variation_option_id'] ?? 0);
                                    if ($varId > 0) {
                                        $this->db->query("SELECT id FROM item_variation_options WHERE id = :vid AND item_id = :pid LIMIT 1");
                                        $this->db->bind(':vid', $varId);
                                        $this->db->bind(':pid', $prodId);
                                        $vCheck = $this->db->single();
                                        if (!$vCheck) {
                                            $varId = 0;
                                        }
                                    }
                                    if ($varId <= 0 && strpos($prodName, ' - ') !== false) {
                                        $parts = explode(' - ', $prodName);
                                        $optName = trim(end($parts));
                                        $this->db->query("SELECT ivo.id FROM item_variation_options ivo 
                                                          LEFT JOIN variation_values vv ON ivo.variation_value_id = vv.id 
                                                          WHERE ivo.item_id = :item_id AND vv.value_name = :val_name LIMIT 1");
                                        $this->db->bind(':item_id', $prodId);
                                        $this->db->bind(':val_name', $optName);
                                        $varRow = $this->db->single();
                                        if ($varRow) {
                                            $varId = intval($varRow->id);
                                        }
                                    }

                                    $itemsPayload[] = [
                                        'item_selection' => $prodId . '|' . $varId,
                                        'description' => $prodName,
                                        'quantity' => floatval($item['quantity']),
                                        'unit_price' => floatval($item['unit_price']),
                                        'discount_value' => floatval($item['discount_val'] ?? 0.0),
                                        'discount_type' => $itemDiscountType,
                                        'total' => floatval($item['total'])
                                    ];
                                }
                            }

                            // SAFEGUARD: If mobile app sent empty items for an existing invoice, preserve existing invoice items
                            if (empty($itemsPayload) && !empty($existingInv->id)) {
                                $this->db->query("SELECT * FROM invoice_items WHERE invoice_id = :id");
                                $this->db->bind(':id', $existingInv->id);
                                $existingItems = $this->db->resultSet();
                                if (!empty($existingItems)) {
                                    foreach ($existingItems as $eItem) {
                                        $itemsPayload[] = [
                                            'item_selection' => intval($eItem->item_id ?? 0) . '|' . intval($eItem->variation_option_id ?? 0),
                                            'description' => $eItem->description,
                                            'quantity' => floatval($eItem->quantity),
                                            'unit_price' => floatval($eItem->unit_price),
                                            'discount_value' => floatval($eItem->discount_value ?? 0.0),
                                            'discount_type' => $eItem->discount_type ?? 'Rs',
                                            'total' => floatval($eItem->total)
                                        ];
                                    }
                                    error_log("RepDashboardController Mobile Sync Safeguard: Reconstructed " . count($itemsPayload) . " items from existing invoice ID {$existingInv->id} because mobile payload had 0 items.");
                                }
                            }

                            $globalDiscountType = isset($inv['global_discount_type']) ? trim($inv['global_discount_type']) : (isset($inv['discount_type']) ? trim($inv['discount_type']) : 'Rs');
                            if ($globalDiscountType !== '%' && $globalDiscountType !== 'Rs') {
                                $globalDiscountType = 'Rs';
                            }

                            $invoiceData = [
                                'customer_id' => $custServerId,
                                'invoice_number' => $invNo,
                                'uuid' => $inv['uuid'] ?? null,
                                'invoice_date' => $inv['invoice_date'],
                                'due_date' => $inv['due_date'],
                                'payment_term_id' => !empty($inv['payment_term_id']) ? intval($inv['payment_term_id']) : null,
                                'subtotal' => floatval($inv['subtotal']),
                                'global_discount_val' => floatval($inv['discount'] ?? 0.00),
                                'global_discount_type' => $globalDiscountType,
                                'tax_rate_id' => !empty($inv['tax_rate_id']) ? intval($inv['tax_rate_id']) : ($existingInv->tax_rate_id ?? null),
                                'tax_amount' => isset($inv['tax_amount']) ? floatval($inv['tax_amount']) : floatval($existingInv->tax_amount ?? 0.0),
                                'rep_name' => $existingInv->rep_name ?? null,
                                'customer_vat_number' => $existingInv->customer_vat_number ?? null,
                                'notes' => !empty($existingInv->notes) ? $existingInv->notes : 'Updated via Mobile App Sync',
                                'rep_route_id' => $routeServerId ?: ($existingInv->rep_route_id ?? null),
                                'grand_total' => floatval($inv['grand_total'])
                            ];

                            $updateOk = $this->invoiceModel->updateInvoiceWithAccounting(
                                intval($existingInv->id),
                                $invoiceData,
                                $itemsPayload,
                                $arAccountId,
                                $revenueAccountId,
                                $userId,
                                true // allowNegativeInventory
                            );

                            if ($updateOk) {
                                // Save latitude and longitude
                                if (isset($inv['latitude']) && isset($inv['longitude'])) {
                                    $this->db->query("UPDATE invoices SET latitude = :lat, longitude = :lng WHERE id = :id");
                                    $this->db->bind(':lat', $inv['latitude']);
                                    $this->db->bind(':lng', $inv['longitude']);
                                    $this->db->bind(':id', $existingInv->id);
                                    $this->db->execute();
                                }
                                $this->logActivity('Update Invoice', 'Billing', "Updated Invoice {$invNo} via mobile sync", $existingInv->id);
                                
                                // Note: Firebase stock update is now handled by MySQL trigger and background daemon
                                
                                $this->db->query("SELECT invoice_date FROM invoices WHERE id = :id");
                                $this->db->bind(':id', $existingInv->id);
                                $invRow = $this->db->single();
                                $serverTime = $invRow ? $invRow->invoice_date : date('Y-m-d H:i:s');

                                $isRemapped = ($invNo !== $inv['invoice_number']);
                                $mappings['invoices'][] = [
                                    'local_id' => $localId,
                                    'server_id' => intval($existingInv->id),
                                    'invoice_number' => $invNo,
                                    'server_timestamp' => $serverTime,
                                    'remapped' => $isRemapped,
                                    'new_invoice_number' => $isRemapped ? $invNo : null
                                ];
                                $this->db->commit();
                                continue;
                            } else {
                                $err = isset($_SESSION['invoice_error']) ? $_SESSION['invoice_error'] : 'Unknown edit error';
                                unset($_SESSION['invoice_error']);
                                throw new Exception("Invoice update failed for invoice number {$invNo}: " . $err);
                            }
                        } else {
                            // Already finalized, treat as synced and skip
                            $isRemapped = ($existingInv->invoice_number !== $inv['invoice_number']);
                            $mappings['invoices'][] = [
                                'local_id' => $localId,
                                'server_id' => intval($existingInv->id),
                                'invoice_number' => $existingInv->invoice_number,
                                'server_timestamp' => $existingInv->invoice_date,
                                'remapped' => $isRemapped,
                                'new_invoice_number' => $isRemapped ? $existingInv->invoice_number : null
                            ];
                            $this->db->commit();
                            continue;
                        }
                    }

                    // Format invoice items for createInvoiceWithAccounting method
                    $itemsPayload = [];
                    if (isset($inv['items']) && is_array($inv['items'])) {
                        foreach ($inv['items'] as $item) {
                            $prodId = intval($item['product_id']);
                            $prodName = $item['product_name'];
                            
                            // Check if product ID exists on the server
                            $this->db->query("SELECT id FROM items WHERE id = :id");
                            $this->db->bind(':id', $prodId);
                            $pRow = $this->db->single();
                            if (!$pRow) {
                                // Try to look up by exact name
                                $this->db->query("SELECT id FROM items WHERE name = :name LIMIT 1");
                                $this->db->bind(':name', $prodName);
                                $pByName = $this->db->single();
                                if ($pByName) {
                                    $prodId = intval($pByName->id);
                                } else {
                                    // Reject unmapped products; never silently substitute first product
                                    $errMsg = "Product mapping failed: Unknown product '{$prodName}' (ID: {$prodId}) on invoice {$invNo}.";
                                    $mappings['errors'][] = $errMsg;
                                    $this->logActivity('Product Mapping Error', 'Billing', $errMsg, null);
                                    require_once dirname(__DIR__) . '/Models/SyncException.php';
                                    SyncException::log(
                                        $userId,
                                        'unmapped_product',
                                        'invoice',
                                        strval($localId),
                                        $inv['uuid'] ?? null,
                                        $routeServerId ?: null,
                                        $errMsg,
                                        $inv
                                    );
                                    throw new Exception($errMsg);
                                }
                            }

                            $itemDiscountType = isset($item['discount_type']) ? trim($item['discount_type']) : 'Rs';
                            if ($itemDiscountType !== '%' && $itemDiscountType !== 'Rs') {
                                $itemDiscountType = 'Rs';
                            }

                            $varId = intval($item['variation_option_id'] ?? 0);
                            if ($varId > 0) {
                                $this->db->query("SELECT id FROM item_variation_options WHERE id = :vid AND item_id = :pid LIMIT 1");
                                $this->db->bind(':vid', $varId);
                                $this->db->bind(':pid', $prodId);
                                $vCheck = $this->db->single();
                                if (!$vCheck) {
                                    $varId = 0;
                                }
                            }
                            if ($varId <= 0 && strpos($prodName, ' - ') !== false) {
                                $parts = explode(' - ', $prodName);
                                $optName = trim(end($parts));
                                $this->db->query("SELECT ivo.id FROM item_variation_options ivo 
                                                  LEFT JOIN variation_values vv ON ivo.variation_value_id = vv.id 
                                                  WHERE ivo.item_id = :item_id AND vv.value_name = :val_name LIMIT 1");
                                $this->db->bind(':item_id', $prodId);
                                $this->db->bind(':val_name', $optName);
                                $varRow = $this->db->single();
                                if ($varRow) {
                                    $varId = intval($varRow->id);
                                }
                            }

                            $itemsPayload[] = [
                                'item_selection' => $prodId . '|' . $varId, // format: "product_id|var_id"
                                'description' => $prodName,
                                'quantity' => intval($item['quantity']),
                                'unit_price' => floatval($item['unit_price']),
                                'discount_value' => floatval($item['discount_val'] ?? 0.0),
                                'discount_type' => $itemDiscountType,
                                'total' => floatval($item['total'])
                            ];
                        }
                    }

                    $globalDiscountType = isset($inv['global_discount_type']) ? trim($inv['global_discount_type']) : (isset($inv['discount_type']) ? trim($inv['discount_type']) : 'Rs');
                    if ($globalDiscountType !== '%' && $globalDiscountType !== 'Rs') {
                        $globalDiscountType = 'Rs';
                    }

                    $pushStockStatus = 'deducted'; // Direct real-time inventory stock deduction at bill sync

                    $invoiceData = [
                        'customer_id' => $custServerId,
                        'invoice_number' => $invNo,
                        'uuid' => $inv['uuid'] ?? null,
                        'invoice_date' => $inv['invoice_date'],
                        'due_date' => $inv['due_date'],
                        'payment_term_id' => !empty($inv['payment_term_id']) ? intval($inv['payment_term_id']) : null,
                        'subtotal' => floatval($inv['subtotal']),
                        'global_discount_val' => floatval($inv['discount'] ?? 0.00),
                        'global_discount_type' => $globalDiscountType,
                        'notes' => 'Created via Mobile App Sync',
                        'rep_route_id' => $routeServerId ?: null,
                        'grand_total' => floatval($inv['grand_total']),
                        'stock_status' => $pushStockStatus
                    ];

                    // Check for warehouse stock shortages before deduction
                    $stockShortages = [];
                    foreach ($itemsPayload as $it) {
                        $parts = explode('|', $it['item_selection']);
                        $pId = intval($parts[0] ?? 0);
                        $vId = intval($parts[1] ?? 0);
                        $reqQty = floatval($it['quantity'] ?? 0);
                        
                        $avail = 0;
                        if ($vId > 0) {
                            $this->db->query("SELECT quantity_on_hand FROM item_variation_options WHERE id = :id");
                            $this->db->bind(':id', $vId);
                            $vRow = $this->db->single();
                            $avail = $vRow ? floatval($vRow->quantity_on_hand) : 0;
                        } elseif ($pId > 0) {
                            $this->db->query("SELECT quantity_on_hand FROM items WHERE id = :id");
                            $this->db->bind(':id', $pId);
                            $pRow = $this->db->single();
                            $avail = $pRow ? floatval($pRow->quantity_on_hand) : 0;
                        }
                        
                        if ($avail < $reqQty) {
                            $stockShortages[] = [
                                'item_name' => $it['description'] ?? 'Item',
                                'product_id' => $pId,
                                'variation_option_id' => $vId,
                                'requested_qty' => $reqQty,
                                'available_qty' => max(0, $avail)
                            ];
                        }
                    }

                    $invoiceId = $this->invoiceModel->createInvoiceWithAccounting(
                        $invoiceData,
                        $itemsPayload,
                        $arAccountId,
                        $revenueAccountId,
                        $userId,
                        null,
                        true // allowNegativeInventory
                    );

                    if ($invoiceId) {
                        // Save latitude and longitude
                        if (isset($inv['latitude']) && isset($inv['longitude'])) {
                            $this->db->query("UPDATE invoices SET latitude = :lat, longitude = :lng WHERE id = :id");
                            $this->db->bind(':lat', $inv['latitude']);
                            $this->db->bind(':lng', $inv['longitude']);
                            $this->db->bind(':id', $invoiceId);
                            $this->db->execute();
                        }
                        $this->logActivity('Create Invoice', 'Billing', "Created and posted Invoice {$invNo} for Customer ID {$custServerId} via mobile sync", $invoiceId);
                        
                        // If discount was applied, log this to system_audit_trail specifically
                        if ($invoiceData['global_discount_val'] > 0) {
                            $this->logActivity('Apply Discount', 'Billing', "Applied global discount Rs: " . number_format($invoiceData['global_discount_val'], 2) . " on Invoice {$invNo}", $invoiceId);
                        }
                        
                        // Log item-wise discount applications
                        foreach ($itemsPayload as $it) {
                            if ($it['discount_value'] > 0) {
                                $this->logActivity('Apply Discount', 'Billing', "Applied item-wise discount Rs: " . number_format($it['discount_value'], 2) . " on product in Invoice {$invNo}", $invoiceId);
                            }
                        }

                        $this->db->query("SELECT invoice_date FROM invoices WHERE id = :id");
                        $this->db->bind(':id', $invoiceId);
                        $invRow = $this->db->single();
                        $serverTime = $invRow ? $invRow->invoice_date : date('Y-m-d H:i:s');

                        $isRemapped = ($invNo !== $inv['invoice_number']);
                        $hasConflict = !empty($stockShortages);
                        $mappings['invoices'][] = [
                            'local_id' => $localId,
                            'server_id' => intval($invoiceId),
                            'invoice_number' => $invNo,
                            'server_timestamp' => $serverTime,
                            'remapped' => $isRemapped,
                            'new_invoice_number' => $isRemapped ? $invNo : null,
                            'stock_conflict' => $hasConflict,
                            'conflict_details' => $stockShortages
                        ];
                    } else {
                        $err = isset($_SESSION['invoice_error']) ? $_SESSION['invoice_error'] : 'Unknown error during creation';
                        unset($_SESSION['invoice_error']);
                        throw new Exception("Stock Conflict / Creation Failed: " . $err);
                    }
                        
                        $this->db->commit();
                            break; // Success, break out of retry loop
                        } catch (Exception $e) {
                            $this->db->rollBack();
                            
                            // Handle Duplicate Invoice Entry on Retry idempotently without modifying invoice_number
                            if ($e instanceof PDOException && $e->getCode() == '23000') {
                                $msg = strtolower($e->getMessage());
                                if (strpos($msg, 'invoice_number') !== false || strpos($msg, 'duplicate entry') !== false) {
                                    $this->db->query("SELECT id, invoice_number, invoice_date FROM invoices WHERE invoice_number = :inv_num LIMIT 1");
                                    $this->db->bind(':inv_num', $invNo);
                                    $dupInv = $this->db->single();
                                    if ($dupInv) {
                                        $mappings['invoices'][] = [
                                            'local_id' => $localId,
                                            'server_id' => intval($dupInv->id),
                                            'invoice_number' => $dupInv->invoice_number,
                                            'server_timestamp' => $dupInv->invoice_date,
                                            'remapped' => false,
                                            'new_invoice_number' => null
                                        ];
                                        $this->logActivity('Sync Retry Matched', 'Billing', "Resolved invoice {$invNo} idempotently after duplicate entry detection.", $dupInv->id);
                                        break; // Idempotently resolved
                                    }
                                }
                            }
                            
                            $errText = $e->getMessage();
                            $cat = 'other';
                            if (strpos($errText, 'Product mapping') !== false) {
                                $cat = 'unmapped_product';
                            } elseif (strpos($errText, 'Customer') !== false) {
                                $cat = 'unknown_customer';
                            } elseif (strpos($errText, 'Route') !== false) {
                                $cat = 'route_not_found';
                            } elseif (strpos($errText, 'Accounting') !== false || strpos($errText, 'COA') !== false) {
                                $cat = 'coa_not_configured';
                            } elseif (strpos($errText, 'Stock') !== false) {
                                $cat = 'stock_conflict';
                            }

                            require_once dirname(__DIR__) . '/Models/SyncException.php';
                            SyncException::log(
                                $userId,
                                $cat,
                                'invoice',
                                strval($localId),
                                $inv['uuid'] ?? null,
                                $routeServerId ?: null,
                                $errText,
                                $inv
                            );

                            $mappings['errors'][] = [
                                'local_id' => $localId,
                                'type' => 'invoice',
                                'invoice_number' => $inv['invoice_number'] ?? 'Unknown',
                                'error' => 'Invoice Sync Failed: ' . $errText
                            ];
                            break; // Unrecoverable error, break out of retry loop
                        }
                    }
                }
            }

            // 4. Process Payments
            if (isset($payload['payments']) && is_array($payload['payments'])) {
                foreach ($payload['payments'] as $p) {
                    $localId = isset($p['local_id']) ? intval($p['local_id']) : 0;
                    try {
                        $this->db->beginTransaction();
                        
                        $custServerId = $getCustomerServerId(intval($p['customer_id']));
                        
                        // Validate customer ID on the server, fallback if not found
                        $this->db->query("SELECT id FROM customers WHERE id = :id");
                        $this->db->bind(':id', $custServerId);
                        $custRow = $this->db->single();
                        if (!$custRow) {
                            throw new Exception("Customer ID {$custServerId} not found on server. Cannot process payment.");
                        }

                    $localRouteId = intval($p['local_route_id'] ?? 0);
                    $serverRouteIdFromApp = intval($p['server_route_id'] ?? 0);
                    $routeUuid = $p['route_uuid'] ?? '';
                    $paymentDate = $p['created_at'] ?? null;
                    
                    $routeServerId = $resolveRouteId($serverRouteIdFromApp, $routeUuid, $localRouteId, $userId, $paymentDate);
                    
                    // Idempotency: Check if this payment was already synced via UUID or mobile_local_id and mobile_rep_id
                    $existingPmt = null;
                    if (!empty($p['uuid'])) {
                        $this->db->query("SELECT id, uuid, mobile_rep_id FROM pending_collections WHERE uuid = :uuid LIMIT 1");
                        $this->db->bind(':uuid', $p['uuid']);
                        $match = $this->db->single();
                        if ($match) {
                            if (intval($match->mobile_rep_id) === intval($userId)) {
                                $existingPmt = $match;
                            } else {
                                $this->logActivity('Sync Collision Avoided', 'Billing', "UUID collision on payment. Stripping UUID for new creation.", null);
                                $p['uuid'] = '';
                            }
                        }
                    }
                    if (!$existingPmt && $localId > 0) {
                        $this->db->query("SELECT id, uuid FROM pending_collections WHERE mobile_local_id = :mlid AND mobile_rep_id = :mrepid LIMIT 1");
                        $this->db->bind(':mlid', $localId);
                        $this->db->bind(':mrepid', $userId);
                        $existingPmt = $this->db->single();
                    }
                    
                    $serverId = 0;
                    $paymentUuid = $p['uuid'] ?? ($existingPmt ? $existingPmt->uuid : '');
                    
                    if ($existingPmt) {
                        $serverId = intval($existingPmt->id);
                        if (!empty($p['uuid']) && (empty($existingPmt->uuid) || $existingPmt->uuid !== $p['uuid'])) {
                            $this->db->query("UPDATE pending_collections SET uuid = :uuid WHERE id = :id");
                            $this->db->bind(':uuid', $p['uuid']);
                            $this->db->bind(':id', $serverId);
                            $this->db->execute();
                            $existingPmt->uuid = $p['uuid'];
                            $paymentUuid = $p['uuid'];
                        }
                    } else {
                        $this->db->query("INSERT INTO pending_collections (customer_id, route_id, payment_method, amount, bank_name, cheque_number, cheque_date, status, notes, mobile_local_id, mobile_rep_id, uuid, latitude, longitude) 
                                          VALUES (:customer_id, :route_id, :payment_method, :amount, :bank_name, :cheque_number, :cheque_date, 'Pending', 'Synced from mobile app', :mobile_local_id, :mobile_rep_id, :uuid, :latitude, :longitude)");
                        $this->db->bind(':customer_id', $custServerId);
                        $this->db->bind(':route_id', $routeServerId ?: null);
                        $this->db->bind(':payment_method', $p['payment_method']);
                        $this->db->bind(':amount', floatval($p['amount']));
                        $this->db->bind(':bank_name', $p['bank_name'] ?? null);
                        $this->db->bind(':cheque_number', $p['cheque_number'] ?? null);
                        $this->db->bind(':cheque_date', !empty($p['cheque_date']) ? $p['cheque_date'] : null);
                        $this->db->bind(':mobile_local_id', $localId > 0 ? $localId : null);
                        $this->db->bind(':mobile_rep_id', $userId);
                        $this->db->bind(':uuid', $p['uuid'] ?? null);
                        $this->db->bind(':latitude', isset($p['latitude']) ? floatval($p['latitude']) : null);
                        $this->db->bind(':longitude', isset($p['longitude']) ? floatval($p['longitude']) : null);
                        $this->db->execute();
                        
                        $serverId = intval($this->db->lastInsertId());
                        $this->logActivity('Record Collection', 'Billing', "Recorded payment collection Rs: " . number_format(floatval($p['amount']), 2) . " for Customer ID {$custServerId} via mobile sync");
                    }
                    
                    $mappings['payments'][] = [
                        'local_id' => $localId,
                        'server_id' => $serverId,
                        'uuid' => $paymentUuid
                    ];
                        $this->db->commit();
                    } catch (Exception $e) {
                        $this->db->rollBack();
                        
                        // Handle Duplicate Payment Entry on Retry idempotently
                        if ($e instanceof PDOException && $e->getCode() == '23000') {
                            $this->db->query("SELECT id, uuid FROM pending_collections WHERE (uuid = :uuid AND :uuid != '') OR (mobile_local_id = :mlid AND mobile_rep_id = :mrepid) LIMIT 1");
                            $this->db->bind(':uuid', $p['uuid'] ?? '');
                            $this->db->bind(':mlid', $localId);
                            $this->db->bind(':mrepid', $userId);
                            $dupPmt = $this->db->single();
                            if ($dupPmt) {
                                $mappings['payments'][] = [
                                    'local_id' => $localId,
                                    'server_id' => intval($dupPmt->id),
                                    'uuid' => $dupPmt->uuid ?? ($p['uuid'] ?? '')
                                ];
                                $this->logActivity('Sync Retry Matched', 'Billing', "Resolved payment collection idempotently after duplicate entry constraint.", $dupPmt->id);
                                continue; // Idempotently resolved
                            }
                        }

                        $errText = $e->getMessage();
                        $cat = 'other';
                        if (strpos($errText, 'Customer') !== false) {
                            $cat = 'unknown_customer';
                        } elseif (strpos($errText, 'Route') !== false) {
                            $cat = 'route_not_found';
                        } elseif (strpos($errText, 'duplicate') !== false || strpos($errText, 'Duplicate') !== false) {
                            $cat = 'duplicate_event';
                        } elseif (strpos($errText, 'Accounting') !== false || strpos($errText, 'COA') !== false) {
                            $cat = 'coa_not_configured';
                        }

                        require_once dirname(__DIR__) . '/Models/SyncException.php';
                        SyncException::log(
                            $userId,
                            $cat,
                            'payment',
                            strval($localId),
                            $p['uuid'] ?? null,
                            $routeServerId ?: null,
                            $errText,
                            $p
                        );

                        $mappings['errors'][] = [
                            'local_id' => $localId,
                            'type' => 'payment',
                            'error' => 'Payment Sync Failed: ' . $errText
                        ];
                    }
                }
            }

            // 5. Process Unproductive Visits
            if (isset($payload['unproductive_visits']) && is_array($payload['unproductive_visits'])) {
                require_once dirname(__DIR__) . '/Models/UnproductiveVisit.php';
                foreach ($payload['unproductive_visits'] as $uv) {
                    $uuid = $uv['uuid'] ?? null;
                    if (empty($uuid)) continue;
                    
                    try {
                        $this->db->beginTransaction();

                        $custServerId = $getCustomerServerId(intval($uv['customer_id']));
                    $localRouteId = intval($uv['local_route_id'] ?? 0);
                    $serverRouteIdFromApp = intval($uv['server_route_id'] ?? 0);
                    $visitTime = $uv['visit_time'] ?? date('Y-m-d H:i:s');

                    $routeServerId = $resolveRouteId($serverRouteIdFromApp, '', $localRouteId, $userId, $visitTime);

                    $insertId = \App\Models\UnproductiveVisit::createOrUpdate([
                        'uuid' => $uuid,
                        'rep_user_id' => $userId,
                        'rep_route_id' => $routeServerId ?: null,
                        'customer_id' => $custServerId,
                        'reason' => $uv['reason'] ?? 'Other',
                        'custom_reason' => $uv['custom_reason'] ?? '',
                        'latitude' => isset($uv['latitude']) && $uv['latitude'] !== null ? floatval($uv['latitude']) : null,
                        'longitude' => isset($uv['longitude']) && $uv['longitude'] !== null ? floatval($uv['longitude']) : null,
                        'visit_time' => $visitTime
                    ]);

                    $mappings['unproductive_visits'][] = [
                        'uuid' => $uuid,
                        'server_id' => $insertId
                    ];
                        $this->db->commit();
                    } catch (Exception $e) {
                        $this->db->rollBack();
                        $mappings['errors'][] = [
                            'uuid' => $uuid,
                            'type' => 'unproductive_visit',
                            'error' => 'Unproductive Visit Sync Failed: ' . $e->getMessage()
                        ];
                    }
                }
            }

            $hasErrors = !empty($mappings['errors']);
            $hasSuccesses = (!empty($mappings['customers']) || !empty($mappings['routes']) || !empty($mappings['invoices']) || !empty($mappings['payments']) || !empty($mappings['unproductive_visits']));
            $errorsCount = count($mappings['errors']);

            if (!$hasErrors) {
                $syncStatus = 'success';
                $isOverallSuccess = true;
            } elseif ($hasSuccesses) {
                $syncStatus = 'partial_success';
                $isOverallSuccess = true;
                $this->logActivity('Sync Warning', 'Billing', "SyncPush for User {$userId} finished with {$errorsCount} error(s).", null);
            } else {
                $syncStatus = 'error';
                $isOverallSuccess = false;
                $this->logActivity('Sync Error', 'Billing', "SyncPush for User {$userId} failed completely ({$errorsCount} error(s)).", null);
            }

            $responsePayload = [
                'success' => $isOverallSuccess,
                'status' => $syncStatus,
                'errors_count' => $errorsCount,
                'mappings' => $mappings
            ];

            // Record sync batch in DB table
            try {
                $this->db->query("CREATE TABLE IF NOT EXISTS mobile_sync_batches (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    batch_uuid VARCHAR(100) NULL,
                    idempotency_key VARCHAR(100) NULL,
                    customers_count INT DEFAULT 0,
                    routes_count INT DEFAULT 0,
                    invoices_count INT DEFAULT 0,
                    payments_count INT DEFAULT 0,
                    errors_count INT DEFAULT 0,
                    status VARCHAR(50) NOT NULL DEFAULT 'success',
                    details LONGTEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_user_id (user_id),
                    KEY idx_batch_uuid (batch_uuid)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                $this->db->execute();

                $this->db->query("INSERT INTO mobile_sync_batches (user_id, batch_uuid, idempotency_key, customers_count, routes_count, invoices_count, payments_count, errors_count, status, details) 
                                  VALUES (:uid, :uuid, :idemp, :c_cnt, :r_cnt, :i_cnt, :p_cnt, :err_cnt, :status, :details)");
                $this->db->bind(':uid', $userId);
                $this->db->bind(':uuid', $batchUuid);
                $this->db->bind(':idemp', $batchUuid);
                $this->db->bind(':c_cnt', $customersCount);
                $this->db->bind(':r_cnt', $routesCount);
                $this->db->bind(':i_cnt', $invoicesCount);
                $this->db->bind(':p_cnt', $paymentsCount);
                $this->db->bind(':err_cnt', $errorsCount);
                $this->db->bind(':status', $syncStatus);
                $this->db->bind(':details', json_encode($responsePayload));
                $this->db->execute();
            } catch (Exception $e) {
                error_log("Failed to record mobile_sync_batch: " . $e->getMessage());
            }

            echo json_encode($responsePayload);
            exit;
    }

    public function sync_verify() {
        header('Content-Type: application/json');
        
        $userId = 0;
        if (isset($_SERVER['HTTP_X_USER_ID'])) {
            $userId = intval($_SERVER['HTTP_X_USER_ID']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['X-User-ID'])) {
                $userId = intval($headers['X-User-ID']);
            } elseif (isset($headers['x-user-id'])) {
                $userId = intval($headers['x-user-id']);
            }
        }
        
        $json = file_get_contents('php://input');
        $payload = json_decode($json, true);
        
        if ($userId <= 0 && $payload && isset($payload['user_id'])) {
            $userId = intval($payload['user_id']);
        }
        
        if ($userId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Missing or invalid user ID.']);
            exit;
        }

        // Validate that user exists in database and is active
        $this->db->query("SELECT id, status FROM users WHERE id = :id");
        $this->db->bind(':id', $userId);
        $userRow = $this->db->single();
        if (!$userRow) {
            echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'Unauthorized: User ID does not exist on server.']);
            exit;
        }
        if (isset($userRow->status) && strtolower($userRow->status) !== 'active') {
            echo json_encode(['success' => false, 'unauthorized' => true, 'message' => 'Unauthorized: User account is blocked/inactive.']);
            exit;
        }

        if (!$payload || !isset($payload['uuids']) || !is_array($payload['uuids'])) {
            echo json_encode(['success' => false, 'message' => 'Missing UUIDs list.']);
            exit;
        }

        $results = [];
        foreach ($payload['uuids'] as $item) {
            $uuid = $item['uuid'] ?? '';
            $type = $item['type'] ?? ''; // 'invoice', 'payment', 'route', 'customer'
            
            if (empty($uuid) || empty($type)) continue;

            $exists = false;
            $serverId = 0;

            try {
                if ($type === 'invoice') {
                    $this->db->query("SELECT id FROM invoices WHERE uuid = :uuid LIMIT 1");
                    $this->db->bind(':uuid', $uuid);
                    $row = $this->db->single();
                    if ($row) {
                        $exists = true;
                        $serverId = intval($row->id);
                    }
                } elseif ($type === 'payment') {
                    $this->db->query("SELECT id FROM pending_collections WHERE uuid = :uuid LIMIT 1");
                    $this->db->bind(':uuid', $uuid);
                    $row = $this->db->single();
                    if ($row) {
                        $exists = true;
                        $serverId = intval($row->id);
                    }
                } elseif ($type === 'route') {
                    $this->db->query("SELECT id FROM rep_daily_routes WHERE uuid = :uuid LIMIT 1");
                    $this->db->bind(':uuid', $uuid);
                    $row = $this->db->single();
                    if ($row) {
                        $exists = true;
                        $serverId = intval($row->id);
                    }
                } elseif ($type === 'customer') {
                    $this->db->query("SELECT id FROM customers WHERE uuid = :uuid LIMIT 1");
                    $this->db->bind(':uuid', $uuid);
                    $row = $this->db->single();
                    if ($row) {
                        $exists = true;
                        $serverId = intval($row->id);
                    }
                }
            } catch (Exception $e) {
                // query failed or table column doesn't exist
            }

            $results[] = [
                'uuid' => $uuid,
                'type' => $type,
                'verified' => $exists,
                'server_id' => $serverId
            ];
        }

        echo json_encode([
            'success' => true,
            'results' => $results
        ]);
        exit;
    }

    public function api_logout() {
        header('Content-Type: application/json');
        
        $json = file_get_contents('php://input');
        $data = json_decode($json, true);
        
        $userId = isset($data['user_id']) ? intval($data['user_id']) : 0;
        
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        if (isset($_SESSION['username'])) {
            $this->logActivity('API Logout', 'Auth', "User '{$_SESSION['username']}' logged out via API.", $_SESSION['user_id'] ?? $userId);
        } else if ($userId > 0) {
            $this->logActivity('API Logout', 'Auth', "User ID {$userId} logged out via API.", $userId);
        }
        
        unset($_SESSION['user_id']);
        unset($_SESSION['username']);
        unset($_SESSION['role']);
        session_destroy();
        
        echo json_encode(['success' => true, 'message' => 'Logged out successfully on server.']);
        exit;
    }

    public function api_get_route_history() {
        header('Content-Type: application/json');
        
        $userId = 0;
        if (isset($_SERVER['HTTP_X_USER_ID'])) {
            $userId = intval($_SERVER['HTTP_X_USER_ID']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['X-User-ID'])) {
                $userId = intval($headers['X-User-ID']);
            } elseif (isset($headers['x-user-id'])) {
                $userId = intval($headers['x-user-id']);
            }
        }
        if ($userId <= 0 && isset($_GET['user_id'])) {
            $userId = intval($_GET['user_id']);
        }

        if ($userId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Missing or invalid user ID.']);
            exit;
        }

        // Validate user is active
        $this->db->query("SELECT id FROM users WHERE id = :id AND (status = 'active' OR status = 'Active' OR status IS NULL)");
        $this->db->bind(':id', $userId);
        if (!$this->db->single()) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized or inactive user.']);
            exit;
        }

        // Parameters
        $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
        $limit = isset($_GET['limit']) ? max(1, intval($_GET['limit'])) : 10;
        $offset = ($page - 1) * $limit;
        
        $search = isset($_GET['search']) ? trim($_GET['search']) : '';
        $startDate = isset($_GET['start_date']) ? trim($_GET['start_date']) : '';
        $endDate = isset($_GET['end_date']) ? trim($_GET['end_date']) : '';

        // Build WHERE clause
        $where = "WHERE r.user_id = :user_id AND r.status != 'Bound' AND r.status != 'Bound Into Route'";
        $binds = [':user_id' => $userId];

        if ($search !== '') {
            $where .= " AND (r.route_name LIKE :search 
                        OR r.id IN (SELECT DISTINCT rep_route_id FROM invoices inv JOIN customers cust ON inv.customer_id = cust.id WHERE cust.name LIKE :search_cust AND inv.status != 'Voided'))";
            $binds[':search'] = '%' . $search . '%';
            $binds[':search_cust'] = '%' . $search . '%';
        }

        if ($startDate !== '') {
            $where .= " AND DATE(r.start_time) >= :start_date";
            $binds[':start_date'] = $startDate;
        }

        if ($endDate !== '') {
            $where .= " AND DATE(r.start_time) <= :end_date";
            $binds[':end_date'] = $endDate;
        }

        // Count total
        $this->db->query("SELECT COUNT(DISTINCT r.id) as total FROM rep_daily_routes r $where");
        foreach ($binds as $key => $val) {
            $this->db->bind($key, $val);
        }
        $totalRow = $this->db->single();
        $totalRecords = $totalRow ? intval($totalRow->total) : 0;
        $totalPages = ceil($totalRecords / $limit);

        // Fetch paginated
        $sql = "SELECT r.id, r.route_name, r.start_time, r.end_time, r.start_meter, r.end_meter, r.status,
                       (SELECT COUNT(*) FROM invoices WHERE rep_route_id = r.id AND status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')) as total_bills,
                       (SELECT COALESCE(SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)), 0) FROM invoices WHERE rep_route_id = r.id AND status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')) as total_sales
                FROM rep_daily_routes r
                $where
                ORDER BY r.start_time DESC, r.id DESC
                LIMIT :limit OFFSET :offset";
        
        $this->db->query($sql);
        foreach ($binds as $key => $val) {
            $this->db->bind($key, $val);
        }
        $this->db->bind(':limit', $limit);
        $this->db->bind(':offset', $offset);
        
        $routes = $this->db->resultSet();

        echo json_encode([
            'success' => true,
            'data' => $routes ?: [],
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total_records' => $totalRecords,
                'total_pages' => $totalPages
            ]
        ]);
        exit;
    }

    public function api_get_performance_analytics() {
        header('Content-Type: application/json');
        
        $userId = 0;
        if (isset($_SERVER['HTTP_X_USER_ID'])) {
            $userId = intval($_SERVER['HTTP_X_USER_ID']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['X-User-ID'])) {
                $userId = intval($headers['X-User-ID']);
            } elseif (isset($headers['x-user-id'])) {
                $userId = intval($headers['x-user-id']);
            }
        }
        if ($userId <= 0 && isset($_GET['user_id'])) {
            $userId = intval($_GET['user_id']);
        }

        if ($userId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Missing or invalid user ID.']);
            exit;
        }

        // Validate user is active
        $this->db->query("SELECT id FROM users WHERE id = :id AND (status = 'active' OR status = 'Active' OR status IS NULL)");
        $this->db->bind(':id', $userId);
        if (!$this->db->single()) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized or inactive user.']);
            exit;
        }

        $startDate = isset($_GET['start_date']) && !empty($_GET['start_date']) ? $_GET['start_date'] : date('Y-m-01');
        $endDate   = isset($_GET['end_date']) && !empty($_GET['end_date'])   ? $_GET['end_date']   : date('Y-m-d');

        try {
            $perfModel = $this->model('RepPerformance');
            $perfData = $perfModel->calculatePerformance($userId, $startDate, $endDate);
            echo json_encode([
                'success' => true,
                'data' => $perfData,
                'period' => [
                    'start_date' => $startDate,
                    'end_date' => $endDate
                ]
            ]);
        } catch (Exception $e) {
            echo json_encode([
                'success' => false,
                'message' => 'Error calculating performance: ' . $e->getMessage()
            ]);
        }
        exit;
    }

    public function api_route_details() {
        header('Content-Type: application/json');
        
        $userId = 0;
        if (isset($_SERVER['HTTP_X_USER_ID'])) {
            $userId = intval($_SERVER['HTTP_X_USER_ID']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['X-User-ID'])) {
                $userId = intval($headers['X-User-ID']);
            } elseif (isset($headers['x-user-id'])) {
                $userId = intval($headers['x-user-id']);
            }
        }
        if ($userId <= 0 && isset($_GET['user_id'])) {
            $userId = intval($_GET['user_id']);
        }

        $routeId = isset($_GET['route_id']) ? intval($_GET['route_id']) : 0;

        if ($userId <= 0 || $routeId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Missing user ID or route ID.']);
            exit;
        }

        // Fetch route details and verify owner
        $this->db->query("SELECT id, route_name, start_time, end_time, start_meter, end_meter, status 
                          FROM rep_daily_routes 
                          WHERE id = :id AND user_id = :uid");
        $this->db->bind(':id', $routeId);
        $this->db->bind(':uid', $userId);
        $route = $this->db->single();

        if (!$route) {
            echo json_encode(['success' => false, 'message' => 'Route not found or access denied.']);
            exit;
        }

        // Calculate statistics
        // Cash collections
        $this->db->query("SELECT 
            (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE rep_route_id = :rid1 AND status = 'Active' AND payment_method = 'Cash') +
            (SELECT COALESCE(SUM(amount), 0) FROM pending_collections WHERE route_id = :rid2 AND status = 'Pending' AND payment_method = 'Cash') as cash_collections");
        $this->db->bind(':rid1', $routeId);
        $this->db->bind(':rid2', $routeId);
        $cashRow = $this->db->single();
        $cashCollections = $cashRow ? floatval($cashRow->cash_collections) : 0.0;

        // Cheque collections
        $this->db->query("SELECT 
            (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE rep_route_id = :rid1 AND status = 'Active' AND payment_method = 'Cheque') +
            (SELECT COALESCE(SUM(amount), 0) FROM pending_collections WHERE route_id = :rid2 AND status = 'Pending' AND payment_method = 'Cheque') as cheque_collections");
        $this->db->bind(':rid1', $routeId);
        $this->db->bind(':rid2', $routeId);
        $chequeRow = $this->db->single();
        $chequeCollections = $chequeRow ? floatval($chequeRow->cheque_collections) : 0.0;

        // Bank collections
        $this->db->query("SELECT 
            (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE rep_route_id = :rid1 AND status = 'Active' AND payment_method = 'Bank Transfer') +
            (SELECT COALESCE(SUM(amount), 0) FROM pending_collections WHERE route_id = :rid2 AND status = 'Pending' AND payment_method = 'Bank Transfer') as bank_collections");
        $this->db->bind(':rid1', $routeId);
        $this->db->bind(':rid2', $routeId);
        $bankRow = $this->db->single();
        $bankCollections = $bankRow ? floatval($bankRow->bank_collections) : 0.0;

        $totalCollections = $cashCollections + $chequeCollections + $bankCollections;

        // Fetch bills
        $this->db->query("SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.global_discount_val, i.global_discount_type, i.tax_amount, i.status, i.customer_id,
                                 c.name as customer_name, CONCAT('CUST-', c.id) as customer_code,
                                 pt.name as payment_term_name,
                                 COALESCE((SELECT SUM(amount) FROM customer_payment_allocations WHERE invoice_id = i.id AND is_reversed = 0), 0) as paid_amount,
                                 COALESCE((SELECT GROUP_CONCAT(DISTINCT cp.payment_method SEPARATOR ', ') FROM customer_payment_allocations cpa JOIN customer_payments cp ON cpa.customer_payment_id = cp.id WHERE cpa.invoice_id = i.id AND cpa.is_reversed = 0), pt.name) as payment_method
                          FROM invoices i
                          JOIN customers c ON i.customer_id = c.id
                          LEFT JOIN payment_terms pt ON i.payment_term_id = pt.id
                          WHERE i.rep_route_id = :rid AND i.status != 'Voided'
                          ORDER BY i.created_at ASC, i.id ASC");
        $this->db->bind(':rid', $routeId);
        $rawBills = $this->db->resultSet() ?: [];

        $bills = [];
        foreach ($rawBills as $bill) {
            $discountVal = floatval($bill->global_discount_val);
            if ($bill->global_discount_type === '%') {
                $discountVal = floatval($bill->total_amount) * $discountVal / 100;
            }
            $grandTotal = floatval($bill->total_amount) - $discountVal + floatval($bill->tax_amount);

            // Fetch pending collections for this customer on this route
            $this->db->query("SELECT COALESCE(SUM(amount), 0) as pending_amt, payment_method 
                              FROM pending_collections 
                              WHERE route_id = :rid AND customer_id = :cid AND status = 'Pending' 
                              GROUP BY payment_method");
            $this->db->bind(':rid', $routeId);
            $this->db->bind(':cid', $bill->customer_id);
            $pendingRows = $this->db->resultSet() ?: [];

            $pendingAmt = 0;
            $pendingMethods = [];
            foreach ($pendingRows as $pr) {
                $pendingAmt += floatval($pr->pending_amt);
                $pendingMethods[] = $pr->payment_method;
            }

            $totalPaid = floatval($bill->paid_amount) + $pendingAmt;
            if ($totalPaid > $grandTotal) {
                $totalPaid = $grandTotal;
            }

            $method = $bill->payment_method;
            if (!empty($pendingMethods)) {
                if ($method === $bill->payment_term_name || empty($method)) {
                    $method = implode(', ', array_unique($pendingMethods));
                }
            }

            $bills[] = [
                'id' => intval($bill->id),
                'invoice_number' => $bill->invoice_number,
                'invoice_date' => $bill->invoice_date,
                'customer_name' => $bill->customer_name,
                'customer_code' => $bill->customer_code,
                'total_amount' => $grandTotal,
                'paid_amount' => $totalPaid,
                'balance' => max(0.0, $grandTotal - $totalPaid),
                'payment_method' => $method ?: 'Credit',
                'status' => $bill->status
            ];
        }

        // Calculate route sales total
        $totalSales = 0.0;
        foreach ($bills as $b) {
            $totalSales += $b['total_amount'];
        }

        echo json_encode([
            'success' => true,
            'route' => [
                'id' => intval($route->id),
                'route_name' => $route->route_name,
                'start_time' => $route->start_time,
                'end_time' => $route->end_time,
                'start_meter' => floatval($route->start_meter),
                'end_meter' => $route->end_meter !== null ? floatval($route->end_meter) : null,
                'status' => $route->status,
                'total_bills' => count($bills),
                'total_sales' => $totalSales,
                'cash_collections' => $cashCollections,
                'cheque_collections' => $chequeCollections,
                'bank_collections' => $bankCollections,
                'total_collections' => $totalCollections
            ],
            'bills' => $bills
        ]);
        exit;
    }

    public function api_invoice_details() {
        header('Content-Type: application/json');
        
        $userId = 0;
        if (isset($_SERVER['HTTP_X_USER_ID'])) {
            $userId = intval($_SERVER['HTTP_X_USER_ID']);
        } elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['X-User-ID'])) {
                $userId = intval($headers['X-User-ID']);
            } elseif (isset($headers['x-user-id'])) {
                $userId = intval($headers['x-user-id']);
            }
        }
        if ($userId <= 0 && isset($_GET['user_id'])) {
            $userId = intval($_GET['user_id']);
        }

        $invoiceId = isset($_GET['invoice_id']) ? intval($_GET['invoice_id']) : 0;

        if ($userId <= 0 || $invoiceId <= 0) {
            echo json_encode(['success' => false, 'message' => 'Missing user ID or invoice ID.']);
            exit;
        }

        // Fetch invoice with security check: must belong to user or route owned by user
        $sql = "SELECT i.*, 
                       c.name as customer_name, CONCAT('CUST-', c.id) as customer_code, c.address as customer_address, c.phone as customer_phone,
                       r.route_name,
                       COALESCE(e.first_name, u.username) as rep_first_name, COALESCE(e.last_name, '') as rep_last_name,
                       pt.name as payment_term_name
                FROM invoices i
                JOIN customers c ON i.customer_id = c.id
                LEFT JOIN rep_daily_routes r ON i.rep_route_id = r.id
                LEFT JOIN users u ON i.created_by = u.id
                LEFT JOIN employees e ON (u.employee_id = e.id OR (u.email IS NOT NULL AND u.email != '' AND u.email = e.email))
                LEFT JOIN payment_terms pt ON i.payment_term_id = pt.id
                WHERE i.id = :invoice_id
                  AND (i.created_by = :uid1 OR i.rep_route_id IN (SELECT id FROM rep_daily_routes WHERE user_id = :uid2))";
        
        $this->db->query($sql);
        $this->db->bind(':invoice_id', $invoiceId);
        $this->db->bind(':uid1', $userId);
        $this->db->bind(':uid2', $userId);
        $invoice = $this->db->single();

        if (!$invoice) {
            echo json_encode(['success' => false, 'message' => 'Invoice not found or access denied.']);
            exit;
        }

        // Fetch invoice items
        $this->db->query("SELECT ii.description as item_name, ii.quantity, ii.unit_price, ii.discount_value, ii.discount_type, ii.total,
                                 it.item_code
                          FROM invoice_items ii
                          LEFT JOIN items it ON ii.item_id = it.id
                          WHERE ii.invoice_id = :invoice_id");
        $this->db->bind(':invoice_id', $invoiceId);
        $items = $this->db->resultSet() ?: [];

        // Fetch payments made (both finalized allocations AND pending collections on this route for this customer)
        $this->db->query("SELECT cp.payment_date as date, cp.payment_method, cp.reference, cp.notes, cpa.amount
                          FROM customer_payment_allocations cpa
                          JOIN customer_payments cp ON cpa.customer_payment_id = cp.id
                          WHERE cpa.invoice_id = :invoice_id AND cpa.is_reversed = 0");
        $this->db->bind(':invoice_id', $invoiceId);
        $finalizedPayments = $this->db->resultSet() ?: [];

        $payments = [];
        $allocatedSum = 0.0;
        foreach ($finalizedPayments as $p) {
            $allocatedSum += floatval($p->amount);
            $payments[] = [
                'date' => $p->date,
                'method' => $p->payment_method,
                'reference' => $p->reference ?: '-',
                'notes' => $p->notes ?: '',
                'amount' => floatval($p->amount),
                'status' => 'Finalized'
            ];
        }

        // Fetch pending collections for the route and customer if route is set
        if ($invoice->rep_route_id) {
            $this->db->query("SELECT created_at as date, payment_method, cheque_number as reference, notes, amount
                              FROM pending_collections
                              WHERE route_id = :rid AND customer_id = :cid AND status = 'Pending'");
            $this->db->bind(':rid', $invoice->rep_route_id);
            $this->db->bind(':cid', $invoice->customer_id);
            $pendingCollections = $this->db->resultSet() ?: [];

            foreach ($pendingCollections as $pc) {
                $allocatedSum += floatval($pc->amount);
                $payments[] = [
                    'date' => $pc->date,
                    'method' => $pc->payment_method,
                    'reference' => $pc->reference ?: '-',
                    'notes' => $pc->notes ?: '',
                    'amount' => floatval($pc->amount),
                    'status' => 'Pending Verification'
                ];
            }
        }

        // Calculate Totals
        $subtotal = floatval($invoice->total_amount);
        $discountVal = floatval($invoice->global_discount_val);
        if ($invoice->global_discount_type === '%') {
            $discountVal = $subtotal * $discountVal / 100;
        }
        $tax = floatval($invoice->tax_amount);
        $grandTotal = $subtotal - $discountVal + $tax;

        // Cap allocated sum at grand total
        if ($allocatedSum > $grandTotal) {
            $allocatedSum = $grandTotal;
        }

        $balance = max(0.0, $grandTotal - $allocatedSum);

        // Determine main payment method string for display
        $methodsList = [];
        foreach ($payments as $p) {
            $methodsList[] = $p['method'];
        }
        $paymentMethodStr = !empty($methodsList) ? implode(', ', array_unique($methodsList)) : ($invoice->payment_term_name ?: 'Credit');

        echo json_encode([
            'success' => true,
            'invoice' => [
                'id' => intval($invoice->id),
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date,
                'customer_name' => $invoice->customer_name,
                'customer_code' => $invoice->customer_code,
                'customer_address' => $invoice->customer_address,
                'customer_phone' => $invoice->customer_phone,
                'route_name' => $invoice->route_name ?: 'Direct Sale',
                'rep_name' => trim($invoice->rep_first_name . ' ' . $invoice->rep_last_name),
                'payment_method' => $paymentMethodStr,
                'status' => $invoice->status,
                'subtotal' => $subtotal,
                'discount' => $discountVal,
                'discount_val' => floatval($invoice->global_discount_val),
                'discount_type' => $invoice->global_discount_type,
                'tax' => $tax,
                'grand_total' => $grandTotal,
                'paid_amount' => $allocatedSum,
                'balance' => $balance,
                'notes' => $invoice->notes ?: '',
                'latitude' => $invoice->latitude !== null ? floatval($invoice->latitude) : null,
                'longitude' => $invoice->longitude !== null ? floatval($invoice->longitude) : null,
                'created_at' => $invoice->created_at
            ],
            'items' => $items,
            'payments' => $payments
        ]);
        exit;
    }

    public function api_get_customer_profile() {
        header('Content-Type: application/json');

        try {
            $userId = $this->validate_api_token();
            if ($userId <= 0 && isset($_GET['user_id'])) {
                $userId = intval($_GET['user_id']);
            }
            if ($userId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Unauthorized or invalid token.']);
                exit;
            }

            $customerId = isset($_GET['customer_id']) ? intval($_GET['customer_id']) : (isset($_POST['customer_id']) ? intval($_POST['customer_id']) : 0);
            if ($customerId <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid customer ID.']);
                exit;
            }

            $customer = $this->customerModel->getCustomerById($customerId);
            if (!$customer) {
                echo json_encode(['success' => false, 'message' => 'Customer not found.']);
                exit;
            }

            $stats = $this->customerModel->getCustomerStats($customerId);
            $ledgerRaw = $this->customerModel->getActivityLedger($customerId);

            $ledger = [];
            if (is_array($ledgerRaw)) {
                foreach ($ledgerRaw as $row) {
                    $ledger[] = [
                        'type' => $row->type,
                        'id' => intval($row->id),
                        'ref' => $row->ref,
                        'date' => $row->date,
                        'debit' => floatval($row->debit),
                        'credit' => floatval($row->credit),
                        'balance' => floatval($row->balance ?? 0),
                        'created_at' => $row->created_at ?? ''
                    ];
                }
            }

            echo json_encode([
                'success' => true,
                'customer' => [
                    'id' => intval($customer->id),
                    'name' => $customer->name,
                    'email' => $customer->email ?: '',
                    'phone' => $customer->phone ?: '',
                    'whatsapp' => $customer->whatsapp ?: '',
                    'address' => $customer->address ?: '',
                    'territory' => $customer->territory ?: '',
                    'mca_name' => $customer->mca_name ?: '',
                    'credit_limit' => floatval($customer->credit_limit),
                    'vat_number' => $customer->vat_number ?: '',
                    'status' => $customer->status ?: 'Active',
                    'customer_type' => $customer->customer_type ?: 'Standard',
                    'notes' => $customer->notes ?: '',
                    'latitude' => $customer->latitude !== null ? floatval($customer->latitude) : null,
                    'longitude' => $customer->longitude !== null ? floatval($customer->longitude) : null,
                    'created_at' => $customer->created_at ?: ''
                ],
                'stats' => [
                    'total_orders' => intval($stats->total_orders ?? 0),
                    'total_billed' => floatval($stats->total_billed ?? 0),
                    'total_paid' => floatval($stats->total_paid ?? 0),
                    'total_credited' => floatval($stats->total_credited ?? 0),
                    'opening_balance' => floatval($stats->opening_balance ?? 0),
                    'outstanding' => floatval($stats->outstanding ?? 0)
                ],
                'ledger' => $ledger
            ]);
            exit;
        } catch (Exception $e) {
            error_log("Error in api_get_customer_profile: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }

    /**
     * STAGE 1: Lightweight Stock Delta API for Mobile App
     * Returns only item_id, variation_id, and live quantity_on_hand.
     * Can filter by `since` timestamp or return all active stock.
     */
    public function live_stock_delta() {
        header('Content-Type: application/json');
        
        try {
            $since = '';
            if (isset($_GET['since'])) {
                $since = trim($_GET['since']);
            } elseif (isset($_GET['last_sync'])) {
                $since = trim($_GET['last_sync']);
            }

            $hasSince = !empty($since) && strtotime($since) !== false;
            
            // 1. Fetch Items stock delta
            if ($hasSince) {
                $this->db->query("
                    SELECT id, quantity_on_hand, status 
                    FROM items 
                    WHERE updated_at > :since
                ");
                $this->db->bind(':since', $since);
            } else {
                $this->db->query("
                    SELECT id, quantity_on_hand, status 
                    FROM items 
                    WHERE status != 'inactive' OR status IS NULL
                ");
            }
            $itemRows = $this->db->resultSet() ?: [];
            
            $items = [];
            $itemIds = [];
            foreach ($itemRows as $row) {
                $id = intval($row->id);
                $items[] = [
                    'id' => $id,
                    'qty' => intval($row->quantity_on_hand ?? 0),
                    'status' => $row->status ?? 'active'
                ];
                $itemIds[] = $id;
            }

            // 2. Fetch Variation Options stock delta in a single batched query
            $variations = [];
            if ($hasSince) {
                if (!empty($itemIds)) {
                    $idsPlaceholder = implode(',', $itemIds);
                    $this->db->query("
                        SELECT ivo.id, ivo.item_id, ivo.quantity_on_hand 
                        FROM item_variation_options ivo 
                        WHERE ivo.item_id IN ($idsPlaceholder)
                    ");
                    $varRows = $this->db->resultSet() ?: [];
                    foreach ($varRows as $v) {
                        $variations[] = [
                            'id' => intval($v->id),
                            'item_id' => intval($v->item_id),
                            'qty' => intval($v->quantity_on_hand ?? 0)
                        ];
                    }
                }
            } else {
                $this->db->query("
                    SELECT ivo.id, ivo.item_id, ivo.quantity_on_hand 
                    FROM item_variation_options ivo
                ");
                $varRows = $this->db->resultSet() ?: [];
                foreach ($varRows as $v) {
                    $variations[] = [
                        'id' => intval($v->id),
                        'item_id' => intval($v->item_id),
                        'qty' => intval($v->quantity_on_hand ?? 0)
                    ];
                }
            }

            echo json_encode([
                'success' => true,
                'server_time' => date('Y-m-d H:i:s'),
                'count_items' => count($items),
                'count_variations' => count($variations),
                'items' => $items,
                'variations' => $variations
            ]);
            exit;
        } catch (Exception $e) {
            error_log("Error in live_stock_delta: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }

    /**
     * STAGE 1: Quick Stock Check API (Pre-Checkout & Product Tile verification)
     * Validates live stock availability for specific requested cart items.
     */
    public function quick_stock_check() {
        header('Content-Type: application/json');

        try {
            $rawInput = file_get_contents('php://input');
            $payload = json_decode($rawInput, true);

            if (!$payload && isset($_POST['items'])) {
                $payload = ['items' => is_array($_POST['items']) ? $_POST['items'] : json_decode($_POST['items'], true)];
            }

            $requestedItems = $payload['items'] ?? [];
            if (empty($requestedItems) && isset($_GET['item_id'])) {
                $requestedItems = [[
                    'item_id' => intval($_GET['item_id']),
                    'var_id' => isset($_GET['var_id']) ? intval($_GET['var_id']) : null,
                    'qty' => isset($_GET['qty']) ? intval($_GET['qty']) : 1
                ]];
            }

            if (empty($requestedItems) || !is_array($requestedItems)) {
                echo json_encode(['success' => false, 'message' => 'No items provided for stock verification.']);
                exit;
            }

            // Extract item IDs and variation IDs for batched lookup (avoids N+1 queries)
            $itemIds = [];
            $varIds = [];
            foreach ($requestedItems as $req) {
                $iId = intval($req['item_id'] ?? $req['id'] ?? 0);
                $vId = (!empty($req['var_id']) && intval($req['var_id']) > 0) ? intval($req['var_id']) : null;
                if ($iId > 0) $itemIds[$iId] = true;
                if ($vId !== null && $vId > 0) $varIds[$vId] = true;
            }

            $itemStockMap = [];
            if (!empty($itemIds)) {
                $idsList = implode(',', array_keys($itemIds));
                $this->db->query("SELECT id, name, quantity_on_hand, status FROM items WHERE id IN ($idsList)");
                $rows = $this->db->resultSet() ?: [];
                foreach ($rows as $r) {
                    $itemStockMap[intval($r->id)] = [
                        'name' => $r->name,
                        'qty' => intval($r->quantity_on_hand ?? 0),
                        'status' => $r->status ?? 'active'
                    ];
                }
            }

            $varStockMap = [];
            if (!empty($varIds)) {
                $varList = implode(',', array_keys($varIds));
                $this->db->query("
                    SELECT ivo.id, ivo.item_id, ivo.quantity_on_hand, vv.value_name AS attribute
                    FROM item_variation_options ivo
                    LEFT JOIN variation_values vv ON ivo.variation_value_id = vv.id
                    WHERE ivo.id IN ($varList)
                ");
                $vRows = $this->db->resultSet() ?: [];
                foreach ($vRows as $vr) {
                    $varStockMap[intval($vr->id)] = [
                        'qty' => intval($vr->quantity_on_hand ?? 0),
                        'attribute' => $vr->attribute ?? ''
                    ];
                }
            }

            // Check availability for each requested item
            $allAvailable = true;
            $checkedItems = [];

            foreach ($requestedItems as $req) {
                $iId = intval($req['item_id'] ?? $req['id'] ?? 0);
                $vId = (!empty($req['var_id']) && intval($req['var_id']) > 0) ? intval($req['var_id']) : null;
                $reqQty = intval($req['qty'] ?? $req['quantity'] ?? 1);

                $itemName = $itemStockMap[$iId]['name'] ?? 'Item #' . $iId;
                $availableQty = 0;

                if ($vId !== null && isset($varStockMap[$vId])) {
                    $availableQty = $varStockMap[$vId]['qty'];
                    if (!empty($varStockMap[$vId]['attribute'])) {
                        $itemName .= ' (' . $varStockMap[$vId]['attribute'] . ')';
                    }
                } elseif (isset($itemStockMap[$iId])) {
                    $availableQty = $itemStockMap[$iId]['qty'];
                }

                $isSufficient = ($availableQty >= $reqQty);
                if (!$isSufficient) {
                    $allAvailable = false;
                }

                $checkedItems[] = [
                    'item_id' => $iId,
                    'var_id' => $vId,
                    'name' => $itemName,
                    'requested_qty' => $reqQty,
                    'available_qty' => $availableQty,
                    'shortage' => max(0, $reqQty - $availableQty),
                    'is_sufficient' => $isSufficient
                ];
            }

            echo json_encode([
                'success' => true,
                'all_available' => $allAvailable,
                'server_time' => date('Y-m-d H:i:s'),
                'items' => $checkedItems
            ]);
            exit;
        } catch (Exception $e) {
            error_log("Error in quick_stock_check: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'Server error: ' . $e->getMessage()]);
            exit;
        }
    }
}

