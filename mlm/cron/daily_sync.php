<?php
/**
 * Cron: Daily MLM Sync - Auro Network
 *
 * Backfills mlm_transactions from CRM approved deposits,
 * recalculates total_invested (net), syncs mt5 initial_deposit,
 * and runs level advancement for all users.
 *
 * Run:  php cron/daily_sync.php
 * Freq: 0 6,18 * * * php /path/to/crm/mlm/cron/daily_sync.php >> /path/to/crm/mlm/logs/daily_sync.log 2>&1
 */
define('RUNNING_CRON', true);
require_once dirname(__DIR__).'/bootstrap.php';

$startTime = microtime(true);
$logLines  = [];

function syncLog(string $msg): void {
    global $logLines;
    $line = '['.date('Y-m-d H:i:s').'] '.$msg;
    echo $line.PHP_EOL;
    $logLines[] = $line;
}

syncLog('=== Auro Network MLM Daily Sync START ===');

// =====================================================
// STEP 1 - mlm_transactions from CRM approved deposits
//          One row per CRM deposit per MLM user.
//          Duplicate guard: crm_deposit_id unique check.
// =====================================================
syncLog('Step 1: Backfilling mlm_transactions from CRM approved deposits ...');

$crmDeps = crmRows(
    "SELECT d.id AS dep_id, d.client_id, d.mt5_login, d.amount, d.created_at
     FROM crm_deposits d
     WHERE d.status = 'approved'
     ORDER BY d.created_at ASC"
);

$txnInserted = 0;
$txnSkipped  = 0;

foreach ($crmDeps as $dep) {
    // Find matching MLM user
    $mlmUser = mlmRow("SELECT id FROM mlm_users WHERE crm_client_id = ?", [(int)$dep->client_id]);
    if (!$mlmUser) { $txnSkipped++; continue; }

    // Skip if already recorded (idempotent)
    $exists = mlmVal("SELECT id FROM mlm_transactions WHERE crm_deposit_id = ?", [(int)$dep->dep_id]);
    if ($exists) { $txnSkipped++; continue; }

    // Determine service_type: prefer account matching this mt5_login, fallback to any active
    $serviceType = 'copy_trading';
    $mt5Acct = mlmRow(
        "SELECT service_type FROM mlm_mt5_accounts WHERE user_id = ? AND mt5_login = ? LIMIT 1",
        [(int)$mlmUser->id, (int)$dep->mt5_login]
    );
    if ($mt5Acct) {
        $serviceType = $mt5Acct->service_type;
    } else {
        $anyAcct = mlmRow(
            "SELECT service_type FROM mlm_mt5_accounts WHERE user_id = ? AND status = 'active' LIMIT 1",
            [(int)$mlmUser->id]
        );
        if ($anyAcct) $serviceType = $anyAcct->service_type;
    }

    // Sanitize created_at — some legacy CRM rows have '0000-00-00 00:00:00'
    $createdAt = (empty($dep->created_at) || str_starts_with($dep->created_at, '0000'))
        ? date('Y-m-d H:i:s')
        : $dep->created_at;

    mlmExec(
        "INSERT INTO mlm_transactions (user_id, service_type, amount, status, crm_deposit_id, created_at)
         VALUES (?, ?, ?, 'completed', ?, ?)",
        [(int)$mlmUser->id, $serviceType, (float)$dep->amount, (int)$dep->dep_id, $createdAt]
    );
    $txnInserted++;
}
syncLog("  -> Inserted: {$txnInserted} | Skipped (no MLM user or already exists): {$txnSkipped}");

// =====================================================
// STEP 2 - Recalculate total_invested = net deposits
//          Uses CRM data: deposits - withdrawals >= 0
// =====================================================
syncLog('Step 2: Recalculating total_invested (net CRM approved deposits - withdrawals) ...');

$mlmUsers   = mlmRows("SELECT id, crm_client_id FROM mlm_users WHERE crm_client_id IS NOT NULL");
$invUpdated = 0;

foreach ($mlmUsers as $u) {
    $cid      = (int)$u->crm_client_id;
    $totalDep = (float)crmVal(
        "SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=? AND status='approved'",
        [$cid]
    );
    $totalWit = (float)crmVal(
        "SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE client_id=? AND status='approved'",
        [$cid]
    );
    $net = max(0.0, $totalDep - $totalWit);
    mlmAffect("UPDATE mlm_users SET total_invested=? WHERE id=?", [$net, (int)$u->id]);
    $invUpdated++;
}
syncLog("  -> Updated total_invested for {$invUpdated} users");

// =====================================================
// STEP 3 - Sync mlm_mt5_accounts.initial_deposit
//          Matched directly by mt5_login to CRM deposits
// =====================================================
syncLog('Step 3: Syncing mlm_mt5_accounts.initial_deposit from CRM deposits ...');

$mt5Accts   = mlmRows("SELECT id, mt5_login FROM mlm_mt5_accounts");
$mt5Updated = 0;

foreach ($mt5Accts as $acct) {
    $totalDep = (float)crmVal(
        "SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE mt5_login=? AND status='approved'",
        [(int)$acct->mt5_login]
    );
    if ($totalDep <= 0) continue;
    mlmAffect(
        "UPDATE mlm_mt5_accounts SET initial_deposit=?, last_synced_at=NOW() WHERE id=?",
        [$totalDep, (int)$acct->id]
    );
    $mt5Updated++;
}
syncLog("  -> Synced initial_deposit for {$mt5Updated} MT5 accounts");

// =====================================================
// STEP 4 - Level advancement batch check
//          Uses LevelAdvancementService (dual criteria:
//          direct_refs + business_volume from mlm_transactions)
// =====================================================
syncLog('Step 4: Running level advancement check for all active users ...');

$levelPromoted = LevelAdvancementService::runBatchCheck();
syncLog("  -> Promoted: {$levelPromoted} user(s) in first pass");

// Second pass: referrers of newly-promoted users may now qualify
if ($levelPromoted > 0) {
    $pass2 = LevelAdvancementService::runBatchCheck();
    if ($pass2 > 0) syncLog("  -> Second pass: {$pass2} additional promotion(s)");
}

// =====================================================
// STEP 5 - (REMOVED) Wallet balance is maintained by income calculators
//          and withdrawal deductions. Overwriting it here would destroy
//          balances from paid commissions, manual adjustments, etc.
// =====================================================
syncLog('Step 5: Skipped — wallet_balance maintained by income calculators');

// =====================================================
// SUMMARY
// =====================================================
$elapsed = round(microtime(true) - $startTime, 2);
syncLog('');
syncLog("=== DONE in {$elapsed}s | txn_new={$txnInserted} | inv_updated={$invUpdated} | mt5_synced={$mt5Updated} | promoted={$levelPromoted} ===");

$logDir = dirname(__DIR__).'/logs';
if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
file_put_contents($logDir.'/daily_sync.log', implode(PHP_EOL, $logLines).PHP_EOL, FILE_APPEND);
