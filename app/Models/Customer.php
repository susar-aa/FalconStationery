<?php
class Customer {
    private $db;

    public function __construct() {
        $this->db = new Database();
        $this->selfHealSchema();
    }

    private function selfHealSchema() {
        static $healed = false;
        if ($healed) return;
        $healed = true;
        try {
            $this->db->query("SHOW COLUMNS FROM customers LIKE 'status'");
            if (!$this->db->single()) {
                $this->db->query("ALTER TABLE customers ADD COLUMN status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active' AFTER opening_balance_date");
                $this->db->execute();
            }
        } catch (Exception $e) {
            error_log("Customer selfHealSchema Error: " . $e->getMessage());
        }
    }

    public function getAllCustomers($activeOnly = false) {
        // Optimized to use pre-aggregated subqueries to prevent N+1 performance bottlenecks and memory exhaustion
        $sql = "
            SELECT c.*, m.name as mca_name,
                   u.username as created_by_username,
                   ru.username as reviewed_by_username,
                   (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0) - COALESCE(cn.total_credited, 0) + COALESCE(je_b.total_je_balance, 0)) AS outstanding_balance
            FROM customers c
            LEFT JOIN mca_areas m ON c.mca_id = m.id
            LEFT JOIN users u ON c.created_by_user_id = u.id
            LEFT JOIN users ru ON c.reviewed_by_user_id = ru.id
            LEFT JOIN (
                SELECT customer_id, 
                       SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as total_billed
                FROM invoices 
                WHERE status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')
                GROUP BY customer_id
            ) inv ON c.id = inv.customer_id
            LEFT JOIN (
                SELECT customer_id, SUM(amount) as total_paid
                FROM customer_payments 
                WHERE status = 'Active'
                GROUP BY customer_id
            ) pmt ON c.id = pmt.customer_id
            LEFT JOIN (
                SELECT customer_id, SUM(total_amount) as total_credited
                FROM credit_notes
                GROUP BY customer_id
            ) cn ON c.id = cn.customer_id
            LEFT JOIN (
                SELECT COALESCE(t.entity_id, je.entity_id) as customer_id, SUM(t.debit) - SUM(t.credit) as total_je_balance
                FROM transactions t
                JOIN journal_entries je ON t.journal_entry_id = je.id
                JOIN chart_of_accounts coa ON t.account_id = coa.id
                LEFT JOIN customer_payments cp ON cp.journal_entry_id = je.id
                LEFT JOIN invoices inv_je ON inv_je.journal_entry_id = je.id
                LEFT JOIN credit_notes cn_je ON cn_je.journal_entry_id = je.id
                WHERE (COALESCE(t.entity_type, je.entity_type) = 'Customer') 
                  AND je.status = 'Posted' 
                  AND coa.account_code = '1200' 
                  AND cp.id IS NULL
                  AND inv_je.id IS NULL
                  AND cn_je.id IS NULL
                  AND je.reference NOT LIKE 'INV-%'
                  AND je.reference NOT LIKE 'CN-%'
                  AND je.reference NOT LIKE 'MRN-%'
                GROUP BY COALESCE(t.entity_id, je.entity_id)
            ) je_b ON c.id = je_b.customer_id
        ";
        if ($activeOnly) {
            $sql .= " WHERE c.status = 'Active' ";
        }
        $sql .= " ORDER BY c.name ASC";

        $this->db->query($sql);
        return $this->db->resultSet();
    }

    public function getPaginatedCustomers($start = 0, $length = 25, $search = '', $route = '', $statusFilter = '', $accountStatus = '') {
        $where = [];
        $params = [];

        if (!empty($search)) {
            $where[] = "(c.name LIKE :search OR c.phone LIKE :search OR c.email LIKE :search OR c.address LIKE :search OR m.name LIKE :search OR c.territory LIKE :search OR c.id = :search_id)";
            $params[':search'] = '%' . $search . '%';
            $params[':search_id'] = is_numeric($search) ? intval($search) : 0;
        }

        if (!empty($route)) {
            $where[] = "(LOWER(m.name) = :route OR LOWER(c.territory) = :route)";
            $params[':route'] = strtolower($route);
        }

        if (!empty($accountStatus)) {
            if ($accountStatus === 'Active' || $accountStatus === 'Inactive') {
                $where[] = "c.status = :acc_status";
                $params[':acc_status'] = $accountStatus;
            } elseif ($accountStatus === 'New') {
                $where[] = "c.review_status = 'New'";
            }
        }

        $whereSql = !empty($where) ? ' WHERE ' . implode(' AND ', $where) : '';

        // Total records count
        $this->db->query("SELECT COUNT(*) as cnt FROM customers");
        $totalCount = intval($this->db->single()->cnt);

        // Filtered records count
        if (!empty($statusFilter)) {
            $countSql = "
                SELECT COUNT(*) as cnt FROM (
                    SELECT c.id, (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0) - COALESCE(cn.total_credited, 0) + COALESCE(je_b.total_je_balance, 0)) as bal
                    FROM customers c
                    LEFT JOIN mca_areas m ON c.mca_id = m.id
                    LEFT JOIN (
                        SELECT customer_id, 
                               SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as total_billed
                        FROM invoices 
                        WHERE status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')
                        GROUP BY customer_id
                    ) inv ON c.id = inv.customer_id
                    LEFT JOIN (
                        SELECT customer_id, SUM(amount) as total_paid
                        FROM customer_payments 
                        WHERE status = 'Active'
                        GROUP BY customer_id
                    ) pmt ON c.id = pmt.customer_id
                    LEFT JOIN (
                        SELECT customer_id, SUM(total_amount) as total_credited
                        FROM credit_notes
                        GROUP BY customer_id
                    ) cn ON c.id = cn.customer_id
                    LEFT JOIN (
                        SELECT COALESCE(t.entity_id, je.entity_id) as customer_id, SUM(t.debit) - SUM(t.credit) as total_je_balance
                        FROM transactions t
                        JOIN journal_entries je ON t.journal_entry_id = je.id
                        JOIN chart_of_accounts coa ON t.account_id = coa.id
                        LEFT JOIN customer_payments cp ON cp.journal_entry_id = je.id
                        LEFT JOIN invoices inv_je ON inv_je.journal_entry_id = je.id
                        LEFT JOIN credit_notes cn_je ON cn_je.journal_entry_id = je.id
                        WHERE (COALESCE(t.entity_type, je.entity_type) = 'Customer') 
                          AND je.status = 'Posted' 
                          AND coa.account_code = '1200' 
                          AND cp.id IS NULL
                          AND inv_je.id IS NULL
                          AND cn_je.id IS NULL
                          AND je.reference NOT LIKE 'INV-%'
                          AND je.reference NOT LIKE 'CN-%'
                          AND je.reference NOT LIKE 'MRN-%'
                        GROUP BY COALESCE(t.entity_id, je.entity_id)
                    ) je_b ON c.id = je_b.customer_id
                    " . $whereSql . "
                    HAVING " . ($statusFilter === 'owed' ? "bal > 0" : "bal <= 0") . "
                ) sub";
            $this->db->query($countSql);
            foreach ($params as $k => $v) {
                $this->db->bind($k, $v);
            }
            $filteredCount = intval($this->db->single()->cnt ?? 0);
        } else {
            $countSql = "SELECT COUNT(*) as cnt FROM customers c LEFT JOIN mca_areas m ON c.mca_id = m.id " . $whereSql;
            $this->db->query($countSql);
            foreach ($params as $k => $v) {
                $this->db->bind($k, $v);
            }
            $filteredCount = intval($this->db->single()->cnt);
        }

        // Main data query with pagination
        $sql = "
            SELECT c.*, m.name as mca_name,
                   u.username as created_by_username,
                   ru.username as reviewed_by_username,
                   (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0) - COALESCE(cn.total_credited, 0) + COALESCE(je_b.total_je_balance, 0)) AS outstanding_balance
            FROM customers c
            LEFT JOIN mca_areas m ON c.mca_id = m.id
            LEFT JOIN users u ON c.created_by_user_id = u.id
            LEFT JOIN users ru ON c.reviewed_by_user_id = ru.id
            LEFT JOIN (
                SELECT customer_id, 
                       SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as total_billed
                FROM invoices 
                WHERE status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')
                GROUP BY customer_id
            ) inv ON c.id = inv.customer_id
            LEFT JOIN (
                SELECT customer_id, SUM(amount) as total_paid
                FROM customer_payments 
                WHERE status = 'Active'
                GROUP BY customer_id
            ) pmt ON c.id = pmt.customer_id
            LEFT JOIN (
                SELECT customer_id, SUM(total_amount) as total_credited
                FROM credit_notes
                GROUP BY customer_id
            ) cn ON c.id = cn.customer_id
            LEFT JOIN (
                SELECT COALESCE(t.entity_id, je.entity_id) as customer_id, SUM(t.debit) - SUM(t.credit) as total_je_balance
                FROM transactions t
                JOIN journal_entries je ON t.journal_entry_id = je.id
                JOIN chart_of_accounts coa ON t.account_id = coa.id
                LEFT JOIN customer_payments cp ON cp.journal_entry_id = je.id
                LEFT JOIN invoices inv_je ON inv_je.journal_entry_id = je.id
                LEFT JOIN credit_notes cn_je ON cn_je.journal_entry_id = je.id
                WHERE (COALESCE(t.entity_type, je.entity_type) = 'Customer') 
                  AND je.status = 'Posted' 
                  AND coa.account_code = '1200' 
                  AND cp.id IS NULL
                  AND inv_je.id IS NULL
                  AND cn_je.id IS NULL
                  AND je.reference NOT LIKE 'INV-%'
                  AND je.reference NOT LIKE 'CN-%'
                  AND je.reference NOT LIKE 'MRN-%'
                GROUP BY COALESCE(t.entity_id, je.entity_id)
            ) je_b ON c.id = je_b.customer_id
            " . $whereSql;

        if ($statusFilter === 'owed') {
            $sql .= (!empty($whereSql) ? " AND " : " WHERE ") . " (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0) - COALESCE(cn.total_credited, 0) + COALESCE(je_b.total_je_balance, 0)) > 0 ";
        } elseif ($statusFilter === 'cleared') {
            $sql .= (!empty($whereSql) ? " AND " : " WHERE ") . " (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0) - COALESCE(cn.total_credited, 0) + COALESCE(je_b.total_je_balance, 0)) <= 0 ";
        }

        $sql .= " ORDER BY (CASE WHEN c.review_status = 'New' THEN 0 ELSE 1 END) ASC, c.id DESC LIMIT :limit OFFSET :offset";

        $this->db->query($sql);
        foreach ($params as $k => $v) {
            $this->db->bind($k, $v);
        }
        $this->db->bind(':limit', intval($length), PDO::PARAM_INT);
        $this->db->bind(':offset', intval($start), PDO::PARAM_INT);

        $rows = $this->db->resultSet();

        return [
            'total' => $totalCount,
            'filtered' => $filteredCount,
            'rows' => $rows
        ];
    }

    public function getCustomerSummaryStats() {
        $sql = "
            SELECT 
                (SELECT COUNT(*) FROM customers) AS total_customers,
                (
                    (SELECT COALESCE(SUM(opening_balance), 0) FROM customers)
                    + (SELECT COALESCE(SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)), 0) FROM invoices WHERE status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled'))
                    - (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE status = 'Active')
                    - (SELECT COALESCE(SUM(total_amount), 0) FROM credit_notes)
                ) AS total_outstanding
        ";
        $this->db->query($sql);
        $res = $this->db->single();

        // Count owed accounts efficiently
        $this->db->query("
            SELECT COUNT(*) as owed_count 
            FROM (
                SELECT c.id, 
                       (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0)) as bal
                FROM customers c
                LEFT JOIN (
                    SELECT customer_id, SUM(total_amount) as total_billed 
                    FROM invoices 
                    WHERE status NOT IN ('Voided', 'Cancelled') 
                    GROUP BY customer_id
                ) inv ON c.id = inv.customer_id
                LEFT JOIN (
                    SELECT customer_id, SUM(amount) as total_paid 
                    FROM customer_payments 
                    WHERE status = 'Active' 
                    GROUP BY customer_id
                ) pmt ON c.id = pmt.customer_id
                HAVING bal > 0
            ) sub
        ");
        $owedRes = $this->db->single();

        return [
            'total_customers' => intval($res->total_customers ?? 0),
            'total_outstanding' => floatval($res->total_outstanding ?? 0),
            'owed_customers_count' => intval($owedRes->owed_count ?? 0)
        ];
    }

    public function getActiveCustomers() {
        return $this->getAllCustomers(true);
    }

    public function getOutstandingCustomers($activeOnly = true) {
        // Optimized pre-aggregated query that only returns records with a non-zero balance to prevent memory exhaustion
        $sql = "
            SELECT c.id, c.name,
                   (c.opening_balance + COALESCE(inv.total_billed, 0) - COALESCE(pmt.total_paid, 0) - COALESCE(cn.total_credited, 0) + COALESCE(je_b.total_je_balance, 0)) AS outstanding_balance
            FROM customers c
            LEFT JOIN (
                SELECT customer_id, 
                       SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as total_billed
                FROM invoices 
                WHERE status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')
                GROUP BY customer_id
            ) inv ON c.id = inv.customer_id
            LEFT JOIN (
                SELECT customer_id, SUM(amount) as total_paid
                FROM customer_payments 
                WHERE status = 'Active'
                GROUP BY customer_id
            ) pmt ON c.id = pmt.customer_id
            LEFT JOIN (
                SELECT customer_id, SUM(total_amount) as total_credited
                FROM credit_notes
                GROUP BY customer_id
            ) cn ON c.id = cn.customer_id
            LEFT JOIN (
                SELECT COALESCE(t.entity_id, je.entity_id) as customer_id, SUM(t.debit) - SUM(t.credit) as total_je_balance
                FROM transactions t
                JOIN journal_entries je ON t.journal_entry_id = je.id
                JOIN chart_of_accounts coa ON t.account_id = coa.id
                LEFT JOIN customer_payments cp ON cp.journal_entry_id = je.id
                LEFT JOIN invoices inv_je ON inv_je.journal_entry_id = je.id
                LEFT JOIN credit_notes cn_je ON cn_je.journal_entry_id = je.id
                WHERE (COALESCE(t.entity_type, je.entity_type) = 'Customer') 
                  AND je.status = 'Posted' 
                  AND coa.account_code = '1200' 
                  AND cp.id IS NULL
                  AND inv_je.id IS NULL
                  AND cn_je.id IS NULL
                  AND je.reference NOT LIKE 'INV-%'
                  AND je.reference NOT LIKE 'CN-%'
                  AND je.reference NOT LIKE 'MRN-%'
                GROUP BY COALESCE(t.entity_id, je.entity_id)
            ) je_b ON c.id = je_b.customer_id
        ";
        if ($activeOnly) {
            $sql .= " WHERE c.status = 'Active' ";
        }
        $sql .= " HAVING outstanding_balance != 0 ORDER BY c.name ASC";

        $this->db->query($sql);
        return $this->db->resultSet();
    }


    public function getCustomerById($id) {
        $this->db->query("SELECT c.*, m.name as mca_name, u.username as created_by_username, ru.username as reviewed_by_username 
                          FROM customers c 
                          LEFT JOIN mca_areas m ON c.mca_id = m.id 
                          LEFT JOIN users u ON c.created_by_user_id = u.id
                          LEFT JOIN users ru ON c.reviewed_by_user_id = ru.id
                          WHERE c.id = :id");
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    public function getCustomerStats($id) {
        $this->db->query("SELECT opening_balance FROM customers WHERE id = :id");
        $this->db->bind(':id', $id);
        $custObj = $this->db->single();
        $opening = $custObj ? floatval($custObj->opening_balance) : 0.00;

        $this->db->query("
            SELECT 
                COUNT(id) as total_orders,
                COALESCE(SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)), 0) as total_billed
            FROM invoices WHERE customer_id = :id AND status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')
        ");
        $this->db->bind(':id', $id);
        $stats = $this->db->single();

        $this->db->query("SELECT COALESCE(SUM(amount), 0) as total_paid FROM customer_payments WHERE customer_id = :id AND status = 'Active'");
        $this->db->bind(':id', $id);
        $paid = $this->db->single();
        
        $this->db->query("SELECT COALESCE(SUM(total_amount), 0) as total_credited FROM credit_notes WHERE customer_id = :id");
        $this->db->bind(':id', $id);
        $credited = $this->db->single();

        $this->db->query("SELECT COALESCE(SUM(t.debit) - SUM(t.credit), 0) as total_je_balance 
                          FROM transactions t 
                          JOIN journal_entries je ON t.journal_entry_id = je.id 
                          JOIN chart_of_accounts coa ON t.account_id = coa.id 
                          LEFT JOIN customer_payments cp ON cp.journal_entry_id = je.id
                          LEFT JOIN invoices inv_je ON inv_je.journal_entry_id = je.id
                          LEFT JOIN credit_notes cn_je ON cn_je.journal_entry_id = je.id
                          WHERE (COALESCE(t.entity_type, je.entity_type) = 'Customer') 
                            AND (COALESCE(t.entity_id, je.entity_id) = :id) 
                            AND je.status = 'Posted' 
                            AND coa.account_code = '1200' 
                            AND cp.id IS NULL
                            AND inv_je.id IS NULL
                            AND cn_je.id IS NULL
                            AND je.reference NOT LIKE 'INV-%'
                            AND je.reference NOT LIKE 'CN-%'
                            AND je.reference NOT LIKE 'MRN-%'");
        $this->db->bind(':id', $id);
        $je = $this->db->single();

        $stats->total_paid = $paid->total_paid;
        $stats->total_credited = $credited->total_credited;
        $stats->total_je_balance = $je->total_je_balance;
        $stats->opening_balance = $opening;
        $stats->outstanding = $opening + $stats->total_billed - $stats->total_paid - $stats->total_credited + $stats->total_je_balance;
        
        return $stats;
    }

    public function getActivityLedger($id) {
        // Combines Invoices and Payments into a single chronological timeline using the fixed math
        $sql = "
            SELECT 'Invoice' as type, id, invoice_number as ref, invoice_date as date, 
            (total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as debit, 
            0 as credit, created_at 
            FROM invoices WHERE customer_id = :c1 AND status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')
            UNION ALL
            SELECT 'Payment' as type, id, 
                   CONCAT('Pay: ', payment_method, 
                          IF(payment_method = 'Cheque', 
                             COALESCE((SELECT CONCAT(' #', c.cheque_number) FROM cheques c WHERE c.customer_id = customer_payments.customer_id AND c.amount = customer_payments.amount AND ABS(TIMESTAMPDIFF(SECOND, c.created_at, customer_payments.created_at)) < 60 ORDER BY c.id DESC LIMIT 1), ''),
                             ''
                          ),
                          IF(payment_method = 'Bank Transfer',
                             COALESCE((SELECT CONCAT(' (', COALESCE(ba.bank_name, coa.account_name), ')') 
                                       FROM transactions t 
                                       JOIN chart_of_accounts coa ON t.account_id = coa.id 
                                       LEFT JOIN bank_accounts ba ON ba.chart_of_account_id = coa.id 
                                       WHERE t.journal_entry_id = customer_payments.journal_entry_id AND t.debit > 0 
                                       LIMIT 1), ''),
                             ''
                          ),
                          IF(reference != '', CONCAT(' (', reference, ')'), '')
                   ) as ref, 
                   payment_date as date, 0 as debit, amount as credit, created_at 
            FROM customer_payments WHERE customer_id = :c2 AND status = 'Active'
            UNION ALL
            SELECT 'Credit Note' as type, id, credit_note_number as ref, note_date as date, 0 as debit, total_amount as credit, created_at 
            FROM credit_notes WHERE customer_id = :c3
            UNION ALL
            SELECT 'Cheque Returned' as type, id, CONCAT('Cheque #', cheque_number, ' (', bank_name, ') - ', status, IF(return_reason IS NOT NULL, CONCAT(' [', return_reason, ']'), '')) as ref, COALESCE(returned_date, banking_date) as date, (amount + COALESCE(return_charge, 0)) as debit, 0 as credit, created_at 
            FROM cheques WHERE customer_id = :c4 AND status IN ('Returned', 'Rejected', 'Bounced')
            UNION ALL
            SELECT 'Opening Bal' as type, id, 'System generated' as ref, COALESCE(opening_balance_date, DATE(created_at)) as date, opening_balance as debit, 0 as credit, created_at 
            FROM customers WHERE id = :c5 AND opening_balance > 0
            UNION ALL
            SELECT 'Payment Reversal' as type, id, 
                   CONCAT('Payment Reversed: ', payment_method, 
                          IF(payment_method = 'Bank Transfer',
                             COALESCE((SELECT CONCAT(' (', COALESCE(ba.bank_name, coa.account_name), ')') 
                                       FROM transactions t 
                                       JOIN chart_of_accounts coa ON t.account_id = coa.id 
                                       LEFT JOIN bank_accounts ba ON ba.chart_of_account_id = coa.id 
                                       WHERE t.journal_entry_id = customer_payments.journal_entry_id AND t.debit > 0 
                                       LIMIT 1), ''),
                             ''
                          ),
                          IF(reference != '', CONCAT(' (', reference, ')'), '')
                   ) as ref, 
                   DATE(COALESCE(reversed_at, created_at)) as date, amount as debit, 0 as credit, COALESCE(reversed_at, created_at) as created_at 
            FROM customer_payments WHERE customer_id = :c6 AND status = 'Reversed'
            UNION ALL
            SELECT 'Journal Entry' as type, je.id, IF(je.reference IS NOT NULL AND je.reference != '', CONCAT(je.reference, ' - ', COALESCE(t.description, je.description)), je.description) as ref, je.entry_date as date, t.debit as debit, t.credit as credit, je.created_at 
            FROM transactions t
            JOIN journal_entries je ON t.journal_entry_id = je.id
            JOIN chart_of_accounts coa ON t.account_id = coa.id
            LEFT JOIN customer_payments cp ON cp.journal_entry_id = je.id
            LEFT JOIN invoices inv_je ON inv_je.journal_entry_id = je.id
            LEFT JOIN credit_notes cn_je ON cn_je.journal_entry_id = je.id
            WHERE (COALESCE(t.entity_type, je.entity_type) = 'Customer')
              AND (COALESCE(t.entity_id, je.entity_id) = :c7)
              AND je.status = 'Posted'
              AND coa.account_code = '1200'
              AND cp.id IS NULL
              AND inv_je.id IS NULL
              AND cn_je.id IS NULL
              AND je.reference NOT LIKE 'INV-%'
              AND je.reference NOT LIKE 'CN-%'
              AND je.reference NOT LIKE 'MRN-%'
            ORDER BY date ASC, created_at ASC
        ";
        $this->db->query($sql);
        $this->db->bind(':c1', $id);
        $this->db->bind(':c2', $id);
        $this->db->bind(':c3', $id);
        $this->db->bind(':c4', $id);
        $this->db->bind(':c5', $id);
        $this->db->bind(':c6', $id);
        $this->db->bind(':c7', $id);
        $ledger = $this->db->resultSet();

        $balance = 0;
        foreach($ledger as $row) {
            $balance += $row->debit;
            $balance -= $row->credit;
            $row->balance = $balance;
        }
        
        return array_reverse($ledger);
    }

    public function getMcaAreas() {
        $this->db->query("SELECT * FROM mca_areas ORDER BY name ASC");
        return $this->db->resultSet();
    }

    public function addCustomer($data) {
        $reviewStatus = $data['review_status'] ?? 'Reviewed';
        $createdByUserId = $data['created_by_user_id'] ?? null;
        $reviewedByUserId = $data['reviewed_by_user_id'] ?? null;
        $reviewedAt = $data['reviewed_at'] ?? null;
        $status = isset($data['status']) && in_array($data['status'], ['Active', 'Inactive']) ? $data['status'] : 'Active';

        $this->db->query("INSERT INTO customers (name, email, phone, whatsapp, address, latitude, longitude, mca_id, territory, credit_limit, customer_type, notes, uuid, vat_number, opening_balance, opening_balance_date, review_status, created_by_user_id, reviewed_by_user_id, reviewed_at, status) 
                          VALUES (:name, :email, :phone, :whatsapp, :address, :lat, :lng, :mca_id, :territory, :credit_limit, :customer_type, :notes, :uuid, :vat_number, :opening_balance, :opening_balance_date, :review_status, :created_by_user_id, :reviewed_by_user_id, :reviewed_at, :status)");
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':email', $data['email'] ?: null);
        $this->db->bind(':phone', $data['phone'] ?: null);
        $this->db->bind(':whatsapp', $data['whatsapp'] ?: null);
        $this->db->bind(':address', $data['address'] ?: null);
        $this->db->bind(':lat', $data['lat'] ?: null);
        $this->db->bind(':lng', $data['lng'] ?: null);
        $this->db->bind(':mca_id', $data['mca_id'] ?: null);
        $this->db->bind(':territory', $data['territory'] ?: null);
        $this->db->bind(':credit_limit', $data['credit_limit'] ?? 0.00);
        $this->db->bind(':customer_type', $data['customer_type'] ?? 'Standard');
        $this->db->bind(':notes', $data['notes'] ?: null);
        $this->db->bind(':uuid', $data['uuid'] ?? null);
        $this->db->bind(':vat_number', $data['vat_number'] ?? null);
        $this->db->bind(':opening_balance', $data['opening_balance'] ?? 0.00);
        $this->db->bind(':opening_balance_date', $data['opening_balance_date'] ?? null);
        $this->db->bind(':review_status', $reviewStatus);
        $this->db->bind(':created_by_user_id', $createdByUserId);
        $this->db->bind(':reviewed_by_user_id', $reviewedByUserId);
        $this->db->bind(':reviewed_at', $reviewedAt);
        $this->db->bind(':status', $status);
        $result = $this->db->execute();
        if ($result) {
            $newId = $this->db->lastInsertId();
            $newAmount = floatval($data['opening_balance'] ?? 0);
            if ($newAmount > 0) {
                $newDate = !empty($data['opening_balance_date']) ? $data['opening_balance_date'] : date('Y-m-d');
                $userId = $_SESSION['user_id'] ?? 1;
                $this->syncOpeningBalanceAccounting($newId, $newAmount, $newDate, $userId);

                try {
                    require_once __DIR__ . '/AuditLog.php';
                    $auditLog = new AuditLog();
                    $custName = $data['name'] ?? "Customer #{$newId}";
                    $desc = "Added Opening Balance for Customer ID {$newId} ({$custName}): Rs: " . number_format($newAmount, 2) . " (Effective Date: {$newDate})";
                    $auditLog->logAction(
                        $userId,
                        'Add Customer Opening Balance',
                        'Customer',
                        $desc,
                        $newId,
                        null,
                        ['opening_balance' => $newAmount, 'opening_balance_date' => $newDate]
                    );
                } catch (\Throwable $e) {
                    error_log("AuditLog Error in addCustomer: " . $e->getMessage());
                }
            }
        }
        return $result;
    }

    public function getLastInsertId() {
        return $this->db->lastInsertId();
    }

    public function updateCustomer($data) {
        $existing = null;
        if (!empty($data['id'])) {
            $this->db->query("SELECT id, name, opening_balance, opening_balance_date FROM customers WHERE id = :id LIMIT 1");
            $this->db->bind(':id', $data['id']);
            $existing = $this->db->single();
        }

        $hasOpeningBalance = array_key_exists('opening_balance', $data);

        $sql = "UPDATE customers SET name = :name, email = :email, phone = :phone, whatsapp = :whatsapp, 
                          address = :address, latitude = :lat, longitude = :lng, mca_id = :mca_id, territory = :territory, 
                          credit_limit = :credit_limit, customer_type = :customer_type, notes = :notes, uuid = :uuid, vat_number = :vat_number";
        
        if ($hasOpeningBalance) {
            $sql .= ", opening_balance = :opening_balance, opening_balance_date = :opening_balance_date";
        }

        if (array_key_exists('review_status', $data)) {
            $sql .= ", review_status = :review_status";
        }
        if (array_key_exists('created_by_user_id', $data)) {
            $sql .= ", created_by_user_id = :created_by_user_id";
        }
        if (array_key_exists('reviewed_by_user_id', $data)) {
            $sql .= ", reviewed_by_user_id = :reviewed_by_user_id";
        }
        if (array_key_exists('reviewed_at', $data)) {
            $sql .= ", reviewed_at = :reviewed_at";
        }
        if (array_key_exists('status', $data)) {
            $sql .= ", status = :status";
        }
        
        $sql .= " WHERE id = :id";
        
        $this->db->query($sql);
        $this->db->bind(':id', $data['id']);
        $this->db->bind(':name', $data['name']);
        $this->db->bind(':email', $data['email'] ?: null);
        $this->db->bind(':phone', $data['phone'] ?: null);
        $this->db->bind(':whatsapp', $data['whatsapp'] ?: null);
        $this->db->bind(':address', $data['address'] ?: null);
        $this->db->bind(':lat', $data['lat'] ?: null);
        $this->db->bind(':lng', $data['lng'] ?: null);
        $this->db->bind(':mca_id', $data['mca_id'] ?: null);
        if (array_key_exists('status', $data)) {
            $status = in_array($data['status'], ['Active', 'Inactive']) ? $data['status'] : 'Active';
            $this->db->bind(':status', $status);
        }
        $this->db->bind(':territory', $data['territory'] ?: null);
        $this->db->bind(':credit_limit', $data['credit_limit'] ?? 0.00);
        $this->db->bind(':customer_type', $data['customer_type'] ?? 'Standard');
        $this->db->bind(':notes', $data['notes'] ?: null);
        $this->db->bind(':uuid', $data['uuid'] ?? null);
        $this->db->bind(':vat_number', $data['vat_number'] ?? null);

        if ($hasOpeningBalance) {
            $this->db->bind(':opening_balance', floatval($data['opening_balance']));
            $this->db->bind(':opening_balance_date', !empty($data['opening_balance_date']) ? $data['opening_balance_date'] : null);
        }

        if (array_key_exists('review_status', $data)) {
            $this->db->bind(':review_status', $data['review_status']);
        }
        if (array_key_exists('created_by_user_id', $data)) {
            $this->db->bind(':created_by_user_id', $data['created_by_user_id']);
        }
        if (array_key_exists('reviewed_by_user_id', $data)) {
            $this->db->bind(':reviewed_by_user_id', $data['reviewed_by_user_id']);
        }
        if (array_key_exists('reviewed_at', $data)) {
            $this->db->bind(':reviewed_at', $data['reviewed_at']);
        }

        $result = $this->db->execute();
        
        if ($result && $hasOpeningBalance && $existing) {
            $oldAmount = floatval($existing->opening_balance ?? 0);
            $newAmount = floatval($data['opening_balance']);
            $oldDate = $existing->opening_balance_date ?? null;
            $newDate = !empty($data['opening_balance_date']) ? $data['opening_balance_date'] : date('Y-m-d');

            if (abs($oldAmount - $newAmount) > 0.0001 || ($newAmount > 0 && $oldDate !== $newDate)) {
                $userId = $_SESSION['user_id'] ?? 1;
                $this->syncOpeningBalanceAccounting($data['id'], $newAmount, $newDate, $userId);

                try {
                    require_once __DIR__ . '/AuditLog.php';
                    $auditLog = new AuditLog();
                    $custName = $data['name'] ?? ($existing->name ?? "Customer #{$data['id']}");
                    $actionType = ($oldAmount <= 0 && $newAmount > 0) ? 'Add Customer Opening Balance' : 'Update Customer Opening Balance';
                    $desc = "Customer Opening Balance for Customer ID {$data['id']} ({$custName}) updated from Rs: " . number_format($oldAmount, 2) . " to Rs: " . number_format($newAmount, 2) . " (Effective Date: {$newDate})";
                    $auditLog->logAction(
                        $userId,
                        $actionType,
                        'Customer',
                        $desc,
                        $data['id'],
                        ['opening_balance' => $oldAmount, 'opening_balance_date' => $oldDate],
                        ['opening_balance' => $newAmount, 'opening_balance_date' => $newDate]
                    );
                } catch (\Throwable $e) {
                    error_log("AuditLog Error in updateCustomer: " . $e->getMessage());
                }
            }
        }
        
        return $result;
    }

    private function syncOpeningBalanceAccounting($customerId, $amount, $date, $userId) {
        // 1. Find AR Account
        $this->db->query("SELECT * FROM chart_of_accounts WHERE account_code = '1200' LIMIT 1");
        $arAccount = $this->db->single();
        if (!$arAccount) return false;

        // 2. Find Equity Account
        $this->db->query("SELECT * FROM chart_of_accounts WHERE account_code = '3900' OR account_name LIKE '%Opening Balance Equity%' LIMIT 1");
        $eqAccount = $this->db->single();
        if (!$eqAccount) {
            // Create Equity Account dynamically if it doesn't exist to ensure balance
            $this->db->query("INSERT INTO chart_of_accounts (account_code, account_name, account_type, account_category, is_active) VALUES ('3900', 'Opening Balance Equity', 'Equity', 'Equity', 1)");
            $this->db->execute();
            
            $this->db->query("SELECT * FROM chart_of_accounts WHERE account_code = '3900' LIMIT 1");
            $eqAccount = $this->db->single();
        }

        $ref = "OPBAL-CUST-" . $customerId;
        
        // 3. Reverse existing Journal Entry
        $this->db->query("SELECT id FROM journal_entries WHERE reference = :ref LIMIT 1");
        $this->db->bind(':ref', $ref);
        $existingJe = $this->db->single();

        if ($existingJe) {
            $this->db->query("SELECT * FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $existingJe->id);
            $oldTxns = $this->db->resultSet();

            foreach ($oldTxns as $txn) {
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $txn->account_id);
                $acc = $this->db->single();

                $sql = "UPDATE chart_of_accounts SET balance = balance ";
                $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "- :debit + :credit " : "+ :debit - :credit ";
                $sql .= "WHERE id = :id";
                $this->db->query($sql);
                $this->db->bind(':debit', $txn->debit);
                $this->db->bind(':credit', $txn->credit);
                $this->db->bind(':id', $txn->account_id);
                $this->db->execute();
            }

            $this->db->query("DELETE FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $existingJe->id);
            $this->db->execute();

            $this->db->query("DELETE FROM journal_entries WHERE id = :jid");
            $this->db->bind(':jid', $existingJe->id);
            $this->db->execute();
        }

        // 4. Create new Journal Entry if amount > 0
        if ($amount > 0) {
            $desc = "Opening Balance for Customer ID " . $customerId;
            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (:date, :ref, :desc, :uid, 'Posted')");
            $this->db->bind(':date', $date);
            $this->db->bind(':ref', $ref);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $newJeId = $this->db->lastInsertId();

            $lines = [
                ['account_id' => $arAccount->id, 'debit' => $amount, 'credit' => 0],
                ['account_id' => $eqAccount->id, 'debit' => 0, 'credit' => $amount]
            ];

            foreach ($lines as $line) {
                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $newJeId);
                $this->db->bind(':aid', $line['account_id']);
                $this->db->bind(':deb', $line['debit']);
                $this->db->bind(':cred', $line['credit']);
                $this->db->execute();

                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $line['account_id']);
                $acc = $this->db->single();
                $sql = "UPDATE chart_of_accounts SET balance = balance ";
                $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "+ :debit - :credit " : "- :debit + :credit ";
                $sql .= "WHERE id = :id";
                $this->db->query($sql);
                $this->db->bind(':debit', $line['debit']);
                $this->db->bind(':credit', $line['credit']);
                $this->db->bind(':id', $line['account_id']);
                $this->db->execute();
            }
        }
    }

    public function recordPayment($data, $userId) {
        try {
            $this->db->beginTransaction();

            $desc = "Payment Received: " . $data['method'] . " from Customer ID " . $data['customer_id'];
            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (:date, :ref, :desc, :uid, 'Posted')");
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $journalId = $this->db->lastInsertId();

            $lines = [
                ['account_id' => $data['asset_account_id'], 'debit' => $data['amount'], 'credit' => 0],
                ['account_id' => $data['ar_account_id'], 'debit' => 0, 'credit' => $data['amount']]
            ];

            foreach ($lines as $line) {
                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $journalId);
                $this->db->bind(':aid', $line['account_id']);
                $this->db->bind(':deb', $line['debit']);
                $this->db->bind(':cred', $line['credit']);
                $this->db->execute();

                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $line['account_id']);
                $acc = $this->db->single();
                $sql = "UPDATE chart_of_accounts SET balance = balance ";
                $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "+ :debit - :credit " : "- :debit + :credit ";
                $sql .= "WHERE id = :id";
                $this->db->query($sql);
                $this->db->bind(':debit', $line['debit']);
                $this->db->bind(':credit', $line['credit']);
                $this->db->bind(':id', $line['account_id']);
                $this->db->execute();
            }

            $this->db->query("INSERT INTO customer_payments (customer_id, amount, unallocated_amount, payment_date, payment_method, reference, journal_entry_id, created_by, status) 
                              VALUES (:cid, :amt, :uamt, :date, :method, :ref, :jid, :uid, 'Active')");
            $this->db->bind(':cid', $data['customer_id']);
            $this->db->bind(':amt', $data['amount']);
            $this->db->bind(':uamt', $data['amount']);
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':method', $data['method']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':jid', $journalId);
            $this->db->bind(':uid', $userId);
            $this->db->execute();

            if ($data['method'] === 'Cheque') {
                $this->db->query("INSERT INTO cheques (customer_id, bank_name, cheque_number, amount, banking_date, status, created_by) 
                                  VALUES (:cid, :bn, :cn, :amt, :bdate, 'Pending', :uid)");
                $this->db->bind(':cid', $data['customer_id']);
                $this->db->bind(':bn', $data['cheque_bank']);
                $this->db->bind(':cn', $data['cheque_number']);
                $this->db->bind(':amt', $data['amount']);
                $this->db->bind(':bdate', $data['cheque_date']);
                $this->db->bind(':uid', $userId);
                $this->db->execute();
            }

            // Standard FIFO allocation
            require_once __DIR__ . '/Payment.php';
            $paymentModel = new Payment();
            $paymentModel->settleCustomerInvoicesWithCreditNonTransactional($data['customer_id'], $userId);

            $this->db->commit();
            return true;
        } catch (PDOException $e) {
            $this->db->rollBack();
            return false;
        }
    }

    public function getCustomerInvoices($customerId, $limit = 5) {
        $this->db->query("SELECT * FROM invoices WHERE customer_id = :cid ORDER BY invoice_date DESC LIMIT :limit");
        $this->db->bind(':cid', $customerId);
        $this->db->bind(':limit', $limit, PDO::PARAM_INT);
        return $this->db->resultSet();
    }

    public function getCustomerCheques($customerId, $limit = 5) {
        $this->db->query("SELECT * FROM cheques WHERE customer_id = :cid ORDER BY banking_date DESC LIMIT :limit");
        $this->db->bind(':cid', $customerId);
        $this->db->bind(':limit', $limit, PDO::PARAM_INT);
        return $this->db->resultSet();
    }

    public function deleteCustomer($id) {
        $this->db->query("DELETE FROM customers WHERE id = :id");
        $this->db->bind(':id', $id);
        return $this->db->execute();
    }
}