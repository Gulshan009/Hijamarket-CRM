<?php
/**
 * Admin — MLM Level Advancement (Web Trigger)
 *
 * Spawns mlm/cron/level_advancement.php as a detached background process and
 * returns immediately — bypasses the IIS FastCGI 120s activity timeout.
 *
 * POST params:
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

$phpBin = PHP_BINARY;
$script = realpath(dirname(__DIR__) . '/mlm/cron/level_advancement.php');

if (!$script || !is_file($script)) {
    echo json_encode(['success' => false, 'error' => 'Cron script not found.']);
    exit;
}

$logDir  = dirname(__DIR__) . '/mlm/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/level_advancement.log';

// ── Spawn detached background process (Windows cmd start /B) ─────────────────
$cmd = 'cmd /C "start /B "" '
     . '"' . addcslashes($phpBin, '"') . '" '
     . '"' . addcslashes($script, '"') . '"'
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
        proc_close($proc);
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
       . " ({$admin->name})] Spawned background level advancement check";
@file_put_contents($logFile, $entry . PHP_EOL, FILE_APPEND | LOCK_EX);

audit($admin->id, $admin->name, 'MLM_LEVEL_SYNC', 'system', 0,
    'Web trigger: spawned background MLM level advancement check');

echo json_encode([
    'success' => true,
    'started' => true,
    'msg'     => 'Level advancement running in background. Refresh in ~15 seconds to see results.',
]);
