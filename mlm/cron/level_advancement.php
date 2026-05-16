<?php
/**
 * Cron: Level Advancement Check
 * Run:  php cron/level_advancement.php
 * Freq: Every hour  (0 * * * * php /path/to/crm/mlm/cron/level_advancement.php)
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php';

$start    = microtime(true);
$promoted = LevelAdvancementService::runBatchCheck(); // returns int
$elapsed  = round(microtime(true) - $start, 3);

$allUsers = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE status='active'");
$msg = "[".date('Y-m-d H:i:s')."] Level check: {$allUsers} users checked, {$promoted} promoted ({$elapsed}s)";
echo $msg.PHP_EOL;

// Write to log file
$logDir = dirname(__DIR__).'/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
file_put_contents($logDir.'/level_advancement.log', $msg.PHP_EOL, FILE_APPEND);
