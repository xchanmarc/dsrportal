<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id'])) { die("Access Denied"); }

// AUTO-PATCH DATABASE
try { $pdo->exec("ALTER TABLE dsr_reports ADD COLUMN is_draft TINYINT(1) DEFAULT 0 AFTER no_sales"); } catch (PDOException $e) {}
try { $pdo->exec("ALTER TABLE dsr_expenses MODIFY COLUMN payment_source VARCHAR(50) DEFAULT 'Petty Cash'"); } catch (PDOException $e) {}
$pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, action VARCHAR(100) NOT NULL, details TEXT NOT NULL, ip_address VARCHAR(45), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sales_agents (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, status ENUM('Active', 'Inactive') DEFAULT 'Active', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->beginTransaction();

        $store_id = $_SESSION['user_id'];
        $report_date = $_POST['report_date'];
        $no_sales = isset($_POST['no_sales']) ? 1 : 0;
        $is_draft = isset($_POST['is_draft']) ? intval($_POST['is_draft']) : 0;
        
        $inq_walkin = intval($_POST['inquiry_walkin'] ?? 0);
        $inq_phone = intval($_POST['inquiry_phone'] ?? 0);
        $inq_fb = intval($_POST['inquiry_facebook'] ?? 0);
        $inq_viber = intval($_POST['inquiry_viber'] ?? 0);
        
        // --- 1. PROCESS SALES ---
        $cash_sales = 0; $bank_sales = 0; $sales_items = []; 
        
        if($no_sales == 0 && isset($_POST['grid_total'])) {
            $count = count($_POST['grid_total']);
            for($i = 0; $i < $count; $i++) {
                
                $totalVal = floatval(str_replace(',', '', $_POST['grid_total'][$i])); 
                $ci = floatval($_POST['h_ci'][$i] ?? 0); $cl = floatval($_POST['h_cl'][$i] ?? 0); $cm = floatval($_POST['h_cm'][$i] ?? 0);
                $bi = floatval($_POST['h_bi'][$i] ?? 0); $bl = floatval($_POST['h_bl'][$i] ?? 0); $bm = floatval($_POST['h_bm'][$i] ?? 0);
                $bName = $_POST['h_bank_name'][$i] ?? '';
                $chi = floatval($_POST['h_chi'][$i] ?? 0); $chl = floatval($_POST['h_chl'][$i] ?? 0); $chm = floatval($_POST['h_chm'][$i] ?? 0);
                $chBank = $_POST['h_ch_bank'][$i] ?? '';
                $status = $_POST['h_status'][$i] ?? 'Standard'; $netAmount = floatval($_POST['h_net'][$i] ?? $totalVal); 
                $recStoreId = intval($_POST['h_rec'][$i] ?? 0);
                $ewtDeduction = floatval($_POST['h_ewt'][$i] ?? 0);
                $prevCR = $_POST['h_prev_cr'][$i] ?? '';
                $adjReason = $_POST['h_reason'][$i] ?? '';

                $si_text = trim($_POST['grid_si_num'][$i] ?? '');
                $cr_text = trim($_POST['grid_cr_num'][$i] ?? '');
                $client_text = trim($_POST['grid_client'][$i] ?? '');
                $item_text = trim($_POST['grid_item'][$i] ?? '');

                if($totalVal > 0 || $status === 'Advanced' || $status === 'Cancelled' || $si_text !== '' || $cr_text !== '' || $client_text !== '' || $item_text !== '') {
                    $rowCash = $ci + $cl + $cm; 
                    $rowBank = $bi + $bl + $bm + $chi + $chl + $chm; 
                    
                    if ($status === 'Standard' || $status === 'EWT' || $status === 'DownPayment' || $status === 'BalancePayment') { 
                        if ($recStoreId == 0) { $cash_sales += $rowCash; } 
                        $bank_sales += $rowBank; 
                    }
                    
                    $sales_items[] = [ 
                        $_POST['grid_si_num'][$i], $_POST['grid_cr_num'][$i], $_POST['grid_client'][$i], $_POST['grid_item'][$i], $_POST['grid_terms'][$i], $totalVal, $_POST['grid_agent'][$i], 
                        $ci, $cl, $cm, $bi, $bl, $bm, $bName, $chi, $chl, $chm, $chBank, 
                        $status, $netAmount, $recStoreId, $ewtDeduction, $prevCR, $adjReason 
                    ];
                }
            }
        }

        // --- 2. INCOMING CASH ---
        $incoming_cash = 0;
        $sql_inc = "SELECT SUM(cash_item + cash_labor + cash_material) as total_inc FROM dsr_sales_items si JOIN dsr_reports r ON si.report_id = r.id WHERE si.receiving_store_id = ? AND r.report_date = ?";
        $stmt_inc = $pdo->prepare($sql_inc); $stmt_inc->execute([$store_id, $report_date]);
        $inc_result = $stmt_inc->fetch();
        if($inc_result) { $incoming_cash = floatval($inc_result['total_inc']); }

        // --- 3. PRE-CALCULATE CASH SALES EXPENSES FOR REMITTANCE ---
        $cs_exp = 0;
        if (isset($_POST['category'])) { 
            for ($i = 0; $i < count($_POST['category']); $i++) { if ($_POST['exp_source'][$i] == 'Cash Sales') $cs_exp += floatval($_POST['amount'][$i]); }
        }
        if (isset($_POST['tech_name'])) { 
            for ($i = 0; $i < count($_POST['tech_name']); $i++) { if ($_POST['tech_source'][$i] == 'Cash Sales') $cs_exp += floatval($_POST['tech_amount'][$i]); }
        }
        if (isset($_POST['hw_desc'])) { 
            for ($i = 0; $i < count($_POST['hw_desc']); $i++) { if ($_POST['hw_source'][$i] == 'Cash Sales') $cs_exp += floatval($_POST['hw_amount'][$i]); }
        }

        // --- 4. EXPENSES & REMITTANCE ---
        $petty_cash_ending = floatval($_POST['ending_petty_cash']); 
        $replenished_amount = floatval($_POST['replenish_amount']);
        $net_remittance = ($cash_sales + $incoming_cash) - $cs_exp - $replenished_amount;

        // --- 5. INSERT/UPDATE REPORT ---
        $is_update_flag = isset($_POST['is_update']) && $_POST['is_update'] == '1';
        if ($is_update_flag) {
            $report_id = $_POST['report_id'];
            $sql = "UPDATE dsr_reports SET report_date=?, cash_sales=?, bank_sales=?, total_expenses=?, net_remittance=?, petty_cash_balance=?, replenished_amount=?, inquiry_walkin=?, inquiry_phone=?, inquiry_facebook=?, inquiry_viber=?, branch_concerns=?, pending_items_notes=?, no_sales=?, is_draft=? WHERE id=? AND store_id=?";
            $stmt = $pdo->prepare($sql); $stmt->execute([$report_date, $cash_sales, $bank_sales, 0, $net_remittance, $petty_cash_ending, $replenished_amount, $inq_walkin, $inq_phone, $inq_fb, $inq_viber, $_POST['branch_concerns'], $_POST['pending_items_notes'], $no_sales, $is_draft, $report_id, $store_id]);
            $pdo->prepare("DELETE FROM dsr_sales_items WHERE report_id=?")->execute([$report_id]);
            $pdo->prepare("DELETE FROM dsr_expenses WHERE report_id=?")->execute([$report_id]);
            $pdo->prepare("DELETE FROM dsr_repairs WHERE report_id=?")->execute([$report_id]);
        } else {
            $sql = "INSERT INTO dsr_reports (store_id, report_date, cash_sales, bank_sales, total_expenses, net_remittance, petty_cash_balance, replenished_amount, inquiry_walkin, inquiry_phone, inquiry_facebook, inquiry_viber, branch_concerns, pending_items_notes, no_sales, is_draft) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql); $stmt->execute([$store_id, $report_date, $cash_sales, $bank_sales, 0, $net_remittance, $petty_cash_ending, $replenished_amount, $inq_walkin, $inq_phone, $inq_fb, $inq_viber, $_POST['branch_concerns'], $_POST['pending_items_notes'], $no_sales, $is_draft]);
            $report_id = $pdo->lastInsertId(); 
        }

        // --- 6. INSERT ITEMS ---
        if(!empty($sales_items) && $no_sales == 0) {
            $sql_items = "INSERT INTO dsr_sales_items (report_id, sales_invoice, collection_receipt, client_name, item_name, payment_terms, total_amount, sales_agent, cash_item, cash_labor, cash_material, bank_item, bank_labor, bank_material, bank_name, cheque_item, cheque_labor, cheque_material, cheque_bank, status, net_amount, receiving_store_id, ewt_deduction, previous_cr, adjustment_reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt_items = $pdo->prepare($sql_items);
            foreach($sales_items as $item) { 
                $params = array_merge([$report_id], $item);
                $stmt_items->execute($params); 
            }
        }

        // --- 7. INSERT EXPENSES ---
        $stmt_exp = $pdo->prepare("INSERT INTO dsr_expenses (report_id, payee, category, description, amount, payment_source, remarks) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $grand_exp = 0;
        
        if (isset($_POST['category'])) {
            $cats = $_POST['category']; $descs = $_POST['description']; $amts = $_POST['amount']; $srcs = $_POST['exp_source']; $rems = $_POST['remarks'];
            for ($i = 0; $i < count($cats); $i++) { 
                if ($amts[$i] > 0) {
                    $stmt_exp->execute([$report_id, 'Store Expense', $cats[$i], $descs[$i], $amts[$i], $srcs[$i], $rems[$i]]); 
                    if($srcs[$i] == 'Petty Cash' || $srcs[$i] == 'Cash Sales' || $srcs[$i] == 'Store Cash') $grand_exp += $amts[$i]; 
                }
            }
        }
        
        // NEW: Handles BOTH Technician and Sales Agent Commissions dynamically
        if (isset($_POST['tech_name'])) {
            $techs = $_POST['tech_name']; $tamts = $_POST['tech_amount']; $tsrcs = $_POST['tech_source']; $trems = $_POST['tech_remarks']; $tdescs = $_POST['tech_desc'];
            for ($i = 0; $i < count($techs); $i++) { 
                if ($tamts[$i] > 0) {
                    $desc = $tdescs[$i] ?? 'Tech Commission';
                    $stmt_exp->execute([$report_id, $techs[$i], 'Commission', $desc, $tamts[$i], $tsrcs[$i], $trems[$i]]); 
                    if($tsrcs[$i] == 'Petty Cash' || $tsrcs[$i] == 'Cash Sales' || $tsrcs[$i] == 'Store Cash') $grand_exp += $tamts[$i];
                }
            }
        }

        if (isset($_POST['hw_desc'])) {
            $hdescs = $_POST['hw_desc']; $hamts = $_POST['hw_amount']; $hsrcs = $_POST['hw_source'];
            for ($i = 0; $i < count($hdescs); $i++) { 
                if ($hamts[$i] > 0) {
                    $stmt_exp->execute([$report_id, 'Hardware Supplier', 'Hardware', $hdescs[$i], $hamts[$i], $hsrcs[$i], '']); 
                    if($hsrcs[$i] == 'Petty Cash' || $hsrcs[$i] == 'Cash Sales' || $hsrcs[$i] == 'Store Cash') $grand_exp += $hamts[$i];
                }
            }
        }
        
        $pdo->prepare("UPDATE dsr_reports SET total_expenses = ? WHERE id = ?")->execute([$grand_exp, $report_id]);

        // --- 8. INSERT REPAIRS ---
        if (isset($_POST['repair_model'])) {
            $stmt_rep = $pdo->prepare("INSERT INTO dsr_repairs (report_id, device_model, issue_description, date_received) VALUES (?, ?, ?, CURDATE())");
            for ($i = 0; $i < count($_POST['repair_model']); $i++) {
                if (!empty($_POST['repair_model'][$i])) { $stmt_rep->execute([$report_id, $_POST['repair_model'][$i], $_POST['repair_issue'][$i]]); }
            }
        }

        // --- 9. LOG ACTIVITY ---
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $action_name = ($is_draft == 1) ? 'REPORT_DRAFTED' : 'REPORT_SUBMITTED';
        $update_text = $is_update_flag ? 'Updated' : 'Created';
        $details = "$update_text DSR for $report_date. Total Cash Sales: ₱$cash_sales.";
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)")->execute([$store_id, $action_name, $details, $ip]);

        $pdo->commit();
        header("Location: dashboard.php?status=success");

    } catch (Exception $e) {
        $pdo->rollBack(); die("Error: " . $e->getMessage());
    }
}
?>