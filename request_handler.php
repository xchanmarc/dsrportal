<?php
session_start();
require 'includes/db.php';

// 1. AUTO-CREATE TABLES
$pdo->exec("CREATE TABLE IF NOT EXISTS edit_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    store_id INT NOT NULL,
    reason TEXT NOT NULL,
    status ENUM('pending', 'approved', 'rejected') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
)");

$pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    action VARCHAR(100) NOT NULL,
    details TEXT NOT NULL,
    ip_address VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

try { $pdo->exec("ALTER TABLE edit_requests ADD COLUMN reason TEXT NOT NULL AFTER store_id"); } catch (PDOException $e) {}

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) { echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }

$action = $_POST['action'] ?? '';
$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'store';
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

// --- STORE USER REQUESTS TO EDIT PAST REPORTS ---
if ($action === 'submit_request') {
    $report_id = $_POST['report_id'] ?? null;
    $reason = $_POST['reason'] ?? '';

    if (!$report_id || empty(trim($reason))) { echo json_encode(['success' => false, 'message' => 'Report ID and Reason are required.']); exit; }

    try {
        $stmt = $pdo->prepare("INSERT INTO edit_requests (report_id, store_id, reason, status) VALUES (?, ?, ?, 'pending')");
        $stmt->execute([$report_id, $user_id, trim($reason)]);
        
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'EDIT_REQUESTED', ?, ?)")->execute([$user_id, "Requested edit access for Report ID: $report_id. Reason: $reason", $ip]);
        
        echo json_encode(['success' => true]);
    } catch (Exception $e) { echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]); }
} 

// --- ADMIN / AUDIT: EDIT SPECIFIC DAY'S ENDING PETTY CASH ---
elseif ($action === 'admin_edit_petty_cash') {
    if (!in_array($user_role, ['admin', 'audit'])) { echo json_encode(['success' => false, 'message' => 'Privileges required.']); exit; }
    
    $report_id = $_POST['report_id'] ?? null;
    $new_balance = floatval($_POST['new_balance'] ?? 0);
    
    if (!$report_id) { echo json_encode(['success' => false, 'message' => 'Report ID required.']); exit; }

    try {
        $stmt = $pdo->prepare("UPDATE dsr_reports SET petty_cash_balance = ? WHERE id = ?");
        $stmt->execute([$new_balance, $report_id]);
        
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'PC_OVERRIDE', ?, ?)")->execute([$user_id, "Forced ending petty cash balance to ₱$new_balance for Report ID: $report_id", $ip]);

        echo json_encode(['success' => true]);
    } catch (Exception $e) { echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]); }
}

// --- ADMIN / AUDIT: EDIT MONTHLY INITIAL STARTING CASH ---
elseif ($action === 'admin_edit_base_pc') {
    if (!in_array($user_role, ['admin', 'audit'])) { echo json_encode(['success' => false, 'message' => 'Privileges required.']); exit; }
    
    $target_store = $_POST['store_id'] ?? null;
    $new_balance = floatval($_POST['new_balance'] ?? 0);
    
    if (!$target_store) { echo json_encode(['success' => false, 'message' => 'Store ID required.']); exit; }

    try {
        $stmt = $pdo->prepare("UPDATE store_settings SET initial_petty_cash = ? WHERE store_id = ?");
        $stmt->execute([$new_balance, $target_store]);
        
        $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'BASE_PC_OVERRIDE', ?, ?)")->execute([$user_id, "Changed baseline starting petty cash to ₱$new_balance for Store ID: $target_store", $ip]);

        echo json_encode(['success' => true]);
    } catch (Exception $e) { echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]); }
}

else {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
}
?>