<?php
// Enable error reporting to see problems on screen
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

echo "<h1>System Check...</h1>";

// 1. Check File Permissions
echo "Checking Upload Folder... ";
if (is_writable('uploads')) {
    echo "<span style='color:green'>OK (Writable)</span><br>";
} else {
    echo "<span style='color:red'>ERROR: 'uploads' folder missing or not writable. Create it and set permissions to 755.</span><br>";
}

// 2. Check Database Connection
$host = 'localhost';
$db   = 'goodaiwj_dsrportal'; // Your DB Name
$user = 'goodaiwj_?????';     // REPLACE WITH YOUR DB USERNAME
$pass = '?????';              // REPLACE WITH YOUR DB PASSWORD

echo "Checking Database Connection... ";

try {
    $dsn = "mysql:host=$host;dbname=$db;charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass);
    echo "<span style='color:green'>SUCCESS! Connected to $db.</span>";
} catch (PDOException $e) {
    echo "<span style='color:red'>FAILED: " . $e->getMessage() . "</span>";
}
?>