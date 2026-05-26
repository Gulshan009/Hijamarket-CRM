<?php
/**
 * Admin — Database Migration Runner
 * Safely applies pending SQL migrations from admin/migrations/*.sql
 * Tracks applied migrations in crm_migrations table.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Ensure tracking table exists with all required columns
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_migrations (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        filename    VARCHAR(200) NOT NULL UNIQUE,
        applied_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        applied_by  INT UNSIGNED NULL,
        status      ENUM('ok','error') NOT NULL DEFAULT 'ok',
        error_msg   TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Patch columns that may be missing if table was created by an older version
    $existingCols = array_column(dbRows("SHOW COLUMNS FROM crm_migrations"), 'Field');
    if (!in_array('applied_by', $existingCols)) dbExec("ALTER TABLE crm_migrations ADD COLUMN applied_by INT UNSIGNED NULL AFTER applied_at");
    if (!in_array('error_msg',  $existingCols)) dbExec("ALTER TABLE crm_migrations ADD COLUMN error_msg TEXT NULL AFTER status");
} catch (\Throwable $e) {
    die('Cannot create migrations tracking table: ' . htmlspecialchars($e->getMessage()));
}

$migrationsDir = __DIR__ . '/migration_files/';
$msg = $msgType = '';

// ── Scan migration files ──────────────────────────────────────────────────────
$files = glob($migrationsDir . '*.sql');
usort($files, fn($a, $b) => strcmp(basename($a), basename($b)));

$applied = [];
$rows = dbRows("SELECT filename, applied_at, status, error_msg FROM crm_migrations ORDER BY applied_at");
foreach ($rows as $r) $applied[$r->filename] = $r;

$pending = array_filter($files, fn($f) => !isset($applied[basename($f)]) || $applied[basename($f)]->status === 'error');

// ── POST: run selected migration ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act      = $_POST['action'] ?? '';
    $filename = basename(trim($_POST['filename'] ?? ''));

    if ($act === 'run' && $filename && preg_match('/^[a-z0-9_\-\.]+\.sql$/i', $filename)) {
        $path = $migrationsDir . $filename;
        if (!file_exists($path)) {
            $msg = "File not found: $filename"; $msgType = 'danger';
        } else {
            $sql = file_get_contents($path);
            // Split on semicolons, skip comments and empty statements
            $statements = array_filter(
                array_map('trim', preg_split('/;\s*\n/', $sql)),
                fn($s) => $s !== '' && !preg_match('/^--/', ltrim($s))
            );
            $errors = [];
            foreach ($statements as $stmt) {
                if (trim($stmt) === '') continue;
                try {
                    dbExec($stmt);
                } catch (\Throwable $e) {
                    // Some statements are expected to fail (CREATE IF NOT EXISTS / INSERT IGNORE)
                    $msg_txt = $e->getMessage();
                    // Only treat as real error if not "already exists" type
                    if (!preg_match('/already exists|Duplicate entry/i', $msg_txt)) {
                        $errors[] = $msg_txt;
                    }
                }
            }
            $hasError  = !empty($errors);
            $errorText = implode('; ', array_slice($errors, 0, 3));
            dbExec("INSERT INTO crm_migrations (filename, applied_by, status, error_msg) VALUES (?,?,?,?)
                    ON DUPLICATE KEY UPDATE applied_at=NOW(), applied_by=VALUES(applied_by), status=VALUES(status), error_msg=VALUES(error_msg)",
                [$filename, $admin->id, $hasError ? 'error' : 'ok', $hasError ? $errorText : null]);
            audit($admin->id, $admin->name, 'run_migration', 'system', 0, "$filename → " . ($hasError ? "ERROR: $errorText" : 'OK'));
            if ($hasError) {
                $msg = "Migration <strong>$filename</strong> completed with warnings: " . htmlspecialchars($errorText);
                $msgType = 'warning';
            } else {
                $msg = "Migration <strong>$filename</strong> applied successfully.";
                $msgType = 'success';
            }
            // Refresh applied list
            $rows = dbRows("SELECT filename, applied_at, status, error_msg FROM crm_migrations ORDER BY applied_at");
            $applied = [];
            foreach ($rows as $r) $applied[$r->filename] = $r;
            $pending = array_filter($files, fn($f) => !isset($applied[basename($f)]) || $applied[basename($f)]->status === 'error');
        }
    } elseif ($act === 'run_all') {
        $ran = 0; $errs = 0;
        foreach ($pending as $path) {
            $filename = basename($path);
            $sql = file_get_contents($path);
            $statements = array_filter(
                array_map('trim', preg_split('/;\s*\n/', $sql)),
                fn($s) => $s !== '' && !preg_match('/^--/', ltrim($s))
            );
            $errors = [];
            foreach ($statements as $stmt) {
                if (trim($stmt) === '') continue;
                try { dbExec($stmt); }
                catch (\Throwable $e) {
                    if (!preg_match('/already exists|Duplicate entry/i', $e->getMessage()))
                        $errors[] = $e->getMessage();
                }
            }
            $hasError = !empty($errors);
            dbExec("INSERT INTO crm_migrations (filename, applied_by, status, error_msg) VALUES (?,?,?,?)
                    ON DUPLICATE KEY UPDATE applied_at=NOW(), applied_by=VALUES(applied_by), status=VALUES(status), error_msg=VALUES(error_msg)",
                [$filename, $admin->id, $hasError ? 'error' : 'ok', $hasError ? implode('; ', array_slice($errors,0,2)) : null]);
            $hasError ? $errs++ : $ran++;
        }
        audit($admin->id, $admin->name, 'run_all_migrations', 'system', 0, "Applied $ran, errors $errs");
        $msg = "Applied <strong>$ran</strong> migration(s)." . ($errs ? " <strong>$errs</strong> had warnings — check below." : '');
        $msgType = $errs ? 'warning' : 'success';
        $rows = dbRows("SELECT filename, applied_at, status, error_msg FROM crm_migrations ORDER BY applied_at");
        $applied = []; foreach ($rows as $r) $applied[$r->filename] = $r;
        $pending = array_filter($files, fn($f) => !isset($applied[basename($f)]) || $applied[basename($f)]->status === 'error');
    }
}

$pendingCount = count($pending);

$pageTitle = 'DB Migrations'; $pageSection = 'migrations';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-database"></i>Database Migrations</h1>
    <div style="font-size:13px;color:var(--fg2)"><?= count($files) ?> total migrations · <?= $pendingCount ?> pending</div>
  </div>
  <?php if($pendingCount > 0): ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="run_all">
    <button type="submit" class="btn btn-primary"
            onclick="return confirm('Apply all <?= $pendingCount ?> pending migration(s)? This cannot be undone.')">
      <i class="fa-solid fa-play"></i> Apply All Pending (<?= $pendingCount ?>)
    </button>
  </form>
  <?php endif; ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<?php if($pendingCount > 0): ?>
<div style="background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.3);border-radius:10px;padding:14px 18px;margin-bottom:16px;display:flex;align-items:center;gap:12px">
  <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;font-size:20px;flex-shrink:0"></i>
  <div>
    <strong style="color:#f59e0b"><?= $pendingCount ?> pending migration<?= $pendingCount>1?'s':'' ?></strong> —
    These need to be applied to activate: commission wallets, asset-class rates, settlement log, marketing library, help center, multi-link referrals.
    <strong>Always back up your database before running migrations.</strong>
  </div>
</div>
<?php else: ?>
<div style="background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);border-radius:10px;padding:12px 18px;margin-bottom:16px;display:flex;align-items:center;gap:10px">
  <i class="fa-solid fa-circle-check" style="color:#10b981;font-size:18px"></i>
  <strong style="color:#10b981">All migrations applied.</strong> Database is up to date.
</div>
<?php endif; ?>

<div class="card">
<div class="table-wrap"><table class="data-table">
<thead><tr>
  <th>#</th>
  <th>Filename</th>
  <th>Description</th>
  <th style="text-align:center">Status</th>
  <th>Applied At</th>
  <th>Action</th>
</tr></thead>
<tbody>
<?php foreach($files as $i=>$path):
  $fn   = basename($path);
  $rec  = $applied[$fn] ?? null;
  $isPending = !$rec || $rec->status === 'error';
  // Extract description from first SQL comment line
  $rawSql = file_get_contents($path);
  preg_match('/^--\s*(.+)/m', $rawSql, $descMatch);
  $desc = $descMatch[1] ?? $fn;
?>
<tr>
  <td style="color:var(--fg2);font-size:12px"><?= $i+1 ?></td>
  <td>
    <code style="font-size:12px;color:var(--acc)"><?= e($fn) ?></code>
    <?php if($rec && $rec->status==='error'): ?>
    <div style="font-size:11px;color:#ef4444;margin-top:2px"><i class="fa-solid fa-circle-xmark"></i> <?= e(mb_strimwidth($rec->error_msg??'',0,100,'…')) ?></div>
    <?php endif; ?>
  </td>
  <td style="font-size:12px;color:var(--fg2)"><?= e($desc) ?></td>
  <td style="text-align:center">
    <?php if(!$rec): ?>
    <span style="background:rgba(245,158,11,.15);color:#f59e0b;padding:3px 10px;border-radius:10px;font-size:11px;font-weight:700">PENDING</span>
    <?php elseif($rec->status==='error'): ?>
    <span style="background:rgba(239,68,68,.12);color:#ef4444;padding:3px 10px;border-radius:10px;font-size:11px;font-weight:700">ERROR</span>
    <?php else: ?>
    <span style="background:rgba(16,185,129,.12);color:#10b981;padding:3px 10px;border-radius:10px;font-size:11px;font-weight:700">APPLIED</span>
    <?php endif; ?>
  </td>
  <td style="font-size:12px;color:var(--fg2)"><?= $rec ? date('d M Y H:i', strtotime($rec->applied_at)) : '—' ?></td>
  <td>
    <?php if($isPending): ?>
    <form method="post" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="run">
      <input type="hidden" name="filename" value="<?= e($fn) ?>">
      <button type="submit" class="btn btn-sm btn-primary"
              onclick="return confirm('Apply <?= e($fn) ?>?')">
        <i class="fa-solid fa-play"></i> Apply
      </button>
    </form>
    <?php else: ?>
    <span style="color:var(--fg2);font-size:12px">Applied</span>
    <?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody>
</table></div>
</div>

<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Migration Notes</h2></div>
  <div style="padding:16px;font-size:13px;line-height:1.7;color:var(--fg2)">
    <p><strong style="color:var(--fg)">What each migration adds:</strong></p>
    <ul style="padding-left:20px">
      <li><strong>002_multi_referral_links</strong> — <code>crm_ib_referral_links</code> table for multiple custom referral links per IB with click/registration tracking</li>
      <li><strong>003_commission_wallet</strong> — <code>crm_ib_wallets</code> + <code>crm_ib_wallet_txns</code> for commission account vs withdrawal wallet separation</li>
      <li><strong>004_asset_class_rates</strong> — <code>crm_asset_class_rates</code> + <code>crm_symbol_asset_map</code> for per-asset-class commission rates (Forex/Metals/Energy/Indices/Crypto)</li>
      <li><strong>005_marketing_library</strong> — <code>crm_marketing_materials</code> table for the banners/logos/GIFs/videos library</li>
      <li><strong>006_help_center</strong> — <code>crm_help_articles</code> table with 14 seeded FAQ articles</li>
      <li><strong>007_settlement_log</strong> — <code>crm_settlement_log</code> table for brokerage settlement records with unique IDs per trade</li>
    </ul>
    <p style="margin-top:10px"><i class="fa-solid fa-shield-halved" style="color:var(--acc)"></i> All migrations use <code>CREATE TABLE IF NOT EXISTS</code> and <code>INSERT IGNORE</code> — safe to re-run. They will not drop or alter existing data.</p>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
