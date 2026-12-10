<?php
require_once __DIR__ . '/AuditLog.php';

class Payment {
    private $db;
    public $lastError = null;

    public function __construct() {
        $this->db = new Database();
    }

    /**
     * Get list of customers with their outstanding receivables
     */
    public function getCustomerOutstandingList() {
        $this->db->query("
            SELECT c.id, c.name, c.phone, c.email, c.opening_balance,
                   c.opening_balance + 
                   (SELECT COALESCE(SUM(total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)), 0) FROM invoices WHERE customer_id = c.id AND status NOT IN ('Voided', 'Cancelled') AND (delivery_status IS NULL OR delivery_status != 'Cancelled')) 
                   - 
                   (SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE customer_id = c.id AND status = 'Active') 
                   - 
                   (SELECT COALESCE(SUM(total_amount), 0) FROM credit_notes WHERE customer_id = c.id) 
                   AS outstanding_balance,
                   (SELECT MAX(payment_date) FROM customer_payments WHERE customer_id = c.id AND status = 'Active') as last_payment_date
            FROM customers c
            WHERE c.status = 'Active'
            ORDER BY outstanding_balance DESC, c.name ASC
        ");
        return $this->db->resultSet();
    }

    /**
     * Get list of suppliers with their outstanding payables
     */
    public function getSupplierOutstandingList() {
        $this->db->query("
            SELECT v.id, v.name, v.phone, v.email, v.opening_balance,
                   (SELECT COALESCE(SUM(gri.total), 0) 
                    FROM grn_items gri 
                    JOIN goods_receipt_notes grn ON gri.grn_id = grn.id 
                    WHERE grn.vendor_id = v.id) as total_billed,
                   (SELECT COALESCE(SUM(amount), 0) 
                    FROM expenses 
                    WHERE vendor_id = v.id) 
                   + 
                   (SELECT COALESCE(SUM(amount), 0) 
                    FROM supplier_payments 
                    WHERE vendor_id = v.id AND status = 'Active') as total_paid,
                   (SELECT COALESCE(SUM(total_amount), 0) 
                    FROM supplier_returns 
                    WHERE vendor_id = v.id) as total_returned,
                   (SELECT MAX(payment_date) FROM supplier_payments WHERE vendor_id = v.id AND status = 'Active') as last_payment_date
            FROM vendors v
            ORDER BY v.name ASC
        ");
        $suppliers = $this->db->resultSet();
        foreach ($suppliers as $s) {
            $s->outstanding_balance = floatval($s->opening_balance ?? 0) + $s->total_billed - $s->total_paid - $s->total_returned;
        }
        
        // Sort by outstanding balance desc
        usort($suppliers, function($a, $b) {
            return $b->outstanding_balance <=> $a->outstanding_balance;
        });

        return $suppliers;
    }

    /**
     * Get list of service providers with their outstanding payables
     */
    public function getServiceProviderOutstandingList($activeOnly = true) {
        $sql = "
            SELECT sp.id, sp.name, sp.phone, sp.email,
                   (SELECT COALESCE(SUM(gri.total), 0) 
                    FROM grn_items gri 
                    JOIN goods_receipt_notes grn ON gri.grn_id = grn.id 
                    WHERE grn.service_provider_id = sp.id) as total_billed,
                   (SELECT COALESCE(SUM(amount), 0) 
                    FROM expenses 
                    WHERE service_provider_id = sp.id) 
                   + 
                   (SELECT COALESCE(SUM(amount), 0) 
                    FROM supplier_payments 
                    WHERE service_provider_id = sp.id AND status = 'Active') as total_paid,
                   (SELECT COALESCE(SUM(total_amount), 0) 
                    FROM supplier_returns 
                    WHERE service_provider_id = sp.id) as total_returned,
                   (SELECT MAX(payment_date) FROM supplier_payments WHERE service_provider_id = sp.id AND status = 'Active') as last_payment_date
            FROM service_providers sp
        ";
        if ($activeOnly) {
            $sql .= " WHERE sp.status = 'Active' ";
        }
        $sql .= " ORDER BY sp.name ASC";

        $this->db->query($sql);
        $providers = $this->db->resultSet();
        foreach ($providers as $p) {
            $p->outstanding_balance = $p->total_billed - $p->total_paid - $p->total_returned;
        }

        // Sort by outstanding balance desc
        usort($providers, function($a, $b) {
            return $b->outstanding_balance <=> $a->outstanding_balance;
        });

        return $providers;
    }

    /**
     * Get unpaid or partially paid invoices for a customer
     */
    public function getCustomerUnpaidInvoices($customerId) {
        $this->db->query("
            SELECT i.id, i.invoice_number, i.invoice_date, i.due_date, i.status,
                   (i.total_amount - COALESCE(CASE WHEN i.global_discount_type = '%' THEN (i.total_amount * i.global_discount_val / 100) ELSE i.global_discount_val END, 0) + COALESCE(i.tax_amount, 0)) as total_amount,
                   COALESCE((SELECT SUM(amount) FROM customer_payment_allocations WHERE invoice_id = i.id AND is_reversed = 0), 0) as amount_paid
            FROM invoices i
            WHERE i.customer_id = :cid AND i.status NOT IN ('Voided', 'Cancelled', 'Paid') AND (i.delivery_status IS NULL OR i.delivery_status != 'Cancelled')
            ORDER BY i.invoice_date ASC
        ");
        $this->db->bind(':cid', $customerId);
        $invoices = $this->db->resultSet();
        
        foreach ($invoices as $inv) {
            $inv->balance_due = $inv->total_amount - $inv->amount_paid;
        }
        
        // Return only invoices that have a remaining balance > 0
        return array_filter($invoices, function($inv) {
            return $inv->balance_due > 0.01;
        });
    }

    /**
     * Get unpaid or partially paid GRNs for a supplier
     */
    public function getSupplierUnpaidGRNs($vendorId) {
        $this->db->query("
            SELECT g.id, g.grn_number, g.receipt_number, g.grn_date,
                   COALESCE(g.total_amount, (SELECT SUM(total) FROM grn_items WHERE grn_id = g.id), 0) as total_amount,
                   COALESCE((SELECT SUM(amount) FROM supplier_payment_allocations WHERE grn_id = g.id AND is_reversed = 0), 0) as amount_paid
            FROM goods_receipt_notes g
            WHERE g.vendor_id = :vid AND g.is_approved = 1
            ORDER BY g.grn_date ASC
        ");
        $this->db->bind(':vid', $vendorId);
        $grns = $this->db->resultSet();
        
        foreach ($grns as $g) {
            $g->balance_due = $g->total_amount - $g->amount_paid;
        }
        
        // Return only GRNs that have a remaining balance > 0
        return array_filter($grns, function($g) {
            return $g->balance_due > 0.01;
        });
    }

    /**
     * Get unpaid or partially paid GRNs for a service provider
     */
    public function getServiceProviderUnpaidGRNs($spId) {
        $this->db->query("
            SELECT g.id, g.grn_number, g.receipt_number, g.grn_date,
                   COALESCE(g.total_amount, (SELECT SUM(total) FROM grn_items WHERE grn_id = g.id), 0) as total_amount,
                   COALESCE((SELECT SUM(amount) FROM supplier_payment_allocations WHERE grn_id = g.id AND is_reversed = 0), 0) as amount_paid
            FROM goods_receipt_notes g
            WHERE g.service_provider_id = :spid AND g.is_approved = 1
            ORDER BY g.grn_date ASC
        ");
        $this->db->bind(':spid', $spId);
        $grns = $this->db->resultSet();
        
        foreach ($grns as $g) {
            $g->balance_due = $g->total_amount - $g->amount_paid;
        }
        
        // Return only GRNs that have a remaining balance > 0
        return array_filter($grns, function($g) {
            return $g->balance_due > 0.01;
        });
    }

    /**
     * Record a Customer Payment (AR Collection)
     */
    public function recordCustomerPayment($data, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Post Journal Entry
            $desc = "Customer Payment: " . $data['method'] . " from Customer ID " . $data['customer_id'];
            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (:date, :ref, :desc, :uid, 'Posted')");
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $journalId = $this->db->lastInsertId();

            // 2. Post Transactions (Debit Asset Account, Credit Accounts Receivable)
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

                // Update Chart of Account Balance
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

            // 3. Save to customer_payments
            $this->db->query("INSERT INTO customer_payments (customer_id, amount, unallocated_amount, payment_date, payment_method, reference, notes, journal_entry_id, created_by, status) 
                              VALUES (:cid, :amt, :uamt, :date, :method, :ref, :notes, :jid, :uid, 'Active')");
            $this->db->bind(':cid', $data['customer_id']);
            $this->db->bind(':amt', $data['amount']);
            $this->db->bind(':uamt', $data['amount']); // initially all is unallocated, updated below
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':method', $data['method']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':notes', $data['notes'] ?? null);
            $this->db->bind(':jid', $journalId);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $paymentId = $this->db->lastInsertId();

            // 4. Save Cheque details if applicable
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

            // 5. Handle Allocations
            $allocatedAmount = 0;
            if ($data['allocation_type'] === 'opening_balance') {
                // Allocate against customer's opening balance without mutating customers.opening_balance
                // (customer_payments already reduces outstanding = opening_balance + total_billed - total_paid)
                $this->db->query("SELECT opening_balance FROM customers WHERE id = :cid");
                $this->db->bind(':cid', $data['customer_id']);
                $cRow = $this->db->single();
                $curOB = floatval($cRow->opening_balance ?? 0);

                $allocAmt = min($data['amount'], $curOB);
                $allocatedAmount = $allocAmt;
            } elseif ($data['allocation_type'] === 'auto') {
                // Auto FIFO Clear
                $unpaid = $this->getCustomerUnpaidInvoices($data['customer_id']);
                $remaining = $data['amount'];
                foreach ($unpaid as $inv) {
                    if ($remaining <= 0.01) break;
                    
                    $allocAmt = min($remaining, $inv->balance_due);
                    
                    // Save allocation
                    $this->db->query("INSERT INTO customer_payment_allocations (customer_payment_id, invoice_id, amount) 
                                      VALUES (:pid, :inv_id, :amt)");
                    $this->db->bind(':pid', $paymentId);
                    $this->db->bind(':inv_id', $inv->id);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    // Check if invoice is fully paid
                    $newPaidSum = $inv->amount_paid + $allocAmt;
                    if ($newPaidSum >= $inv->total_amount - 0.01) {
                        $this->db->query("UPDATE invoices SET status = 'Paid' WHERE id = :id");
                        $this->db->bind(':id', $inv->id);
                        $this->db->execute();
                    }

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            } elseif ($data['allocation_type'] === 'manual' && !empty($data['allocations'])) {
                // Manual Allocation
                $remaining = $data['amount'];
                foreach ($data['allocations'] as $invoiceId => $allocAmt) {
                    $allocAmt = floatval($allocAmt);
                    if ($allocAmt <= 0) continue;
                    if ($remaining <= 0.01) break;

                    $allocAmt = min($remaining, $allocAmt);

                    $this->db->query("INSERT INTO customer_payment_allocations (customer_payment_id, invoice_id, amount) 
                                      VALUES (:pid, :inv_id, :amt)");
                    $this->db->bind(':pid', $paymentId);
                    $this->db->bind(':inv_id', $invoiceId);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    // Retrieve invoice detail to check pay status
                    $this->db->query("
                        SELECT 
                            (total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as total,
                            COALESCE((SELECT SUM(amount) FROM customer_payment_allocations WHERE invoice_id = :iid AND is_reversed = 0), 0) as paid
                        FROM invoices WHERE id = :iid2
                    ");
                    $this->db->bind(':iid', $invoiceId);
                    $this->db->bind(':iid2', $invoiceId);
                    $invCheck = $this->db->single();

                    if ($invCheck && $invCheck->paid >= $invCheck->total - 0.01) {
                        $this->db->query("UPDATE invoices SET status = 'Paid' WHERE id = :id");
                        $this->db->bind(':id', $invoiceId);
                        $this->db->execute();
                    }

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            }

            // Update unallocated amount
            $unallocated = $data['amount'] - $allocatedAmount;
            $this->db->query("UPDATE customer_payments SET unallocated_amount = :uamt WHERE id = :pid");
            $this->db->bind(':uamt', $unallocated);
            $this->db->bind(':pid', $paymentId);
            $this->db->execute();

            $this->db->commit();
            return $paymentId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("recordCustomerPayment Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get or Create 2050 Outstanding Cheques (Issued) Liability Account
     */
    private function getOutstandingChequesAccountId() {
        $this->db->query("SELECT id FROM chart_of_accounts WHERE account_code = '2050' LIMIT 1");
        $row = $this->db->single();
        if ($row) return intval($row->id);

        $this->db->query("INSERT INTO chart_of_accounts (account_code, account_name, account_type, account_category, balance, is_active) 
                          VALUES ('2050', 'Outstanding Cheques (Issued)', 'Liability', 'Current Liability', 0.00, 1)");
        $this->db->execute();
        return intval($this->db->lastInsertId());
    }

    private function getAccountsPayableAccountId() {
        $this->db->query("SELECT id FROM chart_of_accounts WHERE account_code = '2000' OR account_code = '2100' OR (account_type = 'Liability' AND account_name LIKE '%Payable%') ORDER BY CASE WHEN account_code = '2000' THEN 1 ELSE 2 END LIMIT 1");
        $row = $this->db->single();
        return $row ? intval($row->id) : null;
    }

    private function getAccountsReceivableAccountId() {
        $this->db->query("SELECT id FROM chart_of_accounts WHERE account_code = '1200' OR (account_type = 'Asset' AND account_name LIKE '%Receivable%') ORDER BY CASE WHEN account_code = '1200' THEN 1 ELSE 2 END LIMIT 1");
        $row = $this->db->single();
        return $row ? intval($row->id) : null;
    }

    public function getChequeInHandAccountId() {
        $this->db->query("SELECT id FROM chart_of_accounts WHERE account_code = '1010' OR (account_type = 'Asset' AND (account_name LIKE '%Cheque%In%Hand%' OR account_name LIKE '%Cheques%In%Hand%')) ORDER BY CASE WHEN account_code = '1010' THEN 1 ELSE 2 END LIMIT 1");
        $row = $this->db->single();
        if ($row) return intval($row->id);

        $this->db->query("INSERT INTO chart_of_accounts (account_code, account_name, account_type, balance) VALUES ('1010', 'Cheque in Hand', 'Asset', 0.00)");
        $this->db->execute();
        return intval($this->db->lastInsertId());
    }

    /**
     * Record a Supplier Payment (AP Payout)
     */
    public function recordSupplierPayment($data, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Post Journal Entry
            $entityName = !empty($data['supplier_id']) ? "Supplier ID " . $data['supplier_id'] : "Service Provider ID " . $data['service_provider_id'];
            $desc = "Payment: " . $data['method'] . " to " . $entityName;
            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (:date, :ref, :desc, :uid, 'Posted')");
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $journalId = $this->db->lastInsertId();

            // 2. Post Transactions
            // If Cheque (New Issued Cheque): Credit Outstanding Cheques (2050)
            // If 3rd Party Cheque (Endorsed Cheque): Credit Cheque in Hand (1010)
            // If Cash / Bank Transfer: Credit Asset Account directly
            if ($data['method'] === '3rd Party Cheque') {
                $creditAccountId = $this->getChequeInHandAccountId();
            } elseif ($data['method'] === 'Cheque') {
                $creditAccountId = $this->getOutstandingChequesAccountId();
            } else {
                $creditAccountId = $data['asset_account_id'];
            }

            $lines = [
                ['account_id' => $data['ap_account_id'], 'debit' => $data['amount'], 'credit' => 0],
                ['account_id' => $creditAccountId, 'debit' => 0, 'credit' => $data['amount']]
            ];

            foreach ($lines as $line) {
                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $journalId);
                $this->db->bind(':aid', $line['account_id']);
                $this->db->bind(':deb', $line['debit']);
                $this->db->bind(':cred', $line['credit']);
                $this->db->execute();

                // Update Chart of Account Balance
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

            // 3. Save to supplier_payments
            $bankAccountId = !empty($data['bank_account_id']) ? intval($data['bank_account_id']) : (!empty($data['asset_account_id']) ? intval($data['asset_account_id']) : null);
            $this->db->query("INSERT INTO supplier_payments (vendor_id, service_provider_id, amount, unallocated_amount, payment_date, payment_method, reference, notes, journal_entry_id, bank_account_id, created_by, status) 
                              VALUES (:vid, :spid, :amt, :uamt, :date, :method, :ref, :notes, :jid, :bank_account_id, :uid, 'Active')");
            $this->db->bind(':vid', !empty($data['supplier_id']) ? $data['supplier_id'] : null);
            $this->db->bind(':spid', !empty($data['service_provider_id']) ? $data['service_provider_id'] : null);
            $this->db->bind(':amt', $data['amount']);
            $this->db->bind(':uamt', $data['amount']);
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':method', $data['method']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':notes', $data['notes'] ?? null);
            $this->db->bind(':jid', $journalId);
            $this->db->bind(':bank_account_id', $bankAccountId);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $paymentId = $this->db->lastInsertId();

            // 4. Save Cheque details if applicable
            if ($data['method'] === 'Cheque') {
                $payeeName = null;
                if (!empty($data['supplier_id'])) {
                    $this->db->query("SELECT name FROM vendors WHERE id = :vid");
                    $this->db->bind(':vid', $data['supplier_id']);
                    $vRow = $this->db->single();
                    if ($vRow) $payeeName = $vRow->name;
                } elseif (!empty($data['service_provider_id'])) {
                    $this->db->query("SELECT name FROM service_providers WHERE id = :spid");
                    $this->db->bind(':spid', $data['service_provider_id']);
                    $spRow = $this->db->single();
                    if ($spRow) $payeeName = $spRow->name;
                }

                $this->db->query("INSERT INTO cheques (type, vendor_id, service_provider_id, customer_id, payee_name, bank_name, cheque_number, amount, banking_date, status, bank_account_id, supplier_payment_id, created_by) 
                                  VALUES ('Issued', :vid, :spid, NULL, :payee, :bn, :cn, :amt, :bdate, 'Pending', :bank_account_id, :supplier_payment_id, :uid)");
                $this->db->bind(':vid', !empty($data['supplier_id']) ? $data['supplier_id'] : null);
                $this->db->bind(':spid', !empty($data['service_provider_id']) ? $data['service_provider_id'] : null);
                $this->db->bind(':payee', $payeeName);
                $this->db->bind(':bn', $data['cheque_bank']);
                $this->db->bind(':cn', $data['cheque_number']);
                $this->db->bind(':amt', $data['amount']);
                $this->db->bind(':bdate', $data['cheque_date']);
                $this->db->bind(':bank_account_id', $bankAccountId);
                $this->db->bind(':supplier_payment_id', $paymentId);
                $this->db->bind(':uid', $userId);
                $this->db->execute();
            } elseif ($data['method'] === '3rd Party Cheque' && !empty($data['third_party_cheque_id'])) {
                $payeeName = 'Supplier';
                if (!empty($data['supplier_id'])) {
                    $this->db->query("SELECT name FROM vendors WHERE id = :vid");
                    $this->db->bind(':vid', $data['supplier_id']);
                    $vRow = $this->db->single();
                    if ($vRow) $payeeName = $vRow->name;
                } elseif (!empty($data['service_provider_id'])) {
                    $this->db->query("SELECT name FROM service_providers WHERE id = :spid");
                    $this->db->bind(':spid', $data['service_provider_id']);
                    $spRow = $this->db->single();
                    if ($spRow) $payeeName = $spRow->name;
                }

                $this->db->query("UPDATE cheques SET status = 'Endorsed', vendor_id = :vid, service_provider_id = :spid, supplier_payment_id = :pid, payee_name = :payee WHERE id = :cid");
                $this->db->bind(':vid', !empty($data['supplier_id']) ? $data['supplier_id'] : null);
                $this->db->bind(':spid', !empty($data['service_provider_id']) ? $data['service_provider_id'] : null);
                $this->db->bind(':pid', $paymentId);
                $this->db->bind(':payee', $payeeName);
                $this->db->bind(':cid', intval($data['third_party_cheque_id']));
                $this->db->execute();
            }

            // 5. Handle Allocations
            $allocatedAmount = 0;
            if ($data['allocation_type'] === 'opening_balance') {
                if (!empty($data['supplier_id'])) {
                    $this->db->query("SELECT opening_balance FROM vendors WHERE id = :vid");
                    $this->db->bind(':vid', $data['supplier_id']);
                    $vRow = $this->db->single();
                    $curOB = floatval($vRow->opening_balance ?? 0);
                    
                    $allocAmt = min($data['amount'], $curOB);
                    $newOB = max(0, $curOB - $allocAmt);
                    
                    $this->db->query("UPDATE vendors SET opening_balance = :nob WHERE id = :vid");
                    $this->db->bind(':nob', $newOB);
                    $this->db->bind(':vid', $data['supplier_id']);
                    $this->db->execute();
                    
                    $allocatedAmount = $allocAmt;
                } elseif (!empty($data['service_provider_id'])) {
                    $this->db->query("SELECT opening_balance FROM service_providers WHERE id = :spid");
                    $this->db->bind(':spid', $data['service_provider_id']);
                    $spRow = $this->db->single();
                    $curOB = floatval($spRow->opening_balance ?? 0);
                    
                    $allocAmt = min($data['amount'], $curOB);
                    $newOB = max(0, $curOB - $allocAmt);
                    
                    $this->db->query("UPDATE service_providers SET opening_balance = :nob WHERE id = :spid");
                    $this->db->bind(':nob', $newOB);
                    $this->db->bind(':spid', $data['service_provider_id']);
                    $this->db->execute();
                    
                    $allocatedAmount = $allocAmt;
                }
            } elseif ($data['allocation_type'] === 'auto') {
                $unpaid = !empty($data['supplier_id']) ? $this->getSupplierUnpaidGRNs($data['supplier_id']) : $this->getServiceProviderUnpaidGRNs($data['service_provider_id']);
                $remaining = $data['amount'];
                foreach ($unpaid as $g) {
                    if ($remaining <= 0.01) break;
                    
                    $allocAmt = min($remaining, $g->balance_due);
                    
                    // Save allocation
                    $this->db->query("INSERT INTO supplier_payment_allocations (supplier_payment_id, grn_id, amount) 
                                      VALUES (:pid, :grn_id, :amt)");
                    $this->db->bind(':pid', $paymentId);
                    $this->db->bind(':grn_id', $g->id);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();
                    $this->updateGRNStatus($g->id);

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            } elseif ($data['allocation_type'] === 'manual' && !empty($data['allocations'])) {
                $remaining = $data['amount'];
                foreach ($data['allocations'] as $grnId => $allocAmt) {
                    $allocAmt = floatval($allocAmt);
                    if ($allocAmt <= 0) continue;
                    if ($remaining <= 0.01) break;

                    $allocAmt = min($remaining, $allocAmt);

                    $this->db->query("INSERT INTO supplier_payment_allocations (supplier_payment_id, grn_id, amount) 
                                      VALUES (:pid, :grn_id, :amt)");
                    $this->db->bind(':pid', $paymentId);
                    $this->db->bind(':grn_id', $grnId);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();
                    $this->updateGRNStatus($grnId);

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            }

            // Update unallocated amount
            $unallocated = $data['amount'] - $allocatedAmount;
            $this->db->query("UPDATE supplier_payments SET unallocated_amount = :uamt WHERE id = :pid");
            $this->db->bind(':uamt', $unallocated);
            $this->db->bind(':pid', $paymentId);
            $this->db->execute();

            $this->db->commit();
            return $paymentId;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("recordSupplierPayment Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Helper to update status of a GRN / Service Bill
     */
    public function updateGRNStatus($grnId) {
        // Calculate total amount
        $this->db->query("SELECT total_amount FROM goods_receipt_notes WHERE id = :id");
        $this->db->bind(':id', $grnId);
        $grn = $this->db->single();
        if (!$grn) return;
        
        $total = floatval($grn->total_amount);
        if ($total <= 0) {
            // For standard GRNs without total_amount column filled, calculate from items
            $this->db->query("SELECT SUM(total) as total FROM grn_items WHERE grn_id = :id");
            $this->db->bind(':id', $grnId);
            $itemsRow = $this->db->single();
            $total = $itemsRow ? floatval($itemsRow->total) : 0.0;
        }

        // Calculate amount paid
        $this->db->query("SELECT COALESCE(SUM(amount), 0) as paid FROM supplier_payment_allocations WHERE grn_id = :id AND is_reversed = 0");
        $this->db->bind(':id', $grnId);
        $allocRow = $this->db->single();
        $paid = $allocRow ? floatval($allocRow->paid) : 0.0;

        $status = 'Unpaid';
        if ($paid >= $total - 0.01 && $total > 0) {
            $status = 'Paid';
        } elseif ($paid > 0.01) {
            $status = 'Partially Paid';
        }

        $this->db->query("UPDATE goods_receipt_notes SET status = :status WHERE id = :id");
        $this->db->bind(':status', $status);
        $this->db->bind(':id', $grnId);
        $this->db->execute();
    }

    /**
     * Reverse Customer Payment
     */
    public function reverseCustomerPayment($id, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Get Payment details
            $this->db->query("SELECT * FROM customer_payments WHERE id = :id");
            $this->db->bind(':id', $id);
            $payment = $this->db->single();

            if (!$payment || $payment->status === 'Reversed') {
                throw new Exception("Payment not found or already reversed.");
            }

            // 2. Fetch original journal entry to reverse debits/credits
            $this->db->query("SELECT * FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $payment->journal_entry_id);
            $txs = $this->db->resultSet();

            if (empty($txs)) {
                throw new Exception("Original transactions not found.");
            }

            // 3. Post Reversing Journal Entry
            $desc = "Reversal: Customer Payment ID " . $payment->id;
            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (CURRENT_DATE(), :ref, :desc, :uid, 'Posted')");
            $this->db->bind(':ref', 'REV-' . $payment->reference);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $revJournalId = $this->db->lastInsertId();

            // Reversing allocations: Debit AR Account (original Credit), Credit Asset Account (original Debit)
            foreach ($txs as $tx) {
                $revDebit = $tx->credit;
                $revCredit = $tx->debit;

                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $revJournalId);
                $this->db->bind(':aid', $tx->account_id);
                $this->db->bind(':deb', $revDebit);
                $this->db->bind(':cred', $revCredit);
                $this->db->execute();

                // Update Chart of Account balance in reverse
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $tx->account_id);
                $acc = $this->db->single();
                $sql = "UPDATE chart_of_accounts SET balance = balance ";
                $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "+ :debit - :credit " : "- :debit + :credit ";
                $sql .= "WHERE id = :id";
                $this->db->query($sql);
                $this->db->bind(':debit', $revDebit);
                $this->db->bind(':credit', $revCredit);
                $this->db->bind(':id', $tx->account_id);
                $this->db->execute();
            }

            // 4. Mark payment as Reversed
            $this->db->query("UPDATE customer_payments SET status = 'Reversed', reversed_by = :uid, reversed_at = CURRENT_TIMESTAMP() WHERE id = :id");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':id', $id);
            $this->db->execute();

            // 5. If it was a cheque payment, find and mark cheque as Bounced / Voided
            if ($payment->payment_method === 'Cheque') {
                $this->db->query("SELECT id, status, banking_date, bank_account_id FROM cheques WHERE customer_id = :cid AND amount = :amt ORDER BY id DESC LIMIT 1");
                $this->db->bind(':cid', $payment->customer_id);
                $this->db->bind(':amt', $payment->amount);
                $chk = $this->db->single();

                if ($chk) {
                    if ($chk->status === 'Cleared' && $chk->bank_account_id) {
                        // Was cleared: Bank balance was added. Reverse clearing entry: Credit Bank, Debit the original Asset account
                        $assetAccountId = null;
                        foreach ($txs as $tx) {
                            if ($tx->debit > 0) {
                                $assetAccountId = $tx->account_id;
                                break;
                            }
                        }

                        if ($assetAccountId) {
                            $clearRevDesc = "Reversal: Cleared Customer Cheque for Payment ID " . $payment->id;
                            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (CURRENT_DATE(), :ref, :desc, :uid, 'Posted')");
                            $this->db->bind(':ref', 'REV-CQ-CLR-' . $payment->reference);
                            $this->db->bind(':desc', $clearRevDesc);
                            $this->db->bind(':uid', $userId);
                            $this->db->execute();
                            $clearRevJid = $this->db->lastInsertId();

                            $clearLines = [
                                ['account_id' => $chk->bank_account_id, 'debit' => 0, 'credit' => $payment->amount],
                                ['account_id' => $assetAccountId, 'debit' => $payment->amount, 'credit' => 0]
                            ];
                            foreach ($clearLines as $cline) {
                                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                $this->db->bind(':jid', $clearRevJid);
                                $this->db->bind(':aid', $cline['account_id']);
                                $this->db->bind(':deb', $cline['debit']);
                                $this->db->bind(':cred', $cline['credit']);
                                $this->db->execute();

                                $this->db->query("UPDATE chart_of_accounts SET balance = balance " . ($cline['debit'] > 0 ? "+ :amt " : "- :amt ") . "WHERE id = :id");
                                $this->db->bind(':amt', $payment->amount);
                                $this->db->bind(':id', $cline['account_id']);
                                $this->db->execute();
                            }
                        }
                    }

                    $this->db->query("UPDATE cheques SET status = 'Reversed' WHERE id = :cid");
                    $this->db->bind(':cid', $chk->id);
                    $this->db->execute();
                }
            }

            // 6. Reverse Allocations
            $this->db->query("SELECT invoice_id FROM customer_payment_allocations WHERE customer_payment_id = :pid AND is_reversed = 0");
            $this->db->bind(':pid', $id);
            $allocs = $this->db->resultSet();

            $this->db->query("UPDATE customer_payment_allocations SET is_reversed = 1, reversed_by = :uid, reversed_at = CURRENT_TIMESTAMP() WHERE customer_payment_id = :pid");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':pid', $id);
            $this->db->execute();

            // 7. Recalculate status for each affected invoice based on remaining active allocations
            foreach ($allocs as $a) {
                $this->db->query("
                    SELECT i.status,
                           (i.total_amount - COALESCE(CASE WHEN i.global_discount_type = '%' THEN (i.total_amount * i.global_discount_val / 100) ELSE i.global_discount_val END, 0) + COALESCE(i.tax_amount, 0)) as grand_total,
                           COALESCE((SELECT SUM(cpa.amount) FROM customer_payment_allocations cpa WHERE cpa.invoice_id = i.id AND cpa.is_reversed = 0), 0) as paid_sum
                    FROM invoices i
                    WHERE i.id = :id LIMIT 1
                ");
                $this->db->bind(':id', $a->invoice_id);
                $invCheck = $this->db->single();
                if ($invCheck && !in_array($invCheck->status ?? '', ['Voided', 'Cancelled'], true)) {
                    $gTotal = floatval($invCheck->grand_total);
                    $pSum = floatval($invCheck->paid_sum);
                    $newSt = ($gTotal > 0 && $pSum >= $gTotal - 0.01) ? 'Paid' : (($pSum > 0.01) ? 'Partially Paid' : 'Unpaid');
                    $this->db->query("UPDATE invoices SET status = :st WHERE id = :id");
                    $this->db->bind(':st', $newSt);
                    $this->db->bind(':id', $a->invoice_id);
                    $this->db->execute();
                }
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("reverseCustomerPayment Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Reverse Supplier Payment
     */
    public function reverseSupplierPayment($id, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Get Payment details
            $this->db->query("SELECT * FROM supplier_payments WHERE id = :id");
            $this->db->bind(':id', $id);
            $payment = $this->db->single();

            if (!$payment || $payment->status === 'Reversed') {
                throw new Exception("Payment not found or already reversed.");
            }

            // 2. Fetch original journal entry to reverse debits/credits
            $this->db->query("SELECT * FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $payment->journal_entry_id);
            $txs = $this->db->resultSet();

            if (empty($txs)) {
                throw new Exception("Original transactions not found.");
            }

            // 3. Post Reversing Journal Entry
            $desc = "Reversal: Supplier Payment ID " . $payment->id;
            $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (CURRENT_DATE(), :ref, :desc, :uid, 'Posted')");
            $this->db->bind(':ref', 'REV-' . $payment->reference);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':uid', $userId);
            $this->db->execute();
            $revJournalId = $this->db->lastInsertId();

            // Reversing: Debit Asset Account (original Credit), Credit AP Account (original Debit)
            foreach ($txs as $tx) {
                $revDebit = $tx->credit;
                $revCredit = $tx->debit;

                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $revJournalId);
                $this->db->bind(':aid', $tx->account_id);
                $this->db->bind(':deb', $revDebit);
                $this->db->bind(':cred', $revCredit);
                $this->db->execute();

                // Update Chart of Account balance in reverse
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $tx->account_id);
                $acc = $this->db->single();
                $sql = "UPDATE chart_of_accounts SET balance = balance ";
                $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "+ :debit - :credit " : "- :debit + :credit ";
                $sql .= "WHERE id = :id";
                $this->db->query($sql);
                $this->db->bind(':debit', $revDebit);
                $this->db->bind(':credit', $revCredit);
                $this->db->bind(':id', $tx->account_id);
                $this->db->execute();
            }

            // 4. Mark payment as Reversed
            $this->db->query("UPDATE supplier_payments SET status = 'Reversed', reversed_by = :uid, reversed_at = CURRENT_TIMESTAMP() WHERE id = :id");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':id', $id);
            $this->db->execute();

            // 5. If it was a cheque payment, find and mark cheque as Cancelled / Bounced / Reverted
            if ($payment->payment_method === '3rd Party Cheque') {
                $this->db->query("UPDATE cheques SET status = 'Pending', vendor_id = NULL, service_provider_id = NULL, supplier_payment_id = NULL WHERE supplier_payment_id = :pid");
                $this->db->bind(':pid', $id);
                $this->db->execute();
            } elseif ($payment->payment_method === 'Cheque') {
                $this->db->query("SELECT id, status, banking_date, bank_account_id FROM cheques WHERE supplier_payment_id = :pid LIMIT 1");
                $this->db->bind(':pid', $id);
                $chk = $this->db->single();
                if (!$chk) {
                    $this->db->query("SELECT id, status, banking_date, bank_account_id FROM cheques WHERE (vendor_id = :vid OR service_provider_id = :spid) AND amount = :amt ORDER BY id DESC LIMIT 1");
                    $this->db->bind(':vid', $payment->vendor_id);
                    $this->db->bind(':spid', $payment->service_provider_id);
                    $this->db->bind(':amt', $payment->amount);
                    $chk = $this->db->single();
                }

                if ($chk) {
                    if ($chk->status === 'Cleared' && $chk->bank_account_id) {
                        // Was cleared: Bank balance was deducted. Reverse clearing entry: Debit Bank, Credit Outstanding Cheques (2050)
                        $outstandingChequesId = $this->getOutstandingChequesAccountId();
                        $clearRevDesc = "Reversal: Cleared Supplier Cheque for Payment ID " . $payment->id;
                        $this->db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) VALUES (CURRENT_DATE(), :ref, :desc, :uid, 'Posted')");
                        $this->db->bind(':ref', 'REV-CQ-CLR-' . $payment->reference);
                        $this->db->bind(':desc', $clearRevDesc);
                        $this->db->bind(':uid', $userId);
                        $this->db->execute();
                        $clearRevJid = $this->db->lastInsertId();

                        $clearLines = [
                            ['account_id' => $chk->bank_account_id, 'debit' => $payment->amount, 'credit' => 0],
                            ['account_id' => $outstandingChequesId, 'debit' => 0, 'credit' => $payment->amount]
                        ];
                        foreach ($clearLines as $cline) {
                            $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                            $this->db->bind(':jid', $clearRevJid);
                            $this->db->bind(':aid', $cline['account_id']);
                            $this->db->bind(':deb', $cline['debit']);
                            $this->db->bind(':cred', $cline['credit']);
                            $this->db->execute();

                            $this->db->query("UPDATE chart_of_accounts SET balance = balance " . ($cline['debit'] > 0 ? "+ :amt " : "- :amt ") . "WHERE id = :id");
                            $this->db->bind(':amt', $payment->amount);
                            $this->db->bind(':id', $cline['account_id']);
                            $this->db->execute();
                        }
                    }

                    $this->db->query("UPDATE cheques SET status = 'Cancelled' WHERE id = :cid");
                    $this->db->bind(':cid', $chk->id);
                    $this->db->execute();
                }
            }

            // 6. Reverse Allocations
            $this->db->query("SELECT grn_id FROM supplier_payment_allocations WHERE supplier_payment_id = :pid AND is_reversed = 0");
            $this->db->bind(':pid', $id);
            $allocs = $this->db->resultSet();

            $this->db->query("UPDATE supplier_payment_allocations SET is_reversed = 1, reversed_by = :uid, reversed_at = CURRENT_TIMESTAMP() WHERE supplier_payment_id = :pid");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':pid', $id);
            $this->db->execute();

            foreach ($allocs as $a) {
                $this->updateGRNStatus($a->grn_id);
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("reverseSupplierPayment Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get Customer Payment Details by ID
     */
    public function getCustomerPaymentById($id) {
        $this->db->query("
            SELECT p.*, c.name as customer_name, c.email as customer_email, c.phone as customer_phone, c.address as customer_address, u.username as creator_name, ur.username as reverser_name,
                   ch.bank_name as cheque_bank, ch.cheque_number, ch.banking_date as cheque_date,
                   COALESCE(ba.bank_name, coa.account_name) as transfer_bank_name,
                   ba.account_number as transfer_account_number,
                   ba.branch_name as transfer_branch_name,
                   coa.account_name as bank_account_name,
                   coa.account_code as bank_account_code
            FROM customer_payments p
            JOIN customers c ON p.customer_id = c.id
            LEFT JOIN users u ON p.created_by = u.id
            LEFT JOIN users ur ON p.reversed_by = ur.id
            LEFT JOIN cheques ch ON ch.customer_id = p.customer_id AND ch.amount = p.amount AND ABS(TIMESTAMPDIFF(SECOND, ch.created_at, p.created_at)) < 60
            LEFT JOIN transactions t ON t.journal_entry_id = p.journal_entry_id AND t.debit > 0
            LEFT JOIN chart_of_accounts coa ON t.account_id = coa.id
            LEFT JOIN bank_accounts ba ON ba.chart_of_account_id = coa.id
            WHERE p.id = :id
            LIMIT 1
        ");
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    /**
     * Get Supplier Payment Details by ID
     */
    public function getSupplierPaymentById($id) {
        $this->db->query("
            SELECT p.*, COALESCE(v.name, sp.name) as supplier_name, COALESCE(v.email, sp.email) as supplier_email, COALESCE(v.phone, sp.phone) as supplier_phone, COALESCE(v.address, sp.address) as supplier_address, u.username as creator_name, ur.username as reverser_name,
                   ch.id as cheque_id, ch.bank_name as cheque_bank, ch.cheque_number, ch.banking_date as cheque_date, ch.status as cheque_status,
                   COALESCE(real_ba.bank_name, real_ba2.bank_name, ba.account_name, coa2.account_name) as transfer_bank_name,
                   COALESCE(real_ba.account_number, real_ba2.account_number) as transfer_account_number,
                   COALESCE(real_ba.branch_name, real_ba2.branch_name) as transfer_branch_name,
                   COALESCE(ba.account_name, coa2.account_name) as bank_account_name,
                   COALESCE(ba.account_code, coa2.account_code) as bank_account_code
            FROM supplier_payments p
            LEFT JOIN vendors v ON p.vendor_id = v.id
            LEFT JOIN service_providers sp ON p.service_provider_id = sp.id
            LEFT JOIN users u ON p.created_by = u.id
            LEFT JOIN users ur ON p.reversed_by = ur.id
            LEFT JOIN cheques ch ON ch.supplier_payment_id = p.id OR ((ch.vendor_id = p.vendor_id OR ch.service_provider_id = p.service_provider_id) AND ch.amount = p.amount AND ABS(TIMESTAMPDIFF(SECOND, ch.created_at, p.created_at)) < 60)
            LEFT JOIN chart_of_accounts ba ON p.bank_account_id = ba.id OR ch.bank_account_id = ba.id
            LEFT JOIN bank_accounts real_ba ON (real_ba.chart_of_account_id = ba.id OR real_ba.id = p.bank_account_id)
            LEFT JOIN transactions t ON t.journal_entry_id = p.journal_entry_id AND t.credit > 0 AND t.account_id != 20
            LEFT JOIN chart_of_accounts coa2 ON t.account_id = coa2.id
            LEFT JOIN bank_accounts real_ba2 ON real_ba2.chart_of_account_id = coa2.id
            WHERE p.id = :id
            LIMIT 1
        ");
        $this->db->bind(':id', $id);
        return $this->db->single();
    }

    /**
     * Get allocations for customer payment
     */
    public function getCustomerPaymentAllocations($paymentId) {
        $this->db->query("
            SELECT a.*, i.invoice_number, i.invoice_date
            FROM customer_payment_allocations a
            JOIN invoices i ON a.invoice_id = i.id
            WHERE a.customer_payment_id = :pid
        ");
        $this->db->bind(':pid', $paymentId);
        return $this->db->resultSet();
    }

    /**
     * Get allocations for supplier payment
     */
    public function getSupplierPaymentAllocations($paymentId) {
        $this->db->query("
            SELECT a.*, g.grn_number, g.grn_date
            FROM supplier_payment_allocations a
            JOIN goods_receipt_notes g ON a.grn_id = g.id
            WHERE a.supplier_payment_id = :pid
        ");
        $this->db->bind(':pid', $paymentId);
        return $this->db->resultSet();
    }

    /**
     * Get Customer Statement
     */
    public function getCustomerStatement($customerId, $startDate = '', $endDate = '') {
        $sql = "
            SELECT 'Invoice' as type, id, invoice_number as ref, invoice_date as date, 
            (total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as debit, 
            0 as credit, created_at 
            FROM invoices WHERE customer_id = :c1 AND status != 'Voided'
            UNION ALL
            SELECT 'Payment' as type, id, CONCAT(payment_method, IF(reference != '', CONCAT(' (', reference, ')'), '')) as ref, payment_date as date, 0 as debit, amount as credit, created_at 
            FROM customer_payments WHERE customer_id = :c2 AND status = 'Active'
            UNION ALL
            SELECT 'Credit Note' as type, id, credit_note_number as ref, note_date as date, 0 as debit, total_amount as credit, created_at 
            FROM credit_notes WHERE customer_id = :c3
            ORDER BY date ASC, created_at ASC
        ";
        $this->db->query($sql);
        $this->db->bind(':c1', $customerId);
        $this->db->bind(':c2', $customerId);
        $this->db->bind(':c3', $customerId);
        $ledger = $this->db->resultSet();

        $balance = 0;
        $filteredLedger = [];
        
        foreach ($ledger as $row) {
            $balance += $row->debit;
            $balance -= $row->credit;
            $row->balance = $balance;

            // Apply date filters after computing running balance to keep running balance accurate
            $rowDate = $row->date;
            if (!empty($startDate) && $rowDate < $startDate) continue;
            if (!empty($endDate) && $rowDate > $endDate) continue;

            $filteredLedger[] = $row;
        }
        
        return array_reverse($filteredLedger);
    }

    /**
     * Get Supplier Statement
     */
    public function getSupplierStatement($vendorId, $startDate = '', $endDate = '') {
        $sql = "
            SELECT 'GRN' as type, grn.id, grn.grn_number as ref, grn.grn_date as date,
                   0 as debit, 
                   COALESCE(grn.total_amount, (SELECT COALESCE(SUM(total), 0) FROM grn_items WHERE grn_id = grn.id)) as credit, 
                   grn.created_at
            FROM goods_receipt_notes grn 
            WHERE grn.vendor_id = :vid1 AND grn.is_approved = 1
            UNION ALL
            SELECT 'Expense' as type, id, CONCAT('Exp: ', IF(reference != '', reference, 'No Ref')) as ref, expense_date as date,
                   amount as debit, 0 as credit, created_at
            FROM expenses 
            WHERE vendor_id = :vid2
            UNION ALL
            SELECT 'Payment' as type, id, CONCAT('Pay: ', payment_method, IF(reference != '', CONCAT(' (', reference, ')'), '')) as ref, payment_date as date,
                   amount as debit, 0 as credit, created_at
            FROM supplier_payments 
            WHERE vendor_id = :vid3 AND status = 'Active'
            UNION ALL
            SELECT 'Supplier Return' as type, id, credit_note_number as ref, note_date as date,
                   total_amount as debit, 0 as credit, created_at
            FROM supplier_returns 
            WHERE vendor_id = :vid4
            ORDER BY date ASC, created_at ASC
        ";
        $this->db->query($sql);
        $this->db->bind(':vid1', $vendorId);
        $this->db->bind(':vid2', $vendorId);
        $this->db->bind(':vid3', $vendorId);
        $this->db->bind(':vid4', $vendorId);
        $ledger = $this->db->resultSet();

        $balance = 0;
        $filteredLedger = [];

        foreach ($ledger as $row) {
            $balance += $row->credit;
            $balance -= $row->debit;
            $row->balance = $balance;

            // Apply date filters after computing running balance to keep running balance accurate
            $rowDate = $row->date;
            if (!empty($startDate) && $rowDate < $startDate) continue;
            if (!empty($endDate) && $rowDate > $endDate) continue;

            $filteredLedger[] = $row;
        }

        return array_reverse($filteredLedger);
    }

    /**
     * Get Service Provider Statement
     */
    public function getServiceProviderStatement($spId, $startDate = '', $endDate = '') {
        $sql = "
            SELECT 'GRN' as type, grn.id, grn.grn_number as ref, grn.grn_date as date,
                   0 as debit, 
                   COALESCE(grn.total_amount, (SELECT COALESCE(SUM(total), 0) FROM grn_items WHERE grn_id = grn.id)) as credit, 
                   grn.created_at
            FROM goods_receipt_notes grn 
            WHERE grn.service_provider_id = :spid1 AND grn.is_approved = 1
            UNION ALL
            SELECT 'Expense' as type, id, CONCAT('Exp: ', IF(reference != '', reference, 'No Ref')) as ref, expense_date as date,
                   amount as debit, 0 as credit, created_at
            FROM expenses 
            WHERE service_provider_id = :spid2
            UNION ALL
            SELECT 'Payment' as type, id, CONCAT('Pay: ', payment_method, IF(reference != '', CONCAT(' (', reference, ')'), '')) as ref, payment_date as date,
                   amount as debit, 0 as credit, created_at
            FROM supplier_payments 
            WHERE service_provider_id = :spid3 AND status = 'Active'
            UNION ALL
            SELECT 'Supplier Return' as type, id, credit_note_number as ref, note_date as date,
                   total_amount as debit, 0 as credit, created_at
            FROM supplier_returns 
            WHERE service_provider_id = :spid4
            ORDER BY date ASC, created_at ASC
        ";
        $this->db->query($sql);
        $this->db->bind(':spid1', $spId);
        $this->db->bind(':spid2', $spId);
        $this->db->bind(':spid3', $spId);
        $this->db->bind(':spid4', $spId);
        $ledger = $this->db->resultSet();

        $balance = 0;
        $filteredLedger = [];

        foreach ($ledger as $row) {
            $balance += $row->credit;
            $balance -= $row->debit;
            $row->balance = $balance;

            // Apply date filters after computing running balance to keep running balance accurate
            $rowDate = $row->date;
            if (!empty($startDate) && $rowDate < $startDate) continue;
            if (!empty($endDate) && $rowDate > $endDate) continue;

            $filteredLedger[] = $row;
        }

        return array_reverse($filteredLedger);
    }

    /**
     * Get Unified Payment History
     */
    public function getUnifiedPaymentHistory($filters = []) {
        $sqlCustomer = "
            SELECT 'Customer' as entity_type, p.id, p.payment_date, p.payment_method, p.reference, p.amount, p.status, c.name as counterparty_name, u.username as creator_name, p.customer_id as entity_id, 'customer' as category
            FROM customer_payments p
            JOIN customers c ON p.customer_id = c.id
            LEFT JOIN users u ON p.created_by = u.id
        ";
        
        $sqlSupplier = "
            SELECT IF(p.service_provider_id IS NOT NULL AND p.service_provider_id > 0, 'Service Provider', 'Supplier') as entity_type, p.id, p.payment_date, p.payment_method, p.reference, p.amount, p.status, COALESCE(v.name, sp.name) as counterparty_name, u.username as creator_name, COALESCE(p.vendor_id, p.service_provider_id) as entity_id, IF(p.service_provider_id IS NOT NULL AND p.service_provider_id > 0, 'service_provider', 'supplier') as category
            FROM supplier_payments p
            LEFT JOIN vendors v ON p.vendor_id = v.id
            LEFT JOIN service_providers sp ON p.service_provider_id = sp.id
            LEFT JOIN users u ON p.created_by = u.id
        ";

        $sql = "SELECT * FROM (($sqlCustomer) UNION ALL ($sqlSupplier)) as unified WHERE 1=1";

        $binds = [];
        if (!empty($filters['entity_type'])) {
            $sql .= " AND unified.entity_type = :entity_type";
            $binds['entity_type'] = $filters['entity_type'];
        }
        if (!empty($filters['start_date'])) {
            $sql .= " AND unified.payment_date >= :start_date";
            $binds['start_date'] = $filters['start_date'];
        }
        if (!empty($filters['end_date'])) {
            $sql .= " AND unified.payment_date <= :end_date";
            $binds['end_date'] = $filters['end_date'];
        }
        if (!empty($filters['method'])) {
            $sql .= " AND unified.payment_method = :method";
            $binds['method'] = $filters['method'];
        }
        if (!empty($filters['status'])) {
            $sql .= " AND unified.status = :status";
            $binds['status'] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (unified.reference LIKE :search OR unified.counterparty_name LIKE :search2)";
            $binds['search'] = '%' . $filters['search'] . '%';
            $binds['search2'] = '%' . $filters['search'] . '%';
        }

        $sql .= " ORDER BY unified.payment_date DESC, unified.id DESC LIMIT :limit OFFSET :offset";

        $this->db->query($sql);
        foreach ($binds as $k => $v) {
            $this->db->bind(':' . $k, $v);
        }

        $limit = $filters['limit'] ?? 50;
        $offset = $filters['offset'] ?? 0;
        $this->db->bind(':limit', $limit, PDO::PARAM_INT);
        $this->db->bind(':offset', $offset, PDO::PARAM_INT);

        return $this->db->resultSet() ?: [];
    }

    /**
     * Count Unified Payment History for Pagination
     */
    public function countUnifiedPaymentHistory($filters = []) {
        $sqlCustomer = "
            SELECT 'Customer' as entity_type, p.id, p.payment_date, p.payment_method, p.reference, p.amount, p.status, c.name as counterparty_name
            FROM customer_payments p
            JOIN customers c ON p.customer_id = c.id
        ";
        
        $sqlSupplier = "
            SELECT IF(p.service_provider_id IS NOT NULL AND p.service_provider_id > 0, 'Service Provider', 'Supplier') as entity_type, p.id, p.payment_date, p.payment_method, p.reference, p.amount, p.status, COALESCE(v.name, sp.name) as counterparty_name
            FROM supplier_payments p
            LEFT JOIN vendors v ON p.vendor_id = v.id
            LEFT JOIN service_providers sp ON p.service_provider_id = sp.id
        ";

        $sql = "SELECT COUNT(*) as total FROM (($sqlCustomer) UNION ALL ($sqlSupplier)) as unified WHERE 1=1";

        $binds = [];
        if (!empty($filters['entity_type'])) {
            $sql .= " AND unified.entity_type = :entity_type";
            $binds['entity_type'] = $filters['entity_type'];
        }
        if (!empty($filters['start_date'])) {
            $sql .= " AND unified.payment_date >= :start_date";
            $binds['start_date'] = $filters['start_date'];
        }
        if (!empty($filters['end_date'])) {
            $sql .= " AND unified.payment_date <= :end_date";
            $binds['end_date'] = $filters['end_date'];
        }
        if (!empty($filters['method'])) {
            $sql .= " AND unified.payment_method = :method";
            $binds['method'] = $filters['method'];
        }
        if (!empty($filters['status'])) {
            $sql .= " AND unified.status = :status";
            $binds['status'] = $filters['status'];
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (unified.reference LIKE :search OR unified.counterparty_name LIKE :search2)";
            $binds['search'] = '%' . $filters['search'] . '%';
            $binds['search2'] = '%' . $filters['search'] . '%';
        }

        $this->db->query($sql);
        foreach ($binds as $k => $v) {
            $this->db->bind(':' . $k, $v);
        }

        $row = $this->db->single();
        return $row ? (int)$row->total : 0;
    }

    /**
     * Edit Customer Payment
     */
    public function editCustomerPayment($id, $data, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Fetch old payment details
            $this->db->query("SELECT * FROM customer_payments WHERE id = :id");
            $this->db->bind(':id', $id);
            $oldPayment = $this->db->single();

            if (!$oldPayment || $oldPayment->status === 'Reversed') {
                throw new Exception("Payment record not found or is reversed.");
            }

            // 2. Fetch old transactions for the associated journal entry
            $this->db->query("SELECT * FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $oldPayment->journal_entry_id);
            $oldTxs = $this->db->resultSet() ?: [];

            // Reverse Chart of Accounts balance impact of old transactions
            foreach ($oldTxs as $tx) {
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $tx->account_id);
                $acc = $this->db->single();
                if ($acc) {
                    $sql = "UPDATE chart_of_accounts SET balance = balance ";
                    $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "- :debit + :credit " : "+ :debit - :credit ";
                    $sql .= "WHERE id = :id";
                    $this->db->query($sql);
                    $this->db->bind(':debit', $tx->debit);
                    $this->db->bind(':credit', $tx->credit);
                    $this->db->bind(':id', $tx->account_id);
                    $this->db->execute();
                }
            }

            // 3. Revert old allocations
            $this->db->query("SELECT invoice_id FROM customer_payment_allocations WHERE customer_payment_id = :pid AND is_reversed = 0");
            $this->db->bind(':pid', $id);
            $oldAllocations = $this->db->resultSet() ?: [];

            // Mark old allocations as reversed
            $this->db->query("UPDATE customer_payment_allocations SET is_reversed = 1, reversed_by = :uid, reversed_at = CURRENT_TIMESTAMP() WHERE customer_payment_id = :pid AND is_reversed = 0");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':pid', $id);
            $this->db->execute();

            // Reset status for affected invoices
            foreach ($oldAllocations as $alloc) {
                $this->db->query("UPDATE invoices SET status = 'Unpaid' WHERE id = :id");
                $this->db->bind(':id', $alloc->invoice_id);
                $this->db->execute();
            }

            // 4. Update Journal Entry
            $desc = "Customer Payment (Edited): " . $data['method'] . " from Customer ID " . $data['customer_id'];
            $this->db->query("UPDATE journal_entries SET entry_date = :date, reference = :ref, description = :desc WHERE id = :jid");
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':jid', $oldPayment->journal_entry_id);
            $this->db->execute();

            // Remove old transaction lines for this journal entry
            $this->db->query("DELETE FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $oldPayment->journal_entry_id);
            $this->db->execute();

            // Insert new transactions (Debit Asset, Credit AR)
            $assetAccountId = !empty($data['asset_account_id']) ? intval($data['asset_account_id']) : $this->getChequeInHandAccountId();
            $arAccountId = !empty($data['ar_account_id']) ? intval($data['ar_account_id']) : $this->getAccountsReceivableAccountId();

            $newLines = [
                ['account_id' => $assetAccountId, 'debit' => $data['amount'], 'credit' => 0],
                ['account_id' => $arAccountId, 'debit' => 0, 'credit' => $data['amount']]
            ];

            foreach ($newLines as $line) {
                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $oldPayment->journal_entry_id);
                $this->db->bind(':aid', $line['account_id']);
                $this->db->bind(':deb', $line['debit']);
                $this->db->bind(':cred', $line['credit']);
                $this->db->execute();

                // Update Chart of Account Balance with new lines
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $line['account_id']);
                $acc = $this->db->single();
                if ($acc) {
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

            // 5. Update customer_payments record
            $this->db->query("UPDATE customer_payments 
                              SET customer_id = :cid, amount = :amt, payment_date = :date, payment_method = :method, 
                                  reference = :ref, notes = :notes 
                              WHERE id = :id");
            $this->db->bind(':cid', $data['customer_id']);
            $this->db->bind(':amt', $data['amount']);
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':method', $data['method']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':notes', $data['notes'] ?? null);
            $this->db->bind(':id', $id);
            $this->db->execute();

            // 6. Cheque details update/insert
            if ($data['method'] === 'Cheque') {
                $this->db->query("SELECT id FROM cheques WHERE customer_id = :cid AND amount = :amt ORDER BY id DESC LIMIT 1");
                $this->db->bind(':cid', $oldPayment->customer_id);
                $this->db->bind(':amt', $oldPayment->amount);
                $chk = $this->db->single();

                if ($chk) {
                    $this->db->query("UPDATE cheques SET customer_id = :cid, bank_name = :bn, cheque_number = :cn, amount = :amt, banking_date = :bdate WHERE id = :id");
                    $this->db->bind(':cid', $data['customer_id']);
                    $this->db->bind(':bn', $data['cheque_bank']);
                    $this->db->bind(':cn', $data['cheque_number']);
                    $this->db->bind(':amt', $data['amount']);
                    $this->db->bind(':bdate', $data['cheque_date']);
                    $this->db->bind(':id', $chk->id);
                    $this->db->execute();
                } else {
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
            }

            // 7. Handle New Allocations
            $allocatedAmount = 0;
            if (($data['allocation_type'] ?? 'auto') === 'auto') {
                $unpaid = $this->getCustomerUnpaidInvoices($data['customer_id']);
                $remaining = $data['amount'];
                foreach ($unpaid as $inv) {
                    if ($remaining <= 0.01) break;
                    $allocAmt = min($remaining, $inv->balance_due);
                    
                    $this->db->query("INSERT INTO customer_payment_allocations (customer_payment_id, invoice_id, amount) VALUES (:pid, :inv_id, :amt)");
                    $this->db->bind(':pid', $id);
                    $this->db->bind(':inv_id', $inv->id);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    $newPaidSum = $inv->amount_paid + $allocAmt;
                    if ($newPaidSum >= $inv->total_amount - 0.01) {
                        $this->db->query("UPDATE invoices SET status = 'Paid' WHERE id = :id");
                        $this->db->bind(':id', $inv->id);
                        $this->db->execute();
                    }

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            } elseif (($data['allocation_type'] ?? '') === 'manual' && !empty($data['allocations'])) {
                $remaining = $data['amount'];
                foreach ($data['allocations'] as $invoiceId => $allocAmt) {
                    $allocAmt = floatval($allocAmt);
                    if ($allocAmt <= 0) continue;
                    if ($remaining <= 0.01) break;
                    $allocAmt = min($remaining, $allocAmt);

                    $this->db->query("INSERT INTO customer_payment_allocations (customer_payment_id, invoice_id, amount) VALUES (:pid, :inv_id, :amt)");
                    $this->db->bind(':pid', $id);
                    $this->db->bind(':inv_id', $invoiceId);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    $this->db->query("
                        SELECT 
                            (total_amount - COALESCE(CASE WHEN global_discount_type = '%' THEN (total_amount * global_discount_val / 100) ELSE global_discount_val END, 0) + COALESCE(tax_amount, 0)) as total,
                            COALESCE((SELECT SUM(amount) FROM customer_payment_allocations WHERE invoice_id = :iid AND is_reversed = 0), 0) as paid
                        FROM invoices WHERE id = :iid2
                    ");
                    $this->db->bind(':iid', $invoiceId);
                    $this->db->bind(':iid2', $invoiceId);
                    $invCheck = $this->db->single();

                    if ($invCheck && $invCheck->paid >= $invCheck->total - 0.01) {
                        $this->db->query("UPDATE invoices SET status = 'Paid' WHERE id = :id");
                        $this->db->bind(':id', $invoiceId);
                        $this->db->execute();
                    }

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            }

            // Update unallocated amount
            $unallocated = $data['amount'] - $allocatedAmount;
            $this->db->query("UPDATE customer_payments SET unallocated_amount = :uamt WHERE id = :pid");
            $this->db->bind(':uamt', $unallocated);
            $this->db->bind(':pid', $id);
            $this->db->execute();

            // 8. Record Audit Log
            $auditLog = new AuditLog();
            $auditLog->logAction($userId, 'UPDATE', 'Payments', "Edited Customer Payment ID: {$id} (Ref: {$data['reference']}, Amount: {$data['amount']})", $id, $oldPayment, $data);

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->lastError = $e->getMessage();
            $err = "[" . date('Y-m-d H:i:s') . "] editCustomerPayment Error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine() . "\nTrace: " . $e->getTraceAsString() . "\nData: " . json_encode($data) . "\n";
            @file_put_contents(dirname(__DIR__, 2) . '/app_errors.log', $err, FILE_APPEND);
            error_log("editCustomerPayment Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Edit Supplier / Service Provider Payment
     */
    public function editSupplierPayment($id, $data, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Fetch old payment details
            $this->db->query("SELECT * FROM supplier_payments WHERE id = :id");
            $this->db->bind(':id', $id);
            $oldPayment = $this->db->single();

            if (!$oldPayment || $oldPayment->status === 'Reversed') {
                throw new Exception("Payment record not found or is reversed.");
            }

            // 2. Fetch old transactions for journal entry
            $this->db->query("SELECT * FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $oldPayment->journal_entry_id);
            $oldTxs = $this->db->resultSet() ?: [];

            // Reverse Chart of Accounts balance impact of old transactions
            foreach ($oldTxs as $tx) {
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $tx->account_id);
                $acc = $this->db->single();
                if ($acc) {
                    $sql = "UPDATE chart_of_accounts SET balance = balance ";
                    $sql .= in_array($acc->account_type, ['Asset', 'Expense']) ? "- :debit + :credit " : "+ :debit - :credit ";
                    $sql .= "WHERE id = :id";
                    $this->db->query($sql);
                    $this->db->bind(':debit', $tx->debit);
                    $this->db->bind(':credit', $tx->credit);
                    $this->db->bind(':id', $tx->account_id);
                    $this->db->execute();
                }
            }

            // 3. Revert old allocations
            $this->db->query("SELECT grn_id FROM supplier_payment_allocations WHERE supplier_payment_id = :pid AND is_reversed = 0");
            $this->db->bind(':pid', $id);
            $oldAllocations = $this->db->resultSet() ?: [];

            // Mark old allocations as reversed
            $this->db->query("UPDATE supplier_payment_allocations SET is_reversed = 1, reversed_by = :uid, reversed_at = CURRENT_TIMESTAMP() WHERE supplier_payment_id = :pid AND is_reversed = 0");
            $this->db->bind(':uid', $userId);
            $this->db->bind(':pid', $id);
            $this->db->execute();

            // Update GRN statuses for old allocations
            foreach ($oldAllocations as $alloc) {
                $this->updateGRNStatus($alloc->grn_id);
            }

            // 4. Update Journal Entry
            $entityName = !empty($data['supplier_id']) ? "Supplier ID " . $data['supplier_id'] : "Service Provider ID " . $data['service_provider_id'];
            $desc = "Payment (Edited): " . $data['method'] . " to " . $entityName;
            $this->db->query("UPDATE journal_entries SET entry_date = :date, reference = :ref, description = :desc WHERE id = :jid");
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':desc', $desc);
            $this->db->bind(':jid', $oldPayment->journal_entry_id);
            $this->db->execute();

            // Delete old transaction lines
            $this->db->query("DELETE FROM transactions WHERE journal_entry_id = :jid");
            $this->db->bind(':jid', $oldPayment->journal_entry_id);
            $this->db->execute();

            // Credit account determination (2050 Outstanding Cheques if Cheque, or asset account)
            $assetAccId = !empty($data['asset_account_id']) ? intval($data['asset_account_id']) : $this->getChequeInHandAccountId();
            $creditAccountId = ($data['method'] === 'Cheque') 
                ? $this->getOutstandingChequesAccountId() 
                : $assetAccId;

            $apAccountId = !empty($data['ap_account_id']) ? intval($data['ap_account_id']) : $this->getAccountsPayableAccountId();

            $newLines = [
                ['account_id' => $apAccountId, 'debit' => $data['amount'], 'credit' => 0],
                ['account_id' => $creditAccountId, 'debit' => 0, 'credit' => $data['amount']]
            ];

            foreach ($newLines as $line) {
                $this->db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                $this->db->bind(':jid', $oldPayment->journal_entry_id);
                $this->db->bind(':aid', $line['account_id']);
                $this->db->bind(':deb', $line['debit']);
                $this->db->bind(':cred', $line['credit']);
                $this->db->execute();

                // Update Chart of Account Balance with new lines
                $this->db->query("SELECT account_type FROM chart_of_accounts WHERE id = :id");
                $this->db->bind(':id', $line['account_id']);
                $acc = $this->db->single();
                if ($acc) {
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

            // 5. Update supplier_payments record
            $bankAccountId = !empty($data['bank_account_id']) ? intval($data['bank_account_id']) : (!empty($data['asset_account_id']) ? intval($data['asset_account_id']) : null);
            $this->db->query("UPDATE supplier_payments 
                              SET vendor_id = :vid, service_provider_id = :spid, amount = :amt, payment_date = :date, 
                                  payment_method = :method, reference = :ref, notes = :notes, bank_account_id = :bank_account_id 
                              WHERE id = :id");
            $this->db->bind(':vid', !empty($data['supplier_id']) ? $data['supplier_id'] : null);
            $this->db->bind(':spid', !empty($data['service_provider_id']) ? $data['service_provider_id'] : null);
            $this->db->bind(':amt', $data['amount']);
            $this->db->bind(':date', $data['date']);
            $this->db->bind(':method', $data['method']);
            $this->db->bind(':ref', $data['reference']);
            $this->db->bind(':notes', $data['notes'] ?? null);
            $this->db->bind(':bank_account_id', $bankAccountId);
            $this->db->bind(':id', $id);
            $this->db->execute();

            // 6. Cheque details update/insert
            if ($data['method'] === 'Cheque') {
                $this->db->query("SELECT id FROM cheques WHERE supplier_payment_id = :pid LIMIT 1");
                $this->db->bind(':pid', $id);
                $chk = $this->db->single();

                if ($chk) {
                    $this->db->query("UPDATE cheques 
                                      SET vendor_id = :vid, service_provider_id = :spid, bank_name = :bn, 
                                          cheque_number = :cn, amount = :amt, banking_date = :bdate, bank_account_id = :bank_account_id 
                                      WHERE id = :id");
                    $this->db->bind(':vid', !empty($data['supplier_id']) ? $data['supplier_id'] : null);
                    $this->db->bind(':spid', !empty($data['service_provider_id']) ? $data['service_provider_id'] : null);
                    $this->db->bind(':bn', $data['cheque_bank']);
                    $this->db->bind(':cn', $data['cheque_number']);
                    $this->db->bind(':amt', $data['amount']);
                    $this->db->bind(':bdate', $data['cheque_date']);
                    $this->db->bind(':bank_account_id', $bankAccountId);
                    $this->db->bind(':id', $chk->id);
                    $this->db->execute();
                } else {
                    $payeeName = null;
                    if (!empty($data['supplier_id'])) {
                        $this->db->query("SELECT name FROM vendors WHERE id = :vid");
                        $this->db->bind(':vid', $data['supplier_id']);
                        $vRow = $this->db->single();
                        if ($vRow) $payeeName = $vRow->name;
                    } elseif (!empty($data['service_provider_id'])) {
                        $this->db->query("SELECT name FROM service_providers WHERE id = :spid");
                        $this->db->bind(':spid', $data['service_provider_id']);
                        $spRow = $this->db->single();
                        if ($spRow) $payeeName = $spRow->name;
                    }

                    $this->db->query("INSERT INTO cheques (type, vendor_id, service_provider_id, customer_id, payee_name, bank_name, cheque_number, amount, banking_date, status, bank_account_id, supplier_payment_id, created_by) 
                                      VALUES ('Issued', :vid, :spid, NULL, :payee, :bn, :cn, :amt, :bdate, 'Pending', :bank_account_id, :supplier_payment_id, :uid)");
                    $this->db->bind(':vid', !empty($data['supplier_id']) ? $data['supplier_id'] : null);
                    $this->db->bind(':spid', !empty($data['service_provider_id']) ? $data['service_provider_id'] : null);
                    $this->db->bind(':payee', $payeeName);
                    $this->db->bind(':bn', $data['cheque_bank']);
                    $this->db->bind(':cn', $data['cheque_number']);
                    $this->db->bind(':amt', $data['amount']);
                    $this->db->bind(':bdate', $data['cheque_date']);
                    $this->db->bind(':bank_account_id', $bankAccountId);
                    $this->db->bind(':supplier_payment_id', $id);
                    $this->db->bind(':uid', $userId);
                    $this->db->execute();
                }
            }

            // 7. Handle New Allocations
            $allocatedAmount = 0;
            if (($data['allocation_type'] ?? 'auto') === 'auto') {
                $unpaid = !empty($data['supplier_id']) ? $this->getSupplierUnpaidGRNs($data['supplier_id']) : $this->getServiceProviderUnpaidGRNs($data['service_provider_id']);
                $remaining = $data['amount'];
                foreach ($unpaid as $g) {
                    if ($remaining <= 0.01) break;
                    $allocAmt = min($remaining, $g->balance_due);

                    $this->db->query("INSERT INTO supplier_payment_allocations (supplier_payment_id, grn_id, amount) VALUES (:pid, :grn_id, :amt)");
                    $this->db->bind(':pid', $id);
                    $this->db->bind(':grn_id', $g->id);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    $this->updateGRNStatus($g->id);

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            } elseif (($data['allocation_type'] ?? '') === 'manual' && !empty($data['allocations'])) {
                $remaining = $data['amount'];
                foreach ($data['allocations'] as $grnId => $allocAmt) {
                    $allocAmt = floatval($allocAmt);
                    if ($allocAmt <= 0) continue;
                    if ($remaining <= 0.01) break;
                    $allocAmt = min($remaining, $allocAmt);

                    $this->db->query("INSERT INTO supplier_payment_allocations (supplier_payment_id, grn_id, amount) VALUES (:pid, :grn_id, :amt)");
                    $this->db->bind(':pid', $id);
                    $this->db->bind(':grn_id', $grnId);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    $this->updateGRNStatus($grnId);

                    $allocatedAmount += $allocAmt;
                    $remaining -= $allocAmt;
                }
            }

            // Update unallocated amount
            $unallocated = $data['amount'] - $allocatedAmount;
            $this->db->query("UPDATE supplier_payments SET unallocated_amount = :uamt WHERE id = :pid");
            $this->db->bind(':uamt', $unallocated);
            $this->db->bind(':pid', $id);
            $this->db->execute();

            // 8. Audit Log
            $auditLog = new AuditLog();
            $auditLog->logAction($userId, 'UPDATE', 'Payments', "Edited Supplier/Service Provider Payment ID: {$id} (Ref: {$data['reference']}, Amount: {$data['amount']})", $id, $oldPayment, $data);

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->lastError = $e->getMessage();
            $err = "[" . date('Y-m-d H:i:s') . "] editSupplierPayment Error: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine() . "\nTrace: " . $e->getTraceAsString() . "\nData: " . json_encode($data) . "\n";
            @file_put_contents(dirname(__DIR__, 2) . '/app_errors.log', $err, FILE_APPEND);
            error_log("editSupplierPayment Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get Customer-only Payment History
     */
    public function getCustomerPaymentHistory($filters = []) {
        $sql = "
            SELECT 'Customer' as type, p.id, p.payment_date, p.payment_method, p.reference, p.amount, p.status, c.name as counterparty_name, u.username as creator_name
            FROM customer_payments p
            JOIN customers c ON p.customer_id = c.id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE 1=1
        ";

        if (!empty($filters['start_date'])) {
            $sql .= " AND p.payment_date >= :start_date";
        }
        if (!empty($filters['end_date'])) {
            $sql .= " AND p.payment_date <= :end_date";
        }
        if (!empty($filters['method'])) {
            $sql .= " AND p.payment_method = :method";
        }
        if (!empty($filters['status'])) {
            $sql .= " AND p.status = :status";
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (p.reference LIKE :search OR c.name LIKE :search2)";
        }

        $sql .= " ORDER BY payment_date DESC, id DESC LIMIT :limit OFFSET :offset";
        $this->db->query($sql);

        if (!empty($filters['start_date'])) {
            $this->db->bind(':start_date', $filters['start_date']);
        }
        if (!empty($filters['end_date'])) {
            $this->db->bind(':end_date', $filters['end_date']);
        }
        if (!empty($filters['method'])) {
            $this->db->bind(':method', $filters['method']);
        }
        if (!empty($filters['status'])) {
            $this->db->bind(':status', $filters['status']);
        }
        if (!empty($filters['search'])) {
            $this->db->bind(':search', '%' . $filters['search'] . '%');
            $this->db->bind(':search2', '%' . $filters['search'] . '%');
        }

        $limit = $filters['limit'] ?? 50;
        $offset = $filters['offset'] ?? 0;
        $this->db->bind(':limit', $limit, PDO::PARAM_INT);
        $this->db->bind(':offset', $offset, PDO::PARAM_INT);

        return $this->db->resultSet();
    }

    /**
     * Get Customer Payment History Count (for Pagination)
     */
    public function countCustomerPaymentHistory($filters = []) {
        $sql = "
            SELECT COUNT(*) as total
            FROM customer_payments p
            JOIN customers c ON p.customer_id = c.id
            WHERE 1=1
        ";

        if (!empty($filters['start_date'])) {
            $sql .= " AND p.payment_date >= :start_date";
        }
        if (!empty($filters['end_date'])) {
            $sql .= " AND p.payment_date <= :end_date";
        }
        if (!empty($filters['method'])) {
            $sql .= " AND p.payment_method = :method";
        }
        if (!empty($filters['status'])) {
            $sql .= " AND p.status = :status";
        }
        if (!empty($filters['search'])) {
            $sql .= " AND (p.reference LIKE :search OR c.name LIKE :search2)";
        }

        $this->db->query($sql);

        if (!empty($filters['start_date'])) {
            $this->db->bind(':start_date', $filters['start_date']);
        }
        if (!empty($filters['end_date'])) {
            $this->db->bind(':end_date', $filters['end_date']);
        }
        if (!empty($filters['method'])) {
            $this->db->bind(':method', $filters['method']);
        }
        if (!empty($filters['status'])) {
            $this->db->bind(':status', $filters['status']);
        }
        if (!empty($filters['search'])) {
            $this->db->bind(':search', '%' . $filters['search'] . '%');
            $this->db->bind(':search2', '%' . $filters['search'] . '%');
        }

        $row = $this->db->single();
        return $row ? (int)$row->total : 0;
    }

    /**
     * Get Supplier-only Payment History
     */
    public function getSupplierPaymentHistory($filters = []) {
        $sql = "
            SELECT 'Supplier' as type, p.id, p.payment_date, p.payment_method, p.reference, p.amount, p.status, COALESCE(v.name, sp.name) as counterparty_name, u.username as creator_name
            FROM supplier_payments p
            LEFT JOIN vendors v ON p.vendor_id = v.id
            LEFT JOIN service_providers sp ON p.service_provider_id = sp.id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE 1=1
        ";

        if (!empty($filters['start_date'])) {
            $sql .= " AND p.payment_date >= :start_date";
        }
        if (!empty($filters['end_date'])) {
            $sql .= " AND p.payment_date <= :end_date";
        }
        if (!empty($filters['method'])) {
            $sql .= " AND p.payment_method = :method";
        }

        $sql .= " ORDER BY payment_date DESC, id DESC LIMIT :limit OFFSET :offset";
        $this->db->query($sql);

        if (!empty($filters['start_date'])) {
            $this->db->bind(':start_date', $filters['start_date']);
        }
        if (!empty($filters['end_date'])) {
            $this->db->bind(':end_date', $filters['end_date']);
        }
        if (!empty($filters['method'])) {
            $this->db->bind(':method', $filters['method']);
        }

        $limit = $filters['limit'] ?? 50;
        $offset = $filters['offset'] ?? 0;
        $this->db->bind(':limit', $limit, PDO::PARAM_INT);
        $this->db->bind(':offset', $offset, PDO::PARAM_INT);

        return $this->db->resultSet();
    }

    /**
     * Settle Customer unpaid invoices using their available advance credit balance
     */
    public function settleCustomerInvoicesWithCredit($customerId, $userId) {
        try {
            $this->db->beginTransaction();
            $res = $this->settleCustomerInvoicesWithCreditNonTransactional($customerId, $userId);
            $this->db->commit();
            return $res;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("settleCustomerInvoicesWithCredit Error: " . $e->getMessage());
            return false;
        }
    }

    public function settleCustomerInvoicesWithCreditNonTransactional($customerId, $userId) {
        // 1. Get available active customer payments with unallocated_amount > 0
        $this->db->query("SELECT * FROM customer_payments WHERE customer_id = :cid AND status = 'Active' AND unallocated_amount > 0 ORDER BY payment_date ASC");
        $this->db->bind(':cid', $customerId);
        $credits = $this->db->resultSet();

        if (empty($credits)) {
            return false;
        }

        // 2. Get unpaid invoices
        $unpaid = $this->getCustomerUnpaidInvoices($customerId);
        if (empty($unpaid)) {
            return false;
        }

        foreach ($credits as $cred) {
            $remainingCredit = $cred->unallocated_amount;
            
            foreach ($unpaid as &$inv) {
                if ($remainingCredit <= 0.01) break;
                if ($inv->balance_due <= 0.01) continue;

                $allocAmt = min($remainingCredit, $inv->balance_due);

                // Create allocation record
                $this->db->query("INSERT INTO customer_payment_allocations (customer_payment_id, invoice_id, amount) 
                                  VALUES (:pid, :inv_id, :amt)");
                $this->db->bind(':pid', $cred->id);
                $this->db->bind(':inv_id', $inv->id);
                $this->db->bind(':amt', $allocAmt);
                $this->db->execute();

                $inv->amount_paid += $allocAmt;
                $inv->balance_due -= $allocAmt;
                $remainingCredit -= $allocAmt;

                // Update invoice status if fully paid
                if ($inv->amount_paid >= $inv->total_amount - 0.01) {
                    $this->db->query("UPDATE invoices SET status = 'Paid' WHERE id = :id");
                    $this->db->bind(':id', $inv->id);
                    $this->db->execute();
                }
            }

            // Update unallocated amount on the payment
            $this->db->query("UPDATE customer_payments SET unallocated_amount = :uamt WHERE id = :pid");
            $this->db->bind(':uamt', $remainingCredit);
            $this->db->bind(':pid', $cred->id);
            $this->db->execute();
        }
        return true;
    }

    /**
     * Settle Supplier unpaid GRNs using their available advance credit balance
     */
    public function settleSupplierGRNsWithCredit($vendorId, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Get available active supplier payments with unallocated_amount > 0
            $this->db->query("SELECT * FROM supplier_payments WHERE vendor_id = :vid AND status = 'Active' AND unallocated_amount > 0 ORDER BY payment_date ASC");
            $this->db->bind(':vid', $vendorId);
            $credits = $this->db->resultSet();

            if (empty($credits)) {
                throw new Exception("No available supplier credit found.");
            }

            // 2. Get unpaid GRNs
            $unpaid = $this->getSupplierUnpaidGRNs($vendorId);
            if (empty($unpaid)) {
                throw new Exception("No unpaid GRNs found for this supplier.");
            }

            foreach ($credits as $cred) {
                $remainingCredit = $cred->unallocated_amount;

                foreach ($unpaid as &$g) {
                    if ($remainingCredit <= 0.01) break;
                    if ($g->balance_due <= 0.01) continue;

                    $allocAmt = min($remainingCredit, $g->balance_due);

                    // Create allocation record
                    $this->db->query("INSERT INTO supplier_payment_allocations (supplier_payment_id, grn_id, amount) 
                                      VALUES (:pid, :grn_id, :amt)");
                    $this->db->bind(':pid', $cred->id);
                    $this->db->bind(':grn_id', $g->id);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    $g->amount_paid += $allocAmt;
                    $g->balance_due -= $allocAmt;
                    $remainingCredit -= $allocAmt;
                }

                // Update unallocated amount on the payment
                $this->db->query("UPDATE supplier_payments SET unallocated_amount = :uamt WHERE id = :pid");
                $this->db->bind(':uamt', $remainingCredit);
                $this->db->bind(':pid', $cred->id);
                $this->db->execute();
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("settleSupplierGRNsWithCredit Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Settle Service Provider unpaid GRNs using their available advance credit balance
     */
    public function settleServiceProviderGRNsWithCredit($spId, $userId) {
        try {
            $this->db->beginTransaction();

            // 1. Get available active service provider payments with unallocated_amount > 0
            $this->db->query("SELECT * FROM supplier_payments WHERE service_provider_id = :spid AND status = 'Active' AND unallocated_amount > 0 ORDER BY payment_date ASC");
            $this->db->bind(':spid', $spId);
            $credits = $this->db->resultSet();

            if (empty($credits)) {
                throw new Exception("No available service provider credit found.");
            }

            // 2. Get unpaid GRNs
            $unpaid = $this->getServiceProviderUnpaidGRNs($spId);
            if (empty($unpaid)) {
                throw new Exception("No unpaid GRNs found for this service provider.");
            }

            foreach ($credits as $cred) {
                $remainingCredit = $cred->unallocated_amount;

                foreach ($unpaid as &$g) {
                    if ($remainingCredit <= 0.01) break;
                    if ($g->balance_due <= 0.01) continue;

                    $allocAmt = min($remainingCredit, $g->balance_due);

                    // Create allocation record
                    $this->db->query("INSERT INTO supplier_payment_allocations (supplier_payment_id, grn_id, amount) 
                                      VALUES (:pid, :grn_id, :amt)");
                    $this->db->bind(':pid', $cred->id);
                    $this->db->bind(':grn_id', $g->id);
                    $this->db->bind(':amt', $allocAmt);
                    $this->db->execute();

                    $g->amount_paid += $allocAmt;
                    $g->balance_due -= $allocAmt;
                    $remainingCredit -= $allocAmt;
                }

                // Update unallocated amount on the payment
                $this->db->query("UPDATE supplier_payments SET unallocated_amount = :uamt WHERE id = :pid");
                $this->db->bind(':uamt', $remainingCredit);
                $this->db->bind(':pid', $cred->id);
                $this->db->execute();
            }

            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            error_log("settleServiceProviderGRNsWithCredit Error: " . $e->getMessage());
            return false;
        }
    }
}
