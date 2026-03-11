<?php
session_start();
require 'includes/db.php';

// SECURITY: STORE USERS ONLY
if (!isset($_SESSION['user_id']) || $_SESSION['role'] === 'audit') { 
    header("Location: index.php"); exit; 
}

$store_id = $_SESSION['user_id'];
$store_name = $_SESSION['store_name'] ?? 'Branch';
$success_msg = ""; $error_msg = "";

// AUTO-CREATE RMA TABLES 
$pdo->exec("CREATE TABLE IF NOT EXISTS rma_tickets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tracking_code VARCHAR(50) NOT NULL UNIQUE,
    store_id INT NOT NULL,
    customer_name VARCHAR(100),
    item_model VARCHAR(150) NOT NULL,
    serial_number VARCHAR(100),
    issue_description TEXT NOT NULL,
    status VARCHAR(50) DEFAULT 'Pending Dropoff',
    tech_notes TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS rma_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id INT NOT NULL,
    status VARCHAR(50) NOT NULL,
    notes TEXT,
    updated_by VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

// CREATE TICKET
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_ticket') {
    try {
        $pdo->beginTransaction();

        // Generate Unique Tracking Code
        $date_part = date('ymd');
        $rand_part = strtoupper(substr(uniqid(), -4));
        $tracking_code = "RMA-{$date_part}-{$rand_part}";
        $issue = trim($_POST['issue_description']);

        // Insert Master Ticket
        $stmt = $pdo->prepare("INSERT INTO rma_tickets (tracking_code, store_id, customer_name, item_model, serial_number, issue_description) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $tracking_code, 
            $store_id, 
            trim($_POST['customer_name']), 
            trim($_POST['item_model']), 
            trim($_POST['serial_number']), 
            $issue
        ]);
        
        $ticket_id = $pdo->lastInsertId();

        // Log Initial Creation to History
        $stmt_hist = $pdo->prepare("INSERT INTO rma_history (ticket_id, status, notes, updated_by) VALUES (?, 'Pending Dropoff', ?, ?)");
        $stmt_hist->execute([$ticket_id, "Ticket Created. Issue: " . $issue, $store_name]);

        $pdo->commit();
        $success_msg = "Ticket Created! Tracking Code: " . $tracking_code;
    } catch (Exception $e) { 
        $pdo->rollBack();
        $error_msg = "Error creating ticket: " . $e->getMessage(); 
    }
}

// FETCH STORE TICKETS
$stmt = $pdo->prepare("SELECT * FROM rma_tickets WHERE store_id = ? ORDER BY created_at DESC");
$stmt->execute([$store_id]);
$tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);

function getStatusBadge($status) {
    $colors = [
        'Pending Dropoff' => 'bg-gray-100 text-gray-700 border-gray-300',
        'Received at HO' => 'bg-blue-100 text-blue-700 border-blue-300',
        'Diagnosing' => 'bg-yellow-100 text-yellow-700 border-yellow-300',
        'With Supplier' => 'bg-purple-100 text-purple-700 border-purple-300',
        'Fixed / Replaced' => 'bg-green-100 text-green-700 border-green-300',
        'Returned to Branch' => 'bg-teal-100 text-teal-700 border-teal-300',
        'Released to Customer' => 'bg-emerald-100 text-emerald-800 border-emerald-300'
    ];
    $c = $colors[$status] ?? 'bg-slate-100 text-slate-700 border-slate-300';
    return "<span class='px-2 py-1 rounded text-[10px] font-black uppercase tracking-widest border {$c}'>{$status}</span>";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Store RMA Tracking</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .animate-fade-in { animation: fadeIn 0.2s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="dashboard.php" class="bg-slate-700 hover:bg-slate-600 text-white px-3 py-1.5 rounded-lg text-sm font-bold transition shadow"><i class="fa-solid fa-arrow-left mr-2"></i> Dashboard</a>
                <div class="w-px h-6 bg-slate-700 mx-1"></div>
                <i class="fa-solid fa-truck-fast text-xl text-blue-400"></i>
                <h1 class="font-bold text-xl tracking-wide">RMA Ticketing</h1>
            </div>
            <button onclick="document.getElementById('newTicketModal').classList.remove('hidden'); document.getElementById('newTicketModal').classList.add('flex');" class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-2 rounded-lg text-sm font-bold shadow transition"><i class="fa-solid fa-plus mr-1"></i> New RMA Ticket</button>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8">
        <?php if($success_msg): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6 font-bold shadow-sm"><i class="fa-solid fa-check-circle mr-2"></i> <?= $success_msg ?></div>
        <?php endif; ?>
        <?php if($error_msg): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6 font-bold shadow-sm"><i class="fa-solid fa-triangle-exclamation mr-2"></i> <?= $error_msg ?></div>
        <?php endif; ?>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="bg-slate-50 px-5 py-4 border-b border-slate-200">
                <h2 class="font-bold text-slate-800 uppercase tracking-wide text-sm"><i class="fa-solid fa-clipboard-list text-blue-500 mr-2"></i> Your Branch RMA Tickets</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold tracking-wider">
                        <tr>
                            <th class="p-4 border-b w-40">Tracking Code</th>
                            <th class="p-4 border-b w-48">Device / Client</th>
                            <th class="p-4 border-b">Issue Description</th>
                            <th class="p-4 border-b w-40 text-center">Status</th>
                            <th class="p-4 border-b w-56">H.O. Notes</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        <?php if(empty($tickets)): ?>
                            <tr><td colspan="5" class="p-8 text-center text-gray-400 italic">No RMA tickets logged yet.</td></tr>
                        <?php else: ?>
                            <?php foreach($tickets as $t): ?>
                            <tr class="hover:bg-blue-50 transition">
                                <td class="p-4 align-top">
                                    <button onclick="viewHistory(<?= $t['id'] ?>, '<?= htmlspecialchars($t['tracking_code']) ?>')" class="font-mono font-black text-blue-600 hover:text-blue-800 hover:underline mb-1 transition flex items-center gap-1" title="View History Log">
                                        <i class="fa-solid fa-clock-rotate-left text-[10px]"></i> <?= htmlspecialchars($t['tracking_code']) ?>
                                    </button>
                                    <div class="text-[10px] text-gray-500 uppercase mt-1"><?= date('M d, Y', strtotime($t['created_at'])) ?></div>
                                </td>
                                <td class="p-4 align-top">
                                    <div class="font-bold text-slate-800 text-sm"><?= htmlspecialchars($t['item_model']) ?></div>
                                    <div class="text-[10px] text-gray-500 font-mono mb-1">SN: <?= htmlspecialchars($t['serial_number'] ?? 'N/A') ?></div>
                                    <div class="text-xs text-indigo-700"><i class="fa-solid fa-user mr-1 text-[10px]"></i> <?= htmlspecialchars($t['customer_name'] ?? 'Store Stock') ?></div>
                                </td>
                                <td class="p-4 align-top text-xs text-red-600 font-medium">"<?= htmlspecialchars($t['issue_description']) ?>"</td>
                                <td class="p-4 text-center align-top"><?= getStatusBadge($t['status']) ?></td>
                                <td class="p-4 align-top text-xs text-gray-600 bg-gray-50 italic border border-gray-100 rounded">
                                    <?= empty($t['tech_notes']) ? '<span class="text-gray-400">Waiting for update...</span>' : nl2br(htmlspecialchars($t['tech_notes'])) ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div id="newTicketModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[500px] animate-fade-in border-t-4 border-blue-600">
            <button onclick="document.getElementById('newTicketModal').classList.add('hidden'); document.getElementById('newTicketModal').classList.remove('flex');" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-lg"></i></button>
            <h3 class="text-xl font-black mb-1 text-slate-800"><i class="fa-solid fa-plus-circle text-blue-600 mr-2"></i>Log Defective Item</h3>
            <p class="text-xs text-slate-500 mb-6 border-b pb-4">Generate a tracking code before sending the item to Head Office.</p>
            
            <form method="POST">
                <input type="hidden" name="action" value="create_ticket">
                
                <div class="grid grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Item Model</label>
                        <input type="text" name="item_model" class="w-full border border-gray-300 rounded p-2 text-sm font-bold outline-none focus:ring-2 focus:ring-blue-500" required placeholder="e.g. DS-2CE16D0T">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Serial Number</label>
                        <input type="text" name="serial_number" class="w-full border border-gray-300 rounded p-2 text-sm font-mono outline-none focus:ring-2 focus:ring-blue-500" placeholder="Optional">
                    </div>
                </div>

                <div class="mb-4">
                    <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Client Name (Leave blank if Store Stock)</label>
                    <input type="text" name="customer_name" class="w-full border border-gray-300 rounded p-2 text-sm outline-none focus:ring-2 focus:ring-blue-500" placeholder="e.g. Juan Dela Cruz">
                </div>

                <div class="mb-6">
                    <label class="block text-[10px] font-bold text-red-500 uppercase mb-1">Exact Issue / Defect Description</label>
                    <textarea name="issue_description" rows="3" class="w-full border border-red-300 bg-red-50 rounded p-2 text-sm outline-none focus:ring-2 focus:ring-red-500" required placeholder="Describe what is wrong with the unit..."></textarea>
                </div>

                <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white py-3 rounded-lg font-bold text-sm shadow transition">Generate RMA Ticket</button>
            </form>
        </div>
    </div>

    <div id="historyModal" class="fixed inset-0 bg-gray-900 bg-opacity-70 hidden items-center justify-center z-[100] backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl w-[500px] flex flex-col max-h-[85vh] animate-fade-in border-t-4 border-indigo-500 overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center bg-slate-50">
                <div>
                    <h3 class="text-lg font-black text-slate-800 flex items-center gap-2"><i class="fa-solid fa-clock-rotate-left text-indigo-500"></i> History Timeline</h3>
                    <p class="text-xs font-mono font-bold text-blue-600 mt-1" id="histTrackCode"></p>
                </div>
                <button type="button" onclick="closeHistory()" class="text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button>
            </div>
            
            <div class="p-6 overflow-y-auto bg-white relative" id="historyTimeline">
                </div>
            
            <div class="bg-slate-50 border-t border-gray-200 p-4 text-center">
                <button type="button" onclick="closeHistory()" class="bg-gray-200 hover:bg-gray-300 text-gray-800 px-6 py-2 rounded-lg text-sm font-bold transition">Close</button>
            </div>
        </div>
    </div>

    <script>
        function closeHistory() {
            document.getElementById('historyModal').classList.add('hidden');
            document.getElementById('historyModal').classList.remove('flex');
        }

        function viewHistory(ticketId, trackCode) {
            document.getElementById('histTrackCode').innerText = trackCode;
            document.getElementById('historyModal').classList.remove('hidden');
            document.getElementById('historyModal').classList.add('flex');
            
            const timeline = document.getElementById('historyTimeline');
            timeline.innerHTML = '<div class="text-center py-8 text-gray-500"><i class="fa-solid fa-spinner fa-spin text-2xl mb-2"></i><br>Loading history...</div>';

            fetch('fetch_rma_history.php?ticket_id=' + ticketId)
                .then(res => res.json())
                .then(data => {
                    if (data.error) {
                        timeline.innerHTML = `<div class="text-red-500 text-center py-4 font-bold">${data.error}</div>`;
                        return;
                    }

                    if (data.length === 0) {
                        timeline.innerHTML = '<div class="text-gray-400 italic text-center py-4">No history records found.</div>';
                        return;
                    }

                    let html = '<div class="relative border-l-2 border-indigo-200 ml-3 space-y-6">';
                    
                    data.forEach((log, index) => {
                        const isLatest = (index === 0);
                        const dotColor = isLatest ? 'bg-indigo-500 border-indigo-200' : 'bg-gray-300 border-white';
                        const textColor = isLatest ? 'text-indigo-900 font-black' : 'text-gray-600 font-bold';
                        
                        html += `
                            <div class="relative pl-6">
                                <div class="absolute w-4 h-4 rounded-full border-4 ${dotColor} -left-[9px] top-1 shadow"></div>
                                <div class="flex justify-between items-start mb-1">
                                    <div class="text-sm ${textColor}">${log.status}</div>
                                    <div class="text-right">
                                        <div class="text-[10px] font-bold text-gray-500 uppercase tracking-widest">${log.formatted_date}</div>
                                        <div class="text-[10px] text-gray-400 font-mono">${log.formatted_time}</div>
                                    </div>
                                </div>
                                <div class="text-xs text-gray-500 bg-gray-50 p-2 rounded border border-gray-100 mt-1">
                                    ${log.notes ? log.notes : '<span class="italic text-gray-400">No additional notes provided.</span>'}
                                </div>
                                <div class="text-[9px] font-bold text-gray-400 mt-1">Updated by: ${log.updated_by}</div>
                            </div>
                        `;
                    });

                    html += '</div>';
                    timeline.innerHTML = html;
                })
                .catch(err => {
                    timeline.innerHTML = '<div class="text-red-500 text-center py-4 font-bold">Failed to load data.</div>';
                });
        }
    </script>
</body>
</html>