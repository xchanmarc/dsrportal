<?php
session_start();
require 'includes/db.php';

// SECURITY: Only Master Admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

// --- HANDLE ACTIONS ---
$message = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // 1. ADD TECHNICIAN
    if (isset($_POST['add_tech'])) {
        $name = strtoupper(trim($_POST['tech_name']));
        if (!empty($name)) {
            try {
                $stmt = $pdo->prepare("INSERT INTO technicians (name, status) VALUES (?, 'Active')");
                $stmt->execute([$name]);
                $message = "<div class='bg-green-100 text-green-700 p-3 rounded mb-4'>Technician '$name' added successfully!</div>";
            } catch (Exception $e) {
                $message = "<div class='bg-red-100 text-red-700 p-3 rounded mb-4'>Error: Name already exists.</div>";
            }
        }
    }

    // 2. TOGGLE STATUS (Active/Inactive)
    if (isset($_POST['toggle_id'])) {
        $stmt = $pdo->prepare("UPDATE technicians SET status = IF(status='Active','Inactive','Active') WHERE id = ?");
        $stmt->execute([$_POST['toggle_id']]);
        $message = "<div class='bg-blue-100 text-blue-700 p-3 rounded mb-4'>Status updated.</div>";
    }
}

// --- FETCH DATA ---

// 1. RANKING (Top Performers by Commission)
// We sum up expenses where category = 'Commission' and group by the payee name
$rank_sql = "
    SELECT payee as name, SUM(amount) as total_earned 
    FROM dsr_expenses 
    WHERE category = 'Commission' 
    GROUP BY payee 
    ORDER BY total_earned DESC";
$stmt_rank = $pdo->query($rank_sql);
$rankings = $stmt_rank->fetchAll();

// 2. MASTER LIST (For management)
$list_sql = "SELECT * FROM technicians ORDER BY name ASC";
$stmt_list = $pdo->query($list_sql);
$all_techs = $stmt_list->fetchAll();
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Technician Management</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-gray-100 text-slate-800">

    <nav class="bg-slate-800 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-4 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="admin_dashboard.php" class="text-slate-400 hover:text-white transition"><i class="fa-solid fa-arrow-left mr-2"></i> Dashboard</a>
                <h1 class="font-bold text-xl"><i class="fa-solid fa-screwdriver-wrench text-orange-500 mr-2"></i>Technician Manager</h1>
            </div>
            <a href="logout.php" class="text-red-400 hover:text-red-300 text-sm">Logout</a>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8">
        <?= $message ?>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            
            <div class="lg:col-span-2">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                    <div class="bg-gradient-to-r from-indigo-900 to-slate-900 px-6 py-4 border-b border-slate-200 flex justify-between items-center">
                        <h2 class="font-bold text-white"><i class="fa-solid fa-trophy text-yellow-400 mr-2"></i>Top Performers (Commissions)</h2>
                        <span class="text-xs text-slate-400 bg-slate-800 px-2 py-1 rounded">All Time</span>
                    </div>
                    
                    <?php if(empty($rankings)): ?>
                        <div class="p-8 text-center text-slate-400 italic">No commissions recorded yet.</div>
                    <?php else: ?>
                        <div class="divide-y divide-slate-100">
                            <?php 
                            $rank = 1;
                            foreach($rankings as $r): 
                                // Styling for Top 3
                                $badge_color = "bg-gray-100 text-gray-600";
                                if($rank == 1) $badge_color = "bg-yellow-100 text-yellow-700 border-yellow-200";
                                if($rank == 2) $badge_color = "bg-slate-200 text-slate-700 border-slate-300";
                                if($rank == 3) $badge_color = "bg-orange-100 text-orange-800 border-orange-200";
                            ?>
                            <div class="p-4 flex justify-between items-center hover:bg-slate-50 transition">
                                <div class="flex items-center gap-4">
                                    <div class="w-8 h-8 flex items-center justify-center rounded-full font-bold border <?= $badge_color ?>">
                                        #<?= $rank++ ?>
                                    </div>
                                    <div>
                                        <p class="font-bold text-slate-800 text-lg"><?= htmlspecialchars($r['name']) ?></p>
                                        <p class="text-xs text-slate-400">Technician</p>
                                    </div>
                                </div>
                                <div class="text-right">
                                    <p class="font-mono font-bold text-green-600 text-xl">₱<?= number_format($r['total_earned'], 2) ?></p>
                                    <p class="text-[10px] text-slate-400 uppercase">Total Earned</p>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="lg:col-span-1">
                
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 mb-6">
                    <h3 class="font-bold text-slate-700 mb-3">Add New Technician</h3>
                    <form method="POST" class="flex gap-2">
                        <input type="text" name="tech_name" placeholder="Name (e.g. RYAN)" class="flex-1 border border-slate-300 rounded px-3 py-2 text-sm uppercase font-bold outline-none focus:border-blue-500" required>
                        <button type="submit" name="add_tech" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded text-sm font-bold">Add</button>
                    </form>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                    <div class="bg-slate-50 px-4 py-3 border-b border-slate-200 font-bold text-slate-600 text-sm">
                        Master List
                    </div>
                    <div class="divide-y divide-slate-100 max-h-[500px] overflow-y-auto">
                        <?php foreach($all_techs as $tech): ?>
                        <div class="p-3 flex justify-between items-center group hover:bg-gray-50">
                            <span class="font-bold text-sm <?= $tech['status'] == 'Inactive' ? 'text-gray-400 line-through' : 'text-slate-700' ?>">
                                <?= htmlspecialchars($tech['name']) ?>
                            </span>
                            
                            <form method="POST">
                                <input type="hidden" name="toggle_id" value="<?= $tech['id'] ?>">
                                <?php if($tech['status'] == 'Active'): ?>
                                    <button type="submit" class="text-[10px] bg-green-100 text-green-700 border border-green-200 px-2 py-1 rounded font-bold hover:bg-green-200">Active</button>
                                <?php else: ?>
                                    <button type="submit" class="text-[10px] bg-red-100 text-red-700 border border-red-200 px-2 py-1 rounded font-bold hover:bg-red-200">Inactive</button>
                                <?php endif; ?>
                            </form>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>

        </div>
    </div>

</body>
</html>