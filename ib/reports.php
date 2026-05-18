<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// Period filter
$period = $_GET['period'] ?? 'this_month';
switch($period) {
    case 'last_3': $fromDate = date('Y-m-d',strtotime('-3 months')); $toDate = date('Y-m-d'); break;
    case 'last_6': $fromDate = date('Y-m-d',strtotime('-6 months')); $toDate = date('Y-m-d'); break;
    case 'all':    $fromDate = '2000-01-01'; $toDate = date('Y-m-d'); break;
    default:       $fromDate = date('Y-m-01'); $toDate = date('Y-m-d'); break; // this_month
}

// Summary stats
$totalEarned  = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",[$ib->id]);
$pendingComm  = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",[$ib->id]);
$paidComm     = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='paid'",[$ib->id]);
$thisMonth    = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND DATE_FORMAT(created_at,'%Y-%m')=?",
                              [$ib->id, date('Y-m')]);

// Monthly commission chart data (last 6 months)
$chartLabels = $chartData = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $chartLabels[] = date('M Y', strtotime("-$i months"));
    $chartData[]   = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND DATE_FORMAT(created_at,'%Y-%m')=?",
                                   [$ib->id, $m]);
}

// Commissions in selected period
$commissions = dbRows("SELECT ic.*, CONCAT(c.first_name,' ',c.last_name) AS client_name, c.email AS client_email
    FROM crm_ib_commissions ic
    LEFT JOIN crm_clients c ON c.id=ic.client_id
    WHERE ic.ib_id=? AND DATE(ic.created_at) BETWEEN ? AND ?
    ORDER BY ic.created_at DESC",[$ib->id, $fromDate, $toDate]);

// Top clients by commission (all time)
$topClients = dbRows("SELECT CONCAT(c.first_name,' ',c.last_name) AS name, c.email, SUM(ic.amount) AS earned, COUNT(*) AS count
    FROM crm_ib_commissions ic
    LEFT JOIN crm_clients c ON c.id=ic.client_id
    WHERE ic.ib_id=?
    GROUP BY ic.client_id ORDER BY earned DESC LIMIT 10",[$ib->id]);

$periodLabel = ['this_month'=>'This Month','last_3'=>'Last 3 Months','last_6'=>'Last 6 Months','all'=>'All Time'][$period];

$pageTitle='IB Reports'; $pageSection='ib_reports';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-bar"></i>IB Reports</h1>
    <div class="breadcrumb">Performance analytics and commission breakdown</div></div>
  <div class="flex-row">
    <?php foreach(['this_month'=>'This Month','last_3'=>'Last 3 Mo','last_6'=>'Last 6 Mo','all'=>'All Time'] as $v=>$l): ?>
      <a href="?period=<?= $v ?>" class="btn <?= $period===$v ? 'btn-primary' : 'btn-outline' ?>"><?= $l ?></a>
    <?php endforeach; ?>
  </div>
</div>

<!-- Stats -->
<div class="stats-grid">
  <div class="stat-card green"><div class="val"><?= money($totalEarned) ?></div><div class="lbl">Total Earned</div></div>
  <div class="stat-card orange"><div class="val"><?= money($pendingComm) ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card"><div class="val"><?= money($paidComm) ?></div><div class="lbl">Paid Out</div></div>
  <div class="stat-card"><div class="val"><?= money($thisMonth) ?></div><div class="lbl">This Month</div></div>
</div>

<div class="grid-2" style="gap:16px;margin-bottom:16px">
  <!-- Monthly Chart -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Monthly Commission (Last 6 Months)</h2></div>
    <div class="card-body"><canvas id="commChart" height="200"></canvas></div>
  </div>
  <!-- Top Clients -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-trophy"></i>Top Clients by Commission</h2></div>
    <?php if(!$topClients): ?>
      <div class="empty"><p>No commission data yet.</p></div>
    <?php else: ?>
    <table class="data-table">
      <thead><tr><th>#</th><th>Client</th><th>Commissions</th><th>Entries</th></tr></thead>
      <tbody>
      <?php foreach($topClients as $i=>$tc): ?>
      <tr>
        <td class="tbl-sub"><?= $i+1 ?></td>
        <td><div class="fw-600"><?= e($tc->name) ?></div><div class="tbl-sub"><?= e($tc->email) ?></div></td>
        <td class="text-green"><?= money($tc->earned) ?></td>
        <td><?= $tc->count ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- Commission History (selected period) -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>Commission History — <?= e($periodLabel) ?> (<?= count($commissions) ?> entries)</h2></div>
  <?php if(!$commissions): ?>
    <div class="empty"><p>No commissions in this period.</p></div>
  <?php else: ?>
  <table class="data-table">
    <thead><tr><th>Date</th><th>Client</th><th>Type</th><th>Amount</th><th>Lot Size</th><th>Status</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach($commissions as $c): ?>
    <tr>
      <td class="tbl-sub"><?= date('d M Y H:i',strtotime($c->created_at)) ?></td>
      <td>
        <div><?= e($c->client_name) ?></div>
        <div class="tbl-sub"><?= e($c->client_email) ?></div>
      </td>
      <td><span class="badge badge-info"><?= e($c->type ?? 'trade') ?></span></td>
      <td class="text-green fw-600"><?= money($c->amount) ?></td>
      <td><?= isset($c->lot_size) ? $c->lot_size : '—' ?></td>
      <td><?= badge($c->status) ?></td>
      <td class="tbl-sub"><?= e($c->note ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  const ctx = document.getElementById('commChart').getContext('2d');
  new Chart(ctx,{
    type:'bar',
    data:{
      labels:<?= json_encode($chartLabels) ?>,
      datasets:[{
        label:'Commission ($)',
        data:<?= json_encode($chartData) ?>,
        backgroundColor:'rgba(108,140,255,0.7)',
        borderColor:'#6c8cff',
        borderWidth:1,
        borderRadius:4
      }]
    },
    options:{
      responsive:true,maintainAspectRatio:false,
      plugins:{legend:{display:false}},
      scales:{
        x:{grid:{color:'rgba(255,255,255,0.05)'},ticks:{color:'#aaa',font:{size:11}}},
        y:{grid:{color:'rgba(255,255,255,0.05)'},ticks:{color:'#aaa',font:{size:11},callback:v=>'$'+v}}
      }
    }
  });
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
