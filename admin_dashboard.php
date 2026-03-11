<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') { header("Location: index.php"); exit; }

// --- 0. HANDLE GROSS PROFIT SUBMISSION ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_gp') {
    $gp_store = $_POST['gp_store_id']; $gp_start = $_POST['gp_start']; $gp_end = $_POST['gp_end']; $gp_total = floatval($_POST['gp_amount']);
    $start = new DateTime($gp_start); $end = new DateTime($gp_end); $end->modify('+1 day'); $days = $start->diff($end)->days;
    if ($days > 0) {
        $daily_amount = $gp_total / $days;
        $period = new DatePeriod($start, new DateInterval('P1D'), $end);
        foreach ($period as $dt) {
            $stmt = $pdo->prepare("INSERT INTO manual_gross_profit (store_id, entry_date, amount) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE amount = ?");
            $stmt->execute([$gp_store, $dt->format('Y-m-d'), $daily_amount, $daily_amount]);
        }
    }
    header("Location: admin_dashboard.php"); exit;
}

// --- 1. FILTER LOGIC ---
$filter = $_GET['filter'] ?? 'today'; $store_filter = $_GET['store_id'] ?? 'all';
$start_date = date('Y-m-d'); $end_date = date('Y-m-d');

if ($filter === 'today') { $start_date = date('Y-m-d'); $end_date = date('Y-m-d'); } 
elseif ($filter === 'week') { $start_date = date('Y-m-d', strtotime('monday this week')); $end_date = date('Y-m-d', strtotime('sunday this week')); } 
elseif ($filter === 'month') { $start_date = date('Y-m-01'); $end_date = date('Y-m-t'); } 
elseif ($filter === 'quarter') { $m = date('n'); $qs = floor(($m-1)/3)*3+1; $start_date = date('Y-'.sprintf("%02d",$qs).'-01'); $end_date = date('Y-m-t', strtotime($start_date.' +2 months')); } 
elseif ($filter === 'year') { $start_date = date('Y-01-01'); $end_date = date('Y-12-31'); } 
elseif ($filter === 'custom') { $start_date = $_GET['custom_start'] ?? date('Y-m-d'); $end_date = $_GET['custom_end'] ?? date('Y-m-d'); }

// --- 2. CALCULATE METRICS ---
$store_cond = ($store_filter !== 'all') ? "AND r.store_id = ?" : "";
$params = [$start_date, $end_date]; if ($store_filter !== 'all') $params[] = $store_filter;

// A. ITEM REVENUE ONLY (Excludes Labor/Hardware)
// Joined query to filter items by report date
$sql_rev = "
    SELECT SUM(si.cash_item + si.bank_item) as total_item_sales 
    FROM dsr_sales_items si 
    JOIN dsr_reports r ON si.report_id = r.id 
    WHERE r.report_date BETWEEN ? AND ? $store_cond
";
$stmt = $pdo->prepare($sql_rev); $stmt->execute($params);
$revenue = floatval($stmt->fetch()['total_item_sales'] ?? 0);

// B. GROSS PROFIT (Manual)
$gp_cond = ($store_filter !== 'all') ? "AND store_id = ?" : "";
$stmt_gp = $pdo->prepare("SELECT SUM(amount) as total_gp FROM manual_gross_profit WHERE entry_date BETWEEN ? AND ? $gp_cond");
$stmt_gp->execute($params);
$gross_profit = floatval($stmt_gp->fetch()['total_gp'] ?? 0);

// C. EXPENSES
$stmt_de = $pdo->prepare("SELECT SUM(total_expenses) as daily_exp FROM dsr_reports r WHERE r.report_date BETWEEN ? AND ? $store_cond");
$stmt_de->execute($params);
$daily_expenses = floatval($stmt_de->fetch()['daily_exp'] ?? 0);

$ov_cond = ($store_filter !== 'all') ? "AND store_id = ?" : "";
$stmt_ov = $pdo->prepare("SELECT SUM(amount) as total FROM monthly_overhead WHERE due_date BETWEEN ? AND ? $ov_cond");
$stmt_ov->execute($params);
$overhead_expenses = floatval($stmt_ov->fetch()['total'] ?? 0);

$total_expenses = $daily_expenses + $overhead_expenses;
$net_profit = $gross_profit - $total_expenses;

$stores_list = $pdo->query("SELECT * FROM users WHERE role='store' ORDER BY store_name ASC")->fetchAll();
$stmt_rec = $pdo->prepare("SELECT r.*, u.store_name FROM dsr_reports r JOIN users u ON r.store_id = u.id WHERE r.report_date BETWEEN ? AND ? $store_cond ORDER BY r.report_date DESC LIMIT 10");
$stmt_rec->execute($params);
$reports = $stmt_rec->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Master Admin Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        tailwind.config = { darkMode: 'class', theme: { extend: { colors: { darkbg: '#0f172a', darkcard: '#1e293b', darkborder: '#334155' } } } }
        if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark');
    </script>
</head>
<body class="bg-gray-50 text-slate-800 transition-colors duration-300 dark:bg-darkbg dark:text-slate-200">

    <div class="flex h-screen overflow-hidden">
        <aside class="w-64 bg-slate-900 text-white flex flex-col shadow-2xl dark:bg-black dark:border-r dark:border-darkborder hidden md:flex shrink-0">
            <div class="p-6 border-b border-slate-800 flex items-center gap-3"><i class="fa-solid fa-user-shield text-orange-500 text-2xl"></i><h1 class="font-bold text-lg tracking-wide">MASTER ADMIN</h1></div>
            <nav class="flex-1 p-4 space-y-2">
                <a href="#" class="block bg-slate-800 text-white px-4 py-3 rounded-lg font-bold border-l-4 border-orange-500 dark:bg-darkcard"><i class="fa-solid fa-chart-pie w-6"></i> Dashboard</a>
                <a href="service_hardware.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-tools w-6"></i> Service & H/W</a>
                <a href="manage_stores.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-store w-6"></i> Stores</a>
                <a href="manage_technicians.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-screwdriver-wrench w-6"></i> Technicians</a>
                <a href="manage_users.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-users w-6"></i> Users</a>
                <a href="global_reports.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-file-invoice w-6"></i> Reports</a>
            </nav>
            <div class="p-4 border-t border-slate-800"><a href="logout.php" class="block text-center bg-red-600 hover:bg-red-700 py-2 rounded text-sm font-bold transition">Logout</a></div>
        </aside>

        <div class="flex-1 flex flex-col h-screen overflow-y-auto">
            <header class="bg-white shadow-sm border-b border-slate-200 sticky top-0 z-40 px-8 py-4 flex flex-col md:flex-row justify-between items-center gap-4 dark:bg-darkcard dark:border-darkborder">
                <div><h2 class="text-2xl font-bold text-slate-800 dark:text-white">Overview</h2><p class="text-xs text-slate-500 dark:text-slate-400">Viewing: <span class="font-bold text-blue-600 dark:text-blue-400"><?= $store_filter === 'all' ? 'All Stores' : 'Specific Store' ?></span> | <?= date('M d, Y', strtotime($start_date)) ?> to <?= date('M d, Y', strtotime($end_date)) ?></p></div>
                <div class="flex flex-wrap items-center gap-2">
                    <form method="GET" id="filterForm" class="flex flex-wrap items-center gap-2">
                        <div class="relative"><i class="fa-solid fa-store absolute left-3 top-2.5 text-slate-400 text-xs"></i><select name="store_id" onchange="this.form.submit()" class="pl-8 pr-4 py-2 bg-slate-100 border-none rounded-lg text-sm font-bold text-slate-700 focus:ring-2 focus:ring-blue-500 outline-none dark:bg-slate-700 dark:text-white cursor-pointer hover:bg-slate-200 transition"><option value="all" <?= $store_filter == 'all' ? 'selected' : '' ?>>All Stores</option><?php foreach($stores_list as $s): ?><option value="<?= $s['id'] ?>" <?= $store_filter == $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['store_name']) ?></option><?php endforeach; ?></select></div>
                        <div class="relative"><i class="fa-solid fa-calendar absolute left-3 top-2.5 text-slate-400 text-xs"></i><select name="filter" id="timeFilter" onchange="handleFilterChange()" class="pl-8 pr-4 py-2 bg-slate-100 border-none rounded-lg text-sm font-bold text-slate-700 focus:ring-2 focus:ring-blue-500 outline-none dark:bg-slate-700 dark:text-white cursor-pointer hover:bg-slate-200 transition"><option value="today" <?= $filter == 'today' ? 'selected' : '' ?>>Today</option><option value="week" <?= $filter == 'week' ? 'selected' : '' ?>>This Week</option><option value="month" <?= $filter == 'month' ? 'selected' : '' ?>>This Month</option><option value="quarter" <?= $filter == 'quarter' ? 'selected' : '' ?>>This Quarter</option><option value="year" <?= $filter == 'year' ? 'selected' : '' ?>>This Year</option><option value="custom" <?= $filter == 'custom' ? 'selected' : '' ?>>Custom Date</option></select></div>
                        <div id="customDateContainer" class="<?= $filter === 'custom' ? 'flex' : 'hidden' ?> items-center gap-2 bg-slate-100 p-1 rounded-lg dark:bg-slate-800"><input type="date" name="custom_start" value="<?= $start_date ?>" class="text-xs p-1.5 rounded border border-slate-300 dark:bg-slate-700 dark:border-slate-600 dark:text-white"><span class="text-slate-400 text-xs">to</span><input type="date" name="custom_end" value="<?= $end_date ?>" class="text-xs p-1.5 rounded border border-slate-300 dark:bg-slate-700 dark:border-slate-600 dark:text-white"><button type="submit" class="bg-blue-600 text-white px-2 py-1 rounded text-xs font-bold hover:bg-blue-700"><i class="fa-solid fa-check"></i></button></div>
                    </form>
                    <button id="theme-toggle" class="bg-gray-100 text-gray-600 hover:bg-gray-200 p-2.5 rounded-lg transition-colors dark:bg-slate-700 dark:text-yellow-400 dark:hover:bg-slate-600 focus:outline-none"><i id="theme-toggle-light-icon" class="hidden fa-solid fa-sun text-lg"></i><i id="theme-toggle-dark-icon" class="hidden fa-solid fa-moon text-lg"></i></button>
                </div>
            </header>

            <main class="p-8">
                <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8">
                    <div class="bg-white p-6 rounded-xl shadow-sm border-l-4 border-blue-500 dark:bg-darkcard dark:border-blue-400">
                        <div class="flex justify-between items-start"><div><p class="text-xs font-bold text-slate-400 uppercase tracking-wider dark:text-slate-400">Item Revenue (Sales)</p><h3 class="text-3xl font-bold text-slate-800 mt-1 dark:text-white">₱<?= number_format($revenue, 2) ?></h3></div><div class="p-2 bg-blue-50 rounded-lg text-blue-600 dark:bg-blue-900/30 dark:text-blue-400"><i class="fa-solid fa-box-open text-xl"></i></div></div><p class="text-[10px] text-slate-400 mt-2">Item Sales Only (No Labor/HW)</p>
                    </div>
                    <div class="bg-white p-6 rounded-xl shadow-sm border-l-4 border-indigo-500 dark:bg-darkcard dark:border-indigo-400 relative group">
                        <div class="flex justify-between items-start"><div><p class="text-xs font-bold text-slate-400 uppercase tracking-wider dark:text-slate-400">Gross Profit (ERP)</p><h3 class="text-3xl font-bold text-indigo-700 mt-1 dark:text-indigo-300">₱<?= number_format($gross_profit, 2) ?></h3></div><div class="p-2 bg-indigo-50 rounded-lg text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400"><i class="fa-solid fa-chart-bar text-xl"></i></div></div><p class="text-[10px] text-slate-400 mt-2">Manual Input from ECOUNT</p><button onclick="document.getElementById('gpModal').classList.remove('hidden'); document.getElementById('gpModal').classList.add('flex');" class="absolute top-2 right-2 text-xs bg-indigo-100 text-indigo-700 px-2 py-1 rounded hover:bg-indigo-200 opacity-0 group-hover:opacity-100 transition"><i class="fa-solid fa-pen mr-1"></i>Input</button>
                    </div>
                    <div class="bg-white p-6 rounded-xl shadow-sm border-l-4 border-red-500 dark:bg-darkcard dark:border-red-400">
                        <div class="flex justify-between items-start"><div><p class="text-xs font-bold text-slate-400 uppercase tracking-wider dark:text-slate-400">Total Expenses</p><h3 class="text-3xl font-bold text-red-600 mt-1 dark:text-red-400">₱<?= number_format($total_expenses, 2) ?></h3></div><div class="p-2 bg-red-50 rounded-lg text-red-600 dark:bg-red-900/30 dark:text-red-400"><i class="fa-solid fa-receipt text-xl"></i></div></div><p class="text-[10px] text-slate-400 mt-2">Daily Ops + Monthly Overhead</p>
                    </div>
                    <div class="bg-white p-6 rounded-xl shadow-sm border-l-4 <?= $net_profit >= 0 ? 'border-green-500' : 'border-orange-500' ?> dark:bg-darkcard <?= $net_profit >= 0 ? 'dark:border-green-400' : 'dark:border-orange-400' ?>">
                        <div class="flex justify-between items-start"><div><p class="text-xs font-bold text-slate-400 uppercase tracking-wider dark:text-slate-400">Net Profit</p><h3 class="text-3xl font-bold <?= $net_profit >= 0 ? 'text-green-600 dark:text-green-400' : 'text-orange-600 dark:text-orange-400' ?> mt-1">₱<?= number_format($net_profit, 2) ?></h3></div><div class="p-2 <?= $net_profit >= 0 ? 'bg-green-50 text-green-600 dark:bg-green-900/30 dark:text-green-400' : 'bg-orange-50 text-orange-600 dark:bg-orange-900/30 dark:text-orange-400' ?> rounded-lg"><i class="fa-solid fa-scale-balanced text-xl"></i></div></div><p class="text-[10px] text-slate-400 mt-2">GP - Expenses</p>
                    </div>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden dark:bg-darkcard dark:border-darkborder">
                    <div class="p-5 border-b border-slate-100 flex justify-between items-center dark:border-darkborder"><h3 class="font-bold text-slate-800 dark:text-white">Activity Log (Filtered)</h3><a href="global_reports.php" class="text-xs font-bold text-blue-600 hover:underline dark:text-blue-400">View Full History</a></div>
                    <table class="w-full text-left border-collapse"><thead class="bg-slate-50 text-slate-500 text-xs uppercase font-bold dark:bg-slate-900 dark:text-slate-400"><tr><th class="p-4">Store Name</th><th class="p-4">Report Date</th><th class="p-4 text-right">Total Sales</th><th class="p-4 text-right">Net Remit</th><th class="p-4 text-center">Action</th></tr></thead><tbody class="divide-y divide-slate-100 dark:divide-darkborder text-sm"><?php foreach($reports as $r): $total = $r['cash_sales'] + $r['bank_sales']; ?><tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition"><td class="p-4 font-bold text-slate-700 dark:text-slate-200"><?= htmlspecialchars($r['store_name']) ?></td><td class="p-4 text-slate-500 dark:text-slate-400"><?= date('M d, Y', strtotime($r['report_date'])) ?></td><td class="p-4 text-right font-mono font-bold text-blue-600 dark:text-blue-400">₱<?= number_format($total, 2) ?></td><td class="p-4 text-right font-mono font-bold text-green-700 dark:text-green-400">₱<?= number_format($r['net_remittance'], 2) ?></td><td class="p-4 text-center"><a href="daily_report.php?id=<?= $r['id'] ?>&view=1" class="text-blue-500 hover:bg-blue-100 p-2 rounded-full transition dark:hover:bg-blue-900/50"><i class="fa-solid fa-eye"></i></a></td></tr><?php endforeach; ?></tbody></table>
                </div>
            </main>
        </div>
    </div>

    <div id="gpModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[400px] dark:bg-darkcard animate-fade-in relative">
            <button onclick="document.getElementById('gpModal').classList.remove('flex'); document.getElementById('gpModal').classList.add('hidden');" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times"></i></button>
            <h3 class="font-bold text-lg mb-1 text-slate-800 dark:text-white">Input Gross Profit</h3><p class="text-xs text-slate-500 mb-4 dark:text-slate-400">Enter GP from ECOUNT ERP. Amounts will be split daily.</p>
            <form method="POST"><input type="hidden" name="action" value="add_gp"><div class="space-y-3"><div><label class="block text-xs font-bold text-slate-500 uppercase mb-1">Select Store</label><select name="gp_store_id" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white outline-none" required><?php foreach($stores_list as $s): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['store_name']) ?></option><?php endforeach; ?></select></div><div class="grid grid-cols-2 gap-2"><div><label class="block text-xs font-bold text-slate-500 uppercase mb-1">Start Date</label><input type="date" name="gp_start" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required></div><div><label class="block text-xs font-bold text-slate-500 uppercase mb-1">End Date</label><input type="date" name="gp_end" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required></div></div><div><label class="block text-xs font-bold text-slate-500 uppercase mb-1">Total Gross Profit Amount</label><input type="number" name="gp_amount" step="0.01" class="w-full border p-2 rounded text-sm font-mono font-bold dark:bg-slate-800 dark:border-slate-600 dark:text-white" placeholder="0.00" required></div></div><div class="mt-6"><button type="submit" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white py-2 rounded font-bold shadow transition">Submit Profit Entry</button></div></form>
        </div>
    </div>

    <script>
        function handleFilterChange() { const val = document.getElementById('timeFilter').value; const customDiv = document.getElementById('customDateContainer'); if (val === 'custom') { customDiv.classList.remove('hidden'); customDiv.classList.add('flex'); } else { customDiv.classList.add('hidden'); customDiv.classList.remove('flex'); document.getElementById('filterForm').submit(); } }
        const themeToggleBtn = document.getElementById('theme-toggle'); const themeToggleDarkIcon = document.getElementById('theme-toggle-dark-icon'); const themeToggleLightIcon = document.getElementById('theme-toggle-light-icon');
        if (document.documentElement.classList.contains('dark')) { themeToggleLightIcon.classList.remove('hidden'); } else { themeToggleDarkIcon.classList.remove('hidden'); }
        themeToggleBtn.addEventListener('click', function() { themeToggleDarkIcon.classList.toggle('hidden'); themeToggleLightIcon.classList.toggle('hidden'); if (document.documentElement.classList.contains('dark')) { document.documentElement.classList.remove('dark'); localStorage.setItem('theme', 'light'); } else { document.documentElement.classList.add('dark'); localStorage.setItem('theme', 'dark'); } });
    </script>
</body>
</html>