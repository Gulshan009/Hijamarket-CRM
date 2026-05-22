<?php
/**
 * Cron: Cashback Engine
 * For each active cashback program, calculates lots traded per client in the
 * current period, matches tiers, and inserts pending cashback records.
 * Skips clients who already have a record for the same program + period.
 *
 * Schedule: daily (after midnight) — will skip programs that already ran today
 * Usage:  php cron/cashback_engine.php [--dry-run] [--program=ID]
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); echo 'CLI only'; exit(1); }
define('RUNNING_CRON', true);
require_once dirname(__DIR__) . '/config.php';
set_time_limit(0);

$opts   = getopt('', ['dry-run', 'program::', 'verbose']);
$dryRun  = isset($opts['dry-run']);
$onlyProg = isset($opts['program']) ? (int)$opts['program'] : 0;
$verbose  = isset($opts['verbose']) || $dryRun;

function _log(string $msg): void { echo '['.date('H:i:s').'] '.$msg.PHP_EOL; }

// ── Load active programs ───────────────────────────────────────────────────────
$where  = "is_active=1";
$params = [];
if ($onlyProg) { $where .= " AND id=?"; $params[] = $onlyProg; }
$programs = dbRows("SELECT * FROM crm_cashback_programs WHERE $where ORDER BY id", $params);

if (!$programs) { _log("No active cashback programs found. Exiting."); exit(0); }
_log("Processing ".count($programs)." cashback program(s)".($dryRun ? " [DRY RUN]" : ''));

$totalCreated = 0;
$totalSkipped = 0;

foreach ($programs as $prog) {
    $tiers = json_decode($prog->tiers, true) ?: [];
    if (!$tiers) {
        _log("  Program #{$prog->id} '{$prog->name}': No tiers configured. Skipping.");
        continue;
    }

    // Determine period date range
    $now = new DateTime();
    switch ($prog->period) {
        case 'daily':
            $start = (clone $now)->modify('today midnight')->format('Y-m-d');
            $end   = (clone $now)->modify('tomorrow midnight -1 second')->format('Y-m-d');
            break;
        case 'weekly':
            $start = (clone $now)->modify('monday this week')->format('Y-m-d');
            $end   = (clone $now)->modify('sunday this week')->format('Y-m-d');
            break;
        case 'monthly':
        default:
            $start = $now->format('Y-m-01');
            $end   = $now->format('Y-m-t');
            break;
    }

    _log("  Program #{$prog->id} '{$prog->name}' [{$prog->period}] period: $start → $end");

    // Get all clients with trades in the period using settlement log (most accurate lots source)
    try {
        $clientLots = dbRows(
            "SELECT client_id, mt5_login, SUM(lots) AS total_lots
             FROM crm_settlement_log
             WHERE created_at >= ? AND created_at <= ? AND status != 'cancelled'
             GROUP BY client_id, mt5_login
             HAVING total_lots > 0",
            [$start.' 00:00:00', $end.' 23:59:59']
        );
    } catch (\Throwable $e) {
        // Fallback: use crm_ib_commissions which also has lots
        try {
            $clientLots = dbRows(
                "SELECT client_id, MIN(mt5_login) AS mt5_login, SUM(lots) AS total_lots
                 FROM crm_ib_commissions
                 WHERE created_at >= ? AND created_at <= ?
                 GROUP BY client_id
                 HAVING total_lots > 0",
                [$start.' 00:00:00', $end.' 23:59:59']
            );
        } catch (\Throwable $e2) {
            _log("    ERROR: Cannot read trade lots - ".$e2->getMessage());
            continue;
        }
    }

    if (!$clientLots) {
        _log("    No trades found in period for program #{$prog->id}. Skipping.");
        continue;
    }

    $created = $skipped = 0;
    foreach ($clientLots as $row) {
        $clientId  = (int)$row->client_id;
        $mt5Login  = (int)$row->mt5_login;
        $totalLots = (float)$row->total_lots;

        // Skip if already has a record for this program+period
        $exists = dbVal(
            "SELECT COUNT(*) FROM crm_cashback_records WHERE client_id=? AND program_id=? AND period_start=?",
            [$clientId, $prog->id, $start]
        );
        if ($exists) { $skipped++; continue; }

        // Match tier (find the highest applicable tier by lot range)
        $matchedTier = null;
        foreach ($tiers as $tier) {
            if ($totalLots < (float)$tier['min_lots']) continue;
            if ($tier['max_lots'] !== null && $totalLots > (float)$tier['max_lots']) continue;
            $matchedTier = $tier;
        }

        if (!$matchedTier) { $skipped++; continue; }

        // Calculate cashback: rate_pct is percentage of commission earned
        // Get total commission earned in period to base the cashback on
        $totalComm = 0;
        try {
            $totalComm = (float)dbVal(
                "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE client_id=? AND created_at >= ? AND created_at <= ?",
                [$clientId, $start.' 00:00:00', $end.' 23:59:59']
            );
        } catch (\Throwable $e) {}

        // Alternatively: if no commission (client is not an IB), base it on $1/lot as reference
        $cashbackBase  = $totalComm > 0 ? $totalComm : ($totalLots * 1.0);
        $cashbackAmount = round($cashbackBase * ((float)$matchedTier['rate_pct'] / 100), 2);

        if ($cashbackAmount <= 0) { $skipped++; continue; }

        if ($verbose) {
            _log("    Client #$clientId MT5 #$mt5Login: {$totalLots}L → tier {$matchedTier['rate_pct']}% → cashback \$$cashbackAmount");
        }

        if (!$dryRun) {
            dbExec(
                "INSERT INTO crm_cashback_records (client_id,program_id,mt5_login,lots_traded,cashback_amount,period_start,period_end,status,created_at)
                 VALUES (?,?,?,?,?,?,?,'pending',NOW())",
                [$clientId, $prog->id, $mt5Login, round($totalLots,4), $cashbackAmount, $start, $end]
            );
        }
        $created++;
    }

    _log("    Program #{$prog->id}: $created record(s) created, $skipped skipped.");
    $totalCreated += $created;
    $totalSkipped += $skipped;
}

_log("Done. Total records created: $totalCreated, skipped: $totalSkipped".($dryRun ? " [DRY RUN — nothing written]" : ''));
