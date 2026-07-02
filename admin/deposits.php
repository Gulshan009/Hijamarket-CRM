﻿<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Auto-approval helper ──────────────────────────────────────────────────────
function tryAutoApproveDeposit(object $dep): bool {
    $autoOn  = setting('auto_approve_deposits','0') === '1';
    $maxAmt  = (float)(setting('auto_approve_max_amount','0') ?: 0);
    $kycReq  = setting('auto_approve_kyc_required','1') !== '0';
    if (!$autoOn || $maxAmt <= 0) return false;
    if ((float)$dep->amount > $maxAmt) return false;
    if ($kycReq) {
        $kyc = dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [(int)$dep->client_id]);
        if ($kyc !== 'approved') return false;
    }
    $res = apiPost('/api/balance/deposit', ['login'=>(int)$dep->mt5_login,'amount'=>(float)$dep->amount,'comment'=>"Auto-approved deposit #{$dep->id}"]);
    if (!($res['success'] ?? false)) return false;
    dbAffect("UPDATE crm_deposits SET status='approved',processed_at=NOW(),deal_id=?,auto_approved=1 WHERE id=?",
        [$res['dealId']??0, $dep->id]);
    notify('client',(int)$dep->client_id,'Deposit Approved','Your deposit of $'.number_format($dep->amount,2).' has been approved automatically.');
    logClientEvent((int)$dep->client_id,'DEPOSIT_AUTO_APPROVED',"Auto-approved deposit #{$dep->id} \${$dep->amount}",0);
    return true;
}

// ── Ensure 'reversed' status exists in enum ───────────────────────────────────
try {
    dbAffect("ALTER TABLE crm_deposits MODIFY COLUMN status ENUM('pending','approved','rejected','reversed')");
} catch(\Throwable $_e) {}


// ── Wallet helper: credit or debit client wallet ──────────────────────────────
function walletCredit(int $clientId, float $amount, string $type, int $by, string $note = '', ?int $refId = null): void {
    dbExec("INSERT IGNORE INTO crm_client_wallets (client_id) VALUES (?)", [$clientId]);
    if (in_array($type, ['deposit','admin_credit','transfer_to_mt5_refund'], true)) {
        dbAffect("UPDATE crm_client_wallets SET balance=balance+?, total_deposited=total_deposited+? WHERE client_id=?",
            [$amount, $amount, $clientId]);
    } else {
        dbAffect("UPDATE crm_client_wallets SET balance=GREATEST(0,balance-?), total_withdrawn=total_withdrawn+? WHERE client_id=?",
            [$amount, $amount, $clientId]);
    }
    $balAfter = (float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?", [$clientId]) ?? 0);
    dbExec("INSERT INTO crm_wallet_transactions (client_id,type,amount,balance_after,reference_id,note,performed_by) VALUES (?,?,?,?,?,?,?)",
        [$clientId, $type, $amount, $balAfter, $refId, $note, $by ?: null]);
}

// ── Single approve/reject ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $action = $_POST['action']??'';

    if ($action === 'reverse_deposit') {
        $did    = (int)($_POST['dep_id'] ?? 0);
        $reason = trim($_POST['reason'] ?? 'Reversed by admin');
        $dep    = dbRow("SELECT * FROM crm_deposits WHERE id=? AND status='approved'", [$did]);
        if ($dep) {
            $dest = $dep->destination ?? 'mt5';
            if ($dest === 'wallet') {
                // Debit the wallet
                $curBal = (float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?", [(int)$dep->client_id]) ?? 0);
                if ($curBal < (float)$dep->amount) {
                    $msg = "Cannot reverse: wallet balance ($" . number_format($curBal, 2) . ") is less than deposit amount.";
                    $msgType = 'danger';
                } else {
                    walletCredit((int)$dep->client_id, (float)$dep->amount, 'admin_debit', $admin->id,
                        "Reversal of deposit #{$did}: {$reason}", $did);
                    $note = "REVERSED by {$admin->name}: {$reason}";
                    dbAffect("UPDATE crm_deposits SET status='reversed',admin_notes=?,processed_by=?,processed_at=NOW() WHERE id=?",
                        [$note, $admin->id, $did]);
                    notify('client', (int)$dep->client_id, 'Deposit Reversed',
                        'Your wallet deposit of $'.number_format($dep->amount,2).' has been reversed. Reason: '.$reason);
                    logClientEvent((int)$dep->client_id, 'DEPOSIT_REVERSED',
                        "Admin {$admin->name} reversed wallet deposit #{$did} \${$dep->amount} — {$reason}", $admin->id);
                    audit($admin->id, $admin->name, 'DEPOSIT_REVERSE', 'deposit', $did,
                        "Amount: {$dep->amount} | Destination: wallet | Reason: {$reason}");
                    $msg = "Deposit #{$did} reversed. Wallet debited \${$dep->amount}.";
                    $msgType = 'success';
                }
            } else {
                $res = apiPost('/api/balance/withdraw', [
                    'login'   => (int)$dep->mt5_login,
                    'amount'  => (float)$dep->amount,
                    'comment' => "Reversal of deposit #{$did}: {$reason}",
                ]);
                if ($res['success'] ?? false) {
                    $note = "REVERSED by {$admin->name}: {$reason} (debit deal: ".($res['dealId']??'N/A').")";
                    dbAffect("UPDATE crm_deposits SET status='reversed', admin_notes=?, processed_by=?, processed_at=NOW() WHERE id=?",
                        [$note, $admin->id, $did]);
                    notify('client', (int)$dep->client_id, 'Deposit Reversed',
                        'Your deposit of $'.number_format($dep->amount,2).' has been reversed. Reason: '.$reason);
                    logClientEvent((int)$dep->client_id, 'DEPOSIT_REVERSED',
                        "Admin {$admin->name} reversed deposit #{$did} \${$dep->amount} — {$reason}", $admin->id);
                    audit($admin->id, $admin->name, 'DEPOSIT_REVERSE', 'deposit', $did,
                        "Amount: {$dep->amount} | MT5: {$dep->mt5_login} | Reason: {$reason}");
                    $msg = "Deposit #{$did} reversed. MT5 debited \${$dep->amount}. Deal: ".($res['dealId']??'N/A');
                    $msgType = 'success';
                } else {
                    $msg = 'MT5 debit failed: '.($res['error'] ?? 'Unknown').'. Deposit NOT reversed.';
                    $msgType = 'danger';
                }
            }
        } else {
            $msg = "Deposit #{$did} not found or not approved."; $msgType = 'danger';
        }
    }

    elseif ($action === 'approve' || $action === 'reject') {
        $did = (int)($_POST['dep_id']??0);
        $dep = dbRow("SELECT d.*,c.ib_id FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id WHERE d.id=? AND d.status='pending'",[$did]);

        if ($dep && $action==='approve') {
            $dest = $dep->destination ?? 'mt5';
            if ($dest === 'wallet') {
                // Credit client wallet
                walletCredit((int)$dep->client_id, (float)$dep->amount, 'deposit', $admin->id,
                    "Deposit #{$did} approved by admin", $did);
                dbAffect("UPDATE crm_deposits SET status='approved',processed_by=?,processed_at=NOW() WHERE id=?",
                    [$admin->id, $did]);
                notify('client',(int)$dep->client_id,'Deposit Approved',
                    'Your deposit of $'.number_format($dep->amount,2).' has been approved and credited to your Wallet.');
                logClientEvent((int)$dep->client_id,'DEPOSIT_APPROVED',
                    "Admin {$admin->name} approved wallet deposit #{$did} \${$dep->amount}", $admin->id);
                fireEventNotification('deposit_approved',['client_id'=>$dep->client_id,'amount'=>$dep->amount,'deposit_id'=>$did]);
                record_action([
                    'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                    'action_type'=>'deposit.approve','entity_type'=>'deposit','entity_id'=>$did,
                    'after_state'=>['amount'=>(float)$dep->amount,'destination'=>'wallet','status'=>'approved'],
                ]);
                $msg="Deposit #{$did} approved and credited to client Wallet."; $msgType='success';
            } else {
                $res = apiPost('/api/balance/deposit',['login'=>(int)$dep->mt5_login,'amount'=>(float)$dep->amount,'comment'=>"Deposit #{$dep->id}"]);
                if ($res['success']??false) {
                    dbAffect("UPDATE crm_deposits SET status='approved',processed_by=?,processed_at=NOW(),deal_id=? WHERE id=?",
                        [$admin->id,$res['dealId']??0,$did]);
                    notify('client',(int)$dep->client_id,'Deposit Approved','Your deposit of $'.number_format($dep->amount,2).' has been approved.');
                    logClientEvent((int)$dep->client_id,'DEPOSIT_APPROVED',"Admin {$admin->name} approved deposit #{$did} \${$dep->amount}",$admin->id);
                    fireEventNotification('deposit_approved',['client_id'=>$dep->client_id,'amount'=>$dep->amount,'deposit_id'=>$did]);
                    if (setting('mlm_enabled','1') !== '0') {
                        try {
                            if (!defined('RUNNING_CRON')) define('RUNNING_CRON', true);
                            require_once dirname(__DIR__).'/mlm/bootstrap.php';
                            CrmBridgeService::processCrmDeposit((int)$dep->client_id, (float)$dep->amount, $did, 'copy_trading');
                            LevelAdvancementService::checkAfterTransaction((int)$dep->client_id);
                        } catch (\Throwable $_mlmEx) { error_log('[MLM Bridge] deposit #'.$did.': '.$_mlmEx->getMessage()); }
                    }
                    try {
                        $pxCrmClientId = (int)$dep->client_id; $pxDepositAmount = (float)$dep->amount;
                        require_once dirname(__DIR__).'/primex/hooks/on_rank_deposit.php';
                    } catch (\Throwable $_pxEx) { error_log('[PrimeX] deposit #'.$did.': '.$_pxEx->getMessage()); }
                    record_action([
                        'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                        'action_type'=>'deposit.approve','entity_type'=>'deposit','entity_id'=>$did,
                        'mt5_login'=>(int)$dep->mt5_login,
                        'after_state'=>['amount'=>(float)$dep->amount,'dealId'=>$res['dealId']??null,'status'=>'approved'],
                    ]);
                    $msg="Deposit #{$did} approved. Deal: ".($res['dealId']??'N/A'); $msgType='success';
                } else {
                    $msg='MT5 Error: '.($res['error']??'Unknown'); $msgType='danger';
                }
            }
        } elseif ($dep && $action==='reject') {
            $reason = trim($_POST['reason']??'');
            dbAffect("UPDATE crm_deposits SET status='rejected',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?",
                [$admin->id,$reason,$did]);
            notify('client',(int)$dep->client_id,'Deposit Rejected','Your deposit of $'.number_format($dep->amount,2).' was rejected.'.($reason?': '.$reason:''));
            logClientEvent((int)$dep->client_id,'DEPOSIT_REJECTED',"Admin {$admin->name} rejected deposit #{$did}: $reason",$admin->id);
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'deposit.reject','entity_type'=>'deposit','entity_id'=>$did,
                'mt5_login'=>(int)$dep->mt5_login,
                'after_state'=>['amount'=>(float)$dep->amount,'status'=>'rejected','reason'=>$reason],
                'reversible'=>false,
            ]);
            $msg="Deposit #{$did} rejected."; $msgType='warning';
        }
    }

    elseif ($action === 'bulk_approve') {
        $ids = array_map('intval', (array)($_POST['sel']??[]));
        $ok=0; $fail=0;
        foreach ($ids as $did) {
            $dep = dbRow("SELECT d.*,c.ib_id FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id WHERE d.id=? AND d.status='pending'",[$did]);
            if (!$dep) continue;
            $dest = $dep->destination ?? 'mt5';
            if ($dest === 'wallet') {
                walletCredit((int)$dep->client_id, (float)$dep->amount, 'deposit', $admin->id,
                    "Deposit #{$did} bulk-approved by admin", $did);
                dbAffect("UPDATE crm_deposits SET status='approved',processed_by=?,processed_at=NOW() WHERE id=?",
                    [$admin->id, $did]);
                notify('client',(int)$dep->client_id,'Deposit Approved',
                    'Your deposit of $'.number_format($dep->amount,2).' has been approved and credited to your Wallet.');
                logClientEvent((int)$dep->client_id,'DEPOSIT_APPROVED',"Bulk wallet approval by admin {$admin->name}",$admin->id);
                $ok++;
            } else {
                $res = apiPost('/api/balance/deposit',['login'=>(int)$dep->mt5_login,'amount'=>(float)$dep->amount,'comment'=>"Deposit #{$dep->id}"]);
                if ($res['success']??false) {
                    dbAffect("UPDATE crm_deposits SET status='approved',processed_by=?,processed_at=NOW(),deal_id=? WHERE id=?",
                        [$admin->id,$res['dealId']??0,$did]);
                    notify('client',(int)$dep->client_id,'Deposit Approved','Your deposit of $'.number_format($dep->amount,2).' has been approved.');
                    logClientEvent((int)$dep->client_id,'DEPOSIT_APPROVED',"Bulk approval by admin {$admin->name}",$admin->id);
                    if (setting('mlm_enabled','1') !== '0') {
                        try {
                            if (!defined('RUNNING_CRON')) define('RUNNING_CRON', true);
                            require_once dirname(__DIR__).'/mlm/bootstrap.php';
                            CrmBridgeService::processCrmDeposit((int)$dep->client_id, (float)$dep->amount, $did, 'copy_trading');
                            LevelAdvancementService::checkAfterTransaction((int)$dep->client_id);
                        } catch (\Throwable $_mlmEx) { error_log('[MLM Bridge] bulk deposit #'.$did.': '.$_mlmEx->getMessage()); }
                    }
                    try {
                        $pxCrmClientId = (int)$dep->client_id; $pxDepositAmount = (float)$dep->amount;
                        require_once dirname(__DIR__).'/primex/hooks/on_rank_deposit.php';
                    } catch (\Throwable $_pxEx) { error_log('[PrimeX] bulk deposit #'.$did.': '.$_pxEx->getMessage()); }
                    $ok++;
                } else { $fail++; }
            }
        }
        $msg="Bulk approval: $ok approved, $fail failed."; $msgType=$fail?'warning':'success';
        audit($admin->id,$admin->name,'BULK_DEPOSIT_APPROVE','deposit',0,"$ok approved, $fail failed");
    }

    elseif ($action === 'bulk_reject') {
        $ids    = array_map('intval', (array)($_POST['sel']??[]));
        $reason = trim($_POST['reason'] ?? 'Rejected by admin');
        $ok = 0;
        foreach ($ids as $did) {
            $dep = dbRow("SELECT * FROM crm_deposits WHERE id=? AND status='pending'", [$did]);
            if (!$dep) continue;
            dbAffect("UPDATE crm_deposits SET status='rejected',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?",
                [$admin->id, $reason, $did]);
            notify('client', (int)$dep->client_id, 'Deposit Rejected',
                'Your deposit of $'.number_format($dep->amount,2).' was rejected.'.($reason ? ': '.$reason : ''));
            logClientEvent((int)$dep->client_id, 'DEPOSIT_REJECTED', "Bulk reject by {$admin->name}: $reason", $admin->id);
            $ok++;
        }
        $msg = "Bulk rejected: $ok deposits."; $msgType = 'warning';
        audit($admin->id, $admin->name, 'BULK_DEPOSIT_REJECT', 'deposit', 0, "$ok rejected | reason: $reason");
    }
}

// ── CSV export ───────────────────────────────────────────────────────────────
if (isset($_GET['export_csv'])) {
    if (isDemoMode()) { header('Location: deposits.php'); exit; }
    $eStatus = $_GET['status'] ?? 'all';
    $eWhere  = 'WHERE 1=1'; $eParams = [];
    if ($eStatus && $eStatus !== 'all') { $eWhere .= ' AND d.status=?'; $eParams[] = $eStatus; }
    if (!empty($_GET['q']))       { $s="%".trim($_GET['q'])."%"; $eWhere.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR d.mt5_login LIKE ? OR d.reference LIKE ?)'; $eParams=array_merge($eParams,[$s,$s,$s,$s,$s]); }
    if (!empty($_GET['date_from'])){ $eWhere.=' AND DATE(d.created_at)>=?'; $eParams[]=trim($_GET['date_from']); }
    if (!empty($_GET['date_to']))  { $eWhere.=' AND DATE(d.created_at)<=?'; $eParams[]=trim($_GET['date_to']); }
    if (!empty($_GET['method']))   { $eWhere.=' AND d.method=?'; $eParams[]=trim($_GET['method']); }
    $rows = dbRows("SELECT d.id,d.created_at,c.first_name,c.last_name,c.email,d.mt5_login,d.amount,d.method,d.reference,d.status,d.processed_at,d.admin_notes FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id $eWhere ORDER BY d.created_at DESC LIMIT 50000", $eParams);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="deposits_'.date('Y-m-d').'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out,['ID','Date','First Name','Last Name','Email','MT5 Login','Amount','Method','Reference','Status','Processed At','Notes']);
    foreach($rows as $r) fputcsv($out,[(int)$r->id,$r->created_at,$r->first_name,$r->last_name,$r->email,$r->mt5_login,number_format($r->amount,2),$r->method,$r->reference,$r->status,$r->processed_at,$r->admin_notes]);
    fclose($out); exit;
}

// ── Pending age helper ────────────────────────────────────────────────────────
function depAge(string $created): array {
    $secs = max(0, time() - strtotime($created));
    if ($secs < 3600)       return [round($secs/60).'m',   'age-ok'];
    if ($secs < 21600)      return [round($secs/3600).'h',  'age-warn'];
    if ($secs < 86400)      return [round($secs/3600).'h',  'age-hot'];
    return [round($secs/86400).'d', 'age-crit'];
}

// Filters
$status   = $_GET['status']   ?? 'pending';
$search   = trim($_GET['q']   ?? '');
$depId    = (int)($_GET['id'] ?? 0);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to']   ?? '');
$method   = trim($_GET['method']    ?? '');
$amtMin   = trim($_GET['amt_min']   ?? '');
$amtMax   = trim($_GET['amt_max']   ?? '');
$page     = max(1,(int)($_GET['p']  ?? 1));
$perPage  = 25;

$where = 'WHERE 1=1';
$params= [];
if (isDemoMode()) { $where.=' AND d.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)'; }
if ($status && $status!=='all') { $where.=' AND d.status=?'; $params[]=$status; }
if ($depId)    { $where.=' AND d.id=?'; $params[]=$depId; }
if ($search)   { $where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR d.mt5_login LIKE ? OR d.reference LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s,$s]); }
if ($dateFrom) { $where.=' AND DATE(d.created_at)>=?'; $params[]=$dateFrom; }
if ($dateTo)   { $where.=' AND DATE(d.created_at)<=?'; $params[]=$dateTo; }
if ($method)   { $where.=' AND d.method=?'; $params[]=$method; }
if ($amtMin!=='') { $where.=' AND d.amount>=?'; $params[]=(float)$amtMin; }
if ($amtMax!=='') { $where.=' AND d.amount<=?'; $params[]=(float)$amtMax; }

$sort     = $_GET['sort'] ?? 'date';
$dir      = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$dSorts   = ['id'=>'d.id','date'=>'d.created_at','amount'=>'d.amount','client'=>'c.first_name','status'=>'d.status'];
$dSortCol = $dSorts[$sort] ?? 'd.created_at';
$total    = dbCount("SELECT COUNT(*) FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id $where",$params);
$deposits = dbRows(
    "SELECT d.*, c.first_name, c.last_name, c.email, c.phone, c.kyc_status,
            (SELECT COUNT(*) FROM crm_deposits d2 WHERE d2.client_id=d.client_id AND d2.status='approved') AS prev_approved
     FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id
     $where ORDER BY $dSortCol $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),
    $params);
$pages    = max(1,ceil($total/$perPage));

// Summary stats — scoped to demo data when in demo mode
$_dsd = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$pendingAmount  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='pending'$_dsd");
$monthDeposited = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())$_dsd");
$todayDeposited = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(created_at)=CURDATE()$_dsd");
$avgDeposit     = (float)dbVal("SELECT COALESCE(AVG(amount),0) FROM crm_deposits WHERE status='approved'$_dsd");
$oldestPending  = dbVal("SELECT MIN(created_at) FROM crm_deposits WHERE status='pending'$_dsd");
$methods        = dbRows("SELECT DISTINCT method FROM crm_deposits WHERE method!='' ORDER BY method LIMIT 30");

$statusCounts = [];
foreach(['pending','approved','rejected'] as $s)
    $statusCounts[$s] = dbCount("SELECT COUNT(*) FROM crm_deposits WHERE status=?$_dsd",[$s]);
$restoredCount  = isDemoMode() ? 0 : (int)dbCount("SELECT COUNT(*) FROM crm_deposits WHERE notes LIKE 'Restored from MT5%'");
$restoredAmount = isDemoMode() ? 0.0 : (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE notes LIKE 'Restored from MT5%'");

$pageTitle = 'Deposits'; $pageSection = 'deposits';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-download"></i> Deposit Requests</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Deposits</div>
  </div>
  <div class="page-hdr-right">
    <a href="?<?= http_build_query(array_merge($_GET, ['export_csv'=>1])) ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
    <a href="balance_ops" class="btn btn-outline btn-sm"><i class="fa-solid fa-coins"></i> Balance Ops</a>
  </div>
</div>

<!-- Summary stats -->
<?php
$oldestAge = $oldestPending ? depAge($oldestPending) : null;
$oldestLabel = $oldestAge ? $oldestAge[0] : '—';
$oldestClass = $oldestAge ? $oldestAge[1] : '';
?>
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:16px">
  <div class="stat-card orange">
    <div class="val"><?= money($pendingAmount, 0) ?></div>
    <div class="lbl">Pending Amount</div>
    <div class="sub"><?= $statusCounts['pending'] ?> deposits awaiting</div>
    <i class="fa-solid fa-clock stat-icon"></i>
  </div>
  <div class="stat-card <?= $oldestClass==='age-crit'?'red':($oldestClass==='age-hot'?'orange':'') ?>">
    <div class="val" style="font-size:22px"><?= $oldestLabel ?></div>
    <div class="lbl">Oldest Pending</div>
    <div class="sub"><?= $oldestPending ? date('d M H:i',strtotime($oldestPending)) : 'No pending' ?></div>
    <i class="fa-solid fa-hourglass-half stat-icon"></i>
  </div>
  <div class="stat-card green">
    <div class="val"><?= money($todayDeposited, 0) ?></div>
    <div class="lbl">Approved Today</div>
    <div class="sub"><?= date('d M Y') ?></div>
    <i class="fa-solid fa-calendar-day stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($monthDeposited, 0) ?></div>
    <div class="lbl">This Month</div>
    <div class="sub"><?= date('F Y') ?></div>
    <i class="fa-solid fa-calendar stat-icon"></i>
  </div>
  <div class="stat-card sky">
    <div class="val"><?= money($avgDeposit) ?></div>
    <div class="lbl">Avg Deposit</div>
    <div class="sub">approved</div>
    <i class="fa-solid fa-chart-bar stat-icon"></i>
  </div>
</div>

<div class="summary-strip">
  <a href="?status=pending"  class="<?= $status=='pending'  ?'active':'' ?>">Pending <span class="badge badge-orange"><?= $statusCounts['pending'] ?></span></a>
  <a href="?status=approved" class="<?= $status=='approved' ?'active':'' ?>">Approved <span class="badge badge-green"><?= $statusCounts['approved'] ?></span></a>
  <a href="?status=rejected" class="<?= $status=='rejected' ?'active':'' ?>">Rejected <span class="badge badge-red"><?= $statusCounts['rejected'] ?></span></a>
  <a href="?status=all"      class="<?= $status=='all'      ?'active':'' ?>">All</a>
  <?php if($restoredCount): ?><a href="?status=all&q=Deal+%23" class="" style="margin-left:auto"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored <span class="badge badge-orange"><?= $restoredCount ?></span> <span style="font-size:11px;color:var(--fg2)">(<?= money($restoredAmount) ?>)</span></a><?php endif; ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Bulk forms (outside table for valid HTML) -->
<form method="post" id="bulk-form"><?= csrf_field() ?><input type="hidden" name="action" value="bulk_approve"></form>
<form method="post" id="bulk-reject-form"><?= csrf_field() ?><input type="hidden" name="action" value="bulk_reject"><input type="hidden" name="reason" id="bulk-reject-reason"></form>
<!-- Single approve form -->
<form id="approve-form" method="post" style="display:none"><?= csrf_field() ?><input type="hidden" name="dep_id" id="approve-dep-id"><input type="hidden" name="action" value="approve"></form>

<div class="card">
  <div class="card-header" style="gap:10px;flex-wrap:wrap">
    <h2><i class="fa-solid fa-list"></i> <?= number_format($total) ?> records</h2>
    <form method="get" style="display:flex;gap:6px;flex-wrap:wrap;flex:1">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="number" name="id" class="form-control" placeholder="Dep ID" style="width:80px;flex-shrink:0" value="<?= $depId ?: '' ?>">
      <input type="text" name="q" class="form-control" placeholder="Name / email / MT5 / ref…" style="flex:1;min-width:160px" value="<?= e($search) ?>">
      <select name="method" class="form-control" style="width:130px">
        <option value="">All Methods</option>
        <?php foreach($methods as $m): ?><option value="<?= e($m->method) ?>" <?= $method===$m->method?'selected':'' ?>><?= e(ucfirst($m->method)) ?></option><?php endforeach; ?>
      </select>
      <input type="date" name="date_from" class="form-control" style="width:130px" value="<?= e($dateFrom) ?>">
      <input type="date" name="date_to"   class="form-control" style="width:130px" value="<?= e($dateTo) ?>">
      <input type="number" name="amt_min" class="form-control" placeholder="$ Min" style="width:80px" value="<?= e($amtMin) ?>" min="0" step="any">
      <input type="number" name="amt_max" class="form-control" placeholder="$ Max" style="width:80px" value="<?= e($amtMax) ?>" min="0" step="any">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i></button>
      <a href="?status=<?= e($status) ?>" class="btn btn-outline"><i class="fa-solid fa-xmark"></i></a>
    </form>
    <?php if($status==='pending' && $deposits): ?>
    <button onclick="selectAll()" class="btn btn-sm btn-outline"><i class="fa-solid fa-check-double"></i> All</button>
    <button onclick="bulkApprove()" class="btn btn-sm btn-success"><i class="fa-solid fa-bolt"></i> Approve</button>
    <button onclick="openBulkReject()" class="btn btn-sm btn-danger"><i class="fa-solid fa-xmark"></i> Reject</button>
    <?php endif; ?>
  </div>

  <?php if(!$deposits): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposit requests found.</p></div><?php else: ?>
  <style>
    .age-ok   { color:var(--green); font-weight:600 }
    .age-warn { color:var(--ora);   font-weight:600 }
    .age-hot  { color:#ef4444;      font-weight:700 }
    .age-crit { color:#ef4444;      font-weight:700 }
    tr.dep-urgent { background:rgba(239,68,68,.05) }
    tr.dep-warn   { background:rgba(249,115,22,.04) }
    .kyc-badge { display:inline-block;font-size:10px;padding:1px 5px;border-radius:4px;font-weight:600;letter-spacing:.3px }
    .kyc-approved { background:rgba(34,197,94,.15);color:#16a34a }
    .kyc-pending  { background:rgba(249,115,22,.15);color:#ea580c }
    .kyc-rejected { background:rgba(239,68,68,.15);color:#dc2626 }
    .dep-count { font-size:10px;color:var(--fg2);margin-top:1px }
    .dep-count.first-dep { color:var(--green);font-weight:600 }
  </style>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <?php if($status==='pending'): ?><th style="width:32px"><input type="checkbox" id="chk-all" onchange="toggleAll(this)"></th><?php endif; ?>
      <?php
      function thDep($lbl,$key,$sort,$dir,$get,$extra=''){
        $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
        $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'p'=>1]));
        echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
      }
      ?>
      <?php thDep('ID','id',$sort,$dir,$_GET,'style="min-width:56px;width:56px"') ?>
      <?php thDep('Date','date',$sort,$dir,$_GET) ?>
      <?php if($status==='pending'): ?><th>Age</th><?php endif; ?>
      <?php thDep('Client','client',$sort,$dir,$_GET) ?>
      <th>Destination</th>
      <?php thDep('Amount','amount',$sort,$dir,$_GET) ?>
      <th>Method</th><th>Ref</th><th>Proof</th>
      <?php thDep('Status','status',$sort,$dir,$_GET) ?>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($deposits as $d):
      $age = depAge($d->created_at);
      $ageLabel = $age[0]; $ageCls = $age[1];
      $isPending = $d->status === 'pending';
      $rowCls = $isPending && $ageCls==='age-crit' ? 'dep-urgent' : ($isPending && $ageCls==='age-hot' ? 'dep-warn' : '');
      $kycCls = ['approved'=>'kyc-approved','pending'=>'kyc-pending','rejected'=>'kyc-rejected'][$d->kyc_status??''] ?? 'kyc-pending';
      $prevApproved = (int)($d->prev_approved ?? 0);
      $inrAmt = null; $inrRate = null;
      $notesTxt = (string)($d->notes ?? '');
      if ($notesTxt !== '' && preg_match('/INR deposit:\s*([0-9,]+(?:\.[0-9]+)?)\s*INR\s*@\s*rate\s*([0-9]+(?:\.[0-9]+)?)/i', $notesTxt, $m)) {
          $inrAmt = (float)str_replace(',', '', $m[1]);
          $inrRate = (float)$m[2];
      }
    ?>
    <tr class="<?= $rowCls ?>">
      <?php if($isPending): ?><td><input type="checkbox" name="sel[]" value="<?= $d->id ?>" class="dep-chk" form="bulk-form"></td><?php endif; ?>
      <td style="font-weight:600"><?= $d->id ?></td>
      <td style="font-size:12px;color:var(--fg2);white-space:nowrap"><?= date('d M Y',strtotime($d->created_at)) ?><div style="font-size:11px"><?= date('H:i',strtotime($d->created_at)) ?></div></td>
      <?php if($isPending): ?>
      <td><span class="<?= $ageCls ?>"><?= $ageLabel ?></span></td>
      <?php endif; ?>
      <td>
        <a href="client_view.php?id=<?= $d->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($d->first_name.' '.$d->last_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($d->email??'') ?></div>
        <div style="display:flex;gap:4px;align-items:center;margin-top:2px;flex-wrap:wrap">
          <span class="kyc-badge <?= $kycCls ?>"><?= strtoupper(substr($d->kyc_status??'none',0,3)) ?></span>
          <?php if($prevApproved===0): ?>
            <span class="dep-count first-dep">★ First</span>
          <?php else: ?>
            <span class="dep-count"><?= $prevApproved ?>× prev</span>
          <?php endif; ?>
        </div>
      </td>
      <td style="font-size:12px">
        <?php if(($d->destination??'mt5')==='wallet'): ?>
          <span style="color:#10b981;font-weight:600"><i class="fa-solid fa-wallet"></i> Wallet</span>
        <?php else: ?>
          <code><?= $d->mt5_login ?: '—' ?></code>
        <?php endif; ?>
      </td>
      <td class="text-green" style="font-weight:700">
        <?= money($d->amount) ?>
        <?php if ($inrAmt !== null && $inrRate !== null): ?>
          <div style="font-size:11px;color:var(--fg2);font-weight:500">₹<?= number_format($inrAmt,0) ?> @<?= number_format($inrRate,1) ?></div>
        <?php endif; ?>
      </td>
      <td style="font-size:12px"><?= e($d->method??'—') ?>
        <?php if(str_starts_with($notesTxt, 'Restored from MT5')): ?><div style="font-size:10px;margin-top:2px"><span class="badge badge-orange"><i class="fa-solid fa-clock-rotate-left"></i> MT5</span></div><?php endif; ?>
      </td>
      <td style="font-size:11px;color:var(--fg2);max-width:80px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($d->reference??'') ?></td>
      <td>
        <?php if($d->receipt_file): ?>
        <a onclick="viewReceipt('ajax_receipt.php?f=<?= rawurlencode($d->receipt_file) ?>', '<?= strtolower(pathinfo($d->receipt_file, PATHINFO_EXTENSION)) ?>')" href="javascript:void(0)" class="btn btn-xs btn-outline" title="View proof"><i class="fa-solid fa-image"></i></a>
        <?php else: ?><span style="color:var(--fg2);font-size:11px">—</span><?php endif; ?>
      </td>
      <td>
        <?= badge($d->status) ?>
        <?php if($d->admin_notes): ?><div style="font-size:10px;color:var(--fg2);margin-top:2px;max-width:90px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($d->admin_notes) ?>"><?= e($d->admin_notes) ?></div><?php endif; ?>
      </td>
      <td style="white-space:nowrap">
        <?php if($isPending): ?>
        <button onclick="quickApprove(<?= $d->id ?>)" class="btn btn-xs btn-success" title="Approve"><i class="fa-solid fa-check"></i></button>
        <button onclick="openReject(<?= $d->id ?>)" class="btn btn-xs btn-danger" title="Reject"><i class="fa-solid fa-xmark"></i></button>
        <?php elseif($d->status==='approved'): ?>
        <button onclick="openReverseDeposit(<?= $d->id ?>, '<?= number_format($d->amount,2) ?>')" class="btn btn-xs btn-outline" style="border-color:var(--ora);color:var(--ora)" title="Reverse deposit"><i class="fa-solid fa-rotate-left"></i></button>
        <?php endif; ?>
        <?php if($d->email): ?><a href="mailto:<?= e($d->email) ?>" class="btn btn-xs btn-outline" title="Email client"><i class="fa-solid fa-envelope"></i></a><?php endif; ?>
        <a href="client_view?id=<?= $d->client_id ?>" class="btn btn-xs btn-outline" title="View client"><i class="fa-solid fa-user"></i></a>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <!-- Pagination -->
  <?php
  $pgBase = http_build_query(array_filter([
      'status'    => $status,
      'q'         => $search,
      'id'        => $depId ?: '',
      'sort'      => $sort,
      'dir'       => strtolower($dir),
      'date_from' => $dateFrom,
      'date_to'   => $dateTo,
      'method'    => $method,
      'amt_min'   => $amtMin,
      'amt_max'   => $amtMax,
  ], fn($v) => $v !== '' && $v !== null));
  $rangeStart = number_format(($page - 1) * $perPage + 1);
  $rangeEnd   = number_format(min($page * $perPage, $total));
  ?>
  <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:12px 16px;border-top:1px solid var(--bor)">
    <span style="font-size:12px;color:var(--fg2)">
      Showing <strong><?= $rangeStart ?>–<?= $rangeEnd ?></strong> of <strong><?= number_format($total) ?></strong> records
    </span>
    <?php if($pages > 1): ?>
    <div class="pg" style="margin:0">
      <?php if($page > 1): ?>
      <a href="?<?= $pgBase ?>&p=1"           class="pg-btn" title="First page">«</a>
      <a href="?<?= $pgBase ?>&p=<?= $page-1 ?>" class="pg-btn" title="Previous page">‹</a>
      <?php endif; ?>
      <?php for($i=max(1,$page-3); $i<=min($pages,$page+3); $i++): ?>
      <a href="?<?= $pgBase ?>&p=<?= $i ?>" class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
      <?php if($page < $pages): ?>
      <a href="?<?= $pgBase ?>&p=<?= $page+1 ?>" class="pg-btn" title="Next page">›</a>
      <a href="?<?= $pgBase ?>&p=<?= $pages ?>"  class="pg-btn" title="Last page">»</a>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <span style="font-size:12px;color:var(--fg2)">Page <?= $page ?> of <?= $pages ?></span>
  </div>
  <?php endif; ?>
</div>

<!-- Reject Modal -->
<div class="modal-overlay" id="reject-modal">
<div class="modal" style="max-width:420px">
  <div class="modal-header"><h3><i class="fa-solid fa-xmark-circle"></i>Reject Deposit</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">âœ•</button></div>
  <form method="post" id="reject-form">
    <?= csrf_field() ?><input type="hidden" name="dep_id" id="reject-dep-id"><input type="hidden" name="action" value="reject">
    <div class="form-group" style="margin-bottom:16px"><label class="form-label">Reason (optional)</label><textarea name="reason" class="form-control" rows="3" placeholder="Reason for rejectionâ€¦"></textarea></div>
    <div class="modal-footer"><button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    <button type="submit" class="btn btn-danger">Reject</button></div>
  </form>
</div></div>

<!-- Receipt Viewer Modal -->
<div class="modal-overlay" id="receipt-modal">
<div class="modal" style="max-width:740px">
  <div class="modal-header">
    <h3><i class="fa-solid fa-image"></i> Payment Receipt</h3>
    <div style="display:flex;align-items:center;gap:8px">
      <a id="receipt-download" href="#" download class="btn btn-sm btn-outline" title="Download original file"><i class="fa-solid fa-download"></i> Download</a>
      <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
    </div>
  </div>
  <div style="text-align:center;padding:12px;min-height:200px">
    <img id="receipt-img" src="" style="max-width:100%;max-height:72vh;border-radius:8px;display:none" alt="Receipt">
    <iframe id="receipt-pdf" src="" style="width:100%;height:72vh;border:none;display:none;border-radius:8px"></iframe>
    <div id="receipt-err" style="display:none;padding:40px;color:var(--fg2)">
      <i class="fa-solid fa-triangle-exclamation" style="font-size:32px;color:var(--ora);display:block;margin-bottom:12px"></i>
      Could not display this file. Use the Download button to open it.
    </div>
  </div>
</div></div>

<!-- ── Deposit Reversal Modal ─────────────────────────────────────────────── -->
<div class="modal-overlay" id="dep-reverse-modal">
<div class="modal" style="max-width:440px">
  <div class="modal-header" style="background:linear-gradient(135deg,rgba(217,119,6,.12),rgba(217,119,6,.04));border-radius:16px 16px 0 0">
    <div style="display:flex;align-items:center;gap:12px">
      <span style="width:40px;height:40px;border-radius:10px;background:rgba(217,119,6,.18);color:#f59e0b;display:flex;align-items:center;justify-content:center;font-size:18px"><i class="fa-solid fa-rotate-left"></i></span>
      <div>
        <div style="font-weight:700;font-size:15px">Reverse Deposit</div>
        <div id="dep-rev-subtitle" style="font-size:12px;color:var(--fg2)"></div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
  </div>
  <div style="padding:18px 22px 0">
    <div style="background:rgba(217,119,6,.08);border:1px solid rgba(217,119,6,.2);border-radius:8px;padding:12px 14px;font-size:13px;margin-bottom:16px">
      <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:6px"></i>
      This will <strong>debit the client's MT5 account</strong> for the deposit amount and mark it as reversed. The client will be notified.
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reverse_deposit">
      <input type="hidden" name="dep_id" id="dep-rev-id">
      <div class="form-group" style="margin-bottom:16px">
        <label class="form-label">Reason <span style="color:var(--red)">*</span></label>
        <textarea name="reason" class="form-control" rows="3" placeholder="e.g. Chargeback, duplicate payment, incorrect amount…" required></textarea>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-warning"><i class="fa-solid fa-rotate-left"></i> Confirm Reversal</button>
      </div>
    </form>
  </div>
</div></div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openReverseDeposit(id, amount) {
  document.getElementById('dep-rev-id').value = id;
  document.getElementById('dep-rev-subtitle').textContent = 'Deposit #' + id + ' — $' + amount;
  document.getElementById('dep-reverse-modal').classList.add('open');
}
function quickApprove(id){
  if(!confirm('Approve this deposit? Funds will be credited to the client\'s selected destination (MT5 or Wallet).')) return;
  document.getElementById('approve-dep-id').value=id;
  document.getElementById('approve-form').submit();
}
function openReject(id){document.getElementById('reject-dep-id').value=id;document.getElementById('reject-modal').classList.add('open');}

function viewReceipt(url, ext){
  const modal = document.getElementById('receipt-modal');
  const img   = document.getElementById('receipt-img');
  const pdf   = document.getElementById('receipt-pdf');
  const dl    = document.getElementById('receipt-download');
  const err   = document.getElementById('receipt-err');
  img.style.display = 'none';
  pdf.style.display = 'none';
  if (err) err.style.display = 'none';
  img.src = ''; pdf.src = '';
  if (dl) dl.href = url;
  if (ext === 'pdf') {
    pdf.src = url;
    pdf.style.display = '';
  } else {
    img.src = url;
    img.style.display = '';
    img.onerror = function() {
      img.style.display = 'none';
      document.getElementById('receipt-err').style.display = 'block';
    };
  }
  modal.classList.add('open');
}

function toggleAll(chk){document.querySelectorAll('.dep-chk').forEach(c=>c.checked=chk.checked);}
function selectAll(){document.querySelectorAll('.dep-chk').forEach(c=>c.checked=true);document.getElementById('chk-all').checked=true;}

function bulkApprove(){
  const checked = [...document.querySelectorAll('.dep-chk:checked')];
  if(!checked.length){alert('Select at least one deposit.');return;}
  if(!confirm(`Approve ${checked.length} selected deposit(s)? Funds will be credited to each client's selected destination.`)) return;
  document.getElementById('bulk-form').submit();
}

function openBulkReject(){
  const checked = [...document.querySelectorAll('.dep-chk:checked')];
  if(!checked.length){alert('Select at least one deposit to reject.');return;}
  document.getElementById('bulk-reject-count').textContent = checked.length;
  // copy checked IDs into the bulk-reject-form
  const form = document.getElementById('bulk-reject-form');
  form.querySelectorAll('input[name="sel[]"]').forEach(e=>e.remove());
  checked.forEach(c=>{
    const h=document.createElement('input');h.type='hidden';h.name='sel[]';h.value=c.value;form.appendChild(h);
  });
  document.getElementById('bulk-reject-modal').classList.add('open');
}
function submitBulkReject(){
  const reason = document.getElementById('bulk-reject-reason-input').value.trim();
  document.getElementById('bulk-reject-reason').value = reason;
  document.getElementById('bulk-reject-form').submit();
}
</script>

<!-- Bulk Reject Modal -->
<div class="modal-overlay" id="bulk-reject-modal">
<div class="modal" style="max-width:420px">
  <div class="modal-header"><h3><i class="fa-solid fa-xmark-circle"></i> Bulk Reject Deposits</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button></div>
  <div style="padding:18px 22px 0">
    <p style="font-size:14px;color:var(--fg2);margin-bottom:16px">Reject <strong id="bulk-reject-count">0</strong> selected deposit(s). Clients will be notified.</p>
    <div class="form-group" style="margin-bottom:16px">
      <label class="form-label">Reason</label>
      <textarea id="bulk-reject-reason-input" class="form-control" rows="3" placeholder="e.g. Invalid receipt, payment not received…"></textarea>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
      <button type="button" class="btn btn-danger" onclick="submitBulkReject()"><i class="fa-solid fa-xmark"></i> Reject All</button>
    </div>
  </div>
</div></div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
