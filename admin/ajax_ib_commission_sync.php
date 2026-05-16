<?php
/**
 * Admin — IB Commission Auto-Sync (Web Trigger)
 *
 * Spawns cron/ib_commission_sync.php as a detached background process and
 * returns immediately — bypasses the IIS FastCGI 120s activity timeout entirely.
 * The actual sync work runs in a separate PHP CLI process.
 *
 * POST params:
 *   hours — look-back window in hours (default: 24)
 *   _csrf — CSRF token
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

$hours  = max(1, min(720, (int)($_POST['hours'] ?? 24)));
$phpBin = PHP_BINARY;
$script = realpath(dirname(__DIR__) . '/cron/ib_commission_sync.php');

if (!$script || !is_file($script)) {
    echo json_encode(['success' => false, 'error' => 'Cron script not found.']);
    exit;
}

$logDir  = dirname(__DIR__) . '/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/ib_commission_sync_' . date('Y-m') . '.log';

// ── Spawn detached background process (Windows cmd start /B) ─────────────────
// "start /B" creates a new detached process — IIS returns HTTP response
// immediately while PHP CLI runs the full sync independently.
$cmd = 'cmd /C "start /B "" '
     . '"' . addcslashes($phpBin,  '"') . '" '
     . '"' . addcslashes($script,  '"') . '" '
     . '--hours=' . $hours
     . ' >> "' . addcslashes($logFile, '"') . '" 2>&1"';

$started  = false;
$spawnErr = '';
try {
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (is_resource($proc)) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc); // returns immediately — start /B already detached
        $started = true;
    } else {
        $spawnErr = 'proc_open returned false';
    }
} catch (\Throwable $e) {
    $spawnErr = $e->getMessage();
}

if (!$started) {
    echo json_encode(['success' => false, 'error' => 'Could not start background process: ' . $spawnErr]);
    exit;
}

// Log the trigger
$entry = '[' . date('Y-m-d H:i:s') . '] [WebTrigger by admin #' . $admin->id
       . " ({$admin->name})] Spawned background sync --hours={$hours}";
@file_put_contents($logFile, $entry . PHP_EOL, FILE_APPEND | LOCK_EX);

audit($admin->id, $admin->name, 'IB_COMMISSION_SYNC', 'system', 0,
    "Web trigger: spawned background sync for last {$hours}h");

echo json_encode([
    'success' => true,
    'started' => true,
    'hours'   => $hours,
    'msg'     => "Sync started in background for the last {$hours}h. Refresh the page in ~30 seconds to see results in the log.",
]);
