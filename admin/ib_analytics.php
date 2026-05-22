<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'IB Analytics & Funnel';
$pageSection = 'ib_analytics';

$range    = $_GET['range'] ?? '30';
$dateFrom = date('Y-m-d', strtotime("-{$range} days"));
$dateTo   = date('Y-m-d');

// ── Funnel overview — wrapped in try/catch until migration runs ─────────────
$totalClicks = $uniqueClicks = $totalConversions = 0;
$convRate = 0.0;
try {
    $totalClicks       = (int)dbVal("SELECT COUNT(*) FROM crm_ib_link_clicks WHERE DATE(clicked_at) BETWEEN ? AND ?", [$dateFrom, $dateTo]);
    $uniqueClicks      = (int)dbVal("SELECT COUNT(DISTINCT ip_hash) FROM crm_ib_link_clicks WHERE DATE(clicked_at) BETWEEN ? AND ?", [$dateFrom, $dateTo]);
    $totalConversions  = (int)dbVal("SELECT COUNT(*) FROM crm_ib_link_clicks WHERE converted=1 AND DATE(converted_at) BETWEEN ? AND ?", [$dateFrom, $dateTo]);
    $convRate          = $uniqueClicks > 0 ? round($totalConversions / $uniqueClicks * 100, 2) : 0;
} catch (\Throwable $_e) { /* table not created yet — run install_features.php */ }

// ── Top IBs by conversion ──────────────────────────────────────────────────
$topIbs = [];
$_ibaDemoFilter = isDemoMode() ? ' AND i.is_demo=1' : '';
try { $topIbs = dbRows("SELECT i.id, i.name, i.email, i.referral_code,
    COUNT(lc.id) AS clicks,
    COUNT(DISTINCT lc.ip_hash) AS unique_clicks,
    SUM(lc.converted) AS conversions,
    COALESCE(i.total_link_clicks,0) AS total_link_clicks,
    COALESCE(i.total_conversions,0) AS total_conversions,
    i.total_commission,
    COALESCE(COUNT(c.id),0) AS client_count
    FROM crm_ibs i
    LEFT JOIN crm_ib_link_clicks lc ON lc.ib_id=i.id AND DATE(lc.clicked_at) BETWEEN ? AND ?
    LEFT JOIN crm_clients c ON c.ib_id=i.id
    WHERE i.status='active'$_ibaDemoFilter
    GROUP BY i.id ORDER BY clicks DESC LIMIT 20",
    [$dateFrom, $dateTo]); } catch (\Throwable $_eib) { $topIbs = []; }

// ── UTM / trend queries — all wrapped until migration runs ────────────────
$utmSources = $utmMediums = $clickTrend = $deviceBreak = $campaigns = [];
try {
    $utmSources = dbRows("SELECT utm_source, COUNT(*) AS cnt, SUM(converted) AS convs FROM crm_ib_link_clicks
        WHERE utm_source != '' AND DATE(clicked_at) BETWEEN ? AND ?
        GROUP BY utm_source ORDER BY cnt DESC LIMIT 10", [$dateFrom, $dateTo]);
    $utmMediums = dbRows("SELECT utm_medium, COUNT(*) AS cnt, SUM(converted) AS convs FROM crm_ib_link_clicks
        WHERE utm_medium != '' AND DATE(clicked_at) BETWEEN ? AND ?
        GROUP BY utm_medium ORDER BY cnt DESC LIMIT 10", [$dateFrom, $dateTo]);
    $clickTrend = dbRows("SELECT DATE(clicked_at) AS day, COUNT(*) AS clicks, COALESCE(SUM(converted),0) AS convs
        FROM crm_ib_link_clicks WHERE DATE(clicked_at) BETWEEN ? AND ?
        GROUP BY DATE(clicked_at) ORDER BY day ASC", [$dateFrom, $dateTo]);
    $deviceBreak = dbRows("SELECT device, COUNT(*) AS cnt FROM crm_ib_link_clicks
        WHERE DATE(clicked_at) BETWEEN ? AND ? GROUP BY device", [$dateFrom, $dateTo]);
    $campaigns = dbRows("SELECT utm_campaign, utm_source, COUNT(*) AS clicks, SUM(converted) AS convs
        FROM crm_ib_link_clicks WHERE utm_campaign != '' AND DATE(clicked_at) BETWEEN ? AND ?
        GROUP BY utm_campaign, utm_source ORDER BY clicks DESC LIMIT 15", [$dateFrom, $dateTo]);
} catch (\Throwable $_e) { /* table not yet created */ }

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-pie"></i> IB Analytics & Funnel</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> <a href="ibs">IB Partners</a><span class="breadcrumb-sep">›</span> Analytics</div>
  </div>
  <div class="page-hdr-right">
    <form method="GET" style="display:flex;gap:8px">
      <select name="range" class="form-control" style="width:140px" onchange="this.form.submit()">
        <?php foreach(['7'=>'Last 7 days','14'=>'Last 14 days','30'=>'Last 30 days','60'=>'Last 60 days','90'=>'Last 90 days'] as $v=>$l): ?>
        <option value="<?= $v ?>" <?= $range==$v?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
</div>

<!-- Funnel KPIs -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:24px">
  <div class="stat-card">
    <div class="val"><?= number_format($totalClicks) ?></div>
    <div class="lbl">Total Clicks</div>
    <div class="sub">on referral links</div>
    <i class="fa-solid fa-mouse-pointer stat-icon"></i>
  </div>
  <div class="stat-card sky">
    <div class="val"><?= number_format($uniqueClicks) ?></div>
    <div class="lbl">Unique Visitors</div>
    <div class="sub">by IP</div>
    <i class="fa-solid fa-users stat-icon"></i>
  </div>
  <div class="stat-card green">
    <div class="val"><?= number_format($totalConversions) ?></div>
    <div class="lbl">Registrations</div>
    <div class="sub">via IB links</div>
    <i class="fa-solid fa-user-plus stat-icon"></i>
  </div>
  <div class="stat-card <?= $convRate >= 5 ? 'green' : ($convRate >= 2 ? 'orange' : 'red') ?>">
    <div class="val"><?= $convRate ?>%</div>
    <div class="lbl">Conversion Rate</div>
    <div class="sub">visitors → registrations</div>
    <i class="fa-solid fa-chart-bar stat-icon"></i>
  </div>
</div>

<?php if ($totalClicks === 0): ?>
<div class="alert alert-info"><i class="fa-solid fa-circle-info"></i>
  No click data yet. UTM tracking starts recording when clients visit via IB referral links containing UTM parameters.
  IB referral links are: <code><?= defined('USER_URL') ? USER_URL : '' ?>/register?ref=IB_CODE&utm_source=…&utm_medium=…&utm_campaign=…</code>
</div>
<?php endif; ?>

<div class="grid-2" style="margin-bottom:20px">
  <!-- Click trend -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-area"></i> Click & Conversion Trend</h2></div>
    <?php if ($clickTrend): ?>
    <div style="position:relative;height:220px">
      <canvas id="trendChart"></canvas>
    </div>
    <?php else: ?>
    <div class="empty" style="padding:40px">
      <i class="fa-solid fa-chart-area" style="font-size:32px;opacity:.2;display:block;margin-bottom:10px"></i>
      <p>No click data yet for this period.</p>
    </div>
    <?php endif; ?>
  </div>
  <!-- Device breakdown -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-mobile-screen"></i> Device Breakdown</h2></div>
    <?php if ($deviceBreak): ?>
    <div style="position:relative;height:220px">
      <canvas id="deviceChart"></canvas>
    </div>
    <?php else: ?>
    <div class="empty" style="padding:40px">
      <i class="fa-solid fa-mobile-screen" style="font-size:32px;opacity:.2;display:block;margin-bottom:10px"></i>
      <p>No device data yet.</p>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid-2" style="margin-bottom:20px">
  <!-- Top UTM sources -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-link"></i> Traffic Sources (UTM)</h2></div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Source</th><th>Clicks</th><th>Conversions</th><th>CVR</th></tr></thead>
        <tbody>
          <?php if (!$utmSources): ?><tr><td colspan="4" style="text-align:center;padding:20px;color:var(--fg2)">No UTM data</td></tr><?php endif; ?>
          <?php foreach ($utmSources as $u):
            $cvr = $u->cnt > 0 ? round($u->convs / $u->cnt * 100, 1) : 0;
          ?>
          <tr>
            <td><strong><?= e($u->utm_source) ?></strong></td>
            <td><?= number_format($u->cnt) ?></td>
            <td><?= number_format($u->convs) ?></td>
            <td class="<?= $cvr>=5?'text-green':($cvr>=2?'text-orange':'text-red') ?>"><?= $cvr ?>%</td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <!-- Top campaigns -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-bullhorn"></i> Top Campaigns</h2></div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>Campaign</th><th>Source</th><th>Clicks</th><th>Convs</th></tr></thead>
        <tbody>
          <?php if (!$campaigns): ?><tr><td colspan="4" style="text-align:center;padding:20px;color:var(--fg2)">No campaign data</td></tr><?php endif; ?>
          <?php foreach ($campaigns as $c): ?>
          <tr>
            <td><strong style="font-size:12px"><?= e($c->utm_campaign) ?></strong></td>
            <td style="font-size:12px;color:var(--fg2)"><?= e($c->utm_source) ?></td>
            <td><?= number_format($c->clicks) ?></td>
            <td class="text-green"><?= $c->convs ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- Top IBs table -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-medal"></i> IB Performance (<?= $range ?>-day window)</h2></div>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>IB Partner</th>
          <th>Referral Code</th>
          <th>Clicks</th>
          <th>Unique</th>
          <th>Conversions</th>
          <th>CVR</th>
          <th>Clients</th>
          <th>Total Earned</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$topIbs): ?><tr><td colspan="8" class="empty" style="padding:30px">No IB data.</td></tr><?php endif; ?>
        <?php foreach ($topIbs as $ib):
          $cvr = $ib->unique_clicks > 0 ? round($ib->conversions / $ib->unique_clicks * 100, 1) : 0;
        ?>
        <tr>
          <td>
            <a href="client_view?ib=<?= $ib->id ?>" style="color:var(--acc);font-weight:600"><?= e($ib->name) ?></a>
            <div class="tbl-sub"><?= e($ib->email) ?></div>
          </td>
          <td><code style="font-size:12px"><?= e($ib->referral_code) ?></code></td>
          <td><?= number_format((int)$ib->clicks) ?></td>
          <td><?= number_format((int)$ib->unique_clicks) ?></td>
          <td class="text-green"><?= number_format((int)$ib->conversions) ?></td>
          <td class="<?= $cvr>=5?'text-green':($cvr>=2?'text-orange':'text-muted') ?>"><?= $cvr ?>%</td>
          <td><?= number_format((int)$ib->client_count) ?></td>
          <td class="text-green"><?= money((float)$ib->total_commission, 0) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function(){
const isDark = document.documentElement.getAttribute('data-theme')==='dark';
const gc = isDark?'rgba(255,255,255,.06)':'rgba(0,0,0,.06)';
const tc = isDark?'#6b7394':'#64748b';
const baseScales = {
  x:{grid:{color:gc},ticks:{color:tc,font:{size:10}}},
  y:{grid:{color:gc},ticks:{color:tc},beginAtZero:true}
};

// Click & Conversion Trend — only render if canvas exists (data guard in PHP)
var trendEl = document.getElementById('trendChart');
if (trendEl) {
  var days  = <?= json_encode(array_map(fn($r)=>date('M d',strtotime($r->day)),$clickTrend)) ?>;
  var clicks= <?= json_encode(array_map(fn($r)=>(int)$r->clicks,$clickTrend)) ?>;
  var convs = <?= json_encode(array_map(fn($r)=>(int)$r->convs,$clickTrend)) ?>;
  new Chart(trendEl,{
    type:'bar',
    data:{labels:days,datasets:[
      {label:'Clicks',       data:clicks,backgroundColor:'rgba(37,99,235,.65)',borderColor:'rgba(37,99,235,1)',borderWidth:1,borderRadius:4},
      {label:'Registrations',data:convs, backgroundColor:'rgba(5,150,105,.7)', borderColor:'rgba(5,150,105,1)', borderWidth:1,borderRadius:4}
    ]},
    options:{
      responsive:true,
      maintainAspectRatio:false,
      plugins:{legend:{labels:{color:tc,font:{size:11}}}},
      scales:baseScales
    }
  });
}

// Device Breakdown — only render if canvas exists
var devEl = document.getElementById('deviceChart');
if (devEl) {
  var devLabels = <?= json_encode(array_map(fn($r)=>ucfirst($r->device),$deviceBreak)) ?>;
  var devData   = <?= json_encode(array_map(fn($r)=>(int)$r->cnt,$deviceBreak)) ?>;
  new Chart(devEl,{
    type:'doughnut',
    data:{
      labels:devLabels,
      datasets:[{data:devData,backgroundColor:['#2563eb','#059669','#d97706','#7c3aed'],borderWidth:2,borderColor:isDark?'rgba(15,19,35,.68)':'#fff'}]
    },
    options:{
      responsive:true,
      maintainAspectRatio:false,
      cutout:'62%',
      plugins:{legend:{position:'right',labels:{color:tc,font:{size:11},padding:10}}}
    }
  });
}
})();
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
