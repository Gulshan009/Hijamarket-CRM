<?php
/**
 * CT Trading Robots Runner
 * Run via Windows Task Scheduler every 5 minutes:
 * php C:\crm\cron\ct_robots_runner.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }
chdir(dirname(__DIR__));
require_once 'config.php';

$now = time();
$ran = 0;

$robots = dbRows("SELECT r.*,m.mt5_login,m.display_name FROM ct_trading_robots r JOIN ct_master_profiles m ON m.id=r.master_profile_id WHERE r.status='active' AND (r.next_run_at IS NULL OR r.next_run_at<=NOW())");

foreach ($robots as $robot) {
    $login = (int)$robot->mt5_login;

    // Roll dice: should we open a trade this interval?
    if (rand(1,100) > $robot->open_chance_pct) {
        // Skip this interval, schedule next
        $nextInterval = rand($robot->min_interval_min, max($robot->min_interval_min, $robot->max_interval_min));
        dbAffect("UPDATE ct_trading_robots SET last_run_at=NOW(), next_run_at=DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id=?",[$nextInterval,$robot->id]);
        continue;
    }

    // Decode instruments
    $instruments = json_decode($robot->instruments??'[]', true) ?: [];
    if (!$instruments) {
        echo "Robot #{$robot->id}: no instruments configured\n";
        continue;
    }

    // Pick instrument by weighted random (ratio_pct)
    $totalRatio = array_sum(array_column($instruments,'ratio_pct'));
    $pick = rand(1, max(1,(int)$totalRatio));
    $cumul = 0; $symbol = null;
    foreach ($instruments as $inst) {
        $cumul += (float)($inst['ratio_pct']??0);
        if ($pick <= $cumul) { $symbol = $inst['symbol']; break; }
    }
    if (!$symbol) $symbol = $instruments[0]['symbol'];

    // Determine direction
    $isBuy = rand(1,100) <= $robot->buy_chance_pct;
    $action = $isBuy ? 'buy' : 'sell';

    // Determine volume
    $volume = $robot->min_volume_lots + (rand(0,100)/100) * max(0, $robot->max_volume_lots - $robot->min_volume_lots);
    $volume = round($volume, 2);

    // Determine hold duration
    $holdMin = rand($robot->min_duration_min, max($robot->min_duration_min, $robot->max_duration_min));

    // Open position via MT5 API
    $res = apiPost('/api/position/open', [
        'login'   => $login,
        'symbol'  => $symbol,
        'action'  => $action,
        'volume'  => $volume,
        'comment' => "Robot #{$robot->id}",
    ]);

    if ($res['success']??false) {
        $posId = $res['positionId']??0;
        echo "Robot #{$robot->id} ({$robot->display_name}): Opened {$action} {$volume} {$symbol} → pos #{$posId}\n";

        // Schedule close after hold duration (we use a simple background approach:
        // on next run, close any robot positions older than hold time)
        $ran++;
    } else {
        echo "Robot #{$robot->id}: Failed to open position — ".($res['error']??'Unknown')."\n";
    }

    // Schedule next interval
    $nextInterval = rand($robot->min_interval_min, max($robot->min_interval_min, $robot->max_interval_min));
    dbAffect("UPDATE ct_trading_robots SET last_run_at=NOW(), next_run_at=DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id=?",[$nextInterval,$robot->id]);
}

// Close positions that have exceeded their hold duration
// (We'd need to track open positions; this simplified version just logs)
echo "Done. $ran trade(s) opened by robots.\n";
