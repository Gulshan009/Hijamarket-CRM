﻿<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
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

// ── Single approve/reject ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $action = $_POST['action']??'';

    if ($action === 'approve' || $action === 'reject') {
        $did = (int)($_POST['dep_id']??0);
        $dep = dbRow("SELECT d.*,c.ib_id FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id WHERE d.id=? AND d.status='pending'",[$did]);

        if ($dep && $action==='approve') {
            $res = apiPost('/api/balance/deposit',['login'=>(int)$dep->mt5_login,'amount'=>(float)$dep->amount,'comment'=>"Deposit #{$dep->id}"]);
            if ($res['success']??false) {
                dbAffect("UPDATE crm_deposits SET status='approved',processed_by=?,processed_at=NOW(),deal_id=? WHERE id=?",
                    [$admin->id,$res['dealId']??0,$did]);
                notify('client',(int)$dep->client_id,'Deposit Approved','Your deposit of $'.number_format($dep->amount,2).' has been approved.');
                logClientEvent((int)$dep->client_id,'DEPOSIT_APPROVED',"Admin {$admin->name} approved deposit #{$did} \${$dep->amount}",$admin->id);
                fireEventNotification('deposit_approved',['client_id'=>$dep->client_id,'amount'=>$dep->amount,'deposit_id'=>$did]);
                // MLM: propagate deposit to mlm_transactions and recheck referrer level
                try {
                    if (!defined('RUNNING_CRON')) define('RUNNING_CRON', true);
                    require_once dirname(__DIR__).'/mlm/bootstrap.php';
                    CrmBridgeService::processCrmDeposit((int)$dep->client_id, (float)$dep->amount, $did, 'copy_trading');
                    LevelAdvancementService::checkAfterTransaction((int)$dep->client_id);
                } catch (\Throwable $_mlmEx) { error_log('[MLM Bridge] deposit #'.$did.': '.$_mlmEx->getMessage()); }
                // ── PrimeX Rank System: rank deposit hook ──
                try {
                    $pxCrmClientId = (int)$dep->client_id; $pxDepositAmount = (float)$dep->amount;
                    require_once dirname(__DIR__).'/primex/hooks/on_rank_deposit.php';
                } catch (\Throwable $_pxEx) { error_log('[PrimeX] deposit #'.$did.': '.$_pxEx->getMessage()); }
                $msg="Deposit #{$did} approved. Deal: ".($res['dealId']??'N/A'); $msgType='success';
            } else {
                $msg='MT5 Error: '.($res['error']??'Unknown'); $msgType='danger';
            }
        } elseif ($dep && $action==='reject') {
            $reason = trim($_POST['reason']??'');
            dbAffect("UPDATE crm_deposits SET status='rejected',processed_by=?,processed_at=NOW(),admin_notes=? WHERE id=?",
                [$admin->id,$reason,$did]);
            notify('client',(int)$dep->client_id,'Deposit Rejected','Your deposit of $'.number_format($dep->amount,2).' was rejected.'.($reason?': '.$reason:''));
            logClientEvent((int)$dep->client_id,'DEPOSIT_REJECTED',"Admin {$admin->name} rejected deposit #{$did}: $reason",$admin->id);
            $msg="Deposit #{$did} rejected."; $msgType='warning';
        }
    }

    // â"€â"€ Bulk approve â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    elseif ($action === 'bulk_approve') {
        $ids = array_map('intval', (array)($_POST['sel']??[]));
        $ok=0; $fail=0;
        foreach ($ids as $did) {
            $dep = dbRow("SELECT d.*,c.ib_id FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id WHERE d.id=? AND d.status='pending'",[$did]);
            if (!$dep) continue;
            $res = apiPost('/api/balance/deposit',['login'=>(int)$dep->mt5_login,'amount'=>(float)$dep->amount,'comment'=>"Deposit #{$dep->id}"]);
            if ($res['success']??false) {
                dbAffect("UPDATE crm_deposits SET status='approved',processed_by=?,processed_at=NOW(),deal_id=? WHERE id=?",
                    [$admin->id,$res['dealId']??0,$did]);
                notify('client',(int)$dep->client_id,'Deposit Approved','Your deposit of $'.number_format($dep->amount,2).' has been approved.');
                logClientEvent((int)$dep->client_id,'DEPOSIT_APPROVED',"Bulk approval by admin {$admin->name}",$admin->id);
                // MLM: propagate deposit
                try {
                    if (!defined('RUNNING_CRON')) define('RUNNING_CRON', true);
                    require_once dirname(__DIR__).'/mlm/bootstrap.php';
                    CrmBridgeService::processCrmDeposit((int)$dep->client_id, (float)$dep->amount, $did, 'copy_trading');
                    LevelAdvancementService::checkAfterTransaction((int)$dep->client_id);
                } catch (\Throwable $_mlmEx) { error_log('[MLM Bridge] bulk deposit #'.$did.': '.$_mlmEx->getMessage()); }
                // ── PrimeX Rank System: rank deposit hook ──
                try {
                    $pxCrmClientId = (int)$dep->client_id; $pxDepositAmount = (float)$dep->amount;
                    require_once dirname(__DIR__).'/primex/hooks/on_rank_deposit.php';
                } catch (\Throwable $_pxEx) { error_log('[PrimeX] bulk deposit #'.$did.': '.$_pxEx->getMessage()); }
                $ok++;
            } else { $fail++; }
        }
        $msg="Bulk approval: $ok approved, $fail failed."; $msgType=$fail?'warning':'success';
        audit($admin->id,$admin->name,'BULK_DEPOSIT_APPROVE','deposit',0,"$ok approved, $fail failed");
    }
}

// Filters
$status = $_GET['status']??'pending';
$search = trim($_GET['q']??'');
$depId  = (int)($_GET['id']??0);
$page   = max(1,(int)($_GET['p']??1));
$perPage= 25;

$where = 'WHERE 1=1';
$params= [];
if ($status && $status!=='all') { $where.=' AND d.status=?'; $params[]=$status; }
if ($depId)  { $where.=' AND d.id=?'; $params[]=$depId; }
if ($search) { $where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR d.reference LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s]); }

$sort     = $_GET['sort'] ?? 'date';
$dir      = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$dSorts   = ['id'=>'d.id','date'=>'d.created_at','amount'=>'d.amount','client'=>'c.first_name','status'=>'d.status'];
$dSortCol = $dSorts[$sort] ?? 'd.created_at';
$total    = dbCount("SELECT COUNT(*) FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id $where",$params);
$deposits = dbRows("SELECT d.*,c.first_name,c.last_name,c.email FROM crm_deposits d LEFT JOIN crm_clients c ON c.id=d.client_id $where ORDER BY $dSortCol $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages    = max(1,ceil($total/$perPage));

$statusCounts = [];
foreach(['pending','approved','rejected'] as $s)
    $statusCounts[$s] = dbCount("SELECT COUNT(*) FROM crm_deposits WHERE status=?",[$s]);
$restoredCount = (int)dbCount("SELECT COUNT(*) FROM crm_deposits WHERE notes LIKE 'Restored from MT5%'");
$restoredAmount = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE notes LIKE 'Restored from MT5%'");

$pageTitle = 'Deposits'; $pageSection = 'deposits';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-download"></i>Deposit Requests</h1></div>
</div>

<div class="summary-strip">
  <a href="?status=pending"  class="<?= $status=='pending'  ?'active':'' ?>">Pending <span class="badge badge-orange"><?= $statusCounts['pending'] ?></span></a>
  <a href="?status=approved" class="<?= $status=='approved' ?'active':'' ?>">Approved <span class="badge badge-green"><?= $statusCounts['approved'] ?></span></a>
  <a href="?status=rejected" class="<?= $status=='rejected' ?'active':'' ?>">Rejected <span class="badge badge-red"><?= $statusCounts['rejected'] ?></span></a>
  <a href="?status=all"      class="<?= $status=='all'      ?'active':'' ?>">All</a>
  <?php if($restoredCount): ?><a href="?status=all&q=Deal+%23" class="" style="margin-left:auto"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored <span class="badge badge-orange"><?= $restoredCount ?></span> <span style="font-size:11px;color:var(--fg2)">(<?= money($restoredAmount) ?>)</span></a><?php endif; ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Bulk approve form lives outside the table to keep valid HTML -->
<form method="post" id="bulk-form"><?= csrf_field() ?><input type="hidden" name="action" value="bulk_approve"></form>
<!-- Single approve form -->
<form id="approve-form" method="post" style="display:none"><?= csrf_field() ?><input type="hidden" name="dep_id" id="approve-dep-id"><input type="hidden" name="action" value="approve"></form>

<div class="card">
  <div class="card-header" style="gap:10px;flex-wrap:wrap">
    <h2><i class="fa-solid fa-list"></i><?= $total ?> records</h2>
    <form method="get" style="display:flex;gap:8px;flex:1;max-width:460px">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="number" name="id" class="form-control" placeholder="ID" style="width:76px;flex-shrink:0" value="<?= $depId ?: '' ?>">
      <input type="text" name="q" class="form-control" placeholder="Search client / referenceâ€¦" value="<?= e($search) ?>">
      <button type="submit" class="btn btn-primary">Go</button>
    </form>
    <?php if($status==='pending' && $deposits): ?>
    <button onclick="selectAll()" class="btn btn-sm btn-outline"><i class="fa-solid fa-check-double"></i> Select All</button>
    <button onclick="bulkApprove()" class="btn btn-sm btn-primary"><i class="fa-solid fa-bolt"></i> Approve Selected</button>
    <?php endif; ?>
  </div>

  <?php if(!$deposits): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposit requests found.</p></div><?php else: ?>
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
      <?php thDep('ID','id',$sort,$dir,$_GET,'style="min-width:64px;width:64px"') ?>
      <?php thDep('Date','date',$sort,$dir,$_GET) ?>
      <?php thDep('Client','client',$sort,$dir,$_GET) ?>
      <th>MT5</th>
      <?php thDep('Amount','amount',$sort,$dir,$_GET) ?>
      <th>Method</th><th>Reference</th><th>Proof</th>
      <?php thDep('Status','status',$sort,$dir,$_GET) ?>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($deposits as $d): ?>
    <tr>
      <?php if($status==='pending'): ?><td><input type="checkbox" name="sel[]" value="<?= $d->id ?>" class="dep-chk" form="bulk-form"></td><?php endif; ?>
      <td><?= $d->id ?></td>
      <td style="font-size:12px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i',strtotime($d->created_at)) ?></td>
      <td>
        <a href="client_view.php?id=<?= $d->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($d->first_name.' '.$d->last_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($d->email??'') ?></div>
      </td>
      <td><code><?= $d->mt5_login ?></code></td>
      <td class="text-green" style="font-weight:700">
        <?= money($d->amount) ?>
        <?php
          $inrAmt = null; $inrRate = null;
          $notesTxt = (string)($d->notes ?? '');
          if ($notesTxt !== '' && preg_match('/INR deposit:\s*([0-9,]+(?:\.[0-9]+)?)\s*INR\s*@\s*rate\s*([0-9]+(?:\.[0-9]+)?)/i', $notesTxt, $m)) {
              $inrAmt = (float)str_replace(',', '', $m[1]);
              $inrRate = (float)$m[2];
          }
        ?>
        <?php if ($inrAmt !== null && $inrRate !== null): ?>
          <div style="font-size:11px;color:var(--fg2);font-weight:500">$<?= number_format($inrAmt,2) ?> @ <?= number_format($inrRate,4) ?></div>
        <?php endif; ?>
      </td>
      <td style="font-size:12px"><?= e($d->method??'—') ?>
        <?php if(str_starts_with($d->notes ?? '', 'Restored from MT5')): ?><div style="font-size:10px;margin-top:2px"><span class="badge badge-orange" title="<?= e($d->notes) ?>"><i class="fa-solid fa-clock-rotate-left"></i> MT5 Restored</span></div><?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($d->reference??'') ?></td>
      <td>
        <?php if($d->receipt_file): ?>
        <a onclick="viewReceipt('<?= UPLOAD_URL.'receipts/'.e($d->receipt_file) ?>')" href="javascript:void(0)" class="btn btn-xs btn-outline" title="View receipt"><i class="fa-solid fa-image"></i></a>
        <?php else: ?><span style="color:var(--fg2);font-size:11px"> - </span><?php endif; ?>
      </td>
      <td><?= badge($d->status) ?></td>
      <td style="white-space:nowrap">
        <?php if($d->status==='pending'): ?>
        <button onclick="quickApprove(<?= $d->id ?>)" class="btn btn-xs btn-success" title="Approve"><i class="fa-solid fa-check"></i></button>
        <button onclick="openReject(<?= $d->id ?>)" class="btn btn-xs btn-danger" title="Reject"><i class="fa-solid fa-xmark"></i></button>
        <?php endif; ?>
        <?php if($d->admin_notes): ?><span title="<?= e($d->admin_notes) ?>" style="cursor:help;color:var(--fg2)"><i class="fa-solid fa-note-sticky"></i></span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <!-- Pagination -->
  <?php if($pages>1): ?>
  <div class="pg">
    <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
    <a href="?status=<?= e($status) ?>&q=<?= urlencode($search) ?>&id=<?= $depId ?: '' ?>&sort=<?= e($sort) ?>&dir=<?= strtolower($dir) ?>&p=<?= $i ?>" class="pg-btn <?= $i==$page?'active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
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
<div class="modal" style="max-width:700px">
  <div class="modal-header"><h3><i class="fa-solid fa-image"></i>Payment Receipt</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">âœ•</button></div>
  <div style="text-align:center;padding:12px">
    <img id="receipt-img" src="" style="max-width:100%;max-height:70vh;border-radius:8px;display:none" alt="Receipt">
    <iframe id="receipt-pdf" src="" style="width:100%;height:70vh;border:none;display:none;border-radius:8px"></iframe>
  </div>
</div></div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function quickApprove(id){
  if(!confirm('Approve this deposit? This will credit the MT5 account.')) return;
  document.getElementById('approve-dep-id').value=id;
  document.getElementById('approve-form').submit();
}
function openReject(id){document.getElementById('reject-dep-id').value=id;document.getElementById('reject-modal').classList.add('open');}

function viewReceipt(url){
  const modal=document.getElementById('receipt-modal');
  const img=document.getElementById('receipt-img');
  const pdf=document.getElementById('receipt-pdf');
  img.style.display='none'; pdf.style.display='none';
  if(url.match(/\.(pdf)$/i)){pdf.src=url;pdf.style.display='';}
  else{img.src=url;img.style.display='';}
  modal.classList.add('open');
}

function toggleAll(chk){document.querySelectorAll('.dep-chk').forEach(c=>c.checked=chk.checked);}
function selectAll(){document.querySelectorAll('.dep-chk').forEach(c=>c.checked=true);document.getElementById('chk-all').checked=true;}

function bulkApprove(){
  const checked = [...document.querySelectorAll('.dep-chk:checked')];
  if(!checked.length){alert('Select at least one deposit.');return;}
  if(!confirm(`Approve ${checked.length} selected deposit(s)? This will credit the MT5 accounts.`)) return;
  document.getElementById('bulk-form').submit();
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
