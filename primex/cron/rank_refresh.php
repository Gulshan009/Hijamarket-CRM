<?php
/**
 * PrimeX — Daily Rank Refresh Cron Job
 * Run via: php c:\crm\primex\cron\rank_refresh.php
 * Suggested schedule: daily at 01:00
 */
define('RUNNING_CRON', true);
define('PX_CLI', PHP_SAPI === 'cli');

require_once dirname(__DIR__).'/bootstrap.php';

$logDir  = dirname(__DIR__).'/logs';
$logFile = $logDir.'/rank_refresh.log';

if (!is_dir($logDir)) { mkdir($logDir, 0775, true); }

function cronLog(string $msg): void {
    global $logFile;
    $line = '['.date('Y-m-d H:i:s').'] '.$msg.PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    if (PX_CLI) echo $line;
}

cronLog('=== PrimeX Rank Refresh Started ===');

try {
    $result = RankService::refreshAll(8);

    cronLog("Passes run : {$result['passes']}");
    cronLog("Total updated : {$result['total_updated']}");

    if (!empty($result['rank_changes'])) {
        foreach ($result['rank_changes'] as $change) {
            cronLog("  User #{$change['user_id']}: rank {$change['old_rank']} → {$change['new_rank']}");
        }
    }

    // Write a simple heartbeat file so monitoring can verify cron ran
    file_put_contents($logDir.'/rank_refresh_last_run.txt', date('c').PHP_EOL);

    cronLog('=== Rank Refresh Complete ===');
    exit(0);
} catch (Throwable $e) {
    cronLog('ERROR: '.$e->getMessage());
    cronLog($e->getTraceAsString());
    exit(1);
}
