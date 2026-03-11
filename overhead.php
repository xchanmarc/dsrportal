<?php
session_start();
require 'includes/db.php';
if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

$store_id = $_SESSION['user_id'];
$message = "";

// DEFINE FIXED CATEGORIES
$fixed_categories = ['OFFICE RENT', 'WATER', 'ELECTRICITY', 'COMMUNICATION', 'INTERNET'];

// --- HANDLE FORM SUBMISSIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    $action = $_POST['action'];
    $month = $_POST['expense_month'];
    
    // 1. SAVE OR UPDATE A BILL
    if ($action === 'save_bill') {
        $category = strtoupper(trim($_POST['category']));
        $amount = floatval($_POST['amount']);
        $due_date = $_POST['due_date'];
        $notes = $_POST['notes'] ?? ''; // Description for 'Others'
        $bill_id = $_POST['bill_id'] ?? null;
        
        // Handle File Upload
        $proof_path = $_POST['existing_proof'] ?? null;
        if (isset($_FILES['proof']) && $_FILES['proof']['error'] === UPLOAD_ERR_OK) {
            $uploadDir = 'uploads/';
            $fileExt = pathinfo($_FILES['proof']['name'], PATHINFO_EXTENSION);
            $fileName = "BILL_" . $category . "_" . $store_id . "_" . uniqid() . "." . $fileExt;
            if (move_uploaded_file($_FILES['proof']['tmp_name'], $uploadDir . $fileName)) {
                $proof_path = $uploadDir . $fileName;
            }
        }

        // Check if updating or inserting
        if ($bill_id) {
            // Update Existing
            $stmt = $pdo->prepare("UPDATE monthly_overhead SET amount=?, due_date=?, proof_path=?, notes=?, category=? WHERE id=? AND store_id=?");
            $stmt->execute([$amount, $due_date, $proof_path, $notes, $category, $bill_id, $store_id]);
            $message = "<div class='bg-blue-100 text-blue-700 p-3 rounded mb-4'><i class='fa-solid fa-check mr-2'></i>Bill updated successfully!</div>";
        } else {
            // Insert New
            $stmt = $pdo->prepare("INSERT INTO monthly_overhead (store_id, expense_month, category, amount, due_date, status, proof_path, notes) VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?)");
            $stmt->execute([$store_id, $month, $category, $amount, $due_date, $proof_path, $notes]);
            $message = "<div class='bg-green-100 text-green-700 p-3 rounded mb-4'><i class='fa-solid fa-check mr-2'></i>Bill saved!</div>";
        }
    }

    // 2. DELETE A BILL (Only for 'Others')
    if ($action === 'delete_bill') {
        $del_id = $_POST['bill_id'];
        $cat_check = $_POST['category_check'];

        // Backend Protection: Ensure we don't delete fixed categories
        if (!in_array($cat_check, $fixed_categories)) {
            $stmt = $pdo->prepare("DELETE FROM monthly_overhead WHERE id=? AND store_id=?");
            $stmt->execute([$del_id, $store_id]);
            $message = "<div class='bg-red-100 text-red-700 p-3 rounded mb-4'><i class='fa-solid fa-trash mr-2'></i>Item deleted.</div>";
        } else {
            $message = "<div class='bg-red-100 text-red-700 p-3 rounded mb-4'>Cannot delete fixed bills. Edit them instead.</div>";
        }
    }
}

// --- FETCH DATA FOR SELECTED MONTH ---
$selected_month = $_GET['month'] ?? date('Y-m');

// Get all bills for this month
$stmt = $pdo->prepare("SELECT * FROM monthly_overhead WHERE store_id = ? AND expense_month = ?");
$stmt->execute([$store_id, $selected_month]);
$all_bills = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Map bills by category for easy lookup
$bills_map = [];
$other_bills = [];

foreach ($all_bills as $bill) {
    if (in_array($bill['category'], $fixed_categories)) {
        $bills_map[$bill['category']] = $bill;
    } else {
        $other_bills[] = $bill;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Monthly Overhead</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-slate-50 text-slate-800">
    
    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-40">
        <div class="max-w-6xl mx-auto px-4 py-4 flex justify-between items-center">
            <h1 class="font-bold text-lg">Monthly Bills Manager</h1>
            <a href="dashboard.php" class="text-sm text-slate-400 hover:text-white"><i class="fa-solid fa-arrow-left mr-1"></i> Back to Dashboard</a>
        </div>
    </nav>

    <div class="max-w-5xl mx-auto px-4 py-8">
        
        <div class="bg-white p-4 rounded-xl shadow-sm border border-slate-200 mb-6 flex justify-between items-center">
            <form method="GET" class="flex items-center gap-4">
                <label class="font-bold text-slate-700">Manage Bills For:</label>
                <input type="month" name="month" value="<?= $selected_month ?>" onchange="this.form.submit()" class="border border-slate-300 rounded px-3 py-1 font-bold text-blue-700">
            </form>
            <div class="text-right">
                <p class="text-xs text-slate-400 uppercase">Total Overhead</p>
                <?php 
                    $total = array_sum(array_column($all_bills, 'amount'));
                ?>
                <p class="text-2xl font-bold text-red-600">₱<?= number_format($total, 2) ?></p>
            </div>
        </div>

        <?= $message ?>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            
            <div class="lg:col-span-2 space-y-6">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                    <div class="bg-slate-100 px-6 py-3 border-b border-slate-200 font-bold text-slate-700">
                        <i class="fa-solid fa-lock mr-2 text-slate-400"></i>Fixed Monthly Expenses
                    </div>
                    
                    <div class="p-6 space-y-6">
                        <?php foreach ($fixed_categories as $cat): 
                            $bill = $bills_map[$cat] ?? null;
                            $is_saved = !empty($bill);
                        ?>
                        <div class="border-b border-slate-100 pb-6 last:border-0 last:pb-0">
                            <form method="POST" enctype="multipart/form-data" class="grid grid-cols-1 md:grid-cols-12 gap-4 items-end">
                                <input type="hidden" name="action" value="save_bill">
                                <input type="hidden" name="expense_month" value="<?= $selected_month ?>">
                                <input type="hidden" name="category" value="<?= $cat ?>">
                                <?php if($is_saved): ?>
                                    <input type="hidden" name="bill_id" value="<?= $bill['id'] ?>">
                                    <input type="hidden" name="existing_proof" value="<?= $bill['proof_path'] ?>">
                                <?php endif; ?>

                                <div class="md:col-span-3">
                                    <span class="block text-xs font-bold text-slate-400 uppercase mb-1">Category</span>
                                    <div class="font-bold text-slate-800 flex items-center gap-2">
                                        <?= $cat ?>
                                        <?php if($is_saved && $bill['status'] == 'Paid'): ?>
                                            <span class="text-[10px] bg-green-100 text-green-700 px-1.5 py-0.5 rounded">PAID</span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="md:col-span-3">
                                    <label class="block text-xs font-bold text-slate-400 uppercase mb-1">Amount</label>
                                    <div class="relative">
                                        <span class="absolute left-2 top-2 text-slate-400 text-xs">₱</span>
                                        <input type="number" step="0.01" name="amount" value="<?= $bill['amount'] ?? '' ?>" 
                                            class="w-full border border-slate-300 rounded px-2 pl-6 py-1.5 text-sm font-mono font-bold focus:border-blue-500 outline-none" 
                                            placeholder="0.00" required>
                                    </div>
                                </div>

                                <div class="md:col-span-3">
                                    <label class="block text-xs font-bold text-slate-400 uppercase mb-1">Due Date</label>
                                    <input type="date" name="due_date" value="<?= $bill['due_date'] ?? '' ?>" 
                                        class="w-full border border-slate-300 rounded px-2 py-1.5 text-sm" required>
                                </div>

                                <div class="md:col-span-3 flex gap-2">
                                    
                                    <label class="cursor-pointer bg-slate-100 hover:bg-slate-200 text-slate-600 px-3 py-1.5 rounded text-xs font-bold flex-1 text-center truncate" title="Upload Receipt">
                                        <i class="fa-solid fa-paperclip mr-1"></i> <?= $is_saved && $bill['proof_path'] ? 'Change' : 'Attach' ?>
                                        <input type="file" name="proof" class="hidden" accept="image/*,.pdf">
                                    </label>

                                    <button type="submit" class="bg-blue-600 hover:bg-blue-700 text-white px-3 py-1.5 rounded text-xs font-bold">
                                        <?= $is_saved ? 'Update' : 'Save' ?>
                                    </button>

                                    <?php if($is_saved && $bill['proof_path']): ?>
                                        <a href="<?= $bill['proof_path'] ?>" target="_blank" class="bg-green-100 hover:bg-green-200 text-green-700 px-3 py-1.5 rounded text-xs font-bold flex items-center justify-center">
                                            <i class="fa-solid fa-eye"></i>
                                        </a>
                                    <?php endif; ?>
                                </div>

                            </form>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="lg:col-span-1 space-y-6">
                
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6">
                    <h3 class="font-bold text-slate-700 mb-4"><i class="fa-solid fa-plus-circle mr-2 text-blue-500"></i>Add Other Expense</h3>
                    <form method="POST" enctype="multipart/form-data" class="space-y-3">
                        <input type="hidden" name="action" value="save_bill">
                        <input type="hidden" name="expense_month" value="<?= $selected_month ?>">
                        <div>
                            <label class="block text-xs font-bold text-slate-400 uppercase mb-1">Expense Name / Description</label>
                            <input type="text" name="category" placeholder="e.g. Office Party, Repairs" class="w-full border border-slate-300 rounded px-3 py-2 text-sm" required>
                        </div>
                        
                        <div>
                            <label class="block text-xs font-bold text-slate-400 uppercase mb-1">Amount</label>
                            <div class="relative">
                                <span class="absolute left-3 top-2 text-slate-400">₱</span>
                                <input type="number" step="0.01" name="amount" placeholder="0.00" class="w-full border border-slate-300 rounded pl-7 px-3 py-2 text-sm font-mono font-bold" required>
                            </div>
                        </div>

                        <div class="grid grid-cols-2 gap-2">
                            <div>
                                <label class="block text-xs font-bold text-slate-400 uppercase mb-1">Due Date</label>
                                <input type="date" name="due_date" class="w-full border border-slate-300 rounded px-2 py-2 text-xs" required>
                            </div>
                            <div>
                                <label class="block text-xs font-bold text-slate-400 uppercase mb-1">Receipt</label>
                                <input type="file" name="proof" class="w-full text-xs text-slate-500">
                            </div>
                        </div>

                        <button type="submit" class="w-full bg-slate-800 hover:bg-slate-700 text-white font-bold py-2 rounded text-sm mt-2">
                            Add Expense
                        </button>
                    </form>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                    <div class="bg-slate-100 px-4 py-2 border-b border-slate-200 text-xs font-bold text-slate-500 uppercase">
                        Others List
                    </div>
                    <?php if(empty($other_bills)): ?>
                        <div class="p-4 text-center text-slate-400 text-sm italic">No other expenses added.</div>
                    <?php else: ?>
                        <div class="divide-y divide-slate-100">
                            <?php foreach($other_bills as $other): ?>
                            <div class="p-4 relative group">
                                <div class="flex justify-between items-start mb-1">
                                    <span class="font-bold text-slate-700 text-sm"><?= htmlspecialchars($other['category']) ?></span>
                                    <span class="font-mono font-bold text-slate-800 text-sm">₱<?= number_format($other['amount'], 2) ?></span>
                                </div>
                                <div class="flex justify-between items-center text-xs text-slate-400">
                                    <span>Due: <?= $other['due_date'] ?></span>
                                    <div class="flex gap-2">
                                        <?php if($other['proof_path']): ?>
                                            <a href="<?= $other['proof_path'] ?>" target="_blank" class="text-blue-500 hover:underline">View Receipt</a>
                                        <?php endif; ?>
                                        
                                        <form method="POST" onsubmit="return confirm('Delete this expense?');">
                                            <input type="hidden" name="action" value="delete_bill">
                                            <input type="hidden" name="bill_id" value="<?= $other['id'] ?>">
                                            <input type="hidden" name="category_check" value="<?= $other['category'] ?>">
                                            <button type="submit" class="text-red-400 hover:text-red-600 font-bold">Delete</button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

            </div>
        </div>
    </div>
</body>
</html>