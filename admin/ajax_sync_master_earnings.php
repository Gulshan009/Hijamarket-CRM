<?php
/**
 * Admin AJAX — Sync master performance fee earnings from MT5 deal history.
 * Called from copy_trading.php "Sync" button.
 *
 * Flow:
 *   1. Fetch all follower subscriptions for this master from MT5 API
 *   2. For each follower, pull their deal history
 *   3. For each profitable closing deal not yet recorded, calculate fee and insert
 *   4. Update master's total_earned and last_sync timestamp
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('Content-Type: application/json');

if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF error']); exit; }
if (isDemoMode()) { echo json_encode(['ok'=>false,'msg'=>'Not available in demo mode.']); exit; }

$masterId = (int)($_POST['master_id'] ?? 0);
if (!$masterId) { echo json_encode(['ok'=>false,'msg'=>'master_id required']); exit; }

$master = dbRow(
    "SELECT m.*, c.first_name, c.last_name, c.id AS client_id
     FROM crm_master_accounts m
     JOIN crm_clients c ON c.id = m.client_id
     WHERE m.id = ?",
    [$masterId]
);
if (!$master) { echo json_encode(['ok'=>false,'msg'=>'Master not found']); exit; }

// ── Fetch follower subscriptions from MT5 API ─────────────────────────────
$subRes        = apiGet("/api/copytrading/subscriptions/master/{$master->mt5_login}");
$subscriptions = $subRes['subscriptions'] ?? [];

if (empty($subscriptions)) {
    dbAffect("UPDATE crm_master_accounts SET last_sync=NOW() WHERE id=?", [$masterId]);
    audit($admin->id, $admin->name, 'sync_master_earnings', 'master', $masterId, 'Synced — no active followers');
    echo json_encode(['ok'=>true,'new'=>0,'msg'=>'No followers to sync.']);
    exit;
}

$newCount = 0;
$processed = 0;

foreach ($subscriptions as $sub) {
    $followerLogin = (int)($sub['followerLogin'] ?? 0);
    if (!$followerLogin) continue;

    // CRM client lookup for follower (check primary + secondary accounts)
    $followerClientId = (int)(dbVal("SELECT id FROM crm_clients WHERE mt5_login=?", [$followerLogin]) ?: 0);
    if (!$followerClientId) $followerClientId = (int)(dbVal("SELECT client_id FROM crm_client_accounts WHERE mt5_login=?", [$followerLogin]) ?: 0);

    // ── Fetch deals for this follower ───────────────────────────────────────
    $dealRes = apiGet("/api/deal/{$followerLogin}");
    $deals   = $dealRes['deals'] ?? $dealRes['Deals'] ?? [];

    foreach ($deals as $deal) {
        $processed++;

        // Deal ID — try multiple field names
        $dealId = (int)($deal['deal']   ?? $deal['Deal']   ??
                        $deal['ticket'] ?? $deal['Ticket'] ?? 0);
        if (!$dealId) continue;

        // Only profitable deals (positive profit = closing with gain)
        $profit = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
        if ($profit <= 0) continue;

        // Skip entry-type 0 (deal_entry_in = opening) when field available
        $entry = $deal['entry'] ?? $deal['Entry'] ?? null;
        if ($entry !== null && (int)$entry === 0) continue; // 0 = DEAL_ENTRY_IN

        // Deduplication check
        if (dbVal("SELECT id FROM crm_master_earnings WHERE deal_id=? AND master_id=?", [$dealId, $masterId])) {
            continue;
        }

        $feeAmount = round($profit * ((float)$master->performance_fee_pct / 100), 2);
        if ($feeAmount <= 0) continue;

        $symbol = $deal['symbol'] ?? $deal['Symbol'] ?? '';
        $lots   = round((float)($deal['volume'] ?? $deal['Volume'] ?? 0) / 10000, 4);

        // Closed-at timestamp (MT5 may return unix int or ISO string)
        $rawTime  = $deal['time'] ?? $deal['Time'] ?? $deal['timeCreate'] ?? null;
        $closedAt = null;
        if ($rawTime !== null) {
            $closedAt = is_numeric($rawTime)
                ? date('Y-m-d H:i:s', (int)$rawTime)
                : date('Y-m-d H:i:s', strtotime((string)$rawTime));
        }

        dbExec(
            "INSERT INTO crm_master_earnings
                (master_id, follower_client_id, follower_mt5_login, deal_id,
                 symbol, lots, follower_profit, fee_pct, fee_amount, deal_closed_at)
             VALUES (?,?,?,?,?,?,?,?,?,?)",
            [$masterId, $followerClientId, $followerLogin, $dealId,
             $symbol, $lots, $profit, (float)$master->performance_fee_pct,
             $feeAmount, $closedAt]
        );

        dbAffect("UPDATE crm_master_accounts SET total_earned = total_earned + ? WHERE id=?",
            [$feeAmount, $masterId]);

        $newCount++;
    }
}

// Notify master if new earnings found
if ($newCount > 0) {
    notify('client', (int)$master->client_id,
        'New Performance Fee Earnings',
        "You earned fees from $newCount new trade(s) by your followers. Check your copy trading dashboard.",
        'copy_status.php'
    );
}

dbAffect("UPDATE crm_master_accounts SET last_sync=NOW() WHERE id=?", [$masterId]);
audit($admin->id, $admin->name, 'sync_master_earnings', 'master', $masterId,
    "Synced master #{$masterId}: {$newCount} new earnings from {$processed} deals checked");

echo json_encode([
    'ok'  => true,
    'new' => $newCount,
    'msg' => "Sync complete. {$newCount} new earning(s) recorded from {$processed} deals checked.",
]);
