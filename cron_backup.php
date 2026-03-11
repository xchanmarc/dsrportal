<?php
// cron_backup.php - Triggered via URL or Server Cron Job
require 'includes/db.php';

// SECURITY: Define a secret key to prevent unauthorized execution
$SECRET_KEY = "SECURE_BACKUP_KEY_777"; 

if (!isset($_GET['key']) || $_GET['key'] !== $SECRET_KEY) {
    http_response_code(403);
    die("Access Denied.");
}

$backup_dir = __DIR__ . '/backups';
if (!is_dir($backup_dir)) {
    mkdir($backup_dir, 0755, true);
    file_put_contents($backup_dir . '/.htaccess', "Deny from all");
}

$tables = [];
$query = $pdo->query('SHOW TABLES');
while($row = $query->fetch(PDO::FETCH_NUM)) { $tables[] = $row[0]; }

$sql = "-- GoodHand Security Products Corp. Database Backup\n";
$sql .= "-- Auto-Generated via Cron: " . date('Y-m-d H:i:s') . "\n\n";
$sql .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

foreach($tables as $table) {
    $sql .= "DROP TABLE IF EXISTS `$table`;\n";
    $row2 = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
    $sql .= $row2[1] . ";\n\n";
    
    $result = $pdo->query("SELECT * FROM `$table`");
    while($row = $result->fetch(PDO::FETCH_ASSOC)) {
        $sql .= "INSERT INTO `$table` VALUES(";
        $vals = [];
        foreach($row as $val) {
            if ($val === null) {
                $vals[] = "NULL";
            } else {
                $vals[] = $pdo->quote($val);
            }
        }
        $sql .= implode(", ", $vals) . ");\n";
    }
    $sql .= "\n\n";
}
$sql .= "SET FOREIGN_KEY_CHECKS=1;\n";

$filename = 'AUTO_BACKUP_' . date('Y-m-d_H-i-s') . '.sql';
file_put_contents($backup_dir . '/' . $filename, $sql);

// Log the automated backup
$pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'AUTO_BACKUP', ?, ?)")->execute([0, "Automated cron job generated backup: $filename", 'SERVER']);

echo "Success! Backup generated: " . $filename;
?>