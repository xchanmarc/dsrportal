<?php
session_start();
// DEFINE YOUR MASTER PASSWORD HERE
$MASTER_PASSWORD = "admin123"; 

header('Content-Type: application/json');
$data = json_decode(file_get_contents('php://input'), true);

if (isset($data['password']) && $data['password'] === $MASTER_PASSWORD) {
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false]);
}
?>