<?php
session_start();
require 'includes/db.php';

// SECURITY: MASTER ADMIN ONLY
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') { 
    header("Location: index.php"); 
    exit; 
}

// FETCH LOGS
$stmt = $pdo->query("
    SELECT a.*, u.store_name, u.role 
    FROM audit_logs a 
    LEFT JOIN users u ON a.user_id = u.id 
    ORDER BY a.created_at DESC 
    LIMIT 500
");
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

function getActionBadge($action) {
    if (strpos($action, 'DELETE') !== false || strpos($action, 'WIPE') !== false) {
        return '<span class="bg-red-100 text-red-700 border border-red-300 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-widest">' . $action . '</span>';
    } elseif (strpos($action, 'OVERRIDE') !== false) {
        return '<span class="bg-orange-100 text-orange-700 border border-orange-300 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-widest">' . $action . '</span>';
    } elseif (strpos($action, 'APPROVED') !== false || strpos($action, 'SUBMITTED') !== false) {
        return '<span class="bg-green-100 text-green-700 border border-green-300 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-widest">' . $action . '</span>';
    } elseif (strpos($action, 'REQUESTED') !== false || strpos($action, 'DRAFTED') !== false) {
        return '<span class="bg-blue-100 text-blue-700 border border-blue-300 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-widest">' . $action . '</span>';
    } else {
        return '<span class="bg-gray-100 text-gray-700 border border-gray-300 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-widest">' . $action . '</span>';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>System Audit Logs</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }</style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="global_reports.php" class="bg-slate-700 hover:bg-slate-600 text-white px-3 py-1.5 rounded-lg text-sm font-bold transition flex items-center shadow-sm">
                    <i class="fa-solid fa-arrow-left mr-2"></i> Dashboard
                </a>
                <div class="w-px h-6 bg-slate-700 mx-1"></div>
                <i class="fa-solid fa-list-check text-xl text-indigo-400"></i>
                <h1 class="font-bold text-xl tracking-wide">System Audit Logs</h1>
            </div>
            <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket mr-1"></i> Logout</a>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8 pb-20">
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="bg-slate-50 px-5 py-4 border-b border-slate-200 flex justify-between items-center">
                <h2 class="font-bold text-slate-800 uppercase tracking-wide text-sm"><i class="fa-solid fa-shoe-prints text-indigo-500 mr-2"></i> Recent Activity (Last 500 actions)</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold tracking-wider">
                        <tr>
                            <th class="p-4 border-b w-40">Timestamp</th>
                            <th class="p-4 border-b w-48">User / Branch</th>
                            <th class="p-4 border-b w-40">Action</th>
                            <th class="p-4 border-b">Details</th>
                            <th class="p-4 border-b w-32">IP Address</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-xs">
                        <?php if(empty($logs)): ?>
                            <tr><td colspan="5" class="p-8 text-center text-gray-400 italic">No logs recorded yet.</td></tr>
                        <?php else: ?>
                            <?php foreach($logs as $log): ?>
                            <tr class="hover:bg-slate-50 transition">
                                <td class="p-4 font-mono text-gray-500"><?= date('M d, Y h:i A', strtotime($log['created_at'])) ?></td>
                                <td class="p-4 font-bold <?= $log['role'] === 'admin' ? 'text-purple-700' : 'text-blue-700' ?>">
                                    <?= htmlspecialchars($log['store_name'] ?? 'Unknown User') ?>
                                    <?php if($log['role'] === 'admin') echo '<i class="fa-solid fa-shield-halved ml-1" title="Master Admin"></i>'; ?>
                                </td>
                                <td class="p-4"><?= getActionBadge($log['action']) ?></td>
                                <td class="p-4 text-gray-700 font-medium"><?= htmlspecialchars($log['details']) ?></td>
                                <td class="p-4 font-mono text-[10px] text-gray-400"><?= htmlspecialchars($log['ip_address']) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>