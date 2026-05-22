<?php
/**
 * Admin — Revenue & P&L Dashboard
 * Net revenue = Deposits − Withdrawals − IB Commissions − IB Withdrawals
 * Breakdowns by period, by channel, by IB tier.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$_dc  = isDemoMode() ? ' AND c.is_demo=1' : '';
$_dcd = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';

$period  = in_array($_GET['period']??'', ['7d','30d','90d','ytd','all']) ? $_GET['period'] : '30d';
$dateEnd = date('Y-m-d');
$dateStart = match($period) {
    '7d'  => date('Y-m-d', strtotime('-7 days')),
    '30d' => date('Y-m-d', strtotime('-30 days')),
    '90d' => date('Y-m-d', strtotime('-90 days')),
    'ytd' => date('Y-01-01'),
    'all' => '2000-01-01',
};
$dateFilter = "AND DATE(processed_at) BETWEEN ? AND ?";
$depParams  = [$dateStart, $dateEnd];

// ── KPI Aggregates ────────────────────────────────────────────────────────────
$_demoExtra = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$totalDeposits    = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(processed_at) BETWEEN ? AND ?{$_demoExtra}", $depParams);

// Rebuild params for each query cleanly
$totalWithdrawals = (float)dbVal(
    "SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(processed_at) BETWEEN ? AND ?".
    (isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : ''),
    $depParams
);
$totalIbComm = isDemoMode() ? 0 : (float)dbVal(
    "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE DATE(created_at) BETWEEN ? AND ?",
    $depParams
);
$totalIbWit = isDemoMode() ? 0 : (float)dbVal(
    "SELECT COALESCE(SUM(amount),0) FROM crm_ib_withdrawals WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?",
    $depParams
);
$netRevenue = $totalDeposits - $totalWithdrawals - $totalIbComm;

// ── Chart: Daily for the period ───────────────────────────────────────────────
$days = match($period) { '7d'=>7, '30d'=>30, '90d'=>90, 'ytd'=>(int)date('z')+1, 'all'=>180 };
$days = min($days, 180);
$chartLabels = $chartDep = $chartWit = $chartComm = $chartNet = [];
for ($i = $days - 1; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $chartLabels[] = date($days > 60 ? 'd M' : 'd M', strtotime($d));
    $dv = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(processed_at)=?".
        (isDemoMode()?' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)':''), [$d]);
    $wv = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(processed_at)=?".
        (isDemoMode()?' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)':''), [$d]);
    $cv = isDemoMode() ? 0 : (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE DATE(created_at)=?", [$d]);
    $chartDep[]  = $dv;
    $chartWit[]  = $wv;
    $chartComm[] = $cv;
    $chartNet[]  = round($dv - $wv - $cv, 2);
}

// ── Top Revenue Countries ─────────────────────────────────────────────────────
$topCountries = dbRows(
    "SELECT c.country, COUNT(*) AS clients, COALESCE(SUM(d.amount),0) AS deposits
     FROM crm_deposits d
     JOIN crm_clients c ON c.id=d.client_id
     WHERE d.status='approved' AND DATE(d.processed_at) BETWEEN ? AND ?".
     (isDemoMode()?' AND c.is_demo=1':'')."
     GROUP BY c.country ORDER BY deposits DESC LIMIT 10",
    $depParams
);

// ── Revenue by Payment Method ─────────────────────────────────────────────────
$byMethod = dbRows(
    "SELECT method, COUNT(*) AS txns, SUM(amount) AS total
     FROM crm_deposits WHERE status='approved' AND DATE(processed_at) BETWEEN ? AND ?".
     (isDemoMode()?' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)':'')."
     GROUP BY method ORDER BY total DESC LIMIT 10",
    $depParams
);

// ── IB Commission Breakdown by Tier ──────────────────────────────────────────
$ibTiers = [];
if (!isDemoMode()) {
    $ibTiers = dbRows(
        "SELECT level, COUNT(*) AS deals, SUM(amount) AS total
         FROM crm_ib_commissions WHERE DATE(created_at) BETWEEN ? AND ?
         GROUP BY level ORDER BY level",
        $depParams
    );
}

// ── Month-over-Month comparison ───────────────────────────────────────────────
$months = [];
for ($i = 5; $i >= 0; $i--) {
    $m     = date('Y-m', strtotime("-$i months"));
    $mFrom = $m.'-01';
    $mTo   = date('Y-m-t', strtotime($mFrom));
    $dep   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(processed_at) BETWEEN ? AND ?".
        (isDemoMode()?' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)':''), [$mFrom,$mTo]);
    $wit   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(processed_at) BETWEEN ? AND ?".
        (isDemoMode()?' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)':''), [$mFrom,$mTo]);
    $comm  = isDemoMode() ? 0 : (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE DATE(created_at) BETWEEN ? AND ?", [$mFrom,$mTo]);
    $months[] = ['label'=>date('M Y',strtotime($mFrom)),'dep'=>$dep,'wit'=>$wit,'comm'=>$comm,'net'=>round($dep-$wit-$comm,2)];
}

$pageTitle = 'Revenue & P&L'; $pageSection = 'revenue';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-line"></i>Revenue &amp; P&amp;L Dashboard</h1>
    <div style="font-size:13px;color:var(--fg2)">Net revenue analysis across deposits, withdrawals, and IB commissions</div>
  </div>
</div>

<!-- Period Selector -->
<div style="display:flex;gap:8px;margin-bottom:18px;flex-wrap:wrap">
  <?php foreach(['7d'=>'7 Days','30d'=>'30 Days','90d'=>'90 Days','ytd'=>'Year to Date','all'=>'All Time'] as $p=>$l): ?>
  <a href="?period=<?= $p ?>" style="padding:5px 14px;border-radius:18px;border:1.5px solid <?= $period===$p?'var(--acc)':'var(--bor)' ?>;background:<?= $period===$p?'var(--acc-g)':'transparent' ?>;color:<?= $period===$p?'var(--acc)':'var(--fg2)' ?>;text-decoration:none;font-size:12.5px;font-weight:600"><?= $l ?></a>
  <?php endforeach; ?>
</div>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin-bottom:20px">
  <div class="stat-card green">
    <div class="val"><?= money($totalDeposits) ?></div>
    <div class="lbl">Total Deposits</div>
  </div>
  <div class="stat-card red">
    <div class="val"><?= money($totalWithdrawals) ?></div>
    <div class="lbl">Total Withdrawals</div>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= money($totalIbComm) ?></div>
    <div class="lbl">IB Commissions Paid</div>
  </div>
  <div class="stat-card <?= $netRevenue >= 0 ? 'green' : 'red' ?>">
    <div class="val"><?= money($netRevenue) ?></div>
    <div class="lbl">Net Revenue</div>
    <div class="sub" style="font-size:11px;color:var(--fg2)">Deposits − Withdrawals − IB Comm</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= $totalDeposits > 0 ? round(($netRevenue / $totalDeposits) * 100, 1).'%' : '—' ?></div>
    <div class="lbl">Net Margin</div>
  </div>
</div>

<!-- Revenue Chart -->
<div class="card" style="margin-bottom:18px">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-chart-area"></i>Daily Revenue Breakdown</h2>
    <div style="display:flex;gap:6px">
      <button onclick="switchRevChart('bar')" id="rchart-bar" class="btn btn-xs btn-primary">Daily</button>
      <button onclick="switchRevChart('line')" id="rchart-line" class="btn btn-xs btn-outline">Trend</button>
    </div>
  </div>
  <div style="padding:16px"><canvas id="rev-chart" height="80"></canvas></div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-bottom:18px">

<!-- Month-over-Month -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-calendar-days"></i>Last 6 Months</h2></div>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Month</th><th>Deposits</th><th>Withdrawals</th><th>IB Comm</th><th>Net</th></tr></thead>
  <tbody>
  <?php foreach(array_reverse($months) as $m): ?>
  <tr>
    <td style="font-weight:600"><?= e($m['label']) ?></td>
    <td style="color:#10b981"><?= money($m['dep']) ?></td>
    <td style="color:#ef4444"><?= money($m['wit']) ?></td>
    <td style="color:#f97316"><?= money($m['comm']) ?></td>
    <td style="font-weight:700;color:<?= $m['net']>=0?'#10b981':'#ef4444' ?>"><?= money($m['net']) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
</div>

<!-- Top Countries -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-globe"></i>Revenue by Country</h2></div>
  <?php if(!$topCountries): ?>
  <div class="empty"><p>No data</p></div>
  <?php else:
    $maxDep = max(array_map(fn($c)=>(float)$c->deposits, $topCountries));
  ?>
  <div style="padding:14px;display:flex;flex-direction:column;gap:8px">
  <?php foreach($topCountries as $c): ?>
  <div style="display:flex;align-items:center;gap:10px">
    <div style="width:100px;font-size:12px;color:var(--fg2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($c->country ?: 'Unknown') ?></div>
    <div style="flex:1;background:var(--inp);border-radius:4px;height:8px;overflow:hidden">
      <div style="width:<?= $maxDep>0?min(100,round((float)$c->deposits/$maxDep*100)).'%':'0' ?>;height:100%;background:var(--acc);border-radius:4px"></div>
    </div>
    <div style="width:80px;text-align:right;font-size:12px;font-weight:700"><?= money($c->deposits) ?></div>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px">

<!-- By Payment Method -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-credit-card"></i>Deposits by Method</h2></div>
  <?php if(!$byMethod): ?>
  <div class="empty"><p>No data</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Method</th><th>Transactions</th><th>Total</th><th>Share</th></tr></thead>
  <tbody>
  <?php foreach($byMethod as $m):
    $share = $totalDeposits > 0 ? round((float)$m->total / $totalDeposits * 100, 1) : 0;
  ?>
  <tr>
    <td><?= e($m->method ?: 'Unknown') ?></td>
    <td style="color:var(--fg2)"><?= number_format($m->txns) ?></td>
    <td style="font-weight:700"><?= money($m->total) ?></td>
    <td>
      <div style="display:flex;align-items:center;gap:6px">
        <div style="flex:1;max-width:60px;background:var(--inp);border-radius:3px;height:5px;overflow:hidden">
          <div style="width:<?= $share ?>%;height:100%;background:var(--acc);border-radius:3px"></div>
        </div>
        <span style="font-size:11.5px;color:var(--fg2)"><?= $share ?>%</span>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<!-- IB Commission by Level -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-network-wired"></i>IB Commission by Level</h2></div>
  <?php if(!$ibTiers): ?>
  <div class="empty"><p>No IB commission data for this period.</p></div>
  <?php else:
    $maxTier = max(array_map(fn($t)=>(float)$t->total, $ibTiers));
  ?>
  <div style="padding:14px;display:flex;flex-direction:column;gap:10px">
  <?php foreach($ibTiers as $t): ?>
  <div style="display:flex;align-items:center;gap:10px">
    <div style="width:52px;font-size:12px;color:var(--fg2);font-weight:600">Level <?= $t->level ?></div>
    <div style="flex:1;background:var(--inp);border-radius:4px;height:8px;overflow:hidden">
      <div style="width:<?= $maxTier>0?min(100,round((float)$t->total/$maxTier*100)).'%':'0' ?>;height:100%;background:#8b5cf6;border-radius:4px"></div>
    </div>
    <div style="width:90px;text-align:right;font-size:12px">
      <span style="font-weight:700"><?= money($t->total) ?></span>
      <span style="color:var(--fg2);font-size:11px"> (<?= number_format($t->deals) ?>)</span>
    </div>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var revChart = null;
var labels   = <?= json_encode($chartLabels) ?>;
var depData  = <?= json_encode($chartDep) ?>;
var witData  = <?= json_encode($chartWit) ?>;
var commData = <?= json_encode($chartComm) ?>;
var netData  = <?= json_encode($chartNet) ?>;

function buildRevChart(type) {
  var ctx = document.getElementById('rev-chart').getContext('2d');
  if (revChart) revChart.destroy();
  revChart = new Chart(ctx, {
    type: type,
    data: {
      labels: labels,
      datasets: [
        { label:'Deposits',    data:depData,  backgroundColor:'rgba(16,185,129,.5)',  borderColor:'#10b981', fill:type==='line', tension:.3 },
        { label:'Withdrawals', data:witData,  backgroundColor:'rgba(239,68,68,.4)',   borderColor:'#ef4444', fill:type==='line', tension:.3 },
        { label:'IB Comm',     data:commData, backgroundColor:'rgba(249,115,22,.4)',  borderColor:'#f97316', fill:type==='line', tension:.3 },
        { label:'Net',         data:netData,  backgroundColor:'rgba(108,140,255,.4)', borderColor:'#6c8cff',
          fill:type==='line', tension:.3, type:'line', yAxisID:'y', borderDash:type==='bar'?[4,3]:[] },
      ]
    },
    options: {
      responsive:true, maintainAspectRatio:true,
      interaction:{ mode:'index', intersect:false },
      plugins:{ legend:{ labels:{ color:'rgba(255,255,255,.7)', boxWidth:10, font:{size:11} } } },
      scales:{
        x:{ ticks:{ color:'rgba(255,255,255,.5)', maxTicksLimit:12, font:{size:10} }, grid:{ color:'rgba(255,255,255,.05)' } },
        y:{ ticks:{ color:'rgba(255,255,255,.5)', font:{size:10}, callback:v=>'$'+Math.abs(v).toLocaleString() }, grid:{ color:'rgba(255,255,255,.07)' } }
      }
    }
  });
}

function switchRevChart(type) {
  document.getElementById('rchart-bar').className = 'btn btn-xs '+(type==='bar'?'btn-primary':'btn-outline');
  document.getElementById('rchart-line').className = 'btn btn-xs '+(type==='line'?'btn-primary':'btn-outline');
  buildRevChart(type);
}

buildRevChart('bar');
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
