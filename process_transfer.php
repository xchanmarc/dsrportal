<?php
session_start();
require 'includes/db.php';

if (!isset($_SESSION['user_id'])) { header("Location: index.php"); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['transfer_ids']) && !empty($_POST['transfer_ids']) && isset($_POST['action'])) {
        
        $ids = $_POST['transfer_ids']; // Array of IDs
        $action = $_POST['action']; // 'Accepted' or 'Declined'
        $store_id = $_SESSION['user_id'];

        // Prepare Placeholders for SQL IN clause
        $placeholders = str_repeat('?,', count($ids) - 1) . '?';
        
        // Security: Ensure these IDs belong to this store as receiver
        $verify_sql = "SELECT id FROM dsr_sales_items WHERE id IN ($placeholders) AND receiving_store_id = ?";
        $params = array_merge($ids, [$store_id]);
        $stmt = $pdo->prepare($verify_sql);
        $stmt->execute($params);
        $valid_ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($valid_ids)) {
            // Update Status
            $update_placeholders = str_repeat('?,', count($valid_ids) - 1) . '?';
            $sql = "UPDATE dsr_sales_items SET transfer_status = ? WHERE id IN ($update_placeholders)";
            $update_params = array_merge([$action], $valid_ids);
            $stmt_update = $pdo->prepare($sql);
            $stmt_update->execute($update_params);

            if ($action === 'Accepted') {
                // Redirect to receipt with CSV of IDs
                $id_string = implode(',', $valid_ids);
                header("Location: transfer_receipt.php?ids=" . $id_string);
                exit;
            }
        }
    }
}

// Fallback
header("Location: dashboard.php");
exit;
?>