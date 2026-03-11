<?php
session_start();
require 'includes/db.php';
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') { header("Location: index.php"); exit; }

// ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        // TECHNICIANS
        if ($_POST['type'] === 'tech') {
            if ($_POST['action'] === 'add') {
                $pdo->prepare("INSERT INTO technicians (name, status) VALUES (?, 'Active')")->execute([$_POST['name']]);
            } elseif ($_POST['action'] === 'toggle') {
                $pdo->prepare("UPDATE technicians SET status = IF(status='Active','Inactive','Active') WHERE id = ?")->execute([$_POST['id']]);
            } elseif ($_POST['action'] === 'delete') {
                $pdo->prepare("DELETE FROM technicians WHERE id = ?")->execute([$_POST['id']]);
            }
        }
        // ADMINS
        elseif ($_POST['type'] === 'admin') {
            if ($_POST['action'] === 'add') {
                $pdo->prepare("INSERT INTO users (username, password, role, store_name) VALUES (?, ?, 'admin', 'Master Admin')")->execute([$_POST['username'], password_hash($_POST['password'], PASSWORD_DEFAULT)]);
            } elseif ($_POST['action'] === 'delete') {
                $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$_POST['id']]);
            }
        }
        header("Location: manage_users.php"); exit;
    }
}

$techs = $pdo->query("SELECT * FROM technicians ORDER BY name ASC")->fetchAll();
$admins = $pdo->query("SELECT * FROM users WHERE role = 'admin'")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Users & Techs</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        tailwind.config = { darkMode: 'class', theme: { extend: { colors: { darkbg: '#0f172a', darkcard: '#1e293b' } } } }
        if (localStorage.getItem('theme') === 'dark') document.documentElement.classList.add('dark');
    </script>
</head>
<body class="bg-gray-50 text-slate-800 dark:bg-darkbg dark:text-slate-200 transition-colors duration-300">

    <div class="flex h-screen">
        <aside class="w-64 bg-slate-900 text-white flex flex-col dark:border-r dark:border-slate-700">
            <div class="p-6 border-b border-slate-800"><h1 class="font-bold text-lg">MASTER ADMIN</h1></div>
            <nav class="flex-1 p-4 space-y-2">
                <a href="admin_dashboard.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded"><i class="fa-solid fa-chart-pie w-6"></i> Dashboard</a>
                <a href="manage_stores.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded"><i class="fa-solid fa-store w-6"></i> Stores</a>
                <a href="#" class="block bg-slate-800 text-white px-4 py-3 rounded border-l-4 border-orange-500"><i class="fa-solid fa-users w-6"></i> Users</a>
                <a href="global_reports.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded"><i class="fa-solid fa-file-invoice w-6"></i> Reports</a>
            </nav>
        </aside>

        <main class="flex-1 p-8 overflow-y-auto grid grid-cols-2 gap-8">
            
            <div>
                <div class="flex justify-between items-center mb-4">
                    <h2 class="text-xl font-bold text-indigo-900 dark:text-indigo-400">Technicians</h2>
                    <form method="POST" class="flex gap-2">
                        <input type="hidden" name="type" value="tech"><input type="hidden" name="action" value="add">
                        <input type="text" name="name" placeholder="New Tech Name" class="border p-2 rounded text-xs dark:bg-slate-800 dark:border-slate-600" required>
                        <button type="submit" class="bg-indigo-600 text-white px-3 py-1 rounded text-xs font-bold hover:bg-indigo-700">Add</button>
                    </form>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden dark:bg-darkcard dark:border-slate-700">
                    <table class="w-full text-left">
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                            <?php foreach ($techs as $t): ?>
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                <td class="p-3 font-bold"><?= htmlspecialchars($t['name']) ?></td>
                                <td class="p-3 text-right flex justify-end gap-2">
                                    <form method="POST">
                                        <input type="hidden" name="type" value="tech"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $t['id'] ?>">
                                        <button class="text-xs px-2 py-1 rounded font-bold <?= $t['status']=='Active'?'bg-green-100 text-green-700':'bg-gray-100 text-gray-500' ?>"><?= $t['status'] ?></button>
                                    </form>
                                    <form method="POST" onsubmit="return confirm('Remove this technician?')">
                                        <input type="hidden" name="type" value="tech"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $t['id'] ?>">
                                        <button class="text-red-400 hover:text-red-600"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <div class="flex justify-between items-center mb-4">
                    <h2 class="text-xl font-bold text-slate-800 dark:text-white">Admin Accounts</h2>
                    <button onclick="document.getElementById('addAdminModal').classList.remove('hidden')" class="bg-slate-800 text-white px-3 py-2 rounded text-xs font-bold hover:bg-black">New Admin</button>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden dark:bg-darkcard dark:border-slate-700">
                    <table class="w-full text-left">
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                            <?php foreach ($admins as $a): ?>
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                                <td class="p-3 font-mono"><?= htmlspecialchars($a['username']) ?></td>
                                <td class="p-3 text-right">
                                    <?php if($a['id'] != $_SESSION['user_id']): ?>
                                    <form method="POST" onsubmit="return confirm('Delete this admin?')">
                                        <input type="hidden" name="type" value="admin"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $a['id'] ?>">
                                        <button class="text-red-400 hover:text-red-600"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                    <?php else: ?>
                                    <span class="text-xs text-gray-400 italic">Current</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        </main>
    </div>

    <div id="addAdminModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-50">
        <form method="POST" class="bg-white p-6 rounded-lg w-80 dark:bg-darkcard">
            <h3 class="font-bold mb-4 dark:text-white">Add Admin</h3>
            <input type="hidden" name="type" value="admin"><input type="hidden" name="action" value="add">
            <input type="text" name="username" placeholder="Username" class="w-full border p-2 rounded mb-2 text-sm dark:bg-slate-800 dark:border-slate-600" required>
            <input type="password" name="password" placeholder="Password" class="w-full border p-2 rounded mb-4 text-sm dark:bg-slate-800 dark:border-slate-600" required>
            <div class="flex justify-end gap-2">
                <button type="button" onclick="this.closest('#addAdminModal').classList.add('hidden')" class="text-sm text-gray-500">Cancel</button>
                <button type="submit" class="bg-slate-800 text-white px-4 py-2 rounded text-sm font-bold">Create</button>
            </div>
        </form>
    </div>

</body>
</html>