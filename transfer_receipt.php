<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

$ids_string = $_GET['ids'] ?? '';
if (!$ids_string) die("No transactions selected.");

$ids_array = explode(',', $ids_string);
$placeholders = str_repeat('?,', count($ids_array) - 1) . '?';
$store_id = $_SESSION['user_id'];

// Fetch Transactions
$sql = "
    SELECT 
        si.*, 
        (si.cash_item + si.cash_labor + si.cash_material) as total_cash,
        origin_store.store_name as sender_name,
        r.report_date
    FROM dsr_sales_items si
    JOIN dsr_reports r ON si.report_id = r.id
    JOIN users origin_store ON r.store_id = origin_store.id
    WHERE si.id IN ($placeholders) AND si.receiving_store_id = ?
    ORDER BY r.report_date DESC, si.sales_invoice ASC
";

$params = array_merge($ids_array, [$store_id]);
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($items)) die("No records found.");

$total_remittance = 0;
foreach($items as $item) $total_remittance += $item['total_cash'];

$report_date = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Transfer Remittance Report</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: 'Courier New', Courier, monospace; background: #f3f4f6; } /* Receipt Style Font */
        @media print {
            body { background: white; -webkit-print-color-adjust: exact; }
            .no-print { display: none; }
            .shadow-lg { box-shadow: none; }
            .border { border: 1px solid #000; }
        }
    </style>
</head>
<body class="p-8 flex flex-col items-center min-h-screen">

    <div class="bg-white p-8 w-full max-w-[800px] shadow-lg border border-gray-300">
        
        <div class="text-center border-b-2 border-black pb-4 mb-6">
            <h1 class="text-3xl font-bold uppercase tracking-widest">Remittance Report</h1>
            <p class="text-sm uppercase mt-1">Inter-Branch Cash Transfer</p>
            <p class="text-xs text-gray-500 mt-2">Date Generated: <?= date('F d, Y h:i A') ?></p>
        </div>

        <div class="flex justify-between mb-6 text-sm">
            <div>
                <span class="block font-bold text-gray-500 uppercase text-xs">Received By (Store):</span>
                <span class="font-bold text-lg"><?= htmlspecialchars($_SESSION['store_name']) ?></span>
            </div>
            <div class="text-right">
                <span class="block font-bold text-gray-500 uppercase text-xs">Total Items:</span>
                <span class="font-bold text-lg"><?= count($items) ?></span>
            </div>
        </div>

        <table class="w-full text-left text-xs border border-black mb-6">
            <thead class="bg-gray-100 border-b border-black font-bold uppercase">
                <tr>
                    <th class="p-2 border-r border-black">Date</th>
                    <th class="p-2 border-r border-black">From</th>
                    <th class="p-2 border-r border-black">SI #</th>
                    <th class="p-2 border-r border-black">Client / Item</th>
                    <th class="p-2 text-right">Amount</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-black">
                <?php foreach($items as $row): ?>
                <tr>
                    <td class="p-2 border-r border-black"><?= date('m/d', strtotime($row['report_date'])) ?></td>
                    <td class="p-2 border-r border-black font-bold"><?= htmlspecialchars($row['sender_name']) ?></td>
                    <td class="p-2 border-r border-black"><?= htmlspecialchars($row['sales_invoice']) ?></td>
                    <td class="p-2 border-r border-black truncate max-w-[200px]"><?= htmlspecialchars($row['client_name']) ?> - <?= htmlspecialchars($row['item_name']) ?></td>
                    <td class="p-2 text-right font-bold">₱<?= number_format($row['total_cash'], 2) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot class="bg-gray-200 border-t-2 border-black">
                <tr>
                    <td colspan="4" class="p-3 text-right font-bold uppercase text-sm">Total Remittance:</td>
                    <td class="p-3 text-right font-bold text-lg">₱<?= number_format($total_remittance, 2) ?></td>
                </tr>
            </tfoot>
        </table>

        <div class="grid grid-cols-2 gap-12 mt-12 pt-8">
            <div class="text-center">
                <div class="border-b border-black w-3/4 mx-auto mb-2"></div>
                <p class="text-xs uppercase font-bold">Prepared By</p>
            </div>
            <div class="text-center">
                <div class="border-b border-black w-3/4 mx-auto mb-2"></div>
                <p class="text-xs uppercase font-bold">Received / Verified By</p>
            </div>
        </div>

    </div>

    <div class="mt-8 flex gap-4 no-print">
        <a href="dashboard.php" class="bg-gray-600 hover:bg-gray-700 text-white px-6 py-3 rounded-lg font-bold shadow-md transition">Back to Dashboard</a>
        <button onclick="window.print()" class="bg-blue-600 hover:bg-blue-700 text-white px-6 py-3 rounded-lg font-bold shadow-md transition flex items-center">
            <svg class="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
            Print Report
        </button>
    </div>

</body>
</html>