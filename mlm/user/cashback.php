<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Cashback History';
$pageSection = 'cashback';

$rows = mlmRows(
    "SELECT r.*, t.service_type, t.amount as invested_amount FROM mlm_cashback_releases r
     JOIN mlm_transactions t ON t.id=r.transaction_id
     WHERE r.user_id=? ORDER BY r.created_at DESC",
    [(int)$user->id]
);
$totalCashback = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_cashback_releases WHERE user_id=?", [(int)$user->id]);
$pendingCap = mlmRows(
    "SELECT t.service_type, t.amount, t.total_cashback_paid,
            (t.amount - t.total_cashback_paid) as remaining
     FROM mlm_transactions t
     WHERE t.user_id=? AND t.status IN ('completed','locked') AND t.service_type IN ('solar','property','fixed_deposit')
       AND t.total_cashback_paid < t.amount",
    [(int)$user->id]
);

include __DIR__.'/_layout.php';
?>
<div class="page-header"><div><h1>Cashback History</h1><p>Monthly cashback releases from your investments</p></div></div>

<div class="stat-grid">
  <div class="stat-card accent"><div class="label">Total Cashback Earned</div><div class="value"><?=money($totalCashback)?></div></div>
  <div class="stat-card"><div class="label">Active Investments</div><div class="value"><?=count($pendingCap)?></div><div class="sub">With remaining cashback</div></div>
</div>

<?php if($pendingCap): ?>
<div class="card" style="margin-bottom:20px">
  <h3 style="font-size:14px;font-weight:600;margin-bottom:12px"><i class="fa fa-hourglass-half" style="color:var(--ora)"></i> Remaining Cashback Capacity</h3>
  <table><thead><tr><th>Service</th><th>Invested</th><th>Cashback Paid</th><th>Remaining Cap</th><th>% Paid</th></tr></thead><tbody>
  <?php foreach($pendingCap as $t): ?>
  <tr>
    <td><?=badge(ucwords(str_replace('_',' ',$t->service_type)))?></td>
    <td><?=money((float)$t->amount)?></td>
    <td><?=money((float)$t->total_cashback_paid)?></td>
    <td style="color:var(--green)"><?=money((float)$t->remaining)?></td>
    <td>
      <?php $pct2=min(100,round((float)$t->total_cashback_paid/(float)$t->amount*100,1)); ?>
      <div style="display:flex;align-items:center;gap:8px">
        <div style="width:60px;height:5px;background:rgba(255,255,255,.06);border-radius:4px;overflow:hidden">
          <div style="width:<?=$pct2?>%;height:100%;background:var(--green)"></div>
        </div>
        <span style="font-size:12px;color:var(--fg2)"><?=$pct2?>%</span>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
</div>
<?php endif; ?>

<div class="tbl-wrap">
  <div class="tbl-head"><h3><i class="fa fa-clock-rotate-left"></i> Release History</h3></div>
  <table><thead><tr><th>Period</th><th>Service</th><th>Amount</th><th>Date</th></tr></thead>
  <tbody>
  <?php if($rows): ?>
  <?php foreach($rows as $r): ?>
  <tr>
    <td><?=e($r->release_year).'-'.str_pad((int)$r->release_month,2,'0',STR_PAD_LEFT)?></td>
    <td><span class="badge badge-info"><?=e(ucwords(str_replace('_',' ',$r->service_type)))?></span></td>
    <td style="color:var(--green);font-weight:600"><?=money((float)$r->amount)?></td>
    <td style="color:var(--fg2)"><?=date('d M Y',strtotime($r->created_at))?></td>
  </tr>
  <?php endforeach; ?>
  <?php else: ?>
  <tr><td colspan="4" style="text-align:center;padding:24px;color:var(--fg2)">No cashback releases yet.</td></tr>
  <?php endif; ?>
  </tbody></table>
</div>
<?php include __DIR__.'/_layout_end.php'; ?>
