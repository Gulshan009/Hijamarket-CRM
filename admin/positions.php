<?php
/**
 * Admin — All Clients Aggregated Positions
 * Pulls open + closed positions across all MT5 accounts via the Manager API.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle = 'All Positions'; $pageSection = 'positions';

$view    = in_array($_GET['view']??'open', ['open','closed','pending']) ? ($_GET['view']??'open') : 'open';
$search  = trim($_GET['q']??'');
$sym     = trim($_GET['sym']??'');
$dateFrom = trim($_GET['date_from']??'');
$dateTo   = trim($_GET['date_to']??'');
$page    = max(1,(int)($_GET['pg']??1));
$perPage = 50;

// ── Fetch all active MT5 logins from DB ─────────────────────────────────────
$_dc = isDemoMode() ? ' AND c.is_demo=1' : '';
$allAccounts = dbRows("SELECT ca.mt5_login, c.id AS client_id, c.first_name, c.last_name, c.email
    FROM crm_client_accounts ca
    JOIN crm_clients c ON c.id = ca.client_id
    WHERE ca.mt5_login > 0 AND ca.status = 'active'$_dc
    ORDER BY c.id");

$loginToClient = [];
foreach($allAccounts as $acc) {
    $loginToClient[(int)$acc->mt5_login] = $acc;
}

// ── Fetch positions from MT5 API ─────────────────────────────────────────────
$positions = [];
$apiError  = '';
$totalLotsOpen = 0; $totalPL = 0; $totalPositions = 0;

if ($view === 'open') {
    // Batch fetch — try all-positions endpoint first, then fall back to per-login
    try {
        $res = apiGet('/api/positions/all');
        if (isset($res['positions'])) {
            $rawPositions = $res['positions'];
        } else {
            // Fallback: per-login fetch (expensive for large books)
            $rawPositions = [];
            $sampled = array_slice(array_keys($loginToClient), 0, 200); // limit to 200 logins
            foreach($sampled as $login) {
                $r = apiGet("/api/position/$login");
                foreach(($r['positions']??[]) as $p) {
                    $p['_login'] = $login;
                    $rawPositions[] = $p;
                }
            }
        }
        // Attach client info
        foreach($rawPositions as $p) {
            $login = (int)($p['_login'] ?? $p['Login'] ?? $p['login'] ?? 0);
            $client = $loginToClient[$login] ?? null;
            $sym_val = $p['Symbol'] ?? $p['symbol'] ?? '';
            if ($search && stripos(($client ? $client->first_name.' '.$client->last_name.' '.$client->email : '').$sym_val.$login, $search) === false) continue;
            if ($sym && stripos($sym_val, $sym) === false) continue;
            $positions[] = [
                'ticket'    => $p['Ticket'] ?? $p['ticket'] ?? $p['OrderId'] ?? '—',
                'login'     => $login,
                'client'    => $client,
                'symbol'    => $sym_val,
                'type'      => $p['Type'] ?? $p['type'] ?? '—',
                'volume'    => (float)($p['Volume'] ?? $p['volume'] ?? $p['Lots'] ?? 0),
                'open_price'=> (float)($p['OpenPrice'] ?? $p['openPrice'] ?? $p['Price'] ?? 0),
                'sl'        => (float)($p['StopLoss'] ?? $p['stopLoss'] ?? 0),
                'tp'        => (float)($p['TakeProfit'] ?? $p['takeProfit'] ?? 0),
                'profit'    => (float)($p['Profit'] ?? $p['profit'] ?? $p['CurrentProfit'] ?? 0),
                'open_time' => $p['OpenTime'] ?? $p['openTime'] ?? $p['Time'] ?? '',
                'comment'   => $p['Comment'] ?? $p['comment'] ?? '',
            ];
            $totalLotsOpen += (float)($p['Volume'] ?? $p['volume'] ?? 0);
            $totalPL += (float)($p['Profit'] ?? $p['profit'] ?? 0);
        }
        $totalPositions = count($positions);
    } catch(\Throwable $e) {
        $apiError = 'MT5 API error: '.e($e->getMessage());
    }
} elseif ($view === 'closed') {
    // Closed deals — fetch from DB commission records as approximation, or from API
    try {
        $q = "SELECT ic.deal_id, ic.client_id, ic.lots, ic.symbol, ic.created_at, ic.amount AS commission,
                     c.first_name, c.last_name, c.email, c.mt5_login
              FROM crm_ib_commissions ic
              JOIN crm_clients c ON c.id = ic.client_id
              WHERE ic.commission_type='trade'";
        $params = [];
        if (isDemoMode()) { $q .= " AND c.is_demo=1"; }
        if ($search) { $q .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR ic.symbol LIKE ?)"; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s]); }
        if ($sym) { $q .= " AND ic.symbol LIKE ?"; $params[] = "%$sym%"; }
        if ($dateFrom) { $q .= " AND ic.created_at >= ?"; $params[] = $dateFrom.' 00:00:00'; }
        if ($dateTo)   { $q .= " AND ic.created_at <= ?"; $params[] = $dateTo.' 23:59:59'; }
        $totalPositions = (int)dbVal("SELECT COUNT(*) FROM crm_ib_commissions ic JOIN crm_clients c ON c.id=ic.client_id WHERE ic.commission_type='trade'".($search?" AND (c.first_name LIKE '%$search%' OR c.last_name LIKE '%$search%')":""), []);
        $q .= " ORDER BY ic.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage);
        $rows = dbRows($q, $params);
        foreach($rows as $r) {
            $positions[] = [
                'ticket'    => $r->deal_id,
                'login'     => $r->mt5_login,
                'client'    => $r,
                'symbol'    => $r->symbol,
                'type'      => 'Closed',
                'volume'    => (float)$r->lots,
                'open_price'=> 0,
                'profit'    => 0,
                'open_time' => $r->created_at,
                'commission'=> (float)$r->commission,
            ];
            $totalLotsOpen += (float)$r->lots;
        }
    } catch(\Throwable $e) {
        $apiError = 'Error: '.e($e->getMessage());
    }
}

// Pagination for open positions
$pages = max(1, ceil($totalPositions / $perPage));
if ($view === 'open') {
    $pagedPositions = array_slice($positions, ($page-1)*$perPage, $perPage);
} else {
    $pagedPositions = $positions;
}

ob_start();
?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-candlestick"></i>All Client Positions</h1>
    <div style="font-size:13px;color:var(--fg2)">Aggregated view across <?= count($loginToClient) ?> active MT5 accounts</div></div>
</div>

<!-- Live Stream Controls -->
<div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap">
  <div id="sse-status" style="display:flex;align-items:center;gap:6px;font-size:12px;padding:4px 10px;border-radius:20px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);color:#10b981">
    <span id="sse-dot" style="width:7px;height:7px;border-radius:50%;background:#10b981;display:inline-block;animation:ssePulse 2s infinite"></span>
    <span id="sse-label">Connecting…</span>
  </div>
  <button id="btn-refresh" onclick="manualRefresh()" class="btn btn-sm btn-outline"><i class="fa-solid fa-arrows-rotate" id="refresh-icon"></i> Refresh Now</button>
  <span id="last-refresh" style="font-size:12px;color:var(--fg2);margin-left:auto"></span>
</div>
<style>
@keyframes ssePulse { 0%,100%{opacity:1} 50%{opacity:.3} }
</style>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px" id="kpi-strip">
  <div class="stat-card"><div class="val"><?= number_format(count($loginToClient)) ?></div><div class="lbl">Active Accounts</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($totalPositions) ?></div><div class="lbl"><?= $view==='open'?'Open Positions':'Closed Deals' ?></div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalLotsOpen,2) ?></div><div class="lbl">Total Lots</div></div>
  <?php if($view==='open'): ?>
  <div class="stat-card <?= $totalPL>0?'green':($totalPL<0?'red':'') ?>">
    <div class="val"><?= money($totalPL) ?></div><div class="lbl">Floating P&amp;L</div>
  </div>
  <?php endif; ?>
</div>

<!-- View Tabs -->
<div style="display:flex;gap:8px;margin-bottom:14px">
  <a href="?view=open&q=<?= urlencode($search) ?>&sym=<?= urlencode($sym) ?>"
     class="btn <?= $view==='open'?'btn-primary':'btn-outline' ?>"><i class="fa-solid fa-bolt"></i> Open Positions</a>
  <a href="?view=closed&q=<?= urlencode($search) ?>&sym=<?= urlencode($sym) ?>"
     class="btn <?= $view==='closed'?'btn-primary':'btn-outline' ?>"><i class="fa-solid fa-clock-rotate-left"></i> Closed Deals</a>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:10px">
<form method="get">
  <input type="hidden" name="view" value="<?= e($view) ?>">
  <div class="filter-g"><label>Search (client / symbol)</label><input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Name, email, symbol…"></div>
  <div class="filter-g"><label>Symbol</label><input type="text" name="sym" class="form-control" style="width:100px" value="<?= e($sym) ?>" placeholder="EURUSD…"></div>
  <?php if($view==='closed'): ?>
  <div class="filter-g"><label>From</label><input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>"></div>
  <div class="filter-g"><label>To</label><input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>"></div>
  <?php endif; ?>
  <div class="filter-g"><label>&nbsp;</label><div class="flex-row">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="?view=<?= e($view) ?>" class="btn btn-outline"><i class="fa-solid fa-xmark"></i> Clear</a>
  </div></div>
</form>
</div>

<?php if($apiError): ?>
<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> <?= $apiError ?></div>
<?php endif; ?>

<div class="card">
<?php if(!$pagedPositions): ?>
<div class="empty"><i class="fa-solid fa-chart-candlestick"></i><p><?= $view==='open' ? 'No open positions found' : 'No closed deals found' ?></p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table" style="font-size:12.5px">
<thead><tr>
  <th>Ticket</th>
  <th>MT5 Login</th>
  <th>Client</th>
  <th>Symbol</th>
  <th>Type</th>
  <th>Lots</th>
  <th>Open Price</th>
  <?php if($view==='open'): ?><th>SL</th><th>TP</th><th>Profit</th><?php endif; ?>
  <?php if($view==='closed'): ?><th>Commission</th><?php endif; ?>
  <th>Time</th>
</tr></thead>
<tbody>
<?php foreach($pagedPositions as $p):
  $client = is_object($p['client']) ? $p['client'] : null;
  $clientName = $client ? e($client->first_name.' '.$client->last_name) : '<span style="color:var(--fg2)">—</span>';
  $clientLink = $client && isset($client->id) ? '<a href="client_view.php?id='.e($client->id).'">'.$clientName.'</a>' : $clientName;
  $typeColor = strtolower($p['type']) === 'buy' || strtolower($p['type']) === '0' ? '#10b981' : '#ef4444';
  $typeName  = match(strtolower($p['type'])) { 'buy','0','long' => 'BUY', 'sell','1','short' => 'SELL', default => strtoupper($p['type']) };
  $profit = $p['profit'] ?? 0;
?>
<tr>
  <td><code style="font-size:11px"><?= e((string)$p['ticket']) ?></code></td>
  <td><code style="font-size:11px"><?= $p['login'] ? '#'.$p['login'] : '—' ?></code></td>
  <td><?= $clientLink ?></td>
  <td style="font-weight:700"><?= e($p['symbol']) ?></td>
  <td><span style="color:<?= $typeColor ?>;font-weight:700;font-size:11px"><?= $typeName ?></span></td>
  <td style="font-weight:600"><?= number_format((float)$p['volume'],2) ?></td>
  <td style="color:var(--fg2)"><?= $p['open_price'] ? number_format((float)$p['open_price'],5) : '—' ?></td>
  <?php if($view==='open'): ?>
  <td style="color:#ef4444;font-size:11px"><?= $p['sl'] ? number_format((float)$p['sl'],5) : '—' ?></td>
  <td style="color:#10b981;font-size:11px"><?= $p['tp'] ? number_format((float)$p['tp'],5) : '—' ?></td>
  <td style="font-weight:700;color:<?= $profit>0?'#10b981':($profit<0?'#ef4444':'var(--fg)') ?>">
    <?= $profit !== 0 ? ($profit>0?'+':'').money($profit) : '—' ?>
  </td>
  <?php endif; ?>
  <?php if($view==='closed'): ?>
  <td style="font-weight:700;color:var(--ora)"><?= isset($p['commission']) ? money($p['commission']) : '—' ?></td>
  <?php endif; ?>
  <td style="color:var(--fg2);white-space:nowrap;font-size:11px"><?= $p['open_time'] ? date('d M Y H:i', is_numeric($p['open_time']) ? (int)$p['open_time'] : strtotime($p['open_time'])) : '—' ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if($pages>1): ?>
<div class="pg">
  <div class="pg-info">Page <?= $page ?> of <?= $pages ?> (<?= number_format($totalPositions) ?> total)</div>
  <div class="pg-btns">
    <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
    <a href="?view=<?= e($view) ?>&q=<?= urlencode($search) ?>&sym=<?= urlencode($sym) ?>&pg=<?= $i ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _evtSource = null;
var _reconnectTimer = null;

function fmtMoney(n) {
  var v = parseFloat(n)||0;
  return (v<0?'-$':'$')+Math.abs(v).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
}

function setSSEStatus(state) {
  var el    = document.getElementById('sse-status');
  var dot   = document.getElementById('sse-dot');
  var label = document.getElementById('sse-label');
  if (!el) return;
  var cfg = {
    connected:    {bg:'rgba(16,185,129,.1)',  border:'rgba(16,185,129,.3)',  color:'#10b981', dot:'#10b981', anim:'ssePulse 2s infinite', text:'Live'},
    reconnecting: {bg:'rgba(245,158,11,.1)',  border:'rgba(245,158,11,.3)',  color:'#f59e0b', dot:'#f59e0b', anim:'ssePulse .5s infinite', text:'Reconnecting…'},
    error:        {bg:'rgba(239,68,68,.1)',   border:'rgba(239,68,68,.3)',   color:'#ef4444', dot:'#ef4444', anim:'none',                  text:'Disconnected'},
  };
  var c = cfg[state] || cfg.reconnecting;
  el.style.background = c.bg; el.style.border = '1px solid '+c.border; el.style.color = c.color;
  dot.style.background = c.dot; dot.style.animation = c.anim;
  label.textContent = c.text;
}

function updateKPI(d) {
  var strip = document.getElementById('kpi-strip');
  if (!strip) return;
  var plColor = d.floating_pl > 0 ? '#10b981' : (d.floating_pl < 0 ? '#ef4444' : 'var(--fg)');
  strip.innerHTML =
    '<div class="stat-card"><div class="val">'+d.active_accounts+'</div><div class="lbl">Active Accounts</div></div>'+
    '<div class="stat-card blue"><div class="val">'+d.open_positions+'</div><div class="lbl">Open Positions</div></div>'+
    '<div class="stat-card"><div class="val">'+d.total_lots+'</div><div class="lbl">Total Lots</div></div>'+
    '<div class="stat-card" style="border-top:3px solid '+plColor+'"><div class="val" style="color:'+plColor+'">'+fmtMoney(d.floating_pl)+'</div><div class="lbl">Floating P&amp;L</div></div>';
  var ts = document.getElementById('last-refresh');
  if (ts) ts.textContent = 'Updated: '+new Date().toLocaleTimeString();
}

function connectSSE() {
  clearTimeout(_reconnectTimer);
  if (_evtSource) { _evtSource.close(); _evtSource = null; }
  setSSEStatus('reconnecting');

  _evtSource = new EventSource('sse_positions.php');

  _evtSource.onopen = function() { setSSEStatus('connected'); };

  _evtSource.addEventListener('positions', function(e) {
    try {
      var d = JSON.parse(e.data);
      if (d.ok) updateKPI(d);
    } catch(ex) {}
  });

  _evtSource.addEventListener('close', function() {
    // Server sent graceful close — reconnect after 3s
    _evtSource.close(); _evtSource = null;
    setSSEStatus('reconnecting');
    _reconnectTimer = setTimeout(connectSSE, 3000);
  });

  _evtSource.onerror = function(e) {
    // EventSource auto-reconnects on error, but update status
    if (_evtSource && _evtSource.readyState === EventSource.CLOSED) {
      setSSEStatus('error');
      _reconnectTimer = setTimeout(connectSSE, 8000);
    } else {
      setSSEStatus('reconnecting');
    }
  };
}

function manualRefresh() {
  var icon = document.getElementById('refresh-icon');
  if (icon) { icon.classList.add('fa-spin'); setTimeout(()=>icon.classList.remove('fa-spin'), 1000); }
  // Reconnect SSE to get fresh data immediately
  connectSSE();
}

// Page visibility API — pause reconnection when tab is hidden
document.addEventListener('visibilitychange', function() {
  if (document.visibilityState === 'visible') {
    if (!_evtSource || _evtSource.readyState === EventSource.CLOSED) connectSSE();
  }
});

// Cleanup on page unload
window.addEventListener('beforeunload', function() {
  if (_evtSource) _evtSource.close();
});

// Start SSE
connectSSE();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
