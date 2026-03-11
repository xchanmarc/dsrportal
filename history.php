<?php
session_start();
require 'includes/db.php';

// Security Check
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

$store_id = $_SESSION['user_id'];
$filter_month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');

// --- FETCH REPORTS ---
$stmt = $pdo->prepare("
    SELECT * FROM dsr_reports 
    WHERE store_id = ? 
    AND DATE_FORMAT(report_date, '%Y-%m') = ? 
    ORDER BY report_date DESC
");
$stmt->execute([$store_id, $filter_month]);
$reports = $stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Report History</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-slate-50 text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-4 flex justify-between items-center">
            <div class="flex items-center gap-3">
                <a href="dashboard.php" class="text-slate-400 hover:text-white transition"><i class="fa-solid fa-arrow-left mr-2"></i> Dashboard</a>
                <h1 class="font-bold text-lg"><i class="fa-solid fa-clock-rotate-left mr-2 text-blue-400"></i>History</h1>
            </div>
            <a href="logout.php" class="text-red-400 hover:text-red-300 text-sm">Logout</a>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8">

        <div class="flex justify-between items-center mb-6 bg-white p-4 rounded-xl shadow-sm border border-slate-200">
            <div>
                <h2 class="font-bold text-xl text-slate-800">Submission Logs</h2>
                <p class="text-sm text-slate-500">View past daily reports</p>
            </div>
            <form method="GET" class="flex items-center gap-2">
                <label class="text-xs font-bold text-slate-500 uppercase">Select Month:</label>
                <input type="month" name="month" value="<?= $filter_month ?>" onchange="this.form.submit()" class="border border-slate-300 rounded px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:border-blue-500">
            </form>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <table class="w-full text-left border-collapse">
                <thead class="bg-slate-100 text-slate-500 text-xs uppercase font-bold">
                    <tr>
                        <th class="p-4 border-b">Date</th>
                        <th class="p-4 border-b text-right">Cash Sales</th>
                        <th class="p-4 border-b text-right">Bank / GCash</th>
                        <th class="p-4 border-b text-right">Total Sales</th>
                        <th class="p-4 border-b text-right">Expenses</th>
                        <th class="p-4 border-b text-right">Net Remit</th>
                        <th class="p-4 border-b text-center">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-sm">
                    <?php if (empty($reports)): ?>
                        <tr>
                            <td colspan="7" class="p-8 text-center text-slate-400 italic">
                                No reports found for <?= date('F Y', strtotime($filter_month)) ?>.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($reports as $row): 
                            $total_sales = $row['cash_sales'] + $row['bank_sales'];
                        ?>
                        <tr class="hover:bg-slate-50 transition">
                            <td class="p-4">
                                <span class="font-bold text-slate-700 block"><?= date('M d, Y', strtotime($row['report_date'])) ?></span>
                                <span class="text-xs text-slate-400"><?= date('l', strtotime($row['report_date'])) ?></span>
                            </td>
                            
                            <td class="p-4 text-right font-mono text-slate-600">
                                <?= number_format($row['cash_sales'], 2) ?>
                            </td>

                            <td class="p-4 text-right font-mono text-blue-600">
                                <?= number_format($row['bank_sales'], 2) ?>
                            </td>

                            <td class="p-4 text-right font-mono font-bold text-slate-800 bg-slate-50">
                                <?= number_format($total_sales, 2) ?>
                            </td>

                            <td class="p-4 text-right font-mono text-orange-600">
                                <?= number_format($row['total_expenses'], 2) ?>
                            </td>

                            <td class="p-4 text-right font-mono font-bold text-green-700">
                                ₱<?= number_format($row['net_remittance'], 2) ?>
                            </td>

                            <td class="p-4 text-center">
                                <a href="daily_report.php?id=<?= $row['id'] ?>&view=1" 
                                   class="inline-flex items-center justify-center bg-blue-100 hover:bg-blue-200 text-blue-700 w-8 h-8 rounded-full transition" 
                                   title="View Report">
                                    <i class="fa-solid fa-eye"></i>
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

    </div>

</body>
</html>