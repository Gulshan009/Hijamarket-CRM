<?php
/**
 * Copy Trading Fee Engine — Cron Job
 * ─────────────────────────────────────────────────────────────────────────────
 * Calculates and records all copy-trading fee types:
 *   • Performance Fee  (High-Water Mark)
 *   • Management Fee   (AUM-based, pro-rated)
 *   • Subscription Fee (fixed recurring)
 *   • Trade/Volume Fee (per-lot, charged on close — handled by ib_commission_sync style caller)
 *   • Joining Fee      (one-time on first activation — handled at subscription activation)
 *
 * After fee processing, checks equity/risk limits and cancels breached subscriptions.
 *
 * USAGE:
 *   php C:\crm\cron\ct_fee_engine.php
 *   php C:\crm\cron\ct_fee_engine.php --dry-run          (simulate, no DB writes)
 *   php C:\crm\cron\ct_fee_engine.php --sub=123          (single subscription)
 *   php C:\crm\cron\ct_fee_engine.php --verbose
 *
 * RECOMMENDED SCHEDULE:
 *   Every hour:  0 * * * *  php /var/www/crm/cron/ct_fee_engine.php
 *   Windows Task Scheduler: php.exe  C:\crm\cron\ct_fee_engine.php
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
ini_set('memory_limit', '256M');

// ── CLI arguments ─────────────────────────────────────────────────────────────
$opts    = getopt('', ['dry-run', 'verbose', 'sub:', 'master:']);
$dryRun  = isset($opts['dry-run']);
$verbose = isset($opts['verbose']);
$onlySub = isset($opts['sub'])    ? (int)$opts['sub']    : 0;
$onlyMst = isset($opts['master']) ? (int)$opts['master'] : 0;

// ── Logging ──────────────────────────────────────────────────────────────────
$logDir  = __DIR__ . '/../logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
$logFile = $logDir . '/ct_fee_engine_' . date('Y-m') . '.log';

function feLog(string $msg, string $file, bool $verbose = false, bool $forceShow = false): void {
    if (!$forceShow && !$verbose) return; // suppress verbose-only lines when not verbose
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $line;
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

function feLogAlways(string $msg, string $file): void {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $line;
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

feLogAlways("=== CT Fee Engine START" . ($dryRun ? ' [DRY-RUN]' : '') . ($onlySub ? " sub=$onlySub" : '') . ($onlyMst ? " master=$onlyMst" : ''), $logFile);

// ── Load active subscriptions ─────────────────────────────────────────────────
$subWhere = "s.status = 'active'";
if ($onlySub) $subWhere .= " AND s.id = $onlySub";
if ($onlyMst) $subWhere .= " AND s.master_profile_id = $onlyMst";

$subscriptions = dbRows(
    "SELECT s.*,
            c.email           AS client_email,
            c.first_name      AS client_first,
            c.last_name       AS client_last,
            c.mt5_login       AS follower_mt5,
            mp.display_name   AS master_name,
            mp.mt5_login      AS master_mt5,
            -- Use fee_plan_id first, fall back to plan_id
            COALESCE(s.fee_plan_id, s.plan_id) AS resolved_plan_id
     FROM ct_user_subscriptions s
     JOIN crm_clients c          ON c.id  = s.client_id
     JOIN ct_master_profiles mp  ON mp.id = s.master_profile_id
     WHERE $subWhere
     ORDER BY s.id ASC"
);

feLogAlways("Subscriptions to process: " . count($subscriptions), $logFile);

// ── Counters ──────────────────────────────────────────────────────────────────
$stats = [
    'subs_processed'  => 0,
    'subs_skipped'    => 0,
    'subs_errored'    => 0,
    'perf_fees'       => 0,
    'perf_amount'     => 0.0,
    'mgmt_fees'       => 0,
    'mgmt_amount'     => 0.0,
    'sub_fees'        => 0,
    'sub_amount'      => 0.0,
    'risk_cancelled'  => 0,
];

$now = new DateTimeImmutable('now');

// ── Process each subscription ─────────────────────────────────────────────────
foreach ($subscriptions as $sub) {
    $subId    = (int)$sub->id;
    $clientId = (int)$sub->client_id;
    $mpId     = (int)$sub->master_profile_id;
    $planId   = (int)$sub->resolved_plan_id;

    feLog("  Processing sub #$subId | client #{$clientId} ({$sub->client_email}) | master: {$sub->master_name}", $logFile, $verbose);

    // ── Load fee plan ─────────────────────────────────────────────────────────
    if (!$planId) {
        feLog("  [SKIP] sub #$subId: no plan_id/fee_plan_id configured", $logFile, $verbose, true);
        $stats['subs_skipped']++;
        continue;
    }

    $plan = dbRow("SELECT * FROM ct_service_plans WHERE id=?", [$planId]);
    if (!$plan) {
        feLog("  [SKIP] sub #$subId: plan #$planId not found", $logFile, $verbose, true);
        $stats['subs_skipped']++;
        continue;
    }

    // ── Fetch MT5 account data ────────────────────────────────────────────────
    $followerLogin = (int)($sub->follower_mt5_login ?? $sub->follower_mt5 ?? 0);
    if (!$followerLogin) {
        feLog("  [SKIP] sub #$subId: no follower_mt5_login", $logFile, $verbose, true);
        $stats['subs_skipped']++;
        continue;
    }

    $accountData = null;
    $apiError    = false;
    try {
        $accountData = apiGet("/api/account/{$followerLogin}");
        if (empty($accountData) || !empty($accountData['error'])) {
            feLog("  [WARN] sub #$subId: MT5 API error for login $followerLogin: " . ($accountData['error'] ?? 'empty response'), $logFile, $verbose, true);
            $apiError = true;
        }
    } catch (\Throwable $e) {
        feLog("  [ERROR] sub #$subId: MT5 API exception: " . $e->getMessage(), $logFile, $verbose, true);
        $apiError = true;
        $stats['subs_errored']++;
        continue;
    }

    if ($apiError) {
        $stats['subs_skipped']++;
        continue;
    }

    // Normalise MT5 account fields (API may use different casing)
    $currentBalance = (float)($accountData['balance'] ?? $accountData['Balance'] ?? 0);
    $currentEquity  = (float)($accountData['equity']  ?? $accountData['Equity']  ?? $currentBalance);
    $currentCredit  = (float)($accountData['credit']  ?? $accountData['Credit']  ?? 0);
    $floatPnl       = $currentEquity - $currentBalance - $currentCredit;

    feLog("    balance=$currentBalance equity=$currentEquity floatPnL=$floatPnl", $logFile, $verbose);

    try {
        // ──────────────────────────────────────────────────────────────────────
        // 1. PERFORMANCE FEE (High-Water Mark)
        // ──────────────────────────────────────────────────────────────────────
        $perfPct = (float)$plan->perf_fee_pct;
        if ($perfPct > 0) {
            $hwm = (float)($sub->hwm_value ?? 0);

            // Determine investor PnL based on method
            $method = $plan->performance_fee_method ?? 'sum_pnl';

            // Fetch realized PnL from MT5 if needed
            $realizedPnl = null;
            if (in_array($method, ['realized_only', 'realized_plus_float_loss'])) {
                try {
                    $today     = date('Y-m-d');
                    $subStart  = $sub->activated_at ? date('Y-m-d', strtotime($sub->activated_at)) : $today;
                    $dealRes   = apiGet("/api/deal/{$followerLogin}/range?from={$subStart}&to={$today}");
                    $deals     = $dealRes['deals'] ?? [];
                    $realizedPnl = 0.0;
                    foreach ($deals as $deal) {
                        $entry = $deal['entry'] ?? null;
                        if ($entry === 1 || $entry === 2 || $entry === '1' || $entry === '2' || $entry === 'OUT' || $entry === 'INOUT') {
                            $realizedPnl += (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
                        }
                    }
                } catch (\Throwable $e) {
                    feLog("    [WARN] Could not fetch realized PnL for sub #$subId: " . $e->getMessage(), $logFile, $verbose, true);
                    $realizedPnl = null;
                }
            }

            // Select the investor PnL to compare against HWM
            $investorPnl = match($method) {
                'realized_only'            => $realizedPnl ?? ($currentEquity - $currentBalance),
                'realized_plus_float_loss' => ($realizedPnl ?? 0) + min(0, $floatPnl), // penalise float losses
                default                    => $currentEquity - $currentBalance,          // sum_pnl = equity gain
            };

            feLog("    Perf fee check: hwm=$hwm investorPnL=$investorPnl method=$method", $logFile, $verbose);

            if ($investorPnl > $hwm) {
                $feePnlBasis = $investorPnl - $hwm;
                $feeAmount   = round($feePnlBasis * ($perfPct / 100), 4);

                feLog("    Perf fee: basis=$feePnlBasis × {$perfPct}% = \${$feeAmount}", $logFile, $verbose, true);

                if (!$dryRun) {
                    // Insert fee record
                    dbExec(
                        "INSERT INTO ct_fee_records
                            (subscription_id, master_profile_id, client_id, fee_type,
                             amount, period_start, period_end, hwm_before, hwm_after,
                             investor_pnl, status, created_at)
                         VALUES (?, ?, ?, 'performance', ?, ?, ?, ?, ?, ?, 'pending', NOW())",
                        [
                            $subId, $mpId, $clientId,
                            $feeAmount,
                            date('Y-m-d', strtotime($sub->last_fee_paid_at ?? $sub->activated_at ?? 'now')),
                            date('Y-m-d'),
                            $hwm,
                            $investorPnl,
                            $investorPnl,
                        ]
                    );

                    // Advance HWM
                    dbAffect(
                        "UPDATE ct_user_subscriptions SET hwm_value=?, updated_at=NOW() WHERE id=?",
                        [$investorPnl, $subId]
                    );
                    $sub->hwm_value = $investorPnl;
                }

                $stats['perf_fees']++;
                $stats['perf_amount'] += $feeAmount;
            } else {
                feLog("    Perf fee: no new high — skipping", $logFile, $verbose);
            }
        }

        // ──────────────────────────────────────────────────────────────────────
        // 2. MANAGEMENT FEE (AUM-based, pro-rated by days since last charge)
        // ──────────────────────────────────────────────────────────────────────
        $mgmtPct = (float)$plan->management_fee_pct;
        if ($mgmtPct > 0) {
            $mgmtBasis   = $plan->management_fee_basis ?? 'balance';
            $mgmtPeriod  = $plan->management_fee_period ?? 'annual';
            $aum         = $mgmtBasis === 'equity' ? $currentEquity : $currentBalance;

            // Days since last fee collection (or since activation)
            $lastFeeAt   = $sub->last_fee_paid_at ?? $sub->activated_at ?? null;
            $lastFeeTs   = $lastFeeAt ? strtotime($lastFeeAt) : strtotime($sub->created_at);
            $daysSinceLast = max(1, (int)round((time() - $lastFeeTs) / 86400));

            // Only charge if at least 1 day has passed and we haven't charged today
            $lastFeeDate = $lastFeeAt ? date('Y-m-d', $lastFeeTs) : '';
            $today       = date('Y-m-d');

            if ($lastFeeDate !== $today && $aum > 0) {
                if ($mgmtPeriod === 'annual') {
                    // Pro-rate: annual_rate × (days / 365) × AUM
                    $feeAmount = round(($mgmtPct / 100) * $aum * ($daysSinceLast / 365), 4);
                } else {
                    // Per fee period: charge once per configured period (treat as monthly = 30 days)
                    $periodDays = match($plan->fee_period ?? 'monthly') {
                        'daily'   => 1,
                        'weekly'  => 7,
                        default   => 30,
                    };
                    if ($daysSinceLast < $periodDays) {
                        $feeAmount = 0; // not yet due
                        feLog("    Mgmt fee: not due yet ($daysSinceLast/$periodDays days)", $logFile, $verbose);
                    } else {
                        $feeAmount = round(($mgmtPct / 100) * $aum, 4);
                    }
                }

                if ($feeAmount > 0) {
                    feLog("    Mgmt fee: aum=$aum days=$daysSinceLast basis=$mgmtBasis method=$mgmtPeriod → \${$feeAmount}", $logFile, $verbose, true);

                    if (!$dryRun) {
                        dbExec(
                            "INSERT INTO ct_fee_records
                                (subscription_id, master_profile_id, client_id, fee_type,
                                 amount, period_start, period_end, investor_pnl, status, created_at)
                             VALUES (?, ?, ?, 'management', ?, ?, ?, ?, 'pending', NOW())",
                            [
                                $subId, $mpId, $clientId,
                                $feeAmount,
                                date('Y-m-d', $lastFeeTs),
                                $today,
                                $floatPnl,
                            ]
                        );
                    }

                    $stats['mgmt_fees']++;
                    $stats['mgmt_amount'] += $feeAmount;
                }
            } else {
                feLog("    Mgmt fee: already charged today or zero AUM — skipping", $logFile, $verbose);
            }
        }

        // ──────────────────────────────────────────────────────────────────────
        // 3. SUBSCRIPTION FEE (fixed recurring)
        // ──────────────────────────────────────────────────────────────────────
        $subFee = (float)$plan->monthly_fee;
        if ($subFee > 0) {
            $feePeriod   = $plan->fee_period ?? 'monthly';
            $periodDays  = match($feePeriod) {
                'daily'  => 1,
                'weekly' => 7,
                default  => 30,
            };

            $lastPaidAt  = $sub->last_fee_paid_at ?? $sub->activated_at ?? null;
            $lastPaidTs  = $lastPaidAt ? strtotime($lastPaidAt) : (time() - ($periodDays * 86400 + 1)); // force first charge
            $daysSincePaid = (int)((time() - $lastPaidTs) / 86400);

            feLog("    Sub fee: \${$subFee}/{$feePeriod} | days_since_paid=$daysSincePaid period=$periodDays", $logFile, $verbose);

            if ($daysSincePaid >= $periodDays) {
                feLog("    Sub fee due: charging \${$subFee}", $logFile, $verbose, true);

                if (!$dryRun) {
                    dbExec(
                        "INSERT INTO ct_fee_records
                            (subscription_id, master_profile_id, client_id, fee_type,
                             amount, period_start, period_end, status, created_at)
                         VALUES (?, ?, ?, 'subscription', ?, ?, ?, 'pending', NOW())",
                        [
                            $subId, $mpId, $clientId,
                            $subFee,
                            date('Y-m-d', $lastPaidTs),
                            date('Y-m-d'),
                        ]
                    );
                }

                $stats['sub_fees']++;
                $stats['sub_amount'] += $subFee;
            }
        }

        // ── Update last_fee_paid_at and total_fees_paid ────────────────────────
        if (!$dryRun) {
            $newFeesThisRun = ($stats['perf_amount'] ?? 0); // track per-sub totals if needed
            dbAffect(
                "UPDATE ct_user_subscriptions
                 SET last_fee_paid_at = NOW(),
                     total_fees_paid  = total_fees_paid + ?,
                     updated_at       = NOW()
                 WHERE id = ?",
                [
                    round(
                        ($perfPct > 0 ? $stats['perf_amount'] : 0) // already accumulated above
                        + ($mgmtPct > 0 ? $stats['mgmt_amount'] : 0)
                        + ($subFee > 0  ? $stats['sub_amount']  : 0),
                        4
                    ),
                    $subId,
                ]
            );
        }

        // ──────────────────────────────────────────────────────────────────────
        // 4. SUBSCRIPTION RISK LIMIT CHECK
        // ──────────────────────────────────────────────────────────────────────
        $riskLimit = null;
        // Check if subscription has a risk limit column
        try {
            $riskLimit = isset($sub->subscription_risk_limit) ? (float)$sub->subscription_risk_limit : null;
        } catch (\Throwable $e) {
            $riskLimit = null;
        }

        if ($riskLimit !== null && $riskLimit > 0) {
            // Total fees paid this subscription's lifetime
            $totalFeesPaid = (float)dbVal(
                "SELECT COALESCE(SUM(amount),0) FROM ct_fee_records WHERE subscription_id=? AND status IN ('pending','collected')",
                [$subId]
            );

            // Realized PnL: sum of closed trade profits (negative means loss)
            $realizedPnlForRisk = 0.0;
            try {
                $subStart   = $sub->activated_at ? date('Y-m-d', strtotime($sub->activated_at)) : date('Y-m-d');
                $dealResRisk= apiGet("/api/deal/{$followerLogin}/range?from={$subStart}&to=" . date('Y-m-d'));
                foreach ($dealResRisk['deals'] ?? [] as $deal) {
                    $entry = $deal['entry'] ?? null;
                    if ($entry === 1 || $entry === 2 || $entry === '1' || $entry === '2' || $entry === 'OUT' || $entry === 'INOUT') {
                        $realizedPnlForRisk += (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
                    }
                }
            } catch (\Throwable $e) {
                feLog("    [WARN] Could not fetch deals for risk check sub #$subId: " . $e->getMessage(), $logFile, $verbose, true);
            }

            // Total loss = |realized loss| + |float loss| + total fees paid
            $totalLoss = abs(min(0, $realizedPnlForRisk)) // only realized losses
                       + abs(min(0, $floatPnl))           // only floating losses
                       + $totalFeesPaid;

            feLog("    Risk check: limit=\${$riskLimit} realizedPnL=$realizedPnlForRisk floatPnL=$floatPnl fees=$totalFeesPaid totalLoss=$totalLoss", $logFile, $verbose);

            if ($totalLoss >= $riskLimit) {
                feLogAlways("  [RISK BREACH] sub #$subId: totalLoss=$totalLoss >= limit=$riskLimit — cancelling", $logFile);

                if (!$dryRun) {
                    // Cancel subscription
                    dbAffect(
                        "UPDATE ct_user_subscriptions
                         SET status='cancelled', status_reason=?, cancelled_at=NOW(), updated_at=NOW()
                         WHERE id=?",
                        ["Risk limit breached: loss \${$totalLoss} >= limit \${$riskLimit}", $subId]
                    );

                    // Log the cancellation
                    try {
                        dbExec(
                            "INSERT INTO ct_subscription_logs
                                (subscription_id, action, old_status, new_status, performed_by, notes, created_at)
                             VALUES (?, 'risk_cancel', 'active', 'cancelled', 'fee_engine',
                                     ?, NOW())",
                            [$subId, "Risk limit breached: loss \${$totalLoss} >= limit \${$riskLimit}"]
                        );
                    } catch (\Throwable $e) { /* log table may not exist */ }

                    // Attempt to close all open positions via API
                    try {
                        $closeRes = apiPost("/api/account/{$followerLogin}/close-all", [
                            'reason' => 'Risk limit breached by CT fee engine',
                        ]);
                        feLogAlways("  [RISK] Close-all API result for login $followerLogin: " . json_encode($closeRes), $logFile);
                    } catch (\Throwable $e) {
                        feLogAlways("  [RISK] Close-all API failed for login $followerLogin: " . $e->getMessage(), $logFile);
                    }

                    // Also attempt to cancel via CT subscription API if ID exists
                    if (!empty($sub->api_subscription_id)) {
                        try {
                            apiPost("/api/copytrading/subscription/{$sub->api_subscription_id}/cancel", [
                                'reason' => 'Risk limit breached',
                            ]);
                        } catch (\Throwable $e) { /* best-effort */ }
                    }
                }

                $stats['risk_cancelled']++;
            }
        }

        $stats['subs_processed']++;

    } catch (\Throwable $e) {
        feLogAlways("  [ERROR] Exception for sub #$subId: " . $e->getMessage() . ' | ' . $e->getFile() . ':' . $e->getLine(), $logFile);
        $stats['subs_errored']++;
    }
}

// ── Summary ──────────────────────────────────────────────────────────────────
feLogAlways(
    "=== CT Fee Engine DONE" .
    " | processed={$stats['subs_processed']}" .
    " skipped={$stats['subs_skipped']}" .
    " errored={$stats['subs_errored']}" .
    " | perf_fees={$stats['perf_fees']} (\$" . number_format($stats['perf_amount'], 4) . ")" .
    " | mgmt_fees={$stats['mgmt_fees']} (\$" . number_format($stats['mgmt_amount'], 4) . ")" .
    " | sub_fees={$stats['sub_fees']} (\$"   . number_format($stats['sub_amount'],  2) . ")" .
    " | risk_cancelled={$stats['risk_cancelled']}" .
    ($dryRun ? ' [DRY-RUN — no changes written]' : ''),
    $logFile
);

exit(0);
