<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Dashboard';
$pageSection = 'dashboard';

// ── Stats ──────────────────────────────────────────────────────────────────
$totalUsers        = (int) pxVal("SELECT COUNT(*) FROM rank_user_profiles");
$activeUsers       = (int) pxVal("SELECT COUNT(*) FROM rank_user_profiles WHERE is_active=1");
$pendingDist       = (int) pxVal("SELECT COUNT(*) FROM rank_profit_distributions WHERE status='pending'");
$totalDistributed  = (float)(pxVal("SELECT SUM(profit_amount) FROM rank_profit_distributions WHERE status='distributed'") ?: 0);
$totalPayouts      = (float)(pxVal("SELECT SUM(payout_amount) FROM rank_income_payouts") ?: 0);
$totalDirectComm   = (float)(pxVal("SELECT SUM(commission) FROM rank_direct_commissions") ?: 0);
$totalPendingWd    = (int) pxVal("SELECT COUNT(*) FROM rank_withdrawals WHERE status='pending'");

// Rank distribution
$rankDist = pxRows("SELECT current_rank, COUNT(*) AS cnt FROM rank_user_profiles GROUP BY current_rank ORDER BY current_rank ASC");

// Recent distributions
$recentDist = pxRows("SELECT d.*, u.first_name, u.last_name FROM rank_profit_distributions d
    JOIN rank_user_profiles u ON u.id=d.user_id
    ORDER BY d.created_at DESC LIMIT 8");

include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-gauge-high" style="color:var(--acc);margin-right:8px"></i>Dashboard</h1>
    <p>PrimeX Rank Management System — Overview</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if($pendingDist > 0): ?>
    <a href="<?=PX_ADMIN_URL?>/distributions.php?status=pending" class="btn btn-warning btn-sm">
      <i class="fa fa-clock"></i> <?=$pendingDist?> Pending
    </a>
    <?php endif; ?>
    <a href="<?=PX_ADMIN_URL?>/distributions.php" class="btn btn-primary btn-sm">
      <i class="fa fa-plus"></i> New Distribution
    </a>
  </div>
</div>

<!-- Stats -->
<div class="stat-grid">
  <div class="stat-card">
    <div class="label"><i class="fa fa-users"></i> Total Users</div>
    <div class="value"><?=$totalUsers?></div>
    <div class="sub"><?=$activeUsers?> active</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-clock"></i> Pending Distributions</div>
    <div class="value"><?=$pendingDist?></div>
    <div class="sub">Awaiting approval</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-circle-dollar-to-slot"></i> Total Distributed</div>
    <div class="value"><?=money($totalDistributed)?></div>
    <div class="sub">Profit processed</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-arrow-trend-up"></i> Rank Payouts Paid</div>
    <div class="value"><?=money($totalPayouts)?></div>
    <div class="sub">To upline members</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-handshake"></i> Direct Commissions</div>
    <div class="value"><?=money($totalDirectComm)?></div>
    <div class="sub">5% signup bonuses</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-money-bill-transfer"></i> Pending Withdrawals</div>
    <div class="value"><?=$totalPendingWd?></div>
    <div class="sub"><a href="<?=PX_ADMIN_URL?>/withdrawals.php?status=pending">View all</a></div>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:24px" class="two-col">
  <!-- Rank Distribution -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-crown" style="color:var(--acc)"></i> Rank Distribution</h3>
    <?php
    $rankLabels = [];
    foreach(pxRows("SELECT rank_level, label FROM rank_definitions ORDER BY rank_level") as $rd) {
        $rankLabels[$rd->rank_level] = $rd->label;
    }
    $hasAny = false;
    $unranked = (int)pxVal("SELECT COUNT(*) FROM rank_user_profiles WHERE current_rank=0");
    if($unranked > 0) { $hasAny = true; ?>
    <div style="display:flex;align-items:center;gap:10px;padding:7px 0;border-bottom:1px solid var(--bor)">
      <span class="badge badge-secondary">Unranked</span>
      <div style="flex:1;background:var(--bor);border-radius:4px;height:6px">
        <div style="width:<?=min(100,round($unranked/max(1,$totalUsers)*100))?>%;background:var(--fg3);height:6px;border-radius:4px"></div>
      </div>
      <span style="font-size:13px;font-weight:600;min-width:28px;text-align:right"><?=$unranked?></span>
    </div>
    <?php } ?>
    <?php foreach($rankDist as $r): if($r->current_rank == 0) continue; $hasAny=true;
      $label = $rankLabels[$r->current_rank] ?? ''; ?>
    <div style="display:flex;align-items:center;gap:10px;padding:7px 0;border-bottom:1px solid var(--bor)">
      <span class="badge badge-primary">Rank <?=e($r->current_rank)?> <?=$label?'('.$label.')':''?></span>
      <div style="flex:1;background:var(--bor);border-radius:4px;height:6px">
        <div style="width:<?=min(100,round($r->cnt/max(1,$totalUsers)*100))?>%;background:var(--acc);height:6px;border-radius:4px"></div>
      </div>
      <span style="font-size:13px;font-weight:600;min-width:28px;text-align:right"><?=$r->cnt?></span>
    </div>
    <?php endforeach; ?>
    <?php if(!$hasAny):?><p style="color:var(--fg3);font-size:13px">No ranked users yet.</p><?php endif;?>
  </div>

  <!-- Quick Actions -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-bolt" style="color:var(--ora)"></i> Quick Actions</h3>
    <div style="display:flex;flex-direction:column;gap:10px">
      <a href="<?=PX_ADMIN_URL?>/distributions.php" class="btn btn-primary">
        <i class="fa fa-circle-dollar-to-slot"></i> Manage Distributions
      </a>
      <a href="<?=PX_ADMIN_URL?>/users.php" class="btn btn-secondary">
        <i class="fa fa-users"></i> Browse Users
      </a>
      <a href="<?=PX_ADMIN_URL?>/withdrawals.php" class="btn btn-secondary">
        <i class="fa fa-money-bill-transfer"></i> Process Withdrawals
      </a>
      <form method="POST" action="<?=PX_ADMIN_URL?>/settings.php" style="margin:0"
            onsubmit="return confirm('This will recompute ALL user ranks. Continue?')">
        <?=px_csrf_field()?>
        <input type="hidden" name="action" value="run_rank_refresh">
        <button type="submit" class="btn btn-info" style="width:100%">
          <i class="fa fa-rotate"></i> Run Rank Refresh (All Users)
        </button>
      </form>
      <a href="<?=PX_ADMIN_URL?>/settings.php" class="btn btn-secondary">
        <i class="fa fa-sliders"></i> Commission Settings
      </a>
    </div>
  </div>
</div>

<!-- Recent Distributions -->
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3><i class="fa fa-circle-dollar-to-slot"></i> Recent Distributions</h3>
    <a href="<?=PX_ADMIN_URL?>/distributions.php" class="btn btn-secondary btn-sm">View All</a>
  </div>
  <table>
    <thead>
      <tr>
        <th>#</th><th>User</th><th>Profit Amount</th><th>Status</th><th>Created</th><th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($recentDist as $d): ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$d->id?></td>
      <td><a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$d->user_id?>"><?=e($d->first_name.' '.$d->last_name)?></a></td>
      <td><strong><?=money((float)$d->profit_amount)?></strong></td>
      <td><?=badge($d->status)?></td>
      <td style="color:var(--fg3)"><?=ago($d->created_at)?></td>
      <td>
        <a href="<?=PX_ADMIN_URL?>/distributions.php?view=<?=$d->id?>" class="btn btn-secondary btn-sm">View</a>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentDist):?><tr><td colspan="6" style="text-align:center;color:var(--fg3);padding:24px">No distributions yet.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>

<style>
@media(max-width:768px){.two-col{grid-template-columns:1fr!important}}
</style>

<?php include __DIR__.'/_layout_end.php'; ?>
