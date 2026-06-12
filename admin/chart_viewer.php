<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

/* ── AJAX ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'load_chart') {
        $sym   = preg_replace('/[^A-Za-z0-9_\-\.#]/', '', $_POST['symbol'] ?? '');
        $from  = preg_replace('/[^0-9\-T:Z]/', '', $_POST['from'] ?? '');
        $to    = preg_replace('/[^0-9\-T:Z]/', '', $_POST['to']   ?? '');
        $count = max(10, min(1000, (int)($_POST['count'] ?? 200)));
        if (!$sym) { echo json_encode(['ok'=>false,'msg'=>'Symbol required']); exit; }
        $qs = http_build_query(array_filter(['from'=>$from,'to'=>$to,'count'=>$count]));
        $r  = apiGet("/api/chart/{$sym}?{$qs}");
        echo json_encode(['ok' => !isset($r['error']), 'data' => $r]);
        exit;
    }
    if ($act === 'get_symbols') {
        $r    = apiGet('/api/symbol');
        $syms = $r['symbols'] ?? [];
        $out  = array_map(fn($s) => ['n'=>$s['symbol']??$s['name']??'','d'=>$s['description']??''], $syms);
        echo json_encode(['ok'=>true,'symbols'=>array_values(array_filter($out,fn($s)=>$s['n']))]);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown']); exit;
}

/* ── Load initial symbol list ─────────────────────────────────────── */
$symData = apiGet('/api/symbol');
$symbols = $symData['symbols'] ?? $symData['data'] ?? (is_array($symData)&&!isset($symData['error'])?$symData:[]);
if (!is_array($symbols)) $symbols = [];

$pageTitle   = 'Chart Viewer';
$pageSection = 'chart_viewer';
ob_start();
?>

<div class="toast-wrap" id="tw"></div>

<?php if (isDemoMode()): ?>
<div class="alert alert-info" style="margin-bottom:16px">
  <i class="fa-solid fa-flask"></i>
  <strong>Demo Mode</strong> — Showing live MT5 server price data. Select any symbol to view its OHLCV history.
</div>
<?php endif; ?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-candlestick" style="color:var(--sky)"></i> OHLCV Chart Viewer</h1>
    <div class="breadcrumb">Live candlestick chart data from the MT5 server</div>
  </div>
</div>

<!-- Controls -->
<div class="card" style="margin-bottom:16px">
  <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
    <div class="form-group" style="margin-bottom:0;flex:1;min-width:180px">
      <label>Symbol</label>
      <input type="text" id="symInput" class="form-control" placeholder="e.g. EURUSD" list="symList" value="">
      <datalist id="symList">
        <?php foreach ($symbols as $s):
          $n = $s['symbol'] ?? $s['name'] ?? '';
          if (!$n) continue;
        ?>
        <option value="<?= e($n) ?>"><?= e($s['description']??'') ?></option>
        <?php endforeach; ?>
      </datalist>
    </div>
    <div class="form-group" style="margin-bottom:0">
      <label>From</label>
      <input type="date" id="fromDate" class="form-control" value="<?= date('Y-m-d', strtotime('-30 days')) ?>">
    </div>
    <div class="form-group" style="margin-bottom:0">
      <label>To</label>
      <input type="date" id="toDate" class="form-control" value="<?= date('Y-m-d') ?>">
    </div>
    <div class="form-group" style="margin-bottom:0">
      <label>Max Bars</label>
      <select id="countSel" class="form-control">
        <option value="100">100</option>
        <option value="200" selected>200</option>
        <option value="500">500</option>
        <option value="1000">1000</option>
      </select>
    </div>
    <button class="btn btn-primary" id="loadBtn" onclick="loadChart()">
      <i class="fa-solid fa-chart-candlestick"></i> Load Chart
    </button>
  </div>
</div>

<!-- Chart + stats -->
<div id="chartWrap" style="display:none">
  <!-- Stats bar -->
  <div class="stats-grid" style="grid-template-columns:repeat(6,1fr);margin-bottom:14px" id="statsBar">
    <div class="stat-card"><div class="val" id="sBars">—</div><div class="lbl">Bars</div></div>
    <div class="stat-card"><div class="val" id="sOpen">—</div><div class="lbl">First Open</div></div>
    <div class="stat-card"><div class="val" id="sClose">—</div><div class="lbl">Last Close</div></div>
    <div class="stat-card"><div class="val" id="sHigh">—</div><div class="lbl">Period High</div></div>
    <div class="stat-card"><div class="val" id="sLow">—</div><div class="lbl">Period Low</div></div>
    <div class="stat-card"><div class="val" id="sChg">—</div><div class="lbl">Change %</div></div>
  </div>

  <!-- Canvas chart -->
  <div class="card" style="padding:16px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <h2 id="chartTitle" style="margin:0"><i class="fa-solid fa-chart-candlestick" style="color:var(--sky)"></i> —</h2>
      <div style="display:flex;gap:8px">
        <button class="btn btn-sm btn-outline" onclick="setView('candle')">Candle</button>
        <button class="btn btn-sm btn-outline" onclick="setView('line')">Line</button>
        <button class="btn btn-sm btn-outline" onclick="setView('bar')">Bar</button>
      </div>
    </div>
    <canvas id="priceChart" style="width:100%;height:400px"></canvas>
  </div>

  <!-- Volume chart -->
  <div class="card" style="padding:16px;margin-top:12px">
    <h3 style="margin-bottom:12px"><i class="fa-solid fa-chart-bar" style="color:var(--muted)"></i> Volume</h3>
    <canvas id="volChart" style="width:100%;height:120px"></canvas>
  </div>

  <!-- OHLCV Data table -->
  <div class="card" style="padding:0;margin-top:12px">
    <div class="card-header"><h2><i class="fa-solid fa-table"></i> OHLCV Data</h2></div>
    <div style="overflow-x:auto;max-height:350px">
      <table class="data-table" id="ohlcvTable">
        <thead><tr><th>Time</th><th>Open</th><th>High</th><th>Low</th><th>Close</th><th>Change</th><th>Volume</th></tr></thead>
        <tbody id="ohlcvBody"></tbody>
      </table>
    </div>
  </div>
</div>

<!-- No-data notice -->
<div id="noDataNotice" class="card" style="display:none">
  <div class="empty">
    <i class="fa-solid fa-chart-candlestick"></i>
    <h3>No Chart Data</h3>
    <p id="noDataMsg">The MT5 server did not return OHLCV bars for this symbol and range.</p>
    <p style="font-size:12px;color:var(--muted);max-width:500px;margin:0 auto">
      The MT5 Manager API's TickChart support depends on the SDK version installed on the server.
      If chart data is unavailable, use your MT5 terminal to view price history.
    </p>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = '<?= csrf_token() ?>';
let priceChartInst = null, volChartInst = null;
let currentView = 'candle';
let lastBars = [];

function ajax(data, cb) {
  data._ajax = 1; data._csrf = CSRF;
  fetch('', {method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)})
    .then(r=>r.json()).then(cb).catch(()=>cb({ok:false,msg:'Network error'}));
}
function toast(msg,type){
  const w=document.getElementById('tw');
  const t=document.createElement('div');
  t.className='toast toast-'+(type==='error'?'error':'success');
  t.innerHTML='<i class="fa-solid fa-'+(type==='error'?'circle-xmark':'circle-check')+'"></i> '+msg;
  w.appendChild(t);setTimeout(()=>t.remove(),4000);
}

function loadChart() {
  const sym   = document.getElementById('symInput').value.trim();
  const from  = document.getElementById('fromDate').value;
  const to    = document.getElementById('toDate').value;
  const count = document.getElementById('countSel').value;

  if (!sym) { toast('Enter a symbol', 'error'); return; }

  const btn = document.getElementById('loadBtn');
  btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Loading…';

  ajax({action:'load_chart', symbol:sym, from, to, count}, r => {
    btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-chart-candlestick"></i> Load Chart';

    if (!r.ok) { toast(r.msg || 'Failed to load chart', 'error'); return; }
    const bars = r.data && r.data.bars ? r.data.bars : [];

    document.getElementById('noDataNotice').style.display = bars.length ? 'none' : '';
    document.getElementById('chartWrap').style.display    = bars.length ? '' : 'none';

    if (!bars.length) {
      document.getElementById('noDataMsg').textContent = r.data && r.data.note ? r.data.note : 'No data returned.';
      return;
    }

    lastBars = bars;
    renderChart(sym, bars);
    renderTable(bars);
  });
}

function renderChart(sym, bars) {
  document.getElementById('chartTitle').innerHTML = `<i class="fa-solid fa-chart-candlestick" style="color:var(--sky)"></i> ${sym} — ${bars.length} bars`;
  document.getElementById('sBars').textContent  = bars.length;
  document.getElementById('sOpen').textContent  = bars[0].open.toFixed(5);
  document.getElementById('sClose').textContent = bars[bars.length-1].close.toFixed(5);
  const highs = bars.map(b=>b.high), lows = bars.map(b=>b.low);
  document.getElementById('sHigh').textContent = Math.max(...highs).toFixed(5);
  document.getElementById('sLow').textContent  = Math.min(...lows).toFixed(5);
  const pctChg = ((bars[bars.length-1].close - bars[0].open) / bars[0].open * 100).toFixed(2);
  const chgEl  = document.getElementById('sChg');
  chgEl.textContent = (pctChg > 0 ? '+' : '') + pctChg + '%';
  chgEl.style.color = pctChg >= 0 ? 'var(--green)' : 'var(--red)';

  const labels = bars.map(b => new Date(b.time).toLocaleDateString());
  const closes = bars.map(b => b.close);
  const vols   = bars.map(b => Number(b.volume));

  // Price chart
  if (priceChartInst) priceChartInst.destroy();
  const pctx = document.getElementById('priceChart').getContext('2d');
  priceChartInst = new Chart(pctx, {
    type: 'line',
    data: {
      labels,
      datasets: [{
        label: sym + ' Close',
        data: closes,
        borderColor: '#5b7fff',
        backgroundColor: 'rgba(91,127,255,0.08)',
        borderWidth: 1.5,
        pointRadius: bars.length > 100 ? 0 : 3,
        fill: true,
        tension: 0.2,
      }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false }, tooltip: { mode: 'index', intersect: false } },
      scales: { x: { ticks: { maxTicksLimit: 12, color:'#8892a4' }, grid:{color:'rgba(255,255,255,0.04)'} }, y: { ticks:{color:'#8892a4'}, grid:{color:'rgba(255,255,255,0.04)'} } }
    }
  });

  // Volume chart
  if (volChartInst) volChartInst.destroy();
  const vctx = document.getElementById('volChart').getContext('2d');
  volChartInst = new Chart(vctx, {
    type: 'bar',
    data: {
      labels,
      datasets: [{ label: 'Volume', data: vols, backgroundColor: 'rgba(91,127,255,0.4)', borderRadius: 2 }]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { display: false } },
      scales: { x: { ticks: { maxTicksLimit: 12, color:'#8892a4' }, grid:{display:false} }, y: { ticks:{color:'#8892a4'}, grid:{color:'rgba(255,255,255,0.04)'} } }
    }
  });
}

function renderTable(bars) {
  const tbody = document.getElementById('ohlcvBody');
  const rev   = [...bars].reverse(); // newest first
  tbody.innerHTML = rev.map(b => {
    const chg  = b.close - b.open;
    const cls  = chg >= 0 ? 'text-green' : 'text-red';
    const sign = chg >= 0 ? '+' : '';
    return `<tr>
      <td style="font-size:12px;color:var(--muted)">${new Date(b.time).toLocaleString()}</td>
      <td style="font-family:monospace">${b.open.toFixed(5)}</td>
      <td style="font-family:monospace;color:var(--green)">${b.high.toFixed(5)}</td>
      <td style="font-family:monospace;color:var(--red)">${b.low.toFixed(5)}</td>
      <td style="font-family:monospace;font-weight:700">${b.close.toFixed(5)}</td>
      <td class="${cls}" style="font-size:12px">${sign}${chg.toFixed(5)}</td>
      <td style="font-family:monospace;font-size:12px;color:var(--muted)">${Number(b.volume).toLocaleString()}</td>
    </tr>`;
  }).join('');
}

function setView(v) { currentView = v; if (lastBars.length) renderChart(document.getElementById('symInput').value, lastBars); }

// Load chart on Enter in symbol input
document.getElementById('symInput').addEventListener('keydown', e => { if (e.key === 'Enter') loadChart(); });
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
