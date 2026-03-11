<?php
session_start();
require 'includes/db.php';

// Security check
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['error' => 'Unauthorized access.']);
    exit;
}

if (isset($_GET['ticket_id'])) {
    $ticket_id = intval($_GET['ticket_id']);
    
    $stmt = $pdo->prepare("SELECT * FROM rma_history WHERE ticket_id = ? ORDER BY created_at DESC");
    $stmt->execute([$ticket_id]);
    $history = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format dates before sending
    foreach ($history as &$h) {
        $h['formatted_date'] = date('M d, Y', strtotime($h['created_at']));
        $h['formatted_time'] = date('h:i A', strtotime($h['created_at']));
    }
    
    echo json_encode($history);
} else {
    echo json_encode(['error' => 'No ticket ID provided.']);
}
?>