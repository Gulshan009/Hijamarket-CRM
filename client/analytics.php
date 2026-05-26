<?php
/**
 * Client Portal — Personal Analytics
 * Equity curve, deposit/withdrawal history, P&L timeline, asset class breakdown.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// ── Date range ────────────────────────────────────────────────────────────────
$preset   = $_GET['preset'] ?? '30';
$dateFrom = trim($_GET['from'] ?? '');
$dateTo   = trim($_GET['to']   ?? '');
if (!$dateFrom || !$dateTo) {
    $days = max(7, min(365, (int)$preset));
    $dateFrom = date('Y-m-d', strtotime("-{$days} days"));
    $dateTo   = date('Y-m-d');
}
$dfDt = $dateFrom.' 00:00:00';
$dtDt = $dateTo.' 23:59:59';

// ── MT5 accounts ──────────────────────────────────────────────────────────────
$accounts   = getClientAccounts($client->id);
$allLogins  = array_map(fn($a) => (int)$a->mt5_login, array_filter($accounts, fn($a) => $a->mt5_login > 0));
if ($client->mt5_login && !in_array((int)$client->mt5_login, $allLogins)) {
    $allLogins[] = (int)$client->mt5_login;
}

// ── Live MT5 data ─────────────────────────────────────────────────────────────
$totalBalance = 0; $totalEquity = 0; $totalFreeMargin = 0; $openPositions = 0;
foreach($allLogins as $login) {
    $d = apiGet("/api/account/$login") ?: [];
    $totalBalance    += (float)($d['balance']    ?? 0);
    $totalEquity     += (float)($d['equity']     ?? 0);
    $totalFreeMargin += (float)($d['freeMargin'] ?? 0);
    $posR = apiGet("/api/position/$login");
    $openPositions += count($posR['positions'] ?? []);
}
$floatPnL = $totalEquity - $totalBalance;

// ── Deposit / Withdrawal daily series ────────────────────────────────────────
function buildClientDailySeries(string $from, string $to, string $sql, array $params): array {
    $rows = dbRows($sql, $params);
    $map  = []; foreach($rows as $r) $map[$r->d] = (float)$r->v;
    $labels = $daily = $accum = [];
    $running = 0;
    for($cur=strtotime($from); $cur<=strtotime($to); $cur=strtotime('+1 day',$cur)) {
        $d = date('Y-m-d', $cur);
        $v = $map[$d] ?? 0;
        $running += $v;
        $labels[]  = date('d M', $cur);
        $daily[]   = round($v, 2);
        $accum[]   = round($running, 2);
    }
    return compact('labels','daily','accum');
}

$depData = buildClientDailySeries($dateFrom, $dateTo,
    "SELECT DATE(created_at) AS d, COALESCE(SUM(amount),0) AS v FROM crm_deposits WHERE client_id=? AND status='approved' AND created_at BETWEEN ? AND ? GROUP BY d",
    [$client->id, $dfDt, $dtDt]);

$wdData = buildClientDailySeries($dateFrom, $dateTo,
    "SELECT DATE(created_at) AS d, COALESCE(SUM(amount),0) AS v FROM crm_withdrawals WHERE client_id=? AND status='approved' AND created_at BETWEEN ? AND ? GROUP BY d",
    [$client->id, $dfDt, $dtDt]);

// Net equity curve (deposits - withdrawals cumulative)
$netData = [
    'labels' => $depData['labels'],
    'accum'  => array_map(fn($d,$w) => round($d-$w, 2), $depData['accum'], $wdData['accum']),
    'daily'  => array_map(fn($d,$w) => round($d-$w, 2), $depData['daily'], $wdData['daily']),
];

// Commission earned from copy trading profits (if any)
try {
    $ctProfitData = buildClientDailySeries($dateFrom, $dateTo,
        "SELECT DATE(credited_at) AS d, COALESCE(SUM(profit_amount),0) AS v FROM mlm_system.mlm_ct_profits WHERE mt5_account_id IN (".implode(',',array_fill(0,count($allLogins)?:1,'?')).") AND credited_at BETWEEN ? AND ? GROUP BY d",
        array_merge($allLogins ?: [0], [$dfDt, $dtDt])
    );
} catch (\Throwable $e) {
    $ctProfitData = ['labels'=>[],'daily'=>[],'accum'=>[]];
}

// Summary KPIs
$totDep   = array_sum($depData['daily']);
$totWd    = array_sum($wdData['daily']);
$totNet   = $totDep - $totWd;
$txnCount = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id=? AND status='approved' AND created_at BETWEEN ? AND ?", [$client->id,$dfDt,$dtDt])
          + (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE client_id=? AND status='approved' AND created_at BETWEEN ? AND ?", [$client->id,$dfDt,$dtDt]);

// Recent trades
$recentTrades = [];
foreach(array_slice($allLogins, 0, 3) as $login) {
    $r = apiGet("/api/history/$login?limit=10");
    foreach(($r['deals']??$r['history']??[]) as $deal) {
        $deal['_login'] = $login;
        $recentTrades[] = $deal;
    }
}
usort($recentTrades, fn($a,$b) => ($b['CloseTime']??$b['time']??0) <=> ($a['CloseTime']??$a['time']??0));
$recentTrades = array_slice($recentTrades, 0, 20);

$pageTitle = 'My Analytics'; $pageSection = 'analytics';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-line"></i>My Analytics</h1>
    <div style="font-size:13px;color:var(--fg2)">Personal performance overview — <?= date('d M Y', strtotime($dateFrom)) ?> to <?= date('d M Y', strtotime($dateTo)) ?></div>
  </div>
</div>

<!-- Date Range Presets -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;align-items:center">
  <?php foreach([7=>'7d',14=>'14d',30=>'30d',90=>'90d',180=>'6mo',365=>'1yr'] as $d=>$lbl): ?>
  <a href="?preset=<?=$d?>" style="padding:5px 12px;border-radius:20px;border:1.5px solid <?= $preset==(string)$d&&!($_GET['from']??'')?'var(--acc)':'var(--bor)' ?>;background:<?= $preset==(string)$d&&!($_GET['from']??'')?'var(--acc-g)':'var(--card)' ?>;color:<?= $preset==(string)$d&&!($_GET['from']??'')?'var(--acc)':'var(--fg)' ?>;text-decoration:none;font-size:12px;font-weight:600"><?=$lbl?></a>
  <?php endforeach; ?>
  <form method="get" style="display:flex;gap:6px;align-items:center;margin-left:8px">
    <input type="date" name="from" class="form-control" style="height:32px;font-size:12px;width:135px" value="<?=e($dateFrom)?>">
    <span style="color:var(--fg2)">→</span>
    <input type="date" name="to"   class="form-control" style="height:32px;font-size:12px;width:135px" value="<?=e($dateTo)?>">
    <button type="submit" class="btn btn-primary" style="height:32px;font-size:12px;padding:0 12px"><i class="fa-solid fa-filter"></i></button>
  </form>
</div>

<!-- Live Account KPIs -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card green">
    <div class="val" id="cl-balance"><?= money($totalBalance) ?></div>
    <div class="lbl">Balance <button onclick="refreshLive()" style="background:none;border:none;cursor:pointer;color:var(--fg2);font-size:10px;padding:0 2px"><i class="fa-solid fa-arrows-rotate fa-xs" id="cl-refresh-icon"></i></button></div>
  </div>
  <div class="stat-card <?= $totalEquity>=$totalBalance?'green':'red' ?>">
    <div class="val" id="cl-equity"><?= money($totalEquity) ?></div>
    <div class="lbl">Equity</div>
  </div>
  <div class="stat-card <?= $floatPnL>=0?'green':'red' ?>">
    <div class="val" id="cl-fpnl"><?= ($floatPnL>=0?'+':'').money($floatPnL) ?></div>
    <div class="lbl">Floating P&amp;L</div>
  </div>
  <div class="stat-card blue">
    <div class="val"><?= $openPositions ?></div>
    <div class="lbl">Open Positions</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($totDep) ?></div>
    <div class="lbl">Deposited (period)</div>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= money($totWd) ?></div>
    <div class="lbl">Withdrawn (period)</div>
  </div>
</div>

<!-- Charts -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(440px,1fr));gap:14px;margin-bottom:16px">

<?php
$clientCharts = [
    ['net_equity', 'Net Funded Equity',   $netData,    '#3b82f6','money'],
    ['deposits',   'Deposits',            $depData,    '#10b981','money'],
    ['withdrawals','Withdrawals',         $wdData,     '#ef4444','money'],
];
foreach($clientCharts as [$id,$title,$data,$color,$fmt]):
?>
<div class="card" style="margin-bottom:0">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px">
    <h2 style="color:<?= $color ?>"><?= $title ?></h2>
    <div style="display:flex;gap:6px">
      <span style="font-size:12px;color:var(--fg2)">Total: <strong style="color:<?= $color ?>"><?= money(end($data['accum'])) ?></strong></span>
      <button class="tab-btn active" id="btn_acc_<?= $id ?>" onclick="switchClientChart('<?= $id ?>','acc')" style="padding:3px 10px;font-size:11px">Accum.</button>
      <button class="tab-btn"        id="btn_daily_<?= $id ?>" onclick="switchClientChart('<?= $id ?>','daily')" style="padding:3px 10px;font-size:11px">Daily</button>
    </div>
  </div>
  <div style="padding:12px"><canvas id="chart_<?= $id ?>" height="160"></canvas></div>
</div>
<script>
window._clCharts = window._clCharts || {};
(function(){
  var data = { labels:<?= json_encode($data['labels']) ?>, daily:<?= json_encode($data['daily']) ?>, accum:<?= json_encode($data['accum']) ?>, color:'<?= $color ?>' };
  var ctx  = document.getElementById('chart_<?= $id ?>').getContext('2d');
  var c = new Chart(ctx, {
    type:'line',
    data:{ labels:data.labels, datasets:[{ label:'<?= $title ?>', data:data.accum, borderColor:data.color, backgroundColor:data.color+'15', fill:true, tension:0.4, borderWidth:2, pointRadius:data.labels.length>30?0:2 }] },
    options:{ responsive:true, maintainAspectRatio:false, plugins:{ legend:{display:false}, tooltip:{callbacks:{label:c=>'$'+c.parsed.y.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}) }}}, scales:{ x:{ticks:{maxTicksLimit:8,font:{size:10}},grid:{color:'rgba(128,128,128,.06)'}}, y:{ticks:{font:{size:10},callback:v=>'$'+v},grid:{color:'rgba(128,128,128,.06)'}} } }
  });
  window._clCharts['<?= $id ?>'] = { chart:c, data:data };
})();
</script>
<?php endforeach; ?>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function switchClientChart(id, mode) {
  var dc = window._clCharts[id]; if(!dc) return;
  var c = dc.chart, d = dc.data;
  c.config.type = mode==='acc' ? 'line' : 'bar';
  c.data.datasets[0].data = mode==='acc' ? d.accum : d.daily;
  c.data.datasets[0].fill = mode==='acc';
  c.data.datasets[0].tension = mode==='acc' ? 0.4 : 0;
  c.data.datasets[0].backgroundColor = mode==='acc' ? d.color+'15' : d.color+'99';
  c.update();
  document.getElementById('btn_acc_'+id).classList.toggle('active',mode==='acc');
  document.getElementById('btn_daily_'+id).classList.toggle('active',mode==='daily');
}

// Live refresh
function refreshLive() {
  var icon = document.getElementById('cl-refresh-icon');
  if(icon) icon.classList.add('fa-spin');
  var logins = <?= json_encode($allLogins) ?>;
  if(!logins.length){if(icon)icon.classList.remove('fa-spin');return;}
  fetch('<?= USER_BASE ?>/ajax_ct_chart.php?action=live_pnl&logins='+logins.join(','))
    .then(r=>r.json())
    .then(function(d){
      var b=0,e=0;
      logins.forEach(function(l){if(d[l]){b+=parseFloat(d[l].balance||0);e+=parseFloat(d[l].equity||0);}});
      function fm(v){return(v<0?'-$':'$')+Math.abs(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});}
      var be=document.getElementById('cl-balance'),ee=document.getElementById('cl-equity'),pe=document.getElementById('cl-fpnl');
      if(be)be.textContent=fm(b);
      if(ee)ee.textContent=fm(e);
      if(pe){var pl=e-b;pe.textContent=(pl>=0?'+':'')+fm(pl);}
    })
    .catch(()=>{})
    .finally(()=>{if(icon)icon.classList.remove('fa-spin');});
}
</script>

<?php if($recentTrades): ?>
<!-- Recent Closed Trades -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Recent Closed Trades</h2></div>
  <div class="table-wrap"><table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>MT5</th><th>Symbol</th><th>Type</th><th>Lots</th><th>Open</th><th>Close</th><th>P&amp;L</th><th>Commission</th>
  </tr></thead>
  <tbody>
  <?php foreach($recentTrades as $t):
    $profit = (float)($t['Profit']??$t['profit']??0);
    $comm   = (float)($t['Commission']??$t['commission']??0);
    $type   = strtolower($t['Type']??$t['type']??'');
    $buyColor = '#10b981'; $sellColor = '#ef4444';
    $typeLabel = match($type){ 'buy','0','long'=>'BUY', 'sell','1','short'=>'SELL', default=>strtoupper($type) };
    $typeColor = in_array($type,['buy','0','long']) ? $buyColor : $sellColor;
    $closeTime = $t['CloseTime']??$t['closeTime']??$t['time']??0;
    $openTime  = $t['OpenTime'] ??$t['openTime'] ??0;
  ?>
  <tr>
    <td><code style="font-size:11px">#<?= $t['_login'] ?></code></td>
    <td style="font-weight:700"><?= e($t['Symbol']??$t['symbol']??'—') ?></td>
    <td><span style="color:<?= $typeColor ?>;font-weight:700;font-size:11px"><?= $typeLabel ?></span></td>
    <td><?= number_format((float)($t['Volume']??$t['volume']??$t['Lots']??0),2) ?></td>
    <td style="font-size:11px;color:var(--fg2)"><?= $openTime ? date('d M H:i', is_numeric($openTime)?(int)$openTime:strtotime($openTime)) : '—' ?></td>
    <td style="font-size:11px;color:var(--fg2)"><?= $closeTime ? date('d M H:i', is_numeric($closeTime)?(int)$closeTime:strtotime($closeTime)) : '—' ?></td>
    <td style="font-weight:700;color:<?= $profit>0?$buyColor:($profit<0?$sellColor:'var(--fg)') ?>"><?= ($profit>0?'+':'').money($profit) ?></td>
    <td style="color:var(--fg2)"><?= $comm ? money($comm) : '—' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
