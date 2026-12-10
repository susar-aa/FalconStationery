<?php
class RepVarianceService {
    public static function adjustVarianceBilling($routeId, $adjustments, $userId, $force = false) {
        $db = new Database();

        // 1. Auto-apply any remaining pending product substitutions
        self::autoApplyRouteSubstitutions($db, $routeId, $userId);

        // 3. Validate that adjusted bills match the final loaded stock
        if (!$force) {
            // Resolve all bound/merged route IDs for validation
            $routeIds = [intval($routeId)];
            $db->query("SELECT route_binding_id FROM rep_daily_routes WHERE id = :rid LIMIT 1");
            $db->bind(':rid', $routeId);
            $routeRow = $db->single();
            if ($routeRow && $routeRow->route_binding_id) {
                $db->query("SELECT id FROM rep_daily_routes WHERE route_binding_id = :bid");
                $db->bind(':bid', $routeRow->route_binding_id);
                $boundRoutes = $db->resultSet();
                foreach ($boundRoutes as $br) {
                    $routeIds[] = intval($br->id);
                }
            }
            $routeIds = array_unique($routeIds);

            require_once dirname(__DIR__) . '/Models/RepTracking.php';
            $trackingModel = new RepTracking();
            $routeFinalItems = $trackingModel->getRouteFinalLoadingItems($routeId);
            $adjMap = [];
            foreach ($adjustments as $adj) {
                $itemId = intval($adj['item_id']);
                $varOptId = isset($adj['variation_option_id']) && $adj['variation_option_id'] !== '' && $adj['variation_option_id'] !== 'null' ? intval($adj['variation_option_id']) : 0;
                $key = $itemId . '_' . $varOptId;
                $sum = 0.0;
                foreach ($adj['invoice_adjustments'] as $ia) {
                    $sum += floatval($ia['new_qty']);
                }
                $adjMap[$key] = $sum;
            }

            foreach ($routeFinalItems as $item) {
                if (floatval($item->variance) !== 0.0) {
                    $itemId = intval($item->item_id);
                    $varOptId = isset($item->variation_option_id) && $item->variation_option_id !== '' && $item->variation_option_id !== 'null' ? intval($item->variation_option_id) : 0;
                    $key = $itemId . '_' . $varOptId;
                    $expected = floatval($item->final_loaded_qty);
                    $allocated = $adjMap[$key] ?? null;
                    
                    if ($allocated === null) {
                        // Retrieve the current total quantity invoiced for that item/variation from the database
                        $placeholders = [];
                        foreach ($routeIds as $index => $rid) {
                            $placeholders[] = ":rid_val_" . $index;
                        }
                        $placeholdersStr = implode(',', $placeholders);
                        
                        $sql = "SELECT SUM(ii.quantity) as current_qty
                                FROM invoice_items ii
                                JOIN invoices i ON ii.invoice_id = i.id
                                WHERE i.rep_route_id IN ($placeholdersStr) 
                                  AND ii.item_id = :item_id 
                                  AND i.status != 'Voided'";
                        if ($varOptId > 0) {
                            $sql .= " AND ii.variation_option_id = :var_opt_id";
                        } else {
                            $sql .= " AND (ii.variation_option_id IS NULL OR ii.variation_option_id = 0)";
                        }
                        $db->query($sql);
                        foreach ($routeIds as $index => $rid) {
                            $db->bind(":rid_val_" . $index, intval($rid));
                        }
                        $db->bind(':item_id', $itemId);
                        if ($varOptId > 0) {
                            $db->bind(':var_opt_id', $varOptId);
                        }
                        $sumRow = $db->single();
                        $allocated = $sumRow ? floatval($sumRow->current_qty) : 0.0;
                    }
                    
                    if ($allocated > $expected + 0.01) {
                        throw new Exception("Cannot complete Variance Audit. The adjusted bills exceed the final loaded stock for product '{$item->item_name}'. (Loaded: {$expected}, Allocated: {$allocated})");
                    }
                }
            }
        }

        $db->beginTransaction();
        try {
            $db->query("SELECT id FROM chart_of_accounts WHERE account_code = '1200' OR account_name LIKE '%Receivable%' LIMIT 1");
            $arAccRow = $db->single();
            $arAccId = $arAccRow ? intval($arAccRow->id) : null;

            $db->query("SELECT id FROM chart_of_accounts WHERE account_type = 'Revenue' AND (account_code = '4000' OR account_name LIKE '%Sales%' OR account_name LIKE '%Revenue%') LIMIT 1");
            $revAccRow = $db->single();
            if (!$revAccRow) {
                $db->query("SELECT id FROM chart_of_accounts WHERE account_type = 'Revenue' LIMIT 1");
                $revAccRow = $db->single();
            }
            $revAccId = $revAccRow ? intval($revAccRow->id) : null;

            $modifiedInvoices = [];

            foreach ($adjustments as $adj) {
                $itemId = intval($adj['item_id']);
                $varId = isset($adj['variation_option_id']) && $adj['variation_option_id'] !== '' && $adj['variation_option_id'] !== 'null' ? intval($adj['variation_option_id']) : null;
                $invoiceAdjs = $adj['invoice_adjustments'] ?? [];

                foreach ($invoiceAdjs as $ia) {
                    $invoiceId = intval($ia['invoice_id']);
                    $newQty = floatval($ia['new_qty']);

                    $sql = "SELECT ii.id, ii.quantity as old_qty, ii.unit_price, ii.discount_value, ii.discount_type, ii.variation_option_id, i.stock_status, i.invoice_number
                                FROM invoice_items ii
                                JOIN invoices i ON ii.invoice_id = i.id
                                WHERE ii.invoice_id = :iid AND ii.item_id = :item_id";
                    if ($varId !== null) {
                        $sql .= " AND ii.variation_option_id = :var_id";
                    } else {
                        $sql .= " AND (ii.variation_option_id IS NULL OR ii.variation_option_id = 0)";
                    }
                    $db->query($sql);
                    $db->bind(':iid', $invoiceId);
                    $db->bind(':item_id', $itemId);
                    if ($varId !== null) {
                        $db->bind(':var_id', $varId);
                    }
                    $line = $db->single();

                    if ($line) {
                        $oldQty = floatval($line->old_qty);
                        if ($oldQty === $newQty && $newQty !== 0.0) {
                            continue;
                        }

                        $unitPrice = floatval($line->unit_price);
                        $discVal = floatval($line->discount_value);
                        $discType = $line->discount_type;

                        $lineTotal = $newQty * $unitPrice;
                        if ($discType === '%') {
                            $lineTotal -= ($lineTotal * $discVal / 100);
                        } else {
                            $lineTotal -= ($discVal * $newQty);
                        }

                        if ($newQty === 0.0) {
                            $db->query("UPDATE invoice_items SET quantity = 0, loaded_quantity = 0, total = 0 WHERE id = :id");
                            $db->bind(':id', $line->id);
                            $db->execute();
                            error_log("RepVarianceService Safeguard: Preserved item ID {$line->id} with 0 qty for invoice ID {$invoiceId} to preserve historical product records.");
                        } else {
                            $db->query("UPDATE invoice_items SET quantity = :qty, loaded_quantity = :qty, total = :total WHERE id = :id");
                            $db->bind(':qty', $newQty);
                            $db->bind(':total', $lineTotal);
                            $db->bind(':id', $line->id);
                            $db->execute();
                        }

                        $diff = $newQty - $oldQty;
                        if ($varId !== null) {
                            $db->query("UPDATE item_variation_options SET quantity_on_hand = GREATEST(0, CAST(quantity_on_hand AS SIGNED) - :diff) WHERE id = :var_id");
                            $db->bind(':diff', $diff);
                            $db->bind(':var_id', $varId);
                            $db->execute();

                            require_once dirname(__DIR__) . '/Models/Item.php';
                            $itemModel = new Item();
                            $itemModel->updateStockDelta($itemId, -$diff);
                            $itemModel->syncVariationsJsonColumn($itemId);
                        } else {
                            require_once dirname(__DIR__) . '/Models/Item.php';
                            $itemModel = new Item();
                            $itemModel->updateStockDelta($itemId, -$diff);
                        }

                        require_once dirname(__DIR__) . '/Models/StockLedger.php';
                        $ledger = new StockLedger();
                        $db->query("SELECT warehouse_id, cost_price FROM items WHERE id = :id");
                        $db->bind(':id', $itemId);
                        $itemMeta = $db->single();
                        $whId = $itemMeta ? $itemMeta->warehouse_id : null;
                        $itemCost = $itemMeta ? floatval($itemMeta->cost_price > 0 ? $itemMeta->cost_price : 0.00) : 0.00;
                        if ($diff > 0) {
                            $ledger->logMovement($itemId, $varId, 0, $diff, 'Sales Invoice Variance Increase', $line->invoice_number, $whId, $userId, 'Variance Audit Adjust', $itemCost);
                        } else {
                            $ledger->logMovement($itemId, $varId, abs($diff), 0, 'Sales Invoice Variance Decrease', $line->invoice_number, $whId, $userId, 'Variance Audit Adjust', $itemCost);
                        }

                        if (!in_array($invoiceId, $modifiedInvoices)) {
                            $modifiedInvoices[] = $invoiceId;
                        }
                    } else if ($newQty > 0.0) {
                        $db->query("SELECT name, price, cost_price, warehouse_id FROM items WHERE id = :id");
                        $db->bind(':id', $itemId);
                        $itemRow = $db->single();
                        if ($itemRow) {
                            $itemName = $itemRow->name;
                            $unitPrice = floatval($itemRow->price);
                            $discVal = 0.0;
                            $discType = '%';

                            $varOptionIdBind = null;
                            if ($varId !== null) {
                                // Fetch variation details
                                $db->query("
                                    SELECT ivo.price, v.name AS variation_name, vv.value_name
                                    FROM item_variation_options ivo
                                    JOIN variations v ON ivo.variation_id = v.id
                                    JOIN variation_values vv ON ivo.variation_value_id = vv.id
                                    WHERE ivo.id = :var_id LIMIT 1
                                ");
                                $db->bind(':var_id', $varId);
                                $varRow = $db->single();
                                if ($varRow) {
                                    $itemName .= " (" . $varRow->variation_name . ": " . $varRow->value_name . ")";
                                    if (floatval($varRow->price) > 0) {
                                        $unitPrice = floatval($varRow->price);
                                    }
                                    $varOptionIdBind = $varId;
                                }
                            }

                            $lineTotal = $newQty * $unitPrice;

                            $db->query("INSERT INTO invoice_items (invoice_id, item_id, variation_option_id, description, quantity, unit_price, discount_value, discount_type, total)
                                        VALUES (:iid, :item_id, :var_id, :desc, :qty, :unit_price, :disc_val, :disc_type, :total)");
                            $db->bind(':iid', $invoiceId);
                            $db->bind(':item_id', $itemId);
                            $db->bind(':var_id', $varOptionIdBind);
                            $db->bind(':desc', $itemName);
                            $db->bind(':qty', $newQty);
                            $db->bind(':unit_price', $unitPrice);
                            $db->bind(':disc_val', $discVal);
                            $db->bind(':disc_type', $discType);
                            $db->bind(':total', $lineTotal);
                            $db->execute();

                            $db->query("SELECT invoice_number, stock_status FROM invoices WHERE id = :iid");
                            $db->bind(':iid', $invoiceId);
                            $invMeta = $db->single();
                            $invNum = $invMeta ? $invMeta->invoice_number : '';

                            if ($varId !== null) {
                                $db->query("UPDATE item_variation_options SET quantity_on_hand = GREATEST(0, CAST(quantity_on_hand AS SIGNED) - :qty) WHERE id = :var_id");
                                $db->bind(':qty', $newQty);
                                $db->bind(':var_id', $varId);
                                $db->execute();

                                require_once dirname(__DIR__) . '/Models/Item.php';
                                $itemModel = new Item();
                                $itemModel->updateStockDelta($itemId, -$newQty);
                                $itemModel->syncVariationsJsonColumn($itemId);
                            } else {
                                require_once dirname(__DIR__) . '/Models/Item.php';
                                $itemModel = new Item();
                                $itemModel->updateStockDelta($itemId, -$newQty);
                            }

                            require_once dirname(__DIR__) . '/Models/StockLedger.php';
                            $ledger = new StockLedger();
                            $whId = $itemRow->warehouse_id;
                            $itemCost = floatval($itemRow->cost_price > 0 ? $itemRow->cost_price : 0.00);
                            $remarks = 'Variance Audit Adjust - Sales Invoice Added (Qty: ' . $newQty . ')';
                            $ledger->logMovement($itemId, $varId, 0, $newQty, 'Sales Invoice Variance Increase', $invNum, $whId, $userId, $remarks, $itemCost);

                            if (!in_array($invoiceId, $modifiedInvoices)) {
                                $modifiedInvoices[] = $invoiceId;
                            }
                        }
                    }
                }
            }

            foreach ($modifiedInvoices as $invId) {
                $db->query("SELECT SUM(total) as subtotal FROM invoice_items WHERE invoice_id = :id");
                $db->bind(':id', $invId);
                $subrow = $db->single();
                $subtotal = $subrow ? floatval($subrow->subtotal) : 0.0;

                $db->query("SELECT total_amount, global_discount_val, global_discount_type, tax_rate_id, tax_amount, journal_entry_id FROM invoices WHERE id = :id");
                $db->bind(':id', $invId);
                $invRow = $db->single();

                if ($invRow) {
                    $oldSub = floatval($invRow->total_amount);
                    $oldDiscVal = floatval($invRow->global_discount_val);
                    $oldDiscType = $invRow->global_discount_type;
                    $oldDisc = ($oldDiscType === '%') ? ($oldSub * $oldDiscVal / 100) : $oldDiscVal;
                    $oldGrand = ($oldSub - $oldDisc) + floatval($invRow->tax_amount);

                    $disc = ($oldDiscType === '%') ? ($subtotal * $oldDiscVal / 100) : $oldDiscVal;
                    $taxVal = 0.0;

                    if ($invRow->tax_rate_id) {
                        $db->query("SELECT rate_percentage FROM tax_rates WHERE id = :tid");
                        $db->bind(':tid', $invRow->tax_rate_id);
                        $taxRateRow = $db->single();
                        if ($taxRateRow) {
                            $taxVal = ($subtotal - $disc) * floatval($taxRateRow->rate_percentage) / 100;
                        }
                    } else if (floatval($invRow->tax_amount ?? 0) > 0 && $oldSub > 0) {
                        $taxRate = floatval($invRow->tax_amount) / $oldSub;
                        $taxVal = ($subtotal - $disc) * $taxRate;
                    }

                    $grandTotal = max(0.0, ($subtotal - $disc) + $taxVal);

                    $db->query("UPDATE invoices SET total_amount = :sub, tax_amount = :tax, grand_total = :grand WHERE id = :id");
                    $db->bind(':sub', $subtotal);
                    $db->bind(':tax', $taxVal);
                    $db->bind(':grand', $grandTotal);
                    $db->bind(':id', $invId);
                    $db->execute();

                    self::syncInvoicePaymentStatus($db, $invId, $grandTotal);

                    $jid = $invRow->journal_entry_id;
                    if ($jid) {
                        $db->query("SELECT status, reference FROM journal_entries WHERE id = :jid");
                        $db->bind(':jid', $jid);
                        $jeRow = $db->single();
                        $jeStatus = $jeRow ? $jeRow->status : 'Draft';
                        $invNum = $jeRow ? $jeRow->reference : ($invRow->invoice_number ?? $invId);

                        $diffGrand = $grandTotal - $oldGrand;
                        $diffTax = $taxVal - floatval($invRow->tax_amount ?? 0);
                        $diffRev = $diffGrand - $diffTax;

                        if ($jeStatus === 'Posted') {
                            // BUG-3 FIX: Never mutate posted transaction rows directly.
                            // Create a new formal Reversing/Adjustment Journal Entry for the delta (with unique reference).
                            if (abs($diffGrand) > 0.001) {
                                $adjRef = 'VAR-ADJ-' . $invNum . '-' . substr(uniqid('', true), -4);
                                $db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) 
                                                  VALUES (CURDATE(), :ref, :desc, :uid, 'Posted')");
                                $db->bind(':ref', $adjRef);
                                $db->bind(':desc', 'Sales Invoice Variance Adjustment - Invoice #' . $invNum);
                                $db->bind(':uid', $userId);
                                $db->execute();
                                $adjJid = $db->lastInsertId();

                                // Resolve Tax Payable (2110) if tax changed
                                $taxAccId = null;
                                if (abs($diffTax) > 0.001) {
                                    $db->query("SELECT id FROM chart_of_accounts WHERE account_code = '2110' AND is_active = 1 LIMIT 1");
                                    $tRow = $db->single();
                                    $taxAccId = $tRow ? intval($tRow->id) : null;
                                    if (!$taxAccId) {
                                        $diffRev = $diffGrand;
                                        $diffTax = 0.0;
                                    }
                                }

                                // 1. AR (1200)
                                if ($arAccId && abs($diffGrand) > 0.001) {
                                    $arDeb = $diffGrand > 0 ? $diffGrand : 0.0;
                                    $arCred = $diffGrand < 0 ? abs($diffGrand) : 0.0;
                                    $db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                    $db->bind(':jid', $adjJid);
                                    $db->bind(':aid', $arAccId);
                                    $db->bind(':deb', $arDeb);
                                    $db->bind(':cred', $arCred);
                                    $db->execute();
                                    $db->updateAccountBalance($arAccId, $arDeb, $arCred);
                                }
                                // 2. Sales Revenue (4000)
                                if ($revAccId && abs($diffRev) > 0.001) {
                                    $revDeb = $diffRev < 0 ? abs($diffRev) : 0.0;
                                    $revCred = $diffRev > 0 ? $diffRev : 0.0;
                                    $db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                    $db->bind(':jid', $adjJid);
                                    $db->bind(':aid', $revAccId);
                                    $db->bind(':deb', $revDeb);
                                    $db->bind(':cred', $revCred);
                                    $db->execute();
                                    $db->updateAccountBalance($revAccId, $revDeb, $revCred);
                                }
                                // 3. Tax Payable (2110)
                                if ($taxAccId && abs($diffTax) > 0.001) {
                                    $taxDeb = $diffTax < 0 ? abs($diffTax) : 0.0;
                                    $taxCred = $diffTax > 0 ? $diffTax : 0.0;
                                    $db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                    $db->bind(':jid', $adjJid);
                                    $db->bind(':aid', $taxAccId);
                                    $db->bind(':deb', $taxDeb);
                                    $db->bind(':cred', $taxCred);
                                    $db->execute();
                                    $db->updateAccountBalance($taxAccId, $taxDeb, $taxCred);
                                }
                            }
                        } else {
                            // Entry is Draft: adjust AR debit and Revenue credit by the same delta so Debits == Credits
                            if (abs($diffGrand) > 0.001) {
                                if ($arAccId) {
                                    $db->query("UPDATE transactions SET debit = GREATEST(0, debit + :diff) WHERE journal_entry_id = :jid AND account_id = :aid AND debit > 0 LIMIT 1");
                                    $db->bind(':diff', $diffGrand);
                                    $db->bind(':jid', $jid);
                                    $db->bind(':aid', $arAccId);
                                    $db->execute();
                                }
                                if ($revAccId) {
                                    $db->query("UPDATE transactions SET credit = GREATEST(0, credit + :diff) WHERE journal_entry_id = :jid AND account_id = :aid AND credit > 0 LIMIT 1");
                                    $db->bind(':diff', $diffGrand);
                                    $db->bind(':jid', $jid);
                                    $db->bind(':aid', $revAccId);
                                    $db->execute();
                                }
                            }
                        }
                    }
                }
            }

            foreach ($modifiedInvoices as $mInvId) {
                try {
                    $db->query("SELECT * FROM invoice_items WHERE invoice_id = :iid");
                    $db->bind(':iid', $mInvId);
                    $currItems = $db->resultSet();
                    require_once dirname(__DIR__) . '/Models/AuditLog.php';
                    $auditLog = new AuditLog();
                    $auditLog->logAction($userId, 'VARIANCE_AUDIT', 'RepTracking', "Rep Route Variance Audit processed on Invoice #{$mInvId}", $mInvId, null, [
                        'invoice_id' => $mInvId,
                        'item_lines' => $currItems
                    ]);
                } catch (Throwable $tAudit) {
                    error_log("Audit log failed for rep variance audit: " . $tAudit->getMessage());
                }
            }

            // Resolve all bound/merged route IDs to transition them together
            $routeIds = [intval($routeId)];
            $db->query("SELECT route_binding_id FROM rep_daily_routes WHERE id = :rid LIMIT 1");
            $db->bind(':rid', $routeId);
            $routeRow = $db->single();
            if ($routeRow && $routeRow->route_binding_id) {
                $db->query("SELECT id FROM rep_daily_routes WHERE route_binding_id = :bid");
                $db->bind(':bid', $routeRow->route_binding_id);
                $boundRoutes = $db->resultSet();
                foreach ($boundRoutes as $br) {
                    $routeIds[] = intval($br->id);
                }
            }
            $routeIds = array_unique($routeIds);
            
            $placeholders = [];
            foreach ($routeIds as $index => $id) {
                $placeholders[] = ":rid_fin_" . $index;
            }
            $placeholdersStr = implode(',', $placeholders);

            // Check if all associated deliveries are already Finalized
            $db->query("
                SELECT COUNT(*) as total_dels,
                       SUM(CASE WHEN status = 'Finalized' THEN 1 ELSE 0 END) as finalized_dels
                FROM deliveries 
                WHERE rep_route_id IN ($placeholdersStr) OR secondary_rep_route_id IN ($placeholdersStr)
            ");
            foreach ($routeIds as $index => $id) {
                $db->bind(":rid_fin_" . $index, intval($id));
            }
            $delMeta = $db->single();
            $totalDels = $delMeta ? intval($delMeta->total_dels) : 0;
            $finalizedDels = $delMeta ? intval($delMeta->finalized_dels) : 0;

            $targetRouteStatus = ($totalDels > 0 && $totalDels === $finalizedDels) ? 'Finalized' : 'Finalizing';

            $db->query("UPDATE rep_daily_routes SET status = :st WHERE id IN ($placeholdersStr)");
            $db->bind(':st', $targetRouteStatus);
            foreach ($routeIds as $index => $id) {
                $db->bind(":rid_fin_" . $index, intval($id));
            }
            $db->execute();

            $db->commit();
            return ['status' => 'success', 'message' => 'Variances reconciled and bills adjusted successfully!'];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function autoApplyRouteSubstitutions($db, $routeId, $userId) {
        $db->query("SELECT id FROM product_substitutions WHERE route_id = :rid AND status = 'Pending Bill Update'");
        $db->bind(':rid', $routeId);
        $subs = $db->resultSet() ?: [];
        foreach ($subs as $sub) {
            try {
                self::executeApplySubstitution($db, intval($sub->id), 'replacement', $userId);
            } catch (Throwable $e) {
                error_log("Auto-applying substitution ID {$sub->id} failed: " . $e->getMessage());
            }
        }
    }

    public static function executeApplySubstitution($db, $subId, $pricingChoice, $userId) {
        // Fetch substitution details
        $db->query("SELECT * FROM product_substitutions WHERE id = :id AND status = 'Pending Bill Update'");
        $db->bind(':id', $subId);
        $sub = $db->single();

        if (!$sub) {
            throw new Exception("Pending substitution not found or already applied");
        }

        // Find affected invoices on this route that contain the original product
        $routeIds = [intval($sub->route_id)];
        $db->query("SELECT route_binding_id FROM rep_daily_routes WHERE id = :rid LIMIT 1");
        $db->bind(':rid', $sub->route_id);
        $routeRow = $db->single();
        if ($routeRow && $routeRow->route_binding_id) {
            $db->query("SELECT id FROM rep_daily_routes WHERE route_binding_id = :bid");
            $db->bind(':bid', $routeRow->route_binding_id);
            $boundRoutes = $db->resultSet();
            foreach ($boundRoutes as $br) {
                $routeIds[] = intval($br->id);
            }
        }
        $routeIds = array_unique($routeIds);
        
        $placeholders = [];
        foreach ($routeIds as $index => $id) {
            $placeholders[] = ":rid_sub_" . $index;
        }
        $placeholdersStr = implode(',', $placeholders);

        // Fetch affected invoices
        $sql = "
            SELECT DISTINCT i.id, i.invoice_number, i.total_amount
            FROM invoices i
            JOIN invoice_items ii ON i.id = ii.invoice_id
            WHERE i.rep_route_id IN ($placeholdersStr) AND ii.item_id = :oid AND i.status != 'Voided'
        ";
        if ($sub->original_variation_option_id) {
            $sql .= " AND ii.variation_option_id = :ovar_id";
        } else {
            $sql .= " AND (ii.variation_option_id IS NULL OR ii.variation_option_id = 0)";
        }
        $db->query($sql);
        foreach ($routeIds as $index => $id) {
            $db->bind(":rid_sub_" . $index, intval($id));
        }
        $db->bind(':oid', $sub->original_item_id);
        if ($sub->original_variation_option_id) {
            $db->bind(':ovar_id', $sub->original_variation_option_id);
        }
        $invoices = $db->resultSet() ?: [];

        if (empty($invoices)) {
            // If no active invoices on this route contain the original product,
            // mark the substitution record as Applied so it does not block variance reconciliation.
            $db->query("UPDATE product_substitutions SET status = 'Applied', pricing_choice = :choice WHERE id = :id");
            $db->bind(':choice', $pricingChoice);
            $db->bind(':id', $subId);
            $db->execute();
            return;
        }

        // Fetch original and replacement items
        $db->query("SELECT name, price AS selling_price FROM items WHERE id = :id");
        $db->bind(':id', $sub->original_item_id);
        $origProduct = $db->single();

        if (!$origProduct) {
            $db->query("SELECT description as name FROM invoice_items WHERE item_id = :oid LIMIT 1");
            $db->bind(':oid', $sub->original_item_id);
            $iiRow = $db->single();
            
            $origName = $iiRow ? $iiRow->name : 'Deleted Product';
            $origProduct = (object)[
                'name' => $origName,
                'selling_price' => 0.00
            ];
        }

        $db->query("SELECT name, price AS selling_price FROM items WHERE id = :id");
        $db->bind(':id', $sub->replacement_item_id);
        $replProduct = $db->single();
        if (!$replProduct) {
            throw new Exception("Replacement product not found in the master data.");
        }

        if ($sub->replacement_variation_option_id) {
            $db->query("SELECT price FROM item_variation_options WHERE id = :rvar_id LIMIT 1");
            $db->bind(':rvar_id', $sub->replacement_variation_option_id);
            $rvarRow = $db->single();
            if ($rvarRow && floatval($rvarRow->price) > 0) {
                $replPrice = floatval($rvarRow->price);
            } else {
                $replPrice = floatval($replProduct->selling_price);
            }
        } else {
            $replPrice = floatval($replProduct->selling_price);
        }

        if ($sub->original_variation_option_id) {
            $db->query("SELECT price FROM item_variation_options WHERE id = :ovar_id LIMIT 1");
            $db->bind(':ovar_id', $sub->original_variation_option_id);
            $ovarRow = $db->single();
            if ($ovarRow && floatval($ovarRow->price) > 0) {
                $origPrice = floatval($ovarRow->price);
            } else {
                $origPrice = floatval($origProduct->selling_price);
            }
        } else {
            $origPrice = floatval($origProduct->selling_price);
        }

        $priceChoice = ($pricingChoice === 'original') ? $origPrice : $replPrice;

        $replDescription = $replProduct->name;
        if ($sub->replacement_variation_option_id) {
            $db->query("
                SELECT v.name AS variation_name, vv.value_name
                FROM item_variation_options ivo
                JOIN variations v ON ivo.variation_id = v.id
                JOIN variation_values vv ON ivo.variation_value_id = vv.id
                WHERE ivo.id = :rvar_id LIMIT 1
            ");
            $db->bind(':rvar_id', $sub->replacement_variation_option_id);
            $vRow = $db->single();
            if ($vRow) {
                $replDescription .= " (" . $vRow->variation_name . ": " . $vRow->value_name . ")";
            }
        }

        // Fetch accounts for billing adjustments
        $db->query("SELECT id FROM chart_of_accounts WHERE account_code = '1200' OR account_name LIKE '%Receivable%' LIMIT 1");
        $arAccRow = $db->single();
        $arAccId = $arAccRow ? intval($arAccRow->id) : null;

        $db->query("SELECT id FROM chart_of_accounts WHERE account_type = 'Revenue' AND (account_code = '4000' OR account_name LIKE '%Sales%' OR account_name LIKE '%Revenue%') LIMIT 1");
        $revAccRow = $db->single();
        if (!$revAccRow) {
            $db->query("SELECT id FROM chart_of_accounts WHERE account_type = 'Revenue' LIMIT 1");
            $revAccRow = $db->single();
        }
        $revAccId = $revAccRow ? intval($revAccRow->id) : null;

        foreach ($invoices as $invoice) {
            // Find the item details in this invoice
            $sql = "SELECT id, quantity, discount_value, discount_type, total FROM invoice_items WHERE invoice_id = :iid AND item_id = :item_id";
            if ($sub->original_variation_option_id) {
                $sql .= " AND variation_option_id = :ovar_id";
            } else {
                $sql .= " AND (variation_option_id IS NULL OR variation_option_id = 0)";
            }
            $db->query($sql);
            $db->bind(':iid', $invoice->id);
            $db->bind(':item_id', $sub->original_item_id);
            if ($sub->original_variation_option_id) {
                $db->bind(':ovar_id', $sub->original_variation_option_id);
            }
            $invoiceItem = $db->single();

            if ($invoiceItem) {
                $qty = floatval($invoiceItem->quantity);
                $discVal = floatval($invoiceItem->discount_value);
                $discType = $invoiceItem->discount_type;

                $newTotal = $qty * $priceChoice;
                if ($discType === '%') {
                    $newTotal -= ($newTotal * $discVal / 100);
                } else {
                    $newTotal -= ($discVal * $qty);
                }

                // Update the invoice item to refer to the new product description and ID
                $db->query("UPDATE invoice_items 
                            SET item_id = :new_item_id, variation_option_id = :new_var_id, description = :desc, unit_price = :price, total = :total
                            WHERE id = :id");
                $db->bind(':new_item_id', $sub->replacement_item_id);
                $db->bind(':new_var_id', $sub->replacement_variation_option_id);
                $db->bind(':desc', $replDescription);
                $db->bind(':price', $priceChoice);
                $db->bind(':total', $newTotal);
                $db->bind(':id', $invoiceItem->id);
                $db->execute();

                // Recalculate invoice totals
                $db->query("SELECT SUM(total) as subtotal FROM invoice_items WHERE invoice_id = :id");
                $db->bind(':id', $invoice->id);
                $subrow = $db->single();
                $subtotal = $subrow ? floatval($subrow->subtotal) : 0.0;

                $db->query("SELECT total_amount, global_discount_val, global_discount_type, tax_rate_id, tax_amount, journal_entry_id FROM invoices WHERE id = :id");
                $db->bind(':id', $invoice->id);
                $invRow = $db->single();

                if ($invRow) {
                    $oldSub = floatval($invRow->total_amount);
                    $oldDiscVal = floatval($invRow->global_discount_val);
                    $oldDiscType = $invRow->global_discount_type;
                    $oldDisc = ($oldDiscType === '%') ? ($oldSub * $oldDiscVal / 100) : $oldDiscVal;
                    $oldGrand = ($oldSub - $oldDisc) + floatval($invRow->tax_amount);

                    $disc = ($oldDiscType === '%') ? ($subtotal * $oldDiscVal / 100) : $oldDiscVal;
                    $taxVal = 0.0;

                    if ($invRow->tax_rate_id) {
                        $db->query("SELECT rate_percentage FROM tax_rates WHERE id = :tid");
                        $db->bind(':tid', $invRow->tax_rate_id);
                        $taxRateRow = $db->single();
                        if ($taxRateRow) {
                            $taxVal = ($subtotal - $disc) * floatval($taxRateRow->rate_percentage) / 100;
                        }
                    } else if (floatval($invRow->tax_amount ?? 0) > 0 && $oldSub > 0) {
                        $taxRate = floatval($invRow->tax_amount) / $oldSub;
                        $taxVal = ($subtotal - $disc) * $taxRate;
                    }

                    $grandTotal = max(0.0, ($subtotal - $disc) + $taxVal);

                    $db->query("UPDATE invoices SET total_amount = :sub, tax_amount = :tax, grand_total = :grand WHERE id = :id");
                    $db->bind(':sub', $subtotal);
                    $db->bind(':tax', $taxVal);
                    $db->bind(':grand', $grandTotal);
                    $db->bind(':id', $invoice->id);
                    $db->execute();

                    self::syncInvoicePaymentStatus($db, $invoice->id, $grandTotal);

                    $jid = $invRow->journal_entry_id;
                    if ($jid) {
                        $db->query("SELECT status, reference FROM journal_entries WHERE id = :jid");
                        $db->bind(':jid', $jid);
                        $jeRow = $db->single();
                        $jeStatus = $jeRow ? $jeRow->status : 'Draft';
                        $invNum = $jeRow ? $jeRow->reference : ($invRow->invoice_number ?? $invoice->id);

                        $diffGrand = $grandTotal - $oldGrand;
                        $diffTax = $taxVal - floatval($invRow->tax_amount ?? 0);
                        $diffRev = $diffGrand - $diffTax;

                        if ($jeStatus === 'Posted') {
                            // BUG-3 FIX: Never mutate posted transaction rows directly.
                            // Create a new formal Reversing/Adjustment Journal Entry for the delta (with unique reference).
                            if (abs($diffGrand) > 0.001) {
                                $adjRef = 'VAR-ADJ-' . $invNum . '-' . substr(uniqid('', true), -4);
                                $db->query("INSERT INTO journal_entries (entry_date, reference, description, created_by, status) 
                                                  VALUES (CURDATE(), :ref, :desc, :uid, 'Posted')");
                                $db->bind(':ref', $adjRef);
                                $db->bind(':desc', 'Sales Invoice Variance Adjustment - Invoice #' . $invNum);
                                $db->bind(':uid', $userId);
                                $db->execute();
                                $adjJid = $db->lastInsertId();

                                // Resolve Tax Payable (2110) if tax changed
                                $taxAccId = null;
                                if (abs($diffTax) > 0.001) {
                                    $db->query("SELECT id FROM chart_of_accounts WHERE account_code = '2110' AND is_active = 1 LIMIT 1");
                                    $tRow = $db->single();
                                    $taxAccId = $tRow ? intval($tRow->id) : null;
                                    if (!$taxAccId) {
                                        $diffRev = $diffGrand;
                                        $diffTax = 0.0;
                                    }
                                }

                                // 1. AR (1200)
                                if ($arAccId && abs($diffGrand) > 0.001) {
                                    $arDeb = $diffGrand > 0 ? $diffGrand : 0.0;
                                    $arCred = $diffGrand < 0 ? abs($diffGrand) : 0.0;
                                    $db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                    $db->bind(':jid', $adjJid);
                                    $db->bind(':aid', $arAccId);
                                    $db->bind(':deb', $arDeb);
                                    $db->bind(':cred', $arCred);
                                    $db->execute();
                                    $db->updateAccountBalance($arAccId, $arDeb, $arCred);
                                }
                                // 2. Sales Revenue (4000)
                                if ($revAccId && abs($diffRev) > 0.001) {
                                    $revDeb = $diffRev < 0 ? abs($diffRev) : 0.0;
                                    $revCred = $diffRev > 0 ? $diffRev : 0.0;
                                    $db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                    $db->bind(':jid', $adjJid);
                                    $db->bind(':aid', $revAccId);
                                    $db->bind(':deb', $revDeb);
                                    $db->bind(':cred', $revCred);
                                    $db->execute();
                                    $db->updateAccountBalance($revAccId, $revDeb, $revCred);
                                }
                                // 3. Tax Payable (2110)
                                if ($taxAccId && abs($diffTax) > 0.001) {
                                    $taxDeb = $diffTax < 0 ? abs($diffTax) : 0.0;
                                    $taxCred = $diffTax > 0 ? $diffTax : 0.0;
                                    $db->query("INSERT INTO transactions (journal_entry_id, account_id, debit, credit) VALUES (:jid, :aid, :deb, :cred)");
                                    $db->bind(':jid', $adjJid);
                                    $db->bind(':aid', $taxAccId);
                                    $db->bind(':deb', $taxDeb);
                                    $db->bind(':cred', $taxCred);
                                    $db->execute();
                                    $db->updateAccountBalance($taxAccId, $taxDeb, $taxCred);
                                }
                            }
                        } else {
                            // Entry is Draft: adjust AR debit and Revenue credit by the same delta so Debits == Credits
                            if (abs($diffGrand) > 0.001) {
                                if ($arAccId) {
                                    $db->query("UPDATE transactions SET debit = GREATEST(0, debit + :diff) WHERE journal_entry_id = :jid AND account_id = :aid AND debit > 0 LIMIT 1");
                                    $db->bind(':diff', $diffGrand);
                                    $db->bind(':jid', $jid);
                                    $db->bind(':aid', $arAccId);
                                    $db->execute();
                                }
                                if ($revAccId) {
                                    $db->query("UPDATE transactions SET credit = GREATEST(0, credit + :diff) WHERE journal_entry_id = :jid AND account_id = :aid AND credit > 0 LIMIT 1");
                                    $db->bind(':diff', $diffGrand);
                                    $db->bind(':jid', $jid);
                                    $db->bind(':aid', $revAccId);
                                    $db->execute();
                                }
                            }
                        }
                    }
                }
            }
        }

        // Update status of the substitution record
        $db->query("UPDATE product_substitutions SET status = 'Applied', pricing_choice = :choice WHERE id = :id");
        $db->bind(':choice', $pricingChoice);
        $db->bind(':id', $subId);
        $db->execute();
    }

    /**
     * Re-evaluate invoice payment status after invoice total changes without altering allocations.
     */
    private static function syncInvoicePaymentStatus($db, int $invoiceId, float $grandTotal): void {
        $db->query("SELECT status FROM invoices WHERE id = :id LIMIT 1");
        $db->bind(':id', $invoiceId);
        $inv = $db->single();
        if (!$inv || in_array($inv->status ?? '', ['Voided', 'Cancelled'], true)) {
            return;
        }

        $db->query("SELECT COALESCE(SUM(amount), 0) as paid_sum FROM customer_payment_allocations WHERE invoice_id = :iid AND is_reversed = 0");
        $db->bind(':iid', $invoiceId);
        $allocRow = $db->single();
        $paidSum = $allocRow ? floatval($allocRow->paid_sum) : 0.0;

        if ($grandTotal > 0 && $paidSum >= $grandTotal - 0.01) {
            $newStatus = 'Paid';
        } elseif ($paidSum > 0.01) {
            $newStatus = 'Partially Paid';
        } else {
            $newStatus = 'Unpaid';
        }

        if ($inv->status !== $newStatus) {
            $db->query("UPDATE invoices SET status = :st WHERE id = :id");
            $db->bind(':st', $newStatus);
            $db->bind(':id', $invoiceId);
            $db->execute();
        }
    }
}
