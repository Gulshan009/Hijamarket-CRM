<?php
/**
 * Client Portal — Account Performance (Equity Curve + P&L)
 * Shows balance history chart, key performance metrics, and trade statistics.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Reload with MT5 fields
$client = dbRow("SELECT id,email,first_name,last_name,mt5_login FROM crm_clients WHERE id=?", [$client->id]);

$accounts = getClientAccounts($client->id);
if ($client->mt5_login && !array_filter($accounts, fn($a)=>(int)$a->mt5_login===(int)$client->mt5_login)) {
    $leg = new stdClass(); $leg->mt5_login=$client->mt5_login; $leg->is_primary=1; $leg->label='Primary';
    array_unshift($accounts, $leg);
}

$selectedLogin = (int)($_GET['login'] ?? ($accounts ? (int)$accounts[0]->mt5_login : (int)$client->mt5_login));
$period        = in_array($_GET['period']??'', ['7d','30d','90d','ytd','all']) ? $_GET['period'] : '30d';

// Fetch MT5 account data
$mt5Data = []; $tradeHistory = [];
$liveBalance = $liveEquity = $liveProfit = 0;

if ($selectedLogin) {
    try {
        $acct = apiGet("/api/account/{$selectedLogin}");
        $liveBalance = (float)($acct['balance'] ?? $acct['Balance'] ?? 0);
        $liveEquity  = (float)($acct['equity']  ?? $acct['Equity']  ?? $liveBalance);
        $liveProfit  = $liveEquity - $liveBalance;
        $mt5Data     = $acct;
    } catch(\Throwable $e) {}

    // Fetch closed trade history
    try {
        $histRes = apiGet("/api/history/{$selectedLogin}?limit=500");
        $deals   = $histRes['deals'] ?? $histRes['history'] ?? [];
        foreach($deals as $d) {
            if (in_array(strtolower($d['Type']??$d['type']??''), ['buy','sell','0','1'])) {
                $tradeHistory[] = $d;
            }
        }
    } catch(\Throwable $e) {}
}

// Build equity curve from deposits + trade P&L
// Use crm_deposits as anchor points + trade history
$dateFrom = match($period) {
    '7d'  => date('Y-m-d', strtotime('-7 days')),
    '30d' => date('Y-m-d', strtotime('-30 days')),
    '90d' => date('Y-m-d', strtotime('-90 days')),
    'ytd' => date('Y-01-01'),
    default => date('Y-m-d', strtotime('-365 days')),
};

// Build daily balance points from deposits/withdrawals
$deposits = dbRows(
    "SELECT amount, processed_at AS dt FROM crm_deposits WHERE client_id=? AND mt5_login=? AND status='approved' AND processed_at >= ? ORDER BY processed_at",
    [$client->id, $selectedLogin, $dateFrom]
);
$withdrawals = dbRows(
    "SELECT amount, processed_at AS dt FROM crm_withdrawals WHERE client_id=? AND mt5_login=? AND status='approved' AND processed_at >= ? ORDER BY processed_at",
    [$client->id, $selectedLogin, $dateFrom]
);

// Group trade P&L by day
$tradePnlByDay = [];
foreach($tradeHistory as $d) {
    $ts  = $d['CloseTime'] ?? $d['closeTime'] ?? $d['Time'] ?? $d['time'] ?? null;
    $pnl = (float)($d['Profit'] ?? $d['profit'] ?? 0);
    if ($ts && $pnl != 0) {
        $day = date('Y-m-d', is_numeric($ts) ? (int)$ts : strtotime($ts));
        if ($day >= $dateFrom) {
            $tradePnlByDay[$day] = ($tradePnlByDay[$day] ?? 0) + $pnl;
        }
    }
}

// Build chart labels (daily from dateFrom to today)
$chartLabels = []; $chartBalance = [];
$days = max(1, (int)round((time() - strtotime($dateFrom)) / 86400));
$runningBal = max(0, $liveBalance - array_sum($tradePnlByDay)); // rough starting estimate
for ($i = 0; $i <= min($days, 180); $i++) {
    $d = date('Y-m-d', strtotime($dateFrom) + $i * 86400);
    $chartLabels[] = date($days > 60 ? 'd M' : 'd M', strtotime($d));
    $runningBal += ($tradePnlByDay[$d] ?? 0);
    // Add deposits, subtract withdrawals
    foreach($deposits as $dep) { if(date('Y-m-d',strtotime($dep->dt)) === $d) $runningBal += (float)$dep->amount; }
    foreach($withdrawals as $wd) { if(date('Y-m-d',strtotime($wd->dt)) === $d) $runningBal -= (float)$wd->amount; }
    $chartBalance[] = round($runningBal, 2);
}

// Key stats from trade history
$wins = $losses = 0; $grossProfit = $grossLoss = 0; $maxDrawdown = 0;
$peak = $liveBalance; $dd = 0;
foreach($tradeHistory as $d) {
    $pnl = (float)($d['Profit'] ?? $d['profit'] ?? 0);
    if ($pnl > 0) { $wins++; $grossProfit += $pnl; }
    elseif ($pnl < 0) { $losses++; $grossLoss += abs($pnl); }
    $peak = max($peak, $liveBalance + $grossProfit - $grossLoss);
    if ($peak > 0) { $dd = ($peak - ($liveBalance + $grossProfit - $grossLoss)) / $peak * 100; $maxDrawdown = max($maxDrawdown, $dd); }
}
$totalTrades = $wins + $losses;
$winRate     = $totalTrades > 0 ? round($wins / $totalTrades * 100, 1) : 0;
$profitFactor = $grossLoss > 0 ? round($grossProfit / $grossLoss, 2) : ($grossProfit > 0 ? '∞' : 0);
$netPnL      = $grossProfit - $grossLoss;

$pageTitle = 'Account Performance'; $pageSection = 'performance';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-line"></i>Account Performance</h1>
    <div style="font-size:13px;color:var(--fg2)">Equity curve and trading statistics for your account</div>
  </div>
</div>

<!-- Account Selector + Period -->
<div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:16px">
  <?php if(count($accounts)>1): ?>
  <div style="display:flex;gap:6px;flex-wrap:wrap">
    <?php foreach($accounts as $a): ?>
    <a href="?login=<?= (int)$a->mt5_login ?>&period=<?= $period ?>"
       style="padding:5px 12px;border-radius:16px;border:1.5px solid <?= $selectedLogin===(int)$a->mt5_login?'var(--acc)':'var(--bor)' ?>;background:<?= $selectedLogin===(int)$a->mt5_login?'var(--acc-g)':'transparent' ?>;color:<?= $selectedLogin===(int)$a->mt5_login?'var(--acc)':'var(--fg2)' ?>;font-size:12.5px;font-weight:600;text-decoration:none">
      MT5 #<?= (int)$a->mt5_login ?><?= $a->is_primary?' ⭐':'' ?>
    </a>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
  <div style="display:flex;gap:6px;margin-left:auto">
    <?php foreach(['7d'=>'7D','30d'=>'30D','90d'=>'3M','ytd'=>'YTD','all'=>'1Y'] as $p=>$l): ?>
    <a href="?login=<?= $selectedLogin ?>&period=<?= $p ?>"
       style="padding:4px 12px;border-radius:12px;border:1.5px solid <?= $period===$p?'var(--acc)':'var(--bor)' ?>;background:<?= $period===$p?'var(--acc-g)':'transparent' ?>;color:<?= $period===$p?'var(--acc)':'var(--fg2)' ?>;font-size:12px;font-weight:600;text-decoration:none"><?= $l ?></a>
    <?php endforeach; ?>
  </div>
</div>

<!-- Live KPIs -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));margin-bottom:18px">
  <div class="stat-card green">
    <div class="val"><?= money($liveBalance) ?></div><div class="lbl">Balance</div></div>
  <div class="stat-card <?= $liveEquity>=$liveBalance?'green':'red' ?>">
    <div class="val"><?= money($liveEquity) ?></div><div class="lbl">Equity</div></div>
  <div class="stat-card <?= $liveProfit>0?'green':($liveProfit<0?'red':'') ?>">
    <div class="val"><?= ($liveProfit>0?'+':'').money($liveProfit) ?></div><div class="lbl">Floating P&amp;L</div></div>
  <?php if($totalTrades): ?>
  <div class="stat-card blue"><div class="val"><?= $totalTrades ?></div><div class="lbl">Total Trades</div></div>
  <div class="stat-card <?= $winRate>=50?'green':'orange' ?>"><div class="val"><?= $winRate ?>%</div><div class="lbl">Win Rate</div></div>
  <div class="stat-card <?= $netPnL>0?'green':'red' ?>"><div class="val"><?= ($netPnL>0?'+':'').money($netPnL) ?></div><div class="lbl">Net P&amp;L</div></div>
  <div class="stat-card"><div class="val"><?= $profitFactor ?></div><div class="lbl">Profit Factor</div></div>
  <div class="stat-card red"><div class="val"><?= round($maxDrawdown,1) ?>%</div><div class="lbl">Max Drawdown</div></div>
  <?php endif; ?>
</div>

<!-- Equity Curve Chart -->
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-area"></i>Equity Curve — <?= match($period){'7d'=>'Last 7 Days','30d'=>'Last 30 Days','90d'=>'Last 3 Months','ytd'=>'Year to Date',default=>'Last Year'} ?></h2></div>
  <?php if(count($chartLabels)<2): ?>
  <div class="empty"><p>Not enough data to display chart. Trade more to see your equity curve.</p></div>
  <?php else: ?>
  <div style="padding:16px"><canvas id="equity-chart" height="100"></canvas></div>
  <?php endif; ?>
</div>

<!-- Win/Loss Bar + Recent Trades -->
<?php if($totalTrades): ?>
<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px">

<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i>Profit Distribution</h2></div>
  <div style="padding:16px">
    <div style="display:flex;gap:10px;margin-bottom:14px">
      <div style="flex:1;text-align:center;background:rgba(16,185,129,.1);border-radius:10px;padding:12px">
        <div style="font-size:22px;font-weight:800;color:#10b981"><?= $wins ?></div>
        <div style="font-size:11px;color:var(--fg2)">Winning Trades</div>
        <div style="font-size:12px;font-weight:700;color:#10b981">+<?= money($grossProfit) ?></div>
      </div>
      <div style="flex:1;text-align:center;background:rgba(239,68,68,.1);border-radius:10px;padding:12px">
        <div style="font-size:22px;font-weight:800;color:#ef4444"><?= $losses ?></div>
        <div style="font-size:11px;color:var(--fg2)">Losing Trades</div>
        <div style="font-size:12px;font-weight:700;color:#ef4444">−<?= money($grossLoss) ?></div>
      </div>
    </div>
    <!-- Win rate bar -->
    <div style="margin-bottom:8px;display:flex;align-items:center;justify-content:space-between;font-size:12px">
      <span>Win Rate</span><span style="font-weight:700;color:<?= $winRate>=50?'#10b981':'#ef4444' ?>"><?= $winRate ?>%</span>
    </div>
    <div style="height:10px;background:rgba(239,68,68,.2);border-radius:5px;overflow:hidden">
      <div style="width:<?= $winRate ?>%;height:100%;background:#10b981;border-radius:5px"></div>
    </div>
  </div>
</div>

<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-list-ol"></i>Recent Trades</h2></div>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12px">
  <thead><tr><th>Symbol</th><th>Type</th><th>Lots</th><th>P&amp;L</th></tr></thead>
  <tbody>
  <?php foreach(array_slice($tradeHistory, 0, 10) as $d):
    $pnl = (float)($d['Profit']??$d['profit']??0);
    $sym = $d['Symbol']??$d['symbol']??'—';
    $vol = (float)($d['Volume']??$d['volume']??0);
    $tp  = strtolower($d['Type']??$d['type']??'');
    $side = in_array($tp,['buy','0']) ? 'BUY' : (in_array($tp,['sell','1'])?'SELL':strtoupper($tp));
  ?>
  <tr>
    <td style="font-weight:700"><?= e($sym) ?></td>
    <td><span style="color:<?= $side==='BUY'?'#10b981':'#ef4444' ?>;font-weight:700;font-size:11.5px"><?= $side ?></span></td>
    <td><?= number_format($vol,2) ?></td>
    <td style="font-weight:700;color:<?= $pnl>0?'#10b981':($pnl<0?'#ef4444':'var(--fg)') ?>">
      <?= $pnl>0?'+':'' ?><?= money($pnl) ?>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
</div>
</div>
<?php endif; ?>

<?php if(count($chartLabels)>=2): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var labels = <?= json_encode($chartLabels) ?>;
var data   = <?= json_encode($chartBalance) ?>;
var ctx    = document.getElementById('equity-chart').getContext('2d');

// Gradient fill
var grad = ctx.createLinearGradient(0,0,0,300);
grad.addColorStop(0, 'rgba(108,140,255,.4)');
grad.addColorStop(1, 'rgba(108,140,255,.02)');

new Chart(ctx, {
  type: 'line',
  data: {
    labels: labels,
    datasets: [{
      label: 'Balance',
      data: data,
      borderColor: '#6c8cff',
      backgroundColor: grad,
      fill: true,
      tension: 0.35,
      pointRadius: labels.length > 60 ? 0 : 3,
      pointHoverRadius: 5,
      borderWidth: 2,
    }]
  },
  options: {
    responsive: true, maintainAspectRatio: true,
    interaction: { mode: 'index', intersect: false },
    plugins: {
      legend: { display: false },
      tooltip: {
        callbacks: {
          label: ctx => 'Balance: $' + ctx.parsed.y.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})
        }
      }
    },
    scales: {
      x: { ticks:{ color:'rgba(255,255,255,.5)', maxTicksLimit:10, font:{size:10} }, grid:{ color:'rgba(255,255,255,.05)' } },
      y: { ticks:{ color:'rgba(255,255,255,.5)', font:{size:10}, callback: v=>'$'+v.toLocaleString() }, grid:{ color:'rgba(255,255,255,.07)' } }
    }
  }
});
</script>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
