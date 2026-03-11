<?php
session_start();
require 'includes/db.php';

// 1. AUTH CHECK
if (!isset($_SESSION['user_id'])) { 
    header("Location: index.php"); 
    exit; 
}

$store_id = $_SESSION['user_id'];
$store_name = $_SESSION['store_name'] ?? 'Store';
$user_role = $_SESSION['role'] ?? 'store';

// 2. GET DATE RANGE
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-d');

$start_dt = new DateTime($start_date);
$end_dt = new DateTime($end_date);
$formatted_range = $start_dt->format('F d, Y') . ' to ' . $end_dt->format('F d, Y');
$short_range = $start_dt->format('M d, Y') . ' - ' . $end_dt->format('M d, Y');

// 3. FETCH REPORT DATA (Separating Bank & Cheque dynamically)
$stmt = $pdo->prepare("
    SELECT 
        id, 
        report_date, 
        net_remittance as cash_amount, 
        COALESCE((SELECT SUM(bank_item + bank_labor + bank_material) FROM dsr_sales_items WHERE report_id = dsr_reports.id), 0) as bank_amount,
        COALESCE((SELECT SUM(cheque_item + cheque_labor + cheque_material) FROM dsr_sales_items WHERE report_id = dsr_reports.id), 0) as cheque_amount
    FROM dsr_reports 
    WHERE store_id = ? AND report_date BETWEEN ? AND ? 
    ORDER BY report_date ASC
");
$stmt->execute([$store_id, $start_date, $end_date]);
$reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

$total_cash = 0;
$total_bank = 0;
$total_cheque = 0;
$final_reports = [];

// 4. FETCH BANKS FOR EACH DAY
foreach ($reports as $r) {
    $r_id = $r['id'];
    
    // Get distinct bank names AND cheque banks
    $stmt_banks = $pdo->prepare("
        SELECT DISTINCT bank_name as b_name FROM dsr_sales_items WHERE report_id = ? AND bank_name != '' AND bank_name IS NOT NULL
        UNION 
        SELECT DISTINCT cheque_bank as b_name FROM dsr_sales_items WHERE report_id = ? AND cheque_bank != '' AND cheque_bank IS NOT NULL
    ");
    $stmt_banks->execute([$r_id, $r_id]);
    $banks = $stmt_banks->fetchAll(PDO::FETCH_COLUMN);
    
    $r['bank_names'] = empty($banks) ? '-' : implode(', ', array_filter($banks));
    
    $total_cash += floatval($r['cash_amount']);
    $total_bank += floatval($r['bank_amount']);
    $total_cheque += floatval($r['cheque_amount']);
    
    if ($r['cash_amount'] > 0 || $r['bank_amount'] > 0 || $r['cheque_amount'] > 0) {
        $final_reports[] = $r;
    }
}

// 5. PRINT TEMPLATE FUNCTION
function renderPrintCopy($title, $store_name, $short_range, $final_reports, $total_cash, $total_bank, $total_cheque) {
    $notes = [
        '1000' => '1,000', '500' => '500', '200' => '200', '100' => '100', 
        '50' => '50', '20' => '20', '10' => '10', '5' => '5', '1' => '1', '0_25' => '0.25'
    ];

    $html = '
    <div class="print-copy w-full break-inside-avoid">
        
        <div class="flex justify-between items-end mb-2 border-b-2 border-black pb-1">
            <div>
                <h2 class="text-xl font-black uppercase tracking-wider leading-none">' . htmlspecialchars($store_name) . '</h2>
                <h3 class="text-[11px] font-bold text-gray-700 mt-1">CASH SALES REMITTANCE <span class="font-normal text-gray-500 ml-2">| ' . $short_range . '</span></h3>
            </div>
            <div class="text-right">
                <div class="border-2 border-black px-2 py-0.5 font-bold text-[10px] tracking-widest uppercase inline-block bg-gray-100">' . $title . '</div>
            </div>
        </div>

        <div class="grid grid-cols-12 gap-3">
            
            <div class="col-span-7">
                <table class="w-full text-left border-collapse border border-black">
                    <thead class="bg-gray-200 text-[9px] text-black uppercase font-bold border-b-2 border-black">
                        <tr>
                            <th class="px-1 py-0.5 border-r border-black w-14">Date</th>
                            <th class="px-1 py-0.5 border-r border-black text-right w-16">Cash Amt</th>
                            <th class="px-1 py-0.5 border-r border-black text-right w-16">Bank Dep</th>
                            <th class="px-1 py-0.5 border-r border-black text-right w-16">Cheque Amt</th>
                            <th class="px-1 py-0.5">Bank(s)</th>
                        </tr>
                    </thead>
                    <tbody class="text-[9px] leading-tight divide-y divide-gray-400">';
                    
                    if(empty($final_reports)) {
                        $html .= '<tr><td colspan="5" class="px-1 py-2 text-center italic">No transactions</td></tr>';
                    } else {
                        foreach($final_reports as $row) {
                            $cash_str = $row['cash_amount'] > 0 ? number_format($row['cash_amount'], 2) : '-';
                            $bank_str = $row['bank_amount'] > 0 ? number_format($row['bank_amount'], 2) : '-';
                            $cheque_str = $row['cheque_amount'] > 0 ? number_format($row['cheque_amount'], 2) : '-';
                            
                            $html .= '
                            <tr>
                                <td class="px-1 py-0.5 border-r border-black whitespace-nowrap">' . date('M d', strtotime($row['report_date'])) . '</td>
                                <td class="px-1 py-0.5 border-r border-black text-right font-mono font-bold">' . $cash_str . '</td>
                                <td class="px-1 py-0.5 border-r border-black text-right font-mono font-bold">' . $bank_str . '</td>
                                <td class="px-1 py-0.5 border-r border-black text-right font-mono font-bold">' . $cheque_str . '</td>
                                <td class="px-1 py-0.5 truncate max-w-[90px] font-bold uppercase">' . htmlspecialchars($row['bank_names']) . '</td>
                            </tr>';
                        }
                    }

    $html .= '
                    </tbody>
                    <tfoot class="bg-gray-200 font-bold text-[10px] text-black border-t-2 border-black">
                        <tr>
                            <td class="px-1 py-1 uppercase text-right border-r border-black">Total</td>
                            <td class="px-1 py-1 text-right font-mono border-r border-black">' . number_format($total_cash, 2) . '</td>
                            <td class="px-1 py-1 text-right font-mono border-r border-black">' . number_format($total_bank, 2) . '</td>
                            <td class="px-1 py-1 text-right font-mono border-r border-black">' . number_format($total_cheque, 2) . '</td>
                            <td class="px-1 py-1"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="col-span-3">
                <table class="w-full text-center border-collapse border border-black text-[9px]">
                    <thead>
                        <tr><th colspan="3" class="bg-red-600 text-white py-0.5 border border-black uppercase tracking-wide">Cash Breakdown</th></tr>
                        <tr class="bg-blue-300 text-black">
                            <th class="border border-black py-0.5 w-1/3 uppercase">Note</th>
                            <th class="border border-black py-0.5 w-1/4 uppercase">Qty</th>
                            <th class="border border-black py-0.5 uppercase">Amount</th>
                        </tr>
                    </thead>
                    <tbody>';
                    
                    foreach($notes as $id => $label) {
                        $html .= '
                        <tr>
                            <td class="border border-black font-bold">' . $label . '</td>
                            <td class="border border-black font-bold print-qty-' . $id . ' bg-gray-50 h-[14px]"></td>
                            <td class="border border-black text-right pr-1 print-amt-' . $id . ' font-mono">₱0.00</td>
                        </tr>';
                    }

    $html .= '
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="2" class="bg-yellow-400 border border-black font-black py-1 uppercase">Total</td>
                            <td class="border border-black text-red-600 font-black text-right pr-1 print-grand-total text-[10px] font-mono bg-white">₱0.00</td>
                        </tr>
                        <tr>
                            <td colspan="3" class="border border-black text-center font-bold text-[8px] py-1 print-variance bg-gray-100 uppercase tracking-widest text-gray-700">AWAITING INPUT</td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <div class="col-span-2 flex flex-col">
                <div class="border border-black p-1.5 bg-gray-50 mb-2">
                    <p class="text-[9px] font-bold uppercase mb-1 border-b border-black pb-0.5 text-center bg-black text-white">Summary</p>
                    <div class="flex justify-between text-[9px] mb-0.5 font-bold text-gray-600"><span>Cash:</span><span class="font-mono text-black">' . number_format($total_cash, 2) . '</span></div>
                    <div class="flex justify-between text-[9px] mb-0.5 font-bold text-gray-600"><span>Bank:</span><span class="font-mono text-black">' . number_format($total_bank, 2) . '</span></div>
                    <div class="flex justify-between text-[9px] mb-0.5 font-bold text-gray-600"><span>Cheque:</span><span class="font-mono text-black">' . number_format($total_cheque, 2) . '</span></div>
                    <div class="flex justify-between text-[10px] font-black mt-1 pt-1 border-t-2 border-black text-black"><span>TOT:</span><span class="font-mono">' . number_format($total_cash + $total_bank + $total_cheque, 2) . '</span></div>
                </div>

                <div class="mt-auto space-y-5">
                    <div>
                        <div class="border-b border-black w-full mb-0.5"></div>
                        <p class="text-[7px] font-bold text-center uppercase tracking-widest text-gray-600">Prepared By / Cashier</p>
                    </div>
                    <div>
                        <div class="border-b border-black w-full mb-0.5"></div>
                        <p class="text-[7px] font-bold text-center uppercase tracking-widest text-gray-600">Received By / Admin</p>
                    </div>
                </div>
            </div>

        </div>
    </div>';
    
    return $html;
}

// Map variables for the screen layout
$notes = [
    '1000' => '1,000', '500' => '500', '200' => '200', '100' => '100', 
    '50' => '50', '20' => '20', '10' => '10', '5' => '5', '1' => '1', '0_25' => '0.25'
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Remittance Report - <?= htmlspecialchars($store_name) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        
        /* Remove arrows from number input */
        input[type=number]::-webkit-inner-spin-button, 
        input[type=number]::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
        input[type=number] { -moz-appearance: textfield; }
        
        /* PRINT SPECIFIC STYLES */
        @media print {
            @page { size: landscape; margin: 0.3in; } /* Forces Landscape */
            body { background-color: white; margin: 0; padding: 0; }
            .no-print { display: none !important; }
            .print-only { display: block !important; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
        }
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50 no-print">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="<?= ($user_role === 'admin') ? 'global_reports.php' : 'dashboard.php' ?>" class="bg-slate-700 hover:bg-slate-600 text-white px-3 py-1.5 rounded-lg text-sm font-bold transition">
                    <i class="fa-solid fa-arrow-left mr-2"></i> Back
                </a>
                <h1 class="font-bold text-lg">Remittance Report</h1>
            </div>
            <div>
                <button onclick="window.print()" class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded-lg text-sm font-bold shadow transition">
                    <i class="fa-solid fa-print mr-2"></i> Print Copies (Landscape)
                </button>
            </div>
        </div>
    </nav>

    <div class="max-w-[95%] mx-auto px-4 py-8 no-print">
        
        <div class="mb-8 text-center">
            <h2 class="text-3xl font-black uppercase tracking-wider mb-1"><?= htmlspecialchars($store_name) ?></h2>
            <h3 class="text-xl font-bold text-slate-600">Cash Sales Remittance</h3>
            <p class="text-sm font-medium text-slate-500 mt-1 bg-slate-100 inline-block px-4 py-1 rounded-full border border-slate-200">
                <i class="fa-regular fa-calendar-days mr-1"></i> <?= $formatted_range ?>
            </p>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            
            <div class="lg:col-span-2 bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                <div class="bg-slate-50 border-b border-slate-200 px-4 py-3">
                    <h4 class="font-bold text-slate-800 uppercase tracking-wide text-sm">
                        <i class="fa-solid fa-list text-blue-500 mr-2"></i> Transaction Summary
                    </h4>
                </div>
                
                <div class="overflow-x-auto">
                    <table class="w-full text-left border-collapse">
                        <thead class="bg-slate-100 text-xs text-slate-600 uppercase font-bold">
                            <tr>
                                <th class="px-4 py-3 border-b border-slate-200 w-24">Date</th>
                                <th class="px-4 py-3 border-b border-slate-200 text-right w-32">Cash Amount</th>
                                <th class="px-4 py-3 border-b border-slate-200 text-right w-32">Bank Deposit</th>
                                <th class="px-4 py-3 border-b border-slate-200 text-right w-32">Cheque Amt</th>
                                <th class="px-4 py-3 border-b border-slate-200">Bank(s)</th>
                            </tr>
                        </thead>
                        <tbody class="text-sm divide-y divide-slate-100">
                            <?php if(empty($final_reports)): ?>
                                <tr><td colspan="5" class="px-4 py-8 text-center text-slate-400 italic">No transactions found for this date range.</td></tr>
                            <?php else: ?>
                                <?php foreach($final_reports as $row): ?>
                                    <tr class="hover:bg-slate-50 transition">
                                        <td class="px-4 py-3 font-medium text-slate-700"><?= date('M d, Y', strtotime($row['report_date'])) ?></td>
                                        <td class="px-4 py-3 text-right font-mono font-bold text-green-700"><?= $row['cash_amount'] > 0 ? '₱ ' . number_format($row['cash_amount'], 2) : '-' ?></td>
                                        <td class="px-4 py-3 text-right font-mono font-bold text-blue-700"><?= $row['bank_amount'] > 0 ? '₱ ' . number_format($row['bank_amount'], 2) : '-' ?></td>
                                        <td class="px-4 py-3 text-right font-mono font-bold text-orange-600"><?= $row['cheque_amount'] > 0 ? '₱ ' . number_format($row['cheque_amount'], 2) : '-' ?></td>
                                        <td class="px-4 py-3 text-xs font-bold text-purple-700 uppercase tracking-wide"><?= htmlspecialchars($row['bank_names']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot class="bg-slate-800 text-white font-bold text-sm">
                            <tr>
                                <td class="px-4 py-4 uppercase tracking-wider">Grand Total</td>
                                <td class="px-4 py-4 text-right font-mono text-green-400 text-base">₱ <?= number_format($total_cash, 2) ?></td>
                                <td class="px-4 py-4 text-right font-mono text-blue-400 text-base">₱ <?= number_format($total_bank, 2) ?></td>
                                <td class="px-4 py-4 text-right font-mono text-orange-400 text-base">₱ <?= number_format($total_cheque, 2) ?></td>
                                <td class="px-4 py-4"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="lg:col-span-1 space-y-6">
                
                <div class="bg-white rounded-xl shadow-md border border-slate-200 overflow-hidden">
                    <div class="bg-red-600 px-4 py-2 text-center border-b border-red-700">
                        <h4 class="font-black text-white uppercase tracking-wider text-sm">Remittance Cash Breakdown</h4>
                    </div>
                    <table class="w-full text-center border-collapse">
                        <thead class="bg-blue-400 text-black text-xs font-bold uppercase">
                            <tr>
                                <th class="py-2 border border-slate-300 w-1/3">Note</th>
                                <th class="py-2 border border-slate-300 w-1/4 shadow-inner">Qty</th>
                                <th class="py-2 border border-slate-300">Amount</th>
                            </tr>
                        </thead>
                        <tbody class="text-sm divide-y divide-slate-200">
                            <?php foreach($notes as $id => $label): ?>
                            <tr class="hover:bg-slate-50 transition">
                                <td class="py-1 border border-slate-300 font-bold text-slate-800 text-lg"><?= $label ?></td>
                                <td class="py-0 border border-slate-300 bg-blue-50 shadow-inner">
                                    <input type="number" min="0" id="qty_<?= $id ?>" class="w-full text-center outline-none font-bold text-blue-800 text-lg bg-transparent py-1" oninput="calculateDenominations()">
                                </td>
                                <td class="py-1 border border-slate-300 text-right pr-3 font-mono text-slate-700" id="amt_<?= $id ?>">₱0.00</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="2" class="bg-yellow-400 py-3 border border-slate-300 font-black uppercase text-slate-900 tracking-widest text-center">Total</td>
                                <td class="py-3 border border-slate-300 bg-white text-right pr-3 font-black font-mono text-red-600 text-xl" id="denom_grand_total">₱0.00</td>
                            </tr>
                            <tr>
                                <td colspan="3" class="py-2 border border-slate-300 bg-gray-50 text-center font-bold text-sm shadow-inner" id="cash_variance_display">
                                    <span class="text-gray-400 italic text-xs">Enter quantities to check variance</span>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <h4 class="font-bold text-slate-800 uppercase tracking-wide text-xs mb-4 pb-2 border-b border-slate-100">Total Remittance Target</h4>
                    <div class="space-y-4">
                        <div class="flex justify-between items-end">
                            <div>
                                <p class="text-xs font-bold text-slate-500 uppercase">Total Cash Expected</p>
                            </div>
                            <span class="text-xl font-black text-green-600 font-mono">₱ <?= number_format($total_cash, 2) ?></span>
                        </div>
                        <div class="flex justify-between items-end">
                            <div>
                                <p class="text-xs font-bold text-slate-500 uppercase">Total Bank</p>
                            </div>
                            <span class="text-xl font-black text-blue-600 font-mono">₱ <?= number_format($total_bank, 2) ?></span>
                        </div>
                        <div class="flex justify-between items-end">
                            <div>
                                <p class="text-xs font-bold text-slate-500 uppercase">Total Cheque</p>
                            </div>
                            <span class="text-xl font-black text-orange-600 font-mono">₱ <?= number_format($total_cheque, 2) ?></span>
                        </div>
                        <div class="pt-4 border-t-2 border-dashed border-slate-200">
                            <div class="flex justify-between items-center bg-slate-50 p-3 rounded-lg border border-slate-200">
                                <span class="text-sm font-bold text-slate-800 uppercase">Overall Total</span>
                                <span class="text-2xl font-black text-slate-900 font-mono">₱ <?= number_format($total_cash + $total_bank + $total_cheque, 2) ?></span>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <div class="hidden print-only w-full">
        
        <?= renderPrintCopy('BRANCH COPY', $store_name, $short_range, $final_reports, $total_cash, $total_bank, $total_cheque) ?>
        
        <div class="w-full border-t-2 border-dashed border-black my-5 relative flex items-center justify-center break-inside-avoid">
            <span class="bg-white px-3 absolute text-[10px] font-bold text-black uppercase tracking-widest">
                <i class="fa-solid fa-scissors mr-1"></i> Cut Here
            </span>
        </div>

        <?= renderPrintCopy('REMITTANCE COPY', $store_name, $short_range, $final_reports, $total_cash, $total_bank, $total_cheque) ?>
        
    </div>

    <script>
        function calculateDenominations() {
            // Values mapping matching the PHP IDs
            const notesData = {
                '1000': 1000, '500': 500, '200': 200, '100': 100,
                '50': 50, '20': 20, '10': 10, '5': 5, '1': 1, '0_25': 0.25
            };
            
            let grandTotal = 0;

            for (const [id, val] of Object.entries(notesData)) {
                const qtyInput = document.getElementById(`qty_${id}`);
                const amtDisplay = document.getElementById(`amt_${id}`);
                
                const qty = parseInt(qtyInput.value) || 0;
                const amount = qty * val;

                // Update Screen UI
                amtDisplay.innerText = amount > 0 ? '₱' + amount.toLocaleString('en-US', {minimumFractionDigits: 2}) : '₱0.00';
                grandTotal += amount;

                // Sync directly to the hidden Print UI elements
                const printQtyFields = document.querySelectorAll(`.print-qty-${id}`);
                const printAmtFields = document.querySelectorAll(`.print-amt-${id}`);

                printQtyFields.forEach(el => el.innerText = qty > 0 ? qty : '');
                printAmtFields.forEach(el => el.innerText = amount > 0 ? '₱' + amount.toLocaleString('en-US', {minimumFractionDigits: 2}) : '₱0.00');
            }

            // Update Grand Totals (Screen and Print)
            const formattedTotal = '₱' + grandTotal.toLocaleString('en-US', {minimumFractionDigits: 2});
            document.getElementById('denom_grand_total').innerText = formattedTotal;
            document.querySelectorAll('.print-grand-total').forEach(el => el.innerText = formattedTotal);
            
            // --- VARIANCE LOGIC (SHORT / OVER) ---
            const expectedCash = <?= $total_cash ?>;
            const diff = grandTotal - expectedCash;
            const varianceEl = document.getElementById('cash_variance_display');
            const printVarianceEls = document.querySelectorAll('.print-variance');
            const totalEl = document.getElementById('denom_grand_total');

            if (grandTotal === 0) {
                // No input yet
                varianceEl.innerHTML = '<span class="text-gray-400 italic text-xs">Enter quantities to check variance</span>';
                printVarianceEls.forEach(el => el.innerText = 'AWAITING INPUT');
                totalEl.classList.remove('text-green-600');
                totalEl.classList.add('text-red-600');
            } else if (Math.abs(diff) < 0.01) { 
                // Exact Match
                varianceEl.innerHTML = '<span class="text-green-600"><i class="fa-solid fa-check-circle mr-1"></i> EXACT MATCH</span>';
                printVarianceEls.forEach(el => el.innerText = 'EXACT MATCH');
                totalEl.classList.remove('text-red-600');
                totalEl.classList.add('text-green-600');
            } else if (diff < 0) {
                // Short
                varianceEl.innerHTML = `<span class="text-red-600"><i class="fa-solid fa-triangle-exclamation mr-1"></i> SHORT: ₱${Math.abs(diff).toLocaleString('en-US', {minimumFractionDigits: 2})}</span>`;
                printVarianceEls.forEach(el => el.innerText = `SHORT: ₱${Math.abs(diff).toLocaleString('en-US', {minimumFractionDigits: 2})}`);
                totalEl.classList.remove('text-green-600');
                totalEl.classList.add('text-red-600');
            } else {
                // Over
                varianceEl.innerHTML = `<span class="text-yellow-600"><i class="fa-solid fa-circle-exclamation mr-1"></i> OVER: ₱${diff.toLocaleString('en-US', {minimumFractionDigits: 2})}</span>`;
                printVarianceEls.forEach(el => el.innerText = `OVER: ₱${diff.toLocaleString('en-US', {minimumFractionDigits: 2})}`);
                totalEl.classList.remove('text-green-600');
                totalEl.classList.add('text-red-600');
            }
        }
    </script>
</body>
</html>