<?php
/**
 * PrimeX — Database Installer
 * Visit once to create the primex_rank database and seed data.
 * DELETE THIS FILE after installation.
 */

// Basic protection: require a token via query string
// e.g. /primex/install.php?install_token=CHANGE_THIS_TOKEN
define('INSTALL_TOKEN', 'CHANGE_THIS_TOKEN');
if (($_GET['install_token'] ?? '') !== INSTALL_TOKEN) {
    http_response_code(403);
    die('<h2>Access Denied.</h2><p>Append ?install_token=CHANGE_THIS_TOKEN to the URL after setting the token in this file.</p>');
}

// ── DB credentials (without DB selected so we can create it) ──────────────
$host     = 'localhost';
$port     = 3306;
$user     = 'root';          // ← change
$password = '';              // ← change
$dbName   = 'primex_rank';

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>PrimeX — Installer</title>
<style>
  body{font-family:monospace;background:#111;color:#ddd;padding:2rem;max-width:900px;margin:auto}
  h1{color:#6c63ff}h2{color:#aaa}
  .ok{color:#4caf50}.err{color:#f44336}.info{color:#29b6f6}
  pre{background:#1a1a2e;padding:1rem;border-radius:8px;overflow-x:auto}
</style>
</head>
<body>
<h1>PrimeX Installer</h1>
<?php

function out(string $msg, string $cls='info'): void {
    echo "<p class='$cls'>".htmlspecialchars($msg, ENT_QUOTES)."</p>\n";
    ob_flush(); flush();
}

// ── Step 1: Connect without DB ────────────────────────────────────────────
try {
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    out("Connected to MySQL server.", 'ok');
} catch (PDOException $e) {
    out("Connection failed: ".$e->getMessage(), 'err'); die;
}

// ── Step 2: Create database ───────────────────────────────────────────────
try {
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$dbName`");
    out("Database '$dbName' ready.", 'ok');
} catch (PDOException $e) {
    out("DB creation failed: ".$e->getMessage(), 'err'); die;
}

// ── Step 3: Execute schema.sql ────────────────────────────────────────────
$schemaFile = __DIR__.'/database/schema.sql';
if (!file_exists($schemaFile)) {
    out("schema.sql not found at $schemaFile", 'err'); die;
}
$sql = file_get_contents($schemaFile);

// Split on semicolon, skip empty / comment lines
$statements = array_filter(
    array_map('trim', explode(';', $sql)),
    fn($s) => $s !== '' && !preg_match('/^--/', $s)
);

$ok = 0; $fail = 0;
foreach ($statements as $stmt) {
    try {
        $pdo->exec($stmt);
        $ok++;
    } catch (PDOException $e) {
        // Ignore "table already exists" errors (1050)
        if ($e->getCode() == '42S01') { $ok++; continue; }
        out("SQL error: ".$e->getMessage().' — '.substr($stmt,0,120), 'err');
        $fail++;
    }
}
out("Schema executed: $ok statements OK, $fail failed.", $fail ? 'err' : 'ok');

// ── Step 4: Create default admin ──────────────────────────────────────────
$adminUser = 'admin';
$adminPass = 'PrimeX@Admin1'; // ← change after login
$adminHash = password_hash($adminPass, PASSWORD_BCRYPT);

try {
    $adminEmail = 'admin@primex.local';
    $stmt = $pdo->prepare("SELECT id FROM px_admins WHERE email=?");
    $stmt->execute([$adminEmail]);
    if (!$stmt->fetch()) {
        $pdo->prepare("INSERT INTO px_admins (email,name,password_hash,role) VALUES (?,?,?,?)")
            ->execute([$adminEmail, 'Super Admin', $adminHash, 'superadmin']);
        out("Default admin created  — email: $adminEmail  password: $adminPass", 'ok');
    } else {
        out("Admin account '$adminEmail' already exists — skipping.", 'info');
    }
} catch (PDOException $e) {
    out("Admin creation failed: ".$e->getMessage(), 'err');
}

// ── Done ──────────────────────────────────────────────────────────────────
?>
<h2>Installation Complete</h2>
<p class="ok">&#10003; PrimeX database initialized successfully.</p>
<ul>
  <li>Admin URL: <code>/primex/admin/</code></li>
  <li>Default email: <code>admin@primex.local</code></li>
  <li>Default password: <code>PrimeX@Admin1</code> — <strong>change immediately</strong></li>
</ul>
<p class="err">&#9888; Delete or move this file (<code>install.php</code>) now to prevent re-use.</p>
</body>
</html>
