<?php
/**
 * IB Commission Auto-Sync Cron
 * ─────────────────────────────────────────────────────────────────────────────
 * Automatically processes closed MT5 trades and generates IB lot-based commissions.
 * Safe to run multiple times — calcIbTradeCommission() deduplicates by deal_id.
 *
 * USAGE (run from server):
 *   php /path/to/crm/cron/ib_commission_sync.php
 *   php /path/to/crm/cron/ib_commission_sync.php --from=2025-01-01 --to=2025-01-31
 *   php /path/to/crm/cron/ib_commission_sync.php --hours=2   (last N hours)
 *
 * RECOMMENDED SCHEDULE (Windows Task Scheduler or Linux cron):
 *   Every hour:   0 * * * * php /var/www/crm/cron/ib_commission_sync.php
 *   Every 30 min: 0,30 * * * * php /var/www/crm/cron/ib_commission_sync.php --hours=1
 *
 * WINDOWS TASK SCHEDULER:
 *   Program: php.exe
 *   Arguments: C:\crm\cron\ib_commission_sync.php
 *   Schedule: Every hour
 * ─────────────────────────────────────────────────────────────────────────────
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo 'CLI only'; exit(1);
}

define('RUNNING_CRON', true);
require_once dirname(__DIR__) . '/config.php';
set_time_limit(0);

// ── Parse CLI arguments ────────────────────────────────────────────────────
$opts  = getopt('', ['from:', 'to:', 'hours:', 'client:', 'dry-run', 'verbose']);
$dryRun  = isset($opts['dry-run']);
$verbose = isset($opts['verbose']);
$onlyClientId = isset($opts['client']) ? (int)$opts['client'] : 0;

// Fetch server's local date — MT5 range API filters by SERVER local time,
// not PHP/cron server time. Using PHP date() with a different timezone causes
// silent misses. Query the manager API for the authoritative local date.
$_serverDate = 'today';
try {
    $_timeRes = apiGet('/api/Health/time');
    $_localIso = $_timeRes['local'] ?? '';
    if ($_localIso && preg_match('/^(\d{4}-\d{2}-\d{2})/', $_localIso, $_m)) {
        $_serverDate = $_m[1]; // e.g. "2026-05-22"
    }
} catch (\Throwable $_e) {}

// Determine date range — `to` is exclusive (start-of-day), so +1 day
if (isset($opts['hours'])) {
    $hours    = max(1, (int)$opts['hours']);
    $dateFrom = date('Y-m-d', strtotime($_serverDate . " -{$hours} hours"));
    $dateTo   = date('Y-m-d', strtotime($_serverDate . ' +1 day'));
} elseif (isset($opts['from']) && isset($opts['to'])) {
    $dateFrom = $opts['from'];
    $dateTo   = date('Y-m-d', strtotime($opts['to'] . ' +1 day'));
} else {
    // Default: 2 days ago → tomorrow in server local time (safe catch-all window)
    $dateFrom = date('Y-m-d', strtotime($_serverDate . ' -2 days'));
    $dateTo   = date('Y-m-d', strtotime($_serverDate . ' +1 day'));
}

// ── Logging ───────────────────────────────────────────────────────────────
$logDir  = dirname(__DIR__) . '/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/ib_commission_sync_' . date('Y-m') . '.log';

function cronLog(string $msg, string $file): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $line;
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

cronLog("=== IB Commission Sync START | from={$dateFrom} to={$dateTo}" . ($dryRun ? ' [DRY-RUN]' : ''), $logFile);

// ── Load clients with MT5 logins and an IB referrer ───────────────────────
try {
    if ($onlyClientId) {
        $clients = dbRows(
            "SELECT c.id AS client_id, c.mt5_login, c.mt5_group, c.ib_id
             FROM crm_clients c
             WHERE c.id = ? AND c.mt5_login > 0 AND c.ib_id > 0 AND c.status = 'active'",
            [$onlyClientId]
        );
    } else {
        $clients = dbRows(
            "SELECT c.id AS client_id, c.mt5_login, c.mt5_group, c.ib_id
             FROM crm_clients c
             WHERE c.mt5_login > 0 AND c.ib_id > 0 AND c.status = 'active'
             ORDER BY c.id ASC"
        );
    }
} catch (\Throwable $e) {
    cronLog("FATAL: Cannot load clients — " . $e->getMessage(), $logFile);
    exit(1);
}

cronLog("Clients to process: " . count($clients), $logFile);

// ── Process each client ────────────────────────────────────────────────────
$totalDeals     = 0;
$totalProcessed = 0;
$totalSkipped   = 0;
$totalCommission= 0.0;
$clientErrors   = 0;

foreach ($clients as $client) {
    $clientId  = (int)$client->client_id;
    $mt5Login  = (int)$client->mt5_login;

    if ($verbose) {
        cronLog("  Client #{$clientId} MT5#{$mt5Login} ...", $logFile);
    }

    try {
        // Fetch deals from MT5 API for this date range
        $dealRes = apiGetLong("/api/deal/{$mt5Login}/range?from={$dateFrom}&to={$dateTo}");

        if (!empty($dealRes['error'])) {
            if ($verbose) cronLog("  Client #{$clientId}: MT5 API error: " . $dealRes['error'], $logFile);
            $clientErrors++;
            continue;
        }

        $deals = $dealRes['deals'] ?? [];
        if (empty($deals)) {
            if ($verbose) cronLog("  Client #{$clientId}: no deals", $logFile);
            continue;
        }

        // Filter to closing trades only (same logic as ib_commission_regen.php)
        $closingDeals = array_filter($deals, function ($d) {
            $volume = (float)($d['volume'] ?? $d['Volume'] ?? 0);
            if ($volume <= 0) return false;

            $entry  = $d['entry']  ?? null;
            $action = $d['action'] ?? null;

            // Must be a closing trade: entry=1 (OUT) or entry=2 (INOUT)
            $isClosing = ($entry === 1 || $entry === 2
                       || $entry === '1' || $entry === '2'
                       || $entry === 'OUT' || $entry === 'INOUT');

            // Must be a buy or sell trade (not balance/credit/etc.) — action=0 (BUY) or action=1 (SELL)
            $isTrade = ($action === 0 || $action === 1
                     || $action === '0' || $action === '1'
                     || $action === 'DEAL_BUY' || $action === 'DEAL_SELL'
                     || (is_string($action) && str_starts_with($action, 'DEAL_')
                         && !str_contains(strtoupper($action), 'BALANCE')
                         && !str_contains(strtoupper($action), 'CREDIT')));

            return $isClosing && $isTrade;
        });

        $clientDeals     = count($closingDeals);
        $clientProcessed = 0;
        $clientSkipped   = 0;
        $clientComm      = 0.0;

        foreach ($closingDeals as $d) {
            $dealId = (int)($d['dealId'] ?? $d['deal'] ?? $d['Deal'] ?? $d['ticket'] ?? $d['Ticket'] ?? 0);
            $lots   = (float)($d['volume'] ?? $d['Volume'] ?? 0);
            $symbol = (string)($d['symbol'] ?? $d['Symbol'] ?? '');

            if ($dealId <= 0 || $lots <= 0) continue;

            if ($dryRun) {
                $clientSkipped++;
                continue;
            }

            // Capture commission before and after to measure what was generated
            $before = (float)dbVal(
                "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE client_id=? AND deal_id=? AND commission_type='trade'",
                [$clientId, $dealId]
            );

            calcIbTradeCommission($clientId, $lots, $dealId, $symbol);

            $after = (float)dbVal(
                "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE client_id=? AND deal_id=? AND commission_type='trade'",
                [$clientId, $dealId]
            );

            $added = round($after - $before, 2);
            if ($added > 0) {
                $clientProcessed++;
                $clientComm += $added;
            } else {
                $clientSkipped++; // already processed or no configured rate
            }
        }

        $totalDeals      += $clientDeals;
        $totalProcessed  += $clientProcessed;
        $totalSkipped    += $clientSkipped;
        $totalCommission += $clientComm;

        if ($verbose && $clientDeals > 0) {
            cronLog(
                "  Client #{$clientId}: {$clientDeals} closing deals, " .
                "{$clientProcessed} new commissions (\${$clientComm}), {$clientSkipped} skipped",
                $logFile
            );
        }

    } catch (\Throwable $e) {
        cronLog("  ERROR Client #{$clientId}: " . $e->getMessage(), $logFile);
        $clientErrors++;
    }
}

// ── Summary ───────────────────────────────────────────────────────────────
$totalCommFmt = number_format($totalCommission, 2);
cronLog(
    "=== IB Commission Sync DONE | " .
    "clients=" . count($clients) . " errors={$clientErrors} | " .
    "deals={$totalDeals} new={$totalProcessed} skipped={$totalSkipped} | " .
    "commission=\${$totalCommFmt}" . ($dryRun ? ' [DRY-RUN — no changes written]' : ''),
    $logFile
);

exit(0);
