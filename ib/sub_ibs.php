<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$period   = in_array($_GET['period']??'', ['this_month','last_month','last_3','all']) ? $_GET['period'] : 'this_month';
$sortBy   = in_array($_GET['sort']??'', ['lots','clients','commission','joined']) ? $_GET['sort'] : 'commission';

[$pFrom, $pTo, $pLabel] = match($period) {
    'last_month' => [date('Y-m-01', strtotime('-1 month')), date('Y-m-t', strtotime('-1 month')), 'Last Month'],
    'last_3'     => [date('Y-m-d', strtotime('-3 months')), date('Y-m-d'), 'Last 3 Months'],
    'all'        => ['2000-01-01', date('Y-m-d'), 'All Time'],
    default      => [date('Y-m-01'), date('Y-m-d'), 'This Month'],
};

// Previous period for MoM comparison
$periodDays = max(1, (int)round((strtotime($pTo) - strtotime($pFrom)) / 86400));
$prevFrom   = date('Y-m-d', strtotime($pFrom) - $periodDays * 86400);
$prevTo     = date('Y-m-d', strtotime($pFrom) - 86400);

// Sub-IBs with current and previous period metrics
$subIbs = dbRows(
    "SELECT i.*,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS total_clients,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id AND DATE(c.created_at) BETWEEN ? AND ?) AS period_clients,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id AND DATE(c.created_at) BETWEEN ? AND ?) AS prev_clients,
        (SELECT IFNULL(SUM(ic.lots),0)   FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.commission_type='trade' AND DATE(ic.created_at) BETWEEN ? AND ?) AS period_lots,
        (SELECT IFNULL(SUM(ic.lots),0)   FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.commission_type='trade' AND DATE(ic.created_at) BETWEEN ? AND ?) AS prev_lots,
        (SELECT IFNULL(SUM(ic.amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND DATE(ic.created_at) BETWEEN ? AND ?) AS period_comm,
        (SELECT IFNULL(SUM(ic.amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND DATE(ic.created_at) BETWEEN ? AND ?) AS prev_comm,
        (SELECT IFNULL(SUM(ic.amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id) AS total_earned,
        (SELECT IFNULL(SUM(ic.lots),0)   FROM crm_ib_commissions ic WHERE ic.ib_id=i.id AND ic.commission_type='trade') AS total_lots,
        (SELECT MAX(ic.created_at) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id) AS last_active
     FROM crm_ibs i WHERE i.parent_ib_id=?",
    [$pFrom,$pTo, $prevFrom,$prevTo,
     $pFrom,$pTo, $prevFrom,$prevTo,
     $pFrom,$pTo, $prevFrom,$prevTo,
     $ib->id]
);

// Sort
usort($subIbs, function($a,$b) use($sortBy) {
    return match($sortBy) {
        'lots'       => (float)$b->period_lots   <=> (float)$a->period_lots,
        'clients'    => (int)$b->period_clients  <=> (int)$a->period_clients,
        'joined'     => strtotime($b->created_at) <=> strtotime($a->created_at),
        default      => (float)$b->period_comm   <=> (float)$a->period_comm,
    };
});

$totalSubIbs     = count($subIbs);
$totalPeriodLots = array_sum(array_map(fn($s)=>(float)$s->period_lots, $subIbs));
$totalPeriodComm = array_sum(array_map(fn($s)=>(float)$s->period_comm, $subIbs));
$totalPeriodCli  = array_sum(array_map(fn($s)=>(int)$s->period_clients, $subIbs));

// Activity classification
function _ibActivity($s): array {
    $daysSince = $s->last_active ? (int)floor((time()-strtotime($s->last_active))/86400) : 9999;
    if ($daysSince <= 7)  return ['Hot',    '#10b981', 'fa-fire'];
    if ($daysSince <= 30) return ['Active', '#6c8cff', 'fa-bolt'];
    if ($daysSince <= 90) return ['Warm',   '#f59e0b', 'fa-temperature-half'];
    return ['Inactive', '#64748b', 'fa-moon'];
}

function _growth(float $cur, float $prev): string {
    if ($prev <= 0) return $cur > 0 ? '<span style="color:#10b981;font-size:11px">NEW</span>' : '—';
    $pct = round(($cur - $prev) / $prev * 100, 1);
    $col = $pct >= 0 ? '#10b981' : '#ef4444';
    $arr = $pct >= 0 ? '▲' : '▼';
    return "<span style='color:{$col};font-size:11px'>{$arr} ".abs($pct)."%</span>";
}

$pageTitle='Sub-IB Network'; $pageSection='sub_ibs';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-sitemap"></i>Sub-IB Performance</h1>
    <div style="font-size:13px;color:var(--fg2)">Compare sub-IB productivity for <?= $pLabel ?></div>
  </div>
  <a href="<?= IB_BASE ?>/links.php" class="btn btn-primary"><i class="fa-solid fa-link"></i> Share IB Link</a>
</div>

<!-- Period & Sort Controls -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;align-items:center">
  <?php foreach(['this_month'=>'This Month','last_month'=>'Last Month','last_3'=>'Last 3 Months','all'=>'All Time'] as $p=>$pl): ?>
  <a href="?period=<?= $p ?>&sort=<?= $sortBy ?>"
     style="padding:5px 14px;border-radius:18px;border:1.5px solid <?= $period===$p?'var(--acc)':'var(--bor)' ?>;background:<?= $period===$p?'var(--acc-g)':'transparent' ?>;color:<?= $period===$p?'var(--acc)':'var(--fg2)' ?>;text-decoration:none;font-size:12.5px;font-weight:600">
    <?= $pl ?>
  </a>
  <?php endforeach; ?>
  <div style="margin-left:auto;display:flex;align-items:center;gap:6px;font-size:12.5px;color:var(--fg2)">
    Sort by:
    <?php foreach(['commission'=>'Commission','lots'=>'Lots','clients'=>'Clients','joined'=>'Newest'] as $sv=>$sl): ?>
    <a href="?period=<?= $period ?>&sort=<?= $sv ?>"
       style="padding:4px 10px;border-radius:12px;border:1px solid <?= $sortBy===$sv?'var(--acc)':'var(--bor)' ?>;background:<?= $sortBy===$sv?'var(--acc-g)':'transparent' ?>;color:<?= $sortBy===$sv?'var(--acc)':'var(--fg2)' ?>;text-decoration:none;font-size:12px;font-weight:600">
      <?= $sl ?>
    </a>
    <?php endforeach; ?>
  </div>
</div>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));margin-bottom:18px">
  <div class="stat-card"><div class="val"><?= $totalSubIbs ?></div><div class="lbl">Sub-IBs</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($totalPeriodCli) ?></div><div class="lbl">New Clients (<?= $pLabel ?>)</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalPeriodLots, 2) ?></div><div class="lbl">Lots (<?= $pLabel ?>)</div></div>
  <div class="stat-card green"><div class="val"><?= money($totalPeriodComm) ?></div><div class="lbl">Commission (<?= $pLabel ?>)</div></div>
  <div class="stat-card orange"><div class="val"><?= e($ib->referral_code) ?></div><div class="lbl">Your IB Code</div></div>
</div>

<!-- IB Recruitment URL -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-user-plus"></i>Recruit Sub-IBs</h2></div>
  <div style="padding:12px 16px">
    <?php $regUrl = IB_URL.'/register?parent='.urlencode($ib->referral_code ?? ''); ?>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <input type="text" value="<?= e($regUrl) ?>" class="form-control" id="ibRecruit" readonly style="font-family:monospace;font-size:12px;flex:1;min-width:200px">
      <button class="btn btn-primary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('ibRecruit').value);this.innerHTML='<i class=\'fa-solid fa-check\'></i> Copied!'">
        <i class="fa-solid fa-copy"></i> Copy
      </button>
    </div>
  </div>
</div>

<!-- Performance Table -->
<div class="card">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-trophy"></i>Performance Leaderboard — <?= $pLabel ?></h2>
    <span style="font-size:12px;color:var(--fg2)"><?= $totalSubIbs ?> sub-IB<?= $totalSubIbs!==1?'s':'' ?></span>
  </div>

  <?php if(!$subIbs): ?>
  <div class="empty"><i class="fa-solid fa-sitemap"></i><p>No sub-IBs yet. Share your IB recruitment link to grow your network!</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th style="width:32px">#</th>
    <th>Sub-IB</th>
    <th>Activity</th>
    <th>Clients</th>
    <th>New This Period</th>
    <th>Lots</th>
    <th>Lots Growth</th>
    <th>Commission</th>
    <th>Comm Growth</th>
    <th>Total Ever</th>
    <th>Joined</th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php
  $maxComm = max(1, max(array_map(fn($s)=>(float)$s->period_comm, $subIbs)));
  $rank = 0;
  foreach($subIbs as $s):
    $rank++;
    [$actLabel, $actColor, $actIcon] = _ibActivity($s);
    $barW = min(100, round((float)$s->period_comm / $maxComm * 100));
  ?>
  <tr>
    <td style="font-weight:800;color:<?= $rank<=3?['#f59e0b','#94a3b8','#cd7f32'][$rank-1]:'var(--fg2)' ?>;font-size:<?= $rank<=3?'15':'13' ?>px">
      <?= $rank <= 3 ? ['🥇','🥈','🥉'][$rank-1] : $rank ?>
    </td>
    <td>
      <div style="font-weight:700"><?= e($s->name) ?></div>
      <div style="font-size:11px;color:var(--fg2)"><?= e($s->email) ?></div>
      <?php if($s->referral_code): ?>
      <code style="font-size:10.5px;color:var(--acc)"><?= e($s->referral_code) ?></code>
      <?php endif; ?>
    </td>
    <td>
      <span style="background:<?= $actColor ?>18;color:<?= $actColor ?>;border:1px solid <?= $actColor ?>40;border-radius:12px;padding:2px 9px;font-size:11px;font-weight:700;white-space:nowrap">
        <i class="fa-solid <?= $actIcon ?>" style="font-size:10px"></i> <?= $actLabel ?>
      </span>
    </td>
    <td style="font-weight:600"><?= number_format((int)$s->total_clients) ?></td>
    <td>
      <span style="color:<?= (int)$s->period_clients>0?'#10b981':'var(--fg2)' ?>;font-weight:700">
        +<?= number_format((int)$s->period_clients) ?>
      </span>
      <?= _growth((float)$s->period_clients, (float)$s->prev_clients) ?>
    </td>
    <td style="font-weight:600"><?= number_format((float)$s->period_lots, 2) ?></td>
    <td><?= _growth((float)$s->period_lots, (float)$s->prev_lots) ?></td>
    <td>
      <div style="font-weight:700;color:var(--acc)"><?= money($s->period_comm) ?></div>
      <div style="background:rgba(108,140,255,.15);border-radius:3px;height:4px;margin-top:3px;overflow:hidden">
        <div style="width:<?= $barW ?>%;height:100%;background:var(--acc);border-radius:3px"></div>
      </div>
    </td>
    <td><?= _growth((float)$s->period_comm, (float)$s->prev_comm) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= money($s->total_earned) ?></td>
    <td style="font-size:11.5px;color:var(--fg2);white-space:nowrap"><?= date('d M Y', strtotime($s->created_at)) ?></td>
    <td><a href="sub_ib_view.php?id=<?= $s->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-magnifying-glass"></i></a></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  <!-- Totals footer -->
  <tfoot>
  <tr style="background:var(--inp);font-weight:700">
    <td colspan="4" style="padding:10px 14px;font-size:12px;color:var(--fg2)">PERIOD TOTALS</td>
    <td style="color:#10b981">+<?= number_format($totalPeriodCli) ?></td>
    <td><?= number_format($totalPeriodLots, 2) ?></td>
    <td></td>
    <td style="color:var(--acc)"><?= money($totalPeriodComm) ?></td>
    <td colspan="3"></td>
    <td></td>
  </tr>
  </tfoot>
  </table>
  </div>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
