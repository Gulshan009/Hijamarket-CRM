<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Dashboard';
$pageSection = 'index';

// KPI stats
$totalUsers       = (int)mlmVal("SELECT COUNT(*) FROM mlm_users");
$activeUsers      = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE status='active'");
$totalInvested    = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE status IN ('completed','locked')");
$totalCommissions = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions");
$pendingPayouts   = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE status='pending'");
$pendingWithdraws = (int)mlmVal("SELECT COUNT(*) FROM mlm_withdrawals WHERE status='pending'");
$pendingInvests   = (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE status='pending'");
$pendingCashback  = CashbackCalculator::getPendingTotal();
$recentUsers      = mlmRows("SELECT * FROM mlm_users ORDER BY created_at DESC LIMIT 8");
$recentTxns       = mlmRows("SELECT t.*, u.first_name, u.last_name FROM mlm_transactions t JOIN mlm_users u ON u.id=t.user_id ORDER BY t.created_at DESC LIMIT 8");
$levelDist        = mlmRows("SELECT current_level, COUNT(*) as cnt FROM mlm_users GROUP BY current_level ORDER BY current_level");

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>MLM Dashboard</h1><p>System overview and key metrics</p></div>
  <div style="display:flex;gap:8px">
    <form method="POST" action="cashback_release.php">
      <?=csrf_field()?><input type="hidden" name="quick_release" value="1">
      <button type="button" onclick="window.location='cashback_release.php'" class="btn btn-primary btn-sm">
        <i class="fa fa-circle-dollar-to-slot"></i> Release Cashback
      </button>
    </form>
  </div>
</div>

<div class="stat-grid">
  <div class="stat-card accent"><div class="label">Total Users</div><div class="value"><?=$totalUsers?></div><div class="sub"><?=$activeUsers?> active</div></div>
  <div class="stat-card green"><div class="label">Total Invested</div><div class="value"><?=money($totalInvested)?></div><div class="sub">All services</div></div>
  <div class="stat-card"><div class="label">Commission Pool</div><div class="value"><?=money($totalCommissions)?></div><div class="sub"><?=money($pendingPayouts)?> pending</div></div>
  <div class="stat-card" style="border-color:rgba(251,191,36,.2)"><div class="label">Pending Cashback</div><div class="value" style="color:var(--ora)"><?=money($pendingCashback)?></div><div class="sub">This month estimate</div></div>
  <div class="stat-card" style="border-color:rgba(248,113,113,.2)"><div class="label">Pending Withdrawals</div><div class="value" style="color:var(--red)"><?=$pendingWithdraws?></div><div class="sub"><a href="withdrawals.php" style="color:var(--red);font-size:11px">Process →</a></div></div>  <?php if($pendingInvests): ?>
  <div class="stat-card" style="border-color:rgba(245,158,11,.4);background:rgba(245,158,11,.05)"><div class="label">Pending Investments</div><div class="value" style="color:#f59e0b"><?=$pendingInvests?></div><div class="sub"><a href="transactions.php?status=pending" style="color:#f59e0b;font-size:11px">Review &rarr;</a></div></div>
  <?php endif; ?></div>

<!-- Level Distribution -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:20px;margin-bottom:20px">
<div class="card">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-layer-group" style="color:var(--acc)"></i> Level Distribution</h3>
  <?php foreach($levelDist as $ld): ?>
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px">
    <span style="font-size:12px;color:var(--fg2);width:50px">Level <?=(int)$ld->current_level?></span>
    <div style="flex:1;height:6px;background:rgba(255,255,255,.06);border-radius:4px;overflow:hidden">
      <div style="width:<?=min(100,round((int)$ld->cnt/$totalUsers*100,1))?>%;height:100%;background:var(--acc);border-radius:4px"></div>
    </div>
    <span style="font-size:12px;font-weight:600;width:30px;text-align:right"><?=(int)$ld->cnt?></span>
  </div>
  <?php endforeach; ?>
</div>

<!-- Recent Users -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Recent Registrations</h3><a href="users.php" class="btn btn-sm" style="background:rgba(255,255,255,.06)">View All</a></div>
  <table>
    <thead><tr><th>Name</th><th>Level</th><th>Joined</th></tr></thead>
    <tbody>
    <?php foreach($recentUsers as $u): ?>
    <tr>
      <td><div style="font-weight:500;font-size:13px"><?=e($u->first_name.' '.$u->last_name)?></div>
          <div style="font-size:11px;color:var(--fg3)"><?=e($u->email)?></div></td>
      <td><span class="badge badge-info">L<?=(int)$u->current_level?></span></td>
      <td style="color:var(--fg2);font-size:12px"><?=ago($u->created_at)?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
</div>

<!-- Recent Transactions -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Recent Transactions</h3><a href="transactions.php" class="btn btn-sm" style="background:rgba(255,255,255,.06)">View All</a></div>
  <table>
    <thead><tr><th>User</th><th>Service</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($recentTxns as $t): ?>
    <tr>
      <td><?=e($t->first_name.' '.$t->last_name)?></td>
      <td><span class="badge badge-info"><?=e(ucwords(str_replace('_',' ',$t->service_type)))?></span></td>
      <td style="font-weight:600"><?=money((float)$t->amount)?></td>
      <td><?=badge($t->status)?></td>
      <td style="color:var(--fg2)"><?=ago($t->created_at)?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
