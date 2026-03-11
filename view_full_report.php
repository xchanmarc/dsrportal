<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    die("Access Denied");
}

$report_id = $_GET['id'] ?? 0;

// 1. Fetch Main Header
$stmt = $pdo->prepare("SELECT r.*, u.store_name FROM dsr_reports r JOIN users u ON r.store_id = u.id WHERE r.id = ?");
$stmt->execute([$report_id]);
$report = $stmt->fetch();

if (!$report) { die("Report not found."); }

// 2. Fetch Agents
$stmt_agents = $pdo->prepare("SELECT * FROM dsr_agent_sales WHERE report_id = ?");
$stmt_agents->execute([$report_id]);
$agents = $stmt_agents->fetchAll();

// 3. Fetch Expenses
$stmt_exp = $pdo->prepare("SELECT * FROM dsr_expenses WHERE report_id = ?");
$stmt_exp->execute([$report_id]);
$expenses = $stmt_exp->fetchAll();

// 4. Fetch Repairs
$stmt_rep = $pdo->prepare("SELECT * FROM dsr_repairs WHERE report_id = ?");
$stmt_rep->execute([$report_id]);
$repairs = $stmt_rep->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Full Report Details</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-gray-100 p-8 text-gray-800">

    <div class="max-w-4xl mx-auto bg-white rounded-xl shadow-lg overflow-hidden">
        
        <div class="bg-slate-800 text-white p-6 flex justify-between items-center">
            <div>
                <h1 class="text-2xl font-bold"><?= htmlspecialchars($report['store_name']) ?></h1>
                <p class="text-slate-400 text-sm">Report Date: <?= htmlspecialchars($report['report_date']) ?></p>
            </div>
            <a href="admin_dashboard.php" class="bg-slate-700 hover:bg-slate-600 px-4 py-2 rounded text-sm transition">
                <i class="fa-solid fa-arrow-left mr-2"></i>Back to Dashboard
            </a>
        </div>

        <div class="p-8 grid grid-cols-1 md:grid-cols-2 gap-8">
            
            <div class="space-y-6">
                <div class="bg-blue-50 rounded-lg p-4 border border-blue-100">
                    <h3 class="font-bold text-blue-900 mb-3 border-b border-blue-200 pb-2"><i class="fa-solid fa-users mr-2"></i>Sales Agents</h3>
                    <table class="w-full text-sm">
                        <?php foreach($agents as $agent): ?>
                        <tr class="border-b border-blue-100 last:border-0">
                            <td class="py-1 text-slate-600 font-medium"><?= htmlspecialchars($agent['agent_name']) ?></td>
                            <td class="py-1 text-right font-mono font-bold text-slate-800">₱<?= number_format($agent['sales_today'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($agents)): ?><tr><td class="text-gray-400 italic">No agent data</td></tr><?php endif; ?>
                    </table>
                </div>

                <div class="bg-green-50 rounded-lg p-4 border border-green-100">
                    <h3 class="font-bold text-green-900 mb-3 border-b border-green-200 pb-2"><i class="fa-solid fa-cash-register mr-2"></i>Financials</h3>
                    <div class="grid grid-cols-2 gap-2 text-sm">
                        <span class="text-slate-500">Cash Sales:</span>
                        <span class="text-right font-mono font-bold">₱<?= number_format($report['cash_sales'], 2) ?></span>
                        
                        <span class="text-slate-500">Bank Sales:</span>
                        <span class="text-right font-mono font-bold">₱<?= number_format($report['bank_sales'], 2) ?></span>
                        
                        <span class="text-red-500">Less Expenses:</span>
                        <span class="text-right font-mono font-bold text-red-500">- ₱<?= number_format($report['total_expenses'], 2) ?></span>
                        
                        <div class="col-span-2 border-t border-green-200 my-1"></div>
                        
                        <span class="font-bold text-green-800 uppercase">Net Remittance:</span>
                        <span class="text-right font-mono font-bold text-lg text-green-700">₱<?= number_format($report['net_remittance'], 2) ?></span>
                    </div>
                </div>

                <div class="bg-gray-50 rounded-lg p-4 border border-gray-200">
                    <h3 class="font-bold text-gray-700 mb-3 text-sm uppercase">Inquiries Breakdown</h3>
                    <div class="grid grid-cols-4 gap-2 text-center text-sm">
                        <div class="bg-white p-2 rounded shadow-sm">
                            <div class="text-xs text-gray-400 uppercase">Walk-in</div>
                            <div class="font-bold"><?= $report['inquiry_walkin'] ?></div>
                        </div>
                        <div class="bg-white p-2 rounded shadow-sm">
                            <div class="text-xs text-gray-400 uppercase">Phone</div>
                            <div class="font-bold"><?= $report['inquiry_phone'] ?></div>
                        </div>
                        <div class="bg-white p-2 rounded shadow-sm">
                            <div class="text-xs text-gray-400 uppercase">FB/Mkt</div>
                            <div class="font-bold"><?= $report['inquiry_facebook'] ?></div>
                        </div>
                        <div class="bg-white p-2 rounded shadow-sm">
                            <div class="text-xs text-gray-400 uppercase">Viber</div>
                            <div class="font-bold"><?= $report['inquiry_viber'] ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="space-y-6">
                
                <div class="bg-orange-50 rounded-lg p-4 border border-orange-100">
                    <div class="flex justify-between items-center mb-3 border-b border-orange-200 pb-2">
                        <h3 class="font-bold text-orange-900"><i class="fa-solid fa-receipt mr-2"></i>Expenses</h3>
                        <span class="text-xs text-orange-700 bg-orange-200 px-2 py-1 rounded">Petty Cash: ₱<?= number_format($report['petty_cash_balance'], 2) ?></span>
                    </div>
                    <ul class="text-sm space-y-2">
                        <?php foreach($expenses as $exp): ?>
                        <li class="flex justify-between items-start">
                            <div>
                                <span class="font-bold text-slate-700"><?= htmlspecialchars($exp['category']) ?></span>
                                <p class="text-xs text-slate-500"><?= htmlspecialchars($exp['description']) ?></p>
                            </div>
                            <span class="font-mono text-slate-700">₱<?= number_format($exp['amount'], 2) ?></span>
                        </li>
                        <?php endforeach; ?>
                        <?php if(empty($expenses)): ?><li class="text-gray-400 italic text-xs">No expenses recorded.</li><?php endif; ?>
                    </ul>
                </div>

                <?php if(!empty($repairs)): ?>
                <div class="bg-yellow-50 rounded-lg p-4 border border-yellow-200">
                    <h3 class="font-bold text-yellow-800 mb-3"><i class="fa-solid fa-wrench mr-2"></i>Pending Repairs</h3>
                    <div class="space-y-3">
                        <?php foreach($repairs as $repair): ?>
                        <div class="bg-white p-3 rounded shadow-sm border border-yellow-100 text-sm">
                            <div class="flex justify-between font-bold text-slate-700 mb-1">
                                <span><?= htmlspecialchars($repair['device_model']) ?></span>
                                <span class="text-xs bg-gray-100 px-1 rounded">SN: <?= htmlspecialchars($repair['serial_number']) ?></span>
                            </div>
                            <p class="text-slate-600 text-xs"><?= htmlspecialchars($repair['issue_description']) ?></p>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if($report['branch_concerns']): ?>
                <div class="bg-red-50 rounded-lg p-4 border border-red-100">
                    <h3 class="font-bold text-red-900 mb-2 text-sm uppercase">Branch Concerns</h3>
                    <p class="text-sm text-red-800 italic">"<?= nl2br(htmlspecialchars($report['branch_concerns'])) ?>"</p>
                </div>
                <?php endif; ?>

                 <?php if($report['pending_items_notes']): ?>
                <div class="bg-indigo-50 rounded-lg p-4 border border-indigo-100">
                    <h3 class="font-bold text-indigo-900 mb-2 text-sm uppercase">Pending Items (Paid)</h3>
                    <p class="text-sm text-indigo-800">"<?= nl2br(htmlspecialchars($report['pending_items_notes'])) ?>"</p>
                </div>
                <?php endif; ?>

                <?php if($report['ecount_pdf_path']): ?>
                <div class="mt-4">
                    <a href="<?= htmlspecialchars($report['ecount_pdf_path']) ?>" target="_blank" class="block w-full bg-slate-700 hover:bg-slate-600 text-white text-center py-3 rounded-lg font-bold transition">
                        <i class="fa-solid fa-file-pdf mr-2"></i> View Attached ECOUNT PDF
                    </a>
                </div>
                <?php endif; ?>

            </div>
        </div>
    </div>
</body>
</html>