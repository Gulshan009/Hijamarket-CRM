<?php
/**
 * Cron: Booster Tracking — Refresh rolling referral counts
 * Run:  php cron/booster_tracking.php
 * Freq: Daily  (0 2 * * * php /path/to/crm/mlm/cron/booster_tracking.php)
 *
 * For each user, counts how many referrals joined within the configurable
 * booster_days_window for their level and updates mlm_booster_tracking.
 * BoosterIncomeCalculator reads this to determine eligibility in realtime,
 * but this cron keeps the aggregate table current for dashboard stats.
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php';

$start   = microtime(true);
$updated = 0;

// Default window if no per-level config
$defaultWindow = 15;

// Get all users who have at least 1 referral
$referrers = mlmRows("SELECT DISTINCT referrer_id FROM mlm_referrals");

foreach ($referrers as $row) {
    $userId = (int)$row->referrer_id;
    $user   = mlmRow("SELECT current_level FROM mlm_users WHERE id=?", [$userId]);
    if (!$user) continue;

    // Get booster days window for this user's level
    $rate  = mlmRow("SELECT booster_days_window, booster_ref_threshold FROM mlm_income_rates WHERE level=?", [(int)$user->current_level]);
    $days  = $rate ? (int)$rate->booster_days_window : $defaultWindow;
    $threshold = $rate ? (int)$rate->booster_ref_threshold : 2;

    // Count referrals in last N days
    $recentRefs = (int)mlmVal(
        "SELECT COUNT(*) FROM mlm_referrals r
         JOIN mlm_users u ON u.id=r.user_id
         WHERE r.referrer_id=? AND r.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)",
        [$userId, $days]
    );

    mlmAffect(
        "INSERT INTO mlm_booster_tracking (user_id, refs_last_15d, window_start, updated_at)
         VALUES (?, ?, DATE_SUB(NOW(), INTERVAL ? DAY), NOW())
         ON DUPLICATE KEY UPDATE
           refs_last_15d = VALUES(refs_last_15d),
           window_start  = VALUES(window_start),
           updated_at    = NOW()",
        [$userId, $recentRefs, $days]
    );
    $updated++;
}

$elapsed = round(microtime(true) - $start, 3);
$msg = "[".date('Y-m-d H:i:s')."] Booster tracking: {$updated} users updated ({$elapsed}s)";
echo $msg.PHP_EOL;

$logDir = dirname(__DIR__).'/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
file_put_contents($logDir.'/booster_tracking.log', $msg.PHP_EOL, FILE_APPEND);
