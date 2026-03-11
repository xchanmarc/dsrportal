<?php
session_start();
require 'includes/db.php';

// SECURITY: RMA OR ADMIN ONLY
if (!isset($_SESSION['user_id']) || !in_array($_SESSION['role'], ['admin', 'rma'])) { 
    header("Location: index.php"); exit; 
}

$user_id = $_SESSION['user_id'];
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

// HANDLE STATUS UPDATE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_rma') {
    try {
        $ticket_id = intval($_POST['ticket_id']);
        $new_status = $_POST['status'];
        $tech_notes = trim($_POST['tech_notes']);

        // Update Main Ticket
        $stmt = $pdo->prepare("UPDATE rma_tickets SET status = ?, tech_notes = ? WHERE id = ?");
        $stmt->execute([$new_status, $tech_notes, $ticket_id]);
        
        // Add to History Log
        $updater_name = ($_SESSION['role'] === 'admin') ? 'Master Admin' : 'RMA Dept (Head Office)';
        $stmt_hist = $pdo->prepare("INSERT INTO rma_history (ticket_id, status, notes, updated_by) VALUES (?, ?, ?, ?)");
        $stmt_hist->execute([$ticket_id, $new_status, $tech_notes, $updater_name]);

        $success_msg = "RMA Ticket successfully updated.";
    } catch (Exception $e) { $error_msg = "Error updating ticket: " . $e->getMessage(); }
}

// FETCH STORES FOR DROPDOWN
$stores = $pdo->query("SELECT id, store_name FROM users WHERE role = 'store' ORDER BY store_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// =====================================
// SEARCH & FILTER LOGIC
// =====================================
$search_query = $_GET['search'] ?? '';
$store_filter = $_GET['store_id'] ?? 'all';
$status_filter = $_GET['status'] ?? 'active'; 
$start_date = $_GET['start_date'] ?? '';
$end_date = $_GET['end_date'] ?? '';

$sql = "SELECT r.*, u.store_name FROM rma_tickets r JOIN users u ON r.store_id = u.id WHERE 1=1";
$params = [];

if ($status_filter !== 'all') {
    if ($status_filter === 'active') { $sql .= " AND r.status NOT IN ('Returned to Branch', 'Released to Customer')"; } 
    else { $sql .= " AND r.status = ?"; $params[] = $status_filter; }
}

if ($store_filter !== 'all') { $sql .= " AND r.store_id = ?"; $params[] = $store_filter; }

if (!empty($start_date) && !empty($end_date)) {
    $sql .= " AND DATE(r.created_at) BETWEEN ? AND ?";
    $params[] = $start_date; $params[] = $end_date;
}

if (!empty($search_query)) {
    $sql .= " AND (r.tracking_code LIKE ? OR r.customer_name LIKE ? OR r.item_model LIKE ? OR r.serial_number LIKE ?)";
    $like_search = '%' . $search_query . '%';
    $params[] = $like_search; $params[] = $like_search; $params[] = $like_search; $params[] = $like_search;
}

$sql .= " ORDER BY r.updated_at DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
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
    <title>RMA Department Dashboard</title>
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
                <i class="fa-solid fa-screwdriver-wrench text-xl text-orange-400"></i>
                <h1 class="font-bold text-xl tracking-wide">RMA Control Center</h1>
            </div>
            <div class="flex items-center gap-4">
                <?php if($_SESSION['role'] === 'admin'): ?>
                    <a href="global_reports.php" class="text-sm text-blue-400 hover:text-white transition font-bold"><i class="fa-solid fa-arrow-left mr-1"></i> Admin Dashboard</a>
                    <div class="w-px h-4 bg-slate-700"></div>
                <?php endif; ?>
                <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket mr-1"></i> Logout</a>
            </div>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8">
        <?php if($success_msg): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6 font-bold shadow-sm"><i class="fa-solid fa-check-circle mr-2"></i> <?= $success_msg ?></div>
        <?php endif; ?>

        <div class="bg-white p-5 rounded-xl shadow-sm border border-slate-200 mb-6">
            <h2 class="font-bold text-slate-800 mb-4 flex items-center gap-2"><i class="fa-solid fa-filter text-orange-500"></i> Search & Filter Tickets</h2>
            <form method="GET" class="space-y-4">
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div class="md:col-span-2">
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Search Keyword</label>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400"><i class="fa-solid fa-magnifying-glass"></i></span>
                            <input type="text" name="search" value="<?= htmlspecialchars($search_query) ?>" placeholder="Search Serial #, Model, Customer, or Tracking..." class="w-full border border-gray-300 rounded-lg pl-9 pr-3 py-2 text-sm focus:ring-2 focus:ring-orange-400 outline-none">
                        </div>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Branch</label>
                        <select name="store_id" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-orange-400">
                            <option value="all">All Branches</option>
                            <?php foreach($stores as $s): ?>
                                <option value="<?= $s['id'] ?>" <?= $store_filter == $s['id'] ? 'selected' : '' ?>><?= htmlspecialchars($s['store_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Status</label>
                        <select name="status" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-orange-400">
                            <option value="all" <?= $status_filter == 'all' ? 'selected' : '' ?>>All Tickets</option>
                            <option value="active" <?= $status_filter == 'active' ? 'selected' : '' ?>>Active (Unresolved)</option>
                            <option value="Pending Dropoff" <?= $status_filter == 'Pending Dropoff' ? 'selected' : '' ?>>Pending Dropoff</option>
                            <option value="Received at HO" <?= $status_filter == 'Received at HO' ? 'selected' : '' ?>>Received at HO</option>
                            <option value="Diagnosing" <?= $status_filter == 'Diagnosing' ? 'selected' : '' ?>>Diagnosing</option>
                            <option value="With Supplier" <?= $status_filter == 'With Supplier' ? 'selected' : '' ?>>With Supplier</option>
                            <option value="Fixed / Replaced" <?= $status_filter == 'Fixed / Replaced' ? 'selected' : '' ?>>Fixed / Replaced</option>
                            <option value="Returned to Branch" <?= $status_filter == 'Returned to Branch' ? 'selected' : '' ?>>Returned to Branch</option>
                            <option value="Released to Customer" <?= $status_filter == 'Released to Customer' ? 'selected' : '' ?>>Released to Customer</option>
                        </select>
                    </div>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">Start Date</label>
                        <input type="date" name="start_date" value="<?= htmlspecialchars($start_date) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-orange-400 outline-none">
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-500 uppercase mb-1">End Date</label>
                        <input type="date" name="end_date" value="<?= htmlspecialchars($end_date) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-orange-400 outline-none">
                    </div>
                    <div class="md:col-span-2 flex gap-2">
                        <button type="submit" class="flex-1 bg-orange-500 hover:bg-orange-600 text-white font-bold py-2 rounded-lg shadow transition"><i class="fa-solid fa-search mr-1"></i> Search</button>
                        <a href="rma_dashboard.php" class="flex-none bg-gray-200 hover:bg-gray-300 text-gray-700 font-bold py-2 px-4 rounded-lg transition" title="Clear Filters"><i class="fa-solid fa-eraser"></i></a>
                    </div>
                </div>
            </form>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="bg-slate-50 px-4 py-3 border-b border-slate-200 flex justify-between items-center">
                <span class="text-xs font-bold text-slate-500 uppercase tracking-widest">Results: <?= count($tickets) ?> Ticket(s) Found</span>
            </div>
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold tracking-wider">
                    <tr>
                        <th class="p-4 border-b">Tracking / Date</th>
                        <th class="p-4 border-b">Branch / Customer</th>
                        <th class="p-4 border-b">Device Details</th>
                        <th class="p-4 border-b w-48 text-center">Status</th>
                        <th class="p-4 border-b w-24 text-center">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    <?php if(empty($tickets)): ?>
                        <tr><td colspan="5" class="p-8 text-center text-gray-400 italic">No tickets found matching your criteria.</td></tr>
                    <?php else: ?>
                        <?php foreach($tickets as $t): ?>
                        <tr class="hover:bg-slate-50 transition">
                            <td class="p-4 align-top">
                                <button onclick="viewHistory(<?= $t['id'] ?>, '<?= htmlspecialchars($t['tracking_code']) ?>')" class="font-mono font-black text-blue-600 hover:text-blue-800 hover:underline mb-1 transition flex items-center gap-1" title="View History Log">
                                    <i class="fa-solid fa-clock-rotate-left text-[10px]"></i> <?= htmlspecialchars($t['tracking_code']) ?>
                                </button>
                                <div class="text-xs text-gray-500"><?= date('M d, Y', strtotime($t['created_at'])) ?></div>
                            </td>
                            <td class="p-4 align-top">
                                <div class="font-bold text-slate-800 uppercase text-xs mb-1"><?= htmlspecialchars($t['store_name']) ?></div>
                                <div class="text-sm text-gray-600"><i class="fa-solid fa-user text-[10px] mr-1"></i> <?= htmlspecialchars($t['customer_name'] ?? 'Stock') ?></div>
                            </td>
                            <td class="p-4 align-top">
                                <div class="font-bold text-slate-800 text-sm"><?= htmlspecialchars($t['item_model']) ?></div>
                                <div class="text-xs text-gray-500 font-mono mb-1">SN: <?= htmlspecialchars($t['serial_number'] ?? 'N/A') ?></div>
                                <div class="text-xs text-red-600 font-medium italic">"<?= htmlspecialchars($t['issue_description']) ?>"</div>
                            </td>
                            <td class="p-4 text-center align-top">
                                <?= getStatusBadge($t['status']) ?>
                                <?php if(!empty($t['tech_notes'])): ?>
                                    <div class="mt-2 text-[10px] text-gray-500 text-left bg-gray-100 p-2 rounded leading-tight line-clamp-2" title="<?= htmlspecialchars($t['tech_notes']) ?>"><span class="font-bold text-gray-700">Notes:</span> <?= htmlspecialchars($t['tech_notes']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="p-4 text-center align-middle">
                                <button onclick="openUpdateModal(<?= $t['id'] ?>, '<?= htmlspecialchars($t['tracking_code']) ?>', '<?= htmlspecialchars($t['status']) ?>', '<?= htmlspecialchars(addslashes($t['tech_notes'] ?? '')) ?>')" class="bg-blue-100 hover:bg-blue-200 text-blue-700 px-3 py-2 rounded font-bold text-xs transition shadow-sm">Update</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div id="updateModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-[450px] animate-fade-in border-t-4 border-orange-500">
            <h3 class="text-xl font-black text-slate-800 mb-1">Update RMA Ticket</h3>
            <p class="text-sm text-gray-500 mb-4 pb-3 border-b border-gray-200">Tracking: <span id="modTrack" class="font-mono font-bold text-blue-600"></span></p>
            
            <form method="POST">
                <input type="hidden" name="action" value="update_rma">
                <input type="hidden" name="ticket_id" id="modId">
                
                <div class="mb-4">
                    <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Current Status</label>
                    <select name="status" id="modStatus" class="w-full border border-gray-300 rounded p-2 text-sm font-bold focus:ring-2 focus:ring-orange-500 outline-none">
                        <option value="Pending Dropoff">Pending Dropoff</option>
                        <option value="Received at HO">Received at HO</option>
                        <option value="Diagnosing">Diagnosing</option>
                        <option value="With Supplier">With Supplier</option>
                        <option value="Fixed / Replaced">Fixed / Replaced</option>
                        <option value="Returned to Branch">Returned to Branch</option>
                        <option value="Released to Customer">Released to Customer (Closed)</option>
                    </select>
                </div>

                <div class="mb-6">
                    <label class="block text-xs font-bold text-slate-700 uppercase mb-1">Technician Notes / Updates</label>
                    <textarea name="tech_notes" id="modNotes" rows="3" class="w-full border border-gray-300 rounded p-2 text-sm focus:ring-2 focus:ring-orange-500 outline-none" placeholder="e.g. Sent to Hikvision RMA, waiting for parts..."></textarea>
                </div>

                <div class="flex gap-3">
                    <button type="button" onclick="document.getElementById('updateModal').classList.add('hidden'); document.getElementById('updateModal').classList.remove('flex');" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-800 py-2.5 rounded-lg text-sm font-bold transition">Cancel</button>
                    <button type="submit" class="flex-1 bg-orange-500 hover:bg-orange-600 text-white py-2.5 rounded-lg text-sm font-bold shadow transition">Save Update</button>
                </div>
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
                <div class="text-center py-8 text-gray-500"><i class="fa-solid fa-spinner fa-spin text-2xl mb-2"></i><br>Loading history...</div>
            </div>
            
            <div class="bg-slate-50 border-t border-gray-200 p-4 text-center">
                <button type="button" onclick="closeHistory()" class="bg-gray-200 hover:bg-gray-300 text-gray-800 px-6 py-2 rounded-lg text-sm font-bold transition">Close</button>
            </div>
        </div>
    </div>

    <script>
        function openUpdateModal(id, track, status, notes) {
            document.getElementById('modId').value = id;
            document.getElementById('modTrack').innerText = track;
            document.getElementById('modStatus').value = status;
            document.getElementById('modNotes').value = notes;
            document.getElementById('updateModal').classList.remove('hidden');
            document.getElementById('updateModal').classList.add('flex');
        }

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