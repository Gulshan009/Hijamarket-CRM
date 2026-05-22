<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Analytics Dashboard';
$pageSection = 'analytics';

// ── Date range ─────────────────────────────────────────────────────────────
$range  = $_GET['range'] ?? '30';
$custom = $range === 'custom';
$dateFrom = $custom ? ($_GET['from'] ?? date('Y-m-d', strtotime('-30 days'))) : date('Y-m-d', strtotime("-{$range} days"));
$dateTo   = $custom ? ($_GET['to']   ?? date('Y-m-d')) : date('Y-m-d');
$prevFrom = date('Y-m-d', strtotime($dateFrom) - (strtotime($dateTo) - strtotime($dateFrom)));
$prevTo   = date('Y-m-d', strtotime($dateFrom) - 86400);

// ── Demo scope helpers ─────────────────────────────────────────────────────
$_ac  = isDemoMode() ? ' AND is_demo=1' : '';
$_ad  = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$_adj = isDemoMode() ? ' AND c.is_demo=1' : '';

// ── KPI cards ──────────────────────────────────────────────────────────────
$totalClients    = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE 1=1$_ac");
$newClients      = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE DATE(created_at) BETWEEN ? AND ?$_ac", [$dateFrom, $dateTo]);
$prevNewClients  = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE DATE(created_at) BETWEEN ? AND ?$_ac", [$prevFrom, $prevTo]);

$totalDeposited  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad", [$dateFrom, $dateTo]);
$prevDeposited   = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad", [$prevFrom, $prevTo]);

$totalWithdrawn  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad", [$dateFrom, $dateTo]);
$netFlow         = $totalDeposited - $totalWithdrawn;

$activeTraders   = (int)dbVal("SELECT COUNT(DISTINCT client_id) FROM crm_deposits WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad", [$dateFrom, $dateTo]);

$newLeads        = isDemoMode() ? 0 : (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE DATE(created_at) BETWEEN ? AND ?", [$dateFrom, $dateTo]);
$convertedLeads  = isDemoMode() ? 0 : (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status='live_funded' AND DATE(COALESCE(last_activity_at, created_at)) BETWEEN ? AND ?", [$dateFrom, $dateTo]);
$convRate        = $newLeads > 0 ? round($convertedLeads / $newLeads * 100, 1) : 0;

$openTickets     = (int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status='open'" . (isDemoMode() ? " AND user_id IN (SELECT id FROM crm_clients WHERE is_demo=1)" : ''));
$pendingKyc      = (int)dbVal("SELECT COUNT(*) FROM crm_documents WHERE status='pending'$_ad");
$pendingDep      = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending'$_ad");

// ── Pct change helper ──────────────────────────────────────────────────────
function pctChange(float $prev, float $curr): string {
    if ($prev == 0) return $curr > 0 ? '<span class="text-green">+100%</span>' : '<span class="text-muted">—</span>';
    $p = (($curr - $prev) / $prev) * 100;
    $cls = $p >= 0 ? 'text-green' : 'text-red';
    $ico = $p >= 0 ? 'fa-arrow-trend-up' : 'fa-arrow-trend-down';
    return '<span class="'.$cls.'"><i class="fa-solid '.$ico.'"></i> '.($p >= 0 ? '+' : '').round($p, 1).'%</span>';
}

// ── Daily deposit/withdrawal trend (last 30 or range days) ────────────────
$trendDays = min((int)$range ?: 30, 90);
$trendRows = dbRows("
    SELECT d.day, COALESCE(dep.total,0) AS deposits, COALESCE(wd.total,0) AS withdrawals
    FROM (
        SELECT DATE(created_at) AS day FROM crm_deposits
        WHERE DATE(created_at) BETWEEN ? AND ?$_ad
        UNION SELECT DATE(created_at) FROM crm_withdrawals
        WHERE DATE(created_at) BETWEEN ? AND ?$_ad
    ) d
    LEFT JOIN (SELECT DATE(created_at) AS day, SUM(amount) AS total FROM crm_deposits WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad GROUP BY DATE(created_at)) dep ON dep.day=d.day
    LEFT JOIN (SELECT DATE(created_at) AS day, SUM(amount) AS total FROM crm_withdrawals WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad GROUP BY DATE(created_at)) wd ON wd.day=d.day
    ORDER BY d.day ASC",
    [$dateFrom,$dateTo,$dateFrom,$dateTo,$dateFrom,$dateTo,$dateFrom,$dateTo]);

// ── Client growth (monthly, last 12 months) ───────────────────────────────
$growthRows = dbRows("
    SELECT DATE_FORMAT(created_at,'%Y-%m') AS mo, COUNT(*) AS cnt
    FROM crm_clients WHERE created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)$_ac
    GROUP BY mo ORDER BY mo ASC");

// ── Deposit volume by country ─────────────────────────────────────────────
$countryRows = dbRows("
    SELECT c.country, COUNT(DISTINCT d.client_id) AS clients, SUM(d.amount) AS volume
    FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id
    WHERE d.status='approved' AND DATE(d.created_at) BETWEEN ? AND ?$_adj
    GROUP BY c.country ORDER BY volume DESC LIMIT 10",
    [$dateFrom, $dateTo]);

// ── Lead pipeline funnel ──────────────────────────────────────────────────
$funnelStages = ['new','contacted','qualified','demo_funded','live_funded'];
$funnelCounts = [];
foreach ($funnelStages as $s) {
    $funnelCounts[$s] = isDemoMode() ? 0 : (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status=?", [$s]);
}

// ── Top deposit methods ───────────────────────────────────────────────────
$methodRows = dbRows("
    SELECT method, COUNT(*) AS cnt, SUM(amount) AS vol
    FROM crm_deposits WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad
    GROUP BY method ORDER BY vol DESC LIMIT 8",
    [$dateFrom, $dateTo]);

// ── KYC conversion rate ───────────────────────────────────────────────────
$kycTotal    = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE 1=1$_ac");
$kycApproved = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='approved'$_ac");
$kycPct      = $kycTotal > 0 ? round($kycApproved / $kycTotal * 100) : 0;

// ── Avg deposit value ────────────────────────────────────────────────────
$avgDeposit = (float)dbVal("SELECT AVG(amount) FROM crm_deposits WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?$_ad", [$dateFrom, $dateTo]);

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-line"></i> Analytics Dashboard</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Analytics</div>
  </div>
  <div class="page-hdr-right">
    <form method="GET" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
      <select name="range" class="form-control" style="width:140px" onchange="if(this.value!=='custom'){this.form.submit()}else{document.getElementById('custom-range').style.display='flex'}">
        <?php foreach(['7'=>'Last 7 days','14'=>'Last 14 days','30'=>'Last 30 days','60'=>'Last 60 days','90'=>'Last 90 days','custom'=>'Custom range'] as $v=>$l): ?>
        <option value="<?= $v ?>" <?= $range==$v?'selected':'' ?>><?= $l ?></option>
        <?php endforeach; ?>
      </select>
      <div id="custom-range" style="display:<?= $custom?'flex':'none' ?>;gap:6px;align-items:center">
        <input type="date" name="from" class="form-control" style="width:140px" value="<?= e($dateFrom) ?>">
        <span style="color:var(--fg2)">–</span>
        <input type="date" name="to" class="form-control" style="width:140px" value="<?= e($dateTo) ?>">
      </div>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-magnifying-glass"></i> Apply</button>
    </form>
  </div>
</div>

<!-- KPI strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr))">
  <div class="stat-card">
    <div class="val"><?= number_format($newClients) ?></div>
    <div class="lbl">New Clients</div>
    <div class="sub"><?= pctChange($prevNewClients, $newClients) ?> vs prev period</div>
    <i class="fa-solid fa-user-plus stat-icon"></i>
  </div>
  <div class="stat-card green">
    <div class="val"><?= money($totalDeposited, 0) ?></div>
    <div class="lbl">Deposits</div>
    <div class="sub"><?= pctChange($prevDeposited, $totalDeposited) ?> vs prev period</div>
    <i class="fa-solid fa-download stat-icon"></i>
  </div>
  <div class="stat-card red">
    <div class="val"><?= money($totalWithdrawn, 0) ?></div>
    <div class="lbl">Withdrawals</div>
    <div class="sub">Net flow: <?= money($netFlow, 0) ?></div>
    <i class="fa-solid fa-upload stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= number_format($activeTraders) ?></div>
    <div class="lbl">Active Depositors</div>
    <div class="sub">in selected period</div>
    <i class="fa-solid fa-users stat-icon"></i>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= money($avgDeposit) ?></div>
    <div class="lbl">Avg Deposit</div>
    <div class="sub">per transaction</div>
    <i class="fa-solid fa-coins stat-icon"></i>
  </div>
  <div class="stat-card purple">
    <div class="val"><?= $convRate ?>%</div>
    <div class="lbl">Lead Conversion</div>
    <div class="sub"><?= $convertedLeads ?> of <?= $newLeads ?> leads</div>
    <i class="fa-solid fa-filter stat-icon"></i>
  </div>
  <div class="stat-card sky">
    <div class="val"><?= $kycPct ?>%</div>
    <div class="lbl">KYC Approval Rate</div>
    <div class="sub"><?= number_format($kycApproved) ?> / <?= number_format($kycTotal) ?> clients</div>
    <i class="fa-solid fa-id-card stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= number_format($totalClients) ?></div>
    <div class="lbl">Total Clients</div>
    <div class="sub"><?= number_format($pendingKyc) ?> KYC pending</div>
    <i class="fa-solid fa-address-book stat-icon"></i>
  </div>
</div>

<!-- Alerts row -->
<?php if ($pendingDep || $openTickets || $pendingKyc): ?>
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px">
  <?php if ($pendingDep): ?><a href="deposits" class="btn btn-warning btn-sm"><i class="fa-solid fa-download"></i> <?= $pendingDep ?> Pending Deposits</a><?php endif; ?>
  <?php if ($openTickets): ?><a href="tickets" class="btn btn-primary btn-sm"><i class="fa-solid fa-headset"></i> <?= $openTickets ?> Open Tickets</a><?php endif; ?>
  <?php if ($pendingKyc): ?><a href="kyc" class="btn btn-sm btn-outline"><i class="fa-solid fa-id-card"></i> <?= $pendingKyc ?> KYC Reviews</a><?php endif; ?>
</div>
<?php endif; ?>

<!-- Charts row -->
<div class="grid-2-1" style="margin-bottom:20px">
  <!-- Deposit / withdrawal trend -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-chart-area"></i> Deposit & Withdrawal Trend</h2>
    </div>
    <div style="position:relative;height:220px"><canvas id="trendChart"></canvas></div>
  </div>
  <!-- Lead pipeline funnel -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-filter"></i> Lead Pipeline</h2>
    </div>
    <div style="padding:10px 0">
      <?php
      $funLabels = ['new'=>'New','contacted'=>'Contacted','qualified'=>'Qualified','demo_funded'=>'Demo Funded','live_funded'=>'Live Funded'];
      $funColors = ['new'=>'var(--acc)','contacted'=>'var(--sky)','qualified'=>'var(--pur)','demo_funded'=>'var(--ora)','live_funded'=>'var(--green)'];
      $maxFun = max(1, max($funnelCounts));
      foreach ($funnelCounts as $stage => $cnt):
      $pct = round($cnt / $maxFun * 100);
      ?>
      <div style="margin-bottom:14px">
        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:4px">
          <span style="font-weight:600;color:var(--fg2)"><?= $funLabels[$stage] ?></span>
          <span style="font-weight:700;color:var(--fg)"><?= number_format($cnt) ?></span>
        </div>
        <div class="progress">
          <div class="progress-bar" style="width:<?= $pct ?>%;background:<?= $funColors[$stage] ?>"></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="grid-2" style="margin-bottom:20px">
  <!-- Client growth -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-users"></i> Client Growth (12 months)</h2>
    </div>
    <div style="position:relative;height:200px"><canvas id="growthChart"></canvas></div>
  </div>
  <!-- Top countries -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-globe"></i> Top Countries by Volume</h2>
    </div>
    <div class="table-wrap">
      <table>
        <thead><tr><th>#</th><th>Country</th><th>Clients</th><th>Volume</th></tr></thead>
        <tbody>
          <?php foreach ($countryRows as $i => $r): ?>
          <tr>
            <td style="color:var(--fg2);font-size:12px"><?= $i+1 ?></td>
            <td><strong><?= e($r->country ?: '—') ?></strong></td>
            <td><?= number_format((int)$r->clients) ?></td>
            <td class="text-green"><?= money((float)$r->volume, 0) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$countryRows): ?>
          <tr><td colspan="4" class="empty" style="padding:20px;text-align:center;color:var(--fg2)">No data for selected period</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="grid-2" style="margin-bottom:20px">
  <!-- Payment methods -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-credit-card"></i> Deposit Methods</h2>
    </div>
    <div style="position:relative;height:200px"><canvas id="methodChart"></canvas></div>
  </div>
  <!-- Operational summary -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-gauge-high"></i> Operational Summary</h2>
    </div>
    <?php
    $opStats = [
      ['Avg Time to Approve Deposit', function() use ($dateFrom,$dateTo) {
          $r = dbVal("SELECT AVG(TIMESTAMPDIFF(MINUTE,created_at,processed_at)) FROM crm_deposits WHERE status='approved' AND processed_at IS NOT NULL AND DATE(created_at) BETWEEN ? AND ?", [$dateFrom,$dateTo]);
          return $r ? round($r).' min' : '—';
      }],
      ['Deposits Auto-Approved', function() use ($dateFrom,$dateTo) {
          try { return number_format((int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE auto_approved=1 AND DATE(created_at) BETWEEN ? AND ?", [$dateFrom,$dateTo])); } catch(\Throwable $e){ return '—'; }
      }],
      ['Withdrawals Rejected', function() use ($dateFrom,$dateTo) {
          return number_format((int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE status='rejected' AND DATE(created_at) BETWEEN ? AND ?", [$dateFrom,$dateTo]));
      }],
      ['Tickets Resolved', function() use ($dateFrom,$dateTo) {
          return number_format((int)dbVal("SELECT COUNT(*) FROM crm_tickets WHERE status='resolved' AND DATE(updated_at) BETWEEN ? AND ?", [$dateFrom,$dateTo]));
      }],
      ['Leverage Changes Approved', function() use ($dateFrom,$dateTo) {
          return number_format((int)dbVal("SELECT COUNT(*) FROM crm_leverage_requests WHERE status='approved' AND DATE(created_at) BETWEEN ? AND ?", [$dateFrom,$dateTo]));
      }],
      ['Active CT Subscriptions', function() {
          try { return number_format((int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE status='active'")); } catch(\Throwable $e){ return '—'; }
      }],
    ];
    ?>
    <div class="info-table">
      <?php foreach ($opStats as [$lbl, $fn]): ?>
      <div class="info-row">
        <span class="info-key"><?= $lbl ?></span>
        <span class="info-val" style="font-weight:600"><?= $fn() ?></span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function(){
const isDark = document.documentElement.getAttribute('data-theme')==='dark';
const gridColor = isDark ? 'rgba(255,255,255,.06)' : 'rgba(0,0,0,.06)';
const textColor = isDark ? '#6b7394' : '#64748b';
const baseOpts = {
  responsive:true, maintainAspectRatio:false,
  plugins:{legend:{labels:{color:textColor,font:{family:'Inter',size:11}}}},
  scales:{
    x:{grid:{color:gridColor},ticks:{color:textColor,font:{size:10}}},
    y:{grid:{color:gridColor},ticks:{color:textColor,font:{size:10},callback:v=>'$'+v.toLocaleString()}}
  }
};

// Trend chart
const tDays  = <?= json_encode(array_map(fn($r)=>date('M d',strtotime($r->day)),$trendRows)) ?>;
const tDep   = <?= json_encode(array_map(fn($r)=>(float)$r->deposits,$trendRows)) ?>;
const tWd    = <?= json_encode(array_map(fn($r)=>(float)$r->withdrawals,$trendRows)) ?>;
new Chart(document.getElementById('trendChart'),{
  type:'bar',
  data:{labels:tDays,datasets:[
    {label:'Deposits',data:tDep,backgroundColor:'rgba(5,150,105,.7)',borderColor:'rgba(5,150,105,1)',borderWidth:1,borderRadius:4},
    {label:'Withdrawals',data:tWd,backgroundColor:'rgba(220,38,38,.55)',borderColor:'rgba(220,38,38,.9)',borderWidth:1,borderRadius:4}
  ]},
  options:{...baseOpts,plugins:{...baseOpts.plugins,tooltip:{callbacks:{label:ctx=>'$'+ctx.parsed.y.toLocaleString()}}}}
});

// Growth chart
const gMo  = <?= json_encode(array_map(fn($r)=>$r->mo,$growthRows)) ?>;
const gCnt = <?= json_encode(array_map(fn($r)=>(int)$r->cnt,$growthRows)) ?>;
new Chart(document.getElementById('growthChart'),{
  type:'line',
  data:{labels:gMo,datasets:[{
    label:'New Clients',data:gCnt,borderColor:'rgba(37,99,235,1)',backgroundColor:'rgba(37,99,235,.1)',fill:true,tension:.4,pointRadius:4
  }]},
  options:{...baseOpts,scales:{...baseOpts.scales,y:{...baseOpts.scales.y,ticks:{...baseOpts.scales.y.ticks,callback:v=>v}}}}
});

// Method doughnut
const mLabels = <?= json_encode(array_map(fn($r)=>ucwords($r->method),$methodRows)) ?>;
const mVols   = <?= json_encode(array_map(fn($r)=>(float)$r->vol,$methodRows)) ?>;
const mPalette= ['#2563eb','#059669','#d97706','#7c3aed','#0284c7','#e11d48','#f59e0b','#64748b'];
new Chart(document.getElementById('methodChart'),{
  type:'doughnut',
  data:{labels:mLabels,datasets:[{data:mVols,backgroundColor:mPalette,borderWidth:2,borderColor:isDark?'rgba(15,19,35,.68)':'#ffffff'}]},
  options:{responsive:true,maintainAspectRatio:false,cutout:'62%',
    plugins:{legend:{position:'right',labels:{color:textColor,font:{family:'Inter',size:11},padding:10}},
    tooltip:{callbacks:{label:ctx=>' $'+ctx.parsed.toLocaleString()}}}}
});
})();
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
