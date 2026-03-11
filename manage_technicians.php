<?php
session_start();
require 'includes/db.php';

// Security: Master Admin Only
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

// --- 1. HANDLE ACTIONS (Add/Edit/Delete) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        if ($_POST['action'] === 'add') {
            $stmt = $pdo->prepare("INSERT INTO technicians (name, status) VALUES (?, 'Active')");
            $stmt->execute([trim($_POST['name'])]);
        } 
        elseif ($_POST['action'] === 'edit') {
            $stmt = $pdo->prepare("UPDATE technicians SET name = ?, status = ? WHERE id = ?");
            $stmt->execute([trim($_POST['name']), $_POST['status'], $_POST['id']]);
        } 
        elseif ($_POST['action'] === 'delete') {
            $stmt = $pdo->prepare("DELETE FROM technicians WHERE id = ?");
            $stmt->execute([$_POST['id']]);
        }
        header("Location: manage_technicians.php");
        exit;
    }
}

// --- 2. ANALYTICS FILTERS ---
$start_date = $_GET['start'] ?? date('Y-m-01'); // Default to 1st of current month
$end_date = $_GET['end'] ?? date('Y-m-d'); // Default to today

// --- 3. FETCH DATA ---
// A. List of Technicians (for Management)
$techs_list = $pdo->query("SELECT * FROM technicians ORDER BY name ASC")->fetchAll();

// B. Leaderboard Data (Commissions)
// We join expenses with reports to filter by date
$sql_rank = "
    SELECT 
        e.payee as tech_name,
        SUM(e.amount) as total_commission,
        COUNT(e.id) as jobs_count
    FROM dsr_expenses e
    JOIN dsr_reports r ON e.report_id = r.id
    WHERE e.category = 'Commission'
    AND r.report_date BETWEEN ? AND ?
    GROUP BY e.payee
    ORDER BY total_commission DESC
";
$stmt_rank = $pdo->prepare($sql_rank);
$stmt_rank->execute([$start_date, $end_date]);
$leaderboard = $stmt_rank->fetchAll();

// Calculate Totals for Summary
$total_payout = 0;
foreach($leaderboard as $l) $total_payout += $l['total_commission'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Technicians</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        tailwind.config = { darkMode: 'class', theme: { extend: { colors: { darkbg: '#0f172a', darkcard: '#1e293b' } } } }
        if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark');
    </script>
</head>
<body class="bg-gray-50 text-slate-800 dark:bg-darkbg dark:text-slate-200 transition-colors duration-300">

    <div class="flex h-screen overflow-hidden">
        
        <aside class="w-64 bg-slate-900 text-white flex flex-col dark:border-r dark:border-slate-700 shrink-0">
            <div class="p-6 border-b border-slate-800"><h1 class="font-bold text-lg">MASTER ADMIN</h1></div>
            <nav class="flex-1 p-4 space-y-2">
                <a href="admin_dashboard.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded transition"><i class="fa-solid fa-chart-pie w-6"></i> Dashboard</a>
                <a href="manage_stores.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded transition"><i class="fa-solid fa-store w-6"></i> Stores</a>
                <a href="manage_technicians.php" class="block bg-slate-800 text-white px-4 py-3 rounded border-l-4 border-orange-500 transition"><i class="fa-solid fa-screwdriver-wrench w-6"></i> Technicians</a>
                <a href="manage_users.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded transition"><i class="fa-solid fa-users w-6"></i> Admin Users</a>
                <a href="global_reports.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded transition"><i class="fa-solid fa-file-invoice w-6"></i> Reports</a>
            </nav>
        </aside>

        <main class="flex-1 overflow-y-auto p-8">
            
            <div class="flex justify-between items-center mb-8">
                <div>
                    <h2 class="text-2xl font-bold text-slate-800 dark:text-white">Technician Hub</h2>
                    <p class="text-sm text-slate-500 dark:text-slate-400">Manage roster and track performance</p>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                
                <div class="lg:col-span-1 space-y-6">
                    
                    <div class="bg-white p-6 rounded-xl shadow-sm border border-slate-200 dark:bg-darkcard dark:border-slate-700">
                        <h3 class="font-bold text-lg mb-4 text-indigo-900 dark:text-indigo-400"><i class="fa-solid fa-user-plus mr-2"></i>Add New Technician</h3>
                        <form method="POST" class="flex gap-2">
                            <input type="hidden" name="action" value="add">
                            <input type="text" name="name" placeholder="Full Name" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white focus:ring-2 focus:ring-indigo-500 outline-none" required>
                            <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded text-sm font-bold shadow transition">Add</button>
                        </form>
                    </div>

                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden dark:bg-darkcard dark:border-slate-700">
                        <div class="p-4 border-b border-slate-100 dark:border-slate-700 bg-slate-50 dark:bg-slate-800/50">
                            <h3 class="font-bold text-sm text-slate-700 dark:text-slate-300">Active Roster (<?= count($techs_list) ?>)</h3>
                        </div>
                        <div class="max-h-[500px] overflow-y-auto">
                            <table class="w-full text-left">
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                                    <?php foreach ($techs_list as $t): ?>
                                    <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 group">
                                        <td class="p-3">
                                            <p class="font-bold text-slate-800 dark:text-slate-200"><?= htmlspecialchars($t['name']) ?></p>
                                            <span class="text-[10px] px-2 py-0.5 rounded-full <?= $t['status'] === 'Active' ? 'bg-green-100 text-green-700 dark:bg-green-900 dark:text-green-300' : 'bg-red-100 text-red-700 dark:bg-red-900 dark:text-red-300' ?>"><?= $t['status'] ?></span>
                                        </td>
                                        <td class="p-3 text-right">
                                            <button onclick="openEdit(<?= $t['id'] ?>, '<?= $t['name'] ?>', '<?= $t['status'] ?>')" class="text-blue-400 hover:text-blue-600 p-2"><i class="fa-solid fa-pen"></i></button>
                                            <form method="POST" onsubmit="return confirm('Delete <?= $t['name'] ?>? This cannot be undone.');" class="inline">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?= $t['id'] ?>">
                                                <button class="text-gray-400 hover:text-red-500 p-2"><i class="fa-solid fa-trash"></i></button>
                                            </form>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="lg:col-span-2 space-y-6">
                    
                    <div class="bg-white p-6 rounded-xl shadow-sm border border-slate-200 dark:bg-darkcard dark:border-slate-700">
                        <div class="flex flex-col md:flex-row justify-between items-end gap-4 mb-6">
                            <div>
                                <h3 class="font-bold text-lg text-slate-800 dark:text-white">Commission Performance</h3>
                                <p class="text-sm text-slate-500 dark:text-slate-400">Total Payout: <span class="font-mono font-bold text-green-600 text-lg ml-1">₱<?= number_format($total_payout, 2) ?></span></p>
                            </div>
                            <form method="GET" class="flex gap-2 items-center bg-slate-50 p-2 rounded-lg border border-slate-200 dark:bg-slate-800 dark:border-slate-600">
                                <i class="fa-solid fa-calendar text-slate-400 ml-2"></i>
                                <input type="date" name="start" value="<?= $start_date ?>" class="bg-transparent text-sm font-bold text-slate-700 outline-none dark:text-slate-200">
                                <span class="text-slate-400">-</span>
                                <input type="date" name="end" value="<?= $end_date ?>" class="bg-transparent text-sm font-bold text-slate-700 outline-none dark:text-slate-200">
                                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1 rounded text-xs font-bold transition">Filter</button>
                            </form>
                        </div>

                        <div class="overflow-hidden rounded-lg border border-slate-200 dark:border-slate-700">
                            <table class="w-full text-left">
                                <thead class="bg-slate-100 text-slate-500 uppercase text-xs font-bold dark:bg-slate-900 dark:text-slate-400">
                                    <tr>
                                        <th class="p-4 w-16 text-center">Rank</th>
                                        <th class="p-4">Technician</th>
                                        <th class="p-4 text-center">Jobs</th>
                                        <th class="p-4 text-right">Total Earned</th>
                                        <th class="p-4 w-32">Performance</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                                    <?php if(empty($leaderboard)): ?>
                                        <tr><td colspan="5" class="p-8 text-center text-slate-400 italic">No commission data found for this period.</td></tr>
                                    <?php else: ?>
                                        <?php 
                                        $max_comm = $leaderboard[0]['total_commission']; // For progress bar
                                        foreach($leaderboard as $index => $row): 
                                            $rank = $index + 1;
                                            $percent = ($row['total_commission'] / $max_comm) * 100;
                                            // Medal Colors
                                            $badge_color = 'bg-gray-100 text-gray-600';
                                            if($rank == 1) $badge_color = 'bg-yellow-100 text-yellow-700 border border-yellow-300';
                                            if($rank == 2) $badge_color = 'bg-gray-200 text-slate-700 border border-slate-300';
                                            if($rank == 3) $badge_color = 'bg-orange-100 text-orange-800 border border-orange-200';
                                        ?>
                                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition">
                                            <td class="p-4 text-center">
                                                <span class="inline-flex items-center justify-center w-8 h-8 rounded-full font-bold text-xs <?= $badge_color ?>">
                                                    <?= $rank <= 3 ? '<i class="fa-solid fa-trophy"></i>' : $rank ?>
                                                </span>
                                            </td>
                                            <td class="p-4 font-bold text-slate-700 dark:text-slate-200"><?= htmlspecialchars($row['tech_name']) ?></td>
                                            <td class="p-4 text-center text-slate-500 dark:text-slate-400"><?= $row['jobs_count'] ?></td>
                                            <td class="p-4 text-right font-mono font-bold text-green-600 dark:text-green-400">₱<?= number_format($row['total_commission'], 2) ?></td>
                                            <td class="p-4 align-middle">
                                                <div class="w-full bg-gray-200 rounded-full h-1.5 dark:bg-slate-700">
                                                    <div class="bg-blue-600 h-1.5 rounded-full" style="width: <?= $percent ?>%"></div>
                                                </div>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                </div>
            </div>

        </main>
    </div>

    <div id="editModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-96 dark:bg-darkcard animate-fade-in">
            <h3 class="font-bold text-lg mb-4 text-slate-800 dark:text-white">Edit Technician</h3>
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit_id">
                
                <div class="space-y-4">
                    <div>
                        <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Name</label>
                        <input type="text" name="name" id="edit_name" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white outline-none focus:border-blue-500" required>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Status</label>
                        <select name="status" id="edit_status" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white outline-none">
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </div>
                </div>

                <div class="mt-6 flex gap-2">
                    <button type="button" onclick="document.getElementById('editModal').classList.add('hidden')" class="flex-1 bg-gray-200 text-slate-700 py-2 rounded font-bold hover:bg-gray-300 transition text-sm">Cancel</button>
                    <button type="submit" class="flex-1 bg-blue-600 text-white py-2 rounded font-bold hover:bg-blue-700 transition text-sm shadow">Save Changes</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openEdit(id, name, status) {
            document.getElementById('edit_id').value = id;
            document.getElementById('edit_name').value = name;
            document.getElementById('edit_status').value = status;
            document.getElementById('editModal').classList.remove('hidden');
            document.getElementById('editModal').classList.add('flex');
        }
    </script>
</body>
</html>