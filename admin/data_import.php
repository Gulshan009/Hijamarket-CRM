<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Guard: old_crm DB must exist
try {
    new PDO('mysql:host=localhost;dbname=old_crm;charset=utf8', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (\Exception $_oldDbErr) {
    $pageTitle = 'Legacy Data Import'; $pageSection = 'data_import';
    ob_start(); ?>
    <div class="page-hdr"><div><h1><i class="fa-solid fa-database"></i> Legacy Data Import</h1></div></div>
    <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i>
      <strong>Legacy migration tool — not needed.</strong>
      The <code>old_crm</code> database is not present on this server. This tool was used to migrate historical deposits, withdrawals, and clients from the previous system.
      <br>All data management should be done via the standard <a href="deposits" class="alert-link">Deposits</a> and <a href="withdrawals" class="alert-link">Withdrawals</a> pages.
    </div>
    <?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; exit;
}

// --- Action handlers ---
$action = $_POST['action'] ?? '';
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action) {
    // Block writes entirely in demo mode — direct $crm_db->exec() calls bypass the demo wrapper
    if (isDemoMode()) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Import actions are disabled in demo mode.']);
        exit;
    }
    // Validate CSRF on every POST action
    if (!csrf_check_ajax()) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh the page.']);
        exit;
    }

    if ($action === 'import_deposits') {
        $count = (int)$crm_db->exec("
            INSERT INTO forex_crm.crm_deposits (client_id, mt5_login, amount, currency, method, reference, notes, status, processed_at, created_at)
            SELECT c.id, CAST(t.tradeid AS UNSIGNED), t.amount, 'INR',
                   COALESCE(NULLIF(t.method,''),'Legacy Import'),
                   t.transaction_id,
                   CONCAT('Imported from legacy system. Original TX: ', t.transaction_id),
                   'approved', NOW(), NOW()
            FROM old_crm.tbl_transaction t
            JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(t.email)
            WHERE t.transaction_type='Deposit' AND t.status=1
              AND NOT EXISTS (
                SELECT 1 FROM forex_crm.crm_deposits d
                WHERE d.client_id=c.id AND d.reference=t.transaction_id
              )
        ");
        audit($admin->id, $admin->name, 'LEGACY_IMPORT', 'deposits', 0, "Imported $count deposit(s) from old_crm");
        $result = ['success' => true, 'message' => "Imported $count new deposit(s) from legacy system."];
    }

    elseif ($action === 'import_withdrawals') {
        $count = (int)$crm_db->exec("
            INSERT INTO forex_crm.crm_withdrawals (client_id, mt5_login, amount, currency, method, bank_name, account_number, account_name, notes, status, processed_at, created_at)
            SELECT c.id, CAST(t.tradeid AS UNSIGNED), t.amount, 'INR',
                   COALESCE(NULLIF(t.method,''),'Legacy Import'),
                   COALESCE(t.bank_name,''), COALESCE(t.acc_no,''), COALESCE(t.acc_holder_name,''),
                   CONCAT('Imported from legacy system. Original TX: ', t.transaction_id),
                   'approved', NOW(), NOW()
            FROM old_crm.tbl_transaction t
            JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(t.email)
            WHERE t.transaction_type IN ('Withdrawal','Withdraw') AND t.status=1
              AND NOT EXISTS (
                SELECT 1 FROM forex_crm.crm_withdrawals w
                WHERE w.client_id=c.id AND ABS(w.amount-t.amount)<1
                AND ABS(TIMESTAMPDIFF(HOUR, w.created_at, CASE WHEN t.Date < '2000-01-01' THEN NOW() ELSE t.Date END))<720
              )
        ");
        audit($admin->id, $admin->name, 'LEGACY_IMPORT', 'withdrawals', 0, "Imported $count withdrawal(s) from old_crm");
        $result = ['success' => true, 'message' => "Imported $count new withdrawal(s) from legacy system."];
    }

    elseif ($action === 'import_ib_commissions') {
        $count = (int)$crm_db->exec("
            INSERT INTO forex_crm.crm_ib_commissions (ib_id, client_id, commission_type, amount, notes, status, created_at, level)
            SELECT i.id, c.id, 'lot', dl.value,
                   CONCAT('Legacy: trade=',dl.tradeid,' lvl=',dl.level,' profit=',dl.profit,' ',dl.percent,'%'),
                   'paid', COALESCE(NULLIF(dl.created_at,'0000-00-00 00:00:00'), NOW()), dl.level
            FROM old_crm.tbl_downline_commission_log dl
            JOIN forex_crm.crm_ibs i ON LOWER(i.email)=LOWER(dl.parent_email)
            JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(dl.downline_email)
            WHERE dl.value > 0
              AND NOT EXISTS (
                SELECT 1 FROM forex_crm.crm_ib_commissions ex
                WHERE ex.ib_id=i.id AND ex.client_id=c.id
                AND ex.notes LIKE CONCAT('%trade=',dl.tradeid,'%lvl=',dl.level,'%')
              )
            LIMIT 50000
        ");
        $crm_db->exec("
            UPDATE forex_crm.crm_ibs i
            SET i.total_commission = (SELECT COALESCE(SUM(amount),0) FROM forex_crm.crm_ib_commissions WHERE ib_id=i.id AND status='paid')
        ");
        audit($admin->id, $admin->name, 'LEGACY_IMPORT', 'ib_commissions', 0, "Imported $count IB commission record(s) from old_crm");
        $result = ['success' => true, 'message' => "Imported $count IB commission records. IB totals updated."];
    }

    elseif ($action === 'import_mt5_accounts') {
        $count = (int)$crm_db->exec("
            INSERT IGNORE INTO forex_crm.crm_client_accounts (client_id, mt5_login, label, mt5_group, master_password, investor_password, is_primary, status, created_at)
            SELECT c.id, CAST(la.tradeid AS UNSIGNED),
                   CONCAT(la.account_name, IF(la.server!='',CONCAT(' (',la.server,')'),'')) as label,
                   la.server, la.master_pwd, la.invester_pwd,
                   0, 'active', COALESCE(NULLIF(la.reg_date,'0000-00-00 00:00:00'), NOW())
            FROM old_crm.tbl_liveaccounts la
            JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(la.email)
            WHERE la.tradeid IS NOT NULL AND la.tradeid != '' AND la.tradeid != '0'
              AND NOT EXISTS (
                SELECT 1 FROM forex_crm.crm_client_accounts ca
                WHERE ca.mt5_login=CAST(la.tradeid AS UNSIGNED) AND ca.client_id=c.id
              )
        ");
        audit($admin->id, $admin->name, 'LEGACY_IMPORT', 'mt5_accounts', 0, "Imported $count MT5 account(s) from old_crm");
        $result = ['success' => true, 'message' => "Imported $count legacy MT5 accounts."];
    }

    elseif ($action === 'fix_ib_totals') {
        $crm_db->exec("UPDATE forex_crm.crm_ibs i SET i.total_commission=(SELECT COALESCE(SUM(amount),0) FROM forex_crm.crm_ib_commissions WHERE ib_id=i.id AND status='paid')");
        $crm_db->exec("UPDATE forex_crm.crm_ibs i SET i.withdrawn_commission=(SELECT COALESCE(SUM(amount),0) FROM forex_crm.crm_ib_withdrawals WHERE ib_id=i.id AND status='approved')");
        audit($admin->id, $admin->name, 'LEGACY_IMPORT', 'ib_totals', 0, 'Recalculated IB commission totals');
        $result = ['success' => true, 'message' => 'IB commission totals and withdrawals recalculated.'];
    }

    header('Content-Type: application/json');
    echo json_encode($result ?? ['success' => false, 'message' => 'Unknown action.']);
    exit;
}

// --- Stats queries ---
$stats = [];
$oldCrmAvailable = false;

// Users (CRM only — always available)
$stats['users_total'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_clients")->fetchColumn();

// Check if old_crm database exists before running cross-DB queries
try {
    $crm_db->query("SELECT 1 FROM old_crm.tbl_user LIMIT 1");
    $oldCrmAvailable = true;
} catch (PDOException $e) { /* old_crm not available */ }

if (!$oldCrmAvailable) {
    // Populate all old_crm stats as N/A so the page still loads
    $oldCrmKeys = ['users_old_crm','users_only_in_old','old_deposits','old_deposit_total',
        'missing_deposits','missing_deposit_total','old_withdrawals','old_withdrawal_total',
        'missing_withdrawals','missing_withdrawal_total','old_accounts','missing_accounts',
        'old_ib_transfers','old_ib_total','old_commission_log_rows','old_commission_log_value',
        'importable_commissions','old_users_with_ib1','old_unique_referrers',
        'old_valid_referral_pairs','commission_log_levels','partner_reg','partner_reg_unique',
        'investment_accounts'];
    foreach ($oldCrmKeys as $k) $stats[$k] = 'N/A';
    $depth = []; $topReferrers = []; $missingDepsDetail = []; $commLevels = [];
}

// CRM-only stats (always available)
$stats['crm_deposits'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_deposits WHERE status='approved'")->fetchColumn();
$stats['crm_deposit_total'] = $crm_db->query("SELECT COALESCE(SUM(amount),0) FROM forex_crm.crm_deposits WHERE status='approved'")->fetchColumn();
$stats['crm_withdrawals'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_withdrawals WHERE status='approved'")->fetchColumn();
$stats['crm_withdrawal_total'] = $crm_db->query("SELECT COALESCE(SUM(amount),0) FROM forex_crm.crm_withdrawals WHERE status='approved'")->fetchColumn();
$stats['crm_accounts'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_client_accounts")->fetchColumn();
$stats['crm_ib_commissions'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_ib_commissions")->fetchColumn();
$stats['clients_with_ib'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_clients WHERE ib_id IS NOT NULL AND ib_id>0")->fetchColumn();
$stats['clients_without_ib'] = $crm_db->query("SELECT COUNT(*) FROM forex_crm.crm_clients WHERE ib_id IS NULL OR ib_id=0")->fetchColumn();

if ($oldCrmAvailable) {
    $stats['users_old_crm'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_user")->fetchColumn();
    $stats['users_only_in_old'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_user u WHERE NOT EXISTS (SELECT 1 FROM forex_crm.crm_clients c WHERE LOWER(c.email)=LOWER(u.email))")->fetchColumn();
    $stats['old_deposits'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_transaction WHERE transaction_type='Deposit' AND status=1")->fetchColumn();
    $stats['old_deposit_total'] = $crm_db->query("SELECT COALESCE(SUM(amount),0) FROM old_crm.tbl_transaction WHERE transaction_type='Deposit' AND status=1")->fetchColumn();
    $missingDepsSql = "SELECT COUNT(*) FROM old_crm.tbl_transaction t JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(t.email) WHERE t.transaction_type='Deposit' AND t.status=1 AND NOT EXISTS (SELECT 1 FROM forex_crm.crm_deposits d WHERE d.client_id=c.id AND d.reference=t.transaction_id)";
    $stats['missing_deposits'] = $crm_db->query($missingDepsSql)->fetchColumn();
    $stats['missing_deposit_total'] = $crm_db->query(str_replace("COUNT(*)", "COALESCE(SUM(t.amount),0)", $missingDepsSql))->fetchColumn();
    $stats['old_withdrawals'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_transaction WHERE transaction_type IN('Withdrawal','Withdraw') AND status=1")->fetchColumn();
    $stats['old_withdrawal_total'] = $crm_db->query("SELECT COALESCE(SUM(amount),0) FROM old_crm.tbl_transaction WHERE transaction_type IN('Withdrawal','Withdraw') AND status=1")->fetchColumn();
    $missingWdSql = "SELECT COUNT(*) FROM old_crm.tbl_transaction t JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(t.email) WHERE t.transaction_type IN('Withdrawal','Withdraw') AND t.status=1 AND NOT EXISTS (SELECT 1 FROM forex_crm.crm_withdrawals w WHERE w.client_id=c.id AND ABS(w.amount-t.amount)<1 AND ABS(TIMESTAMPDIFF(HOUR, w.created_at, CASE WHEN t.Date < '2000-01-01' THEN NOW() ELSE t.Date END))<720)";
    $stats['missing_withdrawals'] = $crm_db->query($missingWdSql)->fetchColumn();
    $stats['missing_withdrawal_total'] = $crm_db->query(str_replace("COUNT(*)", "COALESCE(SUM(t.amount),0)", $missingWdSql))->fetchColumn();
    $stats['old_accounts'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_liveaccounts")->fetchColumn();
    $stats['missing_accounts'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_liveaccounts la JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(la.email) WHERE la.tradeid IS NOT NULL AND la.tradeid!='' AND la.tradeid!='0' AND NOT EXISTS (SELECT 1 FROM forex_crm.crm_client_accounts ca WHERE ca.mt5_login=CAST(la.tradeid AS UNSIGNED) AND ca.client_id=c.id)")->fetchColumn();
    $stats['old_ib_transfers'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_transaction WHERE transaction_type='IB' AND status=1")->fetchColumn();
    $stats['old_ib_total'] = $crm_db->query("SELECT COALESCE(SUM(amount),0) FROM old_crm.tbl_transaction WHERE transaction_type='IB' AND status=1")->fetchColumn();
    $stats['old_commission_log_rows'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_downline_commission_log")->fetchColumn();
    $stats['old_commission_log_value'] = $crm_db->query("SELECT COALESCE(SUM(value),0) FROM old_crm.tbl_downline_commission_log")->fetchColumn();
    $stats['importable_commissions'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_downline_commission_log dl JOIN forex_crm.crm_ibs i ON LOWER(i.email)=LOWER(dl.parent_email) JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(dl.downline_email) WHERE dl.value>0")->fetchColumn();
    $stats['old_users_with_ib1'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_user WHERE ib1 IS NOT NULL AND ib1!=''")->fetchColumn();
    $stats['old_unique_referrers'] = $crm_db->query("SELECT COUNT(DISTINCT ib1) FROM old_crm.tbl_user WHERE ib1 IS NOT NULL AND ib1!=''")->fetchColumn();
    $stats['old_valid_referral_pairs'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_user u WHERE ib1 IS NOT NULL AND ib1!='' AND EXISTS(SELECT 1 FROM old_crm.tbl_user p WHERE LOWER(p.email)=LOWER(u.ib1))")->fetchColumn();
    $stats['commission_log_levels'] = $crm_db->query("SELECT MAX(level) FROM old_crm.tbl_downline_commission_log")->fetchColumn();
    $stats['partner_reg'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.partner_reg")->fetchColumn();
    $stats['partner_reg_unique'] = $crm_db->query("SELECT COUNT(DISTINCT LOWER(email)) FROM old_crm.partner_reg")->fetchColumn();
    $stats['investment_accounts'] = $crm_db->query("SELECT COUNT(*) FROM old_crm.tbl_investment_account")->fetchColumn();
    $depthStmt = $crm_db->query("SELECT SUM(CASE WHEN ib1!='' AND ib1 IS NOT NULL THEN 1 ELSE 0 END) l1,SUM(CASE WHEN ib2!='' AND ib2 IS NOT NULL THEN 1 ELSE 0 END) l2,SUM(CASE WHEN ib3!='' AND ib3 IS NOT NULL THEN 1 ELSE 0 END) l3,SUM(CASE WHEN ib4!='' AND ib4 IS NOT NULL THEN 1 ELSE 0 END) l4,SUM(CASE WHEN ib5!='' AND ib5 IS NOT NULL THEN 1 ELSE 0 END) l5,SUM(CASE WHEN ib10!='' AND ib10 IS NOT NULL THEN 1 ELSE 0 END) l10,SUM(CASE WHEN ib15!='' AND ib15 IS NOT NULL THEN 1 ELSE 0 END) l15 FROM old_crm.tbl_user");
    $depth = $depthStmt->fetch(PDO::FETCH_ASSOC);
    $topReferrers = $crm_db->query("SELECT u.ib1, COUNT(*) as cnt, p.fullname FROM old_crm.tbl_user u LEFT JOIN old_crm.tbl_user p ON LOWER(p.email)=LOWER(u.ib1) WHERE u.ib1 IS NOT NULL AND u.ib1!='' GROUP BY u.ib1 ORDER BY cnt DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
    $missingDepsDetail = $crm_db->query("SELECT t.email, t.tradeid, t.amount, COALESCE(NULLIF(t.method,''),'N/A') method, t.Date, c.id crm_id FROM old_crm.tbl_transaction t JOIN forex_crm.crm_clients c ON LOWER(c.email)=LOWER(t.email) WHERE t.transaction_type='Deposit' AND t.status=1 AND NOT EXISTS (SELECT 1 FROM forex_crm.crm_deposits d WHERE d.client_id=c.id AND d.reference=t.transaction_id) ORDER BY t.amount DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
    $commLevels = $crm_db->query("SELECT level, COUNT(*) cnt, SUM(value) total_val FROM old_crm.tbl_downline_commission_log GROUP BY level ORDER BY level")->fetchAll(PDO::FETCH_ASSOC);
}

// Helper: format stat value or show N/A badge
function statFmt(mixed $v, bool $money = false): string {
    if ($v === 'N/A') return '<span style="color:var(--fg3);font-size:14px">N/A</span>';
    return $money ? '$'.number_format((float)$v, 0) : number_format((int)$v);
}

$pageTitle = 'Legacy Data Import'; $pageSection = 'data_import';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-database"></i> Legacy Data Import</h1>
    <div class="breadcrumb">Source: <code>old_crm</code> → <code>forex_crm</code> &mdash; Last analyzed: <?= date('Y-m-d H:i:s') ?></div>
  </div>
</div>
<?php if (!$oldCrmAvailable): ?>
<div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i> <strong>Legacy database unavailable.</strong> The <code>old_crm</code> database was not found. CRM stats are shown below; legacy comparison stats are not available.</div>
<?php endif; ?>


<?php if ($result): ?>
<div class="alert alert-<?= $result['success'] ? 'success' : 'danger' ?>" style="margin-bottom:16px">
  <i class="fa-solid fa-circle-info"></i> <?= htmlspecialchars($result['message']) ?>
</div>
<?php endif; ?>

<!-- ===== SECTION 1: USER ANALYSIS ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><h2><i class="fa-solid fa-users"></i> User Analysis</h2></div>
  <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));padding:16px 18px 0">
    <div class="stat-card"><div class="val"><?= statFmt($stats['users_old_crm']) ?></div><div class="lbl">Legacy DB Users</div></div>
    <div class="stat-card blue"><div class="val"><?= statFmt($stats['users_total']) ?></div><div class="lbl">Current CRM Users</div></div>
    <div class="stat-card <?= $stats['users_only_in_old'] === 'N/A' ? '' : ($stats['users_only_in_old'] > 0 ? 'orange' : 'green') ?>"><div class="val"><?= statFmt($stats['users_only_in_old']) ?></div><div class="lbl">Only in Legacy</div></div>
    <div class="stat-card purple"><div class="val"><?= statFmt($stats['partner_reg_unique']) ?></div><div class="lbl">Partner Registrations</div></div>
  </div>
  <div style="padding:12px 18px 16px">
    <?php if ($stats['users_only_in_old'] === 'N/A'): ?>
    <div style="color:var(--fg2);font-size:13px"><i class="fa-solid fa-circle-question"></i> Legacy database unavailable — comparison not possible.</div>
    <?php elseif ($stats['users_only_in_old'] == 0): ?>
    <div style="color:var(--green);font-size:13px"><i class="fa-solid fa-circle-check"></i> All <?= number_format($stats['users_old_crm']) ?> legacy users are present in the current CRM.</div>
    <?php else: ?>
    <div style="color:var(--ora);font-size:13px"><i class="fa-solid fa-triangle-exclamation"></i> <?= $stats['users_only_in_old'] ?> users exist in legacy DB but not in the current CRM.</div>
    <?php endif; ?>
  </div>
</div>

<!-- ===== SECTION 2: REFERRAL TREE ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><h2><i class="fa-solid fa-sitemap"></i> Referral Tree Analysis</h2></div>
  <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));padding:16px 18px 0">
    <div class="stat-card purple"><div class="val"><?= statFmt($stats['old_users_with_ib1']) ?></div><div class="lbl">Users with Direct Referrer</div></div>
    <div class="stat-card blue"><div class="val"><?= statFmt($stats['old_unique_referrers']) ?></div><div class="lbl">Unique Referrers (IBs)</div></div>
    <div class="stat-card green"><div class="val"><?= statFmt($stats['old_valid_referral_pairs']) ?></div><div class="lbl">Valid Referral Pairs</div></div>
    <div class="stat-card orange"><div class="val"><?= $stats['commission_log_levels'] === 'N/A' ? statFmt('N/A') : (int)$stats['commission_log_levels'] ?></div><div class="lbl">Max Chain Depth</div></div>
  </div>
  <div style="padding:16px 18px">
    <div style="font-size:13px;font-weight:600;color:var(--fg2);margin-bottom:10px">Referral Chain Depth (users at each level)</div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px">
      <?php foreach (['l1'=>'L1','l2'=>'L2','l3'=>'L3','l4'=>'L4','l5'=>'L5','l10'=>'L10','l15'=>'L15'] as $key => $label): ?>
      <div style="text-align:center;padding:10px 14px;background:var(--bg2);border:1px solid var(--bor);border-radius:8px">
        <div style="font-size:1.2rem;font-weight:700"><?= isset($depth[$key]) ? number_format((int)$depth[$key]) : statFmt('N/A') ?></div>
        <div style="font-size:11px;color:var(--fg2)"><?= $label ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <div style="font-size:13px;font-weight:600;color:var(--fg2);margin-bottom:8px">Top 15 Referrers</div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>#</th><th>Email (ib1)</th><th>Name</th><th style="text-align:right">Direct Referrals</th></tr></thead>
        <tbody>
          <?php foreach ($topReferrers as $i => $r): ?>
          <tr>
            <td style="color:var(--fg3)"><?= $i+1 ?></td>
            <td><code style="font-size:11px"><?= htmlspecialchars($r['ib1']) ?></code></td>
            <td style="color:var(--fg2)"><?= htmlspecialchars($r['fullname'] ?? '&mdash;') ?></td>
            <td style="text-align:right;font-weight:600"><?= $r['cnt'] ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="stats-grid" style="grid-template-columns:1fr 1fr;margin-top:16px">
      <div class="stat-card green"><div class="val"><?= number_format($stats['clients_with_ib']) ?></div><div class="lbl">CRM Clients with IB Assigned</div></div>
      <div class="stat-card orange"><div class="val"><?= number_format($stats['clients_without_ib']) ?></div><div class="lbl">CRM Clients Without IB <a href="ib_assign_unlinked.php" style="font-size:12px;color:var(--acc);font-weight:400">&rarr; Manage</a></div></div>
    </div>
  </div>
</div>

<!-- ===== SECTION 3: DEPOSITS ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-download"></i> Deposit Analysis</h2>
    <?php if ($stats['missing_deposits'] > 0): ?>
    <button onclick="doImport('import_deposits', this)" class="btn btn-primary btn-sm">Import <?= number_format($stats['missing_deposits']) ?> Missing</button>
    <?php else: ?>
    <span style="color:var(--green);font-size:13px"><i class="fa-solid fa-circle-check"></i> All imported</span>
    <?php endif; ?>
  </div>
  <div class="stats-grid" style="grid-template-columns:repeat(3,1fr);padding:16px 18px">
    <div class="stat-card"><div class="val"><?= statFmt($stats['old_deposits']) ?></div><div class="lbl">Legacy (<?= statFmt($stats['old_deposit_total'], true) ?>)</div></div>
    <div class="stat-card blue"><div class="val"><?= statFmt($stats['crm_deposits']) ?></div><div class="lbl">CRM ($<?= number_format($stats['crm_deposit_total'],0) ?>)</div></div>
    <div class="stat-card <?= $stats['missing_deposits'] === 'N/A' ? '' : ($stats['missing_deposits'] > 0 ? 'orange' : 'green') ?>"><div class="val"><?= statFmt($stats['missing_deposits']) ?></div><div class="lbl">Missing (<?= statFmt($stats['missing_deposit_total'], true) ?>)</div></div>
  </div>
  <?php if (count($missingDepsDetail) > 0): ?>
  <div style="padding:0 18px 16px">
    <div style="font-size:13px;font-weight:600;color:var(--fg2);margin-bottom:8px">Top 20 Missing Deposits</div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Email</th><th>MT5</th><th style="text-align:right">Amount ($)</th><th>Method</th><th>Date</th></tr></thead>
        <tbody>
          <?php foreach ($missingDepsDetail as $d): ?>
          <tr>
            <td style="font-size:12px"><?= htmlspecialchars($d['email']) ?></td>
            <td><code style="font-size:11px"><?= htmlspecialchars($d['tradeid']) ?></code></td>
            <td style="text-align:right;font-weight:600;color:var(--green)"><?= number_format($d['amount'],2) ?></td>
            <td style="font-size:12px;color:var(--fg2)"><?= htmlspecialchars($d['method']) ?></td>
            <td style="font-size:12px;color:var(--fg2)"><?= $d['Date']=='0000-00-00 00:00:00' ? '<span style="color:var(--ora)">No date</span>' : htmlspecialchars($d['Date']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- ===== SECTION 4: WITHDRAWALS ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-upload"></i> Withdrawal Analysis</h2>
    <?php if ($stats['missing_withdrawals'] > 0): ?>
    <button onclick="doImport('import_withdrawals', this)" class="btn btn-primary btn-sm">Import <?= number_format($stats['missing_withdrawals']) ?> Missing</button>
    <?php else: ?>
    <span style="color:var(--green);font-size:13px"><i class="fa-solid fa-circle-check"></i> All imported</span>
    <?php endif; ?>
  </div>
  <div class="stats-grid" style="grid-template-columns:repeat(3,1fr);padding:16px 18px">
    <div class="stat-card"><div class="val"><?= statFmt($stats['old_withdrawals']) ?></div><div class="lbl">Legacy (<?= statFmt($stats['old_withdrawal_total'], true) ?>)</div></div>
    <div class="stat-card blue"><div class="val"><?= statFmt($stats['crm_withdrawals']) ?></div><div class="lbl">CRM ($<?= number_format($stats['crm_withdrawal_total'],0) ?>)</div></div>
    <div class="stat-card <?= $stats['missing_withdrawals'] === 'N/A' ? '' : ($stats['missing_withdrawals'] > 0 ? 'orange' : 'green') ?>"><div class="val"><?= statFmt($stats['missing_withdrawals']) ?></div><div class="lbl">Missing (<?= statFmt($stats['missing_withdrawal_total'], true) ?>)</div></div>
  </div>
</div>

<!-- ===== SECTION 5: IB COMMISSIONS ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-hand-holding-dollar"></i> IB Commission Analysis</h2>
    <div style="display:flex;gap:8px;align-items:center">
      <?php if ($stats['crm_ib_commissions'] == 0): ?>
      <button onclick="doImport('import_ib_commissions', this)" class="btn btn-primary btn-sm">Import <?= number_format($stats['importable_commissions']) ?> Records</button>
      <?php else: ?>
      <span style="color:var(--fg2);font-size:13px"><?= number_format($stats['crm_ib_commissions']) ?> already imported</span>
      <?php endif; ?>
      <button onclick="doImport('fix_ib_totals', this)" class="btn btn-outline btn-sm">Recalculate Totals</button>
    </div>
  </div>
  <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));padding:16px 18px 0">
    <div class="stat-card"><div class="val"><?= statFmt($stats['old_commission_log_rows']) ?></div><div class="lbl">Legacy Commission Rows</div></div>
    <div class="stat-card blue"><div class="val"><?= statFmt($stats['old_commission_log_value'], true) ?></div><div class="lbl">Total Value</div></div>
    <div class="stat-card green"><div class="val"><?= statFmt($stats['importable_commissions']) ?></div><div class="lbl">Importable (matched)</div></div>
    <div class="stat-card orange"><div class="val"><?= statFmt($stats['old_ib_transfers']) ?></div><div class="lbl">Old IB Withdrawals (<?= statFmt($stats['old_ib_total'], true) ?>)</div></div>
  </div>
  <div style="padding:16px 18px">
    <div style="font-size:13px;font-weight:600;color:var(--fg2);margin-bottom:8px">Commission by Referral Level</div>
    <div class="table-wrap">
      <table class="data-table">
        <thead><tr><th>Level</th><th style="text-align:right">Records</th><th style="text-align:right">Total ($)</th></tr></thead>
        <tbody>
          <?php foreach ($commLevels as $cl): ?>
          <tr>
            <td>Level <?= $cl['level'] ?></td>
            <td style="text-align:right"><?= number_format($cl['cnt']) ?></td>
            <td style="text-align:right;font-weight:600;color:var(--acc)"><?= number_format($cl['total_val'],2) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ===== SECTION 6: MT5 ACCOUNTS ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-chart-column"></i> MT5 Account Analysis</h2>
    <?php if ($stats['missing_accounts'] > 0): ?>
    <button onclick="doImport('import_mt5_accounts', this)" class="btn btn-primary btn-sm">Register <?= number_format($stats['missing_accounts']) ?> Legacy</button>
    <?php else: ?>
    <span style="color:var(--green);font-size:13px"><i class="fa-solid fa-circle-check"></i> All registered</span>
    <?php endif; ?>
  </div>
  <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));padding:16px 18px">
    <div class="stat-card"><div class="val"><?= statFmt($stats['old_accounts']) ?></div><div class="lbl">Legacy Accounts</div></div>
    <div class="stat-card blue"><div class="val"><?= statFmt($stats['crm_accounts']) ?></div><div class="lbl">CRM Accounts</div></div>
    <div class="stat-card <?= $stats['missing_accounts'] === 'N/A' ? '' : ($stats['missing_accounts'] > 0 ? 'orange' : 'green') ?>"><div class="val"><?= statFmt($stats['missing_accounts']) ?></div><div class="lbl">Not Registered</div></div>
    <div class="stat-card purple"><div class="val"><?= statFmt($stats['investment_accounts']) ?></div><div class="lbl">Investment Accounts</div></div>
  </div>
</div>

<!-- ===== SECTION 7: SUMMARY ===== -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><h2><i class="fa-solid fa-clipboard-check"></i> Import Status Summary</h2></div>
  <div style="padding:16px 18px">
    <?php
    $summaryItems = [
      [$stats['users_only_in_old']==0, 'Users: All '.number_format($stats['users_old_crm']).'  legacy users present'],
      [$stats['missing_deposits']==0, 'Deposits: '.($stats['missing_deposits']==0 ? 'All imported' : number_format($stats['missing_deposits']).'  missing ($'.number_format($stats['missing_deposit_total'],0).')')],
      [$stats['missing_withdrawals']==0, 'Withdrawals: '.($stats['missing_withdrawals']==0 ? 'All imported' : number_format($stats['missing_withdrawals']).'  missing ($'.number_format($stats['missing_withdrawal_total'],0).')')],
      [$stats['crm_ib_commissions']>0, 'IB Commissions: '.($stats['crm_ib_commissions']>0 ? number_format($stats['crm_ib_commissions']).'  records imported' : 'NOT imported — '.$stats['importable_commissions'].'  matchable records')],
      [$stats['missing_accounts']==0, 'MT5 Accounts: '.($stats['missing_accounts']==0 ? 'All registered' : number_format($stats['missing_accounts']).'  not yet registered')],
      [$stats['clients_without_ib']==0, 'IB Assignments: '.number_format($stats['clients_with_ib']).'  assigned, '.number_format($stats['clients_without_ib']).'  unassigned'],
    ];
    foreach ($summaryItems as [$ok, $text]):
    ?>
    <div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid var(--bor)">
      <i class="fa-solid <?= $ok ? 'fa-circle-check' : 'fa-circle-xmark' ?>" style="color:<?= $ok ? 'var(--green)' : 'var(--red)' ?>;width:16px;flex-shrink:0"></i>
      <span style="font-size:13px;color:var(--fg)"><?= $text ?></span>
    </div>
    <?php endforeach; ?>
    <div style="display:flex;align-items:center;gap:10px;padding:8px 0">
      <i class="fa-solid fa-chart-bar" style="color:var(--acc);width:16px;flex-shrink:0"></i>
      <span style="font-size:13px;color:var(--fg)">Referral Tree: <?= number_format($stats['old_users_with_ib1']) ?> users with referrers, <?= $stats['commission_log_levels'] ?>-level deep, <?= number_format($stats['old_commission_log_rows']) ?> commission log entries</span>
    </div>
  </div>
</div>

<!-- Toast notification -->
<div id="import-toast" style="display:none;position:fixed;top:20px;right:20px;z-index:9999;background:var(--bg2);border:1px solid var(--bor);border-radius:12px;box-shadow:0 8px 32px rgba(0,0,0,.4);padding:16px 22px;max-width:360px">
  <div id="import-toast-msg" style="font-size:13px;color:var(--fg)"></div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
async function doImport(action, btn) {
  const orig = btn.textContent;
  btn.disabled = true;
  btn.textContent = 'Working\u2026';
  const toast = document.getElementById('import-toast');
  const msg   = document.getElementById('import-toast-msg');
  try {
    const fd = new URLSearchParams({action: action, _csrf: '<?= csrf_token() ?>'});
    const res = await fetch('data_import.php', {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd.toString()});
    const data = await res.json();
    msg.textContent = data.message;
    msg.style.color = data.success ? 'var(--green)' : 'var(--red)';
    toast.style.display = 'block';
    setTimeout(() => { toast.style.display='none'; location.reload(); }, 3000);
  } catch(e) {
    msg.textContent = 'Error: ' + e.message;
    msg.style.color = 'var(--red)';
    toast.style.display = 'block';
    setTimeout(() => toast.style.display='none', 4000);
    btn.disabled = false;
    btn.textContent = orig;
  }
}
</script>

<?php
$content = ob_get_clean();
require __DIR__.'/_layout.php';
