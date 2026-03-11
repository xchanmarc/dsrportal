<?php
session_start();
require 'includes/db.php';

// SECURITY: Only Master Admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'admin') {
    header("Location: index.php");
    exit;
}

$message = "";

// --- HANDLE FORM SUBMISSIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // 1. ADD NEW USER
    if (isset($_POST['action']) && $_POST['action'] === 'add_user') {
        $username = trim($_POST['username']);
        $password = password_hash(trim($_POST['password']), PASSWORD_DEFAULT);
        $role = $_POST['role'];
        $store_name = trim($_POST['store_name']);
        $user_group = trim($_POST['user_group']) ?: 'General'; // Default if empty

        // Check if username exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $stmt->execute([$username]);
        if ($stmt->fetch()) {
            $message = "<div class='bg-red-100 text-red-700 p-3 rounded mb-4'>Error: Username already exists.</div>";
        } else {
            $stmt = $pdo->prepare("INSERT INTO users (username, password, role, store_name, user_group) VALUES (?, ?, ?, ?, ?)");
            if ($stmt->execute([$username, $password, $role, $store_name, $user_group])) {
                $message = "<div class='bg-green-100 text-green-700 p-3 rounded mb-4'>User created successfully!</div>";
            }
        }
    }

    // 2. EDIT USER
    if (isset($_POST['action']) && $_POST['action'] === 'edit_user') {
        $id = $_POST['user_id'];
        $username = trim($_POST['username']);
        $store_name = trim($_POST['store_name']);
        $user_group = trim($_POST['user_group']) ?: 'General';
        $role = $_POST['role'];
        
        // Only update password if a new one is provided
        if (!empty($_POST['password'])) {
            $password = password_hash(trim($_POST['password']), PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET username=?, store_name=?, user_group=?, role=?, password=? WHERE id=?");
            $stmt->execute([$username, $store_name, $user_group, $role, $password, $id]);
        } else {
            $stmt = $pdo->prepare("UPDATE users SET username=?, store_name=?, user_group=?, role=? WHERE id=?");
            $stmt->execute([$username, $store_name, $user_group, $role, $id]);
        }
        $message = "<div class='bg-blue-100 text-blue-700 p-3 rounded mb-4'>User details updated.</div>";
    }

    // 3. DELETE USER
    if (isset($_POST['action']) && $_POST['action'] === 'delete_user') {
        $id = $_POST['user_id'];
        if ($id != $_SESSION['user_id']) {
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $message = "<div class='bg-red-100 text-red-700 p-3 rounded mb-4'>User deleted.</div>";
        } else {
            $message = "<div class='bg-red-100 text-red-700 p-3 rounded mb-4'>You cannot delete your own account.</div>";
        }
    }
}

// --- FILTER LOGIC ---
$group_filter = isset($_GET['group']) ? $_GET['group'] : '';
$sql = "SELECT * FROM users";
$params = [];

if ($group_filter) {
    $sql .= " WHERE user_group = ?";
    $params[] = $group_filter;
}
$sql .= " ORDER BY user_group ASC, store_name ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$users = $stmt->fetchAll();

// FETCH UNIQUE GROUPS FOR FILTER DROPDOWN
$groups = $pdo->query("SELECT DISTINCT user_group FROM users ORDER BY user_group ASC")->fetchAll(PDO::FETCH_COLUMN);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>User Management</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-gray-100 text-slate-800">

    <nav class="bg-slate-800 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-4 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="admin_dashboard.php" class="text-slate-400 hover:text-white transition"><i class="fa-solid fa-arrow-left mr-2"></i> Dashboard</a>
                <h1 class="font-bold text-xl"><i class="fa-solid fa-users-gear text-blue-400 mr-2"></i>User Management</h1>
            </div>
            <a href="logout.php" class="text-red-400 hover:text-red-300 text-sm">Logout</a>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8">
        <?= $message ?>

        <div class="flex flex-col md:flex-row justify-between items-center mb-6 gap-4">
            
            <form method="GET" class="flex items-center gap-2">
                <i class="fa-solid fa-filter text-slate-400"></i>
                <select name="group" onchange="this.form.submit()" class="border border-slate-300 rounded px-3 py-2 text-sm bg-white font-bold text-slate-700 shadow-sm focus:border-blue-500 outline-none">
                    <option value="">All Groups</option>
                    <?php foreach($groups as $g): ?>
                        <option value="<?= htmlspecialchars($g) ?>" <?= $group_filter == $g ? 'selected' : '' ?>>
                            <?= htmlspecialchars($g) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <button onclick="openModal('add')" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded shadow font-bold transition transform hover:scale-105">
                <i class="fa-solid fa-plus mr-2"></i>Add New User
            </button>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <table class="w-full text-left border-collapse">
                <thead class="bg-slate-100 text-slate-600 text-xs uppercase font-bold tracking-wider">
                    <tr>
                        <th class="p-4 border-b">Group</th>
                        <th class="p-4 border-b">Store Name</th>
                        <th class="p-4 border-b">Username</th>
                        <th class="p-4 border-b">Role</th>
                        <th class="p-4 border-b text-center">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-sm">
                    <?php if (empty($users)): ?>
                        <tr><td colspan="5" class="p-8 text-center text-slate-400 italic">No users found in this group.</td></tr>
                    <?php else: ?>
                        <?php foreach ($users as $user): ?>
                        <tr class="hover:bg-slate-50 transition">
                            <td class="p-4">
                                <span class="bg-gray-100 text-gray-600 px-2 py-1 rounded text-xs font-bold border border-gray-200">
                                    <?= htmlspecialchars($user['user_group']) ?>
                                </span>
                            </td>
                            <td class="p-4 font-bold text-slate-800"><?= htmlspecialchars($user['store_name']) ?></td>
                            <td class="p-4 text-slate-500 font-mono"><?= htmlspecialchars($user['username']) ?></td>
                            <td class="p-4">
                                <span class="px-2 py-1 rounded text-xs font-bold <?= $user['role'] === 'admin' ? 'bg-purple-100 text-purple-700' : 'bg-green-100 text-green-700' ?>">
                                    <?= strtoupper($user['role']) ?>
                                </span>
                            </td>
                            <td class="p-4 text-center">
                                <button onclick='openModal("edit", <?= json_encode($user) ?>)' class="text-blue-500 hover:text-blue-700 mx-2 transition" title="Edit"><i class="fa-solid fa-pen-to-square fa-lg"></i></button>
                                <?php if($user['id'] != $_SESSION['user_id']): ?>
                                    <button onclick='openModal("delete", <?= json_encode($user) ?>)' class="text-red-400 hover:text-red-600 mx-2 transition" title="Delete"><i class="fa-solid fa-trash fa-lg"></i></button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div id="userModal" class="fixed inset-0 bg-gray-900 bg-opacity-50 hidden items-center justify-center z-50 backdrop-blur-sm transition-opacity">
        <div class="bg-white rounded-xl shadow-2xl p-6 w-96 animate-fade-in relative">
            <button onclick="closeModal()" class="absolute top-4 right-4 text-gray-400 hover:text-gray-600"><i class="fa-solid fa-xmark fa-lg"></i></button>
            
            <h3 id="modalTitle" class="text-xl font-bold mb-4 text-slate-800">Manage User</h3>
            
            <form method="POST" id="modalForm">
                <input type="hidden" name="action" id="formAction">
                <input type="hidden" name="user_id" id="userId">

                <div id="deleteWarning" class="hidden mb-6 text-center">
                    <div class="bg-red-100 w-16 h-16 rounded-full flex items-center justify-center mx-auto mb-3">
                        <i class="fa-solid fa-triangle-exclamation text-3xl text-red-500"></i>
                    </div>
                    <p class="text-slate-600 font-bold text-lg">Delete Account?</p>
                    <p class="text-sm text-slate-500 mb-2">Are you sure you want to delete <span id="delUserName" class="font-bold text-slate-800"></span>?</p>
                    <p class="text-xs text-red-500 bg-red-50 p-2 rounded border border-red-100">⚠️ Warning: This will permanently delete all sales reports associated with this user!</p>
                </div>

                <div id="inputFields" class="space-y-3">
                    
                    <div>
                        <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Store / Display Name</label>
                        <input type="text" name="store_name" id="storeName" class="w-full border border-slate-300 rounded p-2 text-sm focus:border-blue-500 outline-none" placeholder="e.g. Paranaque Branch" required>
                    </div>

                    <div>
                        <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">User Group / Cluster</label>
                        <input list="groupList" type="text" name="user_group" id="userGroup" class="w-full border border-slate-300 rounded p-2 text-sm focus:border-blue-500 outline-none" placeholder="e.g. Mall Branch" required>
                        <datalist id="groupList">
                            <?php foreach($groups as $g): ?>
                                <option value="<?= htmlspecialchars($g) ?>">
                            <?php endforeach; ?>
                        </datalist>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Username</label>
                            <input type="text" name="username" id="userName" class="w-full border border-slate-300 rounded p-2 text-sm focus:border-blue-500 outline-none" required>
                        </div>
                        <div>
                            <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Role</label>
                            <select name="role" id="userRole" class="w-full border border-slate-300 rounded p-2 text-sm bg-white focus:border-blue-500 outline-none">
                                <option value="store">Store Account</option>
                                <option value="admin">Master Admin</option>
                            </select>
                        </div>
                    </div>

                    <div>
                        <label class="block text-[10px] font-bold text-slate-400 uppercase mb-1">Password</label>
                        <input type="password" name="password" class="w-full border border-slate-300 rounded p-2 text-sm focus:border-blue-500 outline-none" placeholder="Leave blank to keep current">
                    </div>
                </div>

                <div class="mt-6">
                    <button type="submit" id="submitBtn" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-2.5 rounded transition shadow-md">Save User</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openModal(mode, data = null) {
            const modal = document.getElementById('userModal');
            const formAction = document.getElementById('formAction');
            const inputs = document.getElementById('inputFields');
            const warning = document.getElementById('deleteWarning');
            const btn = document.getElementById('submitBtn');
            const title = document.getElementById('modalTitle');

            modal.classList.remove('hidden');
            modal.classList.add('flex');

            document.getElementById('modalForm').reset();
            
            if (mode === 'add') {
                title.innerText = "Add New User";
                formAction.value = "add_user";
                inputs.classList.remove('hidden');
                warning.classList.add('hidden');
                btn.className = "w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-2.5 rounded shadow-md";
                btn.innerText = "Create Account";
                
                document.getElementById('storeName').required = true;
                document.getElementById('userName').required = true;
            } 
            else if (mode === 'edit') {
                title.innerText = "Edit User Details";
                formAction.value = "edit_user";
                document.getElementById('userId').value = data.id;
                document.getElementById('storeName').value = data.store_name;
                document.getElementById('userGroup').value = data.user_group; // Load Group
                document.getElementById('userName').value = data.username;
                document.getElementById('userRole').value = data.role;
                
                inputs.classList.remove('hidden');
                warning.classList.add('hidden');
                btn.className = "w-full bg-green-600 hover:bg-green-700 text-white font-bold py-2.5 rounded shadow-md";
                btn.innerText = "Save Changes";
            }
            else if (mode === 'delete') {
                title.innerText = "";
                formAction.value = "delete_user";
                document.getElementById('userId').value = data.id;
                document.getElementById('delUserName').innerText = data.store_name;
                
                inputs.classList.add('hidden');
                warning.classList.remove('hidden');
                btn.className = "w-full bg-red-600 hover:bg-red-700 text-white font-bold py-2.5 rounded shadow-md";
                btn.innerText = "Confirm Delete";
                
                document.getElementById('storeName').required = false;
                document.getElementById('userName').required = false;
            }
        }

        function closeModal() {
            document.getElementById('userModal').classList.add('hidden');
            document.getElementById('userModal').classList.remove('flex');
        }
    </script>
</body>
</html>