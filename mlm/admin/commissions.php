<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Commissions';
$pageSection = 'commissions';
$ok = $err = '';

// Bulk mark paid
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $ids = array_filter(array_map('intval', $_POST['ids'] ?? []));
    if ($ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $affected = mlmAffect("UPDATE mlm_commissions SET status='paid', paid_at=NOW() WHERE id IN ($placeholders) AND status='pending'", $ids);
        // Wallet was already credited by income calculators at commission creation time — no double-credit
        AuditLogger::log('bulk_pay_commissions','mlm_commissions',null,null,['ids'=>$ids,'count'=>$affected]);
        $ok = "{$affected} commissions marked as paid.";
    }
}

$type   = $_GET['type'] ?? '';
$status = $_GET['status'] ?? 'pending';
$q      = trim($_GET['q'] ?? '');
$page   = max(1,(int)($_GET['p'] ?? 1));
$limit  = 40;
$offset = ($page-1)*$limit;

$validTypes   = ['direct','level','booster','matching','cashback',''];
$validStatuses = ['pending','paid','cancelled','all'];
if (!in_array($type,$validTypes)) $type='';
if (!in_array($status,$validStatuses)) $status='pending';

$conds  = ['1=1'];
$params = [];
if ($type) { $conds[]="c.type=?"; $params[]=$type; }
if ($status!=='all') { $conds[]="c.status=?"; $params[]=$status; }
if ($q) { $conds[]="(CONCAT(u.first_name,' ',u.last_name) LIKE ? OR u.email LIKE ?)"; $qp="%$q%"; array_push($params,$qp,$qp); }

$where = implode(' AND ',$conds);
$total = (int)mlmVal("SELECT COUNT(*) FROM mlm_commissions c LEFT JOIN mlm_users u ON u.id=c.user_id WHERE $where", $params);
$pages = max(1,ceil($total/$limit));

$comms = mlmRows("
    SELECT c.*, CONCAT(u.first_name,' ',u.last_name) AS full_name, u.email
    FROM mlm_commissions c
    LEFT JOIN mlm_users u ON u.id = c.user_id
    WHERE $where ORDER BY c.created_at DESC
    LIMIT $limit OFFSET $offset
", $params);

$summary = mlmRows("SELECT type AS commission_type, status, COUNT(*) cnt, SUM(amount) total FROM mlm_commissions GROUP BY type, status");
$sumByType = [];
foreach ($summary as $s) {
    $sumByType[$s->commission_type][$s->status] = ['cnt'=>(int)$s->cnt,'total'=>(float)$s->total];
}

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Commissions</h1><p>Review and pay pending commission records</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>

<!-- Summary Cards -->
<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px">
  <?php foreach(['direct','level','booster','matching','cashback'] as $t): ?>
  <div class="stat-card" style="min-width:140px">
    <div class="label"><?=ucfirst($t)?></div>
    <div class="value" style="font-size:16px;color:var(--green)">
      $<?=number_format($sumByType[$t]['paid']['total']??0,2)?>
    </div>
    <div style="font-size:11px;color:var(--ora)">
      Pending: $<?=number_format($sumByType[$t]['pending']['total']??0,2)?>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- Filters -->
<form method="GET" style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap">
  <select name="type" class="form-control" style="width:150px">
    <option value="">All Types</option>
    <?php foreach(['direct','level','booster','matching','cashback'] as $t): ?>
    <option value="<?=$t?>" <?=$type===$t?'selected':''?>><?=ucfirst($t)?></option>
    <?php endforeach; ?>
  </select>
  <select name="status" class="form-control" style="width:130px">
    <?php foreach(['pending'=>'Pending','paid'=>'Paid','cancelled'=>'Cancelled','all'=>'All Status'] as $s=>$l): ?>
    <option value="<?=$s?>" <?=$status===$s?'selected':''?>><?=$l?></option>
    <?php endforeach; ?>
  </select>
  <input type="text" name="q" class="form-control" style="width:220px" placeholder="Name or email..." value="<?=e($q)?>">
  <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i></button>
  <?php if($q||$type||$status!=='pending'):?><a href="commissions.php" class="btn btn-secondary">Clear</a><?php endif; ?>
</form>

<form method="POST" id="payForm">
  <?=csrf_field()?>
  <div class="tbl-wrap">
    <div class="tbl-head">
      <h3><?=number_format($total)?> records</h3>
      <?php if($status==='pending'): ?>
      <div style="display:flex;align-items:center;gap:10px">
        <span id="selCounter" style="display:none;font-size:12px;padding:5px 12px;background:rgba(34,197,94,.1);border:1px solid rgba(34,197,94,.25);border-radius:20px;color:var(--green);font-weight:600"></span>
        <button type="submit" class="btn btn-success btn-sm" id="payBtn" disabled onclick="return confirmBulkPay()">
          <i class="fa fa-check"></i> Mark Selected Paid
        </button>
      </div>
      <?php endif; ?>
    </div>
    <table>
      <?php if($status==='pending'): ?><colgroup><col style="width:30px"></colgroup><?php endif; ?>
      <thead><tr><?php if($status==='pending'):?><th><input type="checkbox" id="selAll"></th><?php endif; ?><th>User</th><th>Type</th><th>Amount</th><th>Level/Source</th><th>Txn</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
      <?php if(empty($comms)):?>
      <tr><td colspan="8" style="text-align:center;color:var(--fg2);padding:30px">No commissions found.</td></tr>
      <?php else: foreach ($comms as $c): ?>
      <tr>
        <?php if($status==='pending'): ?>
        <td><input type="checkbox" name="ids[]" value="<?=$c->id?>" class="row-cb"></td>
        <?php endif; ?>
        <td><a href="user_view.php?id=<?=$c->user_id?>" style="color:var(--acc)"><?=e($c->full_name)?></a><br><small style="color:var(--fg2)"><?=e($c->email)?></small></td>
        <td><?php $tc=['direct'=>'primary','level'=>'info','booster'=>'orange','matching'=>'secondary','cashback'=>'success'];
              echo badge(ucfirst($c->type),$tc[$c->type]??'secondary'); ?></td>
        <td style="font-weight:700;color:var(--green)">$<?=number_format((float)$c->amount,2)?></td>
        <td style="font-size:12px;color:var(--fg2)"><?=e($c->notes ?? '—')?></td>
        <td><?=$c->transaction_id ? '<a href="transactions.php#'.$c->transaction_id.'" style="color:var(--acc)">#'.(int)$c->transaction_id.'</a>' : '—'?></td>
        <td><?php $sc=['pending'=>'warning','paid'=>'success','cancelled'=>'danger'];
               echo badge(ucfirst($c->status),$sc[$c->status]??'secondary'); ?></td>
        <td><?=ago($c->created_at)?></td>
      </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if($pages>1): ?>
    <div style="display:flex;gap:6px;padding:16px;justify-content:center;flex-wrap:wrap">
      <?php for($i=1;$i<=$pages;$i++): ?>
      <a href="?type=<?=urlencode($type)?>&status=<?=urlencode($status)?>&q=<?=urlencode($q)?>&p=<?=$i?>" class="badge <?=$i===$page?'badge-primary':'badge-secondary'?>" style="text-decoration:none;padding:6px 10px"><?=$i?></a>
      <?php endfor; ?>
    </div>
    <?php endif; ?>
  </div>
</form>
<script>
function updateSelCounter() {
    var cbs = document.querySelectorAll('.row-cb:checked');
    var total = 0;
    cbs.forEach(function(cb){
        var row = cb.closest('tr');
        var amtCell = row ? row.querySelector('td:nth-child(4)') : null;
        if (amtCell) total += parseFloat(amtCell.textContent.replace(/[^0-9.]/g,'')) || 0;
    });
    var counter = document.getElementById('selCounter');
    var btn = document.getElementById('payBtn');
    if (counter) {
        if (cbs.length > 0) {
            counter.textContent = cbs.length + ' selected — $' + total.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});
            counter.style.display = 'inline';
            if (btn) { btn.disabled = false; btn.title = ''; }
        } else {
            counter.style.display = 'none';
            if (btn) { btn.disabled = true; btn.title = 'Select at least one commission'; }
        }
    }
}
function confirmBulkPay() {
    var cbs = document.querySelectorAll('.row-cb:checked');
    if (cbs.length === 0) return false;
    var total = 0;
    cbs.forEach(function(cb){
        var row = cb.closest('tr');
        var amtCell = row ? row.querySelector('td:nth-child(4)') : null;
        if (amtCell) total += parseFloat(amtCell.textContent.replace(/[^0-9.]/g,'')) || 0;
    });
    return confirm('Mark ' + cbs.length + ' commission' + (cbs.length===1?'':'s') + ' ($' + total.toFixed(2) + ' total) as paid?\n\nNote: wallets were already credited at commission creation time \u2014 this only updates the status record.');
}
document.getElementById('selAll')?.addEventListener('change',function(){
  document.querySelectorAll('.row-cb').forEach(c=>c.checked=this.checked);
  updateSelCounter();
});
document.querySelectorAll('.row-cb').forEach(function(cb){
    cb.addEventListener('change', updateSelCounter);
});
</script>
<?php include __DIR__.'/_layout_end.php'; ?>
