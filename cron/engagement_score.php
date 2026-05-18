<?php
/**
 * Engagement & Retention Cron Job
 * Run: every 6 hours via cron: php /path/to/crm/cron/engagement_score.php
 * Also handles dormancy detection and retention alerts.
 */
define('RUNNING_CRON', true);
require_once __DIR__.'/../config.php';

$log = fn(string $msg) => error_log('[CRM Cron/Engagement] '.date('Y-m-d H:i:s').' '.$msg);
$log('Starting engagement score calculation…');

// ── Settings ────────────────────────────────────────────────────────────────
$wLogin   = (int)setting('eng_weight_login',   '5');
$wDeposit = (int)setting('eng_weight_deposit', '20');
$wTrade   = (int)setting('eng_weight_trade',   '15');
$wCtSub   = (int)setting('eng_weight_ct_sub',  '10');
$wKyc     = (int)setting('eng_weight_kyc',     '25');

$dormancyLoginDays = (int)setting('retention_dormancy_login_days', '30');
$dormancyTradeDays = (int)setting('retention_dormancy_trade_days', '60');
$retentionEnabled  = setting('retention_enabled', '1') === '1';

// ── Process all active clients in batches ────────────────────────────────────
$offset  = 0;
$batchSz = 500;
$updated = 0;
$flagged = 0;

while (true) {
    $clients = dbRows("SELECT id, status, kyc_status, created_at FROM crm_clients WHERE status != 'suspended' LIMIT $batchSz OFFSET $offset");
    if (!$clients) break;

    foreach ($clients as $c) {
        $cid = (int)$c->id;

        // ── Compute scores ────────────────────────────────────────────────
        $score = 0;

        // KYC
        if ($c->kyc_status === 'approved') $score += $wKyc;
        elseif ($c->kyc_status === 'pending') $score += (int)($wKyc / 3);

        // Last login (within 7 days = full, 30 days = half) — try multiple sources
        $lastLogin = null;
        try { $lastLogin = dbVal("SELECT MAX(login_at) FROM crm_client_logins WHERE client_id=?", [$cid]); } catch(\Throwable $e){}
        if (!$lastLogin) {
            try { $lastLogin = dbVal("SELECT MAX(created_at) FROM crm_client_events WHERE client_id=? AND event_type LIKE 'LOGIN%'", [$cid]); } catch(\Throwable $e){}
        }
        $loginAge = $lastLogin ? (time() - strtotime($lastLogin)) / 86400 : 999;
        if ($loginAge <= 7)      $score += $wLogin;
        elseif ($loginAge <= 30) $score += (int)($wLogin * 0.5);

        // Deposits (# of approved deposits, capped at 5× weight)
        $depCount = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id=? AND status='approved'", [$cid]);
        $depScore = min($wDeposit * 5, $depCount * $wDeposit);
        $score   += $depScore;

        $lastDep  = dbVal("SELECT MAX(created_at) FROM crm_deposits WHERE client_id=? AND status='approved'", [$cid]);
        $lastTrade= dbVal("SELECT MAX(created_at) FROM crm_client_events WHERE client_id=? AND event_type LIKE 'TRADE%'", [$cid]);

        // Trading activity
        $tradeAge = $lastTrade ? (time() - strtotime($lastTrade)) / 86400 : 999;
        if ($tradeAge <= 7)       $score += $wTrade;
        elseif ($tradeAge <= 30)  $score += (int)($wTrade * 0.5);

        // CT subscription active
        $ctActive = false;
        try { $ctActive = (bool)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE client_id=? AND status='active'", [$cid]); }
        catch (\Throwable $e){}
        if ($ctActive) $score += $wCtSub;

        // Cap at 100
        $score = min(100, $score);

        // ── Dormancy check ───────────────────────────────────────────────
        $isDormant = false;
        if ($loginAge > $dormancyLoginDays || ($depCount > 0 && $tradeAge > $dormancyTradeDays)) {
            $isDormant = true;
        }

        // ── Update client record ─────────────────────────────────────────
        $dormantSince = null;
        if ($isDormant) {
            $existing = dbRow("SELECT is_dormant, dormant_since FROM crm_clients WHERE id=?", [$cid]);
            if ($existing && !$existing->is_dormant) {
                $dormantSince = date('Y-m-d H:i:s');
            } else {
                $dormantSince = $existing->dormant_since ?? date('Y-m-d H:i:s');
            }
        }

        try {
            dbAffect("UPDATE crm_clients SET engagement_score=?,
                last_login_at=?,
                last_deposit_at=?,
                last_trade_at=?,
                total_deposits_count=?,
                is_dormant=?,
                dormant_since=?
                WHERE id=?",
                [
                    $score,
                    $lastLogin   ?: null,
                    $lastDep     ?: null,
                    $lastTrade   ?: null,
                    $depCount,
                    $isDormant ? 1 : 0,
                    $isDormant ? $dormantSince : null,
                    $cid,
                ]);
        } catch (\Throwable $e) {
            $log("Warn: could not update client $cid: ".$e->getMessage());
        }

        // ── Retention actions ────────────────────────────────────────────
        if ($retentionEnabled && $isDormant) {
            // Only trigger once per dormancy period (check if already flagged recently)
            $alreadyFlagged = dbVal(
                "SELECT COUNT(*) FROM crm_retention_actions WHERE client_id=? AND action_type='notification' AND created_at > DATE_SUB(NOW(), INTERVAL 14 DAY)",
                [$cid]
            );
            if (!$alreadyFlagged) {
                try {
                    notify('client', $cid, 'We miss you! 👋', 'It\'s been a while. Log in and explore your account today.', '/client/index');
                    dbExec("INSERT INTO crm_retention_actions (client_id,action_type,reason) VALUES (?,'notification','dormancy_detected')", [$cid]);

                    // Create a task for the assigned manager (column may not exist in all installs)
                    $mgr = null;
                    try { $mgr = dbVal("SELECT assigned_manager FROM crm_clients WHERE id=?", [$cid]); } catch(\Throwable $e){}
                    if ($mgr) {
                        $name = dbVal("SELECT CONCAT(first_name,' ',last_name) FROM crm_clients WHERE id=?", [$cid]);
                        dbExec("INSERT INTO crm_tasks (title,description,entity_type,entity_id,assigned_to,due_date,priority,created_by)
                            VALUES (?,?,?,?,?,?,?,0)",
                            ["Follow up: dormant client $name",
                             "Client has not logged in for $dormancyLoginDays+ days. Consider sending a retention offer.",
                             'client', $cid, (int)$mgr, date('Y-m-d', strtotime('+3 days')), 'medium']);
                    }
                    $flagged++;
                } catch (\Throwable $e) {
                    $log("Warn: retention action for client $cid failed: ".$e->getMessage());
                }
            }
        }

        $updated++;
    }

    $offset += $batchSz;
    if (count($clients) < $batchSz) break;
}

$log("Done. Updated $updated clients. Flagged $flagged dormant.");
echo "Done. Updated $updated clients, flagged $flagged dormant.\n";
