<?php
/**
 * IB Portal — Commission Calculator
 * Interactive tool to estimate potential commission earnings
 * based on number of clients, average lots, and commission rate.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// Load the IB's commission rate (per lot)
$ibRate = 0;
try {
    // Check per-IB override first
    $override = dbRow("SELECT commission_per_lot FROM crm_ib_commission_overrides WHERE ib_id=? LIMIT 1", [$ib->id]);
    if ($override && $override->commission_per_lot) {
        $ibRate = (float)$override->commission_per_lot;
    } else {
        // Fall back to global flat rate
        $ibRate = (float)(dbVal("SELECT `value` FROM crm_settings WHERE `key`='ib_commission_per_lot'") ?? 0);
    }
} catch(\Throwable $e) {}

// Asset class rates
$assetRates = [];
try {
    $rows = dbRows("SELECT asset_class, commission_per_lot FROM crm_asset_class_rates ORDER BY asset_class");
    foreach ($rows as $r) $assetRates[$r->asset_class] = (float)$r->commission_per_lot;
} catch(\Throwable $e) {}

// IB's actual stats for context
$actualStats = [
    'total_clients' => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?", [$ib->id]),
    'total_lots'    => (float)dbVal("SELECT COALESCE(SUM(lots),0) FROM crm_ib_commissions WHERE ib_id=? AND commission_type='trade'", [$ib->id]),
    'this_month'    => (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND MONTH(created_at)=MONTH(NOW()) AND YEAR(created_at)=YEAR(NOW())", [$ib->id]),
    'total_earned'  => (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?", [$ib->id]),
];

$pageTitle = 'Commission Calculator'; $pageSection = 'commission_calculator';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-calculator"></i>Commission Calculator</h1>
    <div style="font-size:13px;color:var(--fg2)">Estimate your potential earnings based on client trading volume</div>
  </div>
</div>

<!-- Actual Stats Bar -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card blue"><div class="val"><?= $actualStats['total_clients'] ?></div><div class="lbl">Your Clients</div></div>
  <div class="stat-card"><div class="val"><?= number_format($actualStats['total_lots'],2) ?></div><div class="lbl">Total Lots Traded</div></div>
  <div class="stat-card green"><div class="val"><?= money($actualStats['this_month']) ?></div><div class="lbl">Commission This Month</div></div>
  <div class="stat-card"><div class="val"><?= money($actualStats['total_earned']) ?></div><div class="lbl">Total Earned</div></div>
</div>

<div style="display:grid;grid-template-columns:400px 1fr;gap:20px;align-items:start">

<!-- Calculator Panel -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i>Calculator Inputs</h2></div>
  <div style="padding:16px">

    <div class="form-group">
      <label class="form-label">Number of Active Clients</label>
      <input type="range" id="inp-clients" min="1" max="500" value="20" oninput="calc()" style="width:100%;accent-color:var(--acc)">
      <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--fg2);margin-top:2px">
        <span>1</span><strong id="lbl-clients" style="color:var(--acc);font-size:14px">20</strong><span>500</span>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Average Lots per Client per Month</label>
      <input type="range" id="inp-lots" min="0.1" max="50" step="0.1" value="5" oninput="calc()" style="width:100%;accent-color:var(--acc)">
      <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--fg2);margin-top:2px">
        <span>0.1</span><strong id="lbl-lots" style="color:var(--acc);font-size:14px">5</strong><span>50</span>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Commission per Lot (USD)</label>
      <div style="display:flex;gap:8px;align-items:center">
        <input type="number" id="inp-rate" value="<?= $ibRate ?: 5 ?>" min="0" max="100" step="0.5"
               oninput="calc()" class="form-control" style="width:100px">
        <?php if($ibRate): ?>
        <span style="font-size:12px;color:#10b981"><i class="fa-solid fa-check-circle"></i> Your actual rate: $<?= $ibRate ?>/lot</span>
        <?php endif; ?>
      </div>
    </div>

    <?php if($assetRates): ?>
    <div class="form-group">
      <label class="form-label">Asset Class (for rate lookup)</label>
      <select id="inp-asset" class="form-control" onchange="applyAssetRate()">
        <option value="custom">Custom rate</option>
        <?php foreach($assetRates as $cls=>$rate): ?>
        <option value="<?= e($rate) ?>"><?= ucfirst($cls) ?> — $<?= $rate ?>/lot</option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>

    <div class="form-group">
      <label class="form-label">Projection Period</label>
      <div style="display:flex;gap:6px">
        <?php foreach([1=>'1 Month',3=>'3 Months',6=>'6 Months',12=>'1 Year'] as $m=>$l): ?>
        <button type="button" onclick="setPeriod(<?= $m ?>)" id="period-<?= $m ?>"
                class="btn btn-xs <?= $m===1?'btn-primary':'btn-outline' ?>"><?= $l ?></button>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Result Display -->
  <div style="background:var(--inp);border-radius:0 0 12px 12px;padding:20px;text-align:center">
    <div style="font-size:11px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px">Estimated Commission</div>
    <div id="result-main" style="font-size:42px;font-weight:900;color:var(--acc);line-height:1">$0</div>
    <div id="result-period" style="font-size:13px;color:var(--fg2);margin-top:4px">per month</div>
    <div style="margin-top:14px;display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px">
      <div style="background:var(--card);border-radius:8px;padding:10px">
        <div id="res-daily" style="font-size:15px;font-weight:700;color:#10b981">$0</div>
        <div style="font-size:10.5px;color:var(--fg2)">Daily</div>
      </div>
      <div style="background:var(--card);border-radius:8px;padding:10px">
        <div id="res-weekly" style="font-size:15px;font-weight:700;color:#6c8cff">$0</div>
        <div style="font-size:10.5px;color:var(--fg2)">Weekly</div>
      </div>
      <div style="background:var(--card);border-radius:8px;padding:10px">
        <div id="res-annual" style="font-size:15px;font-weight:700;color:#f59e0b">$0</div>
        <div style="font-size:10.5px;color:var(--fg2)">Annual</div>
      </div>
    </div>
  </div>
</div>

<!-- Growth Chart + Breakdown -->
<div style="display:flex;flex-direction:column;gap:18px">

<!-- Growth Projection Chart -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Earnings Projection</h2></div>
  <div style="padding:16px"><canvas id="proj-chart" height="120"></canvas></div>
</div>

<!-- Per-Client Breakdown -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-table"></i>Scenario Comparison</h2></div>
  <div style="padding:14px">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Clients</th><th>Lots/Client/Mo</th><th>Monthly</th><th>Quarterly</th><th>Annual</th></tr></thead>
  <tbody id="scenario-table"></tbody>
  </table>
  </div>
</div>

<!-- Tips -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-lightbulb"></i>Tips to Increase Earnings</h2></div>
  <div style="padding:14px;display:flex;flex-direction:column;gap:10px;font-size:13px">
    <?php foreach([
      ['fa-user-plus','Recruit More Clients','Use your referral links and marketing materials to grow your client base.'],
      ['fa-graduation-cap','Educate Your Clients','Clients who understand trading better tend to trade more frequently.'],
      ['fa-handshake','Recruit Sub-IBs','Earn from your sub-IB network — their clients\' trading also contributes to your commissions.'],
      ['fa-chart-line','Focus on Active Traders','Prioritize clients with consistent monthly trading activity.'],
    ] as [$ico,$t,$d]): ?>
    <div style="display:flex;gap:10px;align-items:flex-start">
      <i class="fa-solid <?= $ico ?>" style="color:var(--acc);flex-shrink:0;margin-top:2px"></i>
      <div><div style="font-weight:700"><?= $t ?></div><div style="font-size:12px;color:var(--fg2)"><?= $d ?></div></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _period = 1;
var _projChart = null;

function fmt(n) {
  return '$' + parseFloat(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
}

function calc() {
  var clients = parseFloat(document.getElementById('inp-clients').value) || 0;
  var lots    = parseFloat(document.getElementById('inp-lots').value)    || 0;
  var rate    = parseFloat(document.getElementById('inp-rate').value)    || 0;

  document.getElementById('lbl-clients').textContent = Math.round(clients);
  document.getElementById('lbl-lots').textContent    = lots.toFixed(1);

  var monthly  = clients * lots * rate;
  var daily    = monthly / 30;
  var weekly   = monthly / 4.33;
  var annual   = monthly * 12;
  var total    = monthly * _period;

  document.getElementById('result-main').textContent   = fmt(total);
  document.getElementById('result-period').textContent = 'over ' + (_period===1?'1 month':_period+' months');
  document.getElementById('res-daily').textContent     = fmt(daily);
  document.getElementById('res-weekly').textContent    = fmt(weekly);
  document.getElementById('res-annual').textContent    = fmt(annual);

  // Projection chart
  var labels=[], data=[];
  for(var i=1;i<=Math.max(_period,12);i++) { labels.push('Mo '+i); data.push(+(monthly*i).toFixed(2)); }

  if (_projChart) _projChart.destroy();
  _projChart = new Chart(document.getElementById('proj-chart'), {
    type: 'line',
    data: {
      labels: labels,
      datasets: [{ label:'Cumulative Earnings', data:data, borderColor:'#6c8cff',
        backgroundColor:'rgba(108,140,255,.15)', fill:true, tension:.4, pointRadius:3 }]
    },
    options: {
      responsive:true, maintainAspectRatio:true,
      plugins:{ legend:{display:false} },
      scales:{
        x:{ ticks:{color:'rgba(255,255,255,.5)',font:{size:10}}, grid:{color:'rgba(255,255,255,.05)'} },
        y:{ ticks:{color:'rgba(255,255,255,.5)',font:{size:10},callback:v=>'$'+v.toLocaleString()}, grid:{color:'rgba(255,255,255,.07)'} }
      }
    }
  });

  // Scenario table
  var scenarios = [[10,3],[20,5],[50,10],[100,15],[200,20],[500,30]];
  var tbody = document.getElementById('scenario-table');
  tbody.innerHTML = '';
  scenarios.forEach(function(s) {
    var mo = s[0]*s[1]*rate;
    var tr = '<tr><td>'+s[0]+'</td><td>'+s[1]+'</td>'
      + '<td style="font-weight:700;color:'+(mo>monthly?'#10b981':'var(--fg)')+'">'+fmt(mo)+'</td>'
      + '<td style="color:var(--fg2)">'+fmt(mo*3)+'</td>'
      + '<td style="color:var(--acc)">'+fmt(mo*12)+'</td></tr>';
    tbody.innerHTML += tr;
  });
}

function setPeriod(m) {
  _period = m;
  document.querySelectorAll('[id^="period-"]').forEach(function(b){
    b.className = 'btn btn-xs ' + (b.id === 'period-'+m ? 'btn-primary' : 'btn-outline');
  });
  calc();
}

function applyAssetRate() {
  var v = document.getElementById('inp-asset').value;
  if (v !== 'custom') document.getElementById('inp-rate').value = v;
  calc();
}

// Initial calc
calc();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
