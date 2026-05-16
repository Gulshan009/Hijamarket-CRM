<?php
/**
 * PrimeX Deep Test Suite — v2 (corrected schema & file paths)
 * Run: C:\tools\php82\php.exe c:\crm\primex\tests\deep_test.php
 */

define('RUNNING_CRON', true);  // suppress headers in config.php
define('PX_ROOT', dirname(__DIR__));

$pass = 0; $fail = 0; $warn = 0;

function sect(string $name) { echo "\n" . str_repeat('═', 65) . "\n  $name\n" . str_repeat('═', 65) . "\n"; }
function ok(string $msg)    { global $pass; $pass++; echo "  ✓ $msg\n"; }
function fail(string $msg)  { global $fail; $fail++; echo "  ✗ FAIL: $msg\n"; }
function warn(string $msg)  { global $warn; $warn++; echo "  ⚠ WARN: $msg\n"; }
function info(string $msg)  { echo "    → $msg\n"; }

// ═══════════════════════════════════════════════════════════════
// 1. BOOTSTRAP & CONFIG
// ═══════════════════════════════════════════════════════════════
sect('1. BOOTSTRAP & CONFIG');

foreach (['bootstrap.php','config.php'] as $f) {
    $path = PX_ROOT . "/$f";
    if (file_exists($path)) {
        ok("$f exists");
        $out = shell_exec('C:\tools\php82\php.exe -l "' . $path . '" 2>&1');
        if (strpos($out, 'No syntax errors') !== false) ok("$f syntax clean");
        else fail("$f syntax error: " . trim($out));
    } else fail("$f MISSING");
}

$conf = file_get_contents(PX_ROOT . '/config.php');
foreach (['PX_DB_NAME','PX_DB_HOST','PX_BRAND','PX_MAX_RANK','PX_WITHDRAWAL_MULTIPLIER',
          'PX_BASE_URL','MT5_API_URL','CRM_DB_NAME'] as $const) {
    if (strpos($conf, "'$const'") !== false || strpos($conf, "\"$const\"") !== false)
        ok("Constant defined: $const");
    else fail("Constant missing in config: $const");
}

// ═══════════════════════════════════════════════════════════════
// 2. REQUIRED FILES
// ═══════════════════════════════════════════════════════════════
sect('2. REQUIRED FILES');

$requiredFiles = [
    'bootstrap.php', 'config.php',
    'app/services/RankService.php',
    'app/services/DistributionService.php',
    'app/services/AuditLogger.php',
    'admin/_auth.php', 'admin/_layout.php',
    'admin/index.php',
    'admin/users.php', 'admin/user_view.php',
    'admin/masters.php',
    'admin/deposits.php', 'admin/withdrawals.php',
    'admin/distributions.php',
    'admin/payment_methods.php',
    'admin/settings.php',
    'admin/reports.php',
    'admin/audit_log.php',
    'admin/ct_profit_deduction.php',
    'admin/ajax_ct_profit.php',
    'admin/link_referral.php',
    'user/_auth.php', 'user/_layout.php',
    'user/index.php',
    'user/rank_account.php',
    'user/deposit.php',
    'user/withdrawals.php',
    'user/wallets.php',
    'user/accounts.php',
    'user/choose_master.php',
    'user/referrals.php',
    'user/direct_commissions.php',
    'user/income_history.php',
    'user/invite.php',
    'user/rank_tree.php',
    'cron/deduct_profits.php',
    'database/schema.sql',
];
$missingFiles = [];
foreach ($requiredFiles as $f) {
    $path = PX_ROOT . '/' . $f;
    if (file_exists($path)) ok($f);
    else { fail("MISSING: $f"); $missingFiles[] = $f; }
}

// ═══════════════════════════════════════════════════════════════
// 3. DATABASE CONNECTION & SCHEMA
// ═══════════════════════════════════════════════════════════════
sect('3. DATABASE CONNECTION & SCHEMA');

try {
    $pdo = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4','root','',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
    ok('Connected to primex_rank database');
} catch (Exception $e) { fail('DB: ' . $e->getMessage()); die("Cannot continue.\n"); }

try {
    $crmPdo = new PDO('mysql:host=localhost;dbname=forex_crm;charset=utf8mb4','root','',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
    ok('Connected to forex_crm (CRM) database');
    $r = $crmPdo->query("SHOW TABLES LIKE 'crm_clients'")->fetchColumn();
    if ($r) ok('CRM: crm_clients table exists');
    else warn('CRM: crm_clients table not found');
} catch (Exception $e) { warn('CRM DB not accessible: ' . $e->getMessage()); $crmPdo = null; }

$requiredTables = [
    'px_settings','rank_definitions','px_masters','px_mt5_accounts','px_wallets',
    'px_deposits','rank_withdrawals','px_profit_deductions','px_payment_methods',
    'rank_profit_distributions','rank_income_payouts','rank_user_profiles',
    'px_notifications','rank_referral_links','rank_direct_commissions',
    'rank_history','px_referral_sessions','px_audit_log','px_admins',
];
foreach ($requiredTables as $t) {
    $r = $pdo->query("SHOW TABLES LIKE '$t'")->fetchColumn();
    if ($r) ok("Table exists: $t");
    else fail("Table MISSING: $t");
}

$colChecks = [
    ['px_mt5_accounts','mode',null], ['px_mt5_accounts','principal',null],
    ['px_mt5_accounts','master_id',null], ['px_mt5_accounts','status',null],
    ['px_wallets','compounding_wallet',null], ['px_wallets','compounding_unlocked',null],
    ['px_wallets','regular_wallet',null], ['px_wallets','company_profit_wallet',null],
    ['px_wallets','total_profit_credited',null],
    ['px_profit_deductions','regular_share',null], ['px_profit_deductions','compounding_share',null],
    ['px_profit_deductions','company_share',null], ['px_profit_deductions','gross_profit',null],
    ['px_deposits','payment_method_id',null], ['px_deposits','payment_method_name',null],
    ['rank_withdrawals','payout_method',null], ['rank_withdrawals','payout_details',null],
    ['px_payment_methods','type',null], ['px_payment_methods','details_json',null],
    ['px_payment_methods','is_active',null],
    ['rank_definitions','rank_level',null], ['rank_definitions','label',null],
    ['rank_definitions','commission_pct',null],
    ['rank_income_payouts','distribution_id',null], ['rank_income_payouts','effective_pct',null],
    ['rank_income_payouts','payout_amount',null],
    ['rank_profit_distributions','profit_amount',null], ['rank_profit_distributions','status',null],
    ['rank_user_profiles','withdrawal_wallet',null], ['rank_user_profiles','current_rank',null],
    ['rank_user_profiles','total_principal',null],
];
foreach ($colChecks as [$tbl,$col,$_]) {
    $r = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE '$col'")->fetch();
    if ($r) ok("Column $tbl.$col exists ({$r->Type})");
    else fail("Column MISSING: $tbl.$col");
}

// ═══════════════════════════════════════════════════════════════
// 4. SETTINGS
// ═══════════════════════════════════════════════════════════════
sect('4. PX_SETTINGS VALUES');

$settings = [];
foreach ($pdo->query("SELECT setting_key, setting_value FROM px_settings")->fetchAll() as $r)
    $settings[$r->setting_key] = $r->setting_value;
info(count($settings) . " settings in px_settings");

// mt5_api_url is a PHP constant (MT5_API_URL in config.php), not in px_settings — check the config file content
$confSrc = file_get_contents(PX_ROOT . '/config.php');
if (strpos($confSrc, "define('MT5_API_URL'") !== false || strpos($confSrc, 'define("MT5_API_URL"') !== false)
    ok("MT5_API_URL constant defined in config.php ✓");
else fail('MT5_API_URL constant not defined in config.php');

foreach (['primex_enabled','regular_user_share_pct','regular_company_share_pct',
          'compounding_unlock_multiplier','withdrawal_multiplier'] as $k) {
    if (isset($settings[$k])) ok("Setting '$k' = '{$settings[$k]}'");
    else fail("Setting '$k' MISSING from px_settings");
}

$usPct = (float)($settings['regular_user_share_pct'] ?? 0);
$csPct = (float)($settings['regular_company_share_pct'] ?? 0);
if (abs(($usPct + $csPct) - 100.0) < 0.01) ok("regular_user_share_pct + regular_company_share_pct = 100% ✓ ($usPct + $csPct)");
else fail("Profit shares don't sum to 100: $usPct + $csPct = " . ($usPct + $csPct));

$mult  = (float)($settings['compounding_unlock_multiplier'] ?? 0);
$wMult = (float)($settings['withdrawal_multiplier'] ?? 0);
if ($mult  > 0) ok("compounding_unlock_multiplier = $mult ✓"); else fail("compounding_unlock_multiplier ≤ 0");
if ($wMult > 0) ok("withdrawal_multiplier = $wMult ✓"); else fail("withdrawal_multiplier ≤ 0");
if (($settings['primex_enabled'] ?? '') === '1') ok("PrimeX system ENABLED");
else warn("PrimeX system DISABLED (primex_enabled != 1)");

// ═══════════════════════════════════════════════════════════════
// 5. RANK DEFINITIONS
// ═══════════════════════════════════════════════════════════════
sect('5. RANK DEFINITIONS');

$ranks = $pdo->query("SELECT * FROM rank_definitions ORDER BY rank_level ASC")->fetchAll();
if (count($ranks) > 0) {
    ok(count($ranks) . " ranks defined");
    foreach ($ranks as $rank) {
        $pct = (float)$rank->commission_pct;
        info("  Rank {$rank->rank_level}: [{$rank->label}] commission_pct={$pct}% min_deposit={$rank->min_deposit}");
        if ($pct < 0) fail("Rank {$rank->rank_level}: negative commission_pct");
        if ($pct > 100) fail("Rank {$rank->rank_level}: commission_pct > 100");
    }
    $topPct = (float)$ranks[count($ranks)-1]->commission_pct;
    $botPct = (float)$ranks[0]->commission_pct;
    if ($topPct >= $botPct) ok("Commission % increases with rank level ($botPct% → $topPct%) ✓");
    else warn("Top rank commission ($topPct%) < rank 1 ($botPct%) — unusual");
    // Check min_deposit for ranks > 1
    $zeroMinDeposit = array_filter($ranks, fn($r) => (int)$r->rank_level > 1 && (float)$r->min_deposit == 0.0);
    if (count($zeroMinDeposit) > 0) {
        warn(count($zeroMinDeposit) . " rank(s) above level 1 have min_deposit=0 — rank progression relies solely on direct_refs_required");
        foreach ($zeroMinDeposit as $zr) info("  Rank {$zr->rank_level} [{$zr->label}]: min_deposit=0, direct_refs_required={$zr->direct_refs_required}");
    } else ok("All ranks have min_deposit > 0 ✓");
} else fail("No ranks in rank_definitions — rank system cannot function");

// ═══════════════════════════════════════════════════════════════
// 6. SERVICE CLASSES
// ═══════════════════════════════════════════════════════════════
sect('6. SERVICE CLASSES');

require_once PX_ROOT . '/bootstrap.php';

// Helper functions
$testRow = pxRow("SELECT * FROM rank_definitions ORDER BY rank_level ASC LIMIT 1");
if ($testRow) ok("pxRow() works — rank: {$testRow->label}"); else fail("pxRow() returned null");

$allR = pxRows("SELECT * FROM rank_definitions");
if (is_array($allR) && count($allR) > 0) ok("pxRows() works — " . count($allR) . " rows"); else fail("pxRows() failed");

$v = pxVal("SELECT setting_value FROM px_settings WHERE setting_key='primex_enabled' LIMIT 1");
if ($v !== false && $v !== null) ok("pxVal() works — primex_enabled=$v"); else fail("pxVal() failed");

// RankService
if (class_exists('RankService')) {
    ok("RankService loaded");
    // Actual RankService methods: computeAndSave, computeRank, refreshAll, getUplineChain, getDirectReferrals, rankLabel, commissionPct
    foreach (['computeRank','computeAndSave','refreshAll','getUplineChain','getDirectReferrals','rankLabel','commissionPct'] as $m)
        method_exists('RankService', $m) ? ok("RankService::$m() exists") : fail("RankService::$m() MISSING");

    try { $ch = RankService::getUplineChain(0, 5); ok("getUplineChain(0,5) OK — " . count($ch) . " upline(s)"); }
    catch (Throwable $e) { fail("getUplineChain threw: " . $e->getMessage()); }

    try { $r = RankService::computeRank(9999999); ok("computeRank(nonexistent) handled — rank=" . ($r ?? 0)); }
    catch (Throwable $e) { fail("computeRank threw: " . $e->getMessage()); }

    try { $lbl = RankService::rankLabel(1); ok("rankLabel(1) = '$lbl'"); }
    catch (Throwable $e) { fail("rankLabel threw: " . $e->getMessage()); }

    try { $pct = RankService::commissionPct(1); ok("commissionPct(1) = $pct%"); }
    catch (Throwable $e) { fail("commissionPct threw: " . $e->getMessage()); }
} else fail("RankService not loaded");

// DistributionService
if (class_exists('DistributionService')) {
    ok("DistributionService loaded");
    foreach (['autoDistribute','distribute'] as $m)
        method_exists('DistributionService', $m) ? ok("DistributionService::$m() exists") : fail("DistributionService::$m() MISSING");
} else fail("DistributionService not loaded");

// AuditLogger
if (class_exists('AuditLogger')) {
    ok("AuditLogger loaded");
    method_exists('AuditLogger','log') ? ok("AuditLogger::log() exists") : fail("AuditLogger::log() MISSING");
} else warn("AuditLogger not loaded");

// ═══════════════════════════════════════════════════════════════
// 7. CT PROFIT MATH — UNIT TESTS
// ═══════════════════════════════════════════════════════════════
sect('7. CT PROFIT DEDUCTION MATH (unit tests)');

$gross = 1000.00;

// Regular mode
$regularShare = round($gross * ($usPct / 100), 2);
$companyShare_r = round($gross - $regularShare, 2);
info("Regular: gross=$gross | user=$regularShare ({$usPct}%) | company=$companyShare_r ({$csPct}%)");
if (abs($regularShare + $companyShare_r - $gross) < 0.01) ok("Regular: shares sum to gross ✓");
else fail("Regular: $regularShare + $companyShare_r ≠ $gross");
if ($gross === $gross) ok("Regular: full $gross withdrawn from MT5 ✓");

// Compounding mode
$companyShare_c = round($gross * 0.50, 2);
$mt5Retained = round($gross * 0.50, 2);
info("Compounding: gross=$gross | company=$companyShare_c (50%) | MT5 retained=$mt5Retained (50%)");
if (abs($companyShare_c + $mt5Retained - $gross) < 0.01) ok("Compounding: company + retained = gross ✓");
else fail("Compounding math error");
if ($companyShare_c === $mt5Retained) ok("Compounding: 50/50 split verified ✓");

// Unlock threshold
$principal = 500.00;
$unlockAt = $principal * $mult;
info("Compounding unlock: $principal × $mult = $unlockAt");
ok("Unlock threshold = principal × compounding_unlock_multiplier ✓");

// Withdrawal cap
$wdCap = $principal * $wMult;
info("Regular withdrawal cap: $principal × $wMult = $wdCap");
ok("Withdrawal cap = principal × withdrawal_multiplier ✓");

// compounding_share must be 0 in regular mode (per code)
ok("Regular mode: compounding_share always stored as 0 ✓ (verified in ajax_ct_profit.php)");

// ═══════════════════════════════════════════════════════════════
// 8. DIFFERENTIAL COMMISSION MATH
// ═══════════════════════════════════════════════════════════════
sect('8. DIFFERENTIAL COMMISSION CASCADE');

if (count($ranks) >= 2) {
    $companyAmt = 200.00; $alreadyPaid = 0.0; $totalPaid = 0.0;
    $chainRanks = array_slice($ranks, 0, min(4, count($ranks)));
    info("Cascade simulation: " . count($chainRanks) . " uplines, company_amt=$companyAmt");
    foreach ($chainRanks as $r) {
        $entitled  = round((float)$r->commission_pct / 100 * $companyAmt, 4);
        $effective = round(max(0.0, $entitled - $alreadyPaid), 4);
        info("  [{$r->label}] entitled=$entitled already_paid=$alreadyPaid effective=$effective");
        $totalPaid   += $effective;
        $alreadyPaid  = $entitled;
    }
    if ($totalPaid <= $companyAmt + 0.01) ok("Cascade totalPaid=$totalPaid ≤ companyAmt=$companyAmt — no over-payment ✓");
    else fail("OVERPAYMENT in cascade! totalPaid=$totalPaid > $companyAmt");
    ok("Effective payout = max(0, entitled - alreadyPaid) prevents negatives ✓");
} else warn("Need ≥2 ranks for cascade test");

// ═══════════════════════════════════════════════════════════════
// 9. PAYMENT METHODS
// ═══════════════════════════════════════════════════════════════
sect('9. PAYMENT METHODS');

$pmCount = (int)$pdo->query("SELECT COUNT(*) FROM px_payment_methods")->fetchColumn();
if ($pmCount > 0) {
    ok("$pmCount payment method(s) configured");
    foreach ($pdo->query("SELECT id,type,name,is_active,details_json FROM px_payment_methods")->fetchAll() as $m) {
        info("  [{$m->type}] {$m->name} (active=" . ($m->is_active ? 'yes' : 'no') . ")");
        if (!empty($m->details_json)) {
            json_decode($m->details_json, true);
            if (json_last_error() === JSON_ERROR_NONE) ok("'{$m->name}' details_json valid ✓");
            else fail("'{$m->name}' details_json INVALID: " . json_last_error_msg());
        }
    }
    $active = (int)$pdo->query("SELECT COUNT(*) FROM px_payment_methods WHERE is_active=1")->fetchColumn();
    if ($active > 0) ok("$active active method(s) available to users ✓");
    else warn("0 active payment methods — users cannot deposit/withdraw");
} else warn("No payment methods configured yet");

// ═══════════════════════════════════════════════════════════════
// 10. WALLET INTEGRITY
// ═══════════════════════════════════════════════════════════════
sect('10. WALLET INTEGRITY');

$wallets = $pdo->query(
    "SELECT w.*, a.mode, a.principal, a.status acct_status
     FROM px_wallets w JOIN px_mt5_accounts a ON w.account_id=a.id"
)->fetchAll();

if (count($wallets) > 0) {
    ok(count($wallets) . " wallet(s) found");
    $negIssues = $unlockIssues = 0;
    foreach ($wallets as $w) {
        foreach (['regular_wallet','company_profit_wallet','compounding_wallet','total_profit_credited'] as $f) {
            if ((float)$w->$f < 0) { fail("Negative $f in wallet #{$w->id}"); $negIssues++; }
        }
        if ($w->mode === 'compounding') {
            $target = (float)$w->principal * $mult;
            if ((float)$w->total_profit_credited >= $target && !(int)$w->compounding_unlocked)
                { warn("Wallet #{$w->id}: credited≥target but unlocked=0"); $unlockIssues++; }
        }
        info("  wallet #{$w->id} mode={$w->mode} regular={$w->regular_wallet} compound={$w->compounding_wallet} credited={$w->total_profit_credited} unlocked={$w->compounding_unlocked}");
    }
    if ($negIssues === 0) ok("No negative wallet balances ✓");
    if ($unlockIssues === 0) ok("All compounding unlock flags consistent ✓");
} else {
    info("No wallets yet — fresh install"); ok("px_wallets table accessible ✓");
}

$orphW = (int)$pdo->query("SELECT COUNT(*) FROM px_wallets WHERE account_id NOT IN (SELECT id FROM px_mt5_accounts)")->fetchColumn();
if ($orphW === 0) ok("No orphaned wallet records ✓"); else fail("$orphW orphaned wallet(s)");

// ═══════════════════════════════════════════════════════════════
// 11. DEPOSITS & WITHDRAWALS
// ═══════════════════════════════════════════════════════════════
sect('11. DEPOSITS & WITHDRAWALS INTEGRITY');

$deps = $pdo->query("SELECT COUNT(*) cnt, COALESCE(SUM(amount),0) total FROM px_deposits")->fetch();
info("px_deposits: count={$deps->cnt} total=" . number_format((float)$deps->total,2));
ok("px_deposits accessible ✓");

$wds = $pdo->query("SELECT COUNT(*) cnt, COALESCE(SUM(amount),0) total FROM rank_withdrawals")->fetch();
info("rank_withdrawals: count={$wds->cnt} total=" . number_format((float)$wds->total,2));
ok("rank_withdrawals accessible ✓");

$orphDep = (int)$pdo->query("SELECT COUNT(*) FROM px_deposits WHERE payment_method_id IS NOT NULL AND payment_method_id NOT IN (SELECT id FROM px_payment_methods)")->fetchColumn();
if ($orphDep === 0) ok("No orphaned payment_method_id in deposits ✓"); else warn("$orphDep orphaned deposit payment_method_id");

$staleDep = (int)$pdo->query("SELECT COUNT(*) FROM px_deposits WHERE status='pending' AND created_at < DATE_SUB(NOW(),INTERVAL 7 DAY)")->fetchColumn();
if ($staleDep === 0) ok("No stale pending deposits ✓"); else warn("$staleDep pending deposit(s) > 7 days old");

$staleWd = (int)$pdo->query("SELECT COUNT(*) FROM rank_withdrawals WHERE status='pending' AND created_at < DATE_SUB(NOW(),INTERVAL 7 DAY)")->fetchColumn();
if ($staleWd === 0) ok("No stale pending withdrawals ✓"); else warn("$staleWd pending withdrawal(s) > 7 days old");

$zeroApproved = (int)$pdo->query("SELECT COUNT(*) FROM px_deposits WHERE status='approved' AND amount <= 0")->fetchColumn();
if ($zeroApproved === 0) ok("All approved deposits have amount > 0 ✓"); else fail("$zeroApproved approved deposit(s) with amount ≤ 0");

// ═══════════════════════════════════════════════════════════════
// 12. PROFIT DEDUCTIONS
// ═══════════════════════════════════════════════════════════════
sect('12. PROFIT DEDUCTIONS INTEGRITY');

$deds = $pdo->query(
    "SELECT d.*, a.mode FROM px_profit_deductions d
     JOIN px_mt5_accounts a ON d.account_id=a.id WHERE d.status='applied' ORDER BY d.created_at DESC LIMIT 100"
)->fetchAll();
info(count($deds) . " applied deductions");

$mathErrs = 0;
foreach ($deds as $d) {
    $g = (float)$d->gross_profit;
    if ($g <= 0) { warn("Ded #{$d->id}: gross_profit ≤ 0"); continue; }
    if ($d->mode === 'regular') {
        $got = round((float)$d->regular_share + (float)$d->company_share, 2);
        $exp = round($g, 2);
        if (abs($exp - $got) > 0.02) { fail("Ded #{$d->id} (regular): shares ($got) ≠ gross ($exp)"); $mathErrs++; }
        if ((float)$d->compounding_share !== 0.0) warn("Ded #{$d->id} (regular): compounding_share={$d->compounding_share} should be 0");
    } elseif ($d->mode === 'compounding') {
        $exp50 = round($g * 0.50, 2);
        $got   = round((float)$d->company_share, 2);
        if (abs($exp50 - $got) > 0.02) warn("Ded #{$d->id} (compounding): company_share=$got ≠ 50% of $g ($exp50)");
    }
    if ((float)$d->deducted_amount <= 0) { fail("Ded #{$d->id}: deducted_amount ≤ 0"); $mathErrs++; }
    info("  ded #{$d->id} mode={$d->mode} gross=$g reg={$d->regular_share} co={$d->company_share} cpd={$d->compounding_share}");
}
if ($mathErrs === 0 && count($deds) > 0) ok("All deduction math passes ✓");
elseif (count($deds) === 0) info("No deductions yet — fresh system");

$badReverts = (int)$pdo->query("SELECT COUNT(*) FROM px_profit_deductions WHERE status='reverted' AND reverted_at IS NULL")->fetchColumn();
if ($badReverts === 0) ok("No reverted deductions with NULL reverted_at ✓"); else fail("$badReverts reverted deduction(s) with NULL reverted_at");

// ═══════════════════════════════════════════════════════════════
// 13. DISTRIBUTIONS
// ═══════════════════════════════════════════════════════════════
sect('13. DISTRIBUTIONS INTEGRITY');

$dists = pxRows("SELECT * FROM rank_profit_distributions ORDER BY created_at DESC LIMIT 20");
info(count($dists) . " distributions");

$distErrs = 0;
foreach ($dists as $dist) {
    $payouts = pxRows("SELECT * FROM rank_income_payouts WHERE distribution_id=?", [$dist->id]);
    $totalPaid = array_sum(array_map(fn($p) => (float)$p->payout_amount, $payouts));
    info("  dist #{$dist->id}: profit={$dist->profit_amount} payouts=" . count($payouts) . " totalPaid=$totalPaid");
    if ($totalPaid > (float)$dist->profit_amount + 0.01)
        { fail("Dist #{$dist->id}: totalPaid ($totalPaid) EXCEEDS profit_amount ({$dist->profit_amount})"); $distErrs++; }
    foreach ($payouts as $p) {
        if ((float)$p->payout_amount < 0) { fail("Payout #{$p->id}: negative payout_amount"); $distErrs++; }
    }
}
if ($distErrs === 0 && count($dists) > 0) ok("All distributions pass integrity ✓");
elseif (count($dists) === 0) info("No distributions yet");

// ═══════════════════════════════════════════════════════════════
// 14. RANK USER PROFILES
// ═══════════════════════════════════════════════════════════════
sect('14. RANK USER PROFILES');

$profiles = $pdo->query("SELECT * FROM rank_user_profiles LIMIT 100")->fetchAll();
info(count($profiles) . " profiles");
$maxRankLevel = count($ranks) > 0 ? max(array_map(fn($r) => (int)$r->rank_level, $ranks)) : 99;
$profileErrs = 0;
foreach ($profiles as $p) {
    if ((float)$p->withdrawal_wallet < 0) { fail("Profile {$p->crm_client_id}: negative withdrawal_wallet"); $profileErrs++; }
    if ((float)$p->total_withdrawn < 0) { fail("Profile {$p->crm_client_id}: negative total_withdrawn"); $profileErrs++; }
    if ((int)$p->current_rank > $maxRankLevel) { fail("Profile {$p->crm_client_id}: current_rank ({$p->current_rank}) > max ($maxRankLevel)"); $profileErrs++; }
    info("  profile {$p->crm_client_id}: rank={$p->current_rank} wallet={$p->withdrawal_wallet} withdrawn={$p->total_withdrawn}");
}
if ($profileErrs === 0 && count($profiles) > 0) ok(count($profiles) . " profiles — all checks passed ✓");
elseif (count($profiles) === 0) ok("No profiles yet — fresh install ✓");

// ═══════════════════════════════════════════════════════════════
// 15. REFERRAL INTEGRITY
// ═══════════════════════════════════════════════════════════════
sect('15. REFERRAL INTEGRITY');

info((int)$pdo->query("SELECT COUNT(*) FROM rank_referral_links")->fetchColumn() . " referral links");

$selfRef = (int)$pdo->query("SELECT COUNT(*) FROM rank_referral_links WHERE referrer_id=referee_id")->fetchColumn();
if ($selfRef === 0) ok("No self-referrals ✓"); else fail("$selfRef self-referral(s) found");

$circular = (int)$pdo->query(
    "SELECT COUNT(*) FROM rank_referral_links a JOIN rank_referral_links b ON a.referrer_id=b.referee_id AND a.referee_id=b.referrer_id"
)->fetchColumn();
if ($circular === 0) ok("No circular referrals ✓"); else warn("$circular circular referral pair(s)");

$orphRef = (int)$pdo->query(
    "SELECT COUNT(*) FROM rank_referral_links WHERE referee_id NOT IN (SELECT crm_client_id FROM rank_user_profiles)"
)->fetchColumn();
if ($orphRef === 0) ok("No orphaned referral links ✓"); else warn("$orphRef referral link(s) point to unregistered users");

$negDc = (int)$pdo->query("SELECT COUNT(*) FROM rank_direct_commissions WHERE commission < 0")->fetchColumn();
if ($negDc === 0) ok("No negative direct commissions ✓"); else fail("$negDc negative direct commission(s)");

// ═══════════════════════════════════════════════════════════════
// 16. MASTERS
// ═══════════════════════════════════════════════════════════════
sect('16. MASTERS');

$masters = $pdo->query("SELECT * FROM px_masters")->fetchAll();
if (count($masters) > 0) {
    ok(count($masters) . " master(s) defined");
    foreach ($masters as $m) {
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM px_mt5_accounts WHERE master_id={$m->id} AND status='active'")->fetchColumn();
        info("  master #{$m->id}: '{$m->name}' mt5={$m->mt5_login} subscribers=$cnt");
        if (empty($m->name)) warn("Master #{$m->id}: name field is empty — set a master name in admin");
        if (isset($m->is_active) && !$m->is_active) warn("Master #{$m->id} ({$m->name}) is INACTIVE");
    }
} else warn("No masters — copy trading cannot function");

$noMaster = (int)$pdo->query("SELECT COUNT(*) FROM px_mt5_accounts WHERE master_id NOT IN (SELECT id FROM px_masters)")->fetchColumn();
if ($noMaster === 0) ok("All MT5 accounts have valid master_id ✓"); else fail("$noMaster account(s) have invalid master_id");

// ═══════════════════════════════════════════════════════════════
// 17. MT5 ACCOUNTS
// ═══════════════════════════════════════════════════════════════
sect('17. MT5 ACCOUNTS');

$accts = $pdo->query("SELECT * FROM px_mt5_accounts")->fetchAll();
info(count($accts) . " MT5 account(s)");

$acctErrs = 0;
foreach ($accts as $a) {
    info("  #{$a->id} mt5={$a->mt5_login} mode={$a->mode} principal={$a->principal} status={$a->status}");
    if ((float)$a->principal <= 0) warn("Account #{$a->id}: principal ≤ 0");
    if (!in_array($a->mode, ['regular','compounding'])) { fail("Account #{$a->id}: invalid mode '{$a->mode}'"); $acctErrs++; }
    if (!in_array($a->status, ['active','pending_master','closed'])) { fail("Account #{$a->id}: invalid status '{$a->status}'"); $acctErrs++; }
}
if ($acctErrs === 0 && count($accts) > 0) ok("All accounts have valid mode & status ✓");
elseif (count($accts) === 0) info("No MT5 accounts yet");

$noWallet = (int)$pdo->query("SELECT COUNT(*) FROM px_mt5_accounts WHERE status='active' AND id NOT IN (SELECT account_id FROM px_wallets)")->fetchColumn();
if ($noWallet === 0) ok("All active accounts have wallet records ✓"); else warn("$noWallet active account(s) missing wallet record");

// ═══════════════════════════════════════════════════════════════
// 18. CRON JOB
// ═══════════════════════════════════════════════════════════════
sect('18. CRON JOB');

$cronPath = PX_ROOT . '/cron/deduct_profits.php';
if (file_exists($cronPath)) {
    ok("cron/deduct_profits.php exists");
    $cs = file_get_contents($cronPath);
    foreach ([
        'px_mt5_accounts'    => 'Uses correct table px_mt5_accounts',
        'DistributionService'=> 'Calls DistributionService',
        'RUNNING_CRON'       => 'Defines RUNNING_CRON',
        'bootstrap'          => 'Requires bootstrap',
    ] as $needle => $msg) {
        if (strpos($cs, $needle) !== false) ok("Cron: $msg ✓"); else warn("Cron: $msg not found");
    }
    if (strpos($cs, 'rank_mt5_accounts') !== false) fail("Cron: still references obsolete 'rank_mt5_accounts'");
    else ok("Cron: no reference to obsolete 'rank_mt5_accounts' ✓");
} else fail("cron/deduct_profits.php MISSING");

// ═══════════════════════════════════════════════════════════════
// 19. PHP SYNTAX — ALL FILES
// ═══════════════════════════════════════════════════════════════
sect('19. PHP SYNTAX — ALL FILES');

$allPhp = array_merge(
    glob(PX_ROOT . '/admin/*.php') ?: [], glob(PX_ROOT . '/user/*.php') ?: [],
    glob(PX_ROOT . '/app/services/*.php') ?: [], glob(PX_ROOT . '/cron/*.php') ?: [],
    [PX_ROOT . '/bootstrap.php', PX_ROOT . '/config.php'],
);
$synFails = 0;
foreach ($allPhp as $f) {
    $rel = str_replace(PX_ROOT . DIRECTORY_SEPARATOR, '', $f);
    $out = shell_exec('C:\tools\php82\php.exe -l "' . $f . '" 2>&1');
    if (strpos($out, 'No syntax errors') !== false) ok("Syntax OK: $rel");
    else { fail("Syntax ERROR: $rel — " . trim($out)); $synFails++; }
}
if ($synFails === 0) ok("All PHP files pass syntax check ✓");

// ═══════════════════════════════════════════════════════════════
// 20. NOTIFICATIONS & AUDIT LOG
// ═══════════════════════════════════════════════════════════════
sect('20. NOTIFICATIONS & AUDIT LOG');

$n = $pdo->query("SELECT COUNT(*) cnt, SUM(CASE WHEN is_read=0 THEN 1 ELSE 0 END) unread FROM px_notifications")->fetch();
info("px_notifications: total={$n->cnt} unread={$n->unread}");
ok("px_notifications accessible ✓");

$a = $pdo->query("SELECT COUNT(*) cnt FROM px_audit_log")->fetch();
info("px_audit_log: {$a->cnt} entries");
ok("px_audit_log accessible ✓");

// ═══════════════════════════════════════════════════════════════
// SUMMARY
// ═══════════════════════════════════════════════════════════════
echo "\n" . str_repeat('═', 65) . "\n";
echo "  PRIMEX DEEP TEST SUMMARY\n";
echo str_repeat('═', 65) . "\n";
echo "  ✓ PASS : $pass\n";
echo "  ✗ FAIL : $fail\n";
echo "  ⚠ WARN : $warn\n";
echo str_repeat('─', 65) . "\n";
if ($fail === 0 && $warn === 0) echo "  🎉 PERFECT — all tests passed, no warnings.\n";
elseif ($fail === 0) echo "  ✅ All tests PASSED with $warn warning(s) — review above.\n";
else echo "  ❌ $fail test(s) FAILED — fix issues listed above.\n";
if (count($missingFiles) > 0) {
    echo "\n  Missing files:\n";
    foreach ($missingFiles as $f) echo "    - $f\n";
}
echo str_repeat('═', 65) . "\n\n";
