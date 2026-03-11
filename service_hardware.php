<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') { header("Location: index.php"); exit; }

// --- FILTER LOGIC ---
$start_date = $_GET['start'] ?? date('Y-m-01');
$end_date = $_GET['end'] ?? date('Y-m-d');
$store_filter = $_GET['store_id'] ?? 'all';

$params = [$start_date, $end_date];
$store_cond = ($store_filter !== 'all') ? "AND r.store_id = ?" : "";
$cost_cond = ($store_filter !== 'all') ? "AND r.store_id = ?" : ""; 
if ($store_filter !== 'all') $params[] = $store_filter;

// --- 1. SALES DATA (Revenue) ---
$sql = "
    SELECT 
        r.store_id,
        SUM(si.cash_labor + si.bank_labor) as total_labor,
        SUM(si.cash_material + si.bank_material) as total_hardware,
        u.store_name
    FROM dsr_sales_items si
    JOIN dsr_reports r ON si.report_id = r.id
    JOIN users u ON r.store_id = u.id
    WHERE r.report_date BETWEEN ? AND ? $store_cond
    GROUP BY r.store_id
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$sales_data = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --- 2. HARDWARE COSTS (From Expenses) ---
$sql_cost = "
    SELECT r.store_id, SUM(e.amount) as total_cost 
    FROM dsr_expenses e
    JOIN dsr_reports r ON e.report_id = r.id
    WHERE e.category = 'Hardware Expenses' 
    AND r.report_date BETWEEN ? AND ? $cost_cond
    GROUP BY r.store_id
";
$stmt_cost = $pdo->prepare($sql_cost);
$stmt_cost->execute($params);
$cost_data = [];
while($row = $stmt_cost->fetch(PDO::FETCH_ASSOC)) {
    $cost_data[$row['store_id']] = $row['total_cost'];
}

// --- 3. ACTUAL TECH COMMISSIONS (Breakdown by Person) ---
// This answers: "Where did the money go?"
$sql_tech_pay = "
    SELECT 
        e.payee as tech_name,
        SUM(e.amount) as total_paid,
        COUNT(e.id) as job_count,
        GROUP_CONCAT(DISTINCT u.store_name SEPARATOR ', ') as branches
    FROM dsr_expenses e
    JOIN dsr_reports r ON e.report_id = r.id
    JOIN users u ON r.store_id = u.id
    WHERE e.category = 'Commission'
    AND r.report_date BETWEEN ? AND ? $cost_cond
    GROUP BY e.payee
    ORDER BY total_paid DESC
";
$stmt_tp = $pdo->prepare($sql_tech_pay);
$stmt_tp->execute($params);
$tech_payouts = $stmt_tp->fetchAll(PDO::FETCH_ASSOC);

$total_actual_commissions = 0;
foreach($tech_payouts as $tp) $total_actual_commissions += $tp['total_paid'];

// --- MERGE & CALCULATE TOTALS ---
$grand_labor = 0; $grand_hw = 0; $grand_cost = 0; $grand_hw_profit = 0;
$table_rows = [];

foreach($sales_data as $row) {
    $sid = $row['store_id'];
    $labor = $row['total_labor'];
    $hw_gross = $row['total_hardware'];
    $hw_cost = $cost_data[$sid] ?? 0;

    // LABOR CALC (Theoretical)
    $labor_net_vat = $labor / 1.12;
    $labor_tech = $labor_net_vat * 0.60;
    $labor_comp = $labor_net_vat * 0.40;

    // HARDWARE CALC
    $hw_net_vat = ($hw_gross > 0) ? ($hw_gross / 1.12) : 0;
    $hw_profit = $hw_net_vat - $hw_cost;

    $grand_labor += $labor;
    $grand_hw += $hw_gross;
    $grand_cost += $hw_cost;
    $grand_hw_profit += $hw_profit;

    $table_rows[] = [
        'name' => $row['store_name'],
        'labor_gross' => $labor,
        'labor_tech' => $labor_tech,
        'labor_comp' => $labor_comp,
        'hw_gross' => $hw_gross,
        'hw_cost' => $hw_cost,
        'hw_profit' => $hw_profit
    ];
}

// Grand Totals for Cards
$total_labor_net = $grand_labor / 1.12;
$total_labor_vat = $grand_labor - $total_labor_net;
$total_labor_tech_target = $total_labor_net * 0.60; // Theoretical 60%
$total_labor_comp = $total_labor_net * 0.40;

$total_hw_net = ($grand_hw > 0) ? ($grand_hw / 1.12) : 0;
$total_hw_vat = $grand_hw - $total_hw_net;

$stores_list = $pdo->query("SELECT * FROM users WHERE role='store'")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Service & Hardware Analytics</title>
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
                <a href="admin_dashboard.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-chart-pie w-6"></i> Dashboard</a>
                <a href="#" class="block bg-slate-800 text-white px-4 py-3 rounded-lg font-bold border-l-4 border-orange-500 dark:bg-darkcard"><i class="fa-solid fa-tools w-6"></i> Service & H/W</a>
                <a href="manage_stores.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-store w-6"></i> Stores</a>
                <a href="manage_technicians.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-screwdriver-wrench w-6"></i> Technicians</a>
                <a href="manage_users.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-users w-6"></i> Users</a>
                <a href="global_reports.php" class="block text-slate-400 hover:text-white hover:bg-slate-800 px-4 py-3 rounded-lg transition"><i class="fa-solid fa-file-invoice w-6"></i> Reports</a>
            </nav>
            <div class="p-4 border-t border-slate-800"><a href="logout.php" class="block text-center bg-red-600 hover:bg-red-700 py-2 rounded text-sm font-bold transition">Logout</a></div>
        </aside>

        <main class="flex-1 flex flex-col h-screen overflow-y-auto p-8">
            
            <div class="flex flex-col md:flex-row justify-between items-center mb-8 gap-4">
                <div><h2 class="text-2xl font-bold text-slate-800 dark:text-white">Service & Hardware Profitability</h2><p class="text-xs text-slate-500 dark:text-slate-400">Profit Breakdown Analysis</p></div>
                <form method="GET" class="flex flex-wrap items-center gap-2 bg-white p-2 rounded-lg shadow-sm dark:bg-darkcard border border-gray-200 dark:border-darkborder">
                    <select name="store_id" class="p-2 text-sm border rounded bg-gray-50 dark:bg-slate-700 dark:border-slate-600 dark:text-white outline-none"><option value="all">All Stores</option><?php foreach($stores_list as $s): ?><option value="<?= $s['id'] ?>" <?= $store_filter == $s['id'] ? 'selected' : '' ?>><?= $s['store_name'] ?></option><?php endforeach; ?></select>
                    <input type="date" name="start" value="<?= $start_date ?>" class="p-2 text-sm border rounded bg-gray-50 dark:bg-slate-700 dark:border-slate-600 dark:text-white outline-none"><span class="text-slate-400">-</span><input type="date" name="end" value="<?= $end_date ?>" class="p-2 text-sm border rounded bg-gray-50 dark:bg-slate-700 dark:border-slate-600 dark:text-white outline-none"><button type="submit" class="bg-blue-600 text-white px-4 py-2 rounded text-sm font-bold hover:bg-blue-700">Filter</button>
                </form>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
                
                <div class="bg-white rounded-xl shadow-lg border border-slate-200 dark:bg-darkcard dark:border-darkborder overflow-hidden">
                    <div class="p-4 bg-gradient-to-r from-indigo-600 to-blue-600 text-white flex justify-between items-center"><div><p class="text-xs font-bold uppercase opacity-80">Gross Labor Sales</p><h3 class="text-2xl font-bold mt-1">₱<?= number_format($grand_labor, 2) ?></h3></div><i class="fa-solid fa-screwdriver-wrench text-2xl opacity-50"></i></div>
                    <div class="p-4 space-y-3">
                        <div class="flex justify-between items-center"><span class="text-xs text-slate-500 dark:text-slate-400">Less: 12% VAT</span><span class="text-xs font-mono text-red-500 font-bold">- ₱<?= number_format($total_labor_vat, 2) ?></span></div>
                        <div class="w-full bg-gray-200 h-1 rounded dark:bg-slate-700"></div>
                        <div class="flex justify-between items-center">
                            <div><span class="block text-xs font-bold text-slate-700 dark:text-white">Target Tech Share (60%)</span></div>
                            <span class="text-sm font-mono text-orange-600 font-bold">₱<?= number_format($total_labor_tech_target, 2) ?></span>
                        </div>
                        <div class="flex justify-between items-center bg-green-50 p-2 rounded border border-green-200 dark:bg-green-900/20 dark:border-green-800">
                            <div><span class="block text-xs font-bold text-green-800 dark:text-green-400">Company Net (40%)</span></div>
                            <span class="text-sm font-mono text-green-700 font-bold dark:text-green-400">₱<?= number_format($total_labor_comp, 2) ?></span>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-xl shadow-lg border border-slate-200 dark:bg-darkcard dark:border-darkborder overflow-hidden lg:col-span-1">
                    <div class="p-4 bg-gradient-to-r from-orange-500 to-orange-700 text-white flex justify-between items-center">
                        <div><p class="text-xs font-bold uppercase opacity-80">Actual Released</p><h3 class="text-2xl font-bold mt-1">₱<?= number_format($total_actual_commissions, 2) ?></h3></div>
                        <i class="fa-solid fa-hand-holding-dollar text-2xl opacity-50"></i>
                    </div>
                    
                    <div class="p-0 overflow-y-auto max-h-[220px]">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 dark:bg-slate-800 text-slate-500 uppercase font-bold sticky top-0">
                                <tr><th class="p-3">Technician</th><th class="p-3 text-right">Paid</th><th class="p-3 text-right">Branch</th></tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100 dark:divide-slate-700">
                                <?php if(empty($tech_payouts)): ?>
                                    <tr><td colspan="3" class="p-4 text-center text-gray-400 italic">No payouts recorded.</td></tr>
                                <?php else: ?>
                                    <?php foreach($tech_payouts as $tp): ?>
                                    <tr class="hover:bg-orange-50 dark:hover:bg-orange-900/10">
                                        <td class="p-2 pl-3 font-bold text-slate-700 dark:text-slate-300"><?= htmlspecialchars($tp['tech_name']) ?></td>
                                        <td class="p-2 text-right font-mono font-bold text-orange-600">₱<?= number_format($tp['total_paid'], 2) ?></td>
                                        <td class="p-2 pr-3 text-right text-[10px] text-gray-400"><?= htmlspecialchars($tp['branches']) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="bg-white rounded-xl shadow-lg border border-slate-200 dark:bg-darkcard dark:border-darkborder overflow-hidden">
                    <div class="p-4 bg-gradient-to-r from-teal-600 to-emerald-600 text-white flex justify-between items-center"><div><p class="text-xs font-bold uppercase opacity-80">Gross Hardware Sales</p><h3 class="text-2xl font-bold mt-1">₱<?= number_format($grand_hw, 2) ?></h3></div><i class="fa-solid fa-microchip text-2xl opacity-50"></i></div>
                    <div class="p-4 space-y-3">
                        <div class="flex justify-between items-center"><span class="text-xs text-slate-600 dark:text-slate-300">Less: 12% VAT</span><span class="text-xs font-mono text-red-500 font-bold">- ₱<?= number_format($total_hw_vat, 2) ?></span></div>
                        <div class="flex justify-between items-center"><span class="text-xs text-slate-600 dark:text-slate-300">Less: Expenses (COGS)</span><span class="text-xs font-mono text-red-500 font-bold">- ₱<?= number_format($grand_cost, 2) ?></span></div>
                        <div class="w-full bg-gray-200 h-1 rounded dark:bg-slate-700"></div>
                        <div class="flex justify-between items-center bg-teal-50 p-2 rounded border border-teal-200 dark:bg-teal-900/20 dark:border-teal-800"><div><span class="block text-xs font-bold text-teal-800 dark:text-teal-400">Hardware Profit</span></div><span class="text-sm font-mono text-teal-700 font-bold dark:text-teal-400">₱<?= number_format($grand_hw_profit, 2) ?></span></div>
                    </div>
                </div>

            </div>

            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden dark:bg-darkcard dark:border-darkborder">
                <div class="p-4 border-b border-slate-100 dark:border-darkborder"><h3 class="font-bold text-slate-800 dark:text-white">Detailed Store Performance</h3></div>
                <table class="w-full text-left border-collapse">
                    <thead class="bg-slate-100 text-slate-500 text-xs uppercase font-bold dark:bg-slate-900 dark:text-slate-400">
                        <tr>
                            <th class="p-4">Store</th>
                            <th class="p-4 text-right">Labor Gross</th>
                            <th class="p-4 text-right text-green-600 dark:text-green-400">Labor Net (40%)</th>
                            <th class="p-4 text-right border-l dark:border-slate-700">HW Gross</th>
                            <th class="p-4 text-right text-red-400">HW Exp (COGS)</th>
                            <th class="p-4 text-right text-teal-600 dark:text-teal-400">HW Profit</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-darkborder text-sm">
                        <?php if(empty($table_rows)): ?><tr><td colspan="6" class="p-6 text-center text-slate-400">No data found.</td></tr><?php else: ?>
                            <?php foreach($table_rows as $row): ?>
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition">
                                <td class="p-4 font-bold text-slate-700 dark:text-slate-200"><?= htmlspecialchars($row['name']) ?></td>
                                <td class="p-4 text-right font-mono text-slate-600 dark:text-slate-400">₱<?= number_format($row['labor_gross'], 2) ?></td>
                                <td class="p-4 text-right font-mono font-bold text-green-700 dark:text-green-400 bg-green-50 dark:bg-green-900/10">₱<?= number_format($row['labor_comp'], 2) ?></td>
                                <td class="p-4 text-right font-mono text-slate-600 dark:text-slate-400 border-l dark:border-slate-700">₱<?= number_format($row['hw_gross'], 2) ?></td>
                                <td class="p-4 text-right font-mono text-red-400">-<?= number_format($row['hw_cost'], 2) ?></td>
                                <td class="p-4 text-right font-mono font-bold text-teal-700 dark:text-teal-400 bg-teal-50 dark:bg-teal-900/10">₱<?= number_format($row['hw_profit'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>
</body>
</html>