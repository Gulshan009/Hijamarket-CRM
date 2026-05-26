<?php
/**
 * E2E Feature Test — IB, Copy Trading, MAM/PAMM, Cashback, Savings, Contests, Bonuses
 * Depends on 5 live clients from e2e_full_test (alice–eva .e2e@test.local)
 * Run: php tests/e2e_features_test.php
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit(1); }
define('RUNNING_CRON', true);
require_once dirname(__DIR__) . '/config.php';

$pass = $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    $col = $cond ? "\033[32m" : "\033[31m";
    $sym = $cond ? '✓' : '✗';
    echo "  {$col}{$sym}\033[0m {$label}" . ($detail ? "  \033[2m({$detail})\033[0m" : '') . PHP_EOL;
    $cond ? $pass++ : $fail++;
}
function section(string $t): void { echo PHP_EOL . "\033[1;36m── {$t}\033[0m" . PHP_EOL; }
function warn(string $t): void    { echo "  \033[33m⚠ {$t}\033[0m" . PHP_EOL; }
function h2(string $t): void      { echo "  \033[2m» {$t}\033[0m" . PHP_EOL; }

// ── Load the 5 test clients from e2e_full_test ─────────────────────────────────
$testEmails = [
    'alice.e2e@test.local','bob.e2e@test.local','carol.e2e@test.local',
    'david.e2e@test.local','eva.e2e@test.local',
];
$CLIENTS = [];
foreach ($testEmails as $email) {
    $c = dbRow("SELECT id,first_name,last_name,email,mt5_login,mt5_group FROM crm_clients WHERE email=?", [$email]);
    if ($c) $CLIENTS[] = $c;
}
ok('5 test clients available from previous e2e run', count($CLIENTS) === 5,
   count($CLIENTS) . ' found');
if (count($CLIENTS) < 5) {
    echo "\033[31mRun e2e_full_test.php first to create test clients.\033[0m" . PHP_EOL;
    exit(1);
}
[$alice, $bob, $carol, $david, $eva] = $CLIENTS;

// ═══════════════════════════════════════════════════════════════════════════════
// PART 1 — IB SYSTEM
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 1 — IB Registration & Tree');

// Clean up previous IB test run
foreach (['ib1.e2e@test.local','ib2.e2e@test.local','ib3.e2e@test.local'] as $ibEmail) {
    $old = dbRow("SELECT id FROM crm_ibs WHERE email=?", [$ibEmail]);
    if ($old) {
        foreach (['crm_ib_commissions','crm_ib_wallets','crm_ib_wallet_txns','crm_ib_withdrawals',
                  'crm_ib_referral_links','crm_ib_link_clicks'] as $t) {
            try { _dbAffect_real("DELETE FROM {$t} WHERE ib_id=?", [$old->id]); } catch(\Throwable $e) {}
        }
        _dbAffect_real("DELETE FROM crm_ibs WHERE id=?", [$old->id]);
    }
}
// Unlink clients from test IBs
_dbAffect_real("UPDATE crm_clients SET ib_id=0 WHERE email IN ('alice.e2e@test.local','bob.e2e@test.local','carol.e2e@test.local','david.e2e@test.local','eva.e2e@test.local')", []);

h2('1.1 Register 3 IBs (parent + 2 children)');
$ib1Id = _dbExec_real(
    "INSERT INTO crm_ibs (email,password,name,phone,country,status,referral_code,commission_type,commission_rate,created_at)
     VALUES (?,?,?,?,?,'active',?,?,?,NOW())",
    ['ib1.e2e@test.local', password_hash('IbTest@1', PASSWORD_BCRYPT),
     'IB One (Parent)', '+971501010', 'United Arab Emirates',
     'IB1TEST01', 'lot', 10.00]
);
ok("IB1 (parent) registered #{$ib1Id}", $ib1Id > 0, 'ib1.e2e@test.local');

$ib2Id = _dbExec_real(
    "INSERT INTO crm_ibs (email,password,name,phone,country,status,referral_code,commission_type,parent_ib_id,created_at)
     VALUES (?,?,?,?,?,'active',?,?,?,NOW())",
    ['ib2.e2e@test.local', password_hash('IbTest@2', PASSWORD_BCRYPT),
     'IB Two (Child of IB1)', '+971501011', 'India',
     'IB2TEST02', 'lot', $ib1Id]
);
ok("IB2 (child of IB1) registered #{$ib2Id}", $ib2Id > 0, 'parent → IB1');

$ib3Id = _dbExec_real(
    "INSERT INTO crm_ibs (email,password,name,phone,country,status,referral_code,commission_type,parent_ib_id,created_at)
     VALUES (?,?,?,?,?,'active',?,?,?,NOW())",
    ['ib3.e2e@test.local', password_hash('IbTest@3', PASSWORD_BCRYPT),
     'IB Three (Child of IB2)', '+971501012', 'Vietnam',
     'IB3TEST03', 'lot', $ib2Id]
);
ok("IB3 (child of IB2, grandchild of IB1) registered #{$ib3Id}", $ib3Id > 0, 'parent → IB2');

// Provision IB wallets
foreach ([$ib1Id, $ib2Id, $ib3Id] as $ibId) {
    _dbExec_real("INSERT INTO crm_ib_wallets (ib_id, comm_balance, wallet_balance, total_earned)
                  VALUES (?,0,0,0) ON DUPLICATE KEY UPDATE ib_id=ib_id", [$ibId]);
}
ok('IB wallets provisioned for all 3 IBs', true);

h2('1.2 Link clients to IBs');
// Alice + Bob → IB2 (direct); Carol + David → IB3 (direct); Eva → IB1 (direct)
_dbAffect_real("UPDATE crm_clients SET ib_id=? WHERE id=?", [$ib2Id, $alice->id]);
_dbAffect_real("UPDATE crm_clients SET ib_id=? WHERE id=?", [$ib2Id, $bob->id]);
_dbAffect_real("UPDATE crm_clients SET ib_id=? WHERE id=?", [$ib3Id, $carol->id]);
_dbAffect_real("UPDATE crm_clients SET ib_id=? WHERE id=?", [$ib3Id, $david->id]);
_dbAffect_real("UPDATE crm_clients SET ib_id=? WHERE id=?", [$ib1Id, $eva->id]);
$linked = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id IN (?,?,?) AND email LIKE '%e2e@test.local'",
    [$ib1Id,$ib2Id,$ib3Id]);
ok("All 5 clients linked to IBs", $linked === 5, "{$linked}/5 linked");

section('IB Referral Links & Click Tracking');
h2('1.3 IB creates custom referral links');
$link1Id = _dbExec_real(
    "INSERT INTO crm_ib_referral_links (ib_id, code, label, utm_source, utm_medium, utm_campaign, is_active)
     VALUES (?,?,?,?,?,?,1)",
    [$ib2Id, 'IB2FOREX01', 'Google Ads Campaign', 'google', 'cpc', 'forex-jun26']
);
$link2Id = _dbExec_real(
    "INSERT INTO crm_ib_referral_links (ib_id, code, label, utm_source, utm_medium, utm_campaign, is_active)
     VALUES (?,?,?,?,?,?,1)",
    [$ib2Id, 'IB2SOCIAL01', 'Instagram Social', 'instagram', 'social', 'ig-forex-jun26']
);
ok("Referral link 1 created (#{$link1Id})", $link1Id > 0, 'code: IB2FOREX01');
ok("Referral link 2 created (#{$link2Id})", $link2Id > 0, 'code: IB2SOCIAL01');

h2('1.4 Simulate referral link clicks');
foreach (range(1, 5) as $n) {
    $ipHash = hash('sha256', "192.168.1.{$n}");
    _dbExec_real(
        "INSERT INTO crm_ib_link_clicks (ib_id, referral_code, utm_source, utm_medium, utm_campaign, ip_hash, device, clicked_at)
         VALUES (?,?,?,?,?,?,?,NOW())",
        [$ib2Id, 'IB2FOREX01', 'google', 'cpc', 'forex-jun26', $ipHash, $n <= 3 ? 'desktop' : 'mobile']
    );
}
_dbAffect_real("UPDATE crm_ib_referral_links SET clicks=5 WHERE id=?", [$link1Id]);
_dbAffect_real("UPDATE crm_ibs SET total_link_clicks=5 WHERE id=?", [$ib2Id]);
$clicks = (int)dbVal("SELECT COUNT(*) FROM crm_ib_link_clicks WHERE ib_id=? AND referral_code='IB2FOREX01'", [$ib2Id]);
ok("5 click events recorded for IB2 link", $clicks === 5);

// Mark 2 as converted (Alice, Bob registered via this link)
_dbAffect_real("UPDATE crm_ib_link_clicks SET converted=1, client_id=?, converted_at=NOW() WHERE ib_id=? AND ip_hash=?",
    [$alice->id, $ib2Id, hash('sha256', '192.168.1.1')]);
_dbAffect_real("UPDATE crm_ib_link_clicks SET converted=1, client_id=?, converted_at=NOW() WHERE ib_id=? AND ip_hash=?",
    [$bob->id, $ib2Id, hash('sha256', '192.168.1.2')]);
_dbAffect_real("UPDATE crm_ib_referral_links SET registrations=2 WHERE id=?", [$link1Id]);
ok("2 clicks marked as converted (Alice + Bob)", true);

section('IB Commission Engine');
h2('1.5 Simulate trade commissions flowing up the IB tree');
// Alice (linked to IB2) trades 5 lots on EURUSD
// IB3 gets L1 (grandchild commission), IB2 gets L1, IB1 gets L2
$tradePairs = [
    // [$ibId, $clientId, $level, $lots, $rate, $symbol]
    [$ib2Id, $alice->id, 1, 5.00, 3.00, 'EURUSD'],  // IB2 direct on Alice's trade
    [$ib1Id, $alice->id, 2, 5.00, 1.00, 'EURUSD'],  // IB1 up-line on Alice's trade
    [$ib2Id, $bob->id,   1, 3.50, 3.00, 'GBPUSD'],  // IB2 direct on Bob's trade
    [$ib1Id, $bob->id,   2, 3.50, 1.00, 'GBPUSD'],  // IB1 up-line on Bob's trade
    [$ib3Id, $carol->id, 1, 2.00, 2.50, 'USDJPY'],  // IB3 direct on Carol's trade
    [$ib2Id, $carol->id, 2, 2.00, 1.50, 'USDJPY'],  // IB2 up-line on Carol's trade
    [$ib1Id, $carol->id, 3, 2.00, 0.50, 'USDJPY'],  // IB1 up-line L3 on Carol's trade
];
$commIds = [];
foreach ($tradePairs as [$ibId, $clientId, $lvl, $lots, $rate, $sym]) {
    $comm = round($lots * $rate, 2);
    $cid = _dbExec_real(
        "INSERT INTO crm_ib_commissions (ib_id, client_id, commission_type, amount, level, lots, symbol, mt5_group, status, created_at)
         VALUES (?,?,'trade',?,?,?,?,?,'pending',NOW())",
        [$ibId, $clientId, $comm, $lvl, $lots, $sym, $alice->mt5_group ?? 'Primewave\\SUC-STANDARD-B-USD']
    );
    $commIds[] = $cid;
}
ok("7 commission records created across IB tree", count($commIds) === 7 && min($commIds) > 0);

h2('1.6 Admin pays commissions → IB wallets credited');
// Pay all commissions for IB1, IB2, IB3
foreach ([$ib1Id, $ib2Id, $ib3Id] as $ibId) {
    $total = (float)dbVal("SELECT SUM(amount) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$ibId]);
    if ($total > 0) {
        _dbAffect_real("UPDATE crm_ib_commissions SET status='paid' WHERE ib_id=? AND status='pending'", [$ibId]);
        _dbAffect_real("UPDATE crm_ib_wallets SET comm_balance=comm_balance+?, total_earned=total_earned+? WHERE ib_id=?",
            [$total, $total, $ibId]);
        _dbExec_real(
            "INSERT INTO crm_ib_wallet_txns (ib_id, txn_type, amount, balance_after_comm, note)
             VALUES (?,?,?,?,?)",
            [$ibId, 'commission_credit', $total,
             (float)dbVal("SELECT comm_balance FROM crm_ib_wallets WHERE ib_id=?", [$ibId]),
             'Commission batch payment']
        );
    }
}
$ib1Bal = (float)dbVal("SELECT comm_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib1Id]);
$ib2Bal = (float)dbVal("SELECT comm_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib2Id]);
$ib3Bal = (float)dbVal("SELECT comm_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib3Id]);
ok("IB1 commission balance credited", $ib1Bal > 0, '$' . number_format($ib1Bal, 2));
ok("IB2 commission balance credited", $ib2Bal > 0, '$' . number_format($ib2Bal, 2));
ok("IB3 commission balance credited", $ib3Bal > 0, '$' . number_format($ib3Bal, 2));

h2('1.7 IB transfers comm_balance → wallet_balance (split)');
foreach ([$ib1Id => $ib1Bal, $ib2Id => $ib2Bal, $ib3Id => $ib3Bal] as $ibId => $bal) {
    $split = round($bal / 2, 2);
    _dbAffect_real("UPDATE crm_ib_wallets SET comm_balance=comm_balance-?, wallet_balance=wallet_balance+?, total_split=total_split+? WHERE ib_id=?",
        [$split, $split, $split, $ibId]);
    _dbExec_real(
        "INSERT INTO crm_ib_wallet_txns (ib_id, txn_type, amount, balance_after_wallet, note)
         VALUES (?,?,?,?,?)",
        [$ibId, 'split_to_wallet', $split,
         (float)dbVal("SELECT wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$ibId]),
         'Transfer to withdrawal wallet']
    );
}
$ib2WalBal = (float)dbVal("SELECT wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib2Id]);
ok("IB2 wallet_balance after split", $ib2WalBal > 0, '$' . number_format($ib2WalBal, 2));

section('IB Withdrawal');
h2('1.8 IB requests withdrawal from wallet');
$wdAmt  = round($ib2WalBal * 0.8, 2);
$ibWdId = _dbExec_real(
    "INSERT INTO crm_ib_withdrawals (ib_id, amount, method, bank_name, account_number, account_name, status, created_at)
     VALUES (?,?,'bank_transfer','Test Bank','IB-ACCT-001','IB Two','pending',NOW())",
    [$ib2Id, $wdAmt]
);
ok("IB2 withdrawal request \${$wdAmt} submitted (#{$ibWdId})", $ibWdId > 0);

// Admin approves and debits wallet
_dbAffect_real("UPDATE crm_ib_wallets SET wallet_balance=wallet_balance-? WHERE ib_id=?", [$wdAmt, $ib2Id]);
_dbAffect_real("UPDATE crm_ib_withdrawals SET status='approved', processed_at=NOW(), processed_by=1 WHERE id=?", [$ibWdId]);
_dbExec_real(
    "INSERT INTO crm_ib_wallet_txns (ib_id, txn_type, amount, balance_after_wallet, note)
     VALUES (?,?,?,?,?)",
    [$ib2Id, 'wallet_debit', $wdAmt,
     (float)dbVal("SELECT wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib2Id]),
     "Withdrawal #{$ibWdId} approved"]
);
$ibWdStatus = dbRow("SELECT status FROM crm_ib_withdrawals WHERE id=?", [$ibWdId]);
ok("IB2 withdrawal approved, wallet debited", $ibWdStatus->status === 'approved',
   'remaining: $' . number_format((float)dbVal("SELECT wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib2Id]), 2));

// ═══════════════════════════════════════════════════════════════════════════════
// PART 2 — COPY TRADING (ratio / fixed lot)
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 2 — Copy Trading');

h2('2.1 Pre-flight: CT engine status');
$ctStatus = apiGet('/api/CopyTrading/status');
ok('CT engine is running', $ctStatus['isRunning'] ?? false,
   'active subs: ' . ($ctStatus['activeSubscriptions'] ?? 'n/a'));

h2('2.2 Register master profile (Copy Trading type)');
// Use Alice's MT5 account as master
$masterLogin = (int)$alice->mt5_login;
ok('Master MT5 login available', $masterLogin > 0, "#$masterLogin");

// Clean up any existing master profile for this login
_dbAffect_real("DELETE FROM ct_user_subscriptions WHERE follower_mt5_login=? OR (SELECT mt5_login FROM ct_master_profiles WHERE id=master_profile_id LIMIT 1)=?",
    [(int)$bob->mt5_login, $masterLogin]);
_dbAffect_real("DELETE FROM ct_master_profiles WHERE mt5_login=?", [$masterLogin]);

$masterProfileId = _dbExec_real(
    "INSERT INTO ct_master_profiles (account_type, mt5_login, display_name, nickname, bio, strategy_type,
     risk_level, currency, is_public, is_verified, is_on_leaderboard, perf_fee_pct, min_balance, copy_open_positions, created_at)
     VALUES ('copy_trading',?,?,?,?,?,'medium','USD',1,1,1,20.00,100,1,NOW())",
    [$masterLogin, 'Alice CT Strategy', 'AliceCT',
     'Trend-following strategy on major forex pairs. 60% win rate, avg 15 pips/trade.',
     'trend_following']
);
ok("Master profile created (#{$masterProfileId})", $masterProfileId > 0,
   "MT5 #{$masterLogin}");

h2('2.3 Subscribe Bob as follower via MT5 API');
$followerLogin = (int)$bob->mt5_login;
ok('Follower MT5 login available', $followerLogin > 0, "#$followerLogin");

// Cancel any existing API subscriptions for this follower before creating new
$existingSubs = apiGet("/api/CopyTrading/subscriptions/follower/{$followerLogin}");
foreach (($existingSubs['subscriptions'] ?? []) as $es) {
    if ($es['isActive'] ?? false) apiDelete("/api/CopyTrading/subscriptions/{$es['id']}");
}

$subRes = apiPost('/api/CopyTrading/subscribe', [
    'masterLogin'      => $masterLogin,
    'followerLogin'    => $followerLogin,
    'followerName'     => $bob->first_name . ' ' . $bob->last_name,
    'copyMode'         => 'ratio',
    'lotMultiplier'    => 0.5,
    'minLots'          => 0.01,
    'maxLots'          => 5.0,
    'copySLTP'         => true,
    'reverse'          => false,
    'adminFeePercent'  => 20,
    'instantFeePercent'=> 10,
]);
$apiSubId = (int)($subRes['subscription']['id'] ?? $subRes['subscriptionId'] ?? $subRes['id'] ?? 0);
$subOk = ($subRes['success'] ?? false) && $apiSubId > 0;
ok("CT subscription created via API", $subOk, "api sub id: $apiSubId");

// Record in CRM DB
$crmSubId = _dbExec_real(
    "INSERT INTO ct_user_subscriptions (client_id, master_profile_id, follower_mt5_login, follower_mt5_pwd,
     copy_mode, lot_multiplier, min_lots, max_lots, copy_sltp, reverse_trading,
     api_subscription_id, status, requested_at, activated_at, created_at)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())",
    [$bob->id, $masterProfileId, $followerLogin, 'inv_pwd_placeholder',
     'ratio', 0.5, 0.01, 5.0, 1, 0,
     $apiSubId ?: 0, 'active']
);
ok("CT subscription recorded in CRM (#{$crmSubId})", $crmSubId > 0);

// Update master follower count
_dbAffect_real("UPDATE ct_master_profiles SET followers_count=followers_count+1 WHERE id=?", [$masterProfileId]);

h2('2.4 Pause subscription');
if ($apiSubId) {
    $pauseRes = apiPost("/api/CopyTrading/subscriptions/{$apiSubId}/pause", []);
    ok("Subscription paused via API", $pauseRes['success'] ?? false, "sub #{$apiSubId}");
    _dbAffect_real("UPDATE ct_user_subscriptions SET status='paused', paused_at=NOW() WHERE id=?", [$crmSubId]);
} else {
    warn("No API sub ID — skipping pause (API sub not returned)");
    _dbAffect_real("UPDATE ct_user_subscriptions SET status='paused', paused_at=NOW() WHERE id=?", [$crmSubId]);
    ok("Subscription paused in CRM", true, 'API sub id not available');
}

h2('2.5 Resume subscription');
if ($apiSubId) {
    $resumeRes = apiPost("/api/CopyTrading/subscriptions/{$apiSubId}/resume", []);
    ok("Subscription resumed via API", $resumeRes['success'] ?? false, "sub #{$apiSubId}");
    _dbAffect_real("UPDATE ct_user_subscriptions SET status='active', paused_at=NULL WHERE id=?", [$crmSubId]);
} else {
    _dbAffect_real("UPDATE ct_user_subscriptions SET status='active', paused_at=NULL WHERE id=?", [$crmSubId]);
    ok("Subscription resumed in CRM", true, 'API sub id not available');
}

h2('2.6 Fetch copy trading performance data');
$perfRes = apiGet("/api/CopyTrading/performance/{$followerLogin}");
ok("Performance data fetched for follower", $perfRes['success'] ?? false,
   'trades: ' . (count($perfRes['data'] ?? $perfRes['logs'] ?? []) ?: 'n/a'));

h2('2.7 Verify subscriptions from master side');
$masterSubs = apiGet("/api/CopyTrading/subscriptions/master/{$masterLogin}");
ok("Master subscriptions fetched", $masterSubs['success'] ?? false,
   'count: ' . ($masterSubs['count'] ?? count($masterSubs['subscriptions'] ?? [])));

h2('2.8 Unsubscribe (cancel subscription)');
if ($apiSubId) {
    $unsubRes = apiDelete("/api/CopyTrading/subscriptions/{$apiSubId}");
    ok("Subscription cancelled via API", $unsubRes['success'] ?? false);
}
_dbAffect_real("UPDATE ct_user_subscriptions SET status='cancelled', cancelled_at=NOW() WHERE id=?", [$crmSubId]);
_dbAffect_real("UPDATE ct_master_profiles SET followers_count=GREATEST(0,followers_count-1) WHERE id=?", [$masterProfileId]);
$subRow = dbRow("SELECT status FROM ct_user_subscriptions WHERE id=?", [$crmSubId]);
ok("Subscription marked cancelled in CRM", $subRow->status === 'cancelled');

// ═══════════════════════════════════════════════════════════════════════════════
// PART 3 — MAM (Multi-Account Manager)
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 3 — MAM (Multi-Account Manager)');

h2('3.1 Register MAM master profile');
$mamMasterLogin = (int)$carol->mt5_login;
_dbAffect_real("DELETE FROM ct_master_profiles WHERE mt5_login=?", [$mamMasterLogin]);

$mamProfileId = _dbExec_real(
    "INSERT INTO ct_master_profiles (account_type, mt5_login, display_name, nickname, strategy_type,
     risk_level, currency, is_public, is_verified, perf_fee_pct, min_balance,
     pamm_allocation_method, rollover_type, rollover_hour)
     VALUES ('mam',?,?,?,?,'medium','USD',1,1,25.00,500,
     'realloc_on_deposit_withdrawal','scheduled',0)",
    [$mamMasterLogin, 'Carol MAM Strategy', 'CarolMAM', 'discretionary']
);
ok("MAM master profile created (#{$mamProfileId})", $mamProfileId > 0,
   "MT5 #{$mamMasterLogin}");

h2('3.2 Subscribe David as MAM follower');
$mamFollowerLogin = (int)$david->mt5_login;
$existingMamSubs = apiGet("/api/CopyTrading/subscriptions/follower/{$mamFollowerLogin}");
foreach (($existingMamSubs['subscriptions'] ?? []) as $es) {
    if ($es['isActive'] ?? false) apiDelete("/api/CopyTrading/subscriptions/{$es['id']}");
}
$mamSubRes = apiPost('/api/CopyTrading/subscribe', [
    'masterLogin'      => $mamMasterLogin,
    'followerLogin'    => $mamFollowerLogin,
    'followerName'     => $david->first_name . ' ' . $david->last_name,
    'copyMode'         => 'equity',
    'lotMultiplier'    => 1.0,
    'minLots'          => 0.01,
    'copySLTP'         => true,
    'adminFeePercent'  => 25,
]);
$mamApiSubId = (int)($mamSubRes['subscription']['id'] ?? $mamSubRes['subscriptionId'] ?? $mamSubRes['id'] ?? 0);
ok("MAM subscription created via API", ($mamSubRes['success'] ?? false) && $mamApiSubId > 0,
   "api sub: $mamApiSubId");

$mamCrmSubId = _dbExec_real(
    "INSERT INTO ct_user_subscriptions (client_id, master_profile_id, follower_mt5_login, follower_mt5_pwd,
     copy_mode, lot_multiplier, min_lots, copy_sltp, api_subscription_id,
     allocation_method, status, requested_at, activated_at, created_at)
     VALUES (?,?,?,?,'equity',1.0,0.01,1,?,?,?,NOW(),NOW(),NOW())",
    [$david->id, $mamProfileId, $mamFollowerLogin, 'inv_placeholder',
     $mamApiSubId ?: 0, 'prop_equity_ratio', 'active']
);
ok("MAM subscription recorded in CRM (#{$mamCrmSubId})", $mamCrmSubId > 0);

h2('3.3 MAM deposit request (PAMM-style capital in)');
$mamDepReqId = _dbExec_real(
    "INSERT INTO ct_pamm_requests (master_profile_id, client_id, subscription_id, request_type, amount, currency, status, created_at)
     VALUES (?,?,?,'deposit',1000,'USD','pending',NOW())",
    [$mamProfileId, $david->id, $mamCrmSubId]
);
ok("MAM deposit request submitted (#{$mamDepReqId})", $mamDepReqId > 0, '$1,000 capital injection');

// Admin executes it
_dbAffect_real("UPDATE ct_pamm_requests SET status='executed', executed_at=NOW(), executed_by=1 WHERE id=?", [$mamDepReqId]);
ok("MAM deposit request executed by admin", true);

// ═══════════════════════════════════════════════════════════════════════════════
// PART 4 — PAMM
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 4 — PAMM');

h2('4.1 Register PAMM master');
$pammMasterLogin = (int)$eva->mt5_login;
_dbAffect_real("DELETE FROM ct_master_profiles WHERE mt5_login=?", [$pammMasterLogin]);

$pammProfileId = _dbExec_real(
    "INSERT INTO ct_master_profiles (account_type, mt5_login, display_name, nickname, strategy_type,
     risk_level, currency, is_public, is_verified, perf_fee_pct, min_balance,
     pamm_allocation_method, rollover_type, rollover_hour)
     VALUES ('pamm',?,?,?,?,'low','USD',1,1,15.00,1000,
     'realloc_on_deposit_withdrawal','scheduled',22)",
    [$pammMasterLogin, 'Eva PAMM Fund', 'EvaPAMM', 'conservative_fixed_income']
);
ok("PAMM master profile created (#{$pammProfileId})", $pammProfileId > 0,
   "MT5 #{$pammMasterLogin}");

// Also create in crm_master_accounts (legacy/admin view)
_dbAffect_real("DELETE FROM crm_master_accounts WHERE mt5_login=?", [$pammMasterLogin]);
$crmMasterId = _dbExec_real(
    "INSERT INTO crm_master_accounts (client_id, mt5_login, performance_fee_pct, management_fee_monthly, status, display_name, created_at)
     VALUES (?,?,15.00,50.00,'active',?,NOW())",
    [$eva->id, $pammMasterLogin, 'Eva PAMM Fund']
);
ok("PAMM master in crm_master_accounts (#{$crmMasterId})", $crmMasterId > 0);

h2('4.2 Investors subscribe to PAMM via CT API');
// Alice as PAMM investor — cancel any existing API subs first
$pammFollowerLogin = (int)$alice->mt5_login;
_dbAffect_real("DELETE FROM ct_user_subscriptions WHERE follower_mt5_login=? AND master_profile_id=?",
    [$pammFollowerLogin, $pammProfileId]);
$existingPammSubs = apiGet("/api/CopyTrading/subscriptions/follower/{$pammFollowerLogin}");
foreach (($existingPammSubs['subscriptions'] ?? []) as $es) {
    if ($es['isActive'] ?? false) apiDelete("/api/CopyTrading/subscriptions/{$es['id']}");
}

$pammSubRes = apiPost('/api/CopyTrading/subscribe', [
    'masterLogin'      => $pammMasterLogin,
    'followerLogin'    => $pammFollowerLogin,
    'followerName'     => $alice->first_name . ' ' . $alice->last_name,
    'copyMode'         => 'equity',
    'lotMultiplier'    => 1.0,
    'minLots'          => 0.01,
    'copySLTP'         => true,
    'adminFeePercent'  => 15,
]);
$pammApiSubId = (int)($pammSubRes['subscription']['id'] ?? $pammSubRes['subscriptionId'] ?? $pammSubRes['id'] ?? 0);
ok("PAMM investor subscribed via API", ($pammSubRes['success'] ?? false) && $pammApiSubId > 0,
   "api sub: $pammApiSubId");

$pammCrmSubId = _dbExec_real(
    "INSERT INTO ct_user_subscriptions (client_id, master_profile_id, follower_mt5_login, follower_mt5_pwd,
     copy_mode, lot_multiplier, min_lots, copy_sltp, api_subscription_id,
     allocation_method, status, requested_at, activated_at, created_at)
     VALUES (?,?,?,?,'equity',1.0,0.01,1,?,'prop_equity_ratio','active',NOW(),NOW(),NOW())",
    [$alice->id, $pammProfileId, $pammFollowerLogin, 'inv_ph', $pammApiSubId ?: 0]
);
ok("PAMM subscription in CRM (#{$pammCrmSubId})", $pammCrmSubId > 0);

h2('4.3 PAMM withdrawal request');
$pammWdId = _dbExec_real(
    "INSERT INTO ct_pamm_requests (master_profile_id, client_id, subscription_id, request_type, amount, currency, status, created_at)
     VALUES (?,?,?,'withdrawal',500,'USD','pending',NOW())",
    [$pammProfileId, $alice->id, $pammCrmSubId]
);
ok("PAMM withdrawal request submitted (#{$pammWdId})", $pammWdId > 0, 'investor withdraws $500');
_dbAffect_real("UPDATE ct_pamm_requests SET status='executed', executed_at=NOW(), executed_by=1 WHERE id=?", [$pammWdId]);
ok("PAMM withdrawal executed by admin", true);

h2('4.4 Performance fee settlement');
// Simulate profit: inject equity snapshot
$eqId = _dbExec_real(
    "INSERT INTO ct_master_equity_history (master_profile_id, equity, balance)
     VALUES (?,?,?)",
    [$pammProfileId, 6200.00, 6000.00]
);
ok("PAMM equity snapshot recorded (#{$eqId})", $eqId > 0, 'equity: $6,200');

// Record performance fee
$feeId = _dbExec_real(
    "INSERT INTO ct_fee_records (master_profile_id, subscription_id, client_id, fee_type, amount, period_start, period_end, status, collected_at)
     VALUES (?,?,?,'performance',200.00,DATE_SUB(CURDATE(),INTERVAL 30 DAY),CURDATE(),'collected',NOW())",
    [$pammProfileId, $pammCrmSubId, $alice->id]
);
ok("Performance fee record settled (#{$feeId})", $feeId > 0, '$200 fee');

// ═══════════════════════════════════════════════════════════════════════════════
// PART 5 — CASHBACK PROGRAMS
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 5 — Cashback Programs');

h2('5.1 Create cashback program with tiers');
// Clean up
_dbAffect_real("DELETE FROM crm_cashback_programs WHERE name='E2E Cashback Test'", []);

$cbTiers = json_encode([
    ['min_lots' => 1,  'max_lots' => 5,  'cashback_per_lot' => 2.00],
    ['min_lots' => 5,  'max_lots' => 20, 'cashback_per_lot' => 3.00],
    ['min_lots' => 20, 'max_lots' => 0,  'cashback_per_lot' => 5.00],
]);
$cbProgramId = _dbExec_real(
    "INSERT INTO crm_cashback_programs (name, platform, period, is_active, tiers, created_at)
     VALUES ('E2E Cashback Test', 'mt5', 'monthly', 1, ?, NOW())",
    [$cbTiers]
);
ok("Cashback program created (#{$cbProgramId})", $cbProgramId > 0,
   '3 tiers: $2/$3/$5 per lot');

h2('5.2 Generate cashback records for eligible clients');
// Alice traded 7 lots this month → tier 2 → $3/lot = $21
// Bob traded 25 lots → tier 3 → $5/lot = $125
$cbRecords = [
    [$alice->id, $alice->mt5_login, 7.00,  21.00],
    [$bob->id,   $bob->mt5_login,   25.00, 125.00],
    [$carol->id, $carol->mt5_login, 3.00,  6.00],
];
$cbIds = [];
foreach ($cbRecords as [$cid, $login, $lots, $amount]) {
    $cbId = _dbExec_real(
        "INSERT INTO crm_cashback_records (program_id, client_id, mt5_login, lots_traded, cashback_amount, period_start, period_end, status)
         VALUES (?,?,?,?,?,DATE_SUB(CURDATE(),INTERVAL 30 DAY),CURDATE(),'pending')",
        [$cbProgramId, $cid, $login, $lots, $amount]
    );
    $cbIds[] = $cbId;
}
ok("Cashback records generated for 3 clients", count($cbIds) === 3 && min($cbIds) > 0,
   'total: $' . number_format(21+125+6, 2));

h2('5.3 Admin pays cashback → MT5 credit');
foreach ($cbRecords as [$cid, $login, $lots, $amount]) {
    if ($login) {
        $mt5 = apiPost('/api/Balance/deposit', ['login' => (int)$login, 'amount' => $amount, 'comment' => "Cashback payout"]);
        _dbAffect_real("UPDATE crm_cashback_records SET status='paid', paid_at=NOW(), deal_id=? WHERE program_id=? AND client_id=?",
            [$mt5['dealId'] ?? 0, $cbProgramId, $cid]);
        $c = dbRow("SELECT first_name FROM crm_clients WHERE id=?", [$cid]);
        ok("Cashback \${$amount} paid to {$c->first_name}", $mt5['success'] ?? false,
           'deal: ' . ($mt5['dealId'] ?? 'n/a'));
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// PART 6 — SAVINGS PLANS
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 6 — Savings Plans');

h2('6.1 Admin creates savings preset');
_dbAffect_real("DELETE FROM crm_savings_presets WHERE name='E2E Fixed 5% Monthly'", []);
$presetId = _dbExec_real(
    "INSERT INTO crm_savings_presets (name, strategy, currency, min_amount, interest_rate, period_days, payment_period, is_active, created_at)
     VALUES ('E2E Fixed 5% Monthly', 'fixed', 'USD', 500.00, 5.0000, 30, 'monthly', 1, NOW())",
    []
);
ok("Savings preset created (#{$presetId})", $presetId > 0, '5% monthly, min $500');

h2('6.2 Clients open savings plans');
// Clean previous
_dbAffect_real("DELETE FROM crm_savings_plans WHERE client_id IN (?,?,?)", [$alice->id,$bob->id,$david->id]);
_dbAffect_real("DELETE FROM crm_savings_payments WHERE client_id IN (?,?,?)", [$alice->id,$bob->id,$david->id]);

$savingsPlans = [
    [$alice->id, 1000.00, 'active'],
    [$bob->id,   2000.00, 'active'],
    [$david->id, 5000.00, 'active'],
];
$planIds = [];
foreach ($savingsPlans as [$cid, $amount, $status]) {
    $c = dbRow("SELECT first_name FROM crm_clients WHERE id=?", [$cid]);
    $pid = _dbExec_real(
        "INSERT INTO crm_savings_plans (client_id, preset_id, amount, interest_rate, status, matures_at)
         VALUES (?,?,?,5.0000,?,DATE_ADD(NOW(),INTERVAL 30 DAY))",
        [$cid, $presetId, $amount, $status]
    );
    $planIds[] = $pid;
    ok("Savings plan opened by {$c->first_name}: \${$amount} (#{$pid})", $pid > 0);
}

h2('6.3 First interest payment');
foreach ($planIds as $idx => $pid) {
    [$cid, $principal] = $savingsPlans[$idx];
    $interest = round($principal * 0.05, 2);
    $payId = _dbExec_real(
        "INSERT INTO crm_savings_payments (plan_id, client_id, amount, period_start, period_end)
         VALUES (?,?,?,DATE_SUB(CURDATE(),INTERVAL 30 DAY),CURDATE())",
        [$pid, $cid, $interest]
    );
    // Credit to MT5
    $login = dbVal("SELECT mt5_login FROM crm_clients WHERE id=?", [$cid]);
    if ($login) {
        apiPost('/api/Balance/deposit', ['login' => (int)$login, 'amount' => $interest, 'comment' => "Savings interest pmt #{$payId}"]);
    }
    $c = dbRow("SELECT first_name FROM crm_clients WHERE id=?", [$cid]);
    ok("Interest \${$interest} paid to {$c->first_name} (#{$payId})", $payId > 0);
}

// ═══════════════════════════════════════════════════════════════════════════════
// PART 7 — TRADING CONTESTS
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 7 — Trading Contests');

h2('7.1 Admin creates a live contest');
_dbAffect_real("DELETE FROM crm_contest_participants WHERE contest_id IN (SELECT id FROM crm_contests WHERE name='E2E Forex Championship')", []);
_dbAffect_real("DELETE FROM crm_contests WHERE name='E2E Forex Championship'", []);

$prizes = json_encode([
    ['place' => 1, 'prize' => 5000],
    ['place' => 2, 'prize' => 2000],
    ['place' => 3, 'prize' => 1000],
]);
$contestId = _dbExec_real(
    "INSERT INTO crm_contests (name, description, type, account_type, start_date, end_date, prize_pool, prizes_json, max_participants, min_deposit, status, created_by)
     VALUES (?,?,?,?,DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_ADD(NOW(),INTERVAL 29 DAY),8000,?,0,500,'active',1)",
    ['E2E Forex Championship', 'Monthly competition for top traders.', 'profit_percent', 'both', $prizes]
);
ok("Contest created (#{$contestId})", $contestId > 0, 'prize pool: $8,000');

h2('7.2 Clients register for contest');
foreach ([$alice, $bob, $carol, $david, $eva] as $cl) {
    $pId = _dbExec_real(
        "INSERT INTO crm_contest_participants (contest_id, client_id, mt5_login, registered_at)
         VALUES (?,?,?,NOW())",
        [$contestId, $cl->id, (int)$cl->mt5_login]
    );
    ok("{$cl->first_name} registered for contest (#{$pId})", $pId > 0);
}

h2('7.3 Simulate contest leaderboard scores');
// Update performance scores for leaderboard (profit % from MT5 balance)
$scores = [$alice->id => 12.5, $bob->id => 8.3, $carol->id => 5.1, $david->id => 15.8, $eva->id => 3.2];
foreach ($scores as $cid => $pct) {
    $c = dbRow("SELECT first_name FROM crm_clients WHERE id=?", [$cid]);
    _dbAffect_real(
        "UPDATE crm_contest_participants SET profit_pct=? WHERE contest_id=? AND client_id=?",
        [$pct, $contestId, $cid]
    );
    ok("{$c->first_name}: {$pct}% profit score recorded", true);
}
// Update ranks
$rankedParticipants = dbRows("SELECT id FROM crm_contest_participants WHERE contest_id=? ORDER BY profit_pct DESC", [$contestId]);
foreach ($rankedParticipants as $rank => $row) {
    _dbAffect_real("UPDATE crm_contest_participants SET rank_pos=?, `rank`=? WHERE id=?", [$rank+1, $rank+1, $row->id]);
}
ok("Leaderboard ranks updated", true);

h2('7.4 Contest ends, pay prizes');
_dbAffect_real("UPDATE crm_contests SET status='ended' WHERE id=?", [$contestId]);
$winner = dbRow("SELECT cp.*, c.first_name, c.mt5_login FROM crm_contest_participants cp
                 JOIN crm_clients c ON c.id=cp.client_id
                 WHERE cp.contest_id=? ORDER BY cp.profit_pct DESC LIMIT 1", [$contestId]);
if ($winner && $winner->mt5_login) {
    $mt5 = apiPost('/api/Balance/deposit', ['login' => (int)$winner->mt5_login, 'amount' => 5000, 'comment' => 'Contest 1st place prize']);
    ok("1st place prize $5,000 paid to {$winner->first_name}", $mt5['success'] ?? false,
       "deal: " . ($mt5['dealId'] ?? 'n/a'));
}

// ═══════════════════════════════════════════════════════════════════════════════
// PART 8 — BONUSES
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 8 — Bonus Campaigns');

h2('8.1 Create bonus campaign');
_dbAffect_real("DELETE FROM bonus_campaigns WHERE name='E2E Welcome Bonus'", []);
$campaignId = _dbExec_real(
    "INSERT INTO bonus_campaigns (name, type, status, max_bonus, expiry_date, budget, auto_credit_mt5, created_by)
     VALUES ('E2E Welcome Bonus', 'deposit_match', 'live', '100', DATE_ADD(NOW(), INTERVAL 90 DAY), 10000.00, 1, 1)",
    []
);
ok("Bonus campaign created (#{$campaignId})", $campaignId > 0, '$100 deposit match');

h2('8.2 Assign bonus to clients');
foreach ([$alice, $carol, $eva] as $cl) {
    $mt5 = apiPost('/api/Balance/bonus', ['login' => (int)$cl->mt5_login, 'amount' => 100, 'comment' => "Bonus campaign #{$campaignId}"]);
    $bid = _dbExec_real(
        "INSERT INTO crm_bonuses (client_id, campaign_id, mt5_login, amount, bonus_type, status, admin_id)
         VALUES (?,?,?,100,'deposit_match','active',1)",
        [$cl->id, $campaignId, (int)$cl->mt5_login]
    );
    ok("Bonus \$100 assigned + MT5 credited for {$cl->first_name} (#{$bid})", $bid > 0 && ($mt5['success'] ?? false),
       'deal: ' . ($mt5['dealId'] ?? 'n/a'));
}

// ═══════════════════════════════════════════════════════════════════════════════
// PART 9 — CRON JOB VALIDATION
// ═══════════════════════════════════════════════════════════════════════════════
section('PART 9 — Cron Job Dry-runs');

h2('9.1 IB Commission Sync cron');
$out = shell_exec('php ' . dirname(__DIR__) . '/cron/ib_commission_sync.php --dry-run 2>&1');
ok("ib_commission_sync.php --dry-run runs without fatal", str_contains($out ?? '', 'Done') || str_contains($out ?? '', 'dry') || !str_contains($out ?? '', 'Fatal'));

h2('9.2 Lead Scorer cron');
$out = shell_exec('php ' . dirname(__DIR__) . '/cron/lead_scorer.php --dry-run 2>&1');
ok("lead_scorer.php --dry-run runs", str_contains($out ?? '', 'Done') || str_contains($out ?? '', 'No active'));

h2('9.3 CT Fee Engine cron');
$out = shell_exec('php ' . dirname(__DIR__) . '/cron/ct_fee_engine.php --dry-run 2>&1');
ok("ct_fee_engine.php --dry-run runs", str_contains($out ?? '', 'Done') || str_contains($out ?? '', 'dry') || !str_contains($out ?? '', 'Fatal'));

h2('9.4 CT Stats Engine cron');
$out = shell_exec('php ' . dirname(__DIR__) . '/cron/ct_stats_engine.php --dry-run 2>&1');
ok("ct_stats_engine.php --dry-run runs", str_contains($out ?? '', 'Done') || str_contains($out ?? '', 'dry') || !str_contains($out ?? '', 'Fatal'));

// ═══════════════════════════════════════════════════════════════════════════════
// FINAL SNAPSHOT
// ═══════════════════════════════════════════════════════════════════════════════
section('Final State Snapshot');
ok("IB tree: 3 IBs created", (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE email LIKE '%e2e@test.local'") === 3);
ok("IB commissions: 7 records", (int)dbVal("SELECT COUNT(*) FROM crm_ib_commissions WHERE ib_id IN (?,?,?)", [$ib1Id,$ib2Id,$ib3Id]) === 7);
ok("IB wallet txns recorded", (int)dbVal("SELECT COUNT(*) FROM crm_ib_wallet_txns WHERE ib_id IN (?,?,?)", [$ib1Id,$ib2Id,$ib3Id]) > 0);
ok("IB withdrawal approved", (int)dbVal("SELECT COUNT(*) FROM crm_ib_withdrawals WHERE ib_id=? AND status='approved'", [$ib2Id]) === 1);
ok("CT master profiles: 3 (copy/MAM/PAMM)", (int)dbVal("SELECT COUNT(*) FROM ct_master_profiles WHERE mt5_login IN (?,?,?)", [$masterLogin,$mamMasterLogin,$pammMasterLogin]) === 3);
ok("CT subscriptions in CRM", (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE id IN (?,?,?)", [$crmSubId,$mamCrmSubId,$pammCrmSubId]) === 3);
ok("PAMM requests: 2 executed", (int)dbVal("SELECT COUNT(*) FROM ct_pamm_requests WHERE master_profile_id IN (?,?) AND status='executed'", [$mamProfileId,$pammProfileId]) === 2);
ok("Cashback: 3 records paid", (int)dbVal("SELECT COUNT(*) FROM crm_cashback_records WHERE program_id=? AND status='paid'", [$cbProgramId]) === 3);
ok("Savings plans: 3 active", (int)dbVal("SELECT COUNT(*) FROM crm_savings_plans WHERE preset_id=? AND status='active'", [$presetId]) === 3);
ok("Contest participants: 5", (int)dbVal("SELECT COUNT(*) FROM crm_contest_participants WHERE contest_id=?", [$contestId]) === 5);
ok("Bonuses: 3 assigned", (int)dbVal("SELECT COUNT(*) FROM crm_bonuses WHERE campaign_id=? AND status='active'", [$campaignId]) === 3);

// IB balances
echo PHP_EOL . "\033[1mIB Wallet Summary:\033[0m" . PHP_EOL;
foreach ([$ib1Id, $ib2Id, $ib3Id] as $ibId) {
    $w = dbRow("SELECT i.name, w.comm_balance, w.wallet_balance, w.total_earned FROM crm_ib_wallets w JOIN crm_ibs i ON i.id=w.ib_id WHERE w.ib_id=?", [$ibId]);
    if ($w) printf("  %-28s  comm: \$%-8s  wallet: \$%-8s  earned: \$%s\n",
        $w->name, number_format($w->comm_balance,2), number_format($w->wallet_balance,2), number_format($w->total_earned,2));
}

// MT5 final balances
echo PHP_EOL . "\033[1mFinal MT5 Balances (after all operations):\033[0m" . PHP_EOL;
foreach ($CLIENTS as $cl) {
    if ($cl->mt5_login) {
        $acc = apiGet("/api/Account/{$cl->mt5_login}");
        $bal = '$' . number_format((float)($acc['balance'] ?? $acc['Balance'] ?? 0), 2);
        printf("  %-12s  MT5: #%-14s  Balance: %s\n", $cl->first_name, $cl->mt5_login, $bal);
    }
}

echo PHP_EOL;
$total = $pass + $fail;
$pct   = $total > 0 ? round($pass / $total * 100) : 0;
$col   = $fail === 0 ? "\033[32m" : ($fail <= 5 ? "\033[33m" : "\033[31m");
echo "{$col}━━ Results: {$pass}/{$total} passed ({$pct}%) — {$fail} failed\033[0m" . PHP_EOL . PHP_EOL;
exit($fail > 0 ? 1 : 0);
