<?php
session_start();
require 'includes/db.php';

// 1. AUTH CHECK
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'store'; 

$report_id = $_GET['id'] ?? null;
$url_date = $_GET['date'] ?? date('Y-m-d'); 

$view_mode = isset($_GET['view']); 
$edit_mode = isset($_GET['edit']);

// Define Admin/Audit/Accounting view logic
$is_admin_view = in_array($user_role, ['admin', 'audit', 'accounting']);

// Auto-create settings table just in case it was missed
$pdo->exec("CREATE TABLE IF NOT EXISTS store_settings (store_id INT PRIMARY KEY, initial_petty_cash DECIMAL(10,2) NOT NULL DEFAULT 0.00, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sales_agents (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, status ENUM('Active', 'Inactive') DEFAULT 'Active', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

// Auto-patch is_draft column
try { $pdo->exec("ALTER TABLE dsr_reports ADD COLUMN is_draft TINYINT(1) DEFAULT 0 AFTER no_sales"); } catch (PDOException $e) {}
try { $pdo->exec("ALTER TABLE dsr_expenses MODIFY COLUMN payment_source VARCHAR(50) DEFAULT 'Petty Cash'"); } catch (PDOException $e) {}

// 2. DATA LOADING
$data = []; $sales_items = []; $expenses = []; $techs = []; $hw_expenses = []; $repairs = []; $opening_petty_cash = 0;
$report_date = $url_date; 
$store_id_for_query = $user_id;
$request_status = null; 
$is_draft = 1; // Default to draft for a brand new report

if ($report_id) {
    if ($is_admin_view) {
        $stmt = $pdo->prepare("SELECT * FROM dsr_reports WHERE id = ?"); $stmt->execute([$report_id]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM dsr_reports WHERE id = ? AND store_id = ?"); $stmt->execute([$report_id, $user_id]);
    }
    
    $data = $stmt->fetch();
    if (!$data) die("Report not found.");

    $store_id_for_query = $data['store_id']; 
    $report_date = $data['report_date'];
    $is_draft = isset($data['is_draft']) ? (int)$data['is_draft'] : 0;

    $stmt = $pdo->prepare("SELECT si.*, u.store_name as receiver_name FROM dsr_sales_items si LEFT JOIN users u ON si.receiving_store_id = u.id WHERE si.report_id = ?");
    $stmt->execute([$report_id]);
    $sales_items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("SELECT * FROM dsr_expenses WHERE report_id = ?");
    $stmt->execute([$report_id]);
    $all_exp = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach($all_exp as $e) { 
        if($e['category'] == 'Commission') $techs[] = $e; 
        elseif($e['category'] == 'Hardware') $hw_expenses[] = $e; 
        else $expenses[] = $e; 
    }

    $stmt = $pdo->prepare("SELECT * FROM dsr_repairs WHERE report_id = ?");
    $stmt->execute([$report_id]);
    $repairs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Only fetch edit requests if this is a store user
    if (!$is_admin_view) {
        $stmt_req = $pdo->prepare("SELECT status FROM edit_requests WHERE report_id = ? ORDER BY created_at DESC LIMIT 1");
        $stmt_req->execute([$report_id]);
        $req = $stmt_req->fetch();
        if ($req) $request_status = $req['status'];
    }
} else {
    // Prevent Head Office roles from accidentally creating blank daily reports
    if ($is_admin_view) die("Admins, Audit, and Accounting cannot create daily reports.");
}

// --- NEW DYNAMIC BACK BUTTON LOGIC ---
$rep_m = date('n', strtotime($report_date));
$rep_y = date('Y', strtotime($report_date));

if ($is_admin_view) {
    $back_link = "store_calendar.php?store_id={$store_id_for_query}&m={$rep_m}&y={$rep_y}";
} else {
    $back_link = 'dashboard.php';
}

// 3. FETCH BASELINE PETTY CASH & CALCULATE OPENING BALANCE
$stmt_set = $pdo->prepare("SELECT initial_petty_cash FROM store_settings WHERE store_id = ?");
$stmt_set->execute([$store_id_for_query]);
$setting = $stmt_set->fetch(PDO::FETCH_ASSOC);
$base_petty_cash = $setting ? floatval($setting['initial_petty_cash']) : 0.00;

$is_first_day_of_month = (date('j', strtotime($report_date)) == 1);

if ($is_first_day_of_month) {
    $opening_petty_cash = $base_petty_cash;
} else {
    $stmt = $pdo->prepare("SELECT petty_cash_balance FROM dsr_reports WHERE store_id = ? AND report_date < ? ORDER BY report_date DESC LIMIT 1");
    $stmt->execute([$store_id_for_query, $report_date]);
    $prev = $stmt->fetch();
    $opening_petty_cash = $prev ? floatval($prev['petty_cash_balance']) : $base_petty_cash;
}

// 4. EDIT LOCK LOGIC
$today_date = date('Y-m-d');
$is_past_date = ($report_date < $today_date);

if ($report_id && $is_past_date && !$is_admin_view) {
    if ($request_status !== 'approved' || !$edit_mode) {
        $view_mode = true;
        $edit_mode = false; 
    } else {
        $view_mode = false; 
    }
}

// 5. INCOMING CASH
$incoming_cash_total = 0; 
$stmt_inc = $pdo->prepare("SELECT SUM(cash_item + cash_labor + cash_material) as total FROM dsr_sales_items si JOIN dsr_reports r ON si.report_id = r.id WHERE si.receiving_store_id = ? AND r.report_date = ?");
$stmt_inc->execute([$store_id_for_query, $report_date]);
$inc_res = $stmt_inc->fetch();
if($inc_res) $incoming_cash_total = floatval($inc_res['total']);

// 6. MTD FORECASTING & CUMULATIVE DATA
$report_month = date('m', strtotime($report_date));
$report_year = date('Y', strtotime($report_date));
$start_of_month = "$report_year-$report_month-01";

$stmt_mtd = $pdo->prepare("SELECT COALESCE(SUM(cash_sales + bank_sales), 0) FROM dsr_reports WHERE store_id = ? AND report_date >= ? AND report_date <= ? AND id != ?");
$stmt_mtd->execute([$store_id_for_query, $start_of_month, $report_date, $report_id ?? 0]);
$mtd_sales_excl_today = floatval($stmt_mtd->fetchColumn());

$stmt_mtd_item = $pdo->prepare("
    SELECT COALESCE(SUM(cash_item + bank_item + cheque_item), 0) 
    FROM dsr_sales_items si 
    JOIN dsr_reports r ON si.report_id = r.id 
    WHERE r.store_id = ? AND r.report_date >= ? AND r.report_date <= ? AND r.id != ?
");
$stmt_mtd_item->execute([$store_id_for_query, $start_of_month, $report_date, $report_id ?? 0]);
$mtd_item_sales_excl_today = floatval($stmt_mtd_item->fetchColumn());

// FETCH REAL PIPELINE FORECAST
$stmt_fc = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM sales_forecasts WHERE store_id = ? AND status NOT IN ('COMPLETED', 'LOST / CANCELLED')");
$stmt_fc->execute([$store_id_for_query]);
$active_pipeline_total = floatval($stmt_fc->fetchColumn());

$days_in_month = date('t', strtotime($report_date));
$day_of_report = date('j', strtotime($report_date));

// 7. DROPDOWNS
$stores = $pdo->query("SELECT id, store_name FROM users WHERE role != 'admin' AND id != $store_id_for_query ORDER BY store_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$stmt_tech = $pdo->query("SELECT * FROM technicians WHERE status = 'Active' ORDER BY name ASC"); $tech_list = $stmt_tech->fetchAll();
$stmt_agent = $pdo->query("SELECT * FROM sales_agents WHERE status = 'Active' ORDER BY name ASC"); $agent_list = $stmt_agent->fetchAll();

$disabled = ($view_mode || $is_admin_view) ? 'disabled' : ''; 
$bg_class = ($view_mode || $is_admin_view) ? 'bg-gray-50' : 'bg-white';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Daily Operations Report</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .grid-input { width: 100%; border: none; outline: none; background: transparent; padding: 4px; font-size: 11px; font-family: 'Inter', sans-serif; cursor: default; }
        .grid-input:focus { background-color: transparent; } 
        .animate-fade-in { animation: fadeIn 0.3s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        
        /* PURE BLACK AND WHITE PRINT STYLES */
        @media print {
            @page { size: landscape; margin: 0.3in; }
            body * { visibility: hidden; }
            
            #printableArea, #printableArea * { 
                visibility: visible; 
                color: #000 !important; 
                border-color: #000 !important;
                background-color: transparent !important; 
            }
            
            #printableArea { 
                position: absolute; 
                left: 0; 
                top: 0; 
                width: 100%; 
                min-height: 100%; 
                padding: 0; 
                font-family: sans-serif; 
            }
            
            .no-print { display: none !important; }
            .break-inside-avoid { break-inside: avoid; }
        }
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50 no-print">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="<?= $back_link ?>" class="bg-slate-700 hover:bg-slate-600 text-white px-3 py-1.5 rounded-lg text-sm font-bold"><i class="fa-solid fa-arrow-left mr-2"></i> Back</a>
                <h1 class="font-bold text-lg"><?= $is_admin_view && isset($data['store_id']) ? "Viewing Store ID: " . htmlspecialchars($data['store_id']) : htmlspecialchars($_SESSION['store_name'] ?? 'Master Admin') ?></h1>
            </div>
            
            <?php if(!$is_admin_view): ?>
                <div class="flex gap-4 items-center">
                    <?php if($report_id && $is_past_date): ?>
                        <?php if($request_status === 'pending'): ?>
                            <span class="bg-gray-500 text-white px-3 py-1.5 rounded text-sm font-bold shadow-sm border border-gray-600"><i class="fa-solid fa-clock mr-1"></i> Pending Admin Approval</span>
                        <?php elseif($request_status === 'approved'): ?>
                            <?php if($view_mode): ?>
                                <a href="daily_report.php?id=<?= $report_id ?>&date=<?= $report_date ?>&edit=1" class="bg-green-600 hover:bg-green-500 text-white px-4 py-1.5 rounded text-sm font-bold animate-pulse shadow-sm border border-green-700"><i class="fa-solid fa-unlock mr-1"></i> Edit Now</a>
                            <?php else: ?>
                                <span class="bg-red-600 text-white px-3 py-1 rounded text-xs font-bold animate-pulse shadow-sm border border-red-700">EDITING PAST RECORD</span>
                            <?php endif; ?>
                        <?php elseif($view_mode): ?>
                            <button type="button" onclick="openRequestModal()" class="bg-yellow-500 hover:bg-yellow-400 text-black px-4 py-1.5 rounded text-sm font-bold shadow-sm border border-yellow-600"><i class="fa-solid fa-lock mr-1"></i> Request Edit</button>
                        <?php endif; ?>
                    <?php elseif($edit_mode && !$is_past_date): ?>
                        <span class="bg-red-600 text-white px-3 py-1 rounded text-xs font-bold animate-pulse shadow-sm">EDITING TODAY'S REPORT</span>
                    <?php endif; ?>
                    <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition">Logout</a>
                </div>
            <?php endif; ?>
        </div>
    </nav>

    <div class="max-w-[98%] mx-auto px-4 py-8 pb-32">
        <form id="dsrForm" action="process_dsr.php" method="POST" oninput="updateSummary()">
            <input type="hidden" name="report_id" value="<?= $report_id ?>">
            <input type="hidden" name="is_update" value="<?= $report_id ? '1' : '0' ?>">
            <input type="hidden" name="is_draft" id="isDraftInput" value="<?= $is_draft ?>">
            <input type="hidden" name="cash_sales" id="hiddenCashSales" value="0">
            <input type="hidden" name="bank_sales" id="hiddenBankSales" value="0">
            <input type="hidden" id="incomingCashTotal" value="<?= $incoming_cash_total ?>">

            <div class="space-y-6 no-print mb-12">
                <div class="flex justify-between items-end">
                    <div class="flex items-center gap-3">
                        <h2 class="text-2xl font-bold text-slate-800">Daily Operations Report</h2>
                        <?php if($report_id): ?>
                            <?php if($is_draft): ?>
                                <span class="bg-yellow-100 text-yellow-800 border border-yellow-300 px-2 py-0.5 rounded text-xs font-black uppercase tracking-widest shadow-sm">Draft</span>
                            <?php else: ?>
                                <span class="bg-green-100 text-green-800 border border-green-300 px-2 py-0.5 rounded text-xs font-black uppercase tracking-widest shadow-sm">Submitted</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="bg-gray-200 text-gray-500 border border-gray-300 px-2 py-0.5 rounded text-xs font-black uppercase tracking-widest shadow-sm">New Report</span>
                        <?php endif; ?>

                        <?php if($incoming_cash_total > 0): ?>
                            <div class="text-xs text-green-700 bg-green-100 px-3 py-1 rounded ml-4 inline-block font-bold border border-green-200"><i class="fa-solid fa-hand-holding-dollar mr-1"></i> You received ₱<?= number_format($incoming_cash_total, 2) ?> from other branches.</div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="flex gap-3 items-center">
                        <?php if(!$view_mode && !$is_admin_view): ?>
                        
                        <div class="bg-red-50 hover:bg-red-100 border border-red-200 px-3 py-1.5 rounded-lg flex items-center gap-2 shadow-sm transition">
                            <input type="checkbox" id="noSalesCheck" name="no_sales" value="1" class="w-4 h-4 cursor-pointer accent-red-600" <?= (isset($data['no_sales']) && $data['no_sales'] == 1) ? 'checked' : '' ?> onchange="toggleNoSales()" <?= $disabled ?>>
                            <label for="noSalesCheck" class="text-xs font-black text-red-700 uppercase tracking-widest cursor-pointer select-none">No Sales Today</label>
                        </div>
                        
                        <button type="button" onclick="openPendingModal()" class="bg-orange-100 hover:bg-orange-200 text-orange-800 border border-orange-300 px-4 py-1.5 rounded-lg text-xs font-bold transition flex items-center gap-2 shadow-sm"><i class="fa-solid fa-clock-rotate-left"></i> Check Pending (DP)</button>
                        <?php endif; ?>
                        
                        <input type="date" id="reportDate" name="report_date" value="<?= $report_date ?>" class="border border-slate-300 rounded px-2 py-1 font-bold text-slate-700 text-sm shadow-sm" required <?= $disabled ?> onchange="if(!'<?= $report_id ?>') this.form.submit()">
                    </div>
                </div>

                <div id="salesGridSection" class="transition-all duration-300">
                    <div class="<?= $bg_class ?> rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                        <div class="bg-blue-50 px-4 py-2 border-b border-blue-200 flex justify-between items-center"><h3 class="font-bold text-blue-900 text-sm"><i class="fa-solid fa-table mr-2"></i>Sales Data</h3><?php if(!$view_mode && !$is_admin_view): ?><div class="text-[10px] flex items-center gap-4"><span class="text-red-500 font-bold bg-red-100 px-2 py-0.5 rounded hidden" id="validationMsg"><i class="fa-solid fa-triangle-exclamation mr-1"></i> Breakdown Required</span><span class="text-blue-600 italic font-bold">Paste Ecount Data (Ctrl+V)</span></div><?php endif; ?></div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-left border-collapse" id="salesTable">
                                <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold"><tr><th class="p-2 border w-24">SI #</th><th class="p-2 border w-24">CR #</th><th class="p-2 border">Client Name</th><th class="p-2 border">Item Name</th><th class="p-2 border w-20">Terms</th><th class="p-2 border w-28 text-right">Total</th><th class="p-2 border w-32">Agent</th><th class="p-2 border w-24 text-center">Status</th><?php if(!$view_mode && !$is_admin_view): ?><th class="p-2 border w-8"></th><?php endif; ?></tr></thead>
                                <tbody id="salesBody" class="text-xs"></tbody>
                            </table>
                        </div>
                        <div class="p-3 bg-slate-50 border-t border-slate-200 flex justify-end items-center gap-4 text-xs">
                            <?php if(!$view_mode): ?><div class="text-gray-400 italic mr-auto">To edit, delete row and paste again.</div><?php endif; ?>
                            <?php if($incoming_cash_total > 0): ?><div class="px-2 py-1 bg-yellow-100 border border-yellow-300 rounded text-yellow-800 font-bold">+ Incoming Cash: ₱<?= number_format($incoming_cash_total, 2) ?></div><?php endif; ?>
                            <div class="px-2 py-1 bg-white border border-gray-300 rounded"><span class="text-gray-500 mr-2">Bank/GCash:</span><span id="monitorBank" class="font-mono font-bold text-blue-600">0.00</span></div>
                            <div class="px-2 py-1 bg-white border border-gray-300 rounded"><span class="text-gray-500 mr-2">Cheque:</span><span id="monitorCheque" class="font-mono font-bold text-purple-600">0.00</span></div>
                            <div class="px-2 py-1 bg-green-50 border border-green-300 rounded shadow-sm"><span class="text-gray-500 mr-2">Total Cash on Hand:</span><span id="monitorCash" class="font-mono font-bold text-green-700">0.00</span></div>
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <div class="<?= $bg_class ?> rounded-xl shadow-sm border border-slate-200 p-5">
                        <h3 class="font-bold text-base text-slate-800 mb-4 border-b pb-2">Expenses & Costs</h3>
                        <div class="mb-4"><div class="flex justify-between items-center mb-2"><h4 class="font-bold text-xs text-indigo-900 uppercase tracking-wide flex items-center gap-2"><i class="fa-solid fa-user-gear text-indigo-500"></i> Commissions</h4><?php if(!$view_mode && !$is_admin_view): ?><button type="button" onclick="addTechRow()" class="flex items-center gap-1 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 px-3 py-1.5 rounded-full text-[10px] font-bold transition shadow-sm border border-indigo-200"><i class="fa-solid fa-plus"></i> Add Commission</button><?php endif; ?></div><div id="techContainer" class="space-y-2"></div></div>
                        <div class="mb-4"><div class="flex justify-between items-center mb-2"><h4 class="font-bold text-xs text-orange-900 uppercase tracking-wide flex items-center gap-2"><i class="fa-solid fa-receipt text-orange-500"></i> Store Expenses</h4><?php if(!$view_mode && !$is_admin_view): ?><button type="button" onclick="addExpenseRow()" class="flex items-center gap-1 bg-orange-50 hover:bg-orange-100 text-orange-700 px-3 py-1.5 rounded-full text-[10px] font-bold transition shadow-sm border border-orange-200"><i class="fa-solid fa-plus"></i> Add Expense</button><?php endif; ?></div><div id="expenseContainer" class="space-y-2"></div></div>
                        <div><div class="flex justify-between items-center mb-2"><h4 class="font-bold text-xs text-teal-900 uppercase tracking-wide flex items-center gap-2"><i class="fa-solid fa-microchip text-teal-500"></i> Hardware Expenses</h4><?php if(!$view_mode && !$is_admin_view): ?><button type="button" onclick="addHwRow()" class="flex items-center gap-1 bg-teal-50 hover:bg-teal-100 text-teal-700 px-3 py-1.5 rounded-full text-[10px] font-bold transition shadow-sm border border-teal-200"><i class="fa-solid fa-plus"></i> Add Hardware</button><?php endif; ?></div><div id="hwCostContainer" class="space-y-2"></div></div>
                    </div>

                    <div class="<?= $bg_class ?> rounded-xl shadow-sm border border-slate-200 p-5">
                        <h3 class="font-bold text-base text-slate-800 mb-4 border-b pb-2">Fund Management</h3>
                        <div class="bg-gray-50 p-4 rounded-lg border border-gray-200 text-xs space-y-4">
                            
                            <h4 class="font-bold text-green-800 uppercase tracking-widest border-b border-green-200 pb-1 mb-2">Petty Cash</h4>
                            <div class="flex justify-between items-center">
                                <span class="text-gray-500 font-bold">
                                    Opening Balance <?= $is_first_day_of_month ? '<span class="text-blue-500 text-[9px] uppercase tracking-widest ml-1">(Monthly Reset)</span>' : '' ?>:
                                </span>
                                <div class="flex items-center">
                                    <input type="hidden" id="openingPC" value="<?= $opening_petty_cash ?>">
                                    <span class="font-mono font-bold text-slate-700 text-sm">₱<?= number_format($opening_petty_cash, 2) ?></span>
                                    
                                    <?php if($_SESSION['role'] === 'admin' && $is_first_day_of_month): ?>
                                        <button type="button" onclick="openAdminBasePCModal()" class="text-blue-600 hover:text-blue-800 ml-2 no-print" title="Edit Monthly Starting Cash"><i class="fa-solid fa-pen-to-square"></i></button>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="flex justify-between items-center text-orange-600"><span class="font-bold">(-) Petty Cash Expenses:</span><span id="calcPCExp" class="font-mono font-bold text-sm">- 0.00</span></div>
                            <div class="flex justify-between items-center text-blue-600"><span class="font-bold">(+) Replenish from Sales:</span><div class="flex flex-col items-end"><input type="number" name="replenish_amount" id="replenishAmt" value="<?= $data['replenished_amount'] ?? '' ?>" step="0.01" class="w-28 border border-blue-300 rounded px-2 py-1 text-right font-mono font-bold bg-white focus:ring-2 focus:ring-blue-200 outline-none" placeholder="0.00" oninput="updateSummary()" <?= $disabled ?>><div id="replenishError" class="hidden text-[9px] text-red-600 font-bold mt-1">Exceeds Cash Sales!</div></div></div>
                            
                            <div class="flex justify-between items-center pt-1 bg-green-100 p-2 rounded border border-green-200">
                                <span class="font-bold text-green-900 uppercase">Ending Balance:</span>
                                <div class="flex items-center gap-2">
                                    <span id="calcEndingPC" class="font-mono font-bold text-lg text-green-800">₱ 0.00</span>
                                    
                                    <?php if($_SESSION['role'] === 'admin' && $report_id): ?>
                                        <button type="button" onclick="openAdminPCModal()" class="text-blue-700 hover:text-blue-900 no-print" title="Force Override Ending Balance"><i class="fa-solid fa-pen-to-square"></i></button>
                                    <?php endif; ?>
                                    
                                    <input type="hidden" name="ending_petty_cash" id="finalPCInput">
                                </div>
                            </div>

                            <h4 class="font-bold text-blue-800 uppercase tracking-widest border-b border-blue-200 pb-1 mb-2 mt-6">Cash Remittance (To Deposit)</h4>
                            <div class="flex justify-between items-center"><span class="font-bold text-gray-500">Total Cash Sales on Hand:</span><span id="calcTotalCS" class="font-mono font-bold text-sm">0.00</span></div>
                            <div class="flex justify-between items-center text-orange-600"><span class="font-bold">(-) Cash Sales Expenses:</span><span id="calcCSExp" class="font-mono font-bold text-sm">- 0.00</span></div>
                            <div class="flex justify-between items-center text-blue-600"><span class="font-bold">(-) Replenish to PC:</span><span id="calcCSRep" class="font-mono font-bold text-sm">- 0.00</span></div>
                            
                            <div class="flex flex-col">
                                <div class="flex justify-between items-center pt-1 bg-blue-100 p-2 rounded border border-blue-200">
                                    <span class="font-bold text-blue-900 uppercase">Net Remittance:</span>
                                    <span id="calcNetRemit" class="font-mono font-black text-xl text-blue-800">₱ 0.00</span>
                                </div>
                                <div id="csExpError" class="hidden text-[10px] text-white bg-red-500 text-center py-1 mt-1 rounded font-bold animate-pulse uppercase tracking-widest">Expenses Cannot Exceed Cash Sales!</div>
                            </div>

                            <h4 class="font-bold text-purple-800 uppercase tracking-widest border-b border-purple-200 pb-1 mb-2 mt-6">Head Office Paid (GCash)</h4>
                            <div class="flex justify-between items-center text-purple-700"><span class="font-bold">Total Non-Cash Expenses:</span><span id="calcHOExp" class="font-mono font-bold text-sm">0.00</span></div>

                        </div>
                    </div>
                </div>

                <div class="<?= $bg_class ?> rounded-xl shadow-sm border border-slate-200 p-5">
                     
                     <div class="mb-6 bg-gray-50 p-4 rounded-lg border border-gray-200 shadow-inner">
                        <h4 class="font-bold text-xs text-slate-800 uppercase tracking-wide mb-3 flex items-center gap-2 border-b border-gray-200 pb-2">
                            <i class="fa-solid fa-clipboard-question text-blue-500"></i> Inquiries Summary
                        </h4>
                        <div class="grid grid-cols-4 gap-4">
                            <div>
                                <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">• Walk-In:</label>
                                <input type="number" name="inquiry_walkin" id="inqWalk" value="<?= $data['inquiry_walkin'] ?? '' ?>" class="w-full border border-gray-300 rounded px-2 py-1.5 text-center text-sm font-bold text-slate-700" oninput="updateSummary()" <?= $disabled ?>>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">• Phone:</label>
                                <input type="number" name="inquiry_phone" id="inqPhone" value="<?= $data['inquiry_phone'] ?? '' ?>" class="w-full border border-gray-300 rounded px-2 py-1.5 text-center text-sm font-bold text-slate-700" oninput="updateSummary()" <?= $disabled ?>>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">• Marketplace / FB Page:</label>
                                <input type="number" name="inquiry_facebook" id="inqFb" value="<?= $data['inquiry_facebook'] ?? '' ?>" class="w-full border border-gray-300 rounded px-2 py-1.5 text-center text-sm font-bold text-slate-700" oninput="updateSummary()" <?= $disabled ?>>
                            </div>
                            <div>
                                <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">• Viber:</label>
                                <input type="number" name="inquiry_viber" id="inqViber" value="<?= $data['inquiry_viber'] ?? '' ?>" class="w-full border border-gray-300 rounded px-2 py-1.5 text-center text-sm font-bold text-slate-700" oninput="updateSummary()" <?= $disabled ?>>
                            </div>
                        </div>
                     </div>

                     <div class="grid grid-cols-2 gap-6">
                        <div>
                            <label class="block text-xs font-bold text-slate-700 mb-1 uppercase tracking-wide">Pending Items (Paid but not delivered)</label>
                            <textarea name="pending_items_notes" id="pendingNotes" rows="3" class="w-full border border-slate-300 rounded p-2 text-sm focus:ring-2 focus:ring-blue-200 outline-none" placeholder="Details of pending items..." oninput="updateSummary()" <?= $disabled ?>><?= $data['pending_items_notes'] ?? '' ?></textarea>
                        </div>
                        <div class="border border-slate-300 rounded-lg p-3 bg-gray-50 shadow-inner">
                            <div class="flex justify-between items-center mb-2 border-b border-gray-200 pb-1">
                                <span class="font-bold text-xs text-slate-700 uppercase tracking-wide">Pending Repairs</span>
                                <?php if(!$view_mode && !$is_admin_view): ?>
                                    <button type="button" onclick="addRepairRow()" class="text-blue-600 text-[10px] font-bold uppercase hover:underline"><i class="fa-solid fa-plus"></i> Add</button>
                                <?php endif; ?>
                            </div>
                            <div id="repairContainer" class="space-y-2"></div>
                        </div>
                     </div>
                     
                     <div class="mt-4">
                         <label class="block text-xs font-bold text-slate-700 mb-1 uppercase tracking-wide">Branch Concerns</label>
                         <textarea name="branch_concerns" id="branchConcerns" rows="2" class="w-full border border-slate-300 rounded p-2 text-sm focus:ring-2 focus:ring-blue-200 outline-none" placeholder="Any concerns for Head Office..." oninput="updateSummary()" <?= $disabled ?>><?= $data['branch_concerns'] ?? '' ?></textarea>
                     </div>
                </div>
            </div>

            <div id="printableArea" class="bg-white text-black text-sm leading-snug relative">
                
                <div class="flex justify-between items-end border-b-2 border-black pb-2 mb-4">
                    <div>
                        <h1 class="font-black text-2xl tracking-widest leading-none">DAILY SALES REPORT</h1>
                        <p class="uppercase font-bold text-base mt-1"><?= htmlspecialchars($_SESSION['store_name']) ?></p>
                    </div>
                    <p id="sumDate" class="font-bold text-xl"></p>
                </div>
                
                <div class="mb-6">
                    <p class="font-bold border border-black px-2 py-1 mb-1 uppercase text-sm border-b-2">Transaction Breakdown</p>
                    <div id="sumSalesTable" class="w-full mb-2"></div>
                    
                    <?php if($incoming_cash_total > 0): ?>
                    <div class="mt-4 break-inside-avoid">
                        <p class="font-bold border border-black border-b-0 px-2 py-1 uppercase text-[11px] text-gray-800 bg-gray-100">Received from Other Branches</p>
                        <table class="w-full text-xs border border-black">
                            <tfoot class="border-t border-black">
                                <tr>
                                    <td class="p-1 text-right font-bold uppercase">Incoming Cash Total:</td>
                                    <td class="p-1 text-right font-bold font-mono">₱<?= number_format($incoming_cash_total, 2) ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <?php endif; ?>
                    
                    <div class="border border-black p-3 grid grid-cols-4 gap-4 text-center font-bold text-sm mt-3 break-inside-avoid">
                        <div>
                            <span class="block text-[11px] uppercase font-bold tracking-widest border-b border-black pb-1 mb-1">Total Item Sales</span>
                            <span id="bdSumItem" class="font-mono text-lg">0.00</span>
                        </div>
                        <div>
                            <span class="block text-[11px] uppercase font-bold tracking-widest border-b border-black pb-1 mb-1">Total Labor</span>
                            <span id="bdSumLabor" class="font-mono text-lg">0.00</span>
                        </div>
                        <div>
                            <span class="block text-[11px] uppercase font-bold tracking-widest border-b border-black pb-1 mb-1">Total Hardware</span>
                            <span id="bdSumMat" class="font-mono text-lg">0.00</span>
                        </div>
                        <div class="border-l-2 border-black pl-2">
                            <span class="block text-[11px] uppercase font-bold tracking-widest border-b border-black pb-1 mb-1">Overall Sales</span>
                            <span id="bdSumOverall" class="font-mono text-xl font-black">0.00</span>
                        </div>
                    </div>
                </div>
                
                <div class="grid grid-cols-3 gap-6 break-inside-avoid">
                    <div class="border border-black p-3 h-full">
                        <p class="font-bold border border-black px-2 py-1 mb-3 uppercase text-xs text-center tracking-widest">Sales Summary</p>
                        <div class="space-y-2 mb-4 px-2 text-xs">
                            <div class="flex justify-between border-b border-dotted border-gray-400 pb-1"><span class="font-medium">Cash Sales (Local):</span> <span id="sumCash" class="font-mono font-bold">0.00</span></div>
                            <div class="flex justify-between border-b border-dotted border-gray-400 pb-1"><span class="font-medium">Bank/GCash:</span> <span id="sumBank" class="font-mono font-bold">0.00</span></div>
                            <div class="flex justify-between border-b border-dotted border-gray-400 pb-1"><span class="font-medium">Cheque:</span> <span id="sumCheque" class="font-mono font-bold">0.00</span></div>
                            <div class="flex justify-between p-1 border border-black mt-2 text-sm"><span class="font-bold">TOTAL GROSS:</span> <span id="sumTotalSales" class="font-mono font-bold">0.00</span></div>
                        </div>
                        <p class="font-bold border-b border-black mb-2 uppercase text-[11px] mt-4">Agent Performance</p>
                        <div id="sumAgents" class="pl-1 space-y-1 text-xs"></div>
                    </div>
                    
                    <div class="border border-black p-3 h-full flex flex-col">
                        <p class="font-bold border border-black px-2 py-1 mb-3 uppercase text-xs text-center tracking-widest bg-gray-100">Petty Cash</p>
                        <div class="space-y-1 mb-4 px-2 text-[11px]">
                            <div class="flex justify-between border-b border-dotted border-gray-400 pb-1"><span>Opening Bal:</span> <span class="font-mono"><?= number_format($opening_petty_cash, 2) ?></span></div>
                            <div class="flex justify-between border-b border-dotted border-gray-400 pb-1 font-medium"><span>(-) PC Expenses:</span> <span id="sumPCExp" class="font-mono">0.00</span></div>
                            <div class="flex justify-between border-b border-dotted border-gray-400 pb-1 font-medium"><span>(+) Replenish:</span> <span id="sumReplenish" class="font-mono">0.00</span></div>
                            <div class="flex justify-between font-bold border-t-2 border-black pt-1 text-xs mt-1 mb-2"><span>Ending Bal:</span> <span id="sumEndingPC" class="font-mono">0.00</span></div>
                        </div>
                        
                        <div class="mt-2 border-t-2 border-black pt-2 px-2 pb-2 bg-gray-100 mb-4">
                            <p class="font-bold uppercase text-[10px] text-center tracking-widest mb-1">Head Office Paid</p>
                            <div class="flex justify-between text-[11px] font-bold text-gray-700"><span>Total HO Exp:</span> <span id="sumPrintHOExp" class="font-mono">0.00</span></div>
                        </div>

                        <p class="font-bold border-b border-black mb-1 uppercase text-[10px] mt-auto">Expenses List (Source)</p>
                        <div class="pl-1 space-y-1 text-[10px]">
                            <div id="sumTechs" class="font-semibold"></div>
                            <div id="sumExpenses"></div>
                            <div id="sumHwCosts" class="font-semibold italic border-t border-dotted border-black mt-1 pt-1"></div>
                        </div>
                    </div>
                    
                    <div class="border border-black p-3 h-full flex flex-col justify-between">
                        <div>
                            <p class="font-bold border border-black px-2 py-1 mb-3 uppercase text-xs text-center tracking-widest bg-gray-100">Net Remittance</p>
                            <div class="space-y-1 mb-2 px-2 text-[11px]">
                                <div class="flex justify-between"><span>Cash Sales on Hand:</span> <span id="sumPrintCS" class="font-mono font-bold">0.00</span></div>
                                <div class="flex justify-between text-gray-700"><span>(-) CS Expenses:</span> <span id="sumPrintCSExp" class="font-mono font-bold">0.00</span></div>
                                <div class="flex justify-between text-gray-700"><span>(-) Replenish:</span> <span id="sumPrintCSRep" class="font-mono font-bold">0.00</span></div>
                            </div>
                            <div class="text-center py-2 border-t border-b border-black mb-4">
                                <p class="font-black text-xl font-mono" id="sumNetRemit">₱ 0.00</p>
                                <p class="text-[9px] font-bold uppercase mt-1">Final Amount to Deposit</p>
                            </div>
                        </div>
                        <div>
                            <p class="font-bold border-b border-black mb-2 uppercase text-[11px]">Operations Log</p>
                            <div class="mb-3 text-xs flex justify-between font-bold">
                                <span>W: <span id="sumWalk">0</span></span>
                                <span>P: <span id="sumPhone">0</span></span>
                                <span>F: <span id="sumFb">0</span></span>
                                <span>V: <span id="sumViber">0</span></span>
                            </div>
                            <div class="space-y-2 text-[10px] border-t border-black pt-2">
                                <div><span class="font-bold">Pending:</span> <span id="sumPending" class="italic">-</span></div>
                                <div><span class="font-bold">Repairs:</span> <span id="sumRepairs" class="italic">-</span></div>
                                <div><span class="font-bold">Concerns:</span> <span id="sumConcerns" class="italic">-</span></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="fixed bottom-0 left-0 w-full bg-white border-t shadow-[0_-4px_6px_-1px_rgba(0,0,0,0.1)] p-4 z-40 no-print">
                <div class="max-w-[95%] mx-auto flex justify-between items-center">
                    <div class="flex gap-2">
                        <?php 
                        $can_print = ($report_id && $is_draft == 0);
                        $print_btn_class = $can_print ? 'bg-gray-800 text-white hover:bg-gray-700' : 'bg-gray-300 text-gray-500 cursor-not-allowed';
                        $msg_btn_class = $can_print ? 'bg-[#0084ff] text-white hover:bg-blue-600' : 'bg-gray-300 text-gray-500 cursor-not-allowed';
                        ?>
                        <button type="button" <?= $can_print ? 'onclick="window.print()"' : 'disabled title="Submit final report to enable"' ?> class="<?= $print_btn_class ?> px-4 py-2 rounded font-bold transition">
                            <i class="fa-solid fa-print mr-2"></i>Print Preview
                        </button>
                        <button type="button" <?= $can_print ? 'onclick="generateMessengerSummary()"' : 'disabled title="Submit final report to enable"' ?> class="<?= $msg_btn_class ?> px-4 py-2 rounded font-bold transition">
                            <i class="fa-brands fa-facebook-messenger mr-2"></i> Copy Summary
                        </button>
                    </div>

                    <div class="flex gap-3">
                        <?php if(!$view_mode && !$is_admin_view): ?>
                            
                            <?php if($is_draft == 1): ?>
                                <button type="button" onclick="saveAsDraft()" id="draftBtn" class="bg-yellow-100 hover:bg-yellow-200 text-yellow-800 border border-yellow-300 font-bold py-2 px-6 rounded-lg shadow-sm transition">
                                    <i class="fa-solid fa-floppy-disk mr-2"></i> Save as Draft
                                </button>
                            <?php endif; ?>
                            
                            <button type="button" onclick="reviewSubmission()" class="bg-blue-600 text-white font-bold py-2 px-8 rounded-lg hover:bg-blue-700 shadow-md transition disabled:bg-gray-400 disabled:cursor-not-allowed" id="submitBtn">
                                <i class="fa-solid fa-paper-plane mr-2"></i> <?= ($report_id && $is_draft == 0) ? 'Update Final Report' : 'Submit Final Report' ?>
                            </button>
                        
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <div id="pendingModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 backdrop-blur-sm no-print">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[800px] animate-fade-in relative">
            <button type="button" onclick="document.getElementById('pendingModal').classList.remove('flex'); document.getElementById('pendingModal').classList.add('hidden');" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button>
            <div class="flex justify-between items-end mb-4 pr-8">
                <div>
                    <h3 class="text-xl font-bold mb-1 text-slate-800">Pending Transactions</h3>
                    <p class="text-xs text-slate-500">Transactions awaiting completion or progressive billing.</p>
                </div>
                <div class="relative">
                    <i class="fa-solid fa-search absolute left-3 top-2.5 text-gray-400 text-sm"></i>
                    <input type="text" id="searchPending" onkeyup="filterPending()" placeholder="Search client name..." class="border border-gray-300 rounded-lg pl-9 pr-3 py-1.5 text-sm focus:ring-2 focus:ring-blue-500 outline-none w-64 shadow-sm">
                </div>
            </div>
            <div class="overflow-x-auto border border-gray-200 rounded-lg max-h-[350px] overflow-y-auto mb-4">
                <table class="w-full text-sm text-left"><thead class="bg-slate-100 text-xs text-slate-500 uppercase font-bold sticky top-0"><tr><th class="p-3 border-b">Date / Age</th><th class="p-3 border-b">Client / Item</th><th class="p-3 border-b text-right">Total</th><th class="p-3 border-b text-right">Paid</th><th class="p-3 border-b text-right">Balance</th><th class="p-3 border-b text-center">Action</th></tr></thead><tbody id="pendingBody" class="divide-y divide-gray-100"><tr><td colspan="6" class="p-4 text-center text-gray-400 italic">Loading...</td></tr></tbody></table>
            </div>
        </div>
    </div>

    <div id="paymentConfigModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm no-print">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[400px] animate-fade-in relative border border-gray-200">
            <button type="button" onclick="closePaymentConfig()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times"></i></button>
            <h3 class="text-lg font-bold mb-1 text-slate-800">Process Payment</h3>
            <p class="text-xs text-slate-500 mb-4 border-b pb-2">For: <span id="payClient" class="font-bold text-blue-600"></span></p>
            <input type="hidden" id="payAgent"><input type="hidden" id="payItem"><input type="hidden" id="payBalance">
            <div class="mb-4">
                <label class="block text-xs font-bold text-gray-500 uppercase mb-2">Payment Type</label>
                <div class="flex gap-2">
                    <label class="flex-1 cursor-pointer"><input type="radio" name="payType" value="Full" class="peer hidden" checked onchange="togglePayType()"><div class="text-center py-2 border rounded-lg peer-checked:bg-green-100 peer-checked:border-green-500 peer-checked:text-green-700 text-xs font-bold transition"><i class="fa-solid fa-check-circle mr-1"></i> Full Payment</div></label>
                    <label class="flex-1 cursor-pointer"><input type="radio" name="payType" value="Progressive" class="peer hidden" onchange="togglePayType()"><div class="text-center py-2 border rounded-lg peer-checked:bg-blue-100 peer-checked:border-blue-500 peer-checked:text-blue-700 text-xs font-bold transition"><i class="fa-solid fa-spinner mr-1"></i> Progressive</div></label>
                </div>
            </div>
            <div class="space-y-3 mb-6">
                <div><label class="block text-xs font-bold text-gray-400 mb-1">Original Downpayment CR #</label><input type="text" id="payOldCR" class="w-full border border-gray-200 bg-gray-100 text-gray-500 rounded p-2 text-sm font-bold uppercase outline-none cursor-not-allowed" readonly></div>
                <div id="siField"><label class="block text-xs font-bold text-slate-700 mb-1">Sales Invoice (SI) #</label><input type="text" id="paySINum" class="w-full border border-gray-300 rounded p-2 text-sm font-bold uppercase outline-none" placeholder="e.g. 25001"></div>
                <div><label class="block text-xs font-bold text-slate-700 mb-1">New Collection Receipt (CR) #</label><input type="text" id="payCRNum" class="w-full border border-gray-300 rounded p-2 text-sm font-bold uppercase outline-none" placeholder="e.g. 9876"></div>
                <div><label class="block text-xs font-bold text-slate-700 mb-1">Payment Amount</label><div class="relative"><span class="absolute left-3 top-2 text-gray-500 font-bold">₱</span><input type="number" id="payAmount" step="0.01" class="w-full border border-gray-300 rounded p-2 pl-6 text-sm font-mono font-bold outline-none"></div><p id="balHint" class="text-[10px] text-gray-400 mt-1 text-right"></p></div>
            </div>
            <button type="button" onclick="confirmPayment()" class="w-full bg-blue-600 hover:bg-blue-700 text-white py-2 rounded-lg font-bold text-sm shadow transition">Add to Report</button>
        </div>
    </div>

    <div id="breakdownModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 no-print">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[800px] max-h-[90vh] overflow-y-auto">
            <h3 class="font-bold text-lg mb-1 text-slate-800">Sales Breakdown Config</h3>
            <p class="text-xs text-slate-500 mb-4 border-b pb-2">Client: <span id="bdClientName" class="font-bold text-blue-600"></span></p>
            <input type="hidden" id="bdRowIndex"><input type="hidden" id="bdOriginalTotal"> 
            
            <div class="mb-3">
                <p class="text-xs font-bold uppercase text-gray-500 mb-2">Transaction Type</p>
                <div class="flex gap-2 flex-wrap">
                    <label class="flex items-center gap-1 bg-gray-50 px-2 py-2 rounded border border-gray-200 cursor-pointer hover:bg-blue-50"><input type="radio" name="bdStatus" value="Standard" checked onchange="toggleBdStatus()"><span class="text-[10px] font-bold">Standard</span></label>
                    <label class="flex items-center gap-1 bg-gray-50 px-2 py-2 rounded border border-gray-200 cursor-pointer hover:bg-blue-50"><input type="radio" name="bdStatus" value="DownPayment" onchange="toggleBdStatus()"><span class="text-[10px] font-bold">Down Payment</span></label>
                    <label class="flex items-center gap-1 bg-gray-50 px-2 py-2 rounded border border-gray-200 cursor-pointer hover:bg-blue-50"><input type="radio" name="bdStatus" value="BalancePayment" onchange="toggleBdStatus()"><span class="text-[10px] font-bold text-purple-700">Balance Settlement</span></label>
                    <label class="flex items-center gap-1 bg-gray-50 px-2 py-2 rounded border border-gray-200 cursor-pointer hover:bg-blue-50"><input type="radio" name="bdStatus" value="Advanced" onchange="toggleBdStatus()"><span class="text-[10px] font-bold">Adv(0)</span></label>
                    <label class="flex items-center gap-1 bg-gray-50 px-2 py-2 rounded border border-gray-200 cursor-pointer hover:bg-blue-50"><input type="radio" name="bdStatus" value="Cancelled" onchange="toggleBdStatus()"><span class="text-[10px] font-bold">Cancel</span></label>
                </div>
            </div>
            
            <div class="mb-4"><label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" id="ewtCheck" onchange="toggleBdStatus()" class="w-4 h-4 text-blue-600 rounded"><span class="text-xs font-bold text-gray-700">Less EWT (2307)</span></label></div>
            
            <div id="dynamicInputs" class="mb-4 bg-gray-50 p-3 rounded border border-gray-200 hidden">
                <div id="ewtRow" class="flex justify-between items-center mb-2 hidden"><label class="text-xs font-bold text-yellow-800">EWT Deduction Amount:</label><input type="number" id="bdEwtInput" class="w-32 border border-yellow-400 rounded px-2 py-1 text-right font-bold" step="0.01" oninput="updateBdTotal()" placeholder="0.00"></div>
                <div id="dpRow" class="flex justify-between items-center mb-2 hidden"><label class="text-xs font-bold text-indigo-800">Cash/Payment Received:</label><input type="number" id="bdDPInput" class="w-32 border border-indigo-400 rounded px-2 py-1 text-right font-bold" step="0.01" oninput="updateBdTotal()" placeholder="0.00"></div>
                <div id="balRow" class="hidden space-y-2">
                    <div class="flex justify-between items-center"><label class="text-xs font-bold text-purple-800">Final Payment Amount (Adjustable):</label><input type="number" id="bdBalInput" class="w-32 border border-purple-400 rounded px-2 py-1 text-right font-bold" step="0.01" oninput="updateBdTotal()"></div>
                    <div class="flex justify-between items-center"><label class="text-xs font-bold text-gray-600">Previous CR #:</label><input type="text" id="bdPrevCR" class="w-32 border border-gray-300 rounded px-2 py-1 text-right text-xs uppercase" placeholder="Old CR"></div>
                    <div class="flex justify-between items-center"><label class="text-xs font-bold text-gray-600">Reason for Change:</label><input type="text" id="bdAdjReason" class="w-48 border border-gray-300 rounded px-2 py-1 text-right text-xs" placeholder="e.g. Upgrade"></div>
                </div>
                <div id="dpError" class="hidden text-[9px] text-red-600 font-bold mt-1 text-right">Cannot exceed Gross Total!</div>
                <div id="ewtError" class="hidden text-[9px] text-red-600 font-bold mt-1 text-right">EWT cannot exceed Gross!</div>
            </div>
            
            <div id="cashLocationSec" class="mb-4 bg-blue-50 p-3 rounded border border-blue-200"><label class="text-xs font-bold text-blue-900 mb-1 block">Cash Received By:</label><select id="bdReceiver" class="w-full border border-blue-300 rounded px-2 py-1 text-sm bg-white font-bold text-gray-700"><option value="0">Current Store</option><?php foreach($stores as $s): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['store_name']) ?></option><?php endforeach; ?></select></div>
            <div class="flex justify-between items-center bg-gray-100 p-2 rounded mb-2"><div><span class="text-xs font-bold text-gray-500 block">Target Breakdown</span><span id="bdTargetDisplay" class="font-mono font-bold text-lg text-slate-700">0.00</span></div><div class="text-right"><span class="text-xs font-bold text-gray-500 block">Current Breakdown</span><span id="bdTotalDisplay" class="font-mono font-bold text-lg">0.00</span></div></div><div id="bdErrorMsg" class="text-[10px] text-red-600 font-bold text-center mb-4 hidden bg-red-50 p-1 rounded">Mismatch!</div>
            
            <div id="bdPaymentSections" class="grid grid-cols-3 gap-3 mb-4">
                <div class="bg-green-50 p-2 rounded border border-green-200">
                    <p class="font-bold text-green-800 text-xs mb-2 text-center border-b border-green-200 pb-1">CASH</p>
                    <div class="mb-2 h-[26px]"></div>
                    <div class="space-y-1">
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">Item</span><input type="number" id="bdCashItem" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">Labor</span><input type="number" id="bdCashLabor" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">H/W</span><input type="number" id="bdCashMat" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                    </div>
                </div>
                <div class="bg-blue-50 p-2 rounded border border-blue-200">
                    <p class="font-bold text-blue-800 text-xs mb-2 text-center border-b border-blue-200 pb-1">BANK / GCASH</p>
                    <div class="mb-2">
                        <select id="bdBankName" class="w-full border rounded px-1 py-0.5 text-[10px] font-bold text-blue-800">
                            <option value="">Select Bank...</option><option value="GCASH">GCASH</option><option value="MAYA">MAYA</option><option value="BDO">BDO</option><option value="METROBANK">METROBANK</option><option value="BPI">BPI</option><option value="LANDBANK">LANDBANK</option><option value="UNIONBANK">UNIONBANK</option><option value="CHINABANK">CHINABANK</option><option value="RCBC">RCBC</option><option value="PNB">PNB</option><option value="OTHERS">OTHERS</option>
                        </select>
                    </div>
                    <div class="space-y-1">
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">Item</span><input type="number" id="bdBankItem" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">Labor</span><input type="number" id="bdBankLabor" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">H/W</span><input type="number" id="bdBankMat" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                    </div>
                </div>
                <div class="bg-orange-50 p-2 rounded border border-orange-200">
                    <p class="font-bold text-orange-800 text-xs mb-2 text-center border-b border-orange-200 pb-1">CHEQUE</p>
                    <div class="mb-2">
                        <select id="bdChequeBank" class="w-full border rounded px-1 py-0.5 text-[10px] font-bold text-orange-800">
                            <option value="">Select Bank...</option><option value="BDO">BDO</option><option value="METROBANK">METROBANK</option><option value="BPI">BPI</option><option value="LANDBANK">LANDBANK</option><option value="UNIONBANK">UNIONBANK</option><option value="CHINABANK">CHINABANK</option><option value="RCBC">RCBC</option><option value="PNB">PNB</option><option value="OTHERS">OTHERS</option>
                        </select>
                    </div>
                    <div class="space-y-1">
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">Item</span><input type="number" id="bdChequeItem" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">Labor</span><input type="number" id="bdChequeLabor" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                        <div class="flex justify-between items-center"><span class="text-[10px] text-gray-600">H/W</span><input type="number" id="bdChequeMat" class="w-20 border rounded px-1 text-right text-xs" step="0.01"></div>
                    </div>
                </div>
            </div>
            
            <div class="flex gap-2"><button type="button" onclick="closeBreakdownModal()" class="flex-1 bg-gray-200 py-2 rounded text-sm font-bold">Cancel</button><button type="button" onclick="saveBreakdown()" class="flex-1 bg-blue-600 text-white py-2 rounded text-sm font-bold">Save</button></div>
        </div>
    </div>

    <?php if($is_admin_view): ?>
    <div id="adminPCModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 backdrop-blur-sm no-print">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-96 animate-fade-in border-t-4 border-blue-600">
            <h3 class="text-lg font-black mb-1 text-slate-800"><i class="fa-solid fa-screwdriver-wrench text-blue-600 mr-2"></i>Override Ending Balance</h3>
            <p class="text-xs text-slate-500 mb-4">Force a new Ending Petty Cash balance for this date. This will cascade as the opening balance for the next day.</p>
            <div class="mb-4 relative">
                <span class="absolute left-3 top-2.5 font-bold text-gray-500">₱</span>
                <input type="number" id="adminNewPC" step="0.01" class="w-full border border-gray-300 rounded pl-8 pr-3 py-2 font-mono font-black focus:ring-2 focus:ring-blue-500 outline-none" value="<?= $data['petty_cash_balance'] ?? 0 ?>">
            </div>
            <div class="flex gap-2">
                <button type="button" onclick="closeAdminPCModal()" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-800 py-2 rounded text-sm font-bold transition">Cancel</button>
                <button type="button" onclick="submitAdminPC()" class="flex-1 bg-blue-600 hover:bg-blue-700 text-white py-2 rounded text-sm font-bold shadow transition">Save Override</button>
            </div>
        </div>
    </div>
    
    <div id="adminBasePCModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 backdrop-blur-sm no-print">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-96 animate-fade-in border-t-4 border-green-600">
            <h3 class="text-lg font-black mb-1 text-slate-800"><i class="fa-solid fa-wallet text-green-600 mr-2"></i>Edit Initial Monthly Cash</h3>
            <p class="text-xs text-slate-500 mb-4">Change the absolute starting baseline cash for this store. Only applicable on the 1st of the month.</p>
            <div class="mb-4 relative">
                <span class="absolute left-3 top-2.5 font-bold text-gray-500">₱</span>
                <input type="number" id="adminNewBasePC" step="0.01" class="w-full border border-gray-300 rounded pl-8 pr-3 py-2 font-mono font-black focus:ring-2 focus:ring-green-500 outline-none" value="<?= $base_petty_cash ?>">
            </div>
            <div class="flex gap-2">
                <button type="button" onclick="closeAdminBasePCModal()" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-800 py-2 rounded text-sm font-bold transition">Cancel</button>
                <button type="button" onclick="submitAdminBasePC()" class="flex-1 bg-green-600 hover:bg-green-700 text-white py-2 rounded text-sm font-bold shadow transition">Save Baseline</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div id="requestModal" class="fixed inset-0 bg-gray-900 bg-opacity-70 hidden items-center justify-center z-[100] no-print backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-96 animate-fade-in">
            <h3 class="text-lg font-black mb-2 text-slate-800"><i class="fa-solid fa-lock-open text-yellow-500 mr-2"></i>Request Edit Access</h3>
            <p class="text-xs text-slate-500 mb-4">You are attempting to edit a past report. Please provide a reason to the Master Admin.</p>
            <textarea id="requestReason" class="w-full border border-gray-300 rounded p-3 text-sm mb-4 outline-none focus:ring-2 focus:ring-blue-500" rows="3" placeholder="Reason for editing... (e.g., Forgot to add transpo expense)"></textarea>
            <div class="flex gap-2">
                <button type="button" onclick="document.getElementById('requestModal').classList.add('hidden'); document.getElementById('requestModal').classList.remove('flex');" class="flex-1 bg-gray-200 hover:bg-gray-300 py-2.5 rounded-lg text-sm font-bold text-gray-800 transition">Cancel</button>
                <button type="button" onclick="submitRequest(event)" class="flex-1 bg-blue-600 hover:bg-blue-700 text-white py-2.5 rounded-lg text-sm font-bold shadow transition">Submit Request</button>
            </div>
        </div>
    </div>

    <div id="confirmModal" class="fixed inset-0 bg-gray-900 bg-opacity-70 hidden items-center justify-center z-[110] no-print backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[450px] animate-fade-in border-t-4 border-blue-600">
            <h3 class="text-xl font-black mb-1 text-slate-800"><i class="fa-solid fa-clipboard-check text-blue-600 mr-2"></i>Review Submission</h3>
            <p class="text-xs text-slate-500 mb-4 border-b border-gray-200 pb-3">Please review the key figures before submitting to prevent errors.</p>
            
            <div id="confSalesAlert" class="hidden bg-red-100 text-red-700 font-black text-center py-2 rounded mb-4 text-sm tracking-widest border border-red-300">
                <i class="fa-solid fa-triangle-exclamation mr-1"></i> NO SALES TODAY
            </div>

            <div id="confMetrics" class="space-y-3 mb-6 bg-slate-50 p-4 rounded-lg border border-slate-200">
                <div class="flex justify-between items-center text-sm border-b border-dashed border-gray-300 pb-1">
                    <span class="font-bold text-gray-600">Report Date:</span>
                    <span id="confDate" class="font-bold text-slate-800"></span>
                </div>
                <div class="flex justify-between items-center text-sm border-b border-dashed border-gray-300 pb-1">
                    <span class="font-bold text-gray-600">Total Gross Sales:</span>
                    <span id="confTotalSales" class="font-mono font-black text-slate-800"></span>
                </div>
                <div class="flex justify-between items-center text-xs pl-4 border-b border-dashed border-gray-200 pb-1">
                    <span class="text-gray-500">- Cash:</span>
                    <span id="confCash" class="font-mono font-bold text-green-600"></span>
                </div>
                <div class="flex justify-between items-center text-xs pl-4 border-b border-dashed border-gray-200 pb-1">
                    <span class="text-gray-500">- Bank/GCash:</span>
                    <span id="confBank" class="font-mono font-bold text-blue-600"></span>
                </div>
                <div class="flex justify-between items-center text-xs pl-4 border-b border-dashed border-gray-300 pb-1">
                    <span class="text-gray-500">- Cheque:</span>
                    <span id="confCheque" class="font-mono font-bold text-purple-600"></span>
                </div>
                
                <div class="flex justify-between items-center text-sm border-b border-dashed border-gray-300 pb-1 mt-2">
                    <span class="font-bold text-orange-600">- Petty Cash Expenses:</span>
                    <span id="confPCExp" class="font-mono font-bold text-orange-600"></span>
                </div>
                <div class="flex justify-between items-center text-sm border-b border-dashed border-gray-300 pb-1">
                    <span class="font-bold text-blue-600">- Cash Sales Expenses:</span>
                    <span id="confCSExp" class="font-mono font-bold text-blue-600"></span>
                </div>
                <div class="flex justify-between items-center text-sm border-b border-dashed border-gray-300 pb-1">
                    <span class="font-bold text-purple-600">- Head Office (GCash) Paid:</span>
                    <span id="confHOExp" class="font-mono font-bold text-purple-600"></span>
                </div>

                <div class="flex justify-between items-center text-sm pt-1">
                    <span class="font-black text-slate-800 uppercase tracking-wide">Ending Petty Cash:</span>
                    <span id="confPC" class="font-mono font-black text-lg text-green-700"></span>
                </div>
            </div>

            <div class="flex gap-3">
                <button type="button" onclick="closeConfirmModal()" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-800 py-2.5 rounded-lg text-sm font-bold transition">Back to Edit</button>
                <button type="button" id="finalSubmitBtn" onclick="confirmAndSubmit()" class="flex-1 bg-blue-600 hover:bg-blue-700 text-white py-2.5 rounded-lg text-sm font-bold shadow transition"><i class="fa-solid fa-paper-plane mr-2"></i> Confirm & Submit</button>
            </div>
        </div>
    </div>

    <script>
        const isViewMode = <?= ($view_mode || $is_admin_view) ? 'true' : 'false' ?>;
        const reportId = <?= $report_id ?? 0 ?>;
        const savedSales = <?= json_encode($sales_items) ?>;
        const savedTechs = <?= json_encode($techs) ?>;
        const savedExps = <?= json_encode($expenses) ?>;
        const savedHwCosts = <?= json_encode($hw_expenses) ?>;
        const savedRepairs = <?= json_encode($repairs) ?>;
        const incomingTotal = <?= $incoming_cash_total ?>;
        
        const mtdSalesExclToday = <?= $mtd_sales_excl_today ?>;
        const mtdItemSalesExclToday = <?= $mtd_item_sales_excl_today ?>;
        const daysInMonth = <?= $days_in_month ?>;
        const reportDay = <?= $day_of_report ?>;
        const storeName = <?= json_encode($_SESSION['store_name'] ?? 'Store') ?>;

        // Pass PHP arrays to JS for Dynamic Name Toggling
        const techsList = <?= json_encode(array_column($tech_list, 'name')) ?>;
        const agentsList = <?= json_encode(array_column($agent_list, 'name')) ?>;

        <?php if($is_admin_view): ?>
        function openAdminPCModal() { document.getElementById('adminPCModal').classList.remove('hidden'); document.getElementById('adminPCModal').classList.add('flex'); }
        function closeAdminPCModal() { document.getElementById('adminPCModal').classList.add('hidden'); document.getElementById('adminPCModal').classList.remove('flex'); }
        function submitAdminPC() {
            const formData = new FormData();
            formData.append('action', 'admin_edit_petty_cash');
            formData.append('report_id', <?= $report_id ?? 0 ?>);
            formData.append('new_balance', document.getElementById('adminNewPC').value);
            fetch('request_handler.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { if(data.success) location.reload(); else alert("Error: " + data.message); });
        }
        function openAdminBasePCModal() { document.getElementById('adminBasePCModal').classList.remove('hidden'); document.getElementById('adminBasePCModal').classList.add('flex'); }
        function closeAdminBasePCModal() { document.getElementById('adminBasePCModal').classList.add('hidden'); document.getElementById('adminBasePCModal').classList.remove('flex'); }
        function submitAdminBasePC() {
            const formData = new FormData();
            formData.append('action', 'admin_edit_base_pc');
            formData.append('store_id', <?= $store_id_for_query ?>);
            formData.append('new_balance', document.getElementById('adminNewBasePC').value);
            fetch('request_handler.php', { method: 'POST', body: formData }).then(res => res.json()).then(data => { if(data.success) location.reload(); else alert("Error: " + data.message); });
        }
        <?php endif; ?>

        function openRequestModal() { 
            document.getElementById('requestModal').classList.remove('hidden'); 
            document.getElementById('requestModal').classList.add('flex'); 
        }
        
        function submitRequest(event) { 
            const reason = document.getElementById('requestReason').value; 
            if(!reason) { alert("Please enter a reason."); return; } 
            
            const btn = event.target;
            const originalText = btn.innerText;
            btn.innerText = "Sending...";
            btn.disabled = true;
            
            const formData = new FormData(); 
            formData.append('action', 'submit_request'); 
            formData.append('report_id', reportId); 
            formData.append('reason', reason); 
            
            fetch('request_handler.php', { method: 'POST', body: formData })
                .then(res => res.text()) 
                .then(text => { 
                    try {
                        const data = JSON.parse(text);
                        if(data.success) { 
                            alert("Request sent successfully to the Master Admin!"); 
                            location.reload(); 
                        } else { 
                            alert("Error: " + data.message); 
                            btn.innerText = originalText;
                            btn.disabled = false;
                        } 
                    } catch(e) {
                        alert("Server error occurred.");
                        btn.innerText = originalText;
                        btn.disabled = false;
                    }
                }).catch(err => {
                    alert("Network error: " + err);
                    btn.innerText = originalText;
                    btn.disabled = false;
                }); 
        }

        function saveAsDraft() {
            document.getElementById('isDraftInput').value = '1';
            const form = document.getElementById('dsrForm');
            form.noValidate = true; 
            const btn = document.getElementById('draftBtn');
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-2"></i> Saving...';
            btn.disabled = true;
            form.submit();
        }

        function reviewSubmission() {
            const form = document.getElementById('dsrForm');
            if (!form.checkValidity()) {
                form.reportValidity();
                return;
            }
            
            const dateVal = document.getElementById('reportDate').value;
            const options = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };
            const formattedDate = new Date(dateVal).toLocaleDateString('en-US', options);
            
            const isNoSales = document.getElementById('noSalesCheck') && document.getElementById('noSalesCheck').checked;
            
            document.getElementById('confDate').innerText = formattedDate;
            
            if (isNoSales) {
                document.getElementById('confSalesAlert').classList.remove('hidden');
                document.getElementById('confMetrics').classList.add('opacity-50');
            } else {
                document.getElementById('confSalesAlert').classList.add('hidden');
                document.getElementById('confMetrics').classList.remove('opacity-50');
            }
            
            document.getElementById('confTotalSales').innerText = '₱ ' + document.getElementById('sumTotalSales').innerText;
            document.getElementById('confCash').innerText = '₱ ' + document.getElementById('sumCash').innerText;
            document.getElementById('confBank').innerText = '₱ ' + document.getElementById('sumBank').innerText;
            document.getElementById('confCheque').innerText = '₱ ' + document.getElementById('sumCheque').innerText;
            
            document.getElementById('confPCExp').innerText = '₱ ' + document.getElementById('calcPCExp').innerText.replace('- ', '');
            document.getElementById('confCSExp').innerText = '₱ ' + document.getElementById('calcCSExp').innerText.replace('- ', '');
            document.getElementById('confHOExp').innerText = '₱ ' + document.getElementById('calcHOExp').innerText;
            
            document.getElementById('confPC').innerText = document.getElementById('calcEndingPC').innerText;
            
            document.getElementById('confirmModal').classList.remove('hidden');
            document.getElementById('confirmModal').classList.add('flex');
        }

        function closeConfirmModal() {
            document.getElementById('confirmModal').classList.add('hidden');
            document.getElementById('confirmModal').classList.remove('flex');
        }

        function confirmAndSubmit() {
            document.getElementById('isDraftInput').value = '0'; 
            const btn = document.getElementById('finalSubmitBtn');
            btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin mr-2"></i> Submitting...';
            btn.disabled = true;
            document.getElementById('dsrForm').submit();
        }

        window.onload = function() {
            if(!document.getElementById('reportDate').value) document.getElementById('reportDate').valueAsDate = new Date();
            if(savedSales.length > 0) savedSales.forEach(s => addSalesRow(s)); else if(!isViewMode && !<?= $is_admin_view ? 'true' : 'false' ?>) addSalesRow();
            savedTechs.forEach(t => addTechRow(t)); 
            savedExps.forEach(e => addExpenseRow(e)); 
            savedHwCosts.forEach(h => addHwRow(h)); 
            savedRepairs.forEach(r => addRepairRow(r));
            toggleNoSales(); 
            updateSummary();
        };
        
        function toggleNoSales() {
            const isNoSales = document.getElementById('noSalesCheck') && document.getElementById('noSalesCheck').checked;
            const salesSection = document.getElementById('salesGridSection');
            if(salesSection) {
                if(isNoSales) {
                    salesSection.classList.add('opacity-30', 'pointer-events-none');
                } else {
                    salesSection.classList.remove('opacity-30', 'pointer-events-none');
                }
            }
            updateSummary();
        }

        const openingPC = parseFloat(document.getElementById('openingPC').value) || 0;

        function openPendingModal() {
            document.getElementById('searchPending').value = '';
            document.getElementById('pendingModal').classList.remove('hidden');
            document.getElementById('pendingModal').classList.add('flex');
            document.getElementById('pendingBody').innerHTML = '<tr><td colspan="6" class="p-4 text-center text-gray-500"><i class="fa-solid fa-spinner fa-spin mr-2"></i>Loading records...</td></tr>';

            fetch('fetch_pending.php')
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('pendingBody');
                    tbody.innerHTML = '';
                    if(data.length === 0) { tbody.innerHTML = '<tr><td colspan="6" class="p-8 text-center text-gray-400 italic bg-slate-50 rounded">No pending down payments found.</td></tr>'; return; }
                    data.forEach(row => {
                        const days = parseInt(row.days_elapsed);
                        const ageColor = days > 30 ? 'bg-red-100 text-red-600' : (days > 7 ? 'bg-orange-100 text-orange-600' : 'bg-green-100 text-green-600');
                        const total = parseFloat(row.total_amount) || 0;
                        const paid = parseFloat(row.paid_amount) || 0;
                        const balance = parseFloat(row.balance) || 0;
                        const oldCR = row.collection_receipt || '-';

                        const tr = document.createElement('tr'); 
                        tr.className = "hover:bg-blue-50 transition border-b border-gray-100 last:border-0";
                        tr.innerHTML = `
                            <td class="p-3 align-top"><div class="font-bold text-slate-700 text-xs">${new Date(row.report_date).toLocaleDateString()}</div><span class="text-[9px] px-2 py-0.5 rounded border ${ageColor} mt-1 inline-block font-bold">${days} days old</span></td>
                            <td class="p-3 align-top"><div class="font-bold text-slate-800 text-sm">${row.client_name}</div><div class="text-[11px] text-gray-500 truncate max-w-[180px]">${row.item_name}</div><div class="text-[9px] text-blue-500 font-bold uppercase mt-0.5"><i class="fa-solid fa-user-tag mr-1"></i>${row.sales_agent}</div></td>
                            <td class="p-3 text-right font-mono text-xs text-gray-500 align-top">₱${total.toLocaleString(undefined,{minimumFractionDigits:2})}</td>
                            <td class="p-3 text-right font-mono text-xs text-green-600 font-bold align-top">₱${paid.toLocaleString(undefined,{minimumFractionDigits:2})}</td>
                            <td class="p-3 text-right font-mono text-sm font-bold text-red-600 align-top bg-red-50 rounded-lg">₱${balance.toLocaleString(undefined,{minimumFractionDigits:2})}</td>
                            <td class="p-3 text-center align-middle">
                                <button type="button" onclick="openPaymentConfig('${encodeURIComponent(row.client_name)}', '${encodeURIComponent(row.item_name)}', '${encodeURIComponent(row.sales_agent)}', ${balance}, '${encodeURIComponent(oldCR)}')" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded shadow-sm text-xs font-bold transition flex items-center gap-2 mx-auto">
                                    <span>Select</span> <i class="fa-solid fa-chevron-right"></i>
                                </button>
                            </td>`;
                        tbody.appendChild(tr);
                    });
                })
                .catch(err => { console.error(err); document.getElementById('pendingBody').innerHTML = '<tr><td colspan="6" class="p-4 text-center text-red-500">Error loading data.</td></tr>'; });
        }

        function filterPending() {
            const input = document.getElementById("searchPending").value.toUpperCase();
            const rows = document.getElementById("pendingBody").getElementsByTagName("tr");
            for (let i = 0; i < rows.length; i++) {
                const td = rows[i].getElementsByTagName("td")[1]; 
                if (td) {
                    const txtValue = td.textContent || td.innerText;
                    rows[i].style.display = txtValue.toUpperCase().indexOf(input) > -1 ? "" : "none";
                }
            }
        }

        function openPaymentConfig(client, item, agent, balance, oldCR) {
            client = decodeURIComponent(client); item = decodeURIComponent(item); agent = decodeURIComponent(agent); oldCR = decodeURIComponent(oldCR);
            document.getElementById('pendingModal').classList.add('hidden'); document.getElementById('pendingModal').classList.remove('flex');
            document.getElementById('paymentConfigModal').classList.remove('hidden'); document.getElementById('paymentConfigModal').classList.add('flex');
            document.getElementById('payClient').innerText = client;
            document.getElementById('payAgent').value = agent;
            document.getElementById('payItem').value = item;
            document.getElementById('payBalance').value = balance;
            
            const oldCRInput = document.getElementById('payOldCR');
            if (oldCRInput) oldCRInput.value = oldCR;

            document.querySelector('input[name="payType"][value="Full"]').checked = true;
            togglePayType(); 
        }

        function closePaymentConfig() {
            document.getElementById('paymentConfigModal').classList.add('hidden'); document.getElementById('paymentConfigModal').classList.remove('flex');
            document.getElementById('pendingModal').classList.remove('hidden'); document.getElementById('pendingModal').classList.add('flex');
        }

        function togglePayType() {
            const type = document.querySelector('input[name="payType"]:checked').value;
            const balance = document.getElementById('payBalance').value;
            const amountInput = document.getElementById('payAmount');
            const siField = document.getElementById('siField'); 

            if (type === 'Full') {
                amountInput.value = balance;
                amountInput.readOnly = true; 
                amountInput.classList.add('bg-gray-100');
                if(siField) siField.classList.remove('hidden'); 
                document.getElementById('balHint').innerText = "Amount locked to remaining balance.";
            } else {
                amountInput.value = "";
                amountInput.readOnly = false;
                amountInput.classList.remove('bg-gray-100');
                if(siField) siField.classList.add('hidden');
                document.getElementById('balHint').innerText = `Max: ₱${parseFloat(balance).toLocaleString()}`;
            }
        }

        function confirmPayment() {
            const type = document.querySelector('input[name="payType"]:checked').value;
            const amount = parseFloat(document.getElementById('payAmount').value) || 0;
            const crNum = document.getElementById('payCRNum').value;
            const siNumEl = document.getElementById('paySINum');
            const siNum = siNumEl ? siNumEl.value : ''; 
            const oldCREl = document.getElementById('payOldCR');
            const oldCR = oldCREl ? oldCREl.value : '';

            const client = document.getElementById('payClient').innerText;
            const item = document.getElementById('payItem').value;
            const agent = document.getElementById('payAgent').value;
            const balance = parseFloat(document.getElementById('payBalance').value);

            if (amount <= 0) { alert("Please enter a valid amount."); return; }
            if (type === 'Progressive' && amount > balance) { alert("Amount cannot exceed the balance!"); return; }
            if (type === 'Full' && !siNum) { alert("Please enter the Sales Invoice #."); return; }
            if (!crNum) { alert("Please enter the New CR #."); return; }

            const status = (type === 'Full') ? 'BalancePayment' : 'DownPayment'; 
            const finalSI = (type === 'Full') ? siNum : '';
            const itemName = item + (type === 'Full' ? " (Full Settle)" : " (Part Settle)");

            let adjReason = '';
            if (type === 'Progressive') {
                const newBal = balance - amount;
                adjReason = `Rem Bal: ${newBal.toFixed(2)}`;
            }

            addSalesRow({
                sales_invoice: finalSI,
                collection_receipt: crNum,
                client_name: client,
                item_name: itemName,
                sales_agent: agent,
                total_amount: amount.toFixed(2),
                status: status, 
                net_amount: amount.toFixed(2),
                previous_cr: oldCR,
                adjustment_reason: adjReason
            });

            document.getElementById('paymentConfigModal').classList.add('hidden');
            document.getElementById('paymentConfigModal').classList.remove('flex');
            
            const rows = document.getElementById('salesBody').rows;
            const newRow = rows[rows.length - 1];
            newRow.classList.add('bg-green-50');
            setTimeout(() => newRow.classList.remove('bg-green-50'), 2000);
        }

        function parseSource(src) {
            if (!src || src === 'Store Cash') return 'Petty Cash';
            return src;
        }

        // --- NEW: DYNAMIC NAME SWAPPING FOR COMMISSIONS ---
        function swapNames(typeSelect, selectedName = '') {
            const nameSelect = typeSelect.closest('.flex-col').querySelector('.tech-name');
            const list = typeSelect.value === 'Tech Commission' ? techsList : agentsList;
            nameSelect.innerHTML = '<option value="">Select Name...</option>' + list.map(n => `<option value="${n}" ${n === selectedName ? 'selected' : ''}>${n}</option>`).join('');
        }

        function addTechRow(data=null) { 
            const div = document.createElement('div'); div.className="flex flex-col w-full gap-1 mb-1 p-1 bg-indigo-50 rounded border border-indigo-100 group"; 
            const valName = data?data.payee:''; 
            const valAmt = data?data.amount:''; 
            const valRem = data?data.remarks:''; 
            const valSrc = parseSource(data?data.payment_source:'Petty Cash'); 
            const valType = (data && data.description === 'Sales Agent Commission') ? 'Sales Agent Commission' : 'Tech Commission';
            const dis=isViewMode?'disabled':'';
            
            div.innerHTML=`
                <div class="flex gap-1 w-full">
                    <select name="tech_desc[]" class="tech-type w-1/3 border rounded px-1 py-1 text-[10px] font-bold text-indigo-800" onchange="swapNames(this); updateSummary()" ${dis}>
                        <option value="Tech Commission" ${valType === 'Tech Commission' ? 'selected' : ''}>Technician</option>
                        <option value="Sales Agent Commission" ${valType === 'Sales Agent Commission' ? 'selected' : ''}>Sales Agent</option>
                    </select>
                    <select name="tech_name[]" class="tech-name w-1/3 border rounded px-1 py-1 text-[10px] font-bold text-indigo-800" onchange="updateSummary()" ${dis} required>
                    </select>
                    <input type="number" name="tech_amount[]" value="${valAmt}" placeholder="Amount" class="tech-amount w-1/3 border rounded px-1 py-1 text-[10px] font-mono" step="0.01" oninput="updateSummary()" ${dis}>
                </div>
                <div class="flex gap-1 w-full">
                    <select name="tech_source[]" class="tech-source w-1/3 border rounded px-1 py-1 text-[10px] text-gray-600" onchange="updateSummary()" ${dis}>
                        <option value="Petty Cash">Petty Cash</option>
                        <option value="Cash Sales">Cash Sales</option>
                        <option value="Head Office">Head Office (GCash)</option>
                    </select>
                    <input type="text" name="tech_remarks[]" value="${valRem}" placeholder="Remarks (Ref#)" class="tech-remarks w-full border rounded px-1 py-1 text-[10px]" oninput="updateSummary()" ${dis}>
                    ${!isViewMode?'<button type="button" onclick="this.closest(\'.group\').remove(); updateSummary()" class="text-red-400 w-6 text-center hover:text-red-600"><i class="fa-solid fa-times"></i></button>':''}
                </div>`;
            
            document.getElementById('techContainer').appendChild(div); 
            swapNames(div.querySelector('.tech-type'), valName);
            if(valSrc) div.querySelector('.tech-source').value = valSrc;
        }

        function addExpenseRow(data=null) { 
            const div = document.createElement('div'); div.className="flex gap-1 items-center mb-1 p-1 bg-orange-50 rounded border border-orange-100"; 
            const cat=data?data.category:'Transpo'; const desc=data?data.description:''; const remarks=data?data.remarks:''; const amt=data?data.amount:''; const valSrc=parseSource(data?data.payment_source:'Petty Cash'); const dis=isViewMode?'disabled':'';
            div.innerHTML=`<div class="flex flex-col w-full gap-1"><div class="flex gap-1"><select name="category[]" class="exp-cat w-1/3 border rounded px-1 py-1 text-xs" onchange="updateSummary()" ${dis}><option value="Transpo">Transpo</option><option value="Food">Food</option><option value="Supplies">Supplies</option><option value="Others">Others</option></select><input type="text" name="description[]" value="${desc}" placeholder="Desc" class="exp-desc w-1/3 border rounded px-1 py-1 text-xs" oninput="updateSummary()" ${dis}><input type="number" name="amount[]" value="${amt}" placeholder="0.00" class="expense-amount w-1/3 border rounded px-1 py-1 text-xs font-mono" step="0.01" oninput="updateSummary()" ${dis}></div><div class="flex gap-1"><select name="exp_source[]" class="exp-source w-1/2 border rounded px-1 py-1 text-[10px] bg-white text-gray-600" onchange="updateSummary()" ${dis}><option value="Petty Cash">Petty Cash</option><option value="Cash Sales">Cash Sales</option><option value="Head Office">Head Office (GCash)</option></select><input type="text" name="remarks[]" value="${remarks}" placeholder="Ref # / Remarks" class="exp-rem w-1/2 border rounded px-1 py-1 text-[10px]" ${dis}>${!isViewMode?'<button type="button" onclick="this.closest(\'.flex-col\').parentElement.remove(); updateSummary()" class="text-red-400 ml-1"><i class="fa-solid fa-trash"></i></button>':''}</div></div>`; 
            if(cat) div.querySelector('.exp-cat').value = cat; 
            div.querySelector('.exp-source').value = valSrc;
            document.getElementById('expenseContainer').appendChild(div); 
        }

        function addHwRow(data=null) {
            const div = document.createElement('div'); div.className="flex gap-1 items-center mb-1 p-1 bg-teal-50 rounded border border-teal-100";
            const desc = data ? data.description : ''; const amt = data ? data.amount : ''; const valSrc=parseSource(data?data.payment_source:'Petty Cash'); const dis = isViewMode ? 'disabled' : '';
            div.innerHTML = `<input type="hidden" name="hw_category[]" value="Hardware Expenses"><div class="flex flex-col w-full gap-1"><div class="flex gap-1"><input type="text" name="hw_desc[]" value="${desc}" placeholder="Item / Details" class="hw-desc w-2/3 border rounded px-1 py-1 text-xs" oninput="updateSummary()" ${dis}><input type="number" name="hw_amount[]" value="${amt}" placeholder="0.00" class="hw-amount w-1/3 border rounded px-1 py-1 text-xs font-mono" step="0.01" oninput="updateSummary()" ${dis}></div><div class="flex gap-1"><select name="hw_source[]" class="hw-source w-full border rounded px-1 py-1 text-[10px] bg-white text-gray-600" onchange="updateSummary()" ${dis}><option value="Petty Cash">Petty Cash</option><option value="Cash Sales">Cash Sales</option><option value="Head Office">Head Office (GCash)</option></select>${!isViewMode ? '<button type="button" onclick="this.closest(\'.flex-col\').parentElement.remove(); updateSummary()" class="text-red-400 ml-1"><i class="fa-solid fa-times"></i></button>' : ''}</div></div>`;
            div.querySelector('.hw-source').value = valSrc;
            document.getElementById('hwCostContainer').appendChild(div);
        }

        function addRepairRow(data=null) { const div = document.createElement('div'); div.className="flex gap-1 items-center mb-1"; const model=data?data.device_model:''; const issue=data?data.issue_description:''; const dis=isViewMode?'disabled':''; div.innerHTML=`<input type="text" name="repair_model[]" value="${model}" placeholder="Model" class="rep-model w-1/2 border rounded px-1 py-1 text-xs" oninput="updateSummary()" ${dis}><input type="text" name="repair_issue[]" value="${issue}" placeholder="Issue" class="rep-issue w-1/2 border rounded px-1 py-1 text-xs" oninput="updateSummary()" ${dis}>${!isViewMode?'<button type="button" onclick="this.parentElement.remove(); updateSummary()" class="text-red-400"><i class="fa-solid fa-times"></i></button>':''}`; document.getElementById('repairContainer').appendChild(div); }

        function addSalesRow(data = {}) {
            const tbody = document.getElementById('salesBody'); const row = document.createElement('tr'); row.className = "border-b border-slate-100 hover:bg-slate-50";
            let si='', cr='', client='', item='', terms='', total='', agent=''; let ci=0, cl=0, cm=0, bi=0, bl=0, bm=0; 
            let status='Standard', net=0, rec=0, recName='', ewt=0;
            let prevCR='', adjReason='';
            let bName='', chBank='', chItem=0, chLabor=0, chMat=0;

            if(Array.isArray(data) && data.length > 0) { 
                si=data[0]; cr=data[1]; client=data[2]; item=data[3]; terms=data[4]; total=data[5]; agent=data[6]; 
                if(total) total = total.replace(/[^0-9.]/g, ''); 
                net = total; 
            } 
            else if (data.id || data.client_name) { 
                si=data.sales_invoice || ''; cr=data.collection_receipt || ''; client=data.client_name || ''; 
                item=data.item_name || ''; terms=data.payment_terms || ''; total=data.total_amount || 0; 
                agent=data.sales_agent || ''; 
                ci=data.cash_item || 0; cl=data.cash_labor || 0; cm=data.cash_material || 0; 
                bi=data.bank_item || 0; bl=data.bank_labor || 0; bm=data.bank_material || 0; 
                status=data.status || 'Standard'; net=data.net_amount || total; 
                rec=data.receiving_store_id || 0; recName=data.receiver_name || '';
                ewt=data.ewt_deduction || 0;
                prevCR = data.previous_cr || ''; adjReason = data.adjustment_reason || '';
                bName = data.bank_name || '';
                chBank = data.cheque_bank || '';
                chItem = parseFloat(data.cheque_item) || 0;
                chLabor = parseFloat(data.cheque_labor) || 0;
                chMat = parseFloat(data.cheque_material) || 0;
            }
            const dis = isViewMode ? 'disabled' : ''; const pasteAttr = (!isViewMode && tbody.rows.length === 0) ? 'onpaste="handlePaste(event)"' : '';
            row.innerHTML = `
                <td class="border-r border-slate-200"><input type="text" name="grid_si_num[]" value="${si}" class="grid-input grid-si" ${pasteAttr} readonly></td>
                <td class="border-r border-slate-200"><input type="text" name="grid_cr_num[]" value="${cr}" class="grid-input grid-cr" readonly></td>
                <td class="border-r border-slate-200"><input type="text" name="grid_client[]" value="${client}" class="grid-input grid-client" readonly></td>
                <td class="border-r border-slate-200"><input type="text" name="grid_item[]" value="${item}" class="grid-input grid-item" readonly></td>
                <td class="border-r border-slate-200"><input type="text" name="grid_terms[]" value="${terms}" class="grid-input grid-terms" readonly></td>
                <td class="border-r border-slate-200"><input type="text" name="grid_total[]" value="${total}" class="grid-input grid-amount text-right font-mono" readonly></td>
                <td class="border-r border-slate-200"><input type="text" name="grid_agent[]" value="${agent}" class="grid-input grid-agent uppercase" readonly></td>
                <td class="border-r border-slate-200 text-center no-print">
                    <button type="button" onclick="openBreakdown(this)" class="btn-detail text-[10px] border px-2 py-1 rounded ${isViewMode?'opacity-50 cursor-not-allowed':''} transition-colors">Details</button>
                    <input type="hidden" name="h_ci[]" class="h-ci" value="${ci}"><input type="hidden" name="h_cl[]" class="h-cl" value="${cl}"><input type="hidden" name="h_cm[]" class="h-cm" value="${cm}">
                    <input type="hidden" name="h_bi[]" class="h-bi" value="${bi}"><input type="hidden" name="h_bl[]" class="h-bl" value="${bl}"><input type="hidden" name="h_bm[]" class="h-bm" value="${bm}">
                    <input type="hidden" name="h_bank_name[]" class="h-bank-name" value="${bName}">
                    <input type="hidden" name="h_chi[]" class="h-chi" value="${chItem}"><input type="hidden" name="h_chl[]" class="h-chl" value="${chLabor}"><input type="hidden" name="h_chm[]" class="h-chm" value="${chMat}">
                    <input type="hidden" name="h_ch_bank[]" class="h-ch-bank" value="${chBank}">
                    <input type="hidden" name="h_status[]" class="h-status" value="${status}"><input type="hidden" name="h_net[]" class="h-net" value="${net}">
                    <input type="hidden" name="h_rec[]" class="h-rec" value="${rec}"><input type="hidden" name="h_rec_name[]" class="h-rec-name" value="${recName}">
                    <input type="hidden" name="h_ewt[]" class="h-ewt" value="${ewt}">
                    <input type="hidden" name="h_prev_cr[]" class="h-prev-cr" value="${prevCR}"><input type="hidden" name="h_reason[]" class="h-reason" value="${adjReason}">
                </td>
                ${!isViewMode ? '<td class="text-center no-print"><button type="button" onclick="this.closest(\'tr\').remove(); updateSummary()" class="text-red-400"><i class="fa-solid fa-times"></i></button></td>' : ''}
            `;
            tbody.appendChild(row);
        }

        function handlePaste(e) { e.preventDefault(); const rows = (e.clipboardData || window.clipboardData).getData('Text').trim().split(/\r\n|\n|\r/).filter(r => r.trim() !== ''); if(rows.length > 0) { const tr = e.target.closest('tr'); if(tr && tr.querySelectorAll('input')[0].value === '') tr.remove(); } rows.forEach(row => { let cols = row.split(/\t/); while (cols.length > 7 && cols[0].trim() === "") cols.shift(); while (cols.length > 0 && cols[cols.length - 1].trim() === "") cols.pop(); if (cols.length > 7 && (!cols[6] || cols[6] === "") && cols[7]) cols.splice(6, 1); if(cols[5]) cols[5] = cols[5].replace(/[^0-9.]/g, ''); addSalesRow(cols); }); updateSummary(); }
        
        function openBreakdown(btn) { 
            if(isViewMode) return; 
            const row = btn.closest('tr'); 
            const rowTotal = parseFloat(row.querySelector('.grid-amount').value.replace(/,/g, '')) || 0; 
            const idx = row.rowIndex - 1; 
            
            const clientName = row.querySelector('.grid-client').value || "";
            if(rowTotal === 0 && clientName.trim() === "") { return; } 
            
            document.getElementById('bdClientName').innerText = clientName || "Unknown"; 
            document.getElementById('bdRowIndex').value = idx; 
            document.getElementById('bdOriginalTotal').value = rowTotal; 
            
            const getVal = (cls) => { const el = row.querySelector(cls); return el ? el.value : ''; };
            const getFloat = (cls) => { return parseFloat(getVal(cls)) || 0; };

            const status = getVal('.h-status') || 'Standard'; 
            const netAmt = getFloat('.h-net') || rowTotal; 
            const rec = getVal('.h-rec') || 0; 
            const ewtVal = getFloat('.h-ewt');
            const prevCR = getVal('.h-prev-cr');
            const reason = getVal('.h-reason');

            let displayStatus = (status === 'EWT') ? 'Standard' : status; 
            const radio = document.querySelector(`input[name="bdStatus"][value="${displayStatus}"]`);
            if(radio) radio.checked = true; else document.querySelector(`input[name="bdStatus"][value="Standard"]`).checked = true;

            document.getElementById('ewtCheck').checked = (ewtVal > 0);
            document.getElementById('bdEwtInput').value = ewtVal > 0 ? ewtVal : '';
            document.getElementById('bdDPInput').value = (status === 'DownPayment' || status === 'BalancePayment') ? netAmt : '';
            document.getElementById('bdReceiver').value = rec; 
            document.getElementById('bdBalInput').value = (status === 'BalancePayment') ? netAmt : '';
            document.getElementById('bdPrevCR').value = prevCR;
            document.getElementById('bdAdjReason').value = reason;

            document.getElementById('bdCashItem').value=getVal('.h-ci')>0?getVal('.h-ci'):''; 
            document.getElementById('bdCashLabor').value=getVal('.h-cl')>0?getVal('.h-cl'):''; 
            document.getElementById('bdCashMat').value=getVal('.h-cm')>0?getVal('.h-cm'):''; 
            
            document.getElementById('bdBankName').value = getVal('.h-bank-name');
            document.getElementById('bdBankItem').value=getVal('.h-bi')>0?getVal('.h-bi'):''; 
            document.getElementById('bdBankLabor').value=getVal('.h-bl')>0?getVal('.h-bl'):''; 
            document.getElementById('bdBankMat').value=getVal('.h-bm')>0?getVal('.h-bm'):''; 
            
            document.getElementById('bdChequeBank').value = getVal('.h-ch-bank');
            document.getElementById('bdChequeItem').value = getVal('.h-chi')>0?getVal('.h-chi'):'';
            document.getElementById('bdChequeLabor').value = getVal('.h-chl')>0?getVal('.h-chl'):'';
            document.getElementById('bdChequeMat').value = getVal('.h-chm')>0?getVal('.h-chm'):'';

            toggleBdStatus(); 
            document.getElementById('breakdownModal').classList.remove('hidden'); document.getElementById('breakdownModal').classList.add('flex'); 
        }
        
        function closeBreakdownModal() { document.getElementById('breakdownModal').classList.add('hidden'); document.getElementById('breakdownModal').classList.remove('flex'); }
        
        function toggleBdStatus() { 
            const status = document.querySelector('input[name="bdStatus"]:checked').value; 
            const isEwt = document.getElementById('ewtCheck').checked;
            const container = document.getElementById('dynamicInputs');
            const ewtRow = document.getElementById('ewtRow');
            const dpRow = document.getElementById('dpRow');
            const balRow = document.getElementById('balRow');
            const locSec = document.getElementById('cashLocationSec');
            const origTotal = parseFloat(document.getElementById('bdOriginalTotal').value); 
            
            const ewtInput = document.getElementById('bdEwtInput');
            const dpInput = document.getElementById('bdDPInput');
            const balInput = document.getElementById('bdBalInput');

            container.classList.add('hidden'); ewtRow.classList.add('hidden'); dpRow.classList.add('hidden'); balRow.classList.add('hidden'); locSec.classList.add('hidden');
            const paymentSec = document.getElementById('bdPaymentSections');
            if(paymentSec) paymentSec.classList.remove('opacity-50', 'pointer-events-none');

            if (status === 'Advanced' || status === 'Cancelled') {
                if(paymentSec) paymentSec.classList.add('opacity-50', 'pointer-events-none');
                locSec.classList.add('hidden');
                clearBdInputs();
                document.getElementById('bdTargetDisplay').innerText = "0.00";
            } 
            else {
                locSec.classList.remove('hidden');
                if (status === 'DownPayment' || status === 'BalancePayment' || isEwt) { container.classList.remove('hidden'); }
                if (status === 'DownPayment') dpRow.classList.remove('hidden');
                if (status === 'BalancePayment') balRow.classList.remove('hidden');
                if (isEwt) ewtRow.classList.remove('hidden');
                
                let target = origTotal;
                const ewtVal = isEwt ? (parseFloat(ewtInput.value) || 0) : 0;
                
                if (status === 'Standard') target = origTotal - ewtVal;
                else if (status === 'DownPayment') target = parseFloat(dpInput.value) || 0;
                else if (status === 'BalancePayment') {
                    let val = parseFloat(balInput.value);
                    if(isNaN(val)) { val = origTotal - ewtVal; balInput.value = val; }
                    target = val;
                }
                document.getElementById('bdTargetDisplay').innerText = target.toLocaleString('en-US', {minimumFractionDigits:2});
            }
            updateBdTotal(); 
        }
        
        function clearBdInputs() { 
            ['bdCashItem','bdCashLabor','bdCashMat','bdBankItem','bdBankLabor','bdBankMat', 'bdChequeItem', 'bdChequeLabor', 'bdChequeMat'].forEach(id => document.getElementById(id).value = ''); 
            document.getElementById('bdChequeBank').value = "";
            document.getElementById('bdBankName').value = "";
        }
        
        ['bdCashItem','bdCashLabor','bdCashMat','bdBankItem','bdBankLabor','bdBankMat', 'bdEwtInput', 'bdDPInput', 'bdBalInput', 'bdChequeItem', 'bdChequeLabor', 'bdChequeMat'].forEach(id => {
            const el = document.getElementById(id); if(el) el.addEventListener('input', () => { toggleBdStatus(); updateBdTotal(); });
        });
        
        function updateBdTotal() { 
            const target = parseFloat(document.getElementById('bdTargetDisplay').innerText.replace(/,/g, '')) || 0;
            let sum = 0; 
            ['bdCashItem','bdCashLabor','bdCashMat','bdBankItem','bdBankLabor','bdBankMat', 'bdChequeItem', 'bdChequeLabor', 'bdChequeMat'].forEach(id => { 
                sum += parseFloat(document.getElementById(id).value) || 0; 
            }); 
            
            const display = document.getElementById('bdTotalDisplay'); const err = document.getElementById('bdErrorMsg'); 
            if (Math.abs(sum - target) > 0.01) { display.className = "font-mono font-bold text-lg text-red-600"; err.classList.remove('hidden'); } else { display.className = "font-mono font-bold text-lg text-green-600"; err.classList.add('hidden'); } 
            display.innerText = sum.toLocaleString('en-US', {minimumFractionDigits:2}); 
            const origTotal = parseFloat(document.getElementById('bdOriginalTotal').value); const ewtVal = parseFloat(document.getElementById('bdEwtInput').value) || 0; const dpVal = parseFloat(document.getElementById('bdDPInput').value) || 0; const status = document.querySelector('input[name="bdStatus"]:checked').value; 
            document.getElementById('ewtError').classList.add('hidden'); document.getElementById('dpError').classList.add('hidden'); 
            if(ewtVal > origTotal) document.getElementById('ewtError').classList.remove('hidden'); 
            if(status === 'DownPayment') { if(dpVal > origTotal) document.getElementById('dpError').classList.remove('hidden'); } 
        }
        
        function saveBreakdown() { 
            const status = document.querySelector('input[name="bdStatus"]:checked').value; const sum = parseFloat(document.getElementById('bdTotalDisplay').innerText.replace(/,/g, '')) || 0; 
            const target = parseFloat(document.getElementById('bdTargetDisplay').innerText.replace(/,/g, '')) || 0;
            const origTotal = parseFloat(document.getElementById('bdOriginalTotal').value) || 0; 
            const isEwt = document.getElementById('ewtCheck').checked; const ewtVal = isEwt ? (parseFloat(document.getElementById('bdEwtInput').value) || 0) : 0; const dpVal = parseFloat(document.getElementById('bdDPInput').value) || 0;
            if (isEwt && ewtVal > origTotal) { alert("EWT cannot exceed Gross!"); return; }
            if (status === 'DownPayment') { if (dpVal > origTotal) { alert("Down Payment cannot exceed Total!"); return; } } 
            if (Math.abs(sum - target) > 0.01) { alert("Breakdown must match the Target Amount exactly!"); return; } 
            
            const idx = document.getElementById('bdRowIndex').value; const row = document.getElementById('salesBody').rows[idx]; 
            const recSel = document.getElementById('bdReceiver'); const recId = (status !== 'DownPayment' && status !== 'Advanced' && status !== 'Cancelled' && status !== 'BalancePayment') ? recSel.value : 0; const recName = recId > 0 ? recSel.options[recSel.selectedIndex].text : ''; 
            
            row.querySelector('.h-status').value = status; row.querySelector('.h-net').value = target; row.querySelector('.h-ewt').value = ewtVal; 
            row.querySelector('.h-rec').value = recId; row.querySelector('.h-rec-name').value = recName; 
            
            const setVal = (cls, val) => { const el = row.querySelector(cls); if(el) el.value = val; };
            setVal('.h-prev-cr', document.getElementById('bdPrevCR').value);
            setVal('.h-reason', document.getElementById('bdAdjReason').value);
            
            setVal('.h-ci', document.getElementById('bdCashItem').value); setVal('.h-cl', document.getElementById('bdCashLabor').value); setVal('.h-cm', document.getElementById('bdCashMat').value); 
            setVal('.h-bank-name', document.getElementById('bdBankName').value);
            setVal('.h-bi', document.getElementById('bdBankItem').value); setVal('.h-bl', document.getElementById('bdBankLabor').value); setVal('.h-bm', document.getElementById('bdBankMat').value); 
            setVal('.h-chi', document.getElementById('bdChequeItem').value); setVal('.h-chl', document.getElementById('bdChequeLabor').value); setVal('.h-chm', document.getElementById('bdChequeMat').value); setVal('.h-ch-bank', document.getElementById('bdChequeBank').value);

            closeBreakdownModal(); updateSummary(); 
        }

        function updateSummary() {
            if(document.getElementById('reportDate').value) document.getElementById('sumDate').innerText = new Date(document.getElementById('reportDate').value).toDateString();
            
            const isNoSales = document.getElementById('noSalesCheck') && document.getElementById('noSalesCheck').checked;
            
            let cashSales = 0; let bankSales = 0; let chequeSales = 0;
            let agentTotals = {}; let grandItem=0; let grandLabor=0; let grandMat=0;
            
            let tableHtml = '<table class="w-full border-collapse text-xs border border-black mb-1"><thead class="bg-gray-200 border-b-2 border-black font-bold"><tr><th class="border-r border-black px-2 py-1 text-left w-[6%]">SI #</th><th class="border-r border-black px-2 py-1 text-left w-[6%]">CR/OR</th><th class="border-r border-black px-2 py-1 text-left w-[14%]">CLIENT NAME</th><th class="border-r border-black px-2 py-1 text-left w-[14%]">ITEM NAME</th><th class="border-r border-black px-2 py-1 text-left w-[22%]">PAYMENT BREAKDOWN</th><th class="border-r border-black px-2 py-1 text-right w-[23%]">TOTAL</th><th class="px-2 py-1 text-left w-[15%]">AGENT</th></tr></thead><tbody>';
            
            let hasRows = false; let allValid = true;

            const rows = document.querySelectorAll('#salesBody tr');
            
            if(!isNoSales) {
                rows.forEach(row => {
                    const getVal = (cls) => { const el = row.querySelector(cls); return el ? el.value : ''; };
                    const getFloat = (cls) => { return parseFloat(getVal(cls)) || 0; };

                    const si = getVal('.grid-si'); const cr = getVal('.grid-cr'); const client = getVal('.grid-client'); const item = getVal('.grid-item');
                    const totalVal = parseFloat(row.querySelector('.grid-amount').value.replace(/,/g, '')) || 0; const agent = getVal('.grid-agent').toUpperCase().trim(); const btnDetail = row.querySelector('.btn-detail');
                    
                    const ci = getFloat('.h-ci'); const cl = getFloat('.h-cl'); const cm = getFloat('.h-cm');
                    const bName = getVal('.h-bank-name');
                    const bi = getFloat('.h-bi'); const bl = getFloat('.h-bl'); const bm = getFloat('.h-bm');
                    const chi = getFloat('.h-chi'); const chl = getFloat('.h-chl'); const chm = getFloat('.h-chm'); const chBank = getVal('.h-ch-bank');

                    const status = getVal('.h-status') || 'Standard'; const netAmount = getFloat('.h-net') || totalVal; 
                    const rec = parseInt(getVal('.h-rec')) || 0; const recName = getVal('.h-rec-name');
                    const ewt = getFloat('.h-ewt');
                    const prevCR = getVal('.h-prev-cr'); const reason = getVal('.h-reason');

                    const breakdownSum = ci+cl+cm+bi+bl+bm+chi+chl+chm; 
                    const targetCheck = (status === 'Standard' || status === 'DownPayment' || status === 'BalancePayment' ? netAmount : 0);
                    
                    const isActiveRow = (client.trim() !== '' || item.trim() !== '' || si.trim() !== '' || cr.trim() !== '' || totalVal > 0 || status === 'Cancelled' || status === 'Advanced');

                    if (isActiveRow) {
                        if (Math.abs(breakdownSum - targetCheck) > 0.01) { 
                            btnDetail.classList.remove('bg-green-100', 'text-green-700', 'border-green-300'); 
                            btnDetail.classList.add('bg-red-100', 'text-red-700', 'border-red-300'); 
                            btnDetail.innerText = "Action Req"; 
                            allValid = false; 
                        } else { 
                            btnDetail.classList.remove('bg-red-100', 'text-red-700', 'border-red-300'); 
                            btnDetail.classList.add('bg-green-100', 'text-green-700', 'border-green-300'); 
                            btnDetail.innerText = (rec > 0 ? "Cross-Branch" : (status === 'Standard' ? "Done" : (status === 'DownPayment' ? 'DP' : (status === 'BalancePayment' ? 'FULL' : status)))); 
                        }
                    } else {
                        btnDetail.className = "btn-detail text-[10px] border px-2 py-1 rounded transition-colors text-gray-500";
                        btnDetail.innerText = "Details";
                    }

                    const rowCash = ci+cl+cm; 
                    const rowBank = bi+bl+bm;
                    const rowCheque = chi+chl+chm;

                    let effectiveCash = rowCash;

                    if (rec == 0) cashSales += effectiveCash;
                    bankSales += rowBank; 
                    chequeSales += rowCheque;

                    grandItem += (ci+bi+chi); grandLabor += (cl+bl+chl); grandMat += (cm+bm+chm);
                    if(agent) { if(!agentTotals[agent]) agentTotals[agent] = 0; agentTotals[agent] += (effectiveCash + rowBank + rowCheque); }

                    if (isActiveRow) {
                        hasRows = true; let displayTotal = effectiveCash + rowBank + rowCheque; 
                        let paymentDetails = [];
                        let totalCell = `<span class="font-mono font-black text-base">${displayTotal.toLocaleString('en-US',{minimumFractionDigits:2})}</span>`;
                        
                        if (status === 'Cancelled') { paymentDetails.push('<span class="font-bold italic">CANCELLED</span>'); } 
                        else if (status === 'Advanced') { paymentDetails.push('<span class="font-bold italic">ADVANCED SI (0.00)</span>'); } 
                        else { 
                            if(rec > 0) { paymentDetails.push(`<span class="font-bold">CASH PAYMENT AT ${recName.toUpperCase()}</span>`); } 
                            else { 
                                let cParts = [];
                                if(ci>0) cParts.push(`Item: ${ci.toLocaleString()}`); 
                                if(cl>0) cParts.push(`Labor: ${cl.toLocaleString()}`); 
                                if(cm>0) cParts.push(`H/W: ${cm.toLocaleString()}`); 
                                if(cParts.length > 0) paymentDetails.push(`<span class="font-bold">CASH:</span> ` + cParts.join(', '));
                            } 
                            
                            let bParts = [];
                            if(bi>0) bParts.push(`Item: ${bi.toLocaleString()}`); 
                            if(bl>0) bParts.push(`Labor: ${bl.toLocaleString()}`); 
                            if(bm>0) bParts.push(`H/W: ${bm.toLocaleString()}`); 
                            if(bParts.length > 0) {
                                let bankLabel = bName ? bName : 'BANK/GCASH';
                                paymentDetails.push(`<span class="font-bold">${bankLabel}:</span> ` + bParts.join(', '));
                            }

                            if(rowCheque > 0) {
                                paymentDetails.push(`<span class="font-bold">CHEQUE (${chBank}):</span> ${rowCheque.toLocaleString()}`);
                            }

                            let notes = [];
                            if (ewt > 0) notes.push(`EWT: -${ewt.toLocaleString()}`);
                            
                            if (status === 'DownPayment') {
                                if (prevCR && reason.toLowerCase().includes('rem bal')) {
                                    let remBalNum = parseFloat(reason.replace(/[^0-9.]/g, '')) || 0;
                                    notes.push(`Bal: ${remBalNum.toLocaleString('en-US',{minimumFractionDigits:2})}`);
                                } else {
                                    let bal = totalVal - displayTotal - ewt; 
                                    notes.push(`Bal: ${bal.toLocaleString('en-US',{minimumFractionDigits:2})}`);
                                }
                            } 
                            else if (status === 'BalancePayment') {
                                if(prevCR) notes.push(`Ref CR: ${prevCR}`);
                                if(reason && !reason.toLowerCase().includes('rem bal')) notes.push(`${reason}`);
                            }
                            else if (ewt > 0) { 
                                notes.push(`(Gross: ${totalVal.toLocaleString()})`); 
                            }

                            if(notes.length > 0) {
                                totalCell = `<div class="flex flex-col items-end"><span class="font-mono font-black text-base">${displayTotal.toLocaleString('en-US',{minimumFractionDigits:2})}</span><span class="text-xs font-bold whitespace-nowrap text-right mt-0.5" style="line-height:1.2">${notes.join('<br>')}</span></div>`;
                            }
                        }

                        tableHtml += `<tr>
                            <td class="border-r border-black px-2 py-1 border-t border-black align-top font-medium">${si}</td>
                            <td class="border-r border-black px-2 py-1 border-t border-black align-top font-medium">${cr}</td>
                            <td class="border-r border-black px-2 py-1 border-t border-black align-top leading-tight font-bold break-words">${client}</td>
                            <td class="border-r border-black px-2 py-1 border-t border-black align-top leading-tight break-words">${item}</td>
                            <td class="border-r border-black px-2 py-1 border-t border-black align-top font-mono text-[13px] font-bold leading-relaxed">
                                ${paymentDetails.length ? paymentDetails.join('<br>') : '-'}
                            </td>
                            <td class="border-r border-black px-2 py-1 border-t border-black align-top text-right">${totalCell}</td>
                            <td class="px-2 py-1 border-t border-black align-top font-bold text-[10px] uppercase">${agent}</td>
                        </tr>`;
                    }
                });
            }
            
            tableHtml += '</tbody></table>'; 
            
            if (isNoSales) {
                document.getElementById('sumSalesTable').innerHTML = '<div class="text-center py-6 text-3xl font-black text-gray-500 border-4 border-double border-gray-400 tracking-widest my-4 uppercase bg-gray-100">NO SALES TODAY</div>';
                allValid = true; 
            } else {
                document.getElementById('sumSalesTable').innerHTML = hasRows ? tableHtml : '<div class="italic text-gray-400">No transactions.</div>';
            }
            
            document.getElementById('bdSumItem').innerText = grandItem.toLocaleString('en-US',{minimumFractionDigits:2}); document.getElementById('bdSumLabor').innerText = grandLabor.toLocaleString('en-US',{minimumFractionDigits:2}); document.getElementById('bdSumMat').innerText = grandMat.toLocaleString('en-US',{minimumFractionDigits:2}); document.getElementById('bdSumOverall').innerText = (cashSales + bankSales + chequeSales).toLocaleString('en-US',{minimumFractionDigits:2});
            
            document.getElementById('sumCash').innerText = cashSales.toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('monitorCash').innerText = (cashSales + incomingTotal).toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('hiddenCashSales').value = cashSales;

            document.getElementById('sumBank').innerText = bankSales.toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('monitorBank').innerText = bankSales.toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('hiddenBankSales').value = bankSales;

            document.getElementById('sumCheque').innerText = chequeSales.toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('monitorCheque').innerText = chequeSales.toLocaleString('en-US',{minimumFractionDigits:2});

            document.getElementById('sumTotalSales').innerText = (cashSales+bankSales+chequeSales).toLocaleString('en-US',{minimumFractionDigits:2});
            
            let agentHtml = ""; for (const [name, total] of Object.entries(agentTotals)) agentHtml += `<div class="flex justify-between text-[11px]"><span>${name}</span> <span>${total.toLocaleString('en-US',{minimumFractionDigits:2})}</span></div>`; document.getElementById('sumAgents').innerHTML = agentHtml;

            // ===============================================
            // EXPENSE SEPARATION LOGIC (PC vs CS vs HO)
            // ===============================================
            let pcExp = 0; let csExp = 0; let hoExp = 0; 
            let hwHtml = ""; let techHtml = ""; let expHtml = "";
            
            document.querySelectorAll('.tech-name').forEach((n,i) => { 
                let type = document.querySelectorAll('.tech-type')[i].value;
                let v = parseFloat(document.querySelectorAll('.tech-amount')[i].value) || 0; 
                let src = document.querySelectorAll('.tech-source')[i].value; 
                let rem = document.querySelectorAll('.tech-remarks')[i].value; 
                
                if(src === 'Petty Cash') pcExp += v; 
                else if (src === 'Cash Sales') csExp += v;
                else hoExp += v; 
                
                if(v > 0) {
                    let badge = type === 'Tech Commission' ? 'Tech' : 'Agent';
                    let label = `[${badge}] ${n.value} <span class="font-bold ${src==='Cash Sales'?'text-blue-700':(src==='Petty Cash'?'text-orange-700':'text-gray-500')}">(${src==='Head Office (GCash)'?'HO':(src==='Cash Sales'?'CS':'PC')})</span>`;
                    if(rem) label += ` <span class="italic text-gray-500">(${rem})</span>`;
                    techHtml += `<div class="flex justify-between text-[10px]"><span>${label}</span> <span>${v.toLocaleString('en-US',{minimumFractionDigits:2})}</span></div>`; 
                }
            });

            document.querySelectorAll('.exp-cat').forEach((c,i) => { 
                let v = parseFloat(document.querySelectorAll('.expense-amount')[i].value) || 0; 
                let d = document.querySelectorAll('.exp-desc')[i].value; 
                let src = document.querySelectorAll('.exp-source')[i].value; 
                
                if(src === 'Petty Cash') pcExp += v; 
                else if (src === 'Cash Sales') csExp += v;
                else hoExp += v; 

                if(v > 0) {
                    let label = `${c.value} ${d?`(${d})`:''} <span class="font-bold ${src==='Cash Sales'?'text-blue-700':(src==='Petty Cash'?'text-orange-700':'text-gray-500')}">(${src==='Head Office (GCash)'?'HO':(src==='Cash Sales'?'CS':'PC')})</span>`;
                    expHtml += `<div class="flex justify-between text-[10px]"><span>${label}</span> <span>${v.toLocaleString('en-US',{minimumFractionDigits:2})}</span></div>`;
                } 
            });
            
            document.querySelectorAll('.hw-desc').forEach((d,i) => { 
                let v = parseFloat(document.querySelectorAll('.hw-amount')[i].value) || 0; 
                let src = document.querySelectorAll('.hw-source')[i].value;
                
                if(src === 'Petty Cash') pcExp += v; 
                else if (src === 'Cash Sales') csExp += v;
                else hoExp += v; 

                if(v > 0) {
                    let label = `${d.value} <span class="font-bold ${src==='Cash Sales'?'text-blue-700':(src==='Petty Cash'?'text-orange-700':'text-gray-500')}">(${src==='Head Office (GCash)'?'HO':(src==='Cash Sales'?'CS':'PC')})</span>`;
                    hwHtml += `<div class="flex justify-between text-[10px]"><span>${label}</span> <span>${v.toLocaleString('en-US',{minimumFractionDigits:2})}</span></div>`; 
                }
            });

            document.getElementById('sumTechs').innerHTML = techHtml; 
            document.getElementById('sumExpenses').innerHTML = expHtml; 
            document.getElementById('sumHwCosts').innerHTML = hwHtml ? `<div><strong>Hardware Expenses:</strong></div>` + hwHtml : '';
            
            // Apply calculations to UI boxes
            document.getElementById('calcPCExp').innerText = '- ' + pcExp.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumPCExp').innerText = pcExp.toLocaleString('en-US',{minimumFractionDigits:2});
            
            // HO Calculations UI
            document.getElementById('calcHOExp').innerText = hoExp.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumPrintHOExp').innerText = hoExp.toLocaleString('en-US',{minimumFractionDigits:2});

            const totalCashOnHand = cashSales + incomingTotal;
            document.getElementById('calcTotalCS').innerText = totalCashOnHand.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumPrintCS').innerText = totalCashOnHand.toLocaleString('en-US',{minimumFractionDigits:2});
            
            document.getElementById('calcCSExp').innerText = '- ' + csExp.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumPrintCSExp').innerText = csExp.toLocaleString('en-US',{minimumFractionDigits:2});

            // STRICT VALIDATION FOR CASH SALES OVERSPENDING
            if (csExp > totalCashOnHand) {
                document.getElementById('csExpError').classList.remove('hidden');
                allValid = false;
            } else {
                document.getElementById('csExpError').classList.add('hidden');
            }

            let replenish = parseFloat(document.getElementById('replenishAmt').value) || 0; 
            if(replenish > totalCashOnHand) document.getElementById('replenishError').classList.remove('hidden'); 
            else document.getElementById('replenishError').classList.add('hidden');

            document.getElementById('calcCSRep').innerText = '- ' + replenish.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumPrintCSRep').innerText = replenish.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumReplenish').innerText = replenish.toLocaleString('en-US',{minimumFractionDigits:2});

            let ending = openingPC - pcExp + replenish; 
            let net = totalCashOnHand - csExp - replenish;

            <?php if ($report_id && ($view_mode || $is_admin_view)): ?>
                ending = <?= floatval($data['petty_cash_balance'] ?? 0) ?>;
            <?php endif; ?>
            
            document.getElementById('sumEndingPC').innerText = '₱ ' + ending.toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('calcEndingPC').innerText = '₱ ' + ending.toLocaleString('en-US',{minimumFractionDigits:2}); 
            document.getElementById('finalPCInput').value = ending; 

            document.getElementById('calcNetRemit').innerText = '₱ ' + net.toLocaleString('en-US',{minimumFractionDigits:2});
            document.getElementById('sumNetRemit').innerText = '₱ ' + net.toLocaleString('en-US',{minimumFractionDigits:2});
            
            if(!isViewMode && !<?= $is_admin_view ? 'true' : 'false' ?>) { 
                const btn = document.getElementById('submitBtn'); 
                const valMsg = document.getElementById('validationMsg'); 
                if(!allValid && !isNoSales) { 
                    btn.disabled = true; valMsg.classList.remove('hidden'); 
                } else { 
                    btn.disabled = false; valMsg.classList.add('hidden'); 
                } 
            }

            document.getElementById('sumWalk').innerText = document.getElementById('inqWalk').value; 
            document.getElementById('sumPhone').innerText = document.getElementById('inqPhone').value; 
            document.getElementById('sumFb').innerText = document.getElementById('inqFb').value; 
            document.getElementById('sumViber').innerText = document.getElementById('inqViber').value; 
            document.getElementById('sumPending').innerText = document.getElementById('pendingNotes').value || "-"; 
            document.getElementById('sumConcerns').innerText = document.getElementById('branchConcerns').value || "-"; 
            
            let rHtml = ""; 
            document.querySelectorAll('.rep-model').forEach((m,i) => { if(m.value) rHtml += `<div>${m.value} - ${document.querySelectorAll('.rep-issue')[i].value}</div>`; }); 
            document.getElementById('sumRepairs').innerHTML = rHtml || "-";
        }
        
        function generateMessengerSummary() {
            const dateObj = new Date(document.getElementById('reportDate').value);
            const options = { month: 'long', day: 'numeric', year: 'numeric' };
            const formattedDate = dateObj.toLocaleDateString('en-US', options);
            const isNoSales = document.getElementById('noSalesCheck') && document.getElementById('noSalesCheck').checked;
            
            let totalSales = 0;
            let totalItemSales = 0;
            let totalLaborSales = 0;
            let totalHwSales = 0;
            let cCash = 0, cCheque = 0;
            let bankMap = { 'GCash': 0, 'BDO': 0, 'BPI': 0 };
            let agents = new Set();
            
            if(!isNoSales) {
                const rows = document.querySelectorAll('#salesBody tr');
                rows.forEach(row => {
                    const getVal = (cls) => { const el = row.querySelector(cls); return el ? el.value : ''; };
                    const getFloat = (cls) => { return parseFloat(getVal(cls)) || 0; };
                    
                    const totalVal = parseFloat(row.querySelector('.grid-amount').value.replace(/,/g, '')) || 0;
                    const agent = getVal('.grid-agent').toUpperCase().trim();
                    if(agent) agents.add(agent);
                    
                    const status = getVal('.h-status');
                    const breakdownSum = getFloat('.h-ci')+getFloat('.h-cl')+getFloat('.h-cm')+getFloat('.h-bi')+getFloat('.h-bl')+getFloat('.h-bm')+getFloat('.h-chi')+getFloat('.h-chl')+getFloat('.h-chm');
                    
                    let rCash = getFloat('.h-ci')+getFloat('.h-cl')+getFloat('.h-cm');
                    let rBank = getFloat('.h-bi')+getFloat('.h-bl')+getFloat('.h-bm');
                    let rCheque = getFloat('.h-chi')+getFloat('.h-chl')+getFloat('.h-chm');
                    const bName = getVal('.h-bank-name').toUpperCase();
                    
                    let rItem = getFloat('.h-ci') + getFloat('.h-bi') + getFloat('.h-chi');
                    let rLabor = getFloat('.h-cl') + getFloat('.h-bl') + getFloat('.h-chl');
                    let rHw = getFloat('.h-cm') + getFloat('.h-bm') + getFloat('.h-chm');

                    if(breakdownSum === 0 && totalVal > 0 && (status === 'Standard' || status === 'DownPayment')) {
                        rCash = totalVal;
                        rItem = totalVal;
                    }
                    
                    cCash += rCash;
                    cCheque += rCheque;
                    if(rBank > 0) {
                        if(bName.includes('GCASH')) bankMap['GCash'] += rBank;
                        else if(bName.includes('BDO')) bankMap['BDO'] += rBank;
                        else if(bName.includes('BPI')) bankMap['BPI'] += rBank;
                        else bankMap[bName || 'OTHER BANK'] = (bankMap[bName || 'OTHER BANK'] || 0) + rBank;
                    }
                    totalSales += (rCash + rBank + rCheque);
                    totalItemSales += rItem;
                    totalLaborSales += rLabor;
                    totalHwSales += rHw;
                });
            }
            
            const cumSales = mtdSalesExclToday + totalSales;
            const cumItemSales = mtdItemSalesExclToday + totalItemSales;
            const forecast = <?= $active_pipeline_total ?>;
            const formatAmt = (amt) => amt > 0 ? amt.toLocaleString('en-US', {maximumFractionDigits: 2}) : '—';
            
            let expMap = {
                'Cleaning Use': 0, 'Refund': 0, 'Water': 0, 'Meralco Bill': 0, 
                'Office RENT': 0, 'Office USE': 0, 'Hardware': 0, 'Transpo': 0, 
                'Lalamove': 0, 'Tech Commission': 0, 'Sales Commission': 0
            };
            let otherExps = [];
            
            let csExpSum = 0; let pcExpSum = 0; let hoExpSum = 0;

            const mapExpense = (desc, cat, amt, src) => {
                if(amt <= 0) return;
                let sTag = (src === 'Petty Cash') ? '(PC)' : (src === 'Cash Sales' ? '(CS)' : '(HO)');
                if (src === 'Petty Cash') pcExpSum += amt;
                if (src === 'Cash Sales') csExpSum += amt;
                if (src === 'Head Office') hoExpSum += amt;

                if(desc.includes('CLEANING')) expMap['Cleaning Use'] += amt;
                else if(desc.includes('REFUND')) expMap['Refund'] += amt;
                else if(desc.includes('WATER')) expMap['Water'] += amt;
                else if(desc.includes('MERALCO')) expMap['Meralco Bill'] += amt;
                else if(desc.includes('RENT')) expMap['Office RENT'] += amt;
                else if(desc.includes('OFFICE USE')) expMap['Office USE'] += amt;
                else if(desc.includes('LALAMOVE')) expMap['Lalamove'] += amt;
                else if(cat === 'Transpo') expMap['Transpo'] += amt;
                else otherExps.push(`•  ${desc || cat} ${sTag}: ${formatAmt(amt)}`);
            };

            document.querySelectorAll('.tech-amount').forEach((el, i) => {
                let type = document.querySelectorAll('.tech-type')[i].value;
                let src = document.querySelectorAll('.tech-source')[i].value;
                let amt = parseFloat(el.value) || 0;
                
                if (src === 'Petty Cash') pcExpSum += amt;
                if (src === 'Cash Sales') csExpSum += amt;
                if (src === 'Head Office') hoExpSum += amt;
                
                if (type === 'Sales Agent Commission') {
                    expMap['Sales Commission'] += amt;
                } else {
                    expMap['Tech Commission'] += amt;
                }
            });

            document.querySelectorAll('.hw-amount').forEach((el, i) => {
                let src = document.querySelectorAll('.hw-source')[i].value;
                let amt = parseFloat(el.value) || 0;
                if (src === 'Petty Cash') pcExpSum += amt;
                if (src === 'Cash Sales') csExpSum += amt;
                if (src === 'Head Office') hoExpSum += amt;
                expMap['Hardware'] += amt;
            });

            document.querySelectorAll('.exp-cat').forEach((el, i) => {
                let cat = el.value;
                let desc = document.querySelectorAll('.exp-desc')[i].value.toUpperCase();
                let src = document.querySelectorAll('.exp-source')[i].value;
                let amt = parseFloat(document.querySelectorAll('.expense-amount')[i].value) || 0;
                mapExpense(desc, cat, amt, src);
            });
            
            let pCash = parseFloat(document.getElementById('finalPCInput').value) || 0;
            let replenish = parseFloat(document.getElementById('replenishAmt').value) || 0;
            let netRemit = (cCash + incomingTotal) - csExpSum - replenish;
            
            let w = parseInt(document.getElementById('inqWalk').value) || 0;
            let p = parseInt(document.getElementById('inqPhone').value) || 0;
            let f = parseInt(document.getElementById('inqFb').value) || 0;
            let v = parseInt(document.getElementById('inqViber').value) || 0;
            let tInq = w + p + f + v;
            
            let pendingStr = document.getElementById('pendingNotes').value.trim() || '—';
            
            let repairsStr = "";
            document.querySelectorAll('.rep-model').forEach((el, i) => {
                let model = el.value.trim();
                let issue = document.querySelectorAll('.rep-issue')[i].value.trim();
                if(model) {
                    repairsStr += `Model : ${model}\nS/N :\nISSUE : ${issue}\nDate delivered to H.O. :\n\n`;
                }
            });
            if(!repairsStr) repairsStr = "Model :\nS/N :\nISSUE : \nDate delivered to H.O. :";
            
            let agentsStr = Array.from(agents).join(' | ') || 'SALES AGENT NAME';
            if(isNoSales) agentsStr = "NO SALES TODAY";
            
            let extraBanksStr = "";
            for(let k in bankMap) {
                if(k !== 'GCash' && k !== 'BDO' && k !== 'BPI' && bankMap[k] > 0) {
                    extraBanksStr += `•  ${k}: ${formatAmt(bankMap[k])}\n`;
                }
            }
            
            let expStr = `•  Cleaning Use: ${formatAmt(expMap['Cleaning Use'])}
•  Refund: ${formatAmt(expMap['Refund'])}
•  Water: ${formatAmt(expMap['Water'])}
•  Meralco Bill: ${formatAmt(expMap['Meralco Bill'])}
•  Office RENT: ${formatAmt(expMap['Office RENT'])}
•  Office USE: ${formatAmt(expMap['Office USE'])}
•  Hardware: ${formatAmt(expMap['Hardware'])}
•  Transpo: ${formatAmt(expMap['Transpo'])}
•  Lalamove: ${formatAmt(expMap['Lalamove'])}
•  Tech Commission: ${formatAmt(expMap['Tech Commission'])}
•  Sales Commission: ${formatAmt(expMap['Sales Commission'])}`;
            
            if(otherExps.length > 0) expStr += '\n' + otherExps.join('\n');

            let salesHeadline = isNoSales ? 
`ITEM ONLY SALES: 0
CUMULATIVE ITEM SALES: ${formatAmt(mtdItemSalesExclToday)}
LABOR SALES: 0
HARDWARE SALES: 0

Overall Sales Today: 0 (NO SALES TODAY)` 
            : 
`ITEM ONLY SALES: ${formatAmt(totalItemSales)}
CUMULATIVE ITEM SALES: ${formatAmt(cumItemSales)}
LABOR SALES: ${formatAmt(totalLaborSales)}
HARDWARE SALES: ${formatAmt(totalHwSales)}

Overall Sales Today: ${formatAmt(totalSales)}`;

            let summary = `DAILY SALES REPORT ${formattedDate} 
Branch: ${storeName.toUpperCase()}
━━━━━━━━━━━━━━━━━━━━━ 
[ ${agentsStr} ] 
━━━━━━━━━━━━━━━━━━━━━ 
${salesHeadline} 
Cumulative Overall Sales: ${formatAmt(cumSales)} 
Overall Sales Forecast: [ ${formatAmt(forecast)} ]

Payment Breakdown:
•  Cash: ${formatAmt(cCash)}
•  GCash: ${formatAmt(bankMap['GCash'])}
•  BDO: ${formatAmt(bankMap['BDO'])}
•  BPI: ${formatAmt(bankMap['BPI'])}
${extraBanksStr}•  Cheque: ${formatAmt(cCheque)}
					
━━━━━━━━━━━━━━━━━━━━━━ 
FUND MANAGEMENT
━━━━━━━━━━━━━━━━━━━━━━ 
[ PETTY CASH ]
Opening PC: ${formatAmt(openingPC)}
• Less PC Exp: ${formatAmt(pcExpSum)}
• Replenish: ${formatAmt(replenish)}  
Ending PC: ${formatAmt(pCash)}

[ CASH REMITTANCE ]
Total Cash on Hand: ${formatAmt(cCash + incomingTotal)}
• Less CS Exp: ${formatAmt(csExpSum)}
• Replenish to PC: ${formatAmt(replenish)}
NET REMITTANCE: ${formatAmt(netRemit)}

[ HEAD OFFICE (GCash) ]
Total HO Expenses: ${formatAmt(hoExpSum)}

Expenses List:
${expStr}

━━━━━━━━━━━━━━━━━━━━━━ 
INQUIRIES SUMMARY
━━━━━━━━━━━━━━━━━━━━━━ 
Total Inquiries: ${tInq}

•  Walk-In: ${w}
•  Phone: ${p}
•  Marketplace / FB Page: ${f}
•  Viber: ${v}
━━━━━━━━━━━━━━━━━━━━━━ 
PENDING ITEMS
(Paid but not yet delivered)
${pendingStr}
━━━━━━━━━━━━━━━━━━━━━━ 
PENDING REPAIR
${repairsStr}`;

            navigator.clipboard.writeText(summary).then(() => {
                alert("Summary copied to clipboard!");
            }).catch(err => {
                alert("Failed to copy text: " + err);
            });
        }
    </script>
</body>
</html>