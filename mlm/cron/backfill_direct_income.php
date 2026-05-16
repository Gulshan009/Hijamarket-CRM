<?php
/**
 * Cron: Backfill Direct Income on historical transactions
 *
 * Runs DirectIncomeCalculator (and FdReferralIncomeCalculator) for all
 * existing mlm_transactions that have no 'direct' or 'fd_referral' commission yet.
 *
 * Booster and Matching are intentionally SKIPPED for historical data because:
 *   - Booster requires recent referrals in a rolling time window
 *   - Matching uses current-month team volume thresholds
 * Both are forward-looking bonuses and don't apply to past transactions.
 *
 * Run ONCE: php cron/backfill_direct_income.php
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php';

$startTime = microtime(true);
echo '['.date('Y-m-d H:i:s').'] Starting Direct Income backfill ...'.PHP_EOL;

// Find transactions that have no direct or fd_referral commission yet
$txns = mlmRows(
    "SELECT t.id, t.user_id, t.amount, t.service_type
     FROM mlm_transactions t
     WHERE t.status IN ('completed','locked','matured')
       AND NOT EXISTS (
           SELECT 1 FROM mlm_commissions c
           WHERE c.transaction_id = t.id
             AND c.type IN ('direct','fd_referral')
       )
     ORDER BY t.created_at ASC"
);

echo '['.date('Y-m-d H:i:s').'] Found '.count($txns).' transactions without direct income.'.PHP_EOL;

$processed = 0;
$skipped   = 0;
$errors    = [];

foreach ($txns as $txn) {
    try {
        if ($txn->service_type === 'fixed_deposit') {
            FdReferralIncomeCalculator::calculate((int)$txn->id, (float)$txn->amount);
        } else {
            // copy_trading, robofund, etc.
            DirectIncomeCalculator::calculate((int)$txn->id, (float)$txn->amount);
        }
        $processed++;
    } catch (Throwable $e) {
        $errors[] = 'txn#'.$txn->id.': '.$e->getMessage();
        $skipped++;
    }
}

// Also run level advancement on all users now that income rates are populated
echo '['.date('Y-m-d H:i:s').'] Running level advancement pass ...'.PHP_EOL;
ReferralChainService::clearCache();
$promoted = LevelAdvancementService::runBatchCheck();
if ($promoted > 0) {
    $promoted2 = LevelAdvancementService::runBatchCheck();
}

$elapsed = round(microtime(true) - $startTime, 2);
echo '['.date('Y-m-d H:i:s').'] === DONE in '.$elapsed.'s ==='.PHP_EOL;
echo '  Direct income generated for: '.$processed.' transactions'.PHP_EOL;
echo '  Skipped/errors: '.$skipped.PHP_EOL;
echo '  Users promoted: '.$promoted.($promoted2??0 > 0 ? ' + '.($promoted2??0) : '').PHP_EOL;

// Check final commission totals
$summary = mlmRows("SELECT type, COUNT(*) AS cnt, SUM(amount) AS total FROM mlm_commissions GROUP BY type ORDER BY total DESC");
echo PHP_EOL.'Commission summary:'.PHP_EOL;
foreach ($summary as $s) {
    echo '  '.$s->type.': '.number_format($s->cnt).' records = $'.number_format((float)$s->total, 2).PHP_EOL;
}

if ($errors) {
    echo PHP_EOL.'Errors:'.PHP_EOL;
    foreach ($errors as $e) echo '  '.$e.PHP_EOL;
}

// Log it
$logDir = dirname(__DIR__).'/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logLine = '['.date('Y-m-d H:i:s').'] Direct income backfill: '.$processed.' processed, '.$skipped.' skipped, '.$promoted.' promoted ('.$elapsed.'s)';
file_put_contents($logDir.'/daily_sync.log', $logLine.PHP_EOL, FILE_APPEND);
