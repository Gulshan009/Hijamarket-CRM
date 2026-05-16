<?php
/**
 * Cron: Binary Matching Income Batch
 *
 * Run weekly or monthly via Windows Task Scheduler or cron:
 *   php c:\crm\mlm\cron\binary_matching.php
 *   php c:\crm\mlm\cron\binary_matching.php --period_from=2026-03-16 --period_to=2026-03-22
 *   php c:\crm\mlm\cron\binary_matching.php --pct=0.03
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php';

$startTime = microtime(true);
echo '['.date('Y-m-d H:i:s').'] Binary Matching Income batch starting ...'.PHP_EOL;

// ── Parse CLI args ────────────────────────────────────────────────────────────
$opts = getopt('', ['period_from:','period_to:','pct:','label:','dry_run']);

$dryRun     = isset($opts['dry_run']);
$periodTo   = $opts['period_to']   ?? date('Y-m-d');
$periodFrom = $opts['period_from'] ?? date('Y-m-01');
$pct        = isset($opts['pct'])
    ? (float)$opts['pct']
    : (float)(mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='matching_pct'") ?? 0.03);
$label      = $opts['label'] ?? 'Cron — ' . date('d M Y', strtotime($periodTo));

echo "  Period: $periodFrom → $periodTo".PHP_EOL;
echo "  Rate:   ".round($pct*100,2)."%".PHP_EOL;
echo "  Mode:   ".($dryRun?'DRY RUN (no writes)':'LIVE').PHP_EOL;
echo PHP_EOL;

if ($dryRun) {
    // Preview-only: show breakdown for each eligible user without writing
    $users = mlmRows(
        "SELECT DISTINCT u.id, u.first_name, u.last_name, u.email, u.current_level
         FROM mlm_users u
         WHERE u.status='active' AND u.current_level >= 1
           AND EXISTS (SELECT 1 FROM mlm_referrals r WHERE r.referrer_id=u.id)
         ORDER BY u.id",
        []
    );
    echo sprintf("%-6s %-30s %-14s %-14s %-14s %-14s %-12s\n",
        'ID','Email','Total Biz','Big Leg','Combined','New Matched','Bonus');
    echo str_repeat('-', 110).PHP_EOL;

    $totalPotential = 0.0;
    foreach ($users as $u) {
        $bd = BinaryMatchingService::getUserBreakdown((int)$u->id);
        if (!$bd['eligible']) continue;
        $bonus = $bd['potential_bonus'];
        $totalPotential += $bonus;
        echo sprintf("%-6d %-30s %-14s %-14s %-14s %-14s %-12s\n",
            $u->id,
            substr($u->email, 0, 29),
            '$'.number_format($bd['total_business'],2),
            '$'.number_format($bd['big_leg_amount'],2),
            '$'.number_format($bd['combined_amount'],2),
            '$'.number_format($bd['new_matched'],2),
            '$'.number_format($bonus,2)
        );
    }
    echo PHP_EOL.'Total potential payout: $'.number_format($totalPotential,2).PHP_EOL;
    echo '[DRY RUN complete — no records written]'.PHP_EOL;
    exit(0);
}

// Prevent double-run: check for overlapping completed run
$overlap = mlmVal(
    "SELECT id FROM mlm_matching_runs
     WHERE status='completed' AND NOT (period_to < ? OR period_from > ?)",
    [$periodFrom, $periodTo]
);
if ($overlap) {
    echo "[ERROR] Overlapping completed run #$overlap already exists for this period. Aborting.".PHP_EOL;
    exit(1);
}

try {
    $result = BinaryMatchingService::runBatch($periodFrom, $periodTo, 0, $pct, $label);

    $elapsed = round(microtime(true) - $startTime, 2);
    echo "[SUCCESS] Run #".$result['run_id']." completed in {$elapsed}s".PHP_EOL;
    echo "  Paid:    ".$result['paid_count']." users = $".number_format($result['total_paid'],2).PHP_EOL;
    echo "  Skipped: ".$result['skipped_count']." users (no new matched volume)".PHP_EOL;

} catch (Exception $e) {
    echo "[FATAL] ".$e->getMessage().PHP_EOL;
    error_log('[MLM cron/binary_matching] '.$e->getMessage());
    exit(2);
}

exit(0);
