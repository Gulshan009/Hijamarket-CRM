<?php
/**
 * Admin — MT5 Accounts Info
 * Live-view of all linked MT5 trading accounts:
 * Login · Name · Balance · Equity · Margin · Free Margin · Leverage · Group
 *
 * DB supplies the account list; live figures are fetched from MT5 Manager
 * per-row via ajax_mt5_account.php (10 concurrent requests, then next batch).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// ── Filters / pagination ──────────────────────────────────────────────────────
$search  = trim($_GET['q']   ?? '');
$grpFilter = trim($_GET['grp'] ?? '');
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 50;

$_mt5dc = isDemoMode() ? ' AND c.is_demo=1' : '';
$where  = 'WHERE ca.status="active"'.$_mt5dc;
$params = [];

if ($search) {
    $s = "%$search%";
    $where .= ' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR CAST(ca.mt5_login AS CHAR) LIKE ?)';
    $params = array_merge($params, [$s,$s,$s,$s]);
}
if ($grpFilter) {
    $where .= ' AND ca.mt5_group = ?';
    $params[] = $grpFilter;
}

$total = (int)dbVal(
    "SELECT COUNT(*) FROM crm_client_accounts ca
     JOIN crm_clients c ON c.id = ca.client_id $where", $params);

$accounts = dbRows(
    "SELECT ca.mt5_login, ca.mt5_group, ca.is_primary, ca.label,
            ca.master_password, ca.investor_password,
            c.id AS client_id, c.first_name, c.last_name, c.email, c.status AS client_status
     FROM crm_client_accounts ca
     JOIN crm_clients c ON c.id = ca.client_id
     $where
     ORDER BY ca.mt5_login ASC
     LIMIT $perPage OFFSET ".(($page-1)*$perPage), $params);

$pages = max(1, ceil($total / $perPage));

// Distinct groups for filter dropdown (from DB for speed)
$allGroups = dbRows(
    "SELECT DISTINCT mt5_group FROM crm_client_accounts
     WHERE status='active' AND mt5_group != '' ORDER BY mt5_group");

// Summary stats (DB-side, fast)
$totalAccounts = (int)dbVal("SELECT COUNT(*) FROM crm_client_accounts WHERE status='active'");
$totalClients  = (int)dbVal("SELECT COUNT(DISTINCT client_id) FROM crm_client_accounts WHERE status='active'");
$totalGroups   = (int)dbVal("SELECT COUNT(DISTINCT mt5_group) FROM crm_client_accounts WHERE status='active' AND mt5_group != ''");

// CSV export of live data — triggered after live-fetch completes (JS side)
$pageTitle   = 'MT5 Accounts Info';
$pageSection = 'mt5_accounts_info';
ob_start(); ?>

<style>
#acct-table th { white-space:nowrap; position:sticky; top:0; background:var(--bg2); z-index:2; }
#acct-table td { vertical-align:middle; }
.live-cell { min-width:90px; }
.live-loading { color:var(--fg2); font-size:11px; }
.live-err { color:#ef4444; font-size:11px; }
.live-val { font-weight:600; }
.pos-pnl { color:#22c55e; } .neg-pnl { color:#ef4444; }
.acct-badge-primary { background:rgba(108,140,255,.15);color:var(--acc);border:1px solid rgba(108,140,255,.25);
  padding:1px 7px;border-radius:10px;font-size:10px;font-weight:700;margin-left:4px; }
.progress-bar-wrap { height:3px;background:rgba(108,140,255,.15);border-radius:2px;margin-bottom:8px;overflow:hidden; }
.progress-bar-fill { height:100%;background:var(--acc);border-radius:2px;transition:width .3s; }
#totals-row td { font-weight:700;background:rgba(108,140,255,.07);border-top:2px solid rgba(108,140,255,.2);font-size:13px; }
</style>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-satellite-dish"></i> MT5 Accounts Live Info</h1>
    <div class="breadcrumb">Live balance, equity &amp; margin data from MT5 Manager</div>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <button id="btn-refresh" class="btn btn-primary" onclick="startFetch()">
      <i class="fa-solid fa-rotate"></i> Refresh Live Data
    </button>
    <button class="btn btn-outline" id="btn-csv" onclick="exportCsv()" title="Export visible rows to CSV">
      <i class="fa-solid fa-file-csv"></i> Export CSV
    </button>
  </div>
</div>

<!-- Stats -->
<div class="stats-grid" style="margin-bottom:16px">
  <div class="stat-card blue"><div class="val"><?= $totalAccounts ?></div><div class="lbl">Total MT5 Accounts</div></div>
  <div class="stat-card green"><div class="val"><?= $totalClients ?></div><div class="lbl">Clients with Accounts</div></div>
  <div class="stat-card"><div class="val"><?= $totalGroups ?></div><div class="lbl">MT5 Groups</div></div>
  <div class="stat-card orange" id="stat-loaded"><div class="val">0</div><div class="lbl">Rows Loaded</div></div>
  <div class="stat-card green" id="stat-total-bal"><div class="val">—</div><div class="lbl">Total Balance (page)</div></div>
  <div class="stat-card" id="stat-total-eq"><div class="val">—</div><div class="lbl">Total Equity (page)</div></div>
</div>

<!-- Filters -->
<div class="card" style="margin-bottom:14px">
  <div class="card-header" style="flex-wrap:wrap;gap:10px;padding:12px 16px">
    <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;flex:1">
      <input type="text" name="q" class="form-control" placeholder="Search login, name, email…"
             value="<?= e($search) ?>" style="max-width:240px">
      <select name="grp" class="form-control" style="max-width:220px">
        <option value="">All Groups</option>
        <?php foreach($allGroups as $g): ?>
        <option value="<?= e($g->mt5_group) ?>" <?= $grpFilter===$g->mt5_group?'selected':'' ?>><?= e($g->mt5_group) ?></option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
      <?php if($search||$grpFilter): ?>
      <a href="mt5_accounts_info" class="btn btn-outline">Clear</a>
      <?php endif; ?>
    </form>
    <div style="font-size:12px;color:var(--fg2);align-self:center">
      Showing <?= count($accounts) ?> of <?= $total ?> accounts
      &mdash; page <?= $page ?> of <?= $pages ?>
    </div>
  </div>

  <!-- Progress bar (hidden until fetch starts) -->
  <div class="progress-bar-wrap" id="progress-wrap" style="margin:0 16px;display:none">
    <div class="progress-bar-fill" id="progress-fill" style="width:0%"></div>
  </div>
  <div id="fetch-status" style="padding:4px 16px 8px;font-size:12px;color:var(--fg2);display:none"></div>

  <?php if (!$accounts): ?>
    <div class="empty"><i class="fa-solid fa-table"></i><p>No accounts match the filter.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table" id="acct-table">
    <thead>
      <tr>
        <th>#</th>
        <th>MT5 Login</th>
        <th>Client</th>
        <th>Email</th>
        <th>Group</th>
        <th class="live-cell" style="text-align:right">Balance</th>
        <th class="live-cell" style="text-align:right">Equity</th>
        <th class="live-cell" style="text-align:right">Margin</th>
        <th class="live-cell" style="text-align:right">Free Margin</th>
        <th class="live-cell" style="text-align:right">Margin Level</th>
        <th style="text-align:right">Leverage</th>
        <th>Status</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody id="acct-tbody">
    <?php $rowIdx = 0; foreach($accounts as $a): $rowIdx++; ?>
    <tr data-login="<?= (int)$a->mt5_login ?>"
        data-name="<?= e($a->first_name.' '.$a->last_name) ?>"
        data-email="<?= e($a->email) ?>"
        data-group="<?= e($a->mt5_group??'') ?>"
        data-client="<?= $a->client_id ?>">
      <td style="color:var(--muted);font-size:12px"><?= ($page-1)*$perPage + $rowIdx ?></td>
      <td>
        <code style="background:rgba(34,197,94,.1);color:#22c55e;padding:2px 8px;border-radius:4px;font-size:13px"><?= (int)$a->mt5_login ?></code>
        <?php if($a->is_primary): ?><span class="acct-badge-primary">PRIMARY</span><?php endif; ?>
        <?php if($a->label): ?><div style="font-size:11px;color:var(--fg2);margin-top:2px"><?= e($a->label) ?></div><?php endif; ?>
      </td>
      <td>
        <a href="client_view.php?id=<?= $a->client_id ?>" style="color:var(--acc);font-weight:600">
          <?= e($a->first_name.' '.$a->last_name) ?>
        </a>
        <div style="font-size:11px;color:var(--fg2)">#<?= $a->client_id ?></div>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($a->email) ?></td>
      <td><code style="font-size:11px;color:var(--fg2)"><?= e($a->mt5_group??'—') ?></code></td>
      <td class="live-cell" style="text-align:right" data-field="balance">
        <span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>
      </td>
      <td class="live-cell" style="text-align:right" data-field="equity">
        <span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>
      </td>
      <td class="live-cell" style="text-align:right" data-field="margin">
        <span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>
      </td>
      <td class="live-cell" style="text-align:right" data-field="free-margin">
        <span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>
      </td>
      <td class="live-cell" style="text-align:right" data-field="margin-level">
        <span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>
      </td>
      <td style="text-align:right" data-field="leverage">
        <span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>
      </td>
      <td><?= badge($a->client_status??'active') ?></td>
      <td>
        <div style="display:flex;gap:4px;flex-wrap:wrap">
          <button class="btn btn-xs btn-outline" style="border-color:var(--acc);color:var(--acc)"
            onclick="showDetail(<?= (int)$a->mt5_login ?>, '<?= e(addslashes($a->first_name.' '.$a->last_name)) ?>')">
            <i class="fa-solid fa-magnifying-glass-chart"></i>
          </button>
          <a href="client_view.php?id=<?= $a->client_id ?>" class="btn btn-xs btn-outline" title="Client view">
            <i class="fa-solid fa-user"></i>
          </a>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr id="totals-row" style="display:none">
        <td colspan="5" style="text-align:right;padding-right:12px;font-size:12px;color:var(--fg2)">PAGE TOTALS</td>
        <td style="text-align:right" id="tot-balance">—</td>
        <td style="text-align:right" id="tot-equity">—</td>
        <td style="text-align:right" id="tot-margin">—</td>
        <td style="text-align:right" id="tot-free-margin">—</td>
        <td colspan="4"></td>
      </tr>
    </tfoot>
  </table>
  </div>

  <!-- Pagination -->
  <?php if($pages > 1): ?>
  <div class="pagination" style="padding:12px 16px">
    <?php if($page>1): ?>
    <a href="?q=<?= urlencode($search) ?>&grp=<?= urlencode($grpFilter) ?>&p=<?= $page-1 ?>" class="btn btn-outline btn-sm">‹ Prev</a>
    <?php endif; ?>
    <?php
    $pStart = max(1, $page-2); $pEnd = min($pages, $page+2);
    for($pp=$pStart;$pp<=$pEnd;$pp++): ?>
    <a href="?q=<?= urlencode($search) ?>&grp=<?= urlencode($grpFilter) ?>&p=<?= $pp ?>"
       class="btn <?= $pp===$page?'btn-primary':'btn-outline' ?> btn-sm"><?= $pp ?></a>
    <?php endfor; ?>
    <?php if($page<$pages): ?>
    <a href="?q=<?= urlencode($search) ?>&grp=<?= urlencode($grpFilter) ?>&p=<?= $page+1 ?>" class="btn btn-outline btn-sm">Next ›</a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php endif; ?>
</div>

<!-- Detail Modal -->
<div class="modal-overlay" id="detail-modal">
  <div class="modal" style="max-width:680px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-satellite-dish"></i> Live MT5 Detail — <span id="dm-label"></span></h3>
      <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">×</button>
    </div>
    <div class="modal-body" id="dm-body">
      <div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin"></i></div>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// ── Cached live data (login → data object) ─────────────
const _cache = {};
const _rows  = Array.from(document.querySelectorAll('#acct-tbody tr[data-login]'));
const BATCH  = 10; // concurrent fetches
let _done = 0, _total = _rows.length, _fetching = false;
let _totBal = 0, _totEq = 0, _totMar = 0, _totFree = 0;

function fmt(v)    { return '$'+parseFloat(v||0).toLocaleString('en',{minimumFractionDigits:2,maximumFractionDigits:2}); }
function fmtLev(v) { return v&&parseInt(v)>0?'1:'+parseInt(v):'—'; }
function fmtMl(eq,mar) {
  const m=parseFloat(mar||0);
  return m>0?Math.round(parseFloat(eq||0)/m*100)+'%':'—';
}

function fillRow(tr, data) {
  const a = data.account || data;
  const bal = parseFloat(a.balance||a.Balance||0);
  const eq  = parseFloat(a.equity||a.Equity||0);
  const mar = parseFloat(a.margin||a.Margin||0);
  const fre = parseFloat(a.marginFree||a.MarginFree||0);
  const lev = parseInt(a.leverage||a.Leverage||0);
  const ml  = mar>0?Math.round(eq/mar*100)+'%':'—';

  const pnl = eq - bal; // positive or negative
  const eqColor = pnl >= 0 ? '#22c55e' : '#ef4444';

  function setCell(field, html) {
    const td = tr.querySelector('td[data-field="'+field+'"]');
    if (td) td.innerHTML = html;
  }
  setCell('balance',      '<span class="live-val">'+fmt(bal)+'</span>');
  setCell('equity',       '<span class="live-val" style="color:'+eqColor+'">'+fmt(eq)+'</span>');
  setCell('margin',       '<span class="live-val">'+fmt(mar)+'</span>');
  setCell('free-margin',  '<span class="live-val">'+fmt(fre)+'</span>');
  setCell('margin-level', '<span class="live-val">'+ml+'</span>');
  setCell('leverage',     '<span class="live-val">'+fmtLev(lev)+'</span>');

  _totBal += bal; _totEq += eq; _totMar += mar; _totFree += fre;
}

function errRow(tr, msg) {
  ['balance','equity','margin','free-margin','margin-level','leverage'].forEach(f => {
    const td = tr.querySelector('td[data-field="'+f+'"]');
    if (td) td.innerHTML = f==='balance'?'<span class="live-err" title="'+msg+'"><i class="fa-solid fa-triangle-exclamation"></i> Error</span>':'<span style="color:var(--muted)">—</span>';
  });
}

function fetchRow(tr) {
  const login = tr.dataset.login;
  if (_cache[login]) { fillRow(tr, _cache[login]); return Promise.resolve(); }
  return fetch('/ajax_mt5_account?login='+login)
    .then(r => r.json())
    .then(d => {
      if (d.error) { errRow(tr, d.error); return; }
      _cache[login] = d;
      fillRow(tr, d);
    })
    .catch(e => errRow(tr, e.message));
}

async function startFetch() {
  if (_fetching) return;
  _fetching = true;
  _done = 0; _totBal = 0; _totEq = 0; _totMar = 0; _totFree = 0;
  document.getElementById('btn-refresh').disabled = true;
  document.getElementById('btn-refresh').innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Loading…';
  document.getElementById('progress-wrap').style.display = '';
  document.getElementById('fetch-status').style.display = '';
  document.getElementById('totals-row').style.display = 'none';

  // Reset spinner in each row
  _rows.forEach(tr => {
    ['balance','equity','margin','free-margin','margin-level','leverage'].forEach(f => {
      const td = tr.querySelector('td[data-field="'+f+'"]');
      if (td) td.innerHTML = '<span class="live-loading"><i class="fa-solid fa-spinner fa-spin fa-xs"></i></span>';
    });
  });

  for (let i = 0; i < _rows.length; i += BATCH) {
    const batch = _rows.slice(i, i+BATCH);
    await Promise.all(batch.map(tr => fetchRow(tr)));
    _done += batch.length;
    const pct = Math.round(_done/_total*100);
    document.getElementById('progress-fill').style.width = pct+'%';
    document.getElementById('fetch-status').textContent = 'Loaded '+_done+' / '+_total+' accounts…';
    document.getElementById('stat-loaded').querySelector('.val').textContent = _done;
  }

  // Update aggregate stat cards
  document.getElementById('stat-total-bal').querySelector('.val').textContent = fmt(_totBal);
  document.getElementById('stat-total-eq').querySelector('.val').textContent  = fmt(_totEq);

  // Totals row in table
  document.getElementById('tot-balance').textContent   = fmt(_totBal);
  document.getElementById('tot-equity').textContent    = fmt(_totEq);
  document.getElementById('tot-margin').textContent    = fmt(_totMar);
  document.getElementById('tot-free-margin').textContent = fmt(_totFree);
  document.getElementById('totals-row').style.display = '';

  document.getElementById('fetch-status').textContent  = '✓ All '+_total+' accounts loaded.';
  document.getElementById('btn-refresh').disabled = false;
  document.getElementById('btn-refresh').innerHTML = '<i class="fa-solid fa-rotate"></i> Refresh Live Data';
  _fetching = false;
}

// ── Detail modal ───────────────────────────────────────
function renderMt5Detail(data) {
  if (data.error) return '<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> '+data.error+'</div>';
  const a  = data.account||data, ps=data.openPositions||[], dc=data.recentDealsCount??'—';
  const fmt2 = v=>'$'+parseFloat(v||0).toFixed(2);
  const ml=parseFloat(a.margin||a.Margin||0)>0?Math.round(parseFloat(a.equity||a.Equity||0)/parseFloat(a.margin||a.Margin||0)*100)+'%':'—';
  const reg=a.registration?new Date(a.registration).toLocaleDateString():null;
  let html=`<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;font-size:13px;margin-bottom:14px">
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Login</div><strong style="font-size:15px">#${a.login||a.Login}</strong></div>
    <div style="background:rgba(34,197,94,.1);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Balance</div><strong style="color:#22c55e;font-size:15px">${fmt2(a.balance||a.Balance)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Equity</div><strong style="font-size:15px">${fmt2(a.equity||a.Equity)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Margin</div><strong>${fmt2(a.margin||a.Margin)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Free Margin</div><strong>${fmt2(a.marginFree||a.MarginFree)}</strong></div>
    <div style="background:rgba(0,0,0,.14);border-radius:8px;padding:10px"><div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Margin Level</div><strong>${ml}</strong></div>
  </div>
  <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:6px;font-size:12px;margin-bottom:14px">
    <div><span style="color:var(--fg2)">Name:</span> <strong>${a.name||a.Name||'—'}</strong></div>
    <div><span style="color:var(--fg2)">Group:</span> <strong>${a.group||a.Group||'—'}</strong></div>
    <div><span style="color:var(--fg2)">Leverage:</span> <strong>1:${a.leverage||a.Leverage||'—'}</strong></div>
    <div><span style="color:var(--fg2)">Currency:</span> <strong>${a.currency||a.Currency||'USD'}</strong></div>
    <div><span style="color:var(--fg2)">Credit:</span> <strong>${fmt2(a.credit||a.Credit)}</strong></div>
    <div><span style="color:var(--fg2)">Country:</span> <strong>${a.country||a.Country||'—'}</strong></div>
    ${reg?`<div><span style="color:var(--fg2)">Registered:</span> <strong>${reg}</strong></div>`:''}
    <div><span style="color:var(--fg2)">Recent Deals (7d):</span> <strong>${dc}</strong></div>
  </div>`;
  if(ps.length){
    html+=`<div style="font-size:11px;font-weight:600;margin-bottom:6px;color:var(--fg2)">OPEN POSITIONS (${ps.length})</div>
    <div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:11px">
    <thead><tr style="background:rgba(0,0,0,.15)">
      <th style="padding:5px 7px">Ticket</th><th style="padding:5px 7px">Symbol</th>
      <th style="padding:5px 7px;text-align:right">Volume</th>
      <th style="padding:5px 7px;text-align:right">P&amp;L</th>
      <th style="padding:5px 7px;text-align:right">Swap</th>
    </tr></thead><tbody>`;
    ps.forEach(p=>{const pnl=parseFloat(p.profit||p.Profit||0);
      html+=`<tr style="border-bottom:1px solid rgba(255,255,255,.04)">
        <td style="padding:4px 7px;color:var(--fg2)">${p.ticket||p.Ticket}</td>
        <td style="padding:4px 7px;font-weight:600">${p.symbol||p.Symbol||'—'}</td>
        <td style="padding:4px 7px;text-align:right">${parseFloat(p.volume||p.Volume||0).toFixed(2)}</td>
        <td style="padding:4px 7px;text-align:right;color:${pnl>=0?'#22c55e':'#ef4444'};font-weight:600">${pnl>=0?'+':''}${pnl.toFixed(2)}</td>
        <td style="padding:4px 7px;text-align:right;color:var(--fg2)">${parseFloat(p.swap||p.Swap||0).toFixed(2)}</td>
      </tr>`;});
    html+='</tbody></table></div>';
  } else {
    html+='<p style="color:var(--fg2);font-size:12px"><i class="fa-solid fa-inbox"></i> No open positions.</p>';
  }
  return html;
}

function showDetail(login, name) {
  document.getElementById('dm-label').textContent = name+' (#'+login+')';
  document.getElementById('dm-body').innerHTML = '<div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin"></i> Fetching live data…</div>';
  document.getElementById('detail-modal').classList.add('open');
  const cached = _cache[login];
  if (cached) { document.getElementById('dm-body').innerHTML = renderMt5Detail(cached); return; }
  fetch('/ajax_mt5_account?login='+login)
    .then(r=>r.json())
    .then(d=>{ _cache[login]=d; document.getElementById('dm-body').innerHTML=renderMt5Detail(d); })
    .catch(()=>{ document.getElementById('dm-body').innerHTML='<div class="alert alert-danger">Failed to reach MT5 Manager.</div>'; });
}

// ── CSV export ─────────────────────────────────────────
function exportCsv() {
  const headers = ['MT5 Login','Client Name','Email','Group','Balance','Equity','Margin','Free Margin','Leverage'];
  const rows = [headers.join(',')];
  _rows.forEach(tr => {
    const login = tr.dataset.login;
    const d = _cache[login];
    const a = d?(d.account||d):null;
    const esc = v => '"'+String(v).replace(/"/g,'""')+'"';
    rows.push([
      login,
      esc(tr.dataset.name),
      esc(tr.dataset.email),
      esc(tr.dataset.group),
      a?parseFloat(a.balance||a.Balance||0).toFixed(2):'',
      a?parseFloat(a.equity||a.Equity||0).toFixed(2):'',
      a?parseFloat(a.margin||a.Margin||0).toFixed(2):'',
      a?parseFloat(a.marginFree||a.MarginFree||0).toFixed(2):'',
      a?parseInt(a.leverage||a.Leverage||0):'',
    ].join(','));
  });
  const blob = new Blob([rows.join('\n')], {type:'text/csv'});
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = 'mt5_accounts_<?= date('Y-m-d') ?>.csv';
  a.click();
}

// Auto-start live fetch on page load
document.addEventListener('DOMContentLoaded', () => { if (_total > 0) startFetch(); });
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
