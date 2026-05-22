<?php
/**
 * Admin — Manager Performance Dashboard
 * Shows KPIs per sales/account manager: assigned clients, conversions, deposits, retention.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$period   = in_array($_GET['period']??'', ['7d','30d','90d','ytd','all']) ? $_GET['period'] : '30d';
$dateEnd  = date('Y-m-d');
$dateStart = match($period) {
    '7d'  => date('Y-m-d', strtotime('-7 days')),
    '30d' => date('Y-m-d', strtotime('-30 days')),
    '90d' => date('Y-m-d', strtotime('-90 days')),
    'ytd' => date('Y-01-01'),
    'all' => '2000-01-01',
};

// Managers
$managers = dbRows(
    "SELECT a.id, a.name, a.email,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.manager_id=a.id AND c.status!='deleted') AS total_assigned,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.manager_id=a.id AND c.status='active') AS active_clients,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.manager_id=a.id AND DATE(c.created_at) BETWEEN ? AND ?) AS new_clients,
            (SELECT COUNT(*) FROM crm_leads l WHERE l.assigned_to=a.id AND l.status NOT IN ('converted','archived')) AS open_leads,
            (SELECT COUNT(*) FROM crm_leads l WHERE l.assigned_to=a.id AND l.status='converted' AND DATE(l.converted_at) BETWEEN ? AND ?) AS conversions,
            (SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.manager_id=a.id AND d.status='approved' AND DATE(d.created_at) BETWEEN ? AND ?) AS deposits_total,
            (SELECT COUNT(*) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.manager_id=a.id AND d.status='approved' AND DATE(d.created_at) BETWEEN ? AND ?) AS deposits_count,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.manager_id=a.id AND c.kyc_status='approved') AS kyc_approved,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.manager_id=a.id AND c.kyc_status='pending') AS kyc_pending
     FROM crm_admins a
     WHERE a.id IN (SELECT DISTINCT manager_id FROM crm_clients WHERE manager_id IS NOT NULL AND manager_id > 0)
     ORDER BY deposits_total DESC",
    [$dateStart,$dateEnd, $dateStart,$dateEnd, $dateStart,$dateEnd, $dateStart,$dateEnd]
);

$totals = [
    'new_clients'    => array_sum(array_map(fn($m)=>(int)$m->new_clients, $managers)),
    'conversions'    => array_sum(array_map(fn($m)=>(int)$m->conversions, $managers)),
    'deposits_total' => array_sum(array_map(fn($m)=>(float)$m->deposits_total, $managers)),
    'open_leads'     => array_sum(array_map(fn($m)=>(int)$m->open_leads, $managers)),
];

$maxDeposits = $managers ? max(1, max(array_map(fn($m)=>(float)$m->deposits_total, $managers))) : 1;

// Monthly chart per manager (last 6 months)
$chartMonths = []; $chartLabels = [];
for ($i = 5; $i >= 0; $i--) {
    $m    = date('Y-m', strtotime("-$i months"));
    $from = $m.'-01'; $to = date('Y-m-t', strtotime($from));
    $chartLabels[] = date('M', strtotime($from));
    $chartMonths[$m] = ['from'=>$from,'to'=>$to];
}

$chartDatasets = [];
$colors = ['#6c8cff','#10b981','#f59e0b','#ef4444','#8b5cf6','#06b6d4'];
foreach(array_slice($managers, 0, 5) as $idx => $mgr) {
    $data = [];
    foreach($chartMonths as $month => $range) {
        $data[] = (float)dbVal(
            "SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.manager_id=? AND d.status='approved' AND DATE(d.created_at) BETWEEN ? AND ?",
            [$mgr->id, $range['from'], $range['to']]
        );
    }
    $col = $colors[$idx % count($colors)];
    $chartDatasets[] = ['label'=>$mgr->name, 'data'=>$data, 'borderColor'=>$col, 'backgroundColor'=>$col.'40', 'tension'=>0.4, 'fill'=>false];
}

$pageTitle = 'Manager Performance'; $pageSection = 'manager_performance';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-tie"></i>Manager Performance</h1>
    <div style="font-size:13px;color:var(--fg2)">Sales and account manager KPIs for the selected period</div>
  </div>
  <a href="managers" class="btn btn-outline"><i class="fa-solid fa-gear"></i> Manage Team</a>
</div>

<!-- Period Selector -->
<div style="display:flex;gap:8px;margin-bottom:18px;flex-wrap:wrap">
  <?php foreach(['7d'=>'7 Days','30d'=>'30 Days','90d'=>'90 Days','ytd'=>'Year to Date','all'=>'All Time'] as $p=>$l): ?>
  <a href="?period=<?= $p ?>" style="padding:5px 14px;border-radius:18px;border:1.5px solid <?= $period===$p?'var(--acc)':'var(--bor)' ?>;background:<?= $period===$p?'var(--acc-g)':'transparent' ?>;color:<?= $period===$p?'var(--acc)':'var(--fg2)' ?>;text-decoration:none;font-size:12.5px;font-weight:600"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<!-- Team KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card blue"><div class="val"><?= count($managers) ?></div><div class="lbl">Active Managers</div></div>
  <div class="stat-card green"><div class="val"><?= number_format($totals['new_clients']) ?></div><div class="lbl">New Clients</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totals['conversions']) ?></div><div class="lbl">Lead Conversions</div></div>
  <div class="stat-card green"><div class="val"><?= money($totals['deposits_total']) ?></div><div class="lbl">Managed Deposits</div></div>
  <div class="stat-card orange"><div class="val"><?= number_format($totals['open_leads']) ?></div><div class="lbl">Open Leads</div></div>
</div>

<!-- Deposits Trend Chart -->
<?php if($chartDatasets): ?>
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Deposits by Manager — Last 6 Months</h2></div>
  <div style="padding:16px"><canvas id="mgr-chart" height="90"></canvas></div>
</div>
<?php endif; ?>

<!-- Manager Performance Table -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-trophy"></i>Performance Leaderboard</h2></div>
  <?php if(!$managers): ?>
  <div class="empty"><i class="fa-solid fa-user-tie"></i><p>No managers have been assigned clients yet.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>#</th>
    <th>Manager</th>
    <th>Assigned</th>
    <th>Active</th>
    <th>New Clients</th>
    <th>Conversions</th>
    <th>Deposits</th>
    <th>Dep Count</th>
    <th>KYC ✓/⏳</th>
    <th>Open Leads</th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php $rank=0; foreach($managers as $m): $rank++; $barW=min(100,round((float)$m->deposits_total/$maxDeposits*100)); ?>
  <tr>
    <td style="font-weight:800;color:<?= $rank<=3?['#f59e0b','#94a3b8','#cd7f32'][$rank-1]:'var(--fg2)' ?>;font-size:<?= $rank<=3?'15':'12' ?>px">
      <?= $rank<=3?['🥇','🥈','🥉'][$rank-1]:$rank ?>
    </td>
    <td>
      <div style="font-weight:700"><?= e($m->name) ?></div>
      <div style="font-size:11px;color:var(--fg2)"><?= e($m->email) ?></div>
    </td>
    <td style="font-weight:600"><?= number_format((int)$m->total_assigned) ?></td>
    <td><span style="color:#10b981;font-weight:600"><?= number_format((int)$m->active_clients) ?></span></td>
    <td><span style="color:var(--acc);font-weight:700">+<?= number_format((int)$m->new_clients) ?></span></td>
    <td><span style="font-weight:700"><?= number_format((int)$m->conversions) ?></span></td>
    <td>
      <div style="font-weight:700;color:#10b981"><?= money($m->deposits_total) ?></div>
      <div style="background:rgba(16,185,129,.15);border-radius:3px;height:4px;margin-top:3px;overflow:hidden">
        <div style="width:<?= $barW ?>%;height:100%;background:#10b981;border-radius:3px"></div>
      </div>
    </td>
    <td style="color:var(--fg2)"><?= number_format((int)$m->deposits_count) ?></td>
    <td>
      <span style="color:#10b981"><?= $m->kyc_approved ?></span>/<span style="color:#f59e0b"><?= $m->kyc_pending ?></span>
    </td>
    <td><span style="color:<?= (int)$m->open_leads>5?'#ef4444':'var(--fg2)' ?>"><?= (int)$m->open_leads ?></span></td>
    <td>
      <a href="clients?assigned_to=<?= $m->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-users"></i></a>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<?php if($chartDatasets): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
new Chart(document.getElementById('mgr-chart'), {
  type: 'line',
  data: {
    labels: <?= json_encode($chartLabels) ?>,
    datasets: <?= json_encode($chartDatasets) ?>
  },
  options: {
    responsive:true, maintainAspectRatio:true,
    interaction:{ mode:'index', intersect:false },
    plugins:{ legend:{ labels:{ color:'rgba(255,255,255,.7)', boxWidth:10, font:{size:11} } } },
    scales:{
      x:{ ticks:{ color:'rgba(255,255,255,.5)', font:{size:11} }, grid:{ color:'rgba(255,255,255,.05)' } },
      y:{ ticks:{ color:'rgba(255,255,255,.5)', font:{size:11}, callback:v=>'$'+v.toLocaleString() }, grid:{ color:'rgba(255,255,255,.07)' } }
    }
  }
});
</script>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
