<?php
session_start();
require 'includes/db.php';
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') { header("Location: index.php"); exit; }

// HANDLE ACTIONS
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        if ($_POST['action'] === 'add') {
            $stmt = $pdo->prepare("INSERT INTO users (username, password, role, store_name) VALUES (?, ?, 'store', ?)");
            $stmt->execute([$_POST['username'], password_hash($_POST['password'], PASSWORD_DEFAULT), $_POST['store_name']]);
        } elseif ($_POST['action'] === 'delete') {
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$_POST['id']]);
        } elseif ($_POST['action'] === 'edit') {
            $sql = "UPDATE users SET username = ?, store_name = ? WHERE id = ?";
            $params = [$_POST['username'], $_POST['store_name'], $_POST['id']];
            if (!empty($_POST['password'])) {
                $sql = "UPDATE users SET username = ?, store_name = ?, password = ? WHERE id = ?";
                $params = [$_POST['username'], $_POST['store_name'], password_hash($_POST['password'], PASSWORD_DEFAULT), $_POST['id']];
            }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }
        header("Location: manage_stores.php"); exit;
    }
}

$stores = $pdo->query("SELECT * FROM users WHERE role = 'store' ORDER BY store_name ASC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Manage Stores</title>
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
                <a href="#" class="block bg-slate-800 text-white px-4 py-3 rounded border-l-4 border-orange-500"><i class="fa-solid fa-store w-6"></i> Stores</a>
                <a href="manage_users.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded"><i class="fa-solid fa-users w-6"></i> Users</a>
                <a href="global_reports.php" class="block text-slate-400 hover:bg-slate-800 px-4 py-3 rounded"><i class="fa-solid fa-file-invoice w-6"></i> Reports</a>
            </nav>
        </aside>

        <main class="flex-1 p-8 overflow-y-auto">
            <div class="flex justify-between items-center mb-8">
                <h2 class="text-2xl font-bold">Manage Store Accounts</h2>
                <button onclick="document.getElementById('addModal').classList.remove('hidden')" class="bg-orange-500 hover:bg-orange-600 text-white px-4 py-2 rounded font-bold shadow"><i class="fa-solid fa-plus mr-2"></i>Add New Store</button>
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden dark:bg-darkcard dark:border-slate-700">
                <table class="w-full text-left border-collapse">
                    <thead class="bg-slate-100 text-slate-500 uppercase text-xs font-bold dark:bg-slate-900 dark:text-slate-400">
                        <tr><th class="p-4">Store Name</th><th class="p-4">Username</th><th class="p-4 text-center">Actions</th></tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700 text-sm">
                        <?php foreach ($stores as $s): ?>
                        <tr class="hover:bg-slate-50 dark:hover:bg-slate-800/50">
                            <td class="p-4 font-bold"><?= htmlspecialchars($s['store_name']) ?></td>
                            <td class="p-4 font-mono"><?= htmlspecialchars($s['username']) ?></td>
                            <td class="p-4 text-center gap-2 flex justify-center">
                                <button onclick="openEdit(<?= $s['id'] ?>, '<?= $s['username'] ?>', '<?= $s['store_name'] ?>')" class="text-blue-500 hover:bg-blue-50 p-2 rounded"><i class="fa-solid fa-pen"></i></button>
                                <form method="POST" onsubmit="return confirm('Delete this store?');" class="inline">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                                    <button type="submit" class="text-red-500 hover:bg-red-50 p-2 rounded"><i class="fa-solid fa-trash"></i></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </main>
    </div>

    <div id="addModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-50">
        <form method="POST" class="bg-white p-6 rounded-lg w-96 dark:bg-darkcard">
            <h3 class="font-bold text-lg mb-4 dark:text-white">Add Store</h3>
            <input type="hidden" name="action" value="add">
            <div class="space-y-3">
                <input type="text" name="store_name" placeholder="Store Name (e.g. Cubao)" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required>
                <input type="text" name="username" placeholder="Login Username" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required>
                <input type="password" name="password" placeholder="Password" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required>
            </div>
            <div class="mt-4 flex gap-2 justify-end">
                <button type="button" onclick="this.closest('#addModal').classList.add('hidden')" class="px-4 py-2 text-sm text-gray-500 hover:bg-gray-100 rounded">Cancel</button>
                <button type="submit" class="px-4 py-2 text-sm bg-orange-500 text-white rounded font-bold hover:bg-orange-600">Create</button>
            </div>
        </form>
    </div>

    <div id="editModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-50">
        <form method="POST" class="bg-white p-6 rounded-lg w-96 dark:bg-darkcard">
            <h3 class="font-bold text-lg mb-4 dark:text-white">Edit Store</h3>
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="id" id="edit_id">
            <div class="space-y-3">
                <input type="text" name="store_name" id="edit_name" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required>
                <input type="text" name="username" id="edit_user" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white" required>
                <input type="password" name="password" placeholder="New Password (Leave blank to keep)" class="w-full border p-2 rounded text-sm dark:bg-slate-800 dark:border-slate-600 dark:text-white">
            </div>
            <div class="mt-4 flex gap-2 justify-end">
                <button type="button" onclick="this.closest('#editModal').classList.add('hidden')" class="px-4 py-2 text-sm text-gray-500 hover:bg-gray-100 rounded">Cancel</button>
                <button type="submit" class="px-4 py-2 text-sm bg-blue-600 text-white rounded font-bold hover:bg-blue-700">Save Changes</button>
            </div>
        </form>
    </div>

    <script>
        function openEdit(id, user, name) {
            document.getElementById('edit_id').value = id;
            document.getElementById('edit_user').value = user;
            document.getElementById('edit_name').value = name;
            document.getElementById('editModal').classList.remove('hidden');
            document.getElementById('editModal').classList.add('flex');
        }
    </script>
</body>
</html>