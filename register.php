<?php
// register.php - TEMPORARY TOOL TO CREATE ACCOUNTS
require 'includes/db.php';

$message = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);
    $store_name = trim($_POST['store_name']);
    $role = $_POST['role']; // 'store' or 'admin'

    // 1. Check if username already exists
    $stmt = $pdo->prepare("SELECT id FROM users WHERE username = ?");
    $stmt->execute([$username]);
    if ($stmt->fetch()) {
        $message = "<div class='text-red-600 bg-red-100 p-3 rounded'>Username already exists!</div>";
    } else {
        // 2. Encrypt the password (Critical for security)
        $hash = password_hash($password, PASSWORD_DEFAULT);

        // 3. Insert into Database
        $sql = "INSERT INTO users (username, password_hash, store_name, role) VALUES (?, ?, ?, ?)";
        $stmt = $pdo->prepare($sql);
        
        if ($stmt->execute([$username, $hash, $store_name, $role])) {
            $message = "<div class='text-green-600 bg-green-100 p-3 rounded'>Success! User <strong>$username</strong> created. <a href='index.php' class='underline'>Login now</a></div>";
        } else {
            $message = "<div class='text-red-600 bg-red-100 p-3 rounded'>Error creating user.</div>";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Create Account</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 min-h-screen flex items-center justify-center">
    <div class="bg-white p-8 rounded shadow-md w-96">
        <h2 class="text-xl font-bold mb-4">Create System User</h2>
        
        <?= $message ?>

        <form method="POST" class="space-y-4 mt-4">
            <div>
                <label class="block text-sm font-bold text-gray-700">Username</label>
                <input type="text" name="username" class="w-full border p-2 rounded" placeholder="e.g. store_antipolo" required>
            </div>
            <div>
                <label class="block text-sm font-bold text-gray-700">Password</label>
                <input type="text" name="password" class="w-full border p-2 rounded" placeholder="e.g. pass123" required>
            </div>
            <div>
                <label class="block text-sm font-bold text-gray-700">Store Name / Branch</label>
                <input type="text" name="store_name" class="w-full border p-2 rounded" placeholder="e.g. Antipolo Branch" required>
            </div>
            <div>
                <label class="block text-sm font-bold text-gray-700">Role</label>
                <select name="role" class="w-full border p-2 rounded bg-white">
                    <option value="store">Store Clerk (Standard)</option>
                    <option value="admin">Master Admin (Head Office)</option>
                </select>
            </div>
            <button type="submit" class="w-full bg-blue-600 text-white font-bold py-2 rounded hover:bg-blue-700">Create User</button>
        </form>
        
        <p class="text-xs text-gray-400 mt-4 text-center">
            Security Note: Delete this file after you finish creating your accounts.
        </p>
    </div>
</body>
</html>