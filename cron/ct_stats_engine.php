<?php
/**
 * Copy Trading Stats Engine — Cron Script
 * ─────────────────────────────────────────────────────────────────────────────
 * Recalculates performance metrics and scores for all master accounts.
 * Updates ct_master_profiles and records equity snapshots.
 *
 * USAGE:
 *   php /path/to/crm/cron/ct_stats_engine.php
 *   php /path/to/crm/cron/ct_stats_engine.php --login=100123  (single master)
 *   php /path/to/crm/cron/ct_stats_engine.php --dry-run --verbose
 *
 * SCHEDULE: Every 30–60 minutes via Task Scheduler / cron
 * ─────────────────────────────────────────────────────────────────────────────
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo 'CLI only'; exit(1);
}

define('RUNNING_CRON', true);
chdir(dirname(__DIR__));
require 'config.php';
set_time_limit(0);

// ── CLI arguments ─────────────────────────────────────────────────────────────
$opts    = getopt('', ['login:', 'dry-run', 'verbose']);
$dryRun  = isset($opts['dry-run']);
$verbose = isset($opts['verbose']);
$onlyLogin = isset($opts['login']) ? (int)$opts['login'] : 0;

// ── Logging ───────────────────────────────────────────────────────────────────
$logDir  = __DIR__ . '/../logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/ct_stats_engine_' . date('Y-m') . '.log';

function statsLog(string $msg, string $file): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $line;
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

statsLog('=== CT Stats Engine START' . ($dryRun ? ' [DRY-RUN]' : '') . ($onlyLogin ? " login={$onlyLogin}" : ''), $logFile);

// ── Load master profiles ──────────────────────────────────────────────────────
try {
    if ($onlyLogin) {
        $masters = dbRows(
            "SELECT id, mt5_login, display_name FROM ct_master_profiles WHERE mt5_login=? AND is_blocked=0",
            [$onlyLogin]
        );
    } else {
        $masters = dbRows(
            "SELECT id, mt5_login, display_name FROM ct_master_profiles WHERE is_blocked=0 ORDER BY id ASC"
        );
    }
} catch (\Throwable $e) {
    statsLog('FATAL: Cannot load masters — ' . $e->getMessage(), $logFile);
    exit(1);
}

statsLog('Masters to process: ' . count($masters), $logFile);

// ── Helper: filter deals by time window ──────────────────────────────────────
function dealsInWindow(array $deals, int $days): array {
    if ($days <= 0) return $deals;
    $cutoff = time() - $days * 86400;
    return array_filter($deals, function($d) use ($cutoff) {
        $t = (int)($d['time'] ?? $d['Time'] ?? $d['closeTime'] ?? $d['close_time'] ?? 0);
        return $t >= $cutoff;
    });
}

// ── Helper: compute compound return from a list of closed deals ───────────────
// Deals must have 'profit' and optionally 'balance' for checkpointing.
// We use a simplified approach: sum profit relative to a running balance.
function computeReturn(array $deals): float {
    // Group by balance operations to checkpoint equity
    // Simplified: product of (1 + profit_i / balance_before_i) - 1
    // We approximate by tracking running balance starting from first balance deal
    $balance = 0.0;
    $compound = 1.0;

    // Sort by time ascending
    usort($deals, function($a, $b) {
        $ta = (int)($a['time'] ?? $a['Time'] ?? 0);
        $tb = (int)($b['time'] ?? $b['Time'] ?? 0);
        return $ta <=> $tb;
    });

    foreach ($deals as $d) {
        $action = $d['action'] ?? $d['Action'] ?? '';
        $profit = (float)($d['profit'] ?? $d['Profit'] ?? 0);
        $entry  = $d['entry'] ?? $d['Entry'] ?? '';

        // Balance / deposit operations — reset base
        $isBalance = ($action === 2 || $action === '2' || $action === 'DEAL_BALANCE'
                   || (is_string($action) && stripos($action, 'BALANCE') !== false));
        if ($isBalance) {
            $balance += $profit;
            continue;
        }

        // Only closed positions (entry=1 OUT or entry=2 INOUT)
        $isClose = ($entry === 1 || $entry === 2
                 || $entry === '1' || $entry === '2'
                 || $entry === 'OUT' || $entry === 'INOUT');
        if (!$isClose) continue;

        if ($balance > 0) {
            $compound *= (1 + $profit / $balance);
            $balance  += $profit;
        } elseif ($profit != 0) {
            // No balance checkpoint yet — accumulate as simple sum ratio later
            $balance = abs($profit) > 0 ? abs($profit) : 1;
            $compound *= (1 + $profit / $balance);
            $balance  += $profit;
        }
    }

    return round(($compound - 1) * 100, 4);
}

// ── Helper: max drawdown from deals ──────────────────────────────────────────
function computeMaxDrawdown(array $deals): float {
    usort($deals, function($a, $b) {
        $ta = (int)($a['time'] ?? $a['Time'] ?? 0);
        $tb = (int)($b['time'] ?? $b['Time'] ?? 0);
        return $ta <=> $tb;
    });

    $balance = 0.0;
    $peak    = 0.0;
    $maxDD   = 0.0;
    $compound = 1.0;
    $peakCompound = 1.0;

    foreach ($deals as $d) {
        $action = $d['action'] ?? $d['Action'] ?? '';
        $profit = (float)($d['profit'] ?? $d['Profit'] ?? 0);
        $entry  = $d['entry'] ?? $d['Entry'] ?? '';

        $isBalance = ($action === 2 || $action === '2' || $action === 'DEAL_BALANCE'
                   || (is_string($action) && stripos($action, 'BALANCE') !== false));
        if ($isBalance) {
            $balance += $profit;
            if ($balance > $peak) { $peak = $balance; $peakCompound = $compound; }
            continue;
        }

        $isClose = ($entry === 1 || $entry === 2
                 || $entry === '1' || $entry === '2'
                 || $entry === 'OUT' || $entry === 'INOUT');
        if (!$isClose) continue;

        if ($balance > 0) {
            $compound *= (1 + $profit / $balance);
            $balance  += $profit;
        }

        if ($compound > $peakCompound) {
            $peakCompound = $compound;
        }

        // DD = (1 - (1+return) / (1+max_return)) * 100
        if ($peakCompound > 0) {
            $dd = (1 - $compound / $peakCompound) * 100;
            if ($dd > $maxDD) $maxDD = $dd;
        }
    }

    return round($maxDD, 4);
}

// ── Helper: profit factor and win rate from closed trades ────────────────────
function computePFandWR(array $deals): array {
    $grossProfit = 0.0;
    $grossLoss   = 0.0;
    $winners     = 0;
    $losers      = 0;

    foreach ($deals as $d) {
        $action = $d['action'] ?? $d['Action'] ?? '';
        $profit = (float)($d['profit'] ?? $d['Profit'] ?? 0);
        $entry  = $d['entry'] ?? $d['Entry'] ?? '';

        $isBalance = ($action === 2 || $action === '2' || $action === 'DEAL_BALANCE'
                   || (is_string($action) && stripos($action, 'BALANCE') !== false));
        if ($isBalance) continue;

        $isClose = ($entry === 1 || $entry === 2
                 || $entry === '1' || $entry === '2'
                 || $entry === 'OUT' || $entry === 'INOUT');
        if (!$isClose) continue;

        if ($profit > 0) {
            $grossProfit += $profit;
            $winners++;
        } else {
            $grossLoss += abs($profit);
            $losers++;
        }
    }

    $total      = $winners + $losers;
    $profitFactor = $grossLoss > 0 ? round($grossProfit / $grossLoss, 4) : ($grossProfit > 0 ? 99.99 : 0.0);
    $winRate      = $total > 0 ? round($winners / $total * 100, 2) : 0.0;

    return ['profit_factor' => $profitFactor, 'win_rate' => $winRate, 'total' => $total, 'winners' => $winners];
}

// ── Helper: average trade duration (minutes) ─────────────────────────────────
function computeAvgDuration(array $deals): float {
    $durations = [];
    // Build position map: positionId => open_time
    $openTimes = [];

    foreach ($deals as $d) {
        $entry      = $d['entry'] ?? $d['Entry'] ?? '';
        $posId      = $d['positionId'] ?? $d['position'] ?? $d['Position'] ?? null;
        $time       = (int)($d['time'] ?? $d['Time'] ?? 0);

        $isOpen = ($entry === 0 || $entry === '0' || $entry === 'IN');
        $isClose = ($entry === 1 || $entry === 2
                 || $entry === '1' || $entry === '2'
                 || $entry === 'OUT' || $entry === 'INOUT');

        if ($isOpen && $posId) {
            $openTimes[$posId] = $time;
        } elseif ($isClose && $posId && isset($openTimes[$posId]) && $time > $openTimes[$posId]) {
            $durations[] = ($time - $openTimes[$posId]) / 60; // convert to minutes
            unset($openTimes[$posId]);
        }
    }

    if (empty($durations)) return 0.0;
    return round(array_sum($durations) / count($durations), 1);
}

// ── Helper: active weeks ──────────────────────────────────────────────────────
function computeActiveWeeks(array $deals): int {
    $weeks = [];
    foreach ($deals as $d) {
        $t = (int)($d['time'] ?? $d['Time'] ?? 0);
        if ($t > 0) {
            $weekKey = date('Y-W', $t);
            $weeks[$weekKey] = true;
        }
    }
    return count($weeks);
}

// ── Helper: compute score ─────────────────────────────────────────────────────
function computeScore(
    float $returnTotal,
    float $return7d,
    float $return30d,
    float $maxDD,
    float $profitFactor,
    float $winRate,
    int   $trades90d,
    int   $activeWeeks
): int {
    $score = 0;

    // Return component (max 48pts)
    // 365d scaled to 20pts
    $returnScore  = min(20, max(0, $returnTotal / 100 * 20));
    // 7d bonus up to 3pts
    $returnScore += min(3, max(0, $return7d / 20 * 3));
    // 30d bonus up to 5pts
    $returnScore += min(5, max(0, $return30d / 50 * 5));
    // Capped at 28 for return-only, other bonuses up to 48 total
    // Additional caps from longer periods would come from full history already in returnTotal
    $returnScore  = min(48, $returnScore);

    // Drawdown component (max 21pts)
    // 10% DD = 20pts, 50%+ = 0pts, linear interpolation
    if ($maxDD <= 0) {
        $ddScore = 21;
    } elseif ($maxDD >= 50) {
        $ddScore = 0;
    } elseif ($maxDD <= 10) {
        $ddScore = 20 + (10 - $maxDD) / 10 * 1; // 10%=20, 0%=21
    } else {
        $ddScore = max(0, 20 - ($maxDD - 10) / 40 * 20);
    }

    // Win/Loss ratio component (max 8pts)
    // win_rate as proxy: >65%=8, >55%=6, >50%=4, else 0
    if ($winRate > 65) {
        $wrScore = 8;
    } elseif ($winRate > 55) {
        $wrScore = 6;
    } elseif ($winRate > 50) {
        $wrScore = 4;
    } else {
        $wrScore = 0;
    }

    // Profit factor component (max 14pts)
    if ($profitFactor > 2.0) {
        $pfScore = 14;
    } elseif ($profitFactor > 1.5) {
        $pfScore = 10;
    } elseif ($profitFactor > 1.2) {
        $pfScore = 7;
    } elseif ($profitFactor >= 1.0) {
        $pfScore = 2;
    } else {
        $pfScore = 0;
    }

    // Activity component (max ~11pts)
    $activityScore  = min(5, $activeWeeks * 0.5);                // up to 5pts from active weeks
    $activityScore += min(6, $trades90d / 50 * 6);               // up to 6pts from trade count

    $score = (int)round($returnScore + $ddScore + $wrScore + $pfScore + $activityScore);
    return min(100, max(0, $score));
}

// ── Process each master ───────────────────────────────────────────────────────
$processed  = 0;
$errors     = 0;
$blocked    = 0;
$now90dCutoff = time() - 90 * 86400;

foreach ($masters as $master) {
    $masterId  = (int)$master->id;
    $mt5Login  = (int)$master->mt5_login;
    $name      = $master->display_name;

    if ($verbose) statsLog("  Processing master #{$masterId} ({$name}) MT5#{$mt5Login}", $logFile);

    try {
        // (a) Fetch trade history from MT5 API
        $histRes = apiGet("/api/history/{$mt5Login}?limit=500");

        $deals = [];
        if (!empty($histRes['deals'])) {
            $deals = (array)$histRes['deals'];
        } elseif (!empty($histRes['history'])) {
            $deals = (array)$histRes['history'];
        } elseif (is_array($histRes) && !isset($histRes['error'])) {
            $deals = $histRes; // response is the array directly
        }

        if (!empty($histRes['error'])) {
            if ($verbose) statsLog("  Master #{$masterId}: API error: " . $histRes['error'], $logFile);
            $errors++;
            continue;
        }

        // (b) Return total
        $returnTotal = computeReturn($deals);

        // (c) Return 7d
        $deals7d   = dealsInWindow($deals, 7);
        $return7d  = computeReturn($deals7d);

        // (d) Return 30d
        $deals30d  = dealsInWindow($deals, 30);
        $return30d = computeReturn($deals30d);

        // (e) Max drawdown (from all deals)
        $maxDD = computeMaxDrawdown($deals);

        // (f,g) Profit factor and win rate — last 90 days
        $deals90d = dealsInWindow($deals, 90);
        $pfwr     = computePFandWR($deals90d);
        $profitFactor = $pfwr['profit_factor'];
        $winRate      = $pfwr['win_rate'];
        $trades90d    = $pfwr['total'];

        // (h) Avg trade duration
        $avgDuration = computeAvgDuration($deals);

        // Active weeks (from all history)
        $activeWeeks = computeActiveWeeks($deals);

        // (i) Score
        $score = computeScore(
            $returnTotal, $return7d, $return30d,
            $maxDD, $profitFactor, $winRate,
            $trades90d, $activeWeeks
        );

        // (j) Followers count
        $followersCount = (int)dbVal(
            "SELECT COUNT(*) FROM ct_user_subscriptions WHERE master_profile_id=? AND status='active'",
            [$masterId]
        );

        // (k) AUM — sum of follower account balances from MT5 via subscriptions
        $aumUsd = 0.0;
        $followerSubs = dbRows(
            "SELECT follower_mt5_login FROM ct_user_subscriptions WHERE master_profile_id=? AND status='active' AND follower_mt5_login > 0",
            [$masterId]
        );
        foreach ($followerSubs as $sub) {
            $accRes = apiGet('/api/account/' . (int)$sub->follower_mt5_login);
            $bal    = (float)($accRes['balance'] ?? $accRes['Balance'] ?? 0);
            $aumUsd += $bal;
        }
        $aumUsd = round($aumUsd, 2);

        if ($verbose) {
            statsLog(
                "  Master #{$masterId}: score={$score} return={$returnTotal}% dd={$maxDD}% " .
                "pf={$profitFactor} wr={$winRate}% trades90={$trades90d} weeks={$activeWeeks} " .
                "followers={$followersCount} aum=\${$aumUsd}",
                $logFile
            );
        }

        if (!$dryRun) {
            // (l) Update ct_master_profiles
            dbExec(
                "UPDATE ct_master_profiles SET
                    score=?, return_total_pct=?, return_7d_pct=?, return_30d_pct=?,
                    max_drawdown_pct=?, profit_factor=?, win_rate_pct=?,
                    total_trades_90d=?, avg_trade_duration_min=?, active_weeks=?,
                    followers_count=?, aum_usd=?, stats_updated_at=NOW()
                 WHERE id=?",
                [
                    $score, $returnTotal, $return7d, $return30d,
                    $maxDD, $profitFactor, $winRate,
                    $trades90d, $avgDuration, $activeWeeks,
                    $followersCount, $aumUsd, $masterId,
                ]
            );

            // (m) Record equity snapshot if available
            $currentEquity  = (float)($histRes['equity'] ?? $histRes['Equity'] ?? 0);
            $currentBalance = (float)($histRes['balance'] ?? $histRes['Balance'] ?? 0);
            if ($currentEquity > 0 || $currentBalance > 0) {
                dbExec(
                    "INSERT INTO ct_master_equity_history (master_profile_id, equity, balance, recorded_at)
                     VALUES (?, ?, ?, NOW())",
                    [$masterId, $currentEquity, $currentBalance]
                );
            }
        }

        $processed++;

    } catch (\Throwable $e) {
        statsLog("  ERROR Master #{$masterId}: " . $e->getMessage(), $logFile);
        $errors++;
    }
}

// ── Risk checks ───────────────────────────────────────────────────────────────
// Check equity against any stored risk thresholds (daily_risk_pct / loss_limit columns if present)
// We check current equity vs aum_usd for a crude loss-limit guard
statsLog('Running risk limit checks…', $logFile);

try {
    $riskMasters = dbRows(
        "SELECT id, mt5_login, display_name, aum_usd, max_drawdown_pct
         FROM ct_master_profiles
         WHERE is_blocked=0 AND max_drawdown_pct >= 40"
    );

    foreach ($riskMasters as $rm) {
        $accRes = apiGet('/api/account/' . (int)$rm->mt5_login);
        $equity  = (float)($accRes['equity']  ?? $accRes['Equity']  ?? 0);
        $balance = (float)($accRes['balance'] ?? $accRes['Balance'] ?? 0);

        if ($balance > 0 && $equity > 0) {
            $liveDD = round((1 - $equity / $balance) * 100, 2);
            if ($liveDD >= 50) {
                if (!$dryRun) {
                    dbExec("UPDATE ct_master_profiles SET is_blocked=1 WHERE id=?", [$rm->id]);
                }
                statsLog(
                    "  RISK BLOCK: Master #{$rm->id} ({$rm->display_name}) MT5#{$rm->mt5_login} " .
                    "live drawdown={$liveDD}% >= 50% — is_blocked set to 1",
                    $logFile
                );
                $blocked++;
            }
        }
    }
} catch (\Throwable $e) {
    statsLog('Risk check error: ' . $e->getMessage(), $logFile);
}

// ── Summary ───────────────────────────────────────────────────────────────────
statsLog(
    "=== CT Stats Engine DONE | masters=" . count($masters) .
    " processed={$processed} errors={$errors} blocked={$blocked}" .
    ($dryRun ? ' [DRY-RUN — no changes written]' : ''),
    $logFile
);

exit(0);
