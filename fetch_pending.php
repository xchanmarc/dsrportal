<?php
// fetch_pending.php
session_start();
require 'includes/db.php';
header('Content-Type: application/json');

// Security Check
if (!isset($_SESSION['user_id'])) { echo json_encode([]); exit; }
$store_id = $_SESSION['user_id'];

try {
    // UPDATED LOGIC:
    // 1. Only look at 'DownPayment' rows that are the "Root" of the debt (previous_cr is empty).
    // 2. Calculate 'paid_amount' by adding the initial payment + the sum of ALL future payments 
    //    where the future payment's 'previous_cr' matches this root's 'collection_receipt'.
    
    $sql = "
        SELECT 
            si.id,
            r.report_date,
            si.client_name,
            si.item_name,
            si.total_amount, 
            si.collection_receipt,
            COALESCE(si.net_amount, 0) as initial_payment,
            (
                COALESCE(si.net_amount, 0) + 
                COALESCE((
                    SELECT SUM(net_amount) 
                    FROM dsr_sales_items sub 
                    WHERE sub.previous_cr = si.collection_receipt 
                    AND sub.previous_cr != ''
                ), 0)
            ) as paid_amount,
            si.sales_agent,
            si.status,
            DATEDIFF(NOW(), r.report_date) as days_elapsed
        FROM dsr_sales_items si
        JOIN dsr_reports r ON si.report_id = r.id
        WHERE r.store_id = ? 
        AND si.status = 'DownPayment'
        AND (si.previous_cr IS NULL OR si.previous_cr = '')
        ORDER BY r.report_date DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$store_id]);
    $raw_results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $final_results = [];

    foreach($raw_results as $row) {
        $total = floatval($row['total_amount']);
        $paid = floatval($row['paid_amount']);
        
        // Calculate dynamic balance based on all linked payments
        $balance = $total - $paid;

        // Format data to ensure JS handles it properly
        $row['total_amount'] = $total;
        $row['paid_amount'] = $paid;
        $row['balance'] = $balance;
        $row['collection_receipt'] = $row['collection_receipt'] ?? '-';

        // Only include the row in the list if the balance is greater than 1 peso
        // (We use > 1 instead of > 0 to account for minor decimal rounding errors)
        if ($balance > 1) { 
            $final_results[] = $row;
        }
    }

    echo json_encode($final_results);

} catch (Exception $e) {
    echo json_encode([]);
}
?>