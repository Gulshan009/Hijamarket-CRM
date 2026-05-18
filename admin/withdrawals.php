<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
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

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $action = $_POST['action']??'';

    // ── Dealing approve ───────────────────────────────────────────────────────
    if ($action === 'dealing_approve') {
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

$status  = $_GET['status']??'pending';
$search  = trim($_GET['q']??'');
$wdId    = (int)($_GET['id']??0);
$page    = max(1,(int)($_GET['p']??1));
$perPage = 25;

// Dual-approval threshold (mirrors velocity check threshold)
$dualThreshold = (float)(setting('withdrawal_flag_threshold','10000') ?: 10000);

$where = 'WHERE 1=1'; $params=[];
if ($status === 'dual_pending') {
    $where .= ' AND w.status=? AND w.amount>=?'; $params[] = 'pending'; $params[] = $dualThreshold;
} elseif ($status && $status!=='all') { $where.=' AND w.status=?'; $params[]=$status; }
if ($wdId)   { $where.=' AND w.id=?'; $params[]=$wdId; }
if ($search) { $where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s]); }

$sort    = $_GET['sort'] ?? 'date';
$dir     = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$wSorts  = ['id'=>'w.id','date'=>'w.created_at','amount'=>'w.amount','client'=>'c.first_name','status'=>'w.status'];
$wSortCol= $wSorts[$sort] ?? 'w.created_at';
$total   = dbCount("SELECT COUNT(*) FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id $where",$params);
$wds     = dbRows("SELECT w.*,c.first_name,c.last_name,c.email FROM crm_withdrawals w LEFT JOIN crm_clients c ON c.id=w.client_id $where ORDER BY $wSortCol $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));

$cnt = [];
foreach(['pending','approved','rejected'] as $s)
    $cnt[$s] = dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE status=?",[$s]);
$cnt['dual_pending'] = dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE status='pending' AND amount>=?",[$dualThreshold]);
$restoredCount = (int)dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE notes LIKE 'Restored from MT5%'");
$restoredAmount = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE notes LIKE 'Restored from MT5%'");

// Total pending amount
$pendingAmount = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='pending'");

$pageTitle='Withdrawals'; $pageSection='withdrawals';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-upload"></i>Withdrawal Requests</h1></div>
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
  <a href="?status=dual_pending" class="<?= $status=='dual_pending'?'active':'' ?>" style="color:#f59e0b"><i class="fa-solid fa-shield-halved"></i> Awaiting Dual Approval <span class="badge badge-orange"><?= $cnt['dual_pending'] ?></span></a>
  <?php if($restoredCount): ?><a href="?status=all&q=MT5+Transfer" class="" style="margin-left:auto"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored <span class="badge badge-orange"><?= $restoredCount ?></span> <span style="font-size:11px;color:var(--fg2)">(<?= money($restoredAmount) ?>)</span></a><?php endif; ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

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
    <h2><i class="fa-solid fa-list"></i><?= $total ?> records</h2>
    <form method="get" style="display:flex;gap:8px;flex:1;max-width:460px">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="number" name="id" class="form-control" placeholder="ID" style="width:76px;flex-shrink:0" value="<?= $wdId ?: '' ?>">
      <input type="text" name="q" class="form-control" placeholder="Search clientâ€¦" value="<?= e($search) ?>">
      <button type="submit" class="btn btn-primary">Go</button>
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
      <th>Method</th><th>Bank Details</th>
      <?php thWd('Status','status',$sort,$dir,$_GET) ?>
      <th style="white-space:nowrap"><i class="fa-solid fa-briefcase"></i> Dealing</th>
      <th style="white-space:nowrap"><i class="fa-solid fa-shield-halved"></i> Compliance</th>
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
      <td style="white-space:nowrap">
        <?php if($w->status==='pending'): ?>
        <button onclick="quickApprove(<?= $w->id ?>)" class="btn btn-xs btn-success" title="Approve (bypass dual)"><i class="fa-solid fa-check"></i></button>
        <button onclick="openReject(<?= $w->id ?>)" class="btn btn-xs btn-danger" title="Reject"><i class="fa-solid fa-xmark"></i></button>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <?php if($pages>1): ?>
  <div class="pg"><?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
    <a href="?status=<?= e($status) ?>&q=<?= urlencode($search) ?>&id=<?= $wdId ?: '' ?>&sort=<?= e($sort) ?>&dir=<?= strtolower($dir) ?>&p=<?= $i ?>" class="pg-btn <?= $i==$page?'active':'' ?>"><?= $i ?></a>
  <?php endfor; ?></div>
  <?php endif; ?>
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

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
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
