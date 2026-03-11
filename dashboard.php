<?php
session_start();
require 'includes/db.php';

// 1. AUTH CHECK
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }
if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') { header("Location: global_reports.php"); exit; }

$store_id = $_SESSION['user_id'];
$store_name = $_SESSION['store_name'] ?? 'Store Dashboard';

// AUTO-CREATE TABLES
$pdo->exec("CREATE TABLE IF NOT EXISTS store_settings (store_id INT PRIMARY KEY, initial_petty_cash DECIMAL(10,2) NOT NULL DEFAULT 0.00, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS company_announcements (id INT AUTO_INCREMENT PRIMARY KEY, message TEXT NOT NULL, is_active TINYINT(1) DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS company_events (id INT AUTO_INCREMENT PRIMARY KEY, event_date DATE NOT NULL, event_title VARCHAR(255) NOT NULL, event_type ENUM('Holiday', 'Birthday', 'Event') DEFAULT 'Event', created_by INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sales_forecasts (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, client_name VARCHAR(150) NOT NULL, sales_agent VARCHAR(100), project_description TEXT, client_email VARCHAR(150), amount DECIMAL(15,2) DEFAULT 0.00, status VARCHAR(50) DEFAULT 'NEW INQUIRY', last_follow_up DATE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS audit_discrepancies (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, report_id INT NOT NULL, report_date DATE NOT NULL, row_type VARCHAR(50) NOT NULL, reference_text VARCHAR(255) NOT NULL, auditor_notes TEXT NOT NULL, store_reply TEXT, status ENUM('open', 'resolved') DEFAULT 'open', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");

// HANDLE DASHBOARD SUBMISSIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'set_initial_cash') {
        $amt = floatval($_POST['initial_cash_amount']);
        $pdo->prepare("INSERT INTO store_settings (store_id, initial_petty_cash) VALUES (?, ?)")->execute([$store_id, $amt]);
        header("Location: dashboard.php"); exit;
    }
    // RESOLVE AUDIT DISCREPANCY
    if ($_POST['action'] === 'resolve_discrepancy') {
        $stmt = $pdo->prepare("UPDATE audit_discrepancies SET store_reply = ?, status = 'resolved' WHERE id = ? AND store_id = ?");
        $stmt->execute([trim($_POST['store_reply']), $_POST['discrepancy_id'], $store_id]);
        header("Location: dashboard.php"); exit;
    }
    
    // FORECAST STUFF
    if ($_POST['action'] === 'add_forecast') {
        $stmt = $pdo->prepare("INSERT INTO sales_forecasts (store_id, client_name, sales_agent, project_description, client_email, amount, status, last_follow_up) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$store_id, $_POST['client_name'], $_POST['sales_agent'], $_POST['project_description'], $_POST['client_email'], $_POST['amount'], $_POST['status'], $_POST['last_follow_up']]);
        header("Location: dashboard.php#pipeline"); exit;
    }
    if ($_POST['action'] === 'update_forecast') {
        $stmt = $pdo->prepare("UPDATE sales_forecasts SET client_name=?, sales_agent=?, project_description=?, client_email=?, amount=?, status=?, last_follow_up=? WHERE id=? AND store_id=?");
        $stmt->execute([$_POST['client_name'], $_POST['sales_agent'], $_POST['project_description'], $_POST['client_email'], $_POST['amount'], $_POST['status'], $_POST['last_follow_up'], $_POST['forecast_id'], $store_id]);
        header("Location: dashboard.php#pipeline"); exit;
    }
    if ($_POST['action'] === 'delete_forecast') {
        $pdo->prepare("DELETE FROM sales_forecasts WHERE id=? AND store_id=?")->execute([$_POST['forecast_id'], $store_id]);
        header("Location: dashboard.php#pipeline"); exit;
    }
}

// FETCH OPEN AUDIT DISCREPANCIES
$stmt_audit = $pdo->prepare("SELECT * FROM audit_discrepancies WHERE store_id = ? AND status = 'open' ORDER BY created_at DESC");
$stmt_audit->execute([$store_id]);
$open_discrepancies = $stmt_audit->fetchAll(PDO::FETCH_ASSOC);

// FETCH ANNOUNCEMENTS
$announcements = $pdo->query("SELECT * FROM company_announcements WHERE is_active = 1 ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$show_announcement_modal = false;
if (!empty($announcements) && !isset($_SESSION['announcement_seen'])) { $show_announcement_modal = true; $_SESSION['announcement_seen'] = true; }

// INITIAL CASH LOGIC
$settings = $pdo->prepare("SELECT initial_petty_cash FROM store_settings WHERE store_id = ?"); $settings->execute([$store_id]); $settings = $settings->fetch(PDO::FETCH_ASSOC);
$needs_initial_cash = !$settings; 

// CALENDAR & TIME LOGIC
date_default_timezone_set('Asia/Manila');
$m = isset($_GET['m']) ? intval($_GET['m']) : date('n'); $y = isset($_GET['y']) ? intval($_GET['y']) : date('Y');
if ($m < 1) { $m = 12; $y--; } if ($m > 12) { $m = 1; $y++; }
$prev_m = $m - 1; $prev_y = $y; $next_m = $m + 1; $next_y = $y;
$first_day_of_month = mktime(0, 0, 0, $m, 1, $y); $days_in_month = date('t', $first_day_of_month); $day_of_week_start = date('w', $first_day_of_month);
$month_name = date('F', $first_day_of_month); $start_date = date('Y-m-d', $first_day_of_month); $end_date = date('Y-m-t', $first_day_of_month);

// FETCH MONTHLY SALES/EXPENSE DATA
$stmt = $pdo->prepare("SELECT r.id, r.report_date, r.total_expenses, r.no_sales, COALESCE((SELECT SUM(cash_item + bank_item + cheque_item) FROM dsr_sales_items WHERE report_id = r.id), 0) as day_item, COALESCE((SELECT SUM(cash_labor + bank_labor + cheque_labor) FROM dsr_sales_items WHERE report_id = r.id), 0) as day_labor, COALESCE((SELECT SUM(cash_material + bank_material + cheque_material) FROM dsr_sales_items WHERE report_id = r.id), 0) as day_hw FROM dsr_reports r WHERE r.store_id = ? AND r.report_date BETWEEN ? AND ?");
$stmt->execute([$store_id, $start_date, $end_date]);
$reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

$reports_by_date = []; $total_item_month = 0; $total_labor_month = 0; $total_hw_month = 0; $total_overall_month = 0; $total_expenses_month = 0;
foreach ($reports as $r) {
    $day_overall = floatval($r['day_item']) + floatval($r['day_labor']) + floatval($r['day_hw']);
    $reports_by_date[$r['report_date']] = ['id' => $r['id'], 'sales' => $day_overall, 'expenses' => floatval($r['total_expenses']), 'no_sales' => $r['no_sales']];
    $total_item_month += floatval($r['day_item']); $total_labor_month += floatval($r['day_labor']); $total_hw_month += floatval($r['day_hw']); $total_overall_month += $day_overall; $total_expenses_month += floatval($r['total_expenses']);
}

// FETCH GLOBAL COMPANY EVENTS
$stmt_events = $pdo->prepare("SELECT * FROM company_events WHERE event_date BETWEEN ? AND ? ORDER BY event_type ASC"); $stmt_events->execute([$start_date, $end_date]);
$global_events = $stmt_events->fetchAll(PDO::FETCH_ASSOC); $events_by_date = []; foreach($global_events as $ev) { $events_by_date[$ev['event_date']][] = $ev; }

// FETCH SALES FORECAST (PIPELINE)
$stmt_pipeline = $pdo->prepare("SELECT * FROM sales_forecasts WHERE store_id = ? ORDER BY last_follow_up ASC");
$stmt_pipeline->execute([$store_id]);
$pipeline = $stmt_pipeline->fetchAll(PDO::FETCH_ASSOC);
$forecast = 0;
foreach($pipeline as $p) { if($p['status'] !== 'COMPLETED' && $p['status'] !== 'LOST / CANCELLED') { $forecast += floatval($p['amount']); } }

// FETCH AGENT DAILY ITEM SALES
$stmt_agents = $pdo->prepare("
    SELECT r.report_date, UPPER(TRIM(si.sales_agent)) as agent_name, SUM(si.cash_item + si.bank_item + si.cheque_item) as daily_item_sales
    FROM dsr_sales_items si JOIN dsr_reports r ON si.report_id = r.id
    WHERE r.store_id = ? AND r.report_date BETWEEN ? AND ? AND si.status NOT IN ('Cancelled', 'Advanced') AND si.sales_agent IS NOT NULL AND TRIM(si.sales_agent) != ''
    GROUP BY r.report_date, agent_name
");
$stmt_agents->execute([$store_id, $start_date, $end_date]);
$agent_sales_data = $stmt_agents->fetchAll(PDO::FETCH_ASSOC);
$unique_agents = []; $agent_cumulative = []; $agent_daily_breakdown = [];
foreach ($agent_sales_data as $row) {
    $date = $row['report_date']; $agent = $row['agent_name']; $amount = floatval($row['daily_item_sales']);
    if ($amount == 0) continue; 
    if (!in_array($agent, $unique_agents)) { $unique_agents[] = $agent; $agent_cumulative[$agent] = 0; }
    $agent_cumulative[$agent] += $amount;
    if(!isset($agent_daily_breakdown[$date][$agent])) { $agent_daily_breakdown[$date][$agent] = 0; }
    $agent_daily_breakdown[$date][$agent] += $amount;
}
sort($unique_agents);
$today_date = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($store_name) ?> - Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .calendar-grid { display: grid; grid-template-columns: repeat(7, minmax(0, 1fr)); gap: 1px; background-color: #e2e8f0; border: 1px solid #e2e8f0; }
        .calendar-cell { background-color: #ffffff; min-height: 120px; padding: 8px; transition: all 0.2s; display: flex; flex-direction: column; }
        .calendar-cell:hover { background-color: #f1f5f9; cursor: pointer; }
        .calendar-cell.today { background-color: #eff6ff; box-shadow: inset 0 0 0 2px #3b82f6; }
        .calendar-cell.empty { background-color: #f8fafc; cursor: default; }
        .animate-fade-in { animation: fadeIn 0.2s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes marquee { 0% { transform: translateX(100vw); } 100% { transform: translateX(-100%); } }
        .marquee-content { display: inline-block; white-space: nowrap; animation: marquee 30s linear infinite; }
        .marquee-content:hover { animation-play-state: paused; }
    </style>
</head>
<body class="text-slate-800">

    <?php if($show_announcement_modal): ?>
    <div id="announceModal" class="fixed inset-0 bg-slate-900 bg-opacity-80 flex items-center justify-center z-[200] backdrop-blur-sm">
        <div class="bg-white rounded-2xl shadow-2xl p-8 w-[550px] animate-fade-in border-t-4 border-blue-600">
            <div class="flex justify-between items-center mb-6 border-b border-gray-200 pb-3">
                <h3 class="text-2xl font-black text-slate-800 flex items-center gap-2"><i class="fa-solid fa-bullhorn text-blue-600"></i> Company Announcements</h3>
                <button onclick="document.getElementById('announceModal').remove()" class="text-gray-400 hover:text-gray-700 transition"><i class="fa-solid fa-times text-xl"></i></button>
            </div>
            <div class="max-h-[50vh] overflow-y-auto space-y-4 pr-2">
                <?php foreach($announcements as $a): ?>
                <div class="bg-blue-50 p-5 rounded-lg border border-blue-100 shadow-sm">
                    <p class="text-[10px] text-blue-500 font-bold mb-2 uppercase tracking-widest"><i class="fa-regular fa-clock mr-1"></i> <?= date('F d, Y h:i A', strtotime($a['created_at'])) ?></p>
                    <p class="text-sm font-semibold text-slate-800 leading-relaxed"><?= nl2br(htmlspecialchars($a['message'])) ?></p>
                </div>
                <?php endforeach; ?>
            </div>
            <button onclick="document.getElementById('announceModal').remove()" class="w-full mt-6 bg-blue-600 hover:bg-blue-700 text-white py-3 rounded-lg font-bold text-sm shadow-md transition uppercase tracking-widest">Acknowledge</button>
        </div>
    </div>
    <?php endif; ?>

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center relative z-20">
            <div class="flex items-center gap-4">
                <i class="fa-solid fa-store text-xl text-blue-400"></i>
                <h1 class="font-bold text-xl tracking-wide"><?= htmlspecialchars($store_name) ?></h1>
            </div>
            <div class="flex items-center gap-3">
                <button onclick="openRemittanceModal()" class="bg-indigo-600 hover:bg-indigo-500 text-white px-4 py-2 rounded-lg text-sm font-bold transition shadow-sm border border-indigo-500 flex items-center"><i class="fa-solid fa-file-invoice-dollar mr-2"></i> Remittance Report</button>
                <a href="rma_store.php" class="bg-orange-600 hover:bg-orange-500 text-white px-4 py-2 rounded-lg text-sm font-bold transition shadow-sm border border-orange-500 flex items-center"><i class="fa-solid fa-truck-fast mr-2"></i> RMA Tickets</a>
                <a href="daily_report.php" class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded-lg text-sm font-bold transition shadow-sm"><i class="fa-solid fa-pen-to-square mr-2"></i> Today's DSR</a>
                <div class="w-px h-6 bg-slate-700 mx-2"></div>
                <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket"></i> Logout</a>
            </div>
        </div>
        <?php if(!empty($announcements)): ?>
        <div class="bg-blue-700 text-blue-100 overflow-hidden flex items-center px-4 py-1.5 shadow-md relative z-10 border-t border-blue-600">
            <div class="font-black text-[10px] uppercase tracking-widest bg-blue-900 text-white px-3 py-1 rounded mr-4 z-10 flex-shrink-0 flex items-center gap-2 shadow"><i class="fa-solid fa-bullhorn animate-pulse text-yellow-400"></i> Bulletin</div>
            <div class="whitespace-nowrap overflow-hidden relative w-full text-sm font-semibold tracking-wide">
                <div class="marquee-content cursor-default"><?php $ticker_texts = []; foreach($announcements as $a) { $ticker_texts[] = "<span class='text-yellow-300'>•</span> " . htmlspecialchars($a['message']); } echo implode(" &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; ", $ticker_texts); ?></div>
            </div>
        </div>
        <?php endif; ?>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8">
        
        <?php if(!empty($open_discrepancies)): ?>
        <div class="bg-white rounded-xl shadow-md border-2 border-red-500 mb-8 overflow-hidden">
            <div class="bg-red-50 px-5 py-3 border-b border-red-200 flex items-center justify-between">
                <div class="flex items-center">
                    <i class="fa-solid fa-triangle-exclamation text-red-600 text-xl mr-3 animate-pulse"></i>
                    <h2 class="font-black text-red-800 uppercase tracking-wide text-sm">Action Required: Audit Discrepancies</h2>
                </div>
                <span class="bg-red-600 text-white text-[10px] font-bold px-2 py-0.5 rounded"><?= count($open_discrepancies) ?> Open Tickets</span>
            </div>
            <div class="divide-y divide-red-100">
                <?php foreach($open_discrepancies as $disc): ?>
                <div class="p-5 flex flex-col md:flex-row items-start md:items-center justify-between hover:bg-red-50/30 transition gap-4">
                    <div class="flex-1">
                        <div class="flex items-center gap-3 mb-1">
                            <span class="bg-gray-800 text-white text-[10px] font-bold px-2 py-0.5 rounded uppercase tracking-widest"><?= date('M d, Y', strtotime($disc['report_date'])) ?></span>
                            <span class="text-sm font-bold text-slate-800"><?= htmlspecialchars($disc['row_type']) ?></span>
                        </div>
                        <p class="font-mono text-blue-700 font-bold mb-1"><?= htmlspecialchars($disc['reference_text']) ?></p>
                        <div class="bg-red-50 border border-red-200 p-2 rounded text-xs text-red-800">
                            <strong class="uppercase text-[9px] tracking-widest">Auditor Note:</strong> <?= nl2br(htmlspecialchars($disc['auditor_notes'])) ?>
                        </div>
                    </div>
                    <div class="w-full md:w-auto flex flex-col gap-2">
                        <a href="daily_report.php?id=<?= $disc['report_id'] ?>&date=<?= $disc['report_date'] ?>&view=1" class="text-[10px] font-bold text-blue-600 hover:underline text-center"><i class="fa-solid fa-up-right-from-square"></i> Open this Report</a>
                        <button onclick="openResolveModal(<?= $disc['id'] ?>)" class="bg-red-600 hover:bg-red-700 text-white px-5 py-2 rounded-lg text-xs font-bold shadow-sm transition whitespace-nowrap"><i class="fa-solid fa-reply mr-1"></i> Reply & Resolve</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-4">
            <div class="bg-gradient-to-br from-green-50 to-emerald-50 p-4 rounded-xl shadow-sm border border-green-200 flex items-center justify-between">
                <div><p class="text-[10px] text-green-700 font-bold uppercase tracking-widest mb-1">Overall Sales (<?= substr($month_name, 0, 3) ?>)</p><p class="text-xl font-black text-green-900 font-mono">₱<?= number_format($total_overall_month, 2) ?></p></div>
                <div class="bg-white w-10 h-10 rounded-full flex items-center justify-center text-green-500 shadow-sm border border-green-100"><i class="fa-solid fa-coins text-lg"></i></div>
            </div>
            <div class="bg-white p-4 rounded-xl shadow-sm border border-slate-200 flex items-center justify-between">
                <div><p class="text-[10px] text-slate-500 font-bold uppercase tracking-widest mb-1">Total Item Sales</p><p class="text-xl font-black text-slate-700 font-mono">₱<?= number_format($total_item_month, 2) ?></p></div>
                <div class="bg-blue-50 w-10 h-10 rounded-full flex items-center justify-center text-blue-500 border border-blue-100"><i class="fa-solid fa-box text-lg"></i></div>
            </div>
            <div class="bg-white p-4 rounded-xl shadow-sm border border-slate-200 flex items-center justify-between">
                <div><p class="text-[10px] text-slate-500 font-bold uppercase tracking-widest mb-1">Total Labor</p><p class="text-xl font-black text-slate-700 font-mono">₱<?= number_format($total_labor_month, 2) ?></p></div>
                <div class="bg-purple-50 w-10 h-10 rounded-full flex items-center justify-center text-purple-500 border border-purple-100"><i class="fa-solid fa-user-gear text-lg"></i></div>
            </div>
            <div class="bg-white p-4 rounded-xl shadow-sm border border-slate-200 flex items-center justify-between">
                <div><p class="text-[10px] text-slate-500 font-bold uppercase tracking-widest mb-1">Total Hardware</p><p class="text-xl font-black text-slate-700 font-mono">₱<?= number_format($total_hw_month, 2) ?></p></div>
                <div class="bg-teal-50 w-10 h-10 rounded-full flex items-center justify-center text-teal-500 border border-teal-100"><i class="fa-solid fa-microchip text-lg"></i></div>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
            <div class="bg-white p-4 rounded-xl shadow-sm border border-red-200 flex items-center justify-between">
                <div><p class="text-[10px] text-red-500 font-bold uppercase tracking-widest mb-1">Total Cash Expenses (<?= substr($month_name, 0, 3) ?>)</p><p class="text-xl font-black text-red-600 font-mono">₱<?= number_format($total_expenses_month, 2) ?></p></div>
                <div class="bg-red-50 w-10 h-10 rounded-full flex items-center justify-center text-red-500 border border-red-100"><i class="fa-solid fa-receipt text-lg"></i></div>
            </div>
            <div class="bg-gradient-to-br from-blue-50 to-indigo-50 p-4 rounded-xl shadow-sm border border-blue-200 flex items-center justify-between cursor-pointer hover:shadow-md transition" onclick="document.getElementById('pipeline').scrollIntoView({behavior: 'smooth'})">
                <div>
                    <p class="text-[10px] text-indigo-500 font-bold uppercase tracking-widest mb-1">Active Sales Pipeline (Funnel)</p>
                    <p class="text-xl font-black text-indigo-900 font-mono">₱<?= number_format($forecast, 2) ?></p>
                </div>
                <div class="bg-white w-10 h-10 rounded-full flex items-center justify-center text-indigo-500 shadow-sm border border-indigo-100"><i class="fa-solid fa-funnel-dollar text-lg"></i></div>
            </div>
        </div>

        <?php if(!empty($unique_agents)): ?>
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 mb-6 overflow-hidden">
            <div class="bg-slate-50 px-5 py-4 border-b border-slate-200 flex justify-between items-center cursor-pointer hover:bg-slate-100 transition" onclick="document.getElementById('agentBreakdown').classList.toggle('hidden')">
                <h2 class="font-bold text-slate-800 uppercase tracking-wide text-sm flex items-center gap-2">
                    <i class="fa-solid fa-users-viewfinder text-blue-500"></i> Cumulative Item Sales by Agent
                </h2>
                <div class="flex gap-2 items-center flex-wrap justify-end pl-4">
                    <?php foreach($unique_agents as $ag): ?>
                        <div class="text-[10px] font-bold text-gray-600 bg-white border border-gray-200 px-2 py-1 rounded shadow-sm">
                            <span class="uppercase text-blue-700 mr-1"><?= htmlspecialchars($ag) ?>:</span>
                            <span class="font-mono text-gray-800">₱<?= number_format($agent_cumulative[$ag], 2) ?></span>
                        </div>
                    <?php endforeach; ?>
                    <i class="fa-solid fa-chevron-down text-gray-400 ml-2"></i>
                </div>
            </div>
            
            <div id="agentBreakdown" class="hidden border-t border-slate-200 bg-white">
                <div class="overflow-x-auto max-h-[500px]">
                    <table class="w-full text-center text-sm border-collapse">
                        <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold tracking-wider sticky top-0 shadow-sm z-10">
                            <tr>
                                <th class="p-3 border border-slate-200 w-32 bg-slate-100 text-left pl-6">Date</th>
                                <?php foreach($unique_agents as $ag): ?>
                                    <th class="p-3 border border-slate-200 bg-slate-100"><?= htmlspecialchars($ag) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 text-xs">
                            <?php for ($d = 1; $d <= $days_in_month; $d++): 
                                $date_str = sprintf("%04d-%02d-%02d", $y, $m, $d);
                                $is_today = ($date_str === $today_date) ? 'bg-blue-50 font-bold' : 'hover:bg-slate-50';
                                
                                $has_data = false;
                                foreach($unique_agents as $ag) {
                                    if (isset($agent_daily_breakdown[$date_str][$ag]) && $agent_daily_breakdown[$date_str][$ag] > 0) {
                                        $has_data = true; break;
                                    }
                                }
                                if (!$has_data && $date_str !== $today_date && $date_str > date('Y-m-d')) continue; 
                            ?>
                            <tr class="<?= $is_today ?> transition">
                                <td class="p-2 border border-slate-200 font-mono text-gray-600 text-left pl-6">
                                    <?= date('M d, Y', strtotime($date_str)) ?>
                                    <?= ($date_str === $today_date) ? '<span class="ml-2 text-[9px] bg-blue-600 text-white px-1.5 py-0.5 rounded uppercase tracking-wider">Today</span>' : '' ?>
                                </td>
                                <?php foreach($unique_agents as $ag): 
                                    $amt = isset($agent_daily_breakdown[$date_str][$ag]) ? $agent_daily_breakdown[$date_str][$ag] : 0;
                                ?>
                                    <td class="p-2 border border-slate-200 font-mono <?= $amt > 0 ? 'text-green-700 font-bold bg-green-50/30' : 'text-gray-300' ?>">
                                        <?= $amt > 0 ? '₱' . number_format($amt, 2) : '-' ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                            <?php endfor; ?>
                        </tbody>
                        <tfoot class="bg-slate-50 sticky bottom-0 border-t-2 border-slate-300 shadow-sm z-10">
                            <tr>
                                <td class="p-3 border border-slate-200 font-black text-slate-700 text-right uppercase text-xs">Monthly Total:</td>
                                <?php foreach($unique_agents as $ag): ?>
                                    <td class="p-3 border border-slate-200 font-mono font-black text-blue-700 text-sm bg-blue-50/50">₱<?= number_format($agent_cumulative[$ag], 2) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="flex justify-between items-center mb-6 bg-white p-4 rounded-xl shadow-sm border border-slate-200">
            <div class="flex items-center gap-4">
                <a href="?m=<?= $prev_m ?>&y=<?= $prev_y ?>" class="bg-slate-100 hover:bg-slate-200 text-slate-700 px-3 py-2 rounded-lg transition"><i class="fa-solid fa-chevron-left"></i></a>
                <h2 class="text-2xl font-bold text-slate-800 w-48 text-center"><?= $month_name ?> <?= $y ?></h2>
                <a href="?m=<?= $next_m ?>&y=<?= $next_y ?>" class="bg-slate-100 hover:bg-slate-200 text-slate-700 px-3 py-2 rounded-lg transition"><i class="fa-solid fa-chevron-right"></i></a>
            </div>
            <div>
                <a href="?m=<?= date('n') ?>&y=<?= date('Y') ?>" class="text-sm font-bold text-blue-600 hover:underline bg-blue-50 px-4 py-2 rounded-lg"><i class="fa-solid fa-calendar-day mr-1"></i> Jump to Current Month</a>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden mb-12">
            <div class="grid grid-cols-7 gap-[1px] bg-slate-200 border-b border-slate-200 text-center">
                <?php $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']; foreach($days as $day): ?>
                    <div class="bg-slate-100 py-2 text-xs font-bold text-slate-500 uppercase tracking-wider"><?= $day ?></div>
                <?php endforeach; ?>
            </div>

            <div class="calendar-grid">
                <?php
                for ($i = 0; $i < $day_of_week_start; $i++) echo '<div class="calendar-cell empty"></div>';

                for ($day = 1; $day <= $days_in_month; $day++) {
                    $current_date = sprintf("%04d-%02d-%02d", $y, $m, $day);
                    $is_today = ($current_date === $today_date);
                    
                    $has_data = isset($reports_by_date[$current_date]);
                    $sales = $has_data ? $reports_by_date[$current_date]['sales'] : 0;
                    $expenses = $has_data ? $reports_by_date[$current_date]['expenses'] : 0;
                    $is_no_sales = $has_data ? $reports_by_date[$current_date]['no_sales'] : 0;
                    $report_id = $has_data ? $reports_by_date[$current_date]['id'] : null;

                    $target_url = "daily_report.php?date=" . $current_date;
                    if ($has_data) $target_url .= "&id=" . $report_id;

                    $cell_classes = "calendar-cell relative group";
                    if ($is_today) $cell_classes .= " today";

                    echo "<a href='{$target_url}' class='{$cell_classes}'>";
                    echo "<div class='flex justify-between items-start mb-2'>";
                    echo "<span class='text-sm font-bold " . ($is_today ? 'text-blue-700 bg-blue-100 px-2 py-0.5 rounded' : 'text-slate-600') . "'>{$day}</span>";
                    if ($has_data) echo "<i class='fa-solid fa-circle-check text-green-500 text-[10px] mt-1' title='Report Submitted'></i>";
                    echo "</div>";

                    if (isset($events_by_date[$current_date])) {
                        echo "<div class='mb-2 space-y-1'>";
                        foreach($events_by_date[$current_date] as $ev) {
                            if ($ev['event_type'] == 'Holiday') { $color = 'bg-orange-50 text-orange-700 border-orange-200'; $icon = 'fa-umbrella-beach'; } 
                            elseif ($ev['event_type'] == 'Birthday') { $color = 'bg-fuchsia-50 text-fuchsia-700 border-fuchsia-200'; $icon = 'fa-cake-candles'; } 
                            else { $color = 'bg-indigo-50 text-indigo-700 border-indigo-200'; $icon = 'fa-calendar-day'; }
                            echo "<div class='text-[9px] font-bold px-1.5 py-0.5 rounded border flex items-center {$color}'><i class='fa-solid {$icon} w-3 text-center mr-1'></i> <span class='truncate'>" . htmlspecialchars($ev['event_title']) . "</span></div>";
                        }
                        echo "</div>";
                    }

                    if ($has_data) {
                        echo "<div class='flex flex-col gap-1 mt-auto w-full'>";
                        if ($is_no_sales) { echo "<div class='bg-gray-100 border border-gray-300 text-gray-500 text-[9px] font-black px-1.5 py-1 rounded text-center shadow-sm uppercase tracking-widest'>No Sales</div>"; } 
                        elseif ($sales > 0) { echo "<div class='bg-green-50 border border-green-200 text-green-700 text-[10px] font-bold px-1.5 py-1 rounded flex justify-between items-center shadow-sm'><span>Sales:</span> <span class='font-mono'>₱" . number_format($sales, 2) . "</span></div>"; }
                        if ($expenses > 0) { echo "<div class='bg-red-50 border border-red-200 text-red-600 text-[10px] font-bold px-1.5 py-1 rounded flex justify-between items-center shadow-sm'><span>Exp:</span> <span class='font-mono'>₱" . number_format($expenses, 2) . "</span></div>"; }
                        echo "</div>";
                    }
                    echo "<div class='w-full mt-2 empty:hidden'></div></a>";
                }

                $total_cells = $day_of_week_start + $days_in_month;
                $remainder = $total_cells % 7;
                if ($remainder > 0) { for ($i = 0; $i < (7 - $remainder); $i++) echo '<div class="calendar-cell empty"></div>'; }
                ?>
            </div>
        </div>

        <div id="pipeline" class="bg-white rounded-xl shadow-sm border border-indigo-200 overflow-hidden mt-8">
            <div class="bg-indigo-50 px-5 py-4 border-b border-indigo-200 flex justify-between items-center">
                <h2 class="font-bold text-indigo-900 uppercase tracking-wide text-sm"><i class="fa-solid fa-funnel-dollar text-indigo-600 mr-2"></i> Sales Forecast & Pipeline</h2>
                <button onclick="openForecastModal()" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-1.5 rounded-lg text-xs font-bold shadow transition"><i class="fa-solid fa-plus mr-1"></i> Add Forecast</button>
            </div>
            
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold tracking-wider">
                        <tr>
                            <th class="p-3 border-b">Client / Project</th>
                            <th class="p-3 border-b">Contact Info</th>
                            <th class="p-3 border-b">Agent</th>
                            <th class="p-3 border-b text-right">Potential Value</th>
                            <th class="p-3 border-b text-center">Status</th>
                            <th class="p-3 border-b text-center">Last Follow-up</th>
                            <th class="p-3 border-b text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if(empty($pipeline)): ?>
                            <tr><td colspan="7" class="p-8 text-center text-gray-400 italic">No active forecasts. Add one to start tracking!</td></tr>
                        <?php else: ?>
                            <?php foreach($pipeline as $p): ?>
                                <?php 
                                    $st = $p['status'];
                                    $bg = 'bg-gray-100 text-gray-700';
                                    if($st == 'NEW INQUIRY') $bg = 'bg-blue-100 text-blue-700 border-blue-200';
                                    elseif($st == 'FOR SITE INSPECTION') $bg = 'bg-yellow-100 text-yellow-700 border-yellow-200';
                                    elseif($st == 'QUOTATION SENT') $bg = 'bg-purple-100 text-purple-700 border-purple-200';
                                    elseif($st == 'FOR CLIENT APPROVAL') $bg = 'bg-orange-100 text-orange-700 border-orange-200';
                                    elseif($st == 'FOR FOLLOW UP') $bg = 'bg-pink-100 text-pink-700 border-pink-200';
                                    elseif($st == 'IN PROGRESS') $bg = 'bg-teal-100 text-teal-700 border-teal-200';
                                    elseif($st == 'COMPLETED') $bg = 'bg-green-100 text-green-700 border-green-200 opacity-60';
                                    elseif($st == 'LOST / CANCELLED') $bg = 'bg-red-100 text-red-700 border-red-200 opacity-60 line-through';
                                ?>
                            <tr class="hover:bg-indigo-50 transition">
                                <td class="p-3 align-top">
                                    <div class="font-bold text-slate-800"><?= htmlspecialchars($p['client_name']) ?></div>
                                    <div class="text-[10px] text-gray-500 mt-0.5 line-clamp-2 max-w-xs"><?= htmlspecialchars($p['project_description']) ?></div>
                                </td>
                                <td class="p-3 align-top text-xs text-blue-600 font-medium"><?= htmlspecialchars($p['client_email'] ?? 'N/A') ?></td>
                                <td class="p-3 align-top text-xs font-bold uppercase text-slate-600"><?= htmlspecialchars($p['sales_agent']) ?></td>
                                <td class="p-3 align-top text-right font-mono font-bold text-slate-800">₱<?= number_format($p['amount'], 2) ?></td>
                                <td class="p-3 align-top text-center"><span class="text-[9px] font-black uppercase tracking-widest px-2 py-1 border rounded <?= $bg ?>"><?= $st ?></span></td>
                                <td class="p-3 align-top text-center text-xs font-medium <?= (strtotime($p['last_follow_up']) < strtotime('-7 days') && $st !== 'COMPLETED' && $st !== 'LOST / CANCELLED') ? 'text-red-500 font-bold animate-pulse' : 'text-gray-500' ?>"><?= $p['last_follow_up'] ? date('M d, Y', strtotime($p['last_follow_up'])) : '-' ?></td>
                                <td class="p-3 align-top text-center">
                                    <div class="flex justify-center gap-2">
                                        <button type="button" onclick='openForecastModal(<?= json_encode($p) ?>)' class="text-blue-500 hover:text-blue-700"><i class="fa-solid fa-pen-to-square"></i></button>
                                        <form method="POST" onsubmit="return confirm('Delete this forecast record?');" class="m-0 p-0 inline">
                                            <input type="hidden" name="action" value="delete_forecast">
                                            <input type="hidden" name="forecast_id" value="<?= $p['id'] ?>">
                                            <button type="submit" class="text-red-400 hover:text-red-600"><i class="fa-solid fa-trash"></i></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <div id="resolveModal" class="fixed inset-0 bg-gray-900 bg-opacity-70 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[450px] animate-fade-in border-t-4 border-red-600">
            <button type="button" onclick="closeResolveModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button>
            <h3 class="text-lg font-black mb-1 text-slate-800"><i class="fa-solid fa-reply text-red-600 mr-2"></i>Reply to Audit</h3>
            <p class="text-xs text-slate-500 mb-4 border-b border-gray-200 pb-3">Provide a clarification or note to clear this flag.</p>
            
            <form method="POST">
                <input type="hidden" name="action" value="resolve_discrepancy">
                <input type="hidden" name="discrepancy_id" id="resDiscId">

                <div class="mb-6">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Your Reply / Explanation</label>
                    <textarea name="store_reply" rows="3" class="w-full border border-gray-300 rounded-lg p-3 text-sm focus:ring-2 focus:ring-red-500 outline-none shadow-inner" required placeholder="e.g. Yes, we forgot to add the 500 delivery fee. Will request an edit now..."></textarea>
                </div>

                <button type="submit" class="w-full bg-red-600 hover:bg-red-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition">Submit Reply & Clear Flag</button>
            </form>
        </div>
    </div>

    <div id="forecastModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[600px] animate-fade-in border-t-4 border-indigo-600">
            <button type="button" onclick="closeForecastModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button>
            <h3 class="text-xl font-black mb-1 text-slate-800" id="fcModalTitle">Add Sales Forecast</h3>
            <p class="text-xs text-slate-500 mb-4 border-b border-gray-200 pb-3">Track leads, quotations, and active deployments.</p>
            
            <form method="POST">
                <input type="hidden" name="action" id="fcAction" value="add_forecast">
                <input type="hidden" name="forecast_id" id="fcId" value="">
                
                <div class="grid grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Client / Company Name</label>
                        <input type="text" name="client_name" id="fcClient" class="w-full border border-gray-300 rounded p-2 text-sm font-bold focus:ring-2 focus:ring-indigo-500 outline-none" required>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Sales Agent</label>
                        <input type="text" name="sales_agent" id="fcAgent" class="w-full border border-gray-300 rounded p-2 text-sm uppercase focus:ring-2 focus:ring-indigo-500 outline-none" required>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Client Email (Optional)</label>
                        <input type="email" name="client_email" id="fcEmail" class="w-full border border-gray-300 rounded p-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-indigo-600 uppercase mb-1">Potential Amount</label>
                        <div class="relative">
                            <span class="absolute left-3 top-2 text-gray-500 font-bold">₱</span>
                            <input type="number" name="amount" id="fcAmount" step="0.01" class="w-full border border-indigo-300 rounded p-2 pl-7 text-sm font-mono font-bold focus:ring-2 focus:ring-indigo-500 outline-none" required>
                        </div>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Project Description</label>
                    <textarea name="project_description" id="fcDesc" rows="2" class="w-full border border-gray-300 rounded p-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none" placeholder="e.g. 16CH IP Camera Setup for Warehouse"></textarea>
                </div>

                <div class="grid grid-cols-2 gap-4 mb-6">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Current Status</label>
                        <select name="status" id="fcStatus" class="w-full border border-gray-300 rounded p-2 text-sm font-bold text-slate-700 focus:ring-2 focus:ring-indigo-500 outline-none">
                            <option value="NEW INQUIRY">NEW INQUIRY</option>
                            <option value="FOR SITE INSPECTION">FOR SITE INSPECTION</option>
                            <option value="QUOTATION SENT">QUOTATION SENT</option>
                            <option value="FOR CLIENT APPROVAL">FOR CLIENT APPROVAL</option>
                            <option value="FOR FOLLOW UP">FOR FOLLOW UP</option>
                            <option value="IN PROGRESS">IN PROGRESS</option>
                            <option value="COMPLETED">COMPLETED (Won)</option>
                            <option value="LOST / CANCELLED">LOST / CANCELLED</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Last Follow-Up Date</label>
                        <input type="date" name="last_follow_up" id="fcDate" class="w-full border border-gray-300 rounded p-2 text-sm focus:ring-2 focus:ring-indigo-500 outline-none" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>

                <button type="submit" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition">Save Forecast Record</button>
            </form>
        </div>
    </div>

    <div id="remittanceModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[400px] animate-fade-in relative">
            <button onclick="document.getElementById('remittanceModal').classList.add('hidden'); document.getElementById('remittanceModal').classList.remove('flex');" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-lg"></i></button>
            <h3 class="text-xl font-bold mb-1 text-slate-800">Generate Remittance</h3>
            <p class="text-xs text-slate-500 mb-6 border-b pb-4">Select the date range for your remittance report.</p>
            <form action="remittance_report.php" method="GET">
                <div class="grid grid-cols-2 gap-4 mb-6">
                    <div><label class="block text-xs font-bold text-slate-700 uppercase mb-1">Start Date</label><input type="date" name="start_date" class="w-full border border-slate-300 rounded-lg p-2 text-sm outline-none" required value="<?= date('Y-m-01') ?>"></div>
                    <div><label class="block text-xs font-bold text-slate-700 uppercase mb-1">End Date</label><input type="date" name="end_date" class="w-full border border-slate-300 rounded-lg p-2 text-sm outline-none" required value="<?= date('Y-m-d') ?>"></div>
                </div>
                <button type="submit" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white py-2 rounded-lg font-bold text-sm shadow transition">View Report</button>
            </form>
        </div>
    </div>

    <script>
        function openResolveModal(id) {
            document.getElementById('resDiscId').value = id;
            document.getElementById('resolveModal').classList.remove('hidden');
            document.getElementById('resolveModal').classList.add('flex');
        }
        function closeResolveModal() {
            document.getElementById('resolveModal').classList.add('hidden');
            document.getElementById('resolveModal').classList.remove('flex');
        }

        function openRemittanceModal() { document.getElementById('remittanceModal').classList.remove('hidden'); document.getElementById('remittanceModal').classList.add('flex'); }
        
        function openForecastModal(data = null) {
            const modal = document.getElementById('forecastModal');
            if(data) {
                document.getElementById('fcModalTitle').innerText = "Edit Forecast Record";
                document.getElementById('fcAction').value = "update_forecast";
                document.getElementById('fcId').value = data.id;
                document.getElementById('fcClient').value = data.client_name;
                document.getElementById('fcAgent').value = data.sales_agent;
                document.getElementById('fcEmail').value = data.client_email;
                document.getElementById('fcAmount').value = data.amount;
                document.getElementById('fcDesc').value = data.project_description;
                document.getElementById('fcStatus').value = data.status;
                document.getElementById('fcDate').value = data.last_follow_up;
            } else {
                document.getElementById('fcModalTitle').innerText = "Add Sales Forecast";
                document.getElementById('fcAction').value = "add_forecast";
                document.getElementById('fcId').value = "";
                document.getElementById('fcClient').value = "";
                document.getElementById('fcAgent').value = "";
                document.getElementById('fcEmail').value = "";
                document.getElementById('fcAmount').value = "";
                document.getElementById('fcDesc').value = "";
                document.getElementById('fcStatus').value = "NEW INQUIRY";
                document.getElementById('fcDate').value = "<?= date('Y-m-d') ?>";
            }
            modal.classList.remove('hidden'); modal.classList.add('flex');
        }

        function closeForecastModal() { document.getElementById('forecastModal').classList.add('hidden'); document.getElementById('forecastModal').classList.remove('flex'); }
    </script>
</body>
</html>