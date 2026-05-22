<?php
/**
 * One-time helper: creates the old_crm database and imports the SQL dump.
 * DELETE THIS FILE after use.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_admin();

if (isDemoMode()) { header('Location: index.php'); exit; }

$sqlFile = 'C:/crm/trikundtrad_ffxliquidity (6).sql';
$dbName  = 'old_crm';

$msg = ''; $msgType = 'info'; $done = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {

    try {
        // Connect WITHOUT selecting a database
        $pdo = new PDO(
            'mysql:host=localhost;charset=utf8mb4',
            CRM_DB_USER, CRM_DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );

        // 1. Create database
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$dbName`");

        // 2. Read and execute the SQL dump in chunks (split on semicolons)
        if (!file_exists($sqlFile)) {
            throw new RuntimeException("SQL file not found at: $sqlFile");
        }

        $sql = file_get_contents($sqlFile);

        // Strip comments and split into individual statements
        // Remove single-line comments (-- ...) and multi-line (/* ... */)
        $sql = preg_replace('/\/\*.*?\*\//s', '', $sql);

        $statements = [];
        $current = '';
        $delimiter = ';';
        foreach (explode("\n", $sql) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) continue;
            // Handle DELIMITER changes if any
            if (stripos($trimmed, 'DELIMITER') === 0) continue;
            $current .= $line . "\n";
            if (str_ends_with(rtrim($trimmed), $delimiter)) {
                $stmt = trim($current);
                if ($stmt !== '' && $stmt !== $delimiter) {
                    $statements[] = $stmt;
                }
                $current = '';
            }
        }
        if (trim($current) !== '') $statements[] = trim($current);

        $count = 0; $errors = [];
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || $stmt === ';') continue;
            try {
                $pdo->exec($stmt);
                $count++;
            } catch (PDOException $e) {
                // Ignore "table already exists" errors
                if ($e->getCode() !== '42S01') {
                    $errors[] = substr($stmt, 0, 80).'… → '.$e->getMessage();
                }
            }
        }

        $msg = "✅ Database <strong>$dbName</strong> created and SQL dump imported successfully.<br>"
             . "<strong>$count</strong> statements executed."
             . (count($errors) ? '<br><br>⚠️ Non-fatal errors ('.count($errors).'):<br><pre style="font-size:11px;color:#fca5a5">'.implode("\n", array_slice($errors,0,20)).'</pre>' : '');
        $msgType = count($errors) ? 'warning' : 'success';
        $done = true;

    } catch (Throwable $e) {
        $msg = '❌ Error: ' . htmlspecialchars($e->getMessage());
        $msgType = 'danger';
    }
}

// Check if old_crm already exists
$alreadyExists = false;
try {
    $chk = new PDO('mysql:host=localhost;charset=utf8mb4', CRM_DB_USER, CRM_DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $alreadyExists = (bool)$chk->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$dbName'")->fetchColumn();
} catch(Throwable $e) {}

?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Import Old CRM Database</title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body>
<div style="max-width:700px;margin:60px auto;padding:0 20px;font-family:sans-serif">
  <div style="background:#161b2a;border:1px solid #1f2641;border-radius:14px;padding:32px">
    <h2 style="color:#4f8cff;margin:0 0 6px"><i class="fa-solid fa-database"></i> Import Old CRM Database</h2>
    <p style="color:#7a8299;font-size:13px;margin:0 0 24px">Creates <code><?= $dbName ?></code> and imports <code>trikundtrad_ffxliquidity (6).sql</code> automatically.</p>

    <?php if ($msg): ?>
    <div style="background:<?= $msgType==='success'?'rgba(34,197,94,.12)':($msgType==='danger'?'rgba(239,68,68,.12)':'rgba(245,158,11,.12)') ?>;border:1px solid <?= $msgType==='success'?'rgba(34,197,94,.3)':($msgType==='danger'?'rgba(239,68,68,.3)':'rgba(245,158,11,.3)') ?>;border-radius:8px;padding:14px 18px;color:<?= $msgType==='success'?'#86efac':($msgType==='danger'?'#fca5a5':'#fde68a') ?>;margin-bottom:20px;font-size:13px;line-height:1.7">
      <?= $msg ?>
    </div>
    <?php endif; ?>

    <?php if ($alreadyExists && !$done): ?>
    <div style="background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.3);border-radius:8px;padding:12px 16px;color:#fde68a;font-size:13px;margin-bottom:18px">
      ⚠️ Database <strong><?= $dbName ?></strong> already exists. Clicking import will re-run the SQL (existing tables will be skipped with "table already exists" warnings).
    </div>
    <?php endif; ?>

    <div style="background:#0d1020;border-radius:8px;padding:14px 18px;margin-bottom:22px;font-size:12.5px;color:#c8cadc">
      <div><strong style="color:#7a8299">SQL File:</strong> <?= htmlspecialchars($sqlFile) ?> 
        <?= file_exists($sqlFile) ? '<span style="color:#22c55e">✓ Found ('.round(filesize($sqlFile)/1024/1024,1).' MB)</span>' : '<span style="color:#ef4444">✗ NOT FOUND</span>' ?>
      </div>
      <div style="margin-top:6px"><strong style="color:#7a8299">Target DB:</strong> <code><?= $dbName ?></code>
        — <?= $alreadyExists ? '<span style="color:#f59e0b">already exists</span>' : '<span style="color:#4f8cff">will be created</span>' ?>
      </div>
      <div style="margin-top:6px"><strong style="color:#7a8299">MySQL User:</strong> <code><?= CRM_DB_USER ?></code> @ localhost</div>
    </div>

    <?php if (!$done): ?>
    <form method="post">
      <?= csrf_field() ?>
      <button type="submit" class="btn btn-primary" style="width:100%;padding:14px;font-size:15px"
        onclick="this.textContent='⏳ Importing… this may take 30-60 seconds…';this.disabled=true;this.form.submit()">
        <i class="fa-solid fa-file-import"></i> Create Database &amp; Import SQL Dump
      </button>
    </form>
    <?php else: ?>
    <a href="migrate_old_crm.php" class="btn btn-primary" style="display:block;text-align:center;padding:14px;font-size:15px">
      <i class="fa-solid fa-arrow-right"></i> Proceed to Migration Tool →
    </a>
    <?php endif; ?>

    <?php if ($done): ?>
    <p style="color:#7a8299;font-size:11px;margin-top:16px;text-align:center">
      ⚠️ Delete this file after use: <code>C:/crm/admin/import_old_db.php</code>
    </p>
    <?php endif; ?>
  </div>
</div>
</body></html>
