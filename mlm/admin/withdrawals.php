<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Withdrawals';
$pageSection = 'withdrawals';
$ok = $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $wid    = (int)($_POST['wid'] ?? 0);
    $action = $_POST['action'] ?? '';
    $note   = trim($_POST['admin_note'] ?? '');
    $w      = mlmRow("SELECT w.*,CONCAT(u.first_name,' ',u.last_name) AS full_name,u.email,u.wallet_balance FROM mlm_withdrawals w LEFT JOIN mlm_users u ON u.id=w.user_id WHERE w.id=?", [$wid]);

    if ($w && $w->status === 'pending') {
        if ($action === 'approve') {
            mlmAffect("UPDATE mlm_withdrawals SET status='approved', admin_notes=?, processed_at=NOW() WHERE id=?", [$note, $wid]);
            mlmNotify($w->user_id, 'Withdrawal Approved', "Your withdrawal of $".(float)$w->amount." has been approved.");
            AuditLogger::log('approve_withdrawal','mlm_withdrawals',$wid,(array)$w,['status'=>'approved','note'=>$note]);
            $ok = 'Withdrawal approved.';
        } elseif ($action === 'reject') {
            // Refund wallet
            mlmAffect("UPDATE mlm_users SET wallet_balance = wallet_balance + ? WHERE id=?", [(float)$w->amount, $w->user_id]);
            mlmAffect("UPDATE mlm_withdrawals SET status='rejected', admin_notes=?, processed_at=NOW() WHERE id=?", [$note, $wid]);
            mlmNotify($w->user_id, 'Withdrawal Rejected', "Your withdrawal of $".(float)$w->amount." was rejected. Funds returned to wallet. Note: {$note}");
            AuditLogger::log('reject_withdrawal','mlm_withdrawals',$wid,(array)$w,['status'=>'rejected','note'=>$note]);
            $ok = 'Withdrawal rejected and funds refunded.';
        } elseif ($action === 'paid') {
            mlmAffect("UPDATE mlm_withdrawals SET status='processing', admin_notes=?, processed_at=NOW() WHERE id=?", [$note, $wid]);
            mlmNotify($w->user_id, 'Withdrawal Paid', "Your withdrawal of $".(float)$w->amount." has been paid.");
            AuditLogger::log('mark_paid_withdrawal','mlm_withdrawals',$wid,(array)$w,['status'=>'processing','note'=>$note]);
            $ok = 'Withdrawal marked as paid.';

            // ── MT5 Profit: sync from MT5 to get authoritative deposit/withdrawal data, then check 2x cap ──
            if ($w->type === 'mt5_profit' && $w->mt5_account_id) {
                // Sync the account from MT5 to capture the withdrawal in deal history
                MT5SyncService::syncAccount((int)$w->mt5_account_id);

                // Re-fetch account with synced values
                $mt5 = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=? AND status='active'", [(int)$w->mt5_account_id]);
                if ($mt5) {
                    $capDep = (float)($mt5->mt5_total_deposits ?: $mt5->initial_deposit);
                    $capWd  = (float)($mt5->mt5_total_withdrawals ?: $mt5->total_withdrawn);
                    $isRF   = ($mt5->service_type ?? 'copy_trading') === 'robofund';

                    // Copy Trading: auto-deactivate at 2x cap
                    if (!$isRF && $capWd >= ($capDep * 2.0 - 0.01)) {
                        mlmAffect("UPDATE mlm_mt5_accounts SET status='closed' WHERE id=?", [(int)$w->mt5_account_id]);
                        if ($mt5->transaction_id) {
                            mlmAffect(
                                "UPDATE mlm_transactions SET status='matured' WHERE id=? AND service_type='copy_trading'",
                                [(int)$mt5->transaction_id]
                            );
                        }
                        mlmNotify((int)$w->user_id, 'Copy Trading Account Deactivated 🔒',
                            'MT5 account #'.(int)$mt5->mt5_login.' has reached the 2× withdrawal limit ('
                            .money($capDep * 2).') and has been deactivated. '
                            .'Invest more in Copy Trading on the same MT5 account to reactivate it.',
                            'warning', MLM_USER_URL.'/my_investments.php');
                        $ok .= ' MT5 #'.(int)$mt5->mt5_login.' reached 2× limit — account deactivated.';
                        AuditLogger::log('ct_account_deactivated','mlm_mt5_accounts',(int)$w->mt5_account_id,
                            ['status'=>'active'],['status'=>'closed','reason'=>'2x withdrawal cap','by'=>$admin->name]);
                    }
                }
            }
        }
    }
}

$status = $_GET['status'] ?? 'pending';
$page   = max(1,(int)($_GET['p'] ?? 1));
$limit  = 30;
$offset = ($page - 1) * $limit;

$validStatuses = ['pending','approved','processing','rejected','all'];
if (!in_array($status, $validStatuses)) $status = 'pending';

$where = $status !== 'all' ? 'WHERE w.status=?' : '';
$whereParams = $status !== 'all' ? [$status] : [];
$total = (int)mlmVal("SELECT COUNT(*) FROM mlm_withdrawals w $where", $whereParams);
$pages = max(1, ceil($total / $limit));

$withdrawals = mlmRows("
    SELECT w.*, CONCAT(u.first_name,' ',u.last_name) AS full_name, u.email
    FROM mlm_withdrawals w
    LEFT JOIN mlm_users u ON u.id = w.user_id
    $where ORDER BY w.created_at DESC
    LIMIT $limit OFFSET $offset
", $whereParams);

$stats = mlmRow("SELECT
    SUM(CASE WHEN status='pending' THEN 1 ELSE 0 END) pending,
    SUM(CASE WHEN status='approved' THEN 1 ELSE 0 END) approved,
    SUM(CASE WHEN status='processing' THEN amount ELSE 0 END) total_paid
    FROM mlm_withdrawals");

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Withdrawals</h1><p>Review and process user withdrawal requests</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:16px;margin-bottom:20px">
  <div class="stat-card"><div class="label">Pending</div><div class="value" style="color:var(--ora)"><?=(int)($stats->pending??0)?></div></div>
  <div class="stat-card"><div class="label">Approved (awaiting payment)</div><div class="value" style="color:var(--green)"><?=(int)($stats->approved??0)?></div></div>
  <div class="stat-card"><div class="label">Total Paid</div><div class="value">$<?=number_format((float)($stats->total_paid??0),2)?></div></div>
</div>

<!-- Status Tabs -->
<div style="display:flex;gap:6px;margin-bottom:16px;flex-wrap:wrap">
  <?php foreach(['pending'=>'Pending','approved'=>'Approved','processing'=>'Paid','rejected'=>'Rejected','all'=>'All'] as $s=>$l): ?>
  <a href="?status=<?=$s?>" class="badge <?=$status===$s?'badge-primary':'badge-secondary'?>" style="text-decoration:none;padding:6px 14px;font-size:13px"><?=$l?></a>
  <?php endforeach; ?>
</div>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>#</th><th>User</th><th>Amount</th><th>Type</th><th>Method</th><th>Status</th><th>Requested</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if(empty($withdrawals)):?>
    <tr><td colspan="8" style="text-align:center;color:var(--fg2);padding:30px">No withdrawals found.</td></tr>
    <?php else: foreach ($withdrawals as $w): ?>
    <tr>
      <td style="color:var(--fg2)">#<?=$w->id?></td>
      <td><strong><?=e($w->full_name)?></strong><br><small style="color:var(--fg2)"><?=e($w->email)?></small></td>
      <td style="font-weight:700;color:var(--acc)">$<?=number_format((float)$w->amount,2)?></td>
      <td><?=badge(ucfirst(str_replace('_',' ',$w->type ?? 'wallet')),'secondary')?></td>
      <td><?=e($w->payment_details ?? 'N/A')?></td>
      <td><?php
        $map=['pending'=>'warning','approved'=>'info','processing'=>'success','rejected'=>'danger'];
        $wlabel = $w->status==='processing' ? 'Paid' : ucfirst($w->status);
        echo badge($wlabel, $map[$w->status]??'secondary');
      ?></td>
      <td><?=ago($w->created_at)?></td>
      <td>
        <?php if($w->status==='pending'): ?>
        <button class="btn btn-success btn-sm" onclick="openAction(<?=$w->id?>,'approve','<?=addslashes(e($w->full_name))?>',<?=(float)$w->amount?>,'<?=addslashes(str_replace('_',' ',ucfirst($w->type??'commission')))?>')"><i class="fa fa-check"></i></button>
        <button class="btn btn-danger btn-sm" onclick="openAction(<?=$w->id?>,'reject','<?=addslashes(e($w->full_name))?>',<?=(float)$w->amount?>,'<?=addslashes(str_replace('_',' ',ucfirst($w->type??'commission')))?>')"><i class="fa fa-times"></i></button>
        <?php elseif($w->status==='approved'): ?>
        <button class="btn btn-primary btn-sm" onclick="openAction(<?=$w->id?>,'paid','<?=addslashes(e($w->full_name))?>',<?=(float)$w->amount?>,'<?=addslashes(str_replace('_',' ',ucfirst($w->type??'commission')))?>')"><i class="fa fa-money"></i> Mark Paid</button>
        <?php else: ?>
        <span style="color:var(--fg2);font-size:12px"><?=e($w->admin_notes ? substr($w->admin_notes,0,30) : '—')?></span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  <?php if($pages>1): ?>
  <div style="display:flex;gap:6px;padding:16px;justify-content:center">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?status=<?=$status?>&p=<?=$i?>" class="badge <?=$i===$page?'badge-primary':'badge-secondary'?>" style="text-decoration:none;padding:6px 10px"><?=$i?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Action Modal -->
<div id="actionModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center">
  <div class="card" style="width:400px;position:relative">
    <h3 id="modalTitle" style="font-size:15px;font-weight:600;margin-bottom:14px"></h3>
    <div id="modalSummary"></div>
    <form method="POST" id="actionForm">
      <?=csrf_field()?>
      <input type="hidden" name="wid" id="modalWid">
      <input type="hidden" name="action" id="modalAction">
      <div class="form-group">
        <label>Admin Note (optional)</label>
        <textarea name="admin_note" class="form-control" rows="3" placeholder="Reason or reference..."></textarea>
      </div>
      <div style="display:flex;gap:8px">
        <button type="submit" id="modalSubmit" class="btn btn-primary" style="flex:1">Confirm</button>
        <button type="button" class="btn btn-secondary" onclick="closeModal()">Cancel</button>
      </div>
    </form>
  </div>
</div>
<script>
function openAction(wid, action, userName, amount, wType) {
  var titles  = {approve:'Approve Withdrawal',reject:'Reject & Refund',paid:'Mark as Paid'};
  var colors  = {approve:'btn-success',reject:'btn-danger',paid:'btn-primary'};
  var icons   = {approve:'fa-check',reject:'fa-times',paid:'fa-money'};

  // Populate summary panel
  var summaryHtml = '';
  if (userName || amount) {
    var fmtAmt = amount ? '$'+parseFloat(amount).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2}) : '';
    var actionNote = '';
    if (action === 'reject') actionNote = '<div style="background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.2);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--fg2)"><i class="fa fa-rotate-left" style="color:#ef4444"></i> The withdrawn amount will be <strong>refunded</strong> back to the user&rsquo;s MLM wallet automatically.</div>';
    if (action === 'paid') actionNote = '<div style="background:rgba(34,197,94,.07);border:1px solid rgba(34,197,94,.2);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--fg2)"><i class="fa fa-circle-check" style="color:var(--green)"></i> Mark that payment has been sent to the user. For <strong>MT5 Profit</strong> type, the 2&times; cap is checked and account may be auto-deactivated.</div>';
    summaryHtml = '<div style="background:var(--bg2);border-radius:10px;padding:12px;margin-bottom:14px;display:grid;grid-template-columns:1fr 1fr;gap:8px;font-size:13px">'
      +'<div><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">User</div><strong>'+userName+'</strong></div>'
      +'<div><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">Type</div><span>'+wType+'</span></div>'
      +'<div style="grid-column:1/-1"><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">Amount</div><span style="color:var(--acc);font-size:20px;font-weight:700">'+fmtAmt+'</span></div>'
      +'</div>'
      + actionNote;
  }
  document.getElementById('modalSummary').innerHTML = summaryHtml;

  document.getElementById('modalWid').value = wid;
  document.getElementById('modalAction').value = action;
  document.getElementById('modalTitle').textContent = titles[action];
  var s = document.getElementById('modalSubmit');
  s.className = 'btn '+colors[action];
  s.innerHTML = '<i class="fa '+icons[action]+'"></i> Confirm';
  document.getElementById('actionModal').style.display = 'flex';
}
function closeModal() { document.getElementById('actionModal').style.display='none'; }
document.getElementById('actionModal').addEventListener('click',function(e){if(e.target===this)closeModal();});
</script>
<?php include __DIR__.'/_layout_end.php'; ?>
