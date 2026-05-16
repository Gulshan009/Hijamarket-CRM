<?php
/**
 * Admin — MLM MT5 Account Sync (Web Trigger)
 * Spawns mlm/cron/sync_mt5.php as a detached background process.
 * POST params: _csrf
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
$script = realpath(dirname(__DIR__) . '/mlm/cron/sync_mt5.php');

if (!$script || !is_file($script)) {
    echo json_encode(['success' => false, 'error' => 'Cron script not found.']);
    exit;
}

$logDir  = dirname(__DIR__) . '/mlm/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/sync_mt5.log';

$cmd = 'cmd /C "start /B "" '
     . '"' . addcslashes($phpBin, '"') . '" '
     . '"' . addcslashes($script, '"') . '"'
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

$entry = '[' . date('Y-m-d H:i:s') . '] [WebTrigger by admin #' . $admin->id . " ({$admin->name})] Spawned background MT5 sync";
@file_put_contents($logFile, $entry . PHP_EOL, FILE_APPEND | LOCK_EX);

audit($admin->id, $admin->name, 'MLM_MT5_SYNC', 'system', 0, 'Web trigger: spawned background MLM MT5 account sync');

echo json_encode(['success' => true, 'msg' => 'MT5 sync running in background. Page will refresh in ~15 seconds.']);
