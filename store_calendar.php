<?php
session_start();
require 'includes/db.php';

// SECURITY: MASTER ADMIN, AUDIT, OR ACCOUNTING ONLY
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'audit', 'accounting'])) { 
    header("Location: index.php"); 
    exit; 
}

if ($_SESSION['role'] === 'audit') {
    $back_link = 'audit_dashboard.php';
} elseif ($_SESSION['role'] === 'accounting') {
    $back_link = 'accounting_dashboard.php';
} else {
    $back_link = 'global_reports.php';
}

$target_store_id = $_GET['store_id'] ?? null;
if (!$target_store_id) { header("Location: " . $back_link); exit; }

$has_financial_access = in_array($_SESSION['role'], ['admin', 'accounting']);

// TIME LOGIC
date_default_timezone_set('Asia/Manila');
$m = isset($_GET['m']) ? intval($_GET['m']) : date('n');
$y = isset($_GET['y']) ? intval($_GET['y']) : date('Y');

if ($m < 1) { $m = 12; $y--; }
if ($m > 12) { $m = 1; $y++; }

$prev_m = $m - 1; $prev_y = $y;
$next_m = $m + 1; $next_y = $y;

$first_day_of_month = mktime(0, 0, 0, $m, 1, $y);
$days_in_month = date('t', $first_day_of_month);
$day_of_week_start = date('w', $first_day_of_month); 
$month_name = date('F', $first_day_of_month);
$start_date = date('Y-m-d', $first_day_of_month);
$end_date = date('Y-m-t', $first_day_of_month);

// HANDLE FORM POSTS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // GROSS PROFIT & OVERHEADS (Admin & Accounting Only)
    if ($has_financial_access) {
        if (isset($_POST['action']) && $_POST['action'] === 'update_gross_profit') {
            $gp = floatval($_POST['gross_profit']);
            $stmt = $pdo->prepare("INSERT INTO store_monthly_data (store_id, record_month, record_year, gross_profit) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE gross_profit = ?");
            $stmt->execute([$target_store_id, $m, $y, $gp, $gp]);
            header("Location: store_calendar.php?store_id=$target_store_id&m=$m&y=$y"); exit;
        }
        if (isset($_POST['action']) && $_POST['action'] === 'add_overhead') {
            $desc = $_POST['description']; $amt = floatval($_POST['amount']);
            $stmt = $pdo->prepare("INSERT INTO store_overhead_expenses (store_id, record_month, record_year, description, amount) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$target_store_id, $m, $y, $desc, $amt]);
            header("Location: store_calendar.php?store_id=$target_store_id&m=$m&y=$y"); exit;
        }
        if (isset($_POST['action']) && $_POST['action'] === 'delete_overhead') {
            $oh_id = intval($_POST['overhead_id']);
            $stmt = $pdo->prepare("DELETE FROM store_overhead_expenses WHERE id = ? AND store_id = ?");
            $stmt->execute([$oh_id, $target_store_id]);
            header("Location: store_calendar.php?store_id=$target_store_id&m=$m&y=$y"); exit;
        }
    }
    
    // GLOBAL EVENTS (Admin Only)
    if ($_SESSION['role'] === 'admin') {
        if (isset($_POST['action']) && $_POST['action'] === 'add_event') {
            $stmt = $pdo->prepare("INSERT INTO company_events (event_date, event_title, event_type, created_by) VALUES (?, ?, ?, ?)");
            $stmt->execute([$_POST['event_date'], $_POST['event_title'], $_POST['event_type'], $_SESSION['user_id']]);
            header("Location: store_calendar.php?store_id=$target_store_id&m=$m&y=$y"); exit;
        }
        if (isset($_POST['action']) && $_POST['action'] === 'delete_event') {
            $stmt = $pdo->prepare("DELETE FROM company_events WHERE id = ?");
            $stmt->execute([$_POST['event_id']]);
            header("Location: store_calendar.php?store_id=$target_store_id&m=$m&y=$y"); exit;
        }
    }
}

// FETCH STORE DETAILS
$stmt = $pdo->prepare("SELECT store_name, area FROM users WHERE id = ?");
$stmt->execute([$target_store_id]);
$store_data = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$store_data) die("Store not found.");
$store_name = $store_data['store_name'];

// FETCH MONTHLY FINANCIAL DATA (Only needed if they have financial access, but fetched here for net profit math)
$stmt_gp = $pdo->prepare("SELECT gross_profit FROM store_monthly_data WHERE store_id = ? AND record_month = ? AND record_year = ?");
$stmt_gp->execute([$target_store_id, $m, $y]);
$gp_result = $stmt_gp->fetch(PDO::FETCH_ASSOC);
$gross_profit = $gp_result ? floatval($gp_result['gross_profit']) : 0.00;

$stmt_oh = $pdo->prepare("SELECT * FROM store_overhead_expenses WHERE store_id = ? AND record_month = ? AND record_year = ? ORDER BY created_at DESC");
$stmt_oh->execute([$target_store_id, $m, $y]);
$overhead_list = $stmt_oh->fetchAll(PDO::FETCH_ASSOC);
$total_overhead = array_sum(array_column($overhead_list, 'amount'));

// FETCH REPORTS FOR CALENDAR
$stmt = $pdo->prepare("
    SELECT 
        r.id, 
        r.report_date, 
        r.no_sales,
        (r.cash_sales + r.bank_sales) as total_sales, 
        r.total_expenses,
        COALESCE((SELECT SUM(cash_labor + bank_labor + cheque_labor) FROM dsr_sales_items WHERE report_id = r.id), 0) as total_labor
    FROM dsr_reports r 
    WHERE r.store_id = ? AND r.report_date BETWEEN ? AND ?
");
$stmt->execute([$target_store_id, $start_date, $end_date]);
$reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

$reports_by_date = [];
$total_daily_expenses = 0;

foreach ($reports as $r) {
    $reports_by_date[$r['report_date']] = [
        'id' => $r['id'],
        'sales' => floatval($r['total_sales']),
        'labor' => floatval($r['total_labor']),
        'expenses' => floatval($r['total_expenses']),
        'no_sales' => $r['no_sales']
    ];
    $total_daily_expenses += floatval($r['total_expenses']);
}

$net_profit = $gross_profit - $total_daily_expenses - $total_overhead;
$today_date = date('Y-m-d');

// FETCH GLOBAL COMPANY EVENTS
$stmt_events = $pdo->prepare("SELECT * FROM company_events WHERE event_date BETWEEN ? AND ? ORDER BY event_type ASC");
$stmt_events->execute([$start_date, $end_date]);
$global_events = $stmt_events->fetchAll(PDO::FETCH_ASSOC);
$events_by_date = [];
foreach($global_events as $ev) {
    $events_by_date[$ev['event_date']][] = $ev;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($store_name) ?> - Calendar</title>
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
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="<?= $back_link ?>?m=<?= $m ?>&y=<?= $y ?>" class="bg-slate-700 hover:bg-slate-600 text-white px-4 py-1.5 rounded-lg text-sm font-bold transition shadow border border-slate-600">
                    <i class="fa-solid fa-arrow-left mr-2"></i> Back to Overview
                </a>
                <div class="w-px h-6 bg-slate-700 mx-1"></div>
                <i class="fa-solid fa-store text-xl text-blue-400"></i>
                <h1 class="font-bold text-xl tracking-wide"><?= htmlspecialchars($store_name) ?></h1>
            </div>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8 pb-20">
        
        <?php if($has_financial_access): ?>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
            <div class="bg-white p-5 rounded-xl shadow-sm border border-slate-200">
                <h3 class="text-xs font-bold text-gray-500 uppercase tracking-widest mb-2">Branch Gross Profit (<?= substr($month_name, 0, 3) ?>)</h3>
                <div class="flex items-center justify-between">
                    <span class="text-2xl font-black text-slate-800 font-mono">₱ <?= number_format($gross_profit, 2) ?></span>
                    <form method="POST" class="flex gap-2">
                        <input type="hidden" name="action" value="update_gross_profit">
                        <input type="number" step="0.01" name="gross_profit" class="border border-gray-300 rounded px-2 py-1 w-24 text-sm font-bold outline-none focus:ring-2 focus:ring-blue-500" placeholder="0.00" value="<?= $gross_profit ?>">
                        <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1 rounded text-xs font-bold shadow-sm transition">Save</button>
                    </form>
                </div>
            </div>

            <div class="bg-white p-5 rounded-xl shadow-sm border border-slate-200">
                <h3 class="text-xs font-bold text-red-500 uppercase tracking-widest mb-2">Total Deductions</h3>
                <div class="space-y-1 mb-2">
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-600">Daily Expenses:</span>
                        <span class="font-mono font-bold text-red-600">₱ <?= number_format($total_daily_expenses, 2) ?></span>
                    </div>
                    <div class="flex justify-between text-sm">
                        <span class="text-gray-600">Overhead / Fixed:</span>
                        <span class="font-mono font-bold text-red-600">₱ <?= number_format($total_overhead, 2) ?></span>
                    </div>
                </div>
            </div>

            <div class="bg-gradient-to-br from-green-50 to-emerald-50 p-5 rounded-xl shadow-sm border border-green-200 flex flex-col justify-center relative overflow-hidden">
                <h3 class="text-xs font-bold text-green-700 uppercase tracking-widest mb-1 relative z-10">Actual Net Profit</h3>
                <span class="text-3xl font-black text-green-900 font-mono relative z-10">₱ <?= number_format($net_profit, 2) ?></span>
                <i class="fa-solid fa-chart-pie absolute -right-4 -bottom-4 text-6xl text-green-100 opacity-50 z-0"></i>
            </div>
        </div>

        <div class="mb-8 bg-white p-5 rounded-xl shadow-sm border border-slate-200">
            <div class="flex justify-between items-center mb-4 border-b border-gray-100 pb-2">
                <h3 class="text-sm font-bold text-slate-800 uppercase tracking-wide"><i class="fa-solid fa-file-invoice mr-2 text-indigo-500"></i> Fixed Overhead Expenses</h3>
            </div>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div>
                    <?php if(empty($overhead_list)): ?>
                        <p class="text-sm text-gray-400 italic">No fixed overheads added for this month.</p>
                    <?php else: ?>
                        <div class="space-y-2">
                            <?php foreach($overhead_list as $oh): ?>
                            <div class="flex justify-between items-center bg-gray-50 px-3 py-2 rounded border border-gray-200">
                                <span class="text-sm font-bold text-slate-700"><?= htmlspecialchars($oh['description']) ?></span>
                                <div class="flex items-center gap-3">
                                    <span class="font-mono font-bold text-red-600 text-sm">₱ <?= number_format($oh['amount'], 2) ?></span>
                                    <form method="POST" onsubmit="return confirm('Delete this overhead expense?');">
                                        <input type="hidden" name="action" value="delete_overhead">
                                        <input type="hidden" name="overhead_id" value="<?= $oh['id'] ?>">
                                        <button type="submit" class="text-red-400 hover:text-red-600 transition"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                
                <div class="bg-indigo-50 p-4 rounded-lg border border-indigo-100">
                    <h4 class="text-xs font-bold text-indigo-800 uppercase mb-3">Add Monthly Overhead</h4>
                    <form method="POST" class="flex gap-2">
                        <input type="hidden" name="action" value="add_overhead">
                        <input type="text" name="description" placeholder="e.g. Rent, Salary, Internet" class="flex-1 border border-indigo-200 rounded px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-indigo-400" required>
                        <input type="number" step="0.01" name="amount" placeholder="Amount" class="w-32 border border-indigo-200 rounded px-3 py-2 text-sm font-mono outline-none focus:ring-2 focus:ring-indigo-400" required>
                        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded text-sm font-bold shadow transition"><i class="fa-solid fa-plus"></i></button>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="flex justify-between items-center mb-6 bg-white p-4 rounded-xl shadow-sm border border-slate-200">
            <div class="flex items-center gap-4">
                <a href="?store_id=<?= $target_store_id ?>&m=<?= $prev_m ?>&y=<?= $prev_y ?>" class="bg-slate-100 hover:bg-slate-200 text-slate-700 px-3 py-2 rounded-lg transition"><i class="fa-solid fa-chevron-left"></i></a>
                <h2 class="text-2xl font-bold text-slate-800 w-48 text-center"><?= $month_name ?> <?= $y ?></h2>
                <a href="?store_id=<?= $target_store_id ?>&m=<?= $next_m ?>&y=<?= $next_y ?>" class="bg-slate-100 hover:bg-slate-200 text-slate-700 px-3 py-2 rounded-lg transition"><i class="fa-solid fa-chevron-right"></i></a>
            </div>
            <div class="flex items-center">
                <a href="?store_id=<?= $target_store_id ?>&m=<?= date('n') ?>&y=<?= date('Y') ?>" class="text-sm font-bold text-blue-600 hover:underline bg-blue-50 px-4 py-2 rounded-lg"><i class="fa-solid fa-calendar-day mr-1"></i> Current Month</a>
                
                <?php if($_SESSION['role'] === 'admin'): ?>
                <button onclick="document.getElementById('eventModal').classList.remove('hidden'); document.getElementById('eventModal').classList.add('flex');" class="ml-4 bg-fuchsia-600 hover:bg-fuchsia-700 text-white px-4 py-2 rounded-lg text-sm font-bold transition shadow-sm">
                    <i class="fa-solid fa-calendar-plus mr-1"></i> Add Global Event
                </button>
                <?php endif; ?>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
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

                    // EVENT BADGES
                    if (isset($events_by_date[$current_date])) {
                        echo "<div class='mb-2 space-y-1'>";
                        foreach($events_by_date[$current_date] as $ev) {
                            if ($ev['event_type'] == 'Holiday') { 
                                $color = 'bg-orange-50 text-orange-700 border-orange-200'; $icon = 'fa-umbrella-beach'; 
                            } elseif ($ev['event_type'] == 'Birthday') { 
                                $color = 'bg-fuchsia-50 text-fuchsia-700 border-fuchsia-200'; $icon = 'fa-cake-candles'; 
                            } else { 
                                $color = 'bg-indigo-50 text-indigo-700 border-indigo-200'; $icon = 'fa-calendar-day'; 
                            }
                            
                            echo "<div class='text-[9px] font-bold px-1.5 py-0.5 rounded border flex justify-between items-center {$color}'>";
                            echo "<span class='truncate'><i class='fa-solid {$icon} w-3 text-center mr-1'></i> " . htmlspecialchars($ev['event_title']) . "</span>";
                            
                            if ($_SESSION['role'] === 'admin') {
                                echo "<form method='POST' class='inline m-0 p-0' onsubmit=\"return confirm('Delete this global event?');\">
                                        <input type='hidden' name='action' value='delete_event'>
                                        <input type='hidden' name='event_id' value='{$ev['id']}'>
                                        <button type='submit' class='text-gray-400 hover:text-red-600 ml-2'><i class='fa-solid fa-times'></i></button>
                                      </form>";
                            }
                            echo "</div>";
                        }
                        echo "</div>";
                    }

                    if ($has_data) {
                        echo "<div class='flex flex-col gap-1 mt-auto w-full'>";
                        if ($is_no_sales) {
                            echo "<div class='bg-gray-100 border border-gray-300 text-gray-500 text-[9px] font-black px-1.5 py-1 rounded text-center shadow-sm uppercase tracking-widest'>No Sales</div>";
                        } elseif ($sales > 0) {
                            echo "<div class='bg-green-50 border border-green-200 text-green-700 text-[10px] font-bold px-1.5 py-1 rounded flex justify-between items-center shadow-sm'><span>Sales:</span> <span class='font-mono'>₱" . number_format($sales, 2) . "</span></div>";
                        }
                        
                        if ($expenses > 0) {
                            echo "<div class='bg-red-50 border border-red-200 text-red-600 text-[10px] font-bold px-1.5 py-1 rounded flex justify-between items-center shadow-sm'><span>Exp:</span> <span class='font-mono'>₱" . number_format($expenses, 2) . "</span></div>";
                        }
                        echo "</div>";
                    }
                    echo "<div class='w-full mt-2 empty:hidden'></div></a>";
                }

                $total_cells = $day_of_week_start + $days_in_month;
                $remainder = $total_cells % 7;
                if ($remainder > 0) {
                    for ($i = 0; $i < (7 - $remainder); $i++) echo '<div class="calendar-cell empty"></div>';
                }
                ?>
            </div>
        </div>

    </div>

    <?php if($_SESSION['role'] === 'admin'): ?>
    <div id="eventModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[400px] animate-fade-in relative border-t-4 border-fuchsia-600">
            <button onclick="document.getElementById('eventModal').classList.add('hidden'); document.getElementById('eventModal').classList.remove('flex');" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-lg"></i></button>
            <h3 class="text-xl font-black mb-1 text-slate-800"><i class="fa-solid fa-calendar-plus text-fuchsia-600 mr-2"></i>Global Calendar Event</h3>
            <p class="text-xs text-slate-500 mb-6 border-b pb-4">Add a holiday or birthday. This will show up on EVERY branch's calendar immediately.</p>
            
            <form method="POST">
                <input type="hidden" name="action" value="add_event">
                
                <div class="mb-4">
                    <label class="block text-xs font-bold text-slate-700 uppercase tracking-wide mb-1">Event Date</label>
                    <input type="date" name="event_date" class="w-full border border-slate-300 rounded-lg p-2 text-sm font-bold text-slate-700 outline-none" required>
                </div>
                
                <div class="mb-4">
                    <label class="block text-xs font-bold text-slate-700 uppercase tracking-wide mb-1">Event Type</label>
                    <select name="event_type" class="w-full border border-slate-300 rounded-lg p-2 text-sm font-bold text-slate-700 outline-none" required>
                        <option value="Holiday">🌴 Public Holiday</option>
                        <option value="Birthday">🎂 Birthday</option>
                        <option value="Event">🏢 Company Event</option>
                    </select>
                </div>

                <div class="mb-6">
                    <label class="block text-xs font-bold text-slate-700 uppercase tracking-wide mb-1">Event Title</label>
                    <input type="text" name="event_title" class="w-full border border-slate-300 rounded-lg p-2 text-sm outline-none" placeholder="e.g., Holy Week, Boss Marc's Birthday" required maxlength="50">
                </div>

                <button type="submit" class="w-full bg-fuchsia-600 hover:bg-fuchsia-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition">Publish Event</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

</body>
</html>