<?php
session_start();
require 'includes/db.php';

// AUTO-CREATE TABLES
$pdo->exec("CREATE TABLE IF NOT EXISTS edit_requests (id INT AUTO_INCREMENT PRIMARY KEY, report_id INT NOT NULL, store_id INT NOT NULL, reason TEXT NOT NULL, status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS company_announcements (id INT AUTO_INCREMENT PRIMARY KEY, message TEXT NOT NULL, is_active TINYINT(1) DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, action VARCHAR(100) NOT NULL, details TEXT NOT NULL, ip_address VARCHAR(45), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sales_forecasts (id INT AUTO_INCREMENT PRIMARY KEY, store_id INT NOT NULL, client_name VARCHAR(150) NOT NULL, sales_agent VARCHAR(100), project_description TEXT, client_email VARCHAR(150), amount DECIMAL(15,2) DEFAULT 0.00, status VARCHAR(50) DEFAULT 'NEW INQUIRY', last_follow_up DATE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sales_agents (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, status ENUM('Active', 'Inactive') DEFAULT 'Active', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

// SECURITY: MASTER ADMIN ONLY
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') { header("Location: index.php"); exit; }

$admin_id = $_SESSION['user_id'];
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$success_msg = ""; $error_msg = "";

// HANDLE FORM SUBMISSIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    if ($_POST['action'] === 'add_agent') {
        $name = trim($_POST['agent_name']);
        if (!empty($name)) {
            $pdo->prepare("INSERT INTO sales_agents (name) VALUES (?)")->execute([$name]);
            $success_msg = "Sales Agent successfully added.";
        }
    }
    
    if ($_POST['action'] === 'delete_agent') {
        $pdo->prepare("DELETE FROM sales_agents WHERE id = ?")->execute([$_POST['agent_id']]);
        $success_msg = "Sales Agent removed from active list.";
    }

    if ($_POST['action'] === 'process_request') {
        try {
            $pdo->prepare("UPDATE edit_requests SET status = ? WHERE id = ?")->execute([$_POST['request_status'], $_POST['request_id']]);
            $success_msg = "Edit request successfully " . $_POST['request_status'] . ".";
            $action_log = ($_POST['request_status'] == 'approved') ? 'EDIT_APPROVED' : 'EDIT_REJECTED';
            $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)")->execute([$admin_id, $action_log, "Processed Edit Request ID: " . $_POST['request_id'], $ip]);
        } catch (Exception $e) { $error_msg = "Error: " . $e->getMessage(); }
    }

    if ($_POST['action'] === 'delete_records') {
        try {
            $pdo->beginTransaction();
            if ($_POST['delete_type'] === 'all') {
                if ($_POST['confirm_text'] !== 'DELETE') throw new Exception("Confirmation text mismatch.");
                $pdo->exec("DELETE FROM dsr_sales_items"); $pdo->exec("DELETE FROM dsr_expenses");
                $pdo->exec("DELETE FROM dsr_repairs"); $pdo->exec("DELETE FROM edit_requests"); $pdo->exec("DELETE FROM dsr_reports");
                $success_msg = "CRITICAL: All system records have been wiped.";
                $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'DATA_WIPED', 'Master Admin wiped ALL system reports and data.', ?)")->execute([$admin_id, $ip]);
            } elseif ($_POST['delete_type'] === 'specific') {
                $target_store = $_POST['target_store_id']; $start_date = $_POST['del_start_date']; $end_date = $_POST['del_end_date'];
                $params = [$start_date, $end_date]; $sql = "SELECT id FROM dsr_reports WHERE report_date BETWEEN ? AND ?";
                if ($target_store !== 'all') { $sql .= " AND store_id = ?"; $params[] = $target_store; }
                $stmt = $pdo->prepare($sql); $stmt->execute($params); $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
                if (count($ids) > 0) {
                    $inQuery = implode(',', array_fill(0, count($ids), '?'));
                    $pdo->prepare("DELETE FROM dsr_sales_items WHERE report_id IN ($inQuery)")->execute($ids);
                    $pdo->prepare("DELETE FROM dsr_expenses WHERE report_id IN ($inQuery)")->execute($ids);
                    $pdo->prepare("DELETE FROM dsr_repairs WHERE report_id IN ($inQuery)")->execute($ids);
                    $pdo->prepare("DELETE FROM edit_requests WHERE report_id IN ($inQuery)")->execute($ids);
                    $pdo->prepare("DELETE FROM dsr_reports WHERE id IN ($inQuery)")->execute($ids);
                    $success_msg = count($ids) . " report(s) successfully deleted.";
                    $store_label = ($target_store === 'all') ? 'All Stores' : "Store ID: $target_store";
                    $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'DATA_DELETED', ?, ?)")->execute([$admin_id, "Deleted " . count($ids) . " records for $store_label from $start_date to $end_date.", $ip]);
                } else { throw new Exception("No reports found."); }
            }
            $pdo->commit();
        } catch (Exception $e) { $pdo->rollBack(); $error_msg = $e->getMessage(); }
    }
    
    if ($_POST['action'] === 'add_announcement') {
        $msg = trim($_POST['announcement_message']);
        if (!empty($msg)) {
            $pdo->prepare("INSERT INTO company_announcements (message) VALUES (?)")->execute([$msg]);
            $success_msg = "Announcement successfully published to all branches.";
            $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'ANNOUNCEMENT_ADDED', 'Published global announcement.', ?)")->execute([$admin_id, $ip]);
        }
    }

    if ($_POST['action'] === 'delete_announcement') {
        $ann_id = intval($_POST['announcement_id']);
        $pdo->prepare("DELETE FROM company_announcements WHERE id = ?")->execute([$ann_id]);
        $success_msg = "Announcement removed.";
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'ANNOUNCEMENT_DELETED', 'Removed a global announcement.', ?)")->execute([$admin_id, $ip]);
    }

    if ($_POST['action'] === 'reset_password') {
        $target_user_id = intval($_POST['target_user_id']);
        $new_password = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
        try {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$new_password, $target_user_id]);
            $success_msg = "User password updated successfully.";
            $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'PASSWORD_RESET', ?, ?)")->execute([$admin_id, "Reset password for User ID: $target_user_id.", $ip]);
        } catch (Exception $e) { $error_msg = "Failed to update password: " . $e->getMessage(); }
    }
}

// FETCH DATA
$pending_requests = $pdo->query("SELECT er.*, u.store_name, r.report_date FROM edit_requests er JOIN users u ON er.store_id = u.id JOIN dsr_reports r ON er.report_id = r.id WHERE er.status = 'pending' ORDER BY er.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$announcements = $pdo->query("SELECT * FROM company_announcements ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
$all_users = $pdo->query("SELECT id, store_name, username, role FROM users WHERE role != 'admin' ORDER BY role ASC, store_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$all_agents = $pdo->query("SELECT * FROM sales_agents ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$global_pipeline = $pdo->query("SELECT f.*, u.store_name FROM sales_forecasts f JOIN users u ON f.store_id = u.id ORDER BY f.last_follow_up ASC")->fetchAll(PDO::FETCH_ASSOC);

// MONTH FILTER
date_default_timezone_set('Asia/Manila');
$filter_m = isset($_GET['m']) ? intval($_GET['m']) : date('n');
$filter_y = isset($_GET['y']) ? intval($_GET['y']) : date('Y');
$start_of_month = sprintf("%04d-%02d-01", $filter_y, $filter_m);
$end_of_month = date('Y-m-t', strtotime($start_of_month));

$stores = $pdo->query("SELECT id, store_name, area FROM users WHERE role = 'store' ORDER BY area ASC, store_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// PROCESS STORE STATS
$store_stats = [];
foreach ($stores as $s) {
    $s_id = $s['id'];
    
    $stmt = $pdo->prepare("SELECT r.total_expenses, (r.cash_sales + r.bank_sales) as total_sales, COALESCE((SELECT SUM(cash_item + bank_item + cheque_item) FROM dsr_sales_items WHERE report_id = r.id), 0) as i_sales, COALESCE((SELECT SUM(cash_labor + bank_labor + cheque_labor) FROM dsr_sales_items WHERE report_id = r.id), 0) as l_sales FROM dsr_reports r WHERE r.store_id = ? AND r.report_date BETWEEN ? AND ?");
    $stmt->execute([$s_id, $start_of_month, $end_of_month]);
    $reports = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $t_sales = 0; $t_exp = 0; $t_item = 0; $t_labor = 0;
    foreach ($reports as $r) {
        $t_sales += floatval($r['total_sales']); $t_exp += floatval($r['total_expenses']); $t_item += floatval($r['i_sales']); $t_labor += floatval($r['l_sales']);
    }

    $stmt_fc = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM sales_forecasts WHERE store_id = ? AND status NOT IN ('COMPLETED', 'LOST / CANCELLED')");
    $stmt_fc->execute([$s_id]);
    $forecast = floatval($stmt_fc->fetchColumn());

    $net_profit = $t_sales - $t_exp;

    $store_stats[$s['area']][] = [
        'id' => $s_id, 'name' => $s['store_name'], 'item' => $t_item, 'labor' => $t_labor, 'overall' => $t_sales, 'profit' => $net_profit, 'forecast' => $forecast
    ];
}

// ==========================================
// ITEM SALES LEADERBOARD
// ==========================================
$stmt_leaderboard = $pdo->prepare("
    SELECT UPPER(TRIM(si.sales_agent)) as agent_name, u.store_name, SUM(si.cash_item + si.bank_item + si.cheque_item) as total_item_sales
    FROM dsr_sales_items si JOIN dsr_reports r ON si.report_id = r.id JOIN users u ON r.store_id = u.id
    WHERE r.report_date BETWEEN ? AND ? AND si.status NOT IN ('Cancelled', 'Advanced') AND si.sales_agent IS NOT NULL AND TRIM(si.sales_agent) != ''
    GROUP BY agent_name, u.store_name ORDER BY total_item_sales DESC
");
$stmt_leaderboard->execute([$start_of_month, $end_of_month]);
$agent_leaderboard = $stmt_leaderboard->fetchAll(PDO::FETCH_ASSOC);

// ==========================================
// COMMISSION EARNINGS LEADERBOARD
// ==========================================
$stmt_comm_leaderboard = $pdo->prepare("
    SELECT UPPER(TRIM(e.payee)) as agent_name, u.store_name, SUM(e.amount) as total_commission
    FROM dsr_expenses e JOIN dsr_reports r ON e.report_id = r.id JOIN users u ON r.store_id = u.id
    WHERE e.category = 'Commission' AND e.description = 'Sales Agent Commission' AND r.report_date BETWEEN ? AND ?
    GROUP BY agent_name, u.store_name ORDER BY total_commission DESC
");
$stmt_comm_leaderboard->execute([$start_of_month, $end_of_month]);
$comm_leaderboard = $stmt_comm_leaderboard->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Master Admin Dashboard</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        .animate-fade-in { animation: fadeIn 0.3s ease-out; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
        /* Scrollbars for the leaderboards */
        .lb-scroll::-webkit-scrollbar { width: 4px; }
        .lb-scroll::-webkit-scrollbar-track { background: #f1f1f1; }
        .lb-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
    </style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            
            <div class="flex items-center gap-4">
                <a href="admin_dashboard.php" class="bg-slate-700 hover:bg-slate-600 text-white px-3 py-1.5 rounded-lg text-sm font-bold transition flex items-center shadow-sm"><i class="fa-solid fa-arrow-left mr-2"></i> Main Menu</a>
                <div class="w-px h-6 bg-slate-700 mx-1"></div>
                <i class="fa-solid fa-user-shield text-xl text-yellow-400"></i>
                <h1 class="font-bold text-xl tracking-wide">Master Overview</h1>
            </div>

            <div class="flex items-center gap-4">
                <button onclick="openPipelineModal()" class="bg-indigo-600 hover:bg-indigo-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-indigo-700"><i class="fa-solid fa-funnel-dollar mr-1"></i> Global Pipeline</button>
                <button onclick="openAgentModal()" class="bg-pink-600 hover:bg-pink-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-pink-700"><i class="fa-solid fa-user-tie mr-1"></i> Agents</button>
                <a href="audit_logs.php" class="bg-slate-600 hover:bg-slate-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-slate-700"><i class="fa-solid fa-list-check mr-1"></i> Audit Logs</a>
                <button onclick="openUserModal()" class="bg-purple-600 hover:bg-purple-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-purple-700"><i class="fa-solid fa-users-gear mr-1"></i> Users</button>
                <button onclick="openAnnounceModal()" class="bg-blue-600 hover:bg-blue-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-blue-700"><i class="fa-solid fa-bullhorn mr-1"></i> Bulletin</button>
                <a href="backup_manager.php" class="bg-sky-600 hover:bg-sky-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-sky-700"><i class="fa-solid fa-database mr-1"></i> Backups</a>
                <button onclick="openDeleteModal()" class="bg-red-600 hover:bg-red-500 text-white px-4 py-1.5 rounded text-sm font-bold transition shadow border border-red-700"><i class="fa-solid fa-trash-can mr-1"></i> Data</button>
                <div class="w-px h-6 bg-slate-700 mx-2"></div>
                <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket mr-1"></i> Logout</a>
            </div>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8 pb-20">
        
        <?php if($success_msg): ?><div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-6 font-bold shadow-sm animate-fade-in"><i class="fa-solid fa-check-circle mr-2"></i> <?= $success_msg ?></div><?php endif; ?>
        <?php if($error_msg): ?><div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-6 font-bold shadow-sm animate-fade-in"><i class="fa-solid fa-triangle-exclamation mr-2"></i> <?= $error_msg ?></div><?php endif; ?>

        <?php if(!empty($pending_requests)): ?>
        <div class="bg-white rounded-xl shadow-md border border-yellow-400 mb-8 overflow-hidden animate-pulse">
            <div class="bg-yellow-50 px-5 py-3 border-b border-yellow-300">
                <h2 class="font-black text-yellow-800 uppercase tracking-wide text-sm"><i class="fa-solid fa-bell text-yellow-600 mr-2"></i> Action Required: Pending Edit Requests</h2>
            </div>
            <div class="divide-y divide-gray-100">
                <?php foreach($pending_requests as $req): ?>
                <div class="p-4 flex items-center justify-between hover:bg-gray-50 transition">
                    <div>
                        <p class="font-bold text-slate-800 text-lg"><?= htmlspecialchars($req['store_name']) ?> <span class="text-gray-400 font-normal mx-2">|</span> <span class="text-blue-600 font-mono"><?= date('F d, Y', strtotime($req['report_date'])) ?></span></p>
                        <p class="text-sm text-gray-600 mt-1"><span class="font-bold text-xs uppercase tracking-wider text-gray-400">Reason:</span> "<?= htmlspecialchars($req['reason']) ?>"</p>
                    </div>
                    <form method="POST" class="flex gap-3">
                        <input type="hidden" name="action" value="process_request">
                        <input type="hidden" name="request_id" value="<?= $req['id'] ?>">
                        <button type="submit" name="request_status" value="rejected" class="bg-gray-200 hover:bg-gray-300 text-gray-800 px-5 py-2.5 rounded-lg text-sm font-bold transition">Reject</button>
                        <button type="submit" name="request_status" value="approved" class="bg-green-600 hover:bg-green-500 text-white px-5 py-2.5 rounded-lg text-sm font-bold shadow-sm transition">Approve Edit</button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="flex justify-between items-center mb-8 bg-white p-4 rounded-xl shadow-sm border border-slate-200">
            <h2 class="text-xl font-bold text-slate-800">Store Performance</h2>
            <form method="GET" class="flex items-center gap-2">
                <select name="m" class="border border-slate-300 rounded px-3 py-1.5 text-sm font-bold text-slate-700 outline-none">
                    <?php for($i=1; $i<=12; $i++): ?>
                        <option value="<?= $i ?>" <?= $i == $filter_m ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$i,1)) ?></option>
                    <?php endfor; ?>
                </select>
                <input type="number" name="y" value="<?= $filter_y ?>" class="border border-slate-300 rounded px-3 py-1.5 text-sm font-bold text-slate-700 outline-none w-24">
                <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-1.5 rounded font-bold text-sm transition shadow-sm">View Month</button>
            </form>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-10">
            
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden flex flex-col h-[500px]">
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

            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden flex flex-col h-[500px]">
                <div class="bg-gradient-to-r from-emerald-100 to-emerald-50 px-5 py-4 border-b border-emerald-200 flex justify-between items-center shrink-0">
                    <h2 class="font-black text-emerald-900 uppercase tracking-wide text-sm flex items-center gap-2">
                        <i class="fa-solid fa-hand-holding-dollar text-emerald-500 text-lg"></i> Top Agents (By Commission Earned)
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

        <?php foreach ($store_stats as $area_name => $stores_in_area): ?>
            <div class="mb-10">
                <h3 class="text-lg font-black text-slate-800 border-b-2 border-slate-300 pb-2 mb-4 uppercase tracking-widest text-indigo-900">
                    <i class="fa-solid fa-map-location-dot mr-2 text-indigo-500"></i> <?= htmlspecialchars($area_name) ?> STORES
                </h3>
                
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
                    <?php foreach ($stores_in_area as $st): ?>
                        <a href="store_calendar.php?store_id=<?= $st['id'] ?>&m=<?= $filter_m ?>&y=<?= $filter_y ?>" class="block group">
                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden hover:shadow-md hover:border-blue-300 transition-all duration-200 h-full flex flex-col relative">
                                <?php if($st['forecast'] > 0): ?>
                                    <div class="absolute -top-1 -right-1 bg-indigo-500 text-white text-[9px] font-black px-2 py-0.5 rounded-bl-lg shadow uppercase tracking-widest z-10"><i class="fa-solid fa-fire mr-1"></i> Active Pipeline</div>
                                <?php endif; ?>
                                <div class="bg-slate-50 border-b border-slate-200 px-4 py-3 group-hover:bg-blue-50 transition">
                                    <h4 class="font-black text-slate-800 text-center uppercase tracking-wide group-hover:text-blue-700"><?= htmlspecialchars($st['name']) ?></h4>
                                </div>
                                <div class="p-4 space-y-3 flex-grow">
                                    <div class="flex justify-between items-end border-b border-dashed border-gray-200 pb-2">
                                        <span class="text-xs font-bold text-gray-500 uppercase">Item Sales</span>
                                        <span class="font-mono text-sm font-semibold text-slate-700">₱ <?= number_format($st['item'], 2) ?></span>
                                    </div>
                                    <div class="flex justify-between items-end border-b border-dashed border-gray-200 pb-2">
                                        <span class="text-xs font-bold text-gray-500 uppercase">Labor</span>
                                        <span class="font-mono text-sm font-semibold text-slate-700">₱ <?= number_format($st['labor'], 2) ?></span>
                                    </div>
                                    <div class="flex justify-between items-end border-b border-dashed border-gray-200 pb-2">
                                        <span class="text-xs font-bold text-indigo-600 uppercase">Pipeline</span>
                                        <span class="font-mono text-sm font-bold text-indigo-700">₱ <?= number_format($st['forecast'], 2) ?></span>
                                    </div>
                                    <div class="flex justify-between items-end pt-1">
                                        <span class="text-xs font-black text-slate-800 uppercase tracking-wide">Net Profit</span>
                                        <span class="font-mono text-lg font-black text-green-600">₱ <?= number_format($st['profit'], 2) ?></span>
                                    </div>
                                </div>
                                <div class="bg-slate-100 text-center py-2 text-[10px] font-bold text-slate-500 uppercase tracking-widest group-hover:bg-blue-600 group-hover:text-white transition">
                                    View Calendar <i class="fa-solid fa-arrow-right ml-1"></i>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>

    </div>

    <div id="agentModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl w-[600px] flex flex-col max-h-[90vh] animate-fade-in border-t-4 border-pink-600 overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center bg-slate-50">
                <h3 class="text-xl font-black text-pink-800 flex items-center gap-2"><i class="fa-solid fa-user-tie text-pink-500"></i> Manage Sales Agents</h3>
                <button type="button" onclick="closeAgentModal()" class="text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button>
            </div>
            <div class="p-6 overflow-y-auto bg-white">
                <form method="POST" class="mb-6 border-b border-gray-200 pb-6">
                    <input type="hidden" name="action" value="add_agent">
                    <label class="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">Add New Sales Agent</label>
                    <div class="flex gap-2">
                        <input type="text" name="agent_name" class="flex-1 border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-pink-500 outline-none uppercase font-bold" placeholder="e.g. JUAN DELA CRUZ" required>
                        <button type="submit" class="bg-pink-600 hover:bg-pink-700 text-white font-bold px-6 py-2 rounded-lg shadow-md transition text-sm">Add Agent</button>
                    </div>
                </form>
                <h4 class="text-xs font-bold text-gray-500 uppercase tracking-wide mb-3">Active Sales Agents</h4>
                <div class="grid grid-cols-2 gap-3">
                    <?php if(empty($all_agents)): ?>
                        <p class="text-sm text-gray-400 italic col-span-2">No active agents.</p>
                    <?php else: ?>
                        <?php foreach($all_agents as $ag): ?>
                        <div class="bg-slate-50 px-4 py-2 rounded-lg border border-slate-200 flex justify-between items-center">
                            <span class="text-sm font-bold text-slate-700 uppercase"><?= htmlspecialchars($ag['name']) ?></span>
                            <form method="POST" onsubmit="return confirm('Remove this agent?');" class="m-0 p-0">
                                <input type="hidden" name="action" value="delete_agent">
                                <input type="hidden" name="agent_id" value="<?= $ag['id'] ?>">
                                <button type="submit" class="text-red-400 hover:text-red-600 transition"><i class="fa-solid fa-trash"></i></button>
                            </form>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div id="pipelineModal" class="fixed inset-0 bg-gray-900 bg-opacity-80 hidden items-center justify-center z-[150] backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl w-[95%] max-w-7xl flex flex-col h-[90vh] animate-fade-in border-t-4 border-indigo-600 overflow-hidden relative">
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center bg-slate-50">
                <h3 class="text-2xl font-black text-indigo-900 flex items-center gap-2"><i class="fa-solid fa-funnel-dollar text-indigo-600"></i> Global Sales Pipeline</h3>
                <button type="button" onclick="closePipelineModal()" class="text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-2xl"></i></button>
            </div>
            
            <div class="bg-white p-4 border-b border-gray-200 flex justify-between items-center gap-4 shadow-sm z-10">
                <div class="relative w-1/3">
                    <i class="fa-solid fa-search absolute left-3 top-2.5 text-gray-400"></i>
                    <input type="text" id="pipeSearch" onkeyup="filterPipeline()" placeholder="Search clients, branches, or agents..." class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-lg text-sm outline-none focus:ring-2 focus:ring-indigo-400">
                </div>
                <div class="flex gap-2">
                    <select id="pipeStatus" onchange="filterPipeline()" class="border border-gray-300 rounded-lg px-3 py-2 text-sm font-bold text-slate-700 outline-none focus:ring-2 focus:ring-indigo-400">
                        <option value="ALL">All Statuses</option>
                        <option value="ACTIVE" selected>All Active (Hide Completed/Lost)</option>
                        <option value="NEW INQUIRY">NEW INQUIRY</option>
                        <option value="FOR SITE INSPECTION">FOR SITE INSPECTION</option>
                        <option value="QUOTATION SENT">QUOTATION SENT</option>
                        <option value="FOR CLIENT APPROVAL">FOR CLIENT APPROVAL</option>
                        <option value="FOR FOLLOW UP">FOR FOLLOW UP</option>
                        <option value="IN PROGRESS">IN PROGRESS</option>
                        <option value="COMPLETED">COMPLETED (Won)</option>
                        <option value="LOST / CANCELLED">LOST / CANCELLED</option>
                    </select>
                </div>
            </div>

            <div class="overflow-y-auto flex-grow bg-slate-100 p-4">
                <div class="bg-white rounded-lg shadow border border-gray-200 overflow-hidden">
                    <table class="w-full text-left text-sm" id="pipelineTable">
                        <thead class="bg-indigo-50 text-[10px] text-indigo-900 uppercase font-black tracking-wider sticky top-0 shadow-sm z-10">
                            <tr>
                                <th class="p-3 border-b">Branch / Agent</th>
                                <th class="p-3 border-b">Client / Project</th>
                                <th class="p-3 border-b text-right">Potential Value</th>
                                <th class="p-3 border-b text-center w-40">Status</th>
                                <th class="p-3 border-b text-center w-32">Last Update</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100" id="pipelineBody">
                            <?php if(empty($global_pipeline)): ?>
                                <tr id="emptyPipe"><td colspan="5" class="p-8 text-center text-gray-400 italic">No forecast records found globally.</td></tr>
                            <?php else: ?>
                                <?php foreach($global_pipeline as $p): ?>
                                    <?php 
                                        $st = $p['status']; $bg = 'bg-gray-100 text-gray-700';
                                        if($st == 'NEW INQUIRY') $bg = 'bg-blue-100 text-blue-700 border-blue-200';
                                        elseif($st == 'FOR SITE INSPECTION') $bg = 'bg-yellow-100 text-yellow-700 border-yellow-200';
                                        elseif($st == 'QUOTATION SENT') $bg = 'bg-purple-100 text-purple-700 border-purple-200';
                                        elseif($st == 'FOR CLIENT APPROVAL') $bg = 'bg-orange-100 text-orange-700 border-orange-200';
                                        elseif($st == 'FOR FOLLOW UP') $bg = 'bg-pink-100 text-pink-700 border-pink-200';
                                        elseif($st == 'IN PROGRESS') $bg = 'bg-teal-100 text-teal-700 border-teal-200';
                                        elseif($st == 'COMPLETED') $bg = 'bg-green-100 text-green-700 border-green-200 opacity-50';
                                        elseif($st == 'LOST / CANCELLED') $bg = 'bg-red-100 text-red-700 border-red-200 opacity-50 line-through';
                                        $isActive = ($st !== 'COMPLETED' && $st !== 'LOST / CANCELLED') ? 'true' : 'false';
                                    ?>
                                <tr class="hover:bg-indigo-50 transition pipe-row" data-status="<?= htmlspecialchars($st) ?>" data-active="<?= $isActive ?>">
                                    <td class="p-3 align-top">
                                        <div class="font-black text-indigo-700 uppercase tracking-wide text-xs"><?= htmlspecialchars($p['store_name']) ?></div>
                                        <div class="text-[10px] text-gray-500 font-bold uppercase mt-0.5"><i class="fa-solid fa-user-tie mr-1"></i><?= htmlspecialchars($p['sales_agent']) ?></div>
                                    </td>
                                    <td class="p-3 align-top">
                                        <div class="font-bold text-slate-800"><?= htmlspecialchars($p['client_name']) ?></div>
                                        <div class="text-[10px] text-gray-500 mt-0.5 line-clamp-2 max-w-sm"><?= htmlspecialchars($p['project_description']) ?></div>
                                    </td>
                                    <td class="p-3 align-top text-right font-mono font-black text-slate-800">₱<?= number_format($p['amount'], 2) ?></td>
                                    <td class="p-3 align-top text-center"><span class="text-[9px] font-black uppercase tracking-widest px-2 py-1 border rounded block <?= $bg ?>"><?= $st ?></span></td>
                                    <td class="p-3 align-top text-center text-xs font-medium <?= ($isActive == 'true' && strtotime($p['last_follow_up']) < strtotime('-7 days')) ? 'text-red-500 font-bold animate-pulse' : 'text-gray-500' ?>"><?= $p['last_follow_up'] ? date('M d, y', strtotime($p['last_follow_up'])) : '-' ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                        <tfoot class="bg-indigo-900 text-white font-bold sticky bottom-0">
                            <tr>
                                <td colspan="2" class="p-3 text-right uppercase tracking-widest text-xs">Total Visible Pipeline:</td>
                                <td class="p-3 text-right font-mono text-lg" id="pipeTotal">₱0.00</td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div id="userModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl w-[400px] animate-fade-in border-t-4 border-purple-600 overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center bg-slate-50"><h3 class="text-xl font-black text-purple-800 flex items-center gap-2"><i class="fa-solid fa-users text-purple-500"></i> Manage Users</h3><button type="button" onclick="closeUserModal()" class="text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button></div>
            <form method="POST" class="p-6"><input type="hidden" name="action" value="reset_password"><div class="mb-4"><label class="block text-xs font-bold text-gray-600 uppercase mb-1">Select User Account</label><select name="target_user_id" class="w-full border border-gray-300 rounded-lg p-2.5 text-sm font-bold outline-none focus:ring-2 focus:ring-purple-500" required><option value="">-- Choose Account --</option><?php foreach($all_users as $u): ?><option value="<?= $u['id'] ?>"><?= htmlspecialchars($u['store_name']) ?> (<?= strtoupper($u['role']) ?>)</option><?php endforeach; ?></select></div><div class="mb-6"><label class="block text-xs font-bold text-gray-600 uppercase mb-1">New Password</label><input type="text" name="new_password" class="w-full border border-gray-300 rounded-lg p-2.5 text-sm font-mono outline-none focus:ring-2 focus:ring-purple-500" placeholder="Type new password..." required minlength="4"></div><div class="flex gap-3 pt-2"><button type="button" onclick="closeUserModal()" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-800 py-2.5 rounded-lg font-bold text-sm transition">Cancel</button><button type="submit" class="flex-1 bg-purple-600 hover:bg-purple-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition">Update Password</button></div></form>
        </div>
    </div>

    <div id="announceModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl w-[600px] flex flex-col max-h-[90vh] animate-fade-in border-t-4 border-blue-600 overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-200 flex justify-between items-center bg-slate-50"><h3 class="text-xl font-black text-blue-800 flex items-center gap-2"><i class="fa-solid fa-bullhorn text-blue-500"></i> Manage Announcements</h3><button type="button" onclick="closeAnnounceModal()" class="text-gray-400 hover:text-gray-600"><i class="fa-solid fa-times text-xl"></i></button></div>
            <div class="p-6 overflow-y-auto bg-white"><form method="POST" class="mb-6"><input type="hidden" name="action" value="add_announcement"><label class="block text-xs font-bold text-gray-500 uppercase tracking-wide mb-2">Publish New Announcement</label><textarea name="announcement_message" rows="3" class="w-full border border-gray-300 rounded-lg p-3 text-sm focus:ring-2 focus:ring-blue-500 outline-none mb-2 shadow-inner" placeholder="Type message for all branches..." required></textarea><button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-2 rounded-lg shadow-md transition uppercase text-sm tracking-wide">Publish to Branches</button></form><h4 class="text-xs font-bold text-gray-500 uppercase tracking-wide mb-3 border-b pb-2">Active Announcements</h4><div class="space-y-3"><?php if(empty($announcements)): ?><p class="text-sm text-gray-400 italic text-center py-4">No active announcements.</p><?php else: ?><?php foreach($announcements as $a): ?><div class="bg-slate-50 p-4 rounded-lg border border-slate-200 flex justify-between items-start gap-4"><div class="flex-1"><p class="text-[10px] text-blue-500 font-bold mb-1 uppercase tracking-wider"><?= date('M d, Y h:i A', strtotime($a['created_at'])) ?></p><p class="text-sm text-slate-700 leading-snug"><?= nl2br(htmlspecialchars($a['message'])) ?></p></div><form method="POST" onsubmit="return confirm('Delete this announcement?');"><input type="hidden" name="action" value="delete_announcement"><input type="hidden" name="announcement_id" value="<?= $a['id'] ?>"><button type="submit" class="text-red-400 hover:text-red-600 transition p-1"><i class="fa-solid fa-trash"></i></button></form></div><?php endforeach; ?><?php endif; ?></div></div>
        </div>
    </div>

    <div id="deleteModal" class="fixed inset-0 bg-gray-900 bg-opacity-60 hidden items-center justify-center z-50 backdrop-blur-sm">
        <div class="bg-white rounded-xl shadow-2xl w-[500px] animate-fade-in relative border-t-4 border-red-600 overflow-hidden">
            <button type="button" onclick="closeDeleteModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600 z-10"><i class="fa-solid fa-times text-xl"></i></button><div class="bg-red-50 px-6 py-4 border-b border-red-100"><h3 class="text-xl font-black text-red-700 flex items-center gap-2"><i class="fa-solid fa-triangle-exclamation"></i> Data Management</h3></div>
            <form method="POST" class="p-6"><input type="hidden" name="action" value="delete_records"><div class="mb-6 flex gap-4"><label class="flex-1 cursor-pointer"><input type="radio" name="delete_type" value="specific" class="peer hidden" checked onchange="toggleDeleteMode()"><div class="text-center py-3 border border-gray-300 rounded-lg peer-checked:bg-blue-50 peer-checked:border-blue-500 peer-checked:text-blue-700 text-sm font-bold transition">Specific Records</div></label><label class="flex-1 cursor-pointer"><input type="radio" name="delete_type" value="all" class="peer hidden" onchange="toggleDeleteMode()"><div class="text-center py-3 border border-gray-300 rounded-lg peer-checked:bg-red-50 peer-checked:border-red-600 peer-checked:text-red-700 text-sm font-bold transition">Wipe ALL Data</div></label></div><div id="specificOptions" class="space-y-4 bg-gray-50 p-4 rounded-lg border border-gray-200"><div><label class="block text-xs font-bold text-gray-600 uppercase mb-1">Target Branch</label><select name="target_store_id" class="w-full border border-gray-300 rounded p-2 text-sm font-bold outline-none focus:ring-2 focus:ring-blue-400"><option value="all">-- All Branches --</option><?php foreach($stores as $s): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['store_name']) ?></option><?php endforeach; ?></select></div><div class="grid grid-cols-2 gap-4"><div><label class="block text-xs font-bold text-gray-600 uppercase mb-1">Start Date</label><input type="date" name="del_start_date" class="w-full border border-gray-300 rounded p-2 text-sm outline-none focus:ring-2 focus:ring-blue-400" value="<?= date('Y-m-01') ?>"></div><div><label class="block text-xs font-bold text-gray-600 uppercase mb-1">End Date</label><input type="date" name="del_end_date" class="w-full border border-gray-300 rounded p-2 text-sm outline-none focus:ring-2 focus:ring-blue-400" value="<?= date('Y-m-t') ?>"></div></div></div><div id="allOptions" class="hidden space-y-4 bg-red-50 p-4 rounded-lg border border-red-200 text-center"><i class="fa-solid fa-skull-crossbones text-4xl text-red-500 mb-2"></i><p class="text-sm font-bold text-red-800 leading-snug">WARNING: This will permanently erase ALL daily reports from the system. This cannot be undone.</p><div class="pt-2"><label class="block text-xs font-bold text-red-600 uppercase mb-1">Type "DELETE" to confirm</label><input type="text" name="confirm_text" id="confirmText" class="w-full border border-red-300 rounded p-2 text-center text-lg font-black tracking-widest outline-none focus:ring-2 focus:ring-red-500" placeholder="DELETE"></div></div><div class="flex gap-3 mt-6 pt-4 border-t border-gray-200"><button type="button" onclick="closeDeleteModal()" class="flex-1 bg-gray-200 hover:bg-gray-300 text-gray-800 py-2.5 rounded-lg font-bold text-sm transition">Cancel</button><button type="submit" id="executeDeleteBtn" class="flex-1 bg-blue-600 hover:bg-blue-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition">Delete Selected</button></div></form>
        </div>
    </div>

    <script>
        function openUserModal() { document.getElementById('userModal').classList.remove('hidden'); document.getElementById('userModal').classList.add('flex'); }
        function closeUserModal() { document.getElementById('userModal').classList.add('hidden'); document.getElementById('userModal').classList.remove('flex'); }
        function openAnnounceModal() { document.getElementById('announceModal').classList.remove('hidden'); document.getElementById('announceModal').classList.add('flex'); }
        function closeAnnounceModal() { document.getElementById('announceModal').classList.add('hidden'); document.getElementById('announceModal').classList.remove('flex'); }
        function openDeleteModal() { document.getElementById('deleteModal').classList.remove('hidden'); document.getElementById('deleteModal').classList.add('flex'); toggleDeleteMode(); }
        function closeDeleteModal() { document.getElementById('deleteModal').classList.add('hidden'); document.getElementById('deleteModal').classList.remove('flex'); document.getElementById('confirmText').value = ''; }
        function openAgentModal() { document.getElementById('agentModal').classList.remove('hidden'); document.getElementById('agentModal').classList.add('flex'); }
        function closeAgentModal() { document.getElementById('agentModal').classList.add('hidden'); document.getElementById('agentModal').classList.remove('flex'); }
        
        function toggleDeleteMode() {
            const type = document.querySelector('input[name="delete_type"]:checked').value;
            const specificDiv = document.getElementById('specificOptions'); const allDiv = document.getElementById('allOptions'); const btn = document.getElementById('executeDeleteBtn');
            if (type === 'specific') { specificDiv.classList.remove('hidden'); allDiv.classList.add('hidden'); btn.innerText = "Delete Selected Records"; btn.className = "flex-1 bg-blue-600 hover:bg-blue-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition"; } 
            else { specificDiv.classList.add('hidden'); allDiv.classList.remove('hidden'); btn.innerText = "PERMANENTLY WIPE DATA"; btn.className = "flex-1 bg-red-600 hover:bg-red-700 text-white py-2.5 rounded-lg font-bold text-sm shadow transition animate-pulse"; }
        }

        // PIPELINE LOGIC
        function openPipelineModal() { 
            document.getElementById('pipelineModal').classList.remove('hidden'); 
            document.getElementById('pipelineModal').classList.add('flex'); 
            filterPipeline(); 
        }
        function closePipelineModal() { 
            document.getElementById('pipelineModal').classList.add('hidden'); 
            document.getElementById('pipelineModal').classList.remove('flex'); 
        }

        function filterPipeline() {
            const search = document.getElementById("pipeSearch").value.toUpperCase();
            const statusFilter = document.getElementById("pipeStatus").value;
            const rows = document.querySelectorAll(".pipe-row");
            let sum = 0;

            rows.forEach(row => {
                const text = row.innerText.toUpperCase();
                const rowStatus = row.getAttribute('data-status');
                const isActive = row.getAttribute('data-active');
                
                let matchesSearch = (text.indexOf(search) > -1);
                let matchesStatus = false;

                if (statusFilter === 'ALL') { matchesStatus = true; } 
                else if (statusFilter === 'ACTIVE') { matchesStatus = (isActive === 'true'); }
                else { matchesStatus = (rowStatus === statusFilter); }

                if (matchesSearch && matchesStatus) {
                    row.style.display = "";
                    let amtText = row.cells[2].innerText.replace(/[^0-9.-]+/g,"");
                    sum += parseFloat(amtText) || 0;
                } else {
                    row.style.display = "none";
                }
            });

            document.getElementById('pipeTotal').innerText = '₱' + sum.toLocaleString('en-US', {minimumFractionDigits: 2});
        }
    </script>
</body>
</html>