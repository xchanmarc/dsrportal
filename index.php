<?php
session_start();
require 'includes/db.php';

// 1. IF ALREADY LOGGED IN, REDIRECT
if (isset($_SESSION['user_id'])) {
    $current_role = strtolower(trim($_SESSION['role']));
    if ($current_role === 'admin') { header("Location: global_reports.php"); } 
    elseif ($current_role === 'audit') { header("Location: audit_dashboard.php"); } 
    elseif ($current_role === 'rma') { header("Location: rma_dashboard.php"); } 
    elseif ($current_role === 'accounting') { header("Location: accounting_dashboard.php"); } 
    else { header("Location: dashboard.php"); }
    exit;
}

$error = "";

// 2. HANDLE LOGIN FORM SUBMISSION
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    if (empty($username) || empty($password)) {
        $error = "Please fill in all fields.";
    } else {
        // Fetch user from DB
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if ($user) {
            // 3. SECURE PASSWORD CHECK
            if (password_verify($password, $user['password'])) {
                
                // BULLETPROOF ROLE NORMALIZATION (forces lowercase, removes spaces)
                $normalized_role = strtolower(trim($user['role']));

                // Login Success: Set Session Variables
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $normalized_role; 
                $_SESSION['store_name'] = $user['store_name'];

                if ($normalized_role === 'admin') { header("Location: global_reports.php"); } 
                elseif ($normalized_role === 'audit') { header("Location: audit_dashboard.php"); } 
                elseif ($normalized_role === 'rma') { header("Location: rma_dashboard.php"); } 
                elseif ($normalized_role === 'accounting') { header("Location: accounting_dashboard.php"); } 
                else { header("Location: dashboard.php"); }
                exit;

            } else {
                $error = "Incorrect password.";
            }
        } else {
            $error = "User not found.";
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DSR Portal - Login</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #f1f5f9; }
    </style>
</head>
<body class="h-screen flex items-center justify-center">

    <div class="bg-white p-8 rounded-2xl shadow-xl w-full max-w-sm border border-slate-200">
        
        <div class="text-center mb-8">
            <div class="inline-flex items-center justify-center w-12 h-12 rounded-full bg-blue-100 text-blue-600 mb-4">
                <i class="fa-solid fa-store text-xl"></i>
            </div>
            <h1 class="text-2xl font-bold text-slate-800">DSR Portal</h1>
            <p class="text-slate-400 text-sm">Please sign in to continue</p>
        </div>

        <?php if($error): ?>
            <div class="bg-red-50 border-l-4 border-red-500 text-red-700 p-3 text-sm mb-4 rounded shadow-sm">
                <p class="font-bold"><i class="fa-solid fa-triangle-exclamation mr-1"></i> Error</p>
                <p><?= htmlspecialchars($error) ?></p>
            </div>
        <?php endif; ?>

        <form action="index.php" method="POST" class="space-y-4">
            
            <div>
                <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Username</label>
                <div class="relative">
                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400">
                        <i class="fa-solid fa-user"></i>
                    </span>
                    <input type="text" name="username" class="w-full pl-10 pr-3 py-2 border border-slate-300 rounded-lg focus:outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 transition text-sm font-bold text-slate-700" placeholder="Enter username" required>
                </div>
            </div>

            <div>
                <label class="block text-xs font-bold text-slate-500 uppercase mb-1">Password</label>
                <div class="relative">
                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-slate-400">
                        <i class="fa-solid fa-lock"></i>
                    </span>
                    <input type="password" name="password" class="w-full pl-10 pr-3 py-2 border border-slate-300 rounded-lg focus:outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 transition text-sm font-bold text-slate-700" placeholder="Enter password" required>
                </div>
            </div>

            <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-2.5 rounded-lg shadow-md transition transform active:scale-95">
                Sign In
            </button>

        </form>

        <div class="mt-6 text-center">
            <p class="text-xs text-slate-400">Having trouble? Contact Master Admin.</p>
        </div>

    </div>

</body>
</html>