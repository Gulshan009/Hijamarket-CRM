<?php
/**
 * Cron: MT5 Account Sync
 * Run:  php cron/sync_mt5.php
 * Freq: Every 15 minutes  (* /15 * * * * php /path/to/crm/mlm/cron/sync_mt5.php)
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php';

$start    = microtime(true);
$accounts = mlmRows("SELECT id, mt5_login FROM mlm_mt5_accounts WHERE status='active'");

$synced = $failed = 0;
foreach ($accounts as $acc) {
    try {
        $result = MT5SyncService::syncAccount($acc->id);
        if ($result) {
            $synced++;
        } else {
            $failed++;
        }
    } catch (Throwable $e) {
        $failed++;
        error_log("[MT5Sync] Account #{$acc->id} (Login: {$acc->mt5_login}): ".$e->getMessage());
    }
}

$elapsed = round(microtime(true) - $start, 3);
$msg = "[".date('Y-m-d H:i:s')."] MT5 sync: {$synced} synced, {$failed} failed ({$elapsed}s)";
echo $msg.PHP_EOL;

$logDir = dirname(__DIR__).'/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
file_put_contents($logDir.'/sync_mt5.log', $msg.PHP_EOL, FILE_APPEND);
