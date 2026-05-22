<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// --- Filters ---
$filterLogin  = (int)($_GET['login'] ?? 0);
$filterGroup  = trim($_GET['group'] ?? '');
$dealsDate    = trim($_GET['date'] ?? date('Y-m-d'));  // for deals tab

$_tmdc = isDemoMode() ? ' AND is_demo=1' : '';
$_tmdcj = isDemoMode() ? ' AND c.is_demo=1' : '';
// --- Load all CRM clients with MT5 login (including secondary accounts) ---
$crmClients = dbRows("SELECT id, first_name, last_name, email, mt5_login FROM crm_clients WHERE mt5_login > 0$_tmdc ORDER BY first_name, last_name");
$loginToClient = [];
foreach ($crmClients as $c) $loginToClient[(int)$c->mt5_login] = $c;

// Also include secondary accounts from crm_client_accounts
$secondaryAccts = dbRows("SELECT ca.mt5_login, c.id, c.first_name, c.last_name, c.email
    FROM crm_client_accounts ca
    JOIN crm_clients c ON c.id = ca.client_id
    WHERE ca.status='active' AND ca.mt5_login != COALESCE(c.mt5_login,0)$_tmdcj
    ORDER BY c.first_name, c.last_name");
foreach ($secondaryAccts as $sa) {
    if (!isset($loginToClient[(int)$sa->mt5_login])) {
        $loginToClient[(int)$sa->mt5_login] = $sa;
    }
}
// Merge into crmClients for the dropdown (de-duplicated by login)
$allLoginsMap = [];
foreach ($crmClients as $c) $allLoginsMap[(int)$c->mt5_login] = $c;
foreach ($secondaryAccts as $sa) {
    if (!isset($allLoginsMap[(int)$sa->mt5_login])) {
        $allLoginsMap[(int)$sa->mt5_login] = $sa;
    }
}
$crmClients = array_values($allLoginsMap);

// --- Gather all open positions (batch API calls, max 100 clients) ---
$allPositions = [];
$totalPositions = 0;
$positiveFL = 0; $negativeFL = 0;
$logins = array_map(fn($c)=>(int)$c->mt5_login, $crmClients);
if ($filterLogin) $logins = [$filterLogin];

// Limit to 80 logins per page load (performance cap)
$logins = array_slice($logins, 0, 80);

foreach ($logins as $login) {
    $r = apiGet("/api/position/$login");
    $positions = $r['positions'] ?? [];
    foreach ($positions as $p) {
        $p['_login'] = $login;
        $p['_client'] = $loginToClient[$login] ?? null;
        $allPositions[] = $p;
        $totalPositions++;
        $fl = (float)($p['profit'] ?? 0);
        if ($fl >= 0) $positiveFL += $fl; else $negativeFL += $fl;
    }
}

// Sort by profit descending
usort($allPositions, fn($a,$b) => (float)($b['profit']??0) <=> (float)($a['profit']??0));

// --- Deals summary for selected date ---
$allDeals = [];
$dealProfit = $dealLoss = 0; $dealCount = 0;
if ($filterLogin) {
    $dr = apiGet("/api/deal/$filterLogin/range?from=$dealsDate&to=$dealsDate");
    $allDeals = $dr['deals'] ?? [];
} else {
    // Get today's deals for all CRM clients (capped at 20 clients for performance)
    $top20 = array_slice($logins, 0, 20);
    foreach ($top20 as $login) {
        $dr = apiGet("/api/deal/$login/range?from=$dealsDate&to=$dealsDate");
        foreach ($dr['deals'] ?? [] as $d) {
            $d['_login'] = $login;
            $d['_client'] = $loginToClient[$login] ?? null;
            $allDeals[] = $d;
        }
    }
}
foreach ($allDeals as $d) {
    $p = (float)($d['profit'] ?? 0);
    $dealCount++;
    if ($p >= 0) $dealProfit += $p; else $dealLoss += $p;
}

// --- MT5 groups for filter dropdown ---
$groups = fetchMT5Groups();

$pageTitle = 'Trade Monitor'; $pageSection = 'trade_monitor';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-column"></i>Trade Monitor</h1>
    <div class="breadcrumb">Live open positions &amp; deal activity across all accounts</div>
  </div>
  <button class="btn btn-outline" onclick="location.reload()"><i class="fa-solid fa-rotate"></i> Refresh</button>
</div>

<!-- Stats row -->
<div class="stats-grid">
  <div class="stat-card"><div class="val"><?= $totalPositions ?></div><div class="lbl">Open Positions</div><div class="sub"><?= count(array_unique(array_column($allPositions,'_login'))) ?> accounts</div></div>
  <div class="stat-card green"><div class="val">$<?= number_format($positiveFL,2) ?></div><div class="lbl">Floating Profit</div></div>
  <div class="stat-card red"><div class="val">$<?= number_format($negativeFL,2) ?></div><div class="lbl">Floating Loss</div></div>
  <div class="stat-card"><div class="val">$<?= number_format($positiveFL+$negativeFL,2) ?></div><div class="lbl">Net Float P&amp;L</div></div>
  <div class="stat-card orange"><div class="val"><?= $dealCount ?></div><div class="lbl">Deals Today</div><div class="sub">P: $<?= number_format($dealProfit,2) ?> / L: $<?= number_format($dealLoss,2) ?></div></div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:14px">
  <form method="GET" class="flex-filter">
    <div class="form-group" style="margin-bottom:0;flex:1;min-width:180px">
      <label class="form-label" style="font-size:11px">Client</label>
      <select name="login" class="form-control" onchange="this.form.submit()">
        <option value="">All Clients</option>
        <?php foreach($crmClients as $c): ?>
        <option value="<?= $c->mt5_login ?>" <?= $filterLogin==$c->mt5_login?'selected':'' ?>>
          <?= e($c->first_name.' '.$c->last_name) ?> (#<?= $c->mt5_login ?>)
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group" style="margin-bottom:0">
      <label class="form-label" style="font-size:11px">Deals Date</label>
      <input type="date" name="date" value="<?= e($dealsDate) ?>" class="form-control" onchange="this.form.submit()">
    </div>
    <a href="trade_monitor.php" class="btn btn-outline" style="align-self:flex-end">Reset</a>
  </form>
</div>

<!-- Tabs -->
<div style="display:flex;gap:8px;margin-bottom:14px">
  <button class="btn btn-primary" id="tab-pos" onclick="showTab('positions')"><i class="fa-solid fa-chart-line"></i> Open Positions (<?= $totalPositions ?>)</button>
  <button class="btn btn-outline" id="tab-deals" onclick="showTab('deals')"><i class="fa-solid fa-clock-rotate-left"></i> Deals (<?= $dealCount ?>)</button>
</div>

<!-- Open Positions Panel -->
<div id="panel-positions">
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-chart-line"></i>Open Positions</h2>
    <input type="text" id="search-pos" placeholder="Search symbol, login…" class="form-control" style="width:220px" oninput="filterPos()">
  </div>
  <?php if (empty($allPositions)): ?>
  <div class="empty"><i class="fa-solid fa-chart-line"></i><p>No open positions found<?= $filterLogin?" for #$filterLogin":'' ?>.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table" id="pos-table">
    <thead>
      <tr>
        <th>Ticket</th><th>Login</th><th>Symbol</th><th>Type</th>
        <th>Volume</th><th>Open Price</th><th>Current</th>
        <th>SL / TP</th><th>Float P&L</th><th>Open Time</th>
      </tr>
    </thead>
    <tbody id="pos-tbody">
    <?php foreach ($allPositions as $pos):
      $client = $pos['_client'] ?? null;
      $fl = (float)($pos['profit'] ?? 0);
      $flClass = $fl >= 0 ? 'text-green' : 'text-red';
      $typeLabel = match((int)($pos['action'] ?? 0)) { 0=>'BUY', 1=>'SELL', default=>'—' };
      $typeClass = $typeLabel === 'BUY' ? 'badge-active' : 'badge-danger';
    ?>
    <tr>
      <td style="font-family:monospace;font-size:12px"><?= $pos['position'] ?? $pos['ticket'] ?? '—' ?></td>
      <td>
        <?php if($client): ?>
        <a href="client_view.php?id=<?= $client->id ?>" style="color:var(--acc);font-size:13px"><?= e($client->first_name.' '.$client->last_name) ?></a><br>
        <span style="font-family:monospace;font-size:11px;color:var(--muted)">#<?= $pos['_login'] ?></span>
        <?php else: ?>
        <span style="font-family:monospace">#<?= $pos['_login'] ?></span>
        <?php endif; ?>
      </td>
      <td style="font-weight:600"><?= e($pos['symbol'] ?? '—') ?></td>
      <td><span class="badge <?= $typeClass ?>"><?= $typeLabel ?></span></td>
      <td style="font-size:13px"><?= number_format((float)($pos['volume'] ?? 0) / 10000, 2) ?> lots</td>
      <td style="font-family:monospace;font-size:12px"><?= number_format((float)($pos['priceOpen'] ?? $pos['openPrice'] ?? 0), 5) ?></td>
      <td style="font-family:monospace;font-size:12px"><?= number_format((float)($pos['priceCurrent'] ?? $pos['currentPrice'] ?? 0), 5) ?></td>
      <td style="font-size:11px;color:var(--muted)">
        SL: <?= number_format((float)($pos['sl'] ?? $pos['stopLoss'] ?? 0), 5) ?><br>
        TP: <?= number_format((float)($pos['tp'] ?? $pos['takeProfit'] ?? 0), 5) ?>
      </td>
      <td class="<?= $flClass ?>" style="font-weight:700">
        <?= $fl >= 0 ? '+' : '' ?><?= number_format($fl, 2) ?>
      </td>
      <td style="font-size:11px;color:var(--muted);white-space:nowrap">
        <?= isset($pos['timeCreate']) ? date('Y-m-d H:i', strtotime($pos['timeCreate'])) : (isset($pos['openTime']) ? date('Y-m-d H:i', strtotime($pos['openTime'])) : '—') ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
</div>

<!-- Deals Panel -->
<div id="panel-deals" style="display:none">
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-clock-rotate-left"></i>Deals on <?= e($dealsDate) ?></h2>
    <input type="text" id="search-deals" placeholder="Search symbol, login…" class="form-control" style="width:220px" oninput="filterDeals()">
  </div>
  <?php if (empty($allDeals)): ?>
  <div class="empty"><i class="fa-solid fa-chart-line"></i><p>No deals found for <?= e($dealsDate) ?><?= $filterLogin?" (#$filterLogin)":' (showing top 20 clients)' ?>.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table" id="deals-table">
    <thead>
      <tr><th>Deal ID</th><th>Login</th><th>Symbol</th><th>Action</th><th>Entry</th><th>Volume</th><th>Price</th><th>Profit</th><th>Commission</th><th>Time</th></tr>
    </thead>
    <tbody id="deals-tbody">
    <?php foreach ($allDeals as $d):
      $client = $d['_client'] ?? null;
      $profit = (float)($d['profit'] ?? 0);
      $action = (int)($d['action'] ?? 0);
      $entry  = (int)($d['entry'] ?? 0);
      $actionLabels = ['BUY','SELL','BALANCE','CREDIT','CHARGE','CORRECT','BONUS','COMMISSION','AGENTCOM','INTEREST','DIVID','TAX','AGENT','SOCOMP'];
      $entryLabels  = ['IN','OUT','INOUT','OUT_BY'];
    ?>
    <tr>
      <td style="font-family:monospace;font-size:12px"><?= $d['dealId'] ?? '—' ?></td>
      <td>
        <?php if($client): ?>
        <a href="client_view.php?id=<?= $client->id ?>" style="color:var(--acc);font-size:12px"><?= e($client->first_name.' '.$client->last_name) ?></a><br>
        <span style="font-family:monospace;font-size:11px;color:var(--muted)">#<?= $d['_login'] ?></span>
        <?php else: ?>
        <span style="font-family:monospace;font-size:12px">#<?= $d['_login'] ?></span>
        <?php endif; ?>
      </td>
      <td style="font-weight:600"><?= e($d['symbol'] ?? '—') ?></td>
      <td><span class="badge <?= $action===0?'badge-active':($action===1?'badge-danger':'') ?>"><?= $actionLabels[$action] ?? $action ?></span></td>
      <td style="font-size:12px;color:var(--muted)"><?= $entryLabels[$entry] ?? $entry ?></td>
      <td style="font-size:13px"><?= number_format((float)($d['volume'] ?? 0), 2) ?> lots</td>
      <td style="font-family:monospace;font-size:12px"><?= number_format((float)($d['price'] ?? 0), 5) ?></td>
      <td class="<?= $profit>=0?'text-green':'text-red' ?>" style="font-weight:700">
        <?= $profit>=0?'+':'' ?><?= number_format($profit,2) ?>
      </td>
      <td style="font-size:12px;color:var(--muted)"><?= number_format((float)($d['commission']??0),2) ?></td>
      <td style="font-size:11px;color:var(--muted);white-space:nowrap">
        <?= isset($d['time']) ? date('Y-m-d H:i', strtotime($d['time'])) : '—' ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function showTab(tab) {
  document.getElementById('panel-positions').style.display = tab === 'positions' ? '' : 'none';
  document.getElementById('panel-deals').style.display     = tab === 'deals'     ? '' : 'none';
  document.getElementById('tab-pos').className   = tab === 'positions' ? 'btn btn-primary' : 'btn btn-outline';
  document.getElementById('tab-deals').className = tab === 'deals'     ? 'btn btn-primary' : 'btn btn-outline';
}
function filterPos() {
  const q = document.getElementById('search-pos').value.toLowerCase();
  document.querySelectorAll('#pos-tbody tr').forEach(tr => {
    tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none';
  });
}
function filterDeals() {
  const q = document.getElementById('search-deals').value.toLowerCase();
  document.querySelectorAll('#deals-tbody tr').forEach(tr => {
    tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none';
  });
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
