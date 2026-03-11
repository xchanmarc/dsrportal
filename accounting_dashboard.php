<?php
session_start();
require 'includes/db.php';

// SECURITY: ACCOUNTING OR ADMIN ONLY
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'accounting'])) { 
    header("Location: index.php"); 
    exit; 
}

// 1. FETCH ALL STORES & CATEGORIES FOR FILTERS
$stores = $pdo->query("SELECT id, store_name, area FROM users WHERE role = 'store' ORDER BY area ASC, store_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$all_categories = $pdo->query("SELECT DISTINCT category FROM dsr_expenses WHERE category IS NOT NULL AND category != '' ORDER BY category ASC")->fetchAll(PDO::FETCH_COLUMN);

// 2. SETUP FILTERS
date_default_timezone_set('Asia/Manila');
$start_date = $_GET['start_date'] ?? date('Y-m-01'); // Default to 1st of current month
$end_date = $_GET['end_date'] ?? date('Y-m-t');      // Default to end of current month
$filter_store = $_GET['store_id'] ?? 'all';
$filter_source = $_GET['source'] ?? 'all';
$filter_category = $_GET['category'] ?? 'all';

// 3. BUILD EXPENSE QUERY
$sql = "
    SELECT 
        e.*, 
        r.report_date, 
        u.store_name 
    FROM dsr_expenses e
    JOIN dsr_reports r ON e.report_id = r.id
    JOIN users u ON r.store_id = u.id
    WHERE r.report_date BETWEEN :start AND :end
";

$params = [
    ':start' => $start_date,
    ':end' => $end_date
];

if ($filter_store !== 'all') {
    $sql .= " AND r.store_id = :store";
    $params[':store'] = $filter_store;
}

if ($filter_source !== 'all') {
    $sql .= " AND e.payment_source = :source";
    $params[':source'] = $filter_source;
}

if ($filter_category !== 'all') {
    $sql .= " AND e.category = :category";
    $params[':category'] = $filter_category;
}

$sql .= " ORDER BY r.report_date DESC, e.amount DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 4. DATA AGGREGATION FOR CHARTS & KPIs
$total_expenses = 0;
$ho_paid_total = 0;
$cash_paid_total = 0;

$category_data = [];
$store_data = [];

foreach ($expenses as $ex) {
    $amt = floatval($ex['amount']);
    $total_expenses += $amt;
    
    if ($ex['payment_source'] === 'Head Office' || $ex['payment_source'] === 'Head Office (GCash)') {
        $ho_paid_total += $amt;
    } else {
        $cash_paid_total += $amt;
    }

    // Aggregate by Category
    $cat = $ex['category'] ?: 'Uncategorized';
    if (!isset($category_data[$cat])) $category_data[$cat] = 0;
    $category_data[$cat] += $amt;

    // Aggregate by Store
    $store = $ex['store_name'];
    if (!isset($store_data[$store])) $store_data[$store] = 0;
    $store_data[$store] += $amt;
}

// Sort arrays for charts
arsort($category_data);
arsort($store_data);

// Top KPIs
$top_category = !empty($category_data) ? array_key_first($category_data) : 'N/A';
$top_store = !empty($store_data) ? array_key_first($store_data) : 'N/A';

// Prepare Chart.js JSON arrays
$chart_cat_labels = json_encode(array_keys($category_data));
$chart_cat_values = json_encode(array_values($category_data));

// Get top 10 stores for the bar chart
$top_10_stores = array_slice($store_data, 0, 10, true);
$chart_store_labels = json_encode(array_keys($top_10_stores));
$chart_store_values = json_encode(array_values($top_10_stores));

// ==========================================
// 5. FETCH DYNAMIC LEADERBOARDS 
// ==========================================

// Item Sales Leaderboard
$lb_sql = "
    SELECT UPPER(TRIM(si.sales_agent)) as agent_name, u.store_name, SUM(si.cash_item + si.bank_item + si.cheque_item) as total_item_sales
    FROM dsr_sales_items si 
    JOIN dsr_reports r ON si.report_id = r.id 
    JOIN users u ON r.store_id = u.id
    WHERE r.report_date BETWEEN ? AND ? 
      AND si.status NOT IN ('Cancelled', 'Advanced') 
      AND si.sales_agent IS NOT NULL 
      AND TRIM(si.sales_agent) != ''
";
$lb_params = [$start_date, $end_date];
if ($filter_store !== 'all') { $lb_sql .= " AND r.store_id = ?"; $lb_params[] = $filter_store; }
$lb_sql .= " GROUP BY agent_name, u.store_name ORDER BY total_item_sales DESC";

$stmt_leaderboard = $pdo->prepare($lb_sql);
$stmt_leaderboard->execute($lb_params);
$agent_leaderboard = $stmt_leaderboard->fetchAll(PDO::FETCH_ASSOC);

// Commission Earnings Leaderboard
$comm_sql = "
    SELECT UPPER(TRIM(e.payee)) as agent_name, u.store_name, SUM(e.amount) as total_commission
    FROM dsr_expenses e 
    JOIN dsr_reports r ON e.report_id = r.id 
    JOIN users u ON r.store_id = u.id
    WHERE e.category = 'Commission' 
      AND e.description = 'Sales Agent Commission' 
      AND r.report_date BETWEEN ? AND ?
";
$comm_params = [$start_date, $end_date];
if ($filter_store !== 'all') { $comm_sql .= " AND r.store_id = ?"; $comm_params[] = $filter_store; }
$comm_sql .= " GROUP BY agent_name, u.store_name ORDER BY total_commission DESC";

$stmt_comm_leaderboard = $pdo->prepare($comm_sql);
$stmt_comm_leaderboard->execute($comm_params);
$comm_leaderboard = $stmt_comm_leaderboard->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Accounting Analytics Hub</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f1f5f9; }
        .animate-fade-in { animation: fadeIn 0.3s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        /* Custom scrollbars */
        .table-scroll::-webkit-scrollbar, .lb-scroll::-webkit-scrollbar { width: 6px; height: 6px; }
        .table-scroll::-webkit-scrollbar-track, .lb-scroll::-webkit-scrollbar-track { background: #f1f1f1; border-radius: 4px; }
        .table-scroll::-webkit-scrollbar-thumb, .lb-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        .table-scroll::-webkit-scrollbar-thumb:hover, .lb-scroll::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-[98%] mx-auto px-4 py-3 flex justify-between items-center">
            
            <div class="flex items-center gap-4">
                <i class="fa-solid fa-chart-pie text-xl text-emerald-400"></i>
                <h1 class="font-bold text-xl tracking-wide">Accounting Analytics</h1>
            </div>

            <div class="flex items-center gap-4">
                <div class="relative group">
                    <button class="bg-emerald-600 hover:bg-emerald-500 text-white px-4 py-2 rounded-lg text-sm font-bold transition shadow flex items-center border border-emerald-700">
                        <i class="fa-solid fa-calendar-days mr-2"></i> Branch Calendars & Gross Profit <i class="fa-solid fa-chevron-down ml-2 text-[10px]"></i>
                    </button>
                    <div class="absolute right-0 mt-2 w-64 bg-white rounded-lg shadow-xl opacity-0 invisible group-hover:opacity-100 group-hover:visible transition-all duration-200 z-50 border border-slate-200 max-h-[70vh] overflow-y-auto">
                        <div class="p-2 text-[10px] font-black text-slate-400 uppercase tracking-widest bg-slate-50 border-b border-slate-100">Select Branch to Manage</div>
                        <?php foreach($stores as $s): ?>
                            <a href="store_calendar.php?store_id=<?= $s['id'] ?>" class="block px-4 py-2 text-sm text-slate-700 hover:bg-emerald-50 hover:text-emerald-700 font-bold border-b border-slate-50 last:border-0 transition">
                                <?= htmlspecialchars($s['store_name']) ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="w-px h-6 bg-slate-700 mx-2"></div>
                <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket mr-1"></i> Logout</a>
            </div>
        </div>
    </nav>

    <div class="max-w-[98%] mx-auto px-4 py-8 pb-20">

        <div class="bg-white p-5 rounded-xl shadow-sm border border-slate-200 mb-6">
            <h2 class="font-bold text-slate-800 mb-4 flex items-center gap-2"><i class="fa-solid fa-filter text-emerald-500"></i> Global Filters (Applies to Expenses & Leaderboards)</h2>
            <form method="GET" class="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-6 gap-4 items-end">
                
                <div>
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Start Date</label>
                    <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-emerald-400 outline-none font-bold text-slate-700">
                </div>
                
                <div>
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">End Date</label>
                    <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-emerald-400 outline-none font-bold text-slate-700">
                </div>

                <div>
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Branch</label>
                    <select name="store_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-emerald-400">
                        <option value="all">All Branches</option>
                        <?php foreach($stores as $s): ?>
                            <option value="<?= $s['id'] ?>" <?= $filter_store == $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['store_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Category (Expense)</label>
                    <select name="category" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-emerald-400">
                        <option value="all" <?= $filter_category == 'all' ? 'selected' : '' ?>>All Categories</option>
                        <?php foreach($all_categories as $cat): ?>
                            <option value="<?= htmlspecialchars($cat) ?>" <?= $filter_category == $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Payment Source</label>
                    <select name="source" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-emerald-400">
                        <option value="all" <?= $filter_source == 'all' ? 'selected' : '' ?>>All Sources</option>
                        <option value="Petty Cash" <?= $filter_source == 'Petty Cash' ? 'selected' : '' ?>>Petty Cash</option>
                        <option value="Cash Sales" <?= $filter_source == 'Cash Sales' ? 'selected' : '' ?>>Cash Sales</option>
                        <option value="Head Office" <?= ($filter_source == 'Head Office' || $filter_source == 'Head Office (GCash)') ? 'selected' : '' ?>>Head Office (GCash)</option>
                    </select>
                </div>

                <div class="flex gap-2">
                    <button type="submit" class="flex-1 bg-emerald-600 hover:bg-emerald-700 text-white font-bold py-2 rounded-lg shadow transition"><i class="fa-solid fa-rotate mr-1"></i> Update</button>
                    <a href="accounting_dashboard.php" class="flex-none bg-gray-200 hover:bg-gray-300 text-gray-700 font-bold py-2 px-4 rounded-lg transition" title="Clear Filters"><i class="fa-solid fa-eraser"></i></a>
                </div>

            </form>
        </div>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-6">
            <div class="bg-white p-4 rounded-xl shadow-sm border border-slate-200 flex flex-col justify-center">
                <p class="text-[10px] text-gray-500 font-bold uppercase tracking-widest mb-1">Total Filtered Expenses</p>
                <p class="text-2xl font-black text-slate-800 font-mono">₱<?= number_format($total_expenses, 2) ?></p>
            </div>
            
            <div class="bg-gradient-to-br from-purple-50 to-fuchsia-50 p-4 rounded-xl shadow-sm border border-purple-200 flex flex-col justify-center">
                <p class="text-[10px] text-purple-700 font-bold uppercase tracking-widest mb-1">Head Office Paid (GCash)</p>
                <p class="text-2xl font-black text-purple-900 font-mono">₱<?= number_format($ho_paid_total, 2) ?></p>
            </div>

            <div class="bg-gradient-to-br from-orange-50 to-amber-50 p-4 rounded-xl shadow-sm border border-orange-200 flex flex-col justify-center">
                <p class="text-[10px] text-orange-700 font-bold uppercase tracking-widest mb-1">Store Paid (Petty Cash/Sales)</p>
                <p class="text-2xl font-black text-orange-900 font-mono">₱<?= number_format($cash_paid_total, 2) ?></p>
            </div>

            <div class="bg-white p-4 rounded-xl shadow-sm border border-slate-200 flex flex-col justify-center">
                <p class="text-[10px] text-gray-500 font-bold uppercase tracking-widest mb-1">Highest Spending Branch</p>
                <p class="text-lg font-black text-emerald-600 uppercase tracking-wide truncate" title="<?= $top_store ?>"><?= htmlspecialchars($top_store) ?></p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
            <div class="bg-white p-5 rounded-xl shadow-sm border border-slate-200 lg:col-span-1">
                <h3 class="font-bold text-slate-800 text-sm uppercase tracking-wide mb-4 border-b border-gray-100 pb-2"><i class="fa-solid fa-chart-pie text-emerald-500 mr-2"></i> Expenses by Category</h3>
                <div class="relative h-64 w-full">
                    <canvas id="categoryChart"></canvas>
                </div>
            </div>

            <div class="bg-white p-5 rounded-xl shadow-sm border border-slate-200 lg:col-span-2">
                <h3 class="font-bold text-slate-800 text-sm uppercase tracking-wide mb-4 border-b border-gray-100 pb-2"><i class="fa-solid fa-chart-column text-blue-500 mr-2"></i> Top 10 Spending Branches</h3>
                <div class="relative h-64 w-full">
                    <canvas id="storeChart"></canvas>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
            
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden flex flex-col h-[400px]">
                <div class="bg-gradient-to-r from-amber-100 to-amber-50 px-5 py-4 border-b border-amber-200 flex justify-between items-center shrink-0">
                    <h2 class="font-black text-amber-900 uppercase tracking-wide text-sm flex items-center gap-2">
                        <i class="fa-solid fa-trophy text-amber-500 text-lg"></i> Top Agents (By Item Sales)
                    </h2>
                </div>
                <div class="overflow-y-auto flex-grow lb-scroll">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 text-[10px] text-slate-500 uppercase font-bold tracking-wider sticky top-0 shadow-sm z-10">
                            <tr>
                                <th class="p-4 border-b w-16 text-center">Rank</th>
                                <th class="p-4 border-b">Sales Agent</th>
                                <th class="p-4 border-b text-right">Total Item Sales</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php if(empty($agent_leaderboard)): ?>
                                <tr><td colspan="3" class="p-8 text-center text-gray-400 italic">No sales data available.</td></tr>
                            <?php else: ?>
                                <?php $rank = 1; foreach($agent_leaderboard as $ag): 
                                    $medal = ''; $row_bg = 'hover:bg-slate-50';
                                    if ($rank == 1) { $medal = '<i class="fa-solid fa-medal text-yellow-400 text-xl drop-shadow-sm"></i>'; $row_bg = 'bg-yellow-50/50 hover:bg-yellow-50'; } 
                                    elseif ($rank == 2) { $medal = '<i class="fa-solid fa-medal text-slate-400 text-lg drop-shadow-sm"></i>'; $row_bg = 'bg-slate-50/50 hover:bg-slate-100'; } 
                                    elseif ($rank == 3) { $medal = '<i class="fa-solid fa-medal text-amber-600 text-base drop-shadow-sm"></i>'; $row_bg = 'bg-amber-50/30 hover:bg-amber-50'; } 
                                    else { $medal = '<span class="font-bold text-gray-400">#'.$rank.'</span>'; }
                                ?>
                                <tr class="<?= $row_bg ?> transition">
                                    <td class="p-4 text-center align-middle"><?= $medal ?></td>
                                    <td class="p-4 align-middle">
                                        <div class="font-black text-slate-800 uppercase tracking-wide"><?= htmlspecialchars($ag['agent_name']) ?></div>
                                        <div class="text-[10px] font-bold text-blue-600 uppercase tracking-wider mt-0.5"><?= htmlspecialchars($ag['store_name']) ?></div>
                                    </td>
                                    <td class="p-4 text-right align-middle font-mono font-black text-slate-800 text-lg">₱<?= number_format($ag['total_item_sales'], 2) ?></td>
                                </tr>
                                <?php $rank++; endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden flex flex-col h-[400px]">
                <div class="bg-gradient-to-r from-emerald-100 to-emerald-50 px-5 py-4 border-b border-emerald-200 flex justify-between items-center shrink-0">
                    <h2 class="font-black text-emerald-900 uppercase tracking-wide text-sm flex items-center gap-2">
                        <i class="fa-solid fa-hand-holding-dollar text-emerald-500 text-lg"></i> Top Agents (By Commission)
                    </h2>
                </div>
                <div class="overflow-y-auto flex-grow lb-scroll">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 text-[10px] text-slate-500 uppercase font-bold tracking-wider sticky top-0 shadow-sm z-10">
                            <tr>
                                <th class="p-4 border-b w-16 text-center">Rank</th>
                                <th class="p-4 border-b">Sales Agent</th>
                                <th class="p-4 border-b text-right">Commission Earned</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <?php if(empty($comm_leaderboard)): ?>
                                <tr><td colspan="3" class="p-8 text-center text-gray-400 italic">No commission data available.</td></tr>
                            <?php else: ?>
                                <?php $rank = 1; foreach($comm_leaderboard as $ag): 
                                    $medal = ''; $row_bg = 'hover:bg-slate-50';
                                    if ($rank == 1) { $medal = '<i class="fa-solid fa-medal text-yellow-400 text-xl drop-shadow-sm"></i>'; $row_bg = 'bg-green-50/50 hover:bg-green-50'; } 
                                    elseif ($rank == 2) { $medal = '<i class="fa-solid fa-medal text-slate-400 text-lg drop-shadow-sm"></i>'; $row_bg = 'bg-slate-50/50 hover:bg-slate-100'; } 
                                    elseif ($rank == 3) { $medal = '<i class="fa-solid fa-medal text-amber-600 text-base drop-shadow-sm"></i>'; $row_bg = 'bg-amber-50/30 hover:bg-amber-50'; } 
                                    else { $medal = '<span class="font-bold text-gray-400">#'.$rank.'</span>'; }
                                ?>
                                <tr class="<?= $row_bg ?> transition">
                                    <td class="p-4 text-center align-middle"><?= $medal ?></td>
                                    <td class="p-4 align-middle">
                                        <div class="font-black text-slate-800 uppercase tracking-wide"><?= htmlspecialchars($ag['agent_name']) ?></div>
                                        <div class="text-[10px] font-bold text-emerald-600 uppercase tracking-wider mt-0.5"><?= htmlspecialchars($ag['store_name']) ?></div>
                                    </td>
                                    <td class="p-4 text-right align-middle font-mono font-black text-emerald-700 text-lg">₱<?= number_format($ag['total_commission'], 2) ?></td>
                                </tr>
                                <?php $rank++; endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="bg-slate-50 px-5 py-4 border-b border-slate-200 flex justify-between items-center">
                <h2 class="font-bold text-slate-800 uppercase tracking-wide text-sm flex items-center gap-2">
                    <i class="fa-solid fa-table-list text-slate-500"></i> Detailed Expense Log (<?= count($expenses) ?> records)
                </h2>
                <button onclick="exportTableToCSV('expense_report.csv')" class="bg-slate-800 hover:bg-slate-700 text-white px-4 py-1.5 rounded text-xs font-bold transition shadow flex items-center gap-2">
                    <i class="fa-solid fa-file-csv"></i> Export CSV
                </button>
            </div>
            
            <div class="overflow-x-auto max-h-[600px] table-scroll">
                <table class="w-full text-left text-sm" id="expenseTable">
                    <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-black tracking-wider sticky top-0 shadow-sm z-10">
                        <tr>
                            <th class="p-3 border-b border-slate-200 w-32">Date</th>
                            <th class="p-3 border-b border-slate-200">Branch</th>
                            <th class="p-3 border-b border-slate-200 w-32">Category</th>
                            <th class="p-3 border-b border-slate-200">Payee / Description</th>
                            <th class="p-3 border-b border-slate-200 w-48">Source</th>
                            <th class="p-3 border-b border-slate-200 text-right w-32">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if(empty($expenses)): ?>
                            <tr><td colspan="6" class="p-8 text-center text-gray-400 italic">No expenses found for this criteria.</td></tr>
                        <?php else: ?>
                            <?php foreach($expenses as $ex): ?>
                                <?php 
                                    $src = $ex['payment_source'];
                                    $src_badge = 'bg-gray-100 text-gray-700';
                                    if ($src == 'Petty Cash' || $src == 'Store Cash') $src_badge = 'bg-orange-100 text-orange-800 border-orange-200';
                                    elseif ($src == 'Cash Sales') $src_badge = 'bg-blue-100 text-blue-800 border-blue-200';
                                    elseif ($src == 'Head Office' || $src == 'Head Office (GCash)') $src_badge = 'bg-purple-100 text-purple-800 border-purple-200';
                                    
                                    // Combine payee and description/remarks for a cleaner view
                                    $desc_details = "<strong>" . htmlspecialchars($ex['payee']) . "</strong>";
                                    if (!empty($ex['description'])) $desc_details .= " - " . htmlspecialchars($ex['description']);
                                    if (!empty($ex['remarks'])) $desc_details .= " <em>(" . htmlspecialchars($ex['remarks']) . ")</em>";
                                ?>
                                <tr class="hover:bg-slate-50 transition">
                                    <td class="p-3 align-top text-xs font-mono text-gray-600 border-r border-gray-50"><?= date('M d, Y', strtotime($ex['report_date'])) ?></td>
                                    <td class="p-3 align-top font-bold text-slate-800 uppercase text-xs border-r border-gray-50"><?= htmlspecialchars($ex['store_name']) ?></td>
                                    <td class="p-3 align-top text-xs font-bold text-slate-600 border-r border-gray-50"><?= htmlspecialchars($ex['category']) ?></td>
                                    <td class="p-3 align-top text-xs text-gray-700 border-r border-gray-50"><?= $desc_details ?></td>
                                    <td class="p-3 align-top border-r border-gray-50">
                                        <span class="text-[9px] font-black uppercase tracking-widest px-2 py-1 rounded border <?= $src_badge ?> block text-center">
                                            <?= htmlspecialchars($src ?: 'Petty Cash') ?>
                                        </span>
                                    </td>
                                    <td class="p-3 align-top text-right font-mono font-black text-slate-800 text-sm">₱<?= number_format($ex['amount'], 2) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <tfoot class="bg-slate-100 font-bold sticky bottom-0 border-t-2 border-slate-300">
                        <tr>
                            <td colspan="5" class="p-3 text-right uppercase text-xs text-slate-600">Total Filtered Amount:</td>
                            <td class="p-3 text-right font-mono text-lg text-emerald-700 bg-emerald-50">₱<?= number_format($total_expenses, 2) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

    </div>

    <script>
        // Category Doughnut Chart
        const catCtx = document.getElementById('categoryChart').getContext('2d');
        const categoryChart = new Chart(catCtx, {
            type: 'doughnut',
            data: {
                labels: <?= $chart_cat_labels ?>,
                datasets: [{
                    data: <?= $chart_cat_values ?>,
                    backgroundColor: [
                        '#10b981', '#3b82f6', '#f59e0b', '#8b5cf6', '#ef4444', 
                        '#14b8a6', '#6366f1', '#f97316', '#ec4899', '#64748b'
                    ],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'right', labels: { boxWidth: 12, font: { size: 10 } } }
                }
            }
        });

        // Store Bar Chart
        const storeCtx = document.getElementById('storeChart').getContext('2d');
        const storeChart = new Chart(storeCtx, {
            type: 'bar',
            data: {
                labels: <?= $chart_store_labels ?>,
                datasets: [{
                    label: 'Total Expenses (₱)',
                    data: <?= $chart_store_values ?>,
                    backgroundColor: '#3b82f6',
                    borderRadius: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: {
                    y: { beginAtZero: true, ticks: { font: { size: 10 } } },
                    x: { ticks: { font: { size: 9 }, maxRotation: 45, minRotation: 45 } }
                },
                plugins: {
                    legend: { display: false }
                }
            }
        });

        // CSV Export Function
        function exportTableToCSV(filename) {
            const table = document.getElementById("expenseTable");
            let csv = [];
            
            // Get headers (exclude html tags)
            let headers = [];
            const ths = table.querySelectorAll("thead th");
            for (let i = 0; i < ths.length; i++) {
                headers.push('"' + ths[i].innerText.replace(/"/g, '""') + '"');
            }
            csv.push(headers.join(","));
            
            // Get rows
            const rows = table.querySelectorAll("tbody tr");
            for (let i = 0; i < rows.length; i++) {
                let row = [], cols = rows[i].querySelectorAll("td");
                if(cols.length === 1) continue; // Skip empty message row
                
                for (let j = 0; j < cols.length; j++) {
                    // Clean up text (remove ₱ and excessive spaces)
                    let text = cols[j].innerText.replace(/₱/g, '').replace(/\n/g, ' ').replace(/"/g, '""').trim();
                    row.push('"' + text + '"');
                }
                csv.push(row.join(","));
            }

            // Download
            const csvFile = new Blob([csv.join("\n")], {type: "text/csv"});
            const downloadLink = document.createElement("a");
            downloadLink.download = filename;
            downloadLink.href = window.URL.createObjectURL(csvFile);
            downloadLink.style.display = "none";
            document.body.appendChild(downloadLink);
            downloadLink.click();
            document.body.removeChild(downloadLink);
        }
    </script>
</body>
</html>