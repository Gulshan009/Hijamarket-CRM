<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Withdrawal auto-approval helper ─────────────────────────────────────────
function tryAutoApproveWithdrawal(object $wd): bool {
    if (setting('auto_approve_withdrawals', '0') !== '1') return false;
    $maxAmt  = (float)(setting('auto_approve_withdrawal_max', '200') ?: 0);
    $kycReq  = setting('auto_approve_wd_kyc_required', '1') !== '0';
    if ($maxAmt <= 0 || (float)$wd->amount > $maxAmt) return false;
    if ($kycReq && dbVal("SELECT kyc_status FROM crm_clients WHERE id=?", [(int)$wd->client_id]) !== 'approved') return false;
    // No fraud flags
    $flags = checkWithdrawalVelocity((int)$wd->client_id, (int)$wd->id);
    if ($flags) return false;
    dbAffect("UPDATE crm_withdrawals SET status='approved',processed_at=NOW(),auto_approved=1,dealing_approved=1,compliance_approved=1 WHERE id=?", [$wd->id]);
    notify('client',(int)$wd->client_id,'Withdrawal Approved','Your withdrawal of $'.number_format($wd->amount,2).' has been automatically approved.');
    logClientEvent((int)$wd->client_id,'WITHDRAWAL_AUTO_APPROVED',"Auto-approved withdrawal #{$wd->id} \${$wd->amount}",0);
    fireEventNotification('withdrawal_approved',['client_id'=>$wd->client_id,'amount'=>$wd->amount,'withdrawal_id'=>$wd->id]);
    return true;
}

// ── Velocity / fraud flag check (called before approval) ─────────────────────
function checkWithdrawalVelocity(int $clientId, int $wid): array {
    $flags = [];
    // >3 withdrawal requests in 24h
    $cnt24h = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE client_id=? AND created_at>DATE_SUB(NOW(),INTERVAL 24 HOUR) AND id!=?",[$clientId,$wid]);
    if ($cnt24h >= 3) $flags[] = "High velocity: {$cnt24h} withdrawal requests in last 24h";
    // KYC not approved
    $kyc = dbVal("SELECT kyc_status FROM crm_clients WHERE id=?",[$clientId]);
    if ($kyc !== 'approved') $flags[] = "KYC status is '{$kyc}' — not approved";
    // Amount > configurable threshold (default $10k) — flag for extra review
    $threshold = (float)(setting('withdrawal_flag_threshold','10000') ?: 10000);
    $amount    = (float)dbVal("SELECT amount FROM crm_withdrawals WHERE id=?",[$wid]);
    if ($amount >= $threshold) $flags[] = number_format($amount,2).' exceeds high-value threshold ('.number_format($threshold,2).')';
    return $flags;
}

// ── Ensure 'reversed' status exists in enum (runs once, fast metadata op) ────
try {
    dbAffect("ALTER TABLE crm_withdrawals MODIFY COLUMN status ENUM('pending','approved','rejected','reversed')");
} catch(\Throwable $_e) {}

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $action = $_POST['action']??'';

    // ── Reverse approved withdrawal ───────────────────────────────────────────
    if ($action === 'reverse_withdrawal') {
        $wid    = (int)($_POST['wid'] ?? 0);
        $reason = trim($_POST['reason'] ?? 'Reversed by admin');
        $wd     = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='approved'", [$wid]);
        if ($wd) {
            // Re-credit MT5 account
            $res = apiPost('/api/balance/deposit', [
                'login'   => (int)$wd->mt5_login,
                'amount'  => (float)$wd->amount,
                'comment' => "Reversal of withdrawal #{$wid}: {$reason}",
            ]);
            if ($res['success'] ?? false) {
                $note = "REVERSED by {$admin->name}: {$reason} (re-credit deal: ".($res['dealId']??'N/A').")";
                dbAffect("UPDATE crm_withdrawals SET status='reversed', admin_notes=?, processed_by=?, processed_at=NOW() WHERE id=?",
                    [$note, $admin->id, $wid]);
                notify('client', (int)$wd->client_id, 'Withdrawal Reversed',
                    'Your withdrawal of $'.number_format($wd->amount,2).' has been reversed and the funds returned to your MT5 account. Reason: '.$reason);
                logClientEvent((int)$wd->client_id, 'WITHDRAWAL_REVERSED',
                    "Admin {$admin->name} reversed withdrawal #{$wid} \${$wd->amount} — {$reason}", $admin->id);
                audit($admin->id, $admin->name, 'WITHDRAWAL_REVERSE', 'withdrawal', $wid,
                    "Amount: {$wd->amount} | MT5: {$wd->mt5_login} | Reason: {$reason}");
                $msg = "Withdrawal #{$wid} reversed. MT5 re-credited \${$wd->amount}. Deal: ".($res['dealId']??'N/A');
                $msgType = 'success';
            } else {
                $msg = 'MT5 re-credit failed: '.($res['error'] ?? 'Unknown error').'. Withdrawal NOT reversed.';
                $msgType = 'danger';
            }
        } else {
            $msg = "Withdrawal #{$wid} not found or not in 'approved' status."; $msgType = 'danger';
        }
    }

    // ── AJAX: get full payment details ────────────────────────────────────────
    elseif ($action === 'get_payment_details') {
        header('Content-Type: application/json');
        $wid = (int)($_POST['wid'] ?? 0);
        $wd  = dbRow("SELECT w.*,c.first_name,c.last_name,c.email,c.phone,c.country FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id WHERE w.id=?", [$wid]);
        if ($wd) {
            echo json_encode(['ok'=>true,'data'=>[
                'id'             => $wd->id,
                'client'         => $wd->first_name.' '.$wd->last_name,
                'email'          => $wd->email,
                'phone'          => $wd->phone,
                'country'        => $wd->country,
                'mt5_login'      => $wd->mt5_login,
                'amount'         => number_format($wd->amount,2),
                'currency'       => $wd->currency ?: 'USD',
                'method'         => $wd->method,
                'bank_name'      => $wd->bank_name,
                'account_name'   => $wd->account_name,
                'account_number' => $wd->account_number,
                'iban'           => $wd->iban,
                'swift_code'     => $wd->swift_code,
                'wallet_address' => $wd->wallet_address,
                'notes'          => $wd->notes,
                'status'         => $wd->status,
            ]]);
        } else {
            echo json_encode(['ok'=>false,'msg'=>'Not found']);
        }
        exit;
    }

    // ── Dealing approve ───────────────────────────────────────────────────────
    elseif ($action === 'dealing_approve') {
        $wid = (int)($_POST['wid']??0);
        $wd  = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='pending'",[$wid]);
        if ($wd && $wd->dealing_approved === null) {
            dbAffect("UPDATE crm_withdrawals SET dealing_approved=1,dealing_approved_by=?,dealing_approved_at=NOW() WHERE id=?",
                [$admin->id,$wid]);
            audit($admin->id,$admin->name,'DEALING_APPROVE','withdrawal',$wid,"Dealing approval granted for withdrawal #{$wid}");
            // Auto-approve if compliance already done
            $fresh = dbRow("SELECT * FROM crm_withdrawals WHERE id=?",[$wid]);
            if ($fresh->compliance_approved == 1) {
                dbAffect("UPDATE crm_withdrawals SET status='approved',processed_by=?,processed_at=NOW() WHERE id=?",[$admin->id,$wid]);
                notify('client',(int)$wd->client_id,'Withdrawal Approved','Your withdrawal of $'.number_format($wd->amount,2).' has been approved (dual approval complete).');
                audit($admin->id,$admin->name,'WITHDRAWAL_APPROVE','withdrawal',$wid,"Auto-approved after dual approval — Amount: {$wd->amount}");
                fireEventNotification('withdrawal_approved',['client_id'=>$wd->client_id,'amount'=>$wd->amount,'withdrawal_id'=>$wid]);
                $msg="Withdrawal #{$wid} dealing-approved. Both approvals now complete — status set to approved."; $msgType='success';
            } else {
                $msg="Dealing approval recorded for withdrawal #{$wid}. Awaiting compliance approval."; $msgType='success';
            }
        }
    }

    // ── Compliance approve ────────────────────────────────────────────────────
    elseif ($action === 'compliance_approve') {
        $wid = (int)($_POST['wid']??0);
        $wd  = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='pending'",[$wid]);
        if ($wd && $wd->compliance_approved === null) {
            dbAffect("UPDATE crm_withdrawals SET compliance_approved=1,compliance_approved_by=?,compliance_approved_at=NOW() WHERE id=?",
                [$admin->id,$wid]);
            audit($admin->id,$admin->name,'COMPLIANCE_APPROVE','withdrawal',$wid,"Compliance approval granted for withdrawal #{$wid}");
            // Auto-approve if dealing already done
            $fresh = dbRow("SELECT * FROM crm_withdrawals WHERE id=?",[$wid]);
            if ($fresh->dealing_approved == 1) {
                dbAffect("UPDATE crm_withdrawals SET status='approved',processed_by=?,processed_at=NOW() WHERE id=?",[$admin->id,$wid]);
                notify('client',(int)$wd->client_id,'Withdrawal Approved','Your withdrawal of $'.number_format($wd->amount,2).' has been approved (dual approval complete).');
                audit($admin->id,$admin->name,'WITHDRAWAL_APPROVE','withdrawal',$wid,"Auto-approved after dual approval — Amount: {$wd->amount}");
                $msg="Withdrawal #{$wid} compliance-approved. Both approvals now complete — status set to approved."; $msgType='success';
            } else {
                $msg="Compliance approval recorded for withdrawal #{$wid}. Awaiting dealing approval."; $msgType='success';
            }
        }
    }

    // ── Single approve ────────────────────────────────────────────────────────
    elseif ($action === 'approve') {
        $wid = (int)($_POST['wid']??0);
        $wd  = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='pending'",[$wid]);
        if ($wd) {
            // Velocity / fraud check — flag but don't block (admins can override)
            $flags = checkWithdrawalVelocity((int)$wd->client_id, $wid);
            if ($flags && empty($_POST['override_flags'])) {
                $flagNote = implode('; ', $flags);
                dbAffect("UPDATE crm_withdrawals SET velocity_flagged=1, velocity_note=? WHERE id=?",[$flagNote,$wid]);
                $msg='<strong>Fraud signals detected — verify before approving:</strong><br>'.implode('<br>',$flags).'<br><br><form method="POST"><input type="hidden" name="_csrf" value="'.csrf_token().'"><input type="hidden" name="action" value="approve"><input type="hidden" name="wid" value="'.$wid.'"><input type="hidden" name="override_flags" value="1"><button class="btn btn-warning btn-sm" type="submit"><i class="fa-solid fa-triangle-exclamation"></i> I understand — approve anyway</button></form>';
                $msgType='warning';
            } else {
            // Pre-check: verify MT5 account has sufficient free margin
            $acct = apiGet("/api/account/{$wd->mt5_login}");
            $balance = (float)($acct['balance'] ?? -1);
            if ($balance >= 0 && $balance < (float)$wd->amount) {
                $msg="Cannot approve: MT5 account #$wd->mt5_login balance ($".number_format($balance,2).") is less than withdrawal amount ($".number_format((float)$wd->amount,2).").";
                $msgType='danger';
            } else {
                $res = apiPost('/api/balance/withdraw',['login'=>(int)$wd->mt5_login,'amount'=>(float)$wd->amount,'comment'=>"Withdrawal #{$wd->id}"]);
                if ($res['success']??false) {
                    dbAffect("UPDATE crm_withdrawals SET status='approved',processed_by=?,processed_at=NOW(),deal_id=? WHERE id=?",
                        [$admin->id,$res['dealId']??0,$wid]);
                    notify('client',(int)$wd->client_id,'Withdrawal Approved','Your withdrawal of $'.number_format($wd->amount,2).' has been processed.');
                    logClientEvent((int)$wd->client_id,'WITHDRAWAL_APPROVED',"Admin {$admin->name} approved withdrawal #{$wid} \${$wd->amount}",$admin->id);
                    audit($admin->id,$admin->name,'WITHDRAWAL_APPROVE','withdrawal',$wid,"Amount: {$wd->amount} for MT5 #{$wd->mt5_login}".(isset($flags)?(' | FLAGS: '.implode('; ',$flags??[])):''));
                    record_action([
                        'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                        'action_type'=>'withdrawal.approve','entity_type'=>'withdrawal','entity_id'=>$wid,
                        'mt5_login'=>(int)$wd->mt5_login,
                        'after_state'=>['amount'=>(float)$wd->amount,'dealId'=>$res['dealId']??null,'status'=>'approved'],
                    ]);
                    $msg="Withdrawal #{$wid} approved. Deal: ".($res['dealId']??'N/A'); $msgType='success';
                } else {
                    $msg='MT5 Error: '.($res['error']??'Unknown'); $msgType='danger';
                }
            }
            } // end override block
        }
    }

    // â"€â"€ Single reject â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    elseif ($action === 'reject') {
        $wid    = (int)($_POST['wid']??0);
        $reason = trim($_POST['reason']??'Withdrawal not approved.');
        $wd     = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='pending'",[$wid]);
        if ($wd) {
            dbAffect("UPDATE crm_withdrawals SET status='rejected',processed_by=?,processed_at=NOW(),reject_reason=?,admin_notes=? WHERE id=?",
                [$admin->id,$reason,$reason,$wid]);
            notify('client',(int)$wd->client_id,'Withdrawal Rejected','Your withdrawal of $'.number_format($wd->amount,2).' was rejected: '.$reason);
            logClientEvent((int)$wd->client_id,'WITHDRAWAL_REJECTED',"Admin {$admin->name} rejected withdrawal #{$wid}: $reason",$admin->id);
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'withdrawal.reject','entity_type'=>'withdrawal','entity_id'=>$wid,
                'mt5_login'=>(int)$wd->mt5_login,
                'after_state'=>['amount'=>(float)$wd->amount,'status'=>'rejected','reason'=>$reason],
                'reversible'=>false,
            ]);
            $msg="Withdrawal #{$wid} rejected."; $msgType='warning';
        }
    }

    // â"€â"€ Bulk reject â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    elseif ($action === 'bulk_reject') {
        $ids    = array_map('intval', (array)($_POST['sel']??[]));
        $reason = trim($_POST['bulk_reason']??'Bulk rejection by admin');
        $cnt    = 0;
        foreach ($ids as $wid) {
            $wd = dbRow("SELECT * FROM crm_withdrawals WHERE id=? AND status='pending'",[$wid]);
            if (!$wd) continue;
            dbAffect("UPDATE crm_withdrawals SET status='rejected',processed_by=?,processed_at=NOW(),reject_reason=?,admin_notes=? WHERE id=?",
                [$admin->id,$reason,$reason,$wid]);
            notify('client',(int)$wd->client_id,'Withdrawal Rejected','Your withdrawal of $'.number_format($wd->amount,2).' was rejected: '.$reason);
            $cnt++;
        }
        $msg="$cnt withdrawal(s) rejected."; $msgType='warning';
    }
}

// ── CSV export ───────────────────────────────────────────────────────────────
if (isset($_GET['export_csv'])) {
    if (isDemoMode()) { header('Location: withdrawals.php'); exit; }
    $eStatus = $_GET['status'] ?? 'all';
    $eDual   = (float)(setting('withdrawal_flag_threshold','10000') ?: 10000);
    $eWhere  = 'WHERE 1=1'; $eParams = [];
    if ($eStatus === 'dual_pending') { $eWhere.=' AND w.status=? AND w.amount>=?'; $eParams[]='pending'; $eParams[]=$eDual; }
    elseif ($eStatus && $eStatus!=='all') { $eWhere.=' AND w.status=?'; $eParams[]=$eStatus; }
    if (!empty($_GET['q']))        { $s="%".trim($_GET['q'])."%"; $eWhere.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR w.mt5_login LIKE ?)'; $eParams=array_merge($eParams,[$s,$s,$s,$s]); }
    if (!empty($_GET['date_from'])){ $eWhere.=' AND DATE(w.created_at)>=?'; $eParams[]=trim($_GET['date_from']); }
    if (!empty($_GET['date_to']))  { $eWhere.=' AND DATE(w.created_at)<=?'; $eParams[]=trim($_GET['date_to']); }
    if (!empty($_GET['method']))   { $eWhere.=' AND w.method=?'; $eParams[]=trim($_GET['method']); }
    $rows = dbRows("SELECT w.id,w.created_at,c.first_name,c.last_name,c.email,w.mt5_login,w.amount,w.method,w.status,w.deal_id,w.bank_name,w.account_number,w.iban,w.wallet_address,w.reject_reason,w.processed_at FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id $eWhere ORDER BY w.created_at DESC LIMIT 50000", $eParams);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="withdrawals_'.date('Y-m-d').'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out,['ID','Date','First Name','Last Name','Email','MT5 Login','Amount','Method','Status','Deal ID','Bank Name','Account No','IBAN','Wallet','Reject Reason','Processed At']);
    foreach($rows as $r) fputcsv($out,[(int)$r->id,$r->created_at,$r->first_name,$r->last_name,$r->email,$r->mt5_login,number_format($r->amount,2),$r->method,$r->status,$r->deal_id,$r->bank_name,$r->account_number,$r->iban,$r->wallet_address,$r->reject_reason,$r->processed_at]);
    fclose($out); exit;
}

$status   = $_GET['status']   ?? 'pending';
$search   = trim($_GET['q']   ?? '');
$wdId     = (int)($_GET['id'] ?? 0);
$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo   = trim($_GET['date_to']   ?? '');
$method   = trim($_GET['method']    ?? '');
$page     = max(1,(int)($_GET['p']  ?? 1));
$perPage  = 25;

// Dual-approval threshold (mirrors velocity check threshold)
$dualThreshold = (float)(setting('withdrawal_flag_threshold','10000') ?: 10000);

$where = 'WHERE 1=1'; $params=[];
if (isDemoMode()) { $where.=' AND w.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)'; }
if ($status === 'dual_pending') {
    $where .= ' AND w.status=? AND w.amount>=?'; $params[] = 'pending'; $params[] = $dualThreshold;
} elseif ($status && $status!=='all') { $where.=' AND w.status=?'; $params[]=$status; }
if ($wdId)     { $where.=' AND w.id=?'; $params[]=$wdId; }
if ($search)   { $where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR w.mt5_login LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s]); }
if ($dateFrom) { $where.=' AND DATE(w.created_at)>=?'; $params[]=$dateFrom; }
if ($dateTo)   { $where.=' AND DATE(w.created_at)<=?'; $params[]=$dateTo; }
if ($method)   { $where.=' AND w.method=?'; $params[]=$method; }

$sort    = $_GET['sort'] ?? 'date';
$dir     = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$wSorts  = ['id'=>'w.id','date'=>'w.created_at','amount'=>'w.amount','client'=>'c.first_name','status'=>'w.status'];
$wSortCol= $wSorts[$sort] ?? 'w.created_at';
$total   = dbCount("SELECT COUNT(*) FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id $where",$params);
$wds     = dbRows("SELECT w.*,c.first_name,c.last_name,c.email FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id $where ORDER BY $wSortCol $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));

$_dsw = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$cnt = [];
foreach(['pending','approved','rejected'] as $s)
    $cnt[$s] = dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE status=?$_dsw",[$s]);
$cnt['dual_pending'] = dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending' AND amount>=?$_dsw",[$dualThreshold]);
$restoredCount  = isDemoMode() ? 0 : (int)dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE notes LIKE 'Restored from MT5%'");
$restoredAmount = isDemoMode() ? 0.0 : (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE notes LIKE 'Restored from MT5%'");

$pendingAmount  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='pending'$_dsw");
$monthWithdrawn = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())$_dsw");
$todayWithdrawn = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(created_at)=CURDATE()$_dsw");
$wdMethods      = dbRows("SELECT DISTINCT method FROM crm_withdrawals WHERE method!='' ORDER BY method LIMIT 30");

$pageTitle='Withdrawals'; $pageSection='withdrawals';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-upload"></i> Withdrawal Requests</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Withdrawals</div>
  </div>
  <div class="page-hdr-right">
    <a href="?<?= http_build_query(array_merge($_GET, ['export_csv'=>1])) ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
    <a href="risk_dashboard" class="btn btn-outline btn-sm"><i class="fa-solid fa-shield"></i> Risk Dashboard</a>
  </div>
</div>

<!-- Summary stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:16px">
  <div class="stat-card red">
    <div class="val"><?= money($pendingAmount, 0) ?></div>
    <div class="lbl">Pending Amount</div>
    <div class="sub"><?= $cnt['pending'] ?> withdrawals awaiting</div>
    <i class="fa-solid fa-clock stat-icon"></i>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= $cnt['dual_pending'] ?></div>
    <div class="lbl">Dual Approval Needed</div>
    <div class="sub">≥ <?= money($dualThreshold, 0) ?></div>
    <i class="fa-solid fa-shield-halved stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($todayWithdrawn, 0) ?></div>
    <div class="lbl">Approved Today</div>
    <div class="sub"><?= date('d M Y') ?></div>
    <i class="fa-solid fa-calendar-day stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($monthWithdrawn, 0) ?></div>
    <div class="lbl">This Month</div>
    <div class="sub"><?= date('F Y') ?></div>
    <i class="fa-solid fa-calendar stat-icon"></i>
  </div>
</div>

<?php if($cnt['pending']>0): ?>
<div class="alert alert-warning" style="margin-bottom:14px">
  <i class="fa-solid fa-clock"></i>
  <strong><?= $cnt['pending'] ?></strong> pending withdrawal(s) totalling
  <strong><?= money($pendingAmount) ?></strong> awaiting review.
  <a href="risk_dashboard.php" style="color:var(--acc);margin-left:8px">â†' Risk Dashboard</a>
</div>
<?php endif; ?>

<div class="summary-strip">
  <a href="?status=pending"      class="<?= $status=='pending'?'active':'' ?>">Pending <span class="badge badge-orange"><?= $cnt['pending'] ?></span></a>
  <a href="?status=approved"     class="<?= $status=='approved'?'active':'' ?>">Approved <span class="badge badge-green"><?= $cnt['approved'] ?></span></a>
  <a href="?status=rejected"     class="<?= $status=='rejected'?'active':'' ?>">Rejected <span class="badge badge-red"><?= $cnt['rejected'] ?></span></a>
  <a href="?status=all"          class="<?= $status=='all'?'active':'' ?>">All</a>
  <a href="?status=dual_pending" class="<?= $status=='dual_pending'?'active':'' ?>" style="color:#f59e0b"><i class="fa-solid fa-shield-halved"></i> Dual Approval <span class="badge badge-orange"><?= $cnt['dual_pending'] ?></span></a>
  <a href="?status=reversed"     class="<?= $status=='reversed'?'active':'' ?>" style="color:var(--ora)"><i class="fa-solid fa-rotate-left"></i> Reversed</a>
  <?php if($restoredCount): ?><a href="?status=all&q=MT5+Transfer" class="" style="margin-left:auto"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored <span class="badge badge-orange"><?= $restoredCount ?></span> <span style="font-size:11px;color:var(--fg2)">(<?= money($restoredAmount) ?>)</span></a><?php endif; ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= $msg /* intentionally not escaped — may contain admin-generated HTML (fraud flag + override form) */ ?></div><?php endif; ?>

<!-- Bulk reject form lives outside the table to keep valid HTML -->
<form method="post" id="bulk-form"><?= csrf_field() ?><input type="hidden" name="action" value="bulk_reject"><input type="hidden" name="bulk_reason" id="bulk-reason-val" value=""></form>
<!-- Single approve form -->
<form id="approve-form" method="post" style="display:none"><?= csrf_field() ?><input type="hidden" name="wid" id="approve-wid"><input type="hidden" name="action" value="approve"></form>
<!-- Dealing approve form -->
<form id="dealing-form" method="post" style="display:none"><?= csrf_field() ?><input type="hidden" name="wid" id="dealing-wid"><input type="hidden" name="action" value="dealing_approve"></form>
<!-- Compliance approve form -->
<form id="compliance-form" method="post" style="display:none"><?= csrf_field() ?><input type="hidden" name="wid" id="compliance-wid"><input type="hidden" name="action" value="compliance_approve"></form>

<div class="card">
  <div class="card-header" style="gap:10px;flex-wrap:wrap">
    <h2><i class="fa-solid fa-list"></i> <?= number_format($total) ?> records</h2>
    <form method="get" style="display:flex;gap:6px;flex-wrap:wrap;flex:1">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="number" name="id" class="form-control" placeholder="WD ID" style="width:80px;flex-shrink:0" value="<?= $wdId ?: '' ?>">
      <input type="text" name="q" class="form-control" placeholder="Name / email / MT5…" style="flex:1;min-width:150px" value="<?= e($search) ?>">
      <select name="method" class="form-control" style="width:130px">
        <option value="">All Methods</option>
        <?php foreach($wdMethods as $m): ?><option value="<?= e($m->method) ?>" <?= $method===$m->method?'selected':'' ?>><?= e(ucfirst($m->method)) ?></option><?php endforeach; ?>
      </select>
      <input type="date" name="date_from" class="form-control" style="width:140px" value="<?= e($dateFrom) ?>">
      <input type="date" name="date_to"   class="form-control" style="width:140px" value="<?= e($dateTo) ?>">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
      <a href="?status=<?= e($status) ?>" class="btn btn-outline"><i class="fa-solid fa-xmark"></i></a>
    </form>
    <?php if($status==='pending' && $wds): ?>
    <button onclick="selectAll()" class="btn btn-sm btn-outline"><i class="fa-solid fa-check-double"></i> Select All</button>
    <button onclick="openBulkReject()" class="btn btn-sm btn-danger"><i class="fa-solid fa-xmark"></i> Reject Selected</button>
    <?php endif; ?>
  </div>

  <?php if(!$wds): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No withdrawal requests.</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <?php if($status==='pending'): ?><th style="width:32px"><input type="checkbox" id="chk-all" onchange="toggleAll(this)"></th><?php endif; ?>
      <?php
      function thWd($lbl,$key,$sort,$dir,$get,$extra=''){
        $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
        $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'p'=>1]));
        echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
      }
      ?>
      <?php thWd('ID','id',$sort,$dir,$_GET,'style="min-width:64px;width:64px"') ?>
      <?php thWd('Date','date',$sort,$dir,$_GET) ?>
      <?php thWd('Client','client',$sort,$dir,$_GET) ?>
      <th>MT5</th>
      <?php thWd('Amount','amount',$sort,$dir,$_GET) ?>
      <th>Method</th><th>Bank / Wallet</th>
      <?php thWd('Status','status',$sort,$dir,$_GET) ?>
      <th style="white-space:nowrap"><i class="fa-solid fa-briefcase"></i> Dealing</th>
      <th style="white-space:nowrap"><i class="fa-solid fa-shield-halved"></i> Compliance</th>
      <th>Deal ID</th>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($wds as $w): ?>
    <tr>
      <?php if($status==='pending'): ?><td><input type="checkbox" name="sel[]" value="<?= $w->id ?>" class="wd-chk" form="bulk-form"></td><?php endif; ?>
      <td><?= $w->id ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($w->created_at)) ?></td>
      <td>
        <a href="client_view.php?id=<?= $w->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($w->first_name.' '.$w->last_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($w->email??'') ?></div>
      </td>
      <td><code><?= $w->mt5_login ?></code></td>
      <td class="text-red" style="font-weight:700"><?= money($w->amount) ?></td>
      <td style="font-size:12px"><?= e($w->method??'—') ?>
        <?php if(str_starts_with($w->notes ?? '', 'Restored from MT5')): ?><div style="font-size:10px;margin-top:2px"><span class="badge badge-orange" title="<?= e($w->notes) ?>"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored</span></div><?php endif; ?>
      </td>
      <td style="font-size:11px;color:var(--fg2);max-width:160px">
        <?php if($w->bank_name??''): ?><div><b><?= e($w->bank_name) ?></b></div><?php endif; ?>
        <?php if($w->account_number??''): ?><div><?= e($w->account_number) ?></div><?php endif; ?>
        <?php if($w->iban??''): ?><div>IBAN: <?= e($w->iban) ?></div><?php endif; ?>
        <?php if($w->wallet_address??''): ?><div style="word-break:break-all"><?= e($w->wallet_address) ?></div><?php endif; ?>
      </td>
      <td><?= badge($w->status) ?>
        <?php if($w->reject_reason??''): ?><div style="font-size:11px;color:var(--red)"><?= e($w->reject_reason) ?></div><?php endif; ?>
        <?php if((float)$w->amount >= $dualThreshold && $w->status==='pending'): ?>
          <div style="margin-top:4px"><span class="badge badge-orange" title="Amount exceeds <?= money($dualThreshold) ?> — dual approval required"><i class="fa-solid fa-shield-halved"></i> Dual Approval Required</span></div>
        <?php endif; ?>
      </td>
      <!-- Dealing approval column -->
      <td style="white-space:nowrap;font-size:12px">
        <?php if($w->dealing_approved === null || $w->dealing_approved === ''): ?>
          <?php if($w->status==='pending'): ?>
            <button onclick="dealingApprove(<?= $w->id ?>)" class="btn btn-xs btn-outline" title="Grant Dealing Approval" style="border-color:#f59e0b;color:#f59e0b">
              <i class="fa-solid fa-briefcase"></i> Dealing ✓
            </button>
          <?php else: ?>
            <span style="color:var(--fg3)">—</span>
          <?php endif; ?>
        <?php elseif((int)$w->dealing_approved === 1): ?>
          <span style="color:#22c55e"><i class="fa-solid fa-circle-check"></i> Approved</span>
          <?php if($w->dealing_approved_at): ?><div style="font-size:10px;color:var(--fg2)"><?= date('d M H:i',strtotime($w->dealing_approved_at)) ?></div><?php endif; ?>
        <?php else: ?>
          <span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> Denied</span>
        <?php endif; ?>
      </td>
      <!-- Compliance approval column -->
      <td style="white-space:nowrap;font-size:12px">
        <?php if($w->compliance_approved === null || $w->compliance_approved === ''): ?>
          <?php if($w->status==='pending'): ?>
            <button onclick="complianceApprove(<?= $w->id ?>)" class="btn btn-xs btn-outline" title="Grant Compliance Approval" style="border-color:#a78bfa;color:#a78bfa">
              <i class="fa-solid fa-shield-halved"></i> Compliance ✓
            </button>
          <?php else: ?>
            <span style="color:var(--fg3)">—</span>
          <?php endif; ?>
        <?php elseif((int)$w->compliance_approved === 1): ?>
          <span style="color:#22c55e"><i class="fa-solid fa-circle-check"></i> Approved</span>
          <?php if($w->compliance_approved_at): ?><div style="font-size:10px;color:var(--fg2)"><?= date('d M H:i',strtotime($w->compliance_approved_at)) ?></div><?php endif; ?>
        <?php else: ?>
          <span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> Denied</span>
        <?php endif; ?>
      </td>
      <td style="font-size:11px;color:var(--fg2)">
        <?php if($w->deal_id): ?><code><?= $w->deal_id ?></code><?php else: ?>—<?php endif; ?>
        <?php if($w->admin_notes && $w->status!=='pending'): ?><div title="<?= e($w->admin_notes) ?>" style="color:var(--fg3);cursor:help;margin-top:2px"><i class="fa-solid fa-note-sticky"></i> <?= e(mb_strimwidth($w->admin_notes,0,30,'…')) ?></div><?php endif; ?>
      </td>
      <td style="white-space:nowrap">
        <button onclick="viewPaymentDetails(<?= $w->id ?>)" class="btn btn-xs btn-sky" title="View full payment details"><i class="fa-solid fa-building-columns"></i></button>
        <?php if($w->status==='pending'): ?>
        <button onclick="quickApprove(<?= $w->id ?>)" class="btn btn-xs btn-success" title="Approve (bypass dual)"><i class="fa-solid fa-check"></i></button>
        <button onclick="openReject(<?= $w->id ?>)" class="btn btn-xs btn-danger" title="Reject"><i class="fa-solid fa-xmark"></i></button>
        <?php elseif($w->status==='approved'): ?>
        <button onclick="openReverse(<?= $w->id ?>, '<?= number_format($w->amount,2) ?>')" class="btn btn-xs btn-outline" style="border-color:var(--ora);color:var(--ora)" title="Reverse this withdrawal (re-credit MT5)"><i class="fa-solid fa-rotate-left"></i></button>
        <?php endif; ?>
        <a href="client_view?id=<?= $w->client_id ?>" class="btn btn-xs btn-outline" title="View client"><i class="fa-solid fa-user"></i></a>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <?php
  $pgBase = http_build_query(array_filter([
      'status'    => $status,
      'q'         => $search,
      'id'        => $wdId ?: '',
      'sort'      => $sort,
      'dir'       => strtolower($dir),
      'date_from' => $dateFrom,
      'date_to'   => $dateTo,
      'method'    => $method,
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
      <a href="?<?= $pgBase ?>&p=1"              class="pg-btn" title="First page">«</a>
      <a href="?<?= $pgBase ?>&p=<?= $page-1 ?>" class="pg-btn" title="Previous page">‹</a>
      <?php endif; ?>
      <?php for($i=max(1,$page-3); $i<=min($pages,$page+3); $i++): ?>
      <a href="?<?= $pgBase ?>&p=<?= $i ?>" class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
      <?php if($page < $pages): ?>
      <a href="?<?= $pgBase ?>&p=<?= $page+1 ?>" class="pg-btn" title="Next page">›</a>
      <a href="?<?= $pgBase ?>&p=<?= $pages ?>"   class="pg-btn" title="Last page">»</a>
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
  <div class="modal-header"><h3><i class="fa-solid fa-xmark-circle"></i>Reject Withdrawal</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">âœ•</button></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="wid" id="rej-id"><input type="hidden" name="action" value="reject">
    <div class="form-group" style="margin-bottom:16px"><label class="form-label">Reason</label><textarea name="reason" class="form-control" rows="3" placeholder="Reason for rejectionâ€¦" required></textarea></div>
    <div class="modal-footer"><button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    <button type="submit" class="btn btn-danger">Reject</button></div>
  </form>
</div></div>

<!-- Bulk Reject Modal -->
<div class="modal-overlay" id="bulk-reject-modal">
<div class="modal" style="max-width:420px">
  <div class="modal-header"><h3><i class="fa-solid fa-xmark-circle"></i>Bulk Reject</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">âœ•</button></div>
  <div class="form-group" style="margin-bottom:16px"><label class="form-label">Rejection Reason</label>
  <textarea id="bulk-reason" class="form-control" rows="3" placeholder="Reason applied to all selectedâ€¦">Not approved by compliance</textarea></div>
  <div class="modal-footer"><button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
  <button onclick="submitBulkReject()" class="btn btn-danger">Reject All Selected</button></div>
</div></div>

<!-- ── Payment Details Modal ─────────────────────────────────────────────── -->
<div class="modal-overlay" id="payment-details-modal">
<div class="modal" style="max-width:520px">
  <div class="modal-header">
    <h3><i class="fa-solid fa-building-columns"></i> Payment Details <span id="pd-title" style="color:var(--fg2);font-size:13px;font-weight:400"></span></h3>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
  </div>
  <div id="pd-loading" style="padding:30px;text-align:center;color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin"></i> Loading…</div>
  <div id="pd-body" style="display:none;padding:0 4px 4px">
    <!-- Client info strip -->
    <div id="pd-client" style="background:var(--inp);border:1px solid var(--bor);border-radius:10px;padding:14px 18px;margin-bottom:14px;display:flex;gap:16px;flex-wrap:wrap;align-items:center">
      <div>
        <div id="pd-name" style="font-weight:700;font-size:15px"></div>
        <div id="pd-email" style="font-size:12px;color:var(--fg2)"></div>
      </div>
      <div style="margin-left:auto;text-align:right">
        <div style="font-size:20px;font-weight:800;color:var(--red)" id="pd-amount"></div>
        <div style="font-size:11px;color:var(--fg2)" id="pd-method-lbl"></div>
      </div>
    </div>
    <!-- Payment fields -->
    <div id="pd-fields" style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px"></div>
    <!-- Client notes -->
    <div id="pd-notes-wrap" style="display:none;background:rgba(245,158,11,.07);border:1px solid rgba(245,158,11,.2);border-radius:8px;padding:12px 14px;font-size:13px">
      <div style="font-size:11px;font-weight:700;color:var(--ora);margin-bottom:4px;text-transform:uppercase;letter-spacing:.5px"><i class="fa-solid fa-comment"></i> Client Note</div>
      <div id="pd-notes"></div>
    </div>
    <!-- Copy all button -->
    <div style="margin-top:14px;text-align:center">
      <button onclick="pdCopyAll()" class="btn btn-outline btn-sm"><i class="fa-solid fa-copy"></i> Copy All Details</button>
      <a id="pd-client-link" href="#" class="btn btn-outline btn-sm" target="_blank"><i class="fa-solid fa-user"></i> Open Client Profile</a>
    </div>
  </div>
</div></div>

<!-- ── Reversal Confirmation Modal ──────────────────────────────────────────── -->
<div class="modal-overlay" id="reverse-modal">
<div class="modal" style="max-width:440px">
  <div class="modal-header" style="background:linear-gradient(135deg,rgba(217,119,6,.12),rgba(217,119,6,.04));border-radius:16px 16px 0 0">
    <div style="display:flex;align-items:center;gap:12px">
      <span style="width:40px;height:40px;border-radius:10px;background:rgba(217,119,6,.18);color:#f59e0b;display:flex;align-items:center;justify-content:center;font-size:18px"><i class="fa-solid fa-rotate-left"></i></span>
      <div>
        <div style="font-weight:700;font-size:15px">Reverse Withdrawal</div>
        <div id="rev-subtitle" style="font-size:12px;color:var(--fg2)"></div>
      </div>
    </div>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
  </div>
  <div style="padding:18px 22px 0">
    <div style="background:rgba(217,119,6,.08);border:1px solid rgba(217,119,6,.2);border-radius:8px;padding:12px 14px;font-size:13px;color:var(--fg);margin-bottom:16px">
      <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b;margin-right:6px"></i>
      This will <strong>re-credit the client's MT5 account</strong> with the withdrawal amount and mark the transaction as reversed. This action is logged and cannot be undone from the admin panel.
    </div>
    <form method="post" id="reverse-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reverse_withdrawal">
      <input type="hidden" name="wid" id="rev-wid">
      <div class="form-group" style="margin-bottom:16px">
        <label class="form-label">Reason for Reversal <span style="color:var(--red)">*</span></label>
        <textarea name="reason" id="rev-reason" class="form-control" rows="3" placeholder="e.g. Duplicate request, client request, processing error…" required></textarea>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-warning"><i class="fa-solid fa-rotate-left"></i> Confirm Reversal</button>
      </div>
    </form>
  </div>
</div></div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
let _pdData = null;

function viewPaymentDetails(wid) {
  const modal = document.getElementById('payment-details-modal');
  const loading = document.getElementById('pd-loading');
  const body = document.getElementById('pd-body');
  loading.style.display = 'block';
  body.style.display = 'none';
  modal.classList.add('open');

  const fd = new FormData();
  fd.append('action', 'get_payment_details');
  fd.append('_csrf', '<?= csrf_token() ?>');
  fd.append('wid', wid);
  fetch('withdrawals', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      loading.style.display = 'none';
      if (!res.ok) { loading.textContent = res.msg || 'Error loading details'; loading.style.display='block'; return; }
      const d = res.data;
      _pdData = d;
      document.getElementById('pd-title').textContent = '— Withdrawal #' + d.id;
      document.getElementById('pd-name').textContent = d.client;
      document.getElementById('pd-email').textContent = d.email + (d.phone ? ' · ' + d.phone : '');
      document.getElementById('pd-amount').textContent = '$' + d.amount + ' ' + d.currency;
      document.getElementById('pd-method-lbl').textContent = (d.method || '—').toUpperCase();
      document.getElementById('pd-client-link').href = 'client_view?id=' + d.id;

      const fields = [];
      if (d.bank_name)      fields.push(['Bank Name',       d.bank_name]);
      if (d.account_name)   fields.push(['Account Holder',  d.account_name]);
      if (d.account_number) fields.push(['Account Number',  d.account_number]);
      if (d.iban)           fields.push(['IBAN',            d.iban]);
      if (d.swift_code)     fields.push(['SWIFT / BIC',     d.swift_code]);
      if (d.wallet_address) fields.push(['Wallet Address',  d.wallet_address]);
      if (d.country)        fields.push(['Country',         d.country]);
      if (d.mt5_login)      fields.push(['MT5 Login',       '#' + d.mt5_login]);

      const wrap = document.getElementById('pd-fields');
      if (fields.length === 0) {
        wrap.innerHTML = '<div style="grid-column:1/-1;color:var(--fg2);font-size:13px;padding:10px 0">No payment destination details provided by client.</div>';
      } else {
        wrap.innerHTML = fields.map(([lbl, val]) => `
          <div style="background:var(--inp);border:1px solid var(--bor);border-radius:8px;padding:10px 12px">
            <div style="font-size:10px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">${lbl}</div>
            <div style="font-size:13px;font-weight:600;word-break:break-all;display:flex;align-items:center;gap:6px">
              <span style="flex:1">${val}</span>
              <button onclick="navigator.clipboard.writeText('${val.replace(/'/g,"\\'")}');this.innerHTML='<i class=\\'fa-solid fa-check\\'></i>';setTimeout(()=>this.innerHTML='<i class=\\'fa-solid fa-copy\\'></i>',1500)"
                      style="background:none;border:1px solid var(--bor);border-radius:5px;padding:2px 6px;cursor:pointer;color:var(--fg2);font-size:11px;flex-shrink:0">
                <i class="fa-solid fa-copy"></i>
              </button>
            </div>
          </div>`).join('');
      }

      const notesWrap = document.getElementById('pd-notes-wrap');
      if (d.notes) {
        document.getElementById('pd-notes').textContent = d.notes;
        notesWrap.style.display = 'block';
      } else {
        notesWrap.style.display = 'none';
      }
      body.style.display = 'block';
    })
    .catch(() => { loading.style.display='block'; loading.textContent = 'Failed to load payment details.'; });
}

function pdCopyAll() {
  if (!_pdData) return;
  const d = _pdData;
  const lines = [
    'Withdrawal #' + d.id,
    'Client: ' + d.client + ' (' + d.email + ')',
    'Amount: $' + d.amount + ' ' + d.currency,
    'Method: ' + (d.method||''),
    d.bank_name      ? 'Bank: '           + d.bank_name      : '',
    d.account_name   ? 'Account Holder: ' + d.account_name   : '',
    d.account_number ? 'Account No: '     + d.account_number : '',
    d.iban           ? 'IBAN: '           + d.iban           : '',
    d.swift_code     ? 'SWIFT/BIC: '      + d.swift_code     : '',
    d.wallet_address ? 'Wallet: '         + d.wallet_address : '',
    d.notes          ? 'Note: '           + d.notes          : '',
  ].filter(Boolean).join('\n');
  navigator.clipboard.writeText(lines).then(() => alert('Payment details copied to clipboard.'));
}

function openReverse(wid, amount) {
  document.getElementById('rev-wid').value = wid;
  document.getElementById('rev-subtitle').textContent = 'Withdrawal #' + wid + ' — $' + amount;
  document.getElementById('rev-reason').value = '';
  document.getElementById('reverse-modal').classList.add('open');
}

function quickApprove(id){
  if(!confirm('Approve and execute this withdrawal? This will deduct from the MT5 account.')) return;
  document.getElementById('approve-wid').value=id;
  document.getElementById('approve-form').submit();
}
function dealingApprove(id){
  if(!confirm('Grant Dealing approval for withdrawal #'+id+'?')) return;
  document.getElementById('dealing-wid').value=id;
  document.getElementById('dealing-form').submit();
}
function complianceApprove(id){
  if(!confirm('Grant Compliance approval for withdrawal #'+id+'?')) return;
  document.getElementById('compliance-wid').value=id;
  document.getElementById('compliance-form').submit();
}
function openReject(id){document.getElementById('rej-id').value=id;document.getElementById('reject-modal').classList.add('open');}
function toggleAll(chk){document.querySelectorAll('.wd-chk').forEach(c=>c.checked=chk.checked);}
function selectAll(){document.querySelectorAll('.wd-chk').forEach(c=>c.checked=true);if(document.getElementById('chk-all'))document.getElementById('chk-all').checked=true;}
function openBulkReject(){
  const checked=[...document.querySelectorAll('.wd-chk:checked')];
  if(!checked.length){alert('Select at least one withdrawal.');return;}
  document.getElementById('bulk-reject-modal').classList.add('open');
}
function submitBulkReject(){
  document.getElementById('bulk-reason-val').value=document.getElementById('bulk-reason').value;
  document.getElementById('bulk-form').submit();
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
