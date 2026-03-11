<?php
session_start();
require 'includes/db.php';

// SECURITY: MASTER ADMIN ONLY
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') { 
    header("Location: index.php"); 
    exit; 
}

$admin_id = $_SESSION['user_id'];
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$success_msg = ""; $error_msg = "";

// Ensure backup directory exists and is secure
$backup_dir = __DIR__ . '/backups';
if (!is_dir($backup_dir)) {
    mkdir($backup_dir, 0755, true);
    // Create .htaccess to prevent direct browser access to the SQL files
    file_put_contents($backup_dir . '/.htaccess', "Deny from all");
}

// ==========================================
// FUNCTION: GENERATE BACKUP
// ==========================================
function generateBackup($pdo, $backup_dir) {
    $tables = [];
    $query = $pdo->query('SHOW TABLES');
    while($row = $query->fetch(PDO::FETCH_NUM)) { $tables[] = $row[0]; }
    
    $sql = "-- GoodHand Security Products Corp. Database Backup\n";
    $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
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
    
    $filename = 'DSR_BACKUP_' . date('Y-m-d_H-i-s') . '.sql';
    file_put_contents($backup_dir . '/' . $filename, $sql);
    return $filename;
}

// ==========================================
// HANDLE ACTIONS
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    // 1. CREATE MANUAL BACKUP
    if ($_POST['action'] === 'create_backup') {
        try {
            $filename = generateBackup($pdo, $backup_dir);
            $success_msg = "Backup successfully generated: " . $filename;
            $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'BACKUP_CREATED', ?, ?)")->execute([$admin_id, "Manual database backup created: $filename", $ip]);
        } catch (Exception $e) { $error_msg = "Backup failed: " . $e->getMessage(); }
    }
    
    // 2. DELETE BACKUP
    if ($_POST['action'] === 'delete_backup') {
        $file = basename($_POST['filename']);
        $filepath = $backup_dir . '/' . $file;
        if (file_exists($filepath)) {
            unlink($filepath);
            $success_msg = "Backup file deleted.";
            $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'BACKUP_DELETED', ?, ?)")->execute([$admin_id, "Deleted backup file: $file", $ip]);
        }
    }

    // 3. RESTORE BACKUP
    if ($_POST['action'] === 'restore_backup') {
        if (isset($_FILES['restore_file']) && $_FILES['restore_file']['error'] === UPLOAD_ERR_OK) {
            $fileTmp = $_FILES['restore_file']['tmp_name'];
            $ext = pathinfo($_FILES['restore_file']['name'], PATHINFO_EXTENSION);
            
            if (strtolower($ext) === 'sql') {
                try {
                    $sql_content = file_get_contents($fileTmp);
                    $pdo->exec($sql_content);
                    $success_msg = "Database successfully restored from uploaded file! All data has been overwritten.";
                    $pdo->prepare("INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, 'DATABASE_RESTORED', 'Master Admin performed a full database restore from an SQL file.', ?)")->execute([$admin_id, $ip]);
                } catch (PDOException $e) {
                    $error_msg = "Restore failed. Please ensure the SQL file is valid. Error: " . $e->getMessage();
                }
            } else {
                $error_msg = "Invalid file type. Only .sql files are allowed.";
            }
        } else {
            $error_msg = "Please select a valid .sql backup file to upload.";
        }
    }
}

// ==========================================
// HANDLE FILE DOWNLOAD
// ==========================================
if (isset($_GET['download'])) {
    $file = basename($_GET['download']);
    $filepath = $backup_dir . '/' . $file;
    if (file_exists($filepath) && pathinfo($filepath, PATHINFO_EXTENSION) === 'sql') {
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="'.basename($filepath).'"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filepath));
        readfile($filepath);
        exit;
    }
}

// Fetch all existing backups in folder
$backups = [];
if (is_dir($backup_dir)) {
    $files = scandir($backup_dir);
    foreach ($files as $file) {
        if (pathinfo($file, PATHINFO_EXTENSION) === 'sql') {
            $backups[] = [
                'name' => $file,
                'size' => round(filesize($backup_dir . '/' . $file) / 1024, 2) . ' KB',
                'date' => date('F d, Y h:i A', filemtime($backup_dir . '/' . $file)),
                'timestamp' => filemtime($backup_dir . '/' . $file)
            ];
        }
    }
    // Sort newest first
    usort($backups, function($a, $b) { return $b['timestamp'] <=> $a['timestamp']; });
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Backup & Restore</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }</style>
</head>
<body class="text-slate-800">

    <nav class="bg-slate-900 text-white shadow-lg sticky top-0 z-50">
        <div class="max-w-7xl mx-auto px-4 py-3 flex justify-between items-center">
            <div class="flex items-center gap-4">
                <a href="global_reports.php" class="bg-slate-700 hover:bg-slate-600 text-white px-3 py-1.5 rounded-lg text-sm font-bold transition flex items-center shadow-sm">
                    <i class="fa-solid fa-arrow-left mr-2"></i> Dashboard
                </a>
                <div class="w-px h-6 bg-slate-700 mx-1"></div>
                <i class="fa-solid fa-database text-xl text-sky-400"></i>
                <h1 class="font-bold text-xl tracking-wide">Backup & Restore</h1>
            </div>
            <a href="logout.php" class="text-sm text-slate-400 hover:text-white transition"><i class="fa-solid fa-right-from-bracket mr-1"></i> Logout</a>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto px-4 py-8 pb-20">
        
        <?php if($success_msg): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded relative mb-6 font-bold shadow-sm animate-fade-in"><i class="fa-solid fa-check-circle mr-2"></i> <?= $success_msg ?></div>
        <?php endif; ?>
        <?php if($error_msg): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded relative mb-6 font-bold shadow-sm animate-fade-in"><i class="fa-solid fa-triangle-exclamation mr-2"></i> <?= $error_msg ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-8 mb-8">
            
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                <div class="bg-sky-50 px-5 py-4 border-b border-sky-100 flex items-center gap-3">
                    <i class="fa-solid fa-cloud-arrow-down text-2xl text-sky-600"></i>
                    <div>
                        <h2 class="font-black text-sky-900 uppercase tracking-wide">Generate Backup</h2>
                        <p class="text-xs text-sky-700 font-medium">Create a snapshot of the current database.</p>
                    </div>
                </div>
                <div class="p-6">
                    <p class="text-sm text-slate-600 mb-6 leading-relaxed">Clicking this button will freeze current transactions and generate a downloadable SQL file containing all your stores, reports, expenses, and settings.</p>
                    <form method="POST" onsubmit="document.getElementById('backupBtn').innerHTML = '<i class=\'fa-solid fa-spinner fa-spin mr-2\'></i> Generating...'; document.getElementById('backupBtn').disabled = true;">
                        <input type="hidden" name="action" value="create_backup">
                        <button type="submit" id="backupBtn" class="w-full bg-sky-600 hover:bg-sky-700 text-white font-bold py-3 rounded-lg shadow-md transition flex items-center justify-center">
                            <i class="fa-solid fa-download mr-2"></i> Create Backup Now
                        </button>
                    </form>
                </div>
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                <div class="bg-red-50 px-5 py-4 border-b border-red-100 flex items-center gap-3">
                    <i class="fa-solid fa-clock-rotate-left text-2xl text-red-600"></i>
                    <div>
                        <h2 class="font-black text-red-900 uppercase tracking-wide">Restore Database</h2>
                        <p class="text-xs text-red-700 font-medium">Overwrite current system with an old backup.</p>
                    </div>
                </div>
                <div class="p-6">
                    <div class="bg-red-100 border border-red-300 text-red-800 p-3 rounded text-xs font-bold mb-4 flex items-start gap-2 shadow-inner">
                        <i class="fa-solid fa-triangle-exclamation mt-0.5"></i>
                        <p>WARNING: Restoring a database will PERMANENTLY ERASE all data added after the backup was created. This cannot be undone.</p>
                    </div>
                    <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('CRITICAL WARNING: Are you absolutely sure you want to overwrite the entire database?');">
                        <input type="hidden" name="action" value="restore_backup">
                        <div class="mb-4">
                            <input type="file" name="restore_file" accept=".sql" class="w-full border border-gray-300 rounded p-2 text-sm text-gray-700 cursor-pointer bg-gray-50 focus:outline-none" required>
                        </div>
                        <button type="submit" class="w-full bg-red-600 hover:bg-red-700 text-white font-bold py-3 rounded-lg shadow-md transition flex items-center justify-center">
                            <i class="fa-solid fa-upload mr-2"></i> Upload & Restore
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="bg-indigo-50 border border-indigo-200 rounded-xl shadow-sm p-6 mb-8 flex items-start gap-4">
            <i class="fa-solid fa-robot text-4xl text-indigo-500 mt-1"></i>
            <div>
                <h3 class="text-lg font-black text-indigo-900 mb-1">Automated Cron Backups</h3>
                <p class="text-sm text-indigo-800 mb-3 leading-relaxed">To make the system backup automatically every night without human intervention, copy the URL below and add it to your hosting provider's <strong>Cron Jobs</strong> (e.g., in cPanel) to run once a day.</p>
                <div class="bg-white border border-indigo-300 px-4 py-2 rounded font-mono text-sm text-indigo-900 shadow-inner inline-block select-all">
                    <?php 
                    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https" : "http";
                    $domain = $_SERVER['HTTP_HOST'];
                    $path = rtrim(dirname($_SERVER['REQUEST_URI']), '/\\');
                    echo "$protocol://$domain$path/cron_backup.php?key=SECURE_BACKUP_KEY_777"; 
                    ?>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="bg-slate-50 px-5 py-4 border-b border-slate-200">
                <h2 class="font-bold text-slate-800 uppercase tracking-wide text-sm"><i class="fa-solid fa-folder-open text-slate-500 mr-2"></i> Server Backup Archive</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-slate-100 text-[10px] text-slate-500 uppercase font-bold tracking-wider">
                        <tr>
                            <th class="p-4 border-b">Filename</th>
                            <th class="p-4 border-b w-48">Date Created</th>
                            <th class="p-4 border-b w-32">File Size</th>
                            <th class="p-4 border-b w-32 text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-xs">
                        <?php if(empty($backups)): ?>
                            <tr><td colspan="4" class="p-8 text-center text-gray-400 italic">No backups found on the server.</td></tr>
                        <?php else: ?>
                            <?php foreach($backups as $b): ?>
                            <tr class="hover:bg-blue-50 transition">
                                <td class="p-4 font-mono font-bold text-slate-700"><?= htmlspecialchars($b['name']) ?></td>
                                <td class="p-4 text-gray-500"><?= $b['date'] ?></td>
                                <td class="p-4 font-mono text-gray-500"><?= $b['size'] ?></td>
                                <td class="p-4 flex gap-2 justify-center">
                                    <a href="?download=<?= urlencode($b['name']) ?>" class="bg-blue-100 hover:bg-blue-200 text-blue-700 px-3 py-1.5 rounded font-bold transition" title="Download"><i class="fa-solid fa-download"></i></a>
                                    <form method="POST" onsubmit="return confirm('Delete this backup from the server?');" class="inline m-0 p-0">
                                        <input type="hidden" name="action" value="delete_backup">
                                        <input type="hidden" name="filename" value="<?= htmlspecialchars($b['name']) ?>">
                                        <button type="submit" class="bg-red-100 hover:bg-red-200 text-red-700 px-3 py-1.5 rounded font-bold transition" title="Delete"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</body>
</html>