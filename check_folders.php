<?php
echo "<h1>Folder Structure Check</h1>";

// 1. Check for includes/db.php
if (file_exists('includes/db.php')) {
    echo "<p style='color:green'>✅ includes/db.php FOUND.</p>";
} else {
    echo "<p style='color:red'>❌ includes/db.php MISSING. <br>Make sure you have a folder named 'includes' and 'db.php' is inside it.</p>";
}

// 2. Check for uploads folder
if (is_dir('uploads')) {
    echo "<p style='color:green'>✅ 'uploads' folder FOUND.</p>";
    if (is_writable('uploads')) {
        echo "<p style='color:green'>✅ 'uploads' folder is WRITABLE.</p>";
    } else {
        echo "<p style='color:red'>❌ 'uploads' folder exists but is NOT writable. Set permissions to 755.</p>";
    }
} else {
    echo "<p style='color:red'>❌ 'uploads' folder MISSING. Please create it.</p>";
}
?>