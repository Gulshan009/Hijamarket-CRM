<?php
/**
 * MLM System Installer
 * Run once: /mlm/install.php
 */
define('MLM_DB_HOST', 'localhost');
define('MLM_DB_USER', 'root');
define('MLM_DB_PASS', '');
define('MLM_DB_NAME', 'mlm_system');

$errors = [];
$success = [];

try {
    $pdo = new PDO('mysql:host='.MLM_DB_HOST.';charset=utf8mb4', MLM_DB_USER, MLM_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `".MLM_DB_NAME."` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `".MLM_DB_NAME."`");
    $sql = file_get_contents(__DIR__.'/database/schema.sql');
    // Split on semicolons but skip CREATE DATABASE and USE statements
    $stmts = array_filter(array_map('trim', explode(';', $sql)));
    foreach ($stmts as $stmt) {
        if (empty($stmt)) continue;
        if (stripos($stmt, 'CREATE DATABASE') === 0 || stripos($stmt, 'USE ') === 0) continue;
        $pdo->exec($stmt);
    }
    $success[] = 'Database and tables created successfully.';
    $success[] = 'Default admin: <b>admin@mlm.local</b> / password: <b>admin123</b> (change immediately!)';
} catch (Exception $e) {
    $errors[] = $e->getMessage();
}
?><!DOCTYPE html><html><head><title>MLM Install</title>
<style>body{font-family:sans-serif;background:#0a0d14;color:#edf0f7;padding:40px}
.card{background:rgba(15,19,35,.8);border:1px solid rgba(255,255,255,.07);border-radius:16px;padding:32px;max-width:600px;margin:0 auto}
.ok{color:#34d399}.err{color:#f87171}h2{margin-top:0}</style>
</head><body><div class="card">
<h2>MLM System — Installer</h2>
<?php foreach($errors as $e): ?><p class="err">✕ <?=htmlspecialchars($e)?></p><?php endforeach; ?>
<?php foreach($success as $s): ?><p class="ok">✓ <?=$s?></p><?php endforeach; ?>
<?php if(empty($errors)): ?>
<p style="margin-top:20px"><a href="admin/login.php" style="color:#6c8cff">→ Go to Admin Panel</a></p>
<p style="color:#f87171;font-size:13px">⚠ Delete or protect this file before going to production!</p>
<?php endif; ?>
</div></body></html>
