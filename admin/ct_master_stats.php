<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Master Performance Stats';
$pageSection = 'ct_masters';

$masterId = (int)($_GET['id'] ?? 0);

// Try both table names that might exist
$master = null;
try { $master = dbRow("SELECT * FROM crm_masters WHERE id=?", [$masterId]); } catch(\Throwable $e){}
if (!$master) {
    try { $master = dbRow("SELECT * FROM ct_masters WHERE id=?", [$masterId]); } catch(\Throwable $e){}
}
if (!$master) { header('Location: ct_masters'); exit; }

$pageTitle = 'Stats: '.($master->name ?? 'Master #'.$masterId);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'add_stat') {
        $date  = trim($_POST['stat_date'] ?? date('Y-m-d'));
        $bal   = (float)($_POST['balance'] ?? 0);
        $eq    = (float)($_POST['equity'] ?? $bal);
        $dp    = (float)($_POST['daily_profit'] ?? 0);
        $cRoi  = (float)($_POST['cumulative_roi'] ?? 0);
        $dd    = (float)($_POST['max_drawdown'] ?? 0);
        $trades= (int)($_POST['trades_count'] ?? 0);
        $wins  = (int)($_POST['winning_trades'] ?? 0);
        $lots  = (float)($_POST['lots_traded'] ?? 0);
        $fol   = (int)($_POST['followers_count'] ?? 0);
        $aum   = (float)($_POST['aum'] ?? 0);

        try {
            dbExec("INSERT INTO crm_ct_master_stats
                (master_id,mt5_login,stat_date,balance,equity,daily_profit,cumulative_roi,max_drawdown,trades_count,winning_trades,lots_traded,followers_count,aum)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE balance=VALUES(balance),equity=VALUES(equity),daily_profit=VALUES(daily_profit),
                cumulative_roi=VALUES(cumulative_roi),max_drawdown=VALUES(max_drawdown),
                trades_count=VALUES(trades_count),winning_trades=VALUES(winning_trades),
                lots_traded=VALUES(lots_traded),followers_count=VALUES(followers_count),aum=VALUES(aum)",
                [$masterId,(int)($master->mt5_login??0),$date,$bal,$eq,$dp,$cRoi,$dd,$trades,$wins,$lots,$fol,$aum]);
            $_SESSION['flash'] = ['msg'=>'Stat entry saved.','type'=>'success'];
        } catch(\Throwable $e) {
            $_SESSION['flash'] = ['msg'=>'Error: '.$e->getMessage(),'type'=>'danger'];
        }
        header('Location: ct_master_stats?id='.$masterId); exit;
    }
}

$statsRows = dbRows("SELECT * FROM crm_ct_master_stats WHERE master_id=? ORDER BY stat_date ASC LIMIT 365", [$masterId]);

// ── Computed metrics ────────────────────────────────────────────────────────
$first = !empty($statsRows) ? $statsRows[0] : null;
$last  = !empty($statsRows) ? end($statsRows) : null;
$totalReturn = ($first && $last && (float)$first->balance > 0)
    ? round((((float)$last->balance - (float)$first->balance) / (float)$first->balance) * 100, 2) : 0;
$maxDD       = max(0, ...array_map(fn($s)=>(float)$s->max_drawdown, $statsRows ?: [new \stdClass]));
$totalTrades = array_sum(array_map(fn($s)=>(int)$s->trades_count, $statsRows));
$totalWins   = array_sum(array_map(fn($s)=>(int)$s->winning_trades, $statsRows));
$winRate     = $totalTrades > 0 ? round($totalWins / $totalTrades * 100, 1) : 0;
$calmarRatio = $maxDD > 0 && !empty($statsRows) ? round($totalReturn / $maxDD, 2) : 0;

// Sharpe (simplified: daily return std dev)
$dailyReturns = array_map(fn($s) => (float)$s->cumulative_roi, $statsRows);
$avgReturn    = count($dailyReturns) > 0 ? array_sum($dailyReturns) / count($dailyReturns) : 0;
$variance     = count($dailyReturns) > 1
    ? array_sum(array_map(fn($r) => pow($r - $avgReturn, 2), $dailyReturns)) / (count($dailyReturns) - 1) : 0;
$sharpeRatio  = $variance > 0 ? round($avgReturn / sqrt($variance), 2) : 0;

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-line"></i> <?= e($master->name ?? 'Master #'.$masterId) ?> — Performance</h1>
    <div class="breadcrumb">
      <a href="index">Dashboard</a><span class="breadcrumb-sep">›</span>
      <a href="ct_masters">Masters</a><span class="breadcrumb-sep">›</span>
      Stats
    </div>
  </div>
  <div class="page-hdr-right">
    <a href="ct_masters" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Back</a>
    <button class="btn btn-primary btn-sm" onclick="openModal('modal-add-stat')"><i class="fa-solid fa-plus"></i> Add Data Point</button>
  </div>
</div>

<!-- KPI row -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:20px">
  <div class="stat-card <?= $totalReturn>=0?'green':'red' ?>">
    <div class="val"><?= ($totalReturn>=0?'+':'').number_format($totalReturn,2) ?>%</div>
    <div class="lbl">Total Return</div>
  </div>
  <div class="stat-card red">
    <div class="val"><?= number_format($maxDD,2) ?>%</div>
    <div class="lbl">Max Drawdown</div>
  </div>
  <div class="stat-card green">
    <div class="val"><?= $winRate ?>%</div>
    <div class="lbl">Win Rate</div>
    <div class="sub"><?= number_format($totalWins) ?>/<?= number_format($totalTrades) ?></div>
  </div>
  <div class="stat-card sky">
    <div class="val"><?= $sharpeRatio ?></div>
    <div class="lbl">Sharpe Ratio</div>
  </div>
  <div class="stat-card purple">
    <div class="val"><?= $calmarRatio ?></div>
    <div class="lbl">Calmar Ratio</div>
  </div>
  <?php if ($last): ?>
  <div class="stat-card">
    <div class="val"><?= money((float)$last->balance) ?></div>
    <div class="lbl">Current Balance</div>
    <div class="sub"><?= date('d M Y', strtotime($last->stat_date)) ?></div>
  </div>
  <?php endif; ?>
</div>

<!-- Charts -->
<div class="grid-2" style="margin-bottom:20px">
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-area"></i> Balance Curve</h2></div>
    <?php if ($statsRows): ?>
    <canvas id="balChart" height="220"></canvas>
    <?php else: ?><div class="empty" style="padding:40px"><p>No data yet — add stat entries.</p></div><?php endif; ?>
  </div>
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i> Daily P&L</h2></div>
    <?php if ($statsRows): ?>
    <canvas id="plChart" height="220"></canvas>
    <?php else: ?><div class="empty" style="padding:40px"><p>No data yet.</p></div><?php endif; ?>
  </div>
</div>

<!-- Stats table -->
<div class="card" style="padding:0">
  <div class="card-header" style="padding:16px 20px"><h2><i class="fa-solid fa-table"></i> Historical Data (<?= count($statsRows) ?> days)</h2></div>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Date</th><th>Balance</th><th>Equity</th><th>Daily P&L</th><th>Cum ROI</th><th>Max DD</th><th>Trades</th><th>Wins</th><th>Lots</th><th>Followers</th><th>AUM</th></tr></thead>
      <tbody>
        <?php if (!$statsRows): ?>
        <tr><td colspan="11" class="empty" style="padding:30px">No stats recorded. Add data points above.</td></tr>
        <?php endif; ?>
        <?php foreach (array_reverse($statsRows) as $s): ?>
        <tr>
          <td style="font-size:12px"><?= date('d M Y', strtotime($s->stat_date)) ?></td>
          <td><?= money((float)$s->balance) ?></td>
          <td><?= money((float)$s->equity) ?></td>
          <td class="<?= $s->daily_profit>=0?'text-green':'text-red' ?>"><?= ($s->daily_profit>=0?'+':'').money((float)$s->daily_profit) ?></td>
          <td class="<?= $s->cumulative_roi>=0?'text-green':'text-red' ?>"><?= number_format((float)$s->cumulative_roi,2) ?>%</td>
          <td class="text-red"><?= number_format((float)$s->max_drawdown,2) ?>%</td>
          <td><?= $s->trades_count ?></td>
          <td><?= $s->winning_trades ?></td>
          <td style="font-size:12px"><?= number_format((float)$s->lots_traded,2) ?></td>
          <td><?= $s->followers_count ?></td>
          <td style="font-size:12px"><?= money((float)$s->aum, 0) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add stat modal -->
<div class="modal-overlay" id="modal-add-stat">
  <div class="modal modal-lg">
    <div class="modal-header"><h3><i class="fa-solid fa-plus"></i> Add/Update Stat Entry</h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_stat">
      <div class="form-row cols4">
        <div class="form-group"><label>Date *</label><input type="date" name="stat_date" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
        <div class="form-group"><label>Balance ($)</label><input type="number" name="balance" class="form-control" step="0.01" placeholder="10000.00"></div>
        <div class="form-group"><label>Equity ($)</label><input type="number" name="equity" class="form-control" step="0.01" placeholder="10000.00"></div>
        <div class="form-group"><label>Daily P&L ($)</label><input type="number" name="daily_profit" class="form-control" step="0.01" placeholder="150.00"></div>
      </div>
      <div class="form-row cols4">
        <div class="form-group"><label>Cum ROI (%)</label><input type="number" name="cumulative_roi" class="form-control" step="0.0001" placeholder="12.5"></div>
        <div class="form-group"><label>Max Drawdown (%)</label><input type="number" name="max_drawdown" class="form-control" step="0.0001" placeholder="5.2"></div>
        <div class="form-group"><label>Trades</label><input type="number" name="trades_count" class="form-control" placeholder="0" min="0"></div>
        <div class="form-group"><label>Winning Trades</label><input type="number" name="winning_trades" class="form-control" placeholder="0" min="0"></div>
      </div>
      <div class="form-row cols3">
        <div class="form-group"><label>Lots Traded</label><input type="number" name="lots_traded" class="form-control" step="0.0001" placeholder="2.5"></div>
        <div class="form-group"><label>Followers</label><input type="number" name="followers_count" class="form-control" placeholder="0" min="0"></div>
        <div class="form-group"><label>AUM ($)</label><input type="number" name="aum" class="form-control" step="0.01" placeholder="50000.00"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-add-stat')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Entry</button>
      </div>
    </form>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function(){
const isDark = document.documentElement.getAttribute('data-theme')==='dark';
const gc = isDark?'rgba(255,255,255,.06)':'rgba(0,0,0,.06)';
const tc = isDark?'#6b7394':'#64748b';
const opts = {responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},
  scales:{x:{grid:{color:gc},ticks:{color:tc,maxTicksLimit:8,font:{size:10}}},
          y:{grid:{color:gc},ticks:{color:tc,callback:v=>'$'+v.toLocaleString()}}}};

const days = <?= json_encode(array_map(fn($r)=>date('M d',strtotime($r->stat_date)),$statsRows)) ?>;
const bals = <?= json_encode(array_map(fn($r)=>(float)$r->balance,$statsRows)) ?>;
const pls  = <?= json_encode(array_map(fn($r)=>(float)$r->daily_profit,$statsRows)) ?>;

if (days.length) {
  new Chart(document.getElementById('balChart'),{type:'line',
    data:{labels:days,datasets:[{data:bals,borderColor:'rgba(37,99,235,1)',backgroundColor:'rgba(37,99,235,.1)',fill:true,tension:.4,pointRadius:1}]},options:opts});
  new Chart(document.getElementById('plChart'),{type:'bar',
    data:{labels:days,datasets:[{data:pls,backgroundColor:pls.map(v=>v>=0?'rgba(5,150,105,.7)':'rgba(220,38,38,.6)'),borderRadius:3}]},options:{...opts,scales:{...opts.scales,y:{...opts.scales.y,ticks:{...opts.scales.y.ticks,callback:v=>'$'+v.toLocaleString()}}}}});
}
})();
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
