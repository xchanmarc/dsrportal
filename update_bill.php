<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: dashboard.php");
    exit;
}

$store_id = $_SESSION['user_id'];
$bill_id = $_POST['bill_id'];

// 1. Verify that this bill actually belongs to this store (Security)
$stmt = $pdo->prepare("SELECT id FROM monthly_overhead WHERE id = ? AND store_id = ?");
$stmt->execute([$bill_id, $store_id]);
if (!$stmt->fetch()) {
    die("Error: Bill not found or access denied.");
}

// 2. Handle File Upload
if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] === UPLOAD_ERR_OK) {
    
    $uploadDir = 'uploads/';
    $fileExt = pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION);
    $fileName = "BILL_PAID_" . $store_id . "_" . uniqid() . "." . $fileExt;
    $destPath = $uploadDir . $fileName;

    if (move_uploaded_file($_FILES['payment_proof']['tmp_name'], $destPath)) {
        
        // 3. Update Database (Mark as Paid + Save File Path)
        $update = $pdo->prepare("UPDATE monthly_overhead SET status = 'Paid', proof_path = ? WHERE id = ?");
        $update->execute([$destPath, $bill_id]);

        header("Location: dashboard.php?msg=paid");
        exit;

    } else {
        die("Error uploading file.");
    }
} else {
    die("Please upload a receipt.");
}
?>