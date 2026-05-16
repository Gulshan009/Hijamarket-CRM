<?php
/**
 * Admin — MLM Binary Matching Income (Web Trigger)
 * Spawns mlm/cron/binary_matching.php as a detached background process.
 * POST params: _csrf, period_from (YYYY-MM-DD), period_to (YYYY-MM-DD), pct (float, optional)
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();
session_write_close();

ini_set('display_errors', '0');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !csrf_check_ajax()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid request.']);
    exit;
}

// Validate and sanitize date inputs
$periodFrom = trim($_POST['period_from'] ?? '');
$periodTo   = trim($_POST['period_to']   ?? '');
$pct        = trim($_POST['pct']         ?? '');

$dateRe = '/^\d{4}-\d{2}-\d{2}$/';
if (!preg_match($dateRe, $periodFrom) || !preg_match($dateRe, $periodTo)) {
    echo json_encode(['success' => false, 'error' => 'Invalid date range. Use YYYY-MM-DD format.']);
    exit;
}
if ($periodFrom > $periodTo) {
    echo json_encode(['success' => false, 'error' => 'period_from must be before period_to.']);
    exit;
}

$pctArg = '';
if ($pct !== '') {
    $pctFloat = (float)$pct;
    if ($pctFloat <= 0 || $pctFloat > 1) {
        echo json_encode(['success' => false, 'error' => 'pct must be between 0 and 1 (e.g. 0.03 for 3%).']);
        exit;
    }
    $pctArg = ' --pct=' . number_format($pctFloat, 4, '.', '');
}

$phpBin = PHP_BINARY;
$script = realpath(dirname(__DIR__) . '/mlm/cron/binary_matching.php');

if (!$script || !is_file($script)) {
    echo json_encode(['success' => false, 'error' => 'Cron script not found.']);
    exit;
}

$logDir  = dirname(__DIR__) . '/mlm/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/binary_matching.log';

$args = ' --period_from=' . escapeshellarg($periodFrom)
      . ' --period_to='   . escapeshellarg($periodTo)
      . $pctArg;

$cmd = 'cmd /C "start /B "" '
     . '"' . addcslashes($phpBin, '"') . '" '
     . '"' . addcslashes($script, '"') . '"'
     . ' --period_from=' . $periodFrom
     . ' --period_to='   . $periodTo
     . $pctArg
     . ' >> "' . addcslashes($logFile, '"') . '" 2>&1"';

$started = false; $spawnErr = '';
try {
    $proc = proc_open($cmd, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (is_resource($proc)) {
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        proc_close($proc);
        $started = true;
    } else { $spawnErr = 'proc_open returned false'; }
} catch (\Throwable $e) { $spawnErr = $e->getMessage(); }

if (!$started) {
    echo json_encode(['success' => false, 'error' => 'Could not start background process: ' . $spawnErr]);
    exit;
}

$label = "{$periodFrom} → {$periodTo}" . ($pctArg ? " @ {$pctFloat}" : '');
$entry = '[' . date('Y-m-d H:i:s') . '] [WebTrigger by admin #' . $admin->id . " ({$admin->name})] Binary matching: {$label}";
@file_put_contents($logFile, $entry . PHP_EOL, FILE_APPEND | LOCK_EX);

audit($admin->id, $admin->name, 'MLM_BINARY_MATCHING', 'system', 0, "Web trigger: binary matching {$label}");

echo json_encode(['success' => true, 'period_from' => $periodFrom, 'period_to' => $periodTo, 'msg' => "Binary matching for {$label} running in background."]);
