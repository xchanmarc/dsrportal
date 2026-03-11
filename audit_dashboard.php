<?php
session_start();
require 'includes/db.php';

// SECURITY: AUDIT OR ADMIN ONLY
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'audit'])) { 
    header("Location: index.php"); 
    exit; 
}

$audit_id = $_SESSION['user_id'];
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$success_msg = ""; $error_msg = "";

// HANDLE FORM SUBMISSIONS (Edit Approvals)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'process_request') {
        try {
            $pdo->prepare("UPDATE edit_requests SET status = ? WHERE id = ?")->execute([$_POST['request_status'], $_POST['request_id']]);
            $success_msg = "Edit request successfully " . $_POST['request_status'] . ".";
            
            // LOG
            $action_log = ($_POST['request_status'] == 'approved') ? 'EDIT_APPROVED' : 'EDIT_REJECTED';
            $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)")->execute([$audit_id, $action_log, "Processed Edit Request ID: " . $_POST['request_id'], $ip]);

        } catch (Exception $e) { $error_msg = "Error: " . $e->getMessage(); }
    }
}

// FETCH PENDING EDIT REQUESTS
$pending_requests = $pdo->query("SELECT er.*, u.store_name, r.report_date FROM edit_requests er JOIN users u ON er.store_id = u.id JOIN dsr_reports r ON er.report_id = r.id WHERE er.status = 'pending' ORDER BY er.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);

// MONTH FILTER
date_default_timezone_set('Asia/Manila');
$filter_m = isset($_GET['m']) ? intval($_GET['m']) : date('n');
$filter_y = isset($_GET['y']) ? intval($_GET['y']) : date('Y');
$start_of_month = sprintf("%04d-%02d-01", $filter_y, $filter_m);
$end_of_month = date('Y-m-t', strtotime($start_of_month));
$days_in_month = date('t', strtotime($start_of_month));

$real_m = intval(date('n'));
$real_y = intval(date('Y'));
$current_day = intval(date('j'));

// FETCH ALL STORES
$stores = $pdo->query("SELECT id, store_name, area FROM users WHERE role != 'admin' AND role != 'audit' ORDER BY area ASC, store_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// PROCESS STORE STATS
$store_stats = [];
foreach ($stores as $s) {
    $s_id = $s['id'];
    $stmt = $pdo->prepare("
        SELECT 
            r.total_expenses, 
            (r.cash_sales + r.bank_sales) as total_sales,
            COALESCE((SELECT SUM(cash_item + bank_item + cheque_item) FROM dsr_sales_items WHERE report_id = r.id), 0) as i_sales,
            COALESCE((SELECT SUM(cash_labor + bank_labor + cheque_labor) FROM dsr_sales_items WHERE report_id = r.id), 0) as l_sales
        FROM dsr_reports r 
        WHERE r.store_id = ? AND r.report_date BETWEEN ? AND ?
    ");
    $stmt->execute([$s_id, $start_of_month, $end_of_month]);
    $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $t_sales = 0; $t_exp = 0; $t_item = 0; $t_labor = 0;
    foreach ($reports as $r) {
        $t_sales += floatval($r['total_sales']);
        $t_exp += floatval($r['total_expenses']);
        $t_item += floatval($r['i_sales']);
        $t_labor += floatval($r['l_sales']);
    }

    $forecast = 0;
    if ($filter_y < $real_y || ($filter_y == $real_y && $filter_m < $real_m)) {
        $forecast = $t_sales; 
    } elseif ($filter_y == $real_y && $filter_m == $real_m && $current_day > 0) {
        $forecast = ($t_sales / $current_day) * $days_in_month; 
    }

    $net_profit = $t_sales - $t_exp;

    $store_stats[$s['area']][] = [
        'id' => $s_id,
        'name' => $s['store_name'],
        'item' => $t_item,
        'labor' => $t_labor,
        'overall' => $t_sales,
        'profit' => $net_profit,
        'forecast' => $forecast
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Audit Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .animate-fade-in { animation: fadeIn 0.3s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            
            <div class="flex items-center gap-4">
                <i class="fa-solid fa-magnifying-glass-chart text-xl text-teal-400"></i>
                <h1 class="font-bold text-xl tracking-wide">Audit Department</h1>
            </div>

            <div class="flex items-center gap-4">
                <div class="w-px h-6 bg-slate-700 mx-2"></div>
                <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket mr-1"></i> Logout</a>
            </div>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8 pb-20">
        
        <?php if($success_msg): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-6 font-bold shadow-sm animate-fade-in"><i class="fa-solid fa-check-circle mr-2"></i> <?= $success_msg ?></div>
        <?php endif; ?>
        <?php if($error_msg): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-6 font-bold shadow-sm animate-fade-in"><i class="fa-solid fa-triangle-exclamation mr-2"></i> <?= $error_msg ?></div>
        <?php endif; ?>

        <?php if(!empty($pending_requests)): ?>
        <div class="bg-white rounded-xl shadow-md border border-yellow-400 mb-8 overflow-hidden animate-pulse">
            <div class="bg-yellow-50 px-5 py-3 border-b border-yellow-300">
                <h2 class="font-black text-yellow-800 uppercase tracking-wide text-sm"><i class="fa-solid fa-bell text-yellow-600 mr-2"></i> Action Required: Pending Edit Requests</h2>
            </div>
            <div class="divide-y divide-gray-100">
                <?php foreach($pending_requests as $req): ?>
                <div class="p-4 flex items-center justify-between hover:bg-gray-50 transition">
                    <div>
                        <p class="font-bold text-slate-800 text-lg"><?= htmlspecialchars($req['store_name']) ?> <span class="text-gray-400 font-normal mx-2">|</span> <span class="text-blue-600 font-mono"><?= date('F d, Y', strtotime($req['report_date'])) ?></span></p>
                        <p class="text-sm text-gray-600 mt-1"><span class="font-bold text-xs uppercase tracking-wider text-gray-400">Reason:</span> "<?= htmlspecialchars($req['reason']) ?>"</p>
                    </div>
                    <form method="POST" class="flex gap-3">
                        <input type="hidden" name="action" value="process_request">
                        <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                        <button type="submit" name="request_status" value="rejected" class="bg-gray-200 hover:bg-gray-300 text-gray-800 px-5 py-2.5 rounded-lg text-sm font-bold transition">Reject</button>
                        <button type="submit" name="request_status" value="approved" class="bg-green-600 hover:bg-green-500 text-white px-5 py-2.5 rounded-lg text-sm font-bold shadow-sm transition">Approve Edit</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="flex justify-between items-center mb-8 bg-white p-4 rounded-xl shadow-sm border border-slate-200">
            <h2 class="text-xl font-bold text-slate-800">Store Performance & Audit</h2>
            <form method="GET" class="flex items-center gap-2">
                <select name="m" class="border border-slate-300 rounded px-3 py-1.5 text-sm font-bold text-slate-700 outline-none">
                    <?php for($i=1; $i<=12; $i++): ?>
                        <option value="<?= $i ?>" <?= $i == $filter_m ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$i,1)) ?></option>
                    <?php endfor; ?>
                </select>
                <input type="number" name="y" value="<?= $filter_y ?>" class="border border-slate-300 rounded px-3 py-1.5 text-sm font-bold text-slate-700 outline-none w-24">
                <button type="submit" class="bg-teal-600 hover:bg-teal-700 text-white px-4 py-1.5 rounded font-bold text-sm transition shadow-sm">View Month</button>
            </form>
        </div>

        <?php foreach ($store_stats as $area_name => $stores_in_area): ?>
            <div class="mb-10">
                <h3 class="text-lg font-black text-slate-800 border-b-2 border-slate-300 pb-2 mb-4 uppercase tracking-widest text-teal-900">
                    <i class="fa-solid fa-map-location-dot mr-2 text-teal-500"></i> <?= htmlspecialchars($area_name) ?> STORES
                </h3>
                
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
                    <?php foreach ($stores_in_area as $st): ?>
                        <a href="store_calendar.php?store_id=<?= $st['id'] ?>&m=<?= $filter_m ?>&y=<?= $filter_y ?>" class="block group">
                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden hover:shadow-md hover:border-teal-300 transition-all duration-200 h-full flex flex-col">
                                <div class="bg-slate-50 border-b border-slate-200 px-4 py-3 group-hover:bg-teal-50 transition">
                                    <h4 class="font-black text-slate-800 text-center uppercase tracking-wide group-hover:text-teal-700"><?= htmlspecialchars($st['name']) ?></h4>
                                </div>
                                <div class="p-4 space-y-3 flex-grow">
                                    <div class="flex justify-between items-end border-b border-dashed border-gray-200 pb-2">
                                        <span class="text-xs font-bold text-gray-500 uppercase">Item Sales</span>
                                        <span class="font-mono text-sm font-semibold text-slate-700">₱ <?= number_format($st['item'], 2) ?></span>
                                    </div>
                                    <div class="flex justify-between items-end border-b border-dashed border-gray-200 pb-2">
                                        <span class="text-xs font-bold text-gray-500 uppercase">Labor</span>
                                        <span class="font-mono text-sm font-semibold text-slate-700">₱ <?= number_format($st['labor'], 2) ?></span>
                                    </div>
                                    <div class="flex justify-between items-end border-b border-dashed border-gray-200 pb-2">
                                        <span class="text-xs font-bold text-teal-600 uppercase">Forecast</span>
                                        <span class="font-mono text-sm font-bold text-teal-700">₱ <?= number_format($st['forecast'], 2) ?></span>
                                    </div>
                                    <div class="flex justify-between items-end pt-1">
                                        <span class="text-xs font-black text-slate-800 uppercase tracking-wide">Net Profit</span>
                                        <span class="font-mono text-lg font-black text-green-600">₱ <?= number_format($st['profit'], 2) ?></span>
                                    </div>
                                </div>
                                <div class="bg-slate-100 text-center py-2 text-[10px] font-bold text-slate-500 uppercase tracking-widest group-hover:bg-teal-600 group-hover:text-white transition">
                                    Audit Calendar <i class="fa-solid fa-arrow-right ml-1"></i>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>

    </div>
</body>
</html>