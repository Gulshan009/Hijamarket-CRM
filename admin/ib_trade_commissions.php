<?php
/**
 * Admin — IB Trade Commission Calculator (Lot-Wise)
 *
 * Flow:
 *  1. Select a CRM client (who has an MT5 login and is under an IB).
 *  2. Choose a date range.
 *  3. Click "Fetch Deals" → calls Manager API GET /api/deal/{login}/range.
 *  4. Review the deal list with volume/lots per trade.
 *  5. Click "Calculate & Record Commission" → runs calcIbTradeCommission() per deal.
 *     Deals already processed are automatically skipped (deduplication by deal_id).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── POST: Process commission for selected deals ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $clientId  = (int)($_POST['client_id']  ?? 0);
    $mt5Login  = (int)($_POST['mt5_login']  ?? 0);
    $dealIds   = $_POST['deal_ids'] ?? [];
    $dealVols  = $_POST['deal_vols']  ?? [];
    $dealSymbs = $_POST['deal_symbs'] ?? [];

    if ($clientId && $mt5Login && is_array($dealIds) && count($dealIds)) {
        $processed = 0;
        $skipped   = 0;
        foreach ($dealIds as $i => $rawDealId) {
            $dealId = (int)$rawDealId;
            $lots   = (float)($dealVols[$i]  ?? 0);
            $symbol = preg_replace('/[^A-Z0-9.#_-]/i', '', (string)($dealSymbs[$i] ?? ''));
            if ($dealId <= 0 || $lots <= 0) continue;

            // Check if already processed
            $exists = dbVal("SELECT COUNT(*) FROM crm_ib_commissions WHERE client_id=? AND deal_id=? AND commission_type='trade'",
                [$clientId, $dealId]);
            if ($exists) { $skipped++; continue; }

            calcIbTradeCommission($clientId, $lots, $dealId, $symbol);
            $processed++;
        }
        audit($admin->id, $admin->name, 'calc_trade_commission', 'client', $clientId,
            "Processed $processed deals for client #$clientId (MT5 $mt5Login). Skipped $skipped duplicates.");
        $msg = "Processed $processed deals" . ($skipped ? ", skipped $skipped already-processed." : ".");
        $msgType = 'success';
    } else {
        $msg = "Please select a client and at least one deal.";
        $msgType = 'danger';
    }
}

// ── Data ─────────────────────────────────────────────────────────────────────
$_itcdc = isDemoMode() ? ' AND c.is_demo=1' : '';
$clients = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.mt5_login, c.mt5_group, c.ib_id,
            i.name AS ib_name
     FROM crm_clients c
     LEFT JOIN crm_ibs i ON i.id = c.ib_id
     WHERE c.mt5_login > 0 AND c.ib_id > 0$_itcdc
     ORDER BY c.first_name, c.last_name"
);

$selectedClientId = (int)($_GET['client_id'] ?? ($_POST['client_id'] ?? 0));
$selectedClient   = $selectedClientId ? dbRow(
    "SELECT c.*, i.name AS ib_name FROM crm_clients c LEFT JOIN crm_ibs i ON i.id=c.ib_id WHERE c.id=?",
    [$selectedClientId]
) : null;

$dateFrom = $_GET['from'] ?? date('Y-m-01');
$dateTo   = $_GET['to']   ?? date('Y-m-d');

$pageTitle = 'IB Trade Commission Calculator'; $pageSection = 'ib_trade_commissions';
ob_start(); ?>

<style>
/* Trade Commission — desktop */
.tc-layout{grid-template-columns:300px 1fr;gap:18px;align-items:start}
.tc-stats{grid-template-columns:repeat(3,1fr);margin-bottom:14px}
.tc-info-banner{background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px 18px;margin-bottom:18px}
.tc-info-steps{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px;margin-top:10px;font-size:13px}
.tc-sidebar-card{margin-bottom:0}
.tc-client-list{max-height:480px;overflow-y:auto}
.tc-client-bar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:16px}
.tc-client-meta{font-size:13px;color:var(--muted)}
.tc-date-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.tc-date-input{font-size:13px}
.tc-process-bar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:16px}

/* Tablet (≤ 900px) */
@media(max-width:900px){
  .tc-layout{grid-template-columns:1fr!important}
  .tc-client-list{max-height:260px}
  .tc-info-steps{grid-template-columns:1fr 1fr}
}

/* Mobile (≤ 768px) */
@media(max-width:768px){
  .tc-layout{grid-template-columns:1fr!important;gap:12px}
  .tc-stats{grid-template-columns:1fr;gap:10px}
  .tc-info-banner{padding:10px 12px}
  .tc-info-steps{grid-template-columns:1fr;gap:8px}
  .tc-client-bar{flex-direction:column;align-items:flex-start;padding:14px}
  .tc-date-row{width:100%;flex-direction:column;align-items:stretch}
  .tc-date-row .btn{width:100%;justify-content:center}
  .tc-date-input{width:100%}
  .tc-process-bar{flex-direction:column;align-items:flex-start;padding:14px;gap:10px}
  .tc-process-bar .btn{width:100%;justify-content:center}
  .tc-client-list{max-height:200px}
}

/* Small mobile (≤ 480px) */
@media(max-width:480px){
  .tc-client-meta{font-size:11px}
  .tc-info-steps>div{padding:8px;font-size:12px}
}
</style>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-line"></i> IB Trade Commission (Lot-Wise)</h1>
    <div class="breadcrumb">Calculate and record IB commission based on lots traded — $/lot × volume</div>
  </div>
  <div class="flex-row">
    <a href="ib_commission_regen.php" class="btn btn-primary"><i class="fa-solid fa-arrows-rotate"></i> Bulk Regen</a>
    <a href="ib_group_commissions.php" class="btn btn-outline"><i class="fa-solid fa-percent"></i> Group Rates</a>
  </div>
</div>

<?php if($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- Info Banner -->
<div class="tc-info-banner">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> How Lot-Wise Commission Works:</strong>
  <div class="tc-info-steps">
    <div style="background:rgba(34,197,94,0.08);border:1px solid rgba(34,197,94,0.2);border-radius:6px;padding:10px">
      <strong style="color:#22c55e">Step 1 — Set Rates</strong><br>
      Configure $/lot rates in <a href="ib_group_commissions.php" style="color:#22c55e">Group Rates</a> per IB.
    </div>
    <div style="background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.2);border-radius:6px;padding:10px">
      <strong style="color:#f59e0b">Step 2 — Select Client</strong><br>
      Choose a client below, set a date range, and click <strong>Fetch Deals</strong> to pull live MT5 trade history.
    </div>
    <div style="background:rgba(108,140,255,0.08);border:1px solid rgba(108,140,255,0.2);border-radius:6px;padding:10px">
      <strong style="color:var(--acc)">Step 3 — Process</strong><br>
      Select deals and click <strong>Calculate Commission</strong>. Already-processed deals are auto-skipped.
    </div>
  </div>
</div>

<div class="grid-2 tc-layout">

<!-- Client Selector -->
<div class="card tc-sidebar-card">
  <div class="card-header"><h2><i class="fa-solid fa-users"></i> Select Client</h2></div>
  <div style="padding:8px">
    <div style="padding:8px;border-bottom:1px solid var(--bor);margin-bottom:6px">
      <input type="text" id="clientSearch" placeholder="Search clients…" class="form-control" style="font-size:12px">
    </div>
    <div id="clientList" class="tc-client-list">
    <?php foreach($clients as $cl): ?>
    <a href="?client_id=<?= $cl->id ?>&from=<?= e($dateFrom) ?>&to=<?= e($dateTo) ?>"
      style="display:flex;align-items:center;justify-content:space-between;padding:8px 10px;border-radius:6px;text-decoration:none;color:var(--fg);background:<?= $selectedClientId===$cl->id?'rgba(108,140,255,0.12)':'transparent' ?>;border:1px solid <?= $selectedClientId===$cl->id?'rgba(108,140,255,0.3)':'transparent' ?>;margin-bottom:2px">
      <div>
        <div style="font-weight:600;font-size:13px"><?= e($cl->first_name.' '.$cl->last_name) ?></div>
        <div style="font-size:11px;color:var(--muted)">MT5: <?= e($cl->mt5_login) ?> · IB: <?= e($cl->ib_name??'—') ?></div>
        <?php if($cl->mt5_group): ?>
        <code style="font-size:10px;color:var(--acc)"><?= e($cl->mt5_group) ?></code>
        <?php endif; ?>
      </div>
      <?php if($selectedClientId===$cl->id): ?>
      <i class="fa-solid fa-chevron-right" style="color:var(--acc)"></i>
      <?php endif; ?>
    </a>
    <?php endforeach; ?>
    <?php if(!$clients): ?>
    <div class="empty" style="padding:20px"><p style="font-size:13px">No clients with MT5 logins under IBs found.</p></div>
    <?php endif; ?>
    </div>
  </div>
</div>

<!-- Main Content -->
<div>
<?php if(!$selectedClient): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-hand-pointer"></i><p>Select a client from the left to load their MT5 trade history.</p></div></div>

<?php else: ?>

<!-- Client Info Bar -->
<div class="card" style="margin-bottom:14px">
  <div class="tc-client-bar">
    <div>
      <div style="font-size:18px;font-weight:700"><?= e($selectedClient->first_name.' '.$selectedClient->last_name) ?></div>
      <div class="tc-client-meta">
        MT5: <strong style="color:var(--fg)"><?= e($selectedClient->mt5_login) ?></strong>
        &nbsp;·&nbsp; Group: <code style="color:var(--acc)"><?= e($selectedClient->mt5_group ?: '(none)') ?></code>
        &nbsp;·&nbsp; IB: <strong style="color:var(--fg)"><?= e($selectedClient->ib_name ?: '(none)') ?></strong>
      </div>
    </div>
    <div class="tc-date-row">
      <input type="date" id="dateFrom" value="<?= e($dateFrom) ?>" class="form-control tc-date-input">
      <span style="color:var(--muted);font-size:13px">to</span>
      <input type="date" id="dateTo" value="<?= e($dateTo) ?>" class="form-control tc-date-input">
      <button id="fetchDealsBtn" class="btn btn-primary" onclick="fetchDeals()">
        <i class="fa-solid fa-download"></i> Fetch Deals
      </button>
    </div>
  </div>
</div>

<!-- Commission Summary for this Client -->
<?php
$tradeSummary = dbRow(
    "SELECT COUNT(*) AS deal_count, COALESCE(SUM(lots),0) AS total_lots, COALESCE(SUM(amount),0) AS total_comm
     FROM crm_ib_commissions WHERE client_id=? AND commission_type='trade'",
    [$selectedClientId]
);
$processedDealIds = dbRows(
    "SELECT DISTINCT deal_id FROM crm_ib_commissions WHERE client_id=? AND commission_type='trade' AND deal_id>0",
    [$selectedClientId]
);
$processedSet = array_map(fn($r) => (int)$r->deal_id, $processedDealIds);
?>
<div class="stats-grid tc-stats">
  <div class="stat-card"><div class="val"><?= (int)$tradeSummary->deal_count ?></div><div class="lbl">Deals Processed</div></div>
  <div class="stat-card green"><div class="val"><?= number_format((float)$tradeSummary->total_lots,2) ?></div><div class="lbl">Total Lots</div></div>
  <div class="stat-card orange"><div class="val">$<?= number_format((float)$tradeSummary->total_comm,2) ?></div><div class="lbl">Total Commission</div></div>
</div>

<!-- Deal Table (loaded via JS) -->
<div class="card" style="margin-bottom:14px">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <h2><i class="fa-solid fa-list"></i> <span id="dealCountLabel">MT5 Deals</span></h2>
    <div class="flex-row">
      <button id="selectAllBtn" class="btn btn-xs btn-outline" onclick="toggleSelectAll()" style="display:none">Select All</button>
    </div>
  </div>
  <div id="dealsContainer">
    <div class="empty"><i class="fa-solid fa-arrows-rotate"></i><p>Click <strong>Fetch Deals</strong> to load trade history from Manager API.</p></div>
  </div>
</div>

<!-- Process Form (hidden until deals are loaded) -->
<form method="post" id="processForm" style="display:none">
  <?= csrf_field() ?>
  <input type="hidden" name="client_id" value="<?= $selectedClientId ?>">
  <input type="hidden" name="mt5_login"  value="<?= e($selectedClient->mt5_login) ?>">
  <div id="processInputs"></div>
  <div class="card">
    <div class="tc-process-bar">
      <div>
        <span id="selectedCount" style="font-weight:700;color:var(--acc)">0</span>
        <span style="color:var(--muted);font-size:13px"> deals selected ·
          <span id="selectedLots" style="color:var(--fg)">0.00</span> total lots</span>
      </div>
      <button type="submit" class="btn btn-primary" id="processBtn" disabled>
        <i class="fa-solid fa-calculator"></i> Calculate &amp; Record Commission
      </button>
    </div>
  </div>
</form>

<?php endif; ?>
</div><!-- end main -->
</div><!-- end grid -->

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const LOGIN     = <?= $selectedClient ? (int)$selectedClient->mt5_login : 0 ?>;
const CSRF      = '<?= csrf_token() ?>';
const PROCESSED = new Set(<?= json_encode($processedSet ?? []) ?>);

function fetchDeals() {
    if (!LOGIN) return;
    const btn  = document.getElementById('fetchDealsBtn');
    const from = document.getElementById('dateFrom').value;
    const to   = document.getElementById('dateTo').value;
    if (!from || !to) { alert('Please select a date range.'); return; }

    btn.disabled  = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Fetching…';

    const fd = new FormData();
    fd.append('action', 'fetch_deals');
    fd.append('login',  LOGIN);
    fd.append('from',   from);
    fd.append('to',     to);
    fd.append('_csrf',  CSRF);

    fetch('ajax_mt5_proxy.php', { method: 'POST', body: fd, signal: AbortSignal.timeout(30000) })
    .then(r => r.json())
    .then(data => {
        if (data.ok === false) throw new Error(data.error || 'API error');
        const deals = Array.isArray(data.deals) ? data.deals : [];
        renderDeals(deals, from, to);
    })
    .catch(err => {
        document.getElementById('dealsContainer').innerHTML =
            `<div class="empty" style="color:#ef4444"><i class="fa-solid fa-circle-exclamation"></i><p>Error: ${err.message}<br><small>Check that the Manager API is running and reachable by the server.</small></p></div>`;
    })
    .finally(() => {
        btn.disabled  = false;
        btn.innerHTML = '<i class="fa-solid fa-download"></i> Fetch Deals';
    });
}

function renderDeals(deals, from, to) {
    // Only show closing trades with actual volume — handle both int and string enum from API
    // action: int 0=BUY,1=SELL or string 'DEAL_BUY','DEAL_SELL'
    // entry:  int 0=IN,1=OUT,2=INOUT or string 'IN','OUT','INOUT'
    const tradingDeals = deals.filter(d => {
        const vol = parseFloat(d.volume) || 0;
        if (vol <= 0) return false;
        const entry  = d.entry;
        const action = d.action;
        const isClosing = (entry === 1 || entry === 2 || entry === '1' || entry === '2' ||
                           entry === 'OUT' || entry === 'INOUT');
        const isTrade   = (action === 0 || action === 1 || action === '0' || action === '1' ||
                           action === 'DEAL_BUY' || action === 'DEAL_SELL' ||
                           (typeof action === 'string' && action.startsWith('DEAL_') &&
                            !action.toUpperCase().includes('BALANCE') &&
                            !action.toUpperCase().includes('CREDIT')));
        return isClosing && isTrade;
    });

    document.getElementById('dealCountLabel').textContent = `${tradingDeals.length} Deals (${from} → ${to})`;

    if (tradingDeals.length === 0) {
        document.getElementById('dealsContainer').innerHTML =
            `<div class="empty"><i class="fa-solid fa-inbox"></i><p>No closed deals in this period.</p></div>`;
        document.getElementById('processForm').style.display = 'none';
        document.getElementById('selectAllBtn').style.display = 'none';
        return;
    }

    let html = `<div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:13px">
        <thead><tr style="background:var(--glass)">
          <th style="padding:10px 14px;text-align:left">
            <input type="checkbox" id="masterCheck" onchange="toggleSelectAll(this.checked)" style="cursor:pointer">
          </th>
          <th style="padding:10px 8px;text-align:left">Deal ID</th>
          <th style="padding:10px 8px;text-align:left">Time</th>
          <th style="padding:10px 8px;text-align:left">Symbol</th>
          <th style="padding:10px 8px;text-align:center">Action</th>
          <th style="padding:10px 8px;text-align:right">Lots</th>
          <th style="padding:10px 8px;text-align:right">Profit</th>
          <th style="padding:10px 8px;text-align:center">Status</th>
        </tr></thead><tbody>`;

    tradingDeals.forEach(d => {
        const already = PROCESSED.has(d.dealId);
        const lots    = (typeof d.volume === 'number') ? d.volume.toFixed(2) : '0.00';
        const profit  = (typeof d.profit === 'number') ? d.profit.toFixed(2) : '0.00';
        const cls     = already ? `style="opacity:0.5"` : '';
        html += `<tr ${cls} style="border-bottom:1px solid var(--bor)" data-lots="${lots}" data-symbol="${d.symbol||''}" data-dealid="${d.dealId}">
          <td style="padding:8px 14px">
            <input type="checkbox" class="deal-check" value="${d.dealId}"
              data-lots="${lots}" data-symbol="${d.symbol||''}"
              ${already ? 'disabled checked title="Already processed"' : ''}
              onchange="updateSelection()">
          </td>
          <td style="padding:8px;font-family:monospace;color:var(--acc)">#${d.dealId}</td>
          <td style="padding:8px;font-size:12px;color:var(--muted)">${new Date(d.time).toLocaleString()}</td>
          <td style="padding:8px;font-weight:700">${d.symbol||'—'}</td>
          <td style="padding:8px;text-align:center">
            <span class="badge ${d.action?.includes('BUY')?'badge-green':'badge-orange'}">${d.action?.replace('DEAL_','')??'—'}</span>
          </td>
          <td style="padding:8px;text-align:right;font-weight:700;color:var(--acc)">${lots}</td>
          <td style="padding:8px;text-align:right;color:${parseFloat(profit)>=0?'#22c55e':'#ef4444'}">${profit}</td>
          <td style="padding:8px;text-align:center">
            ${already ? '<span class="badge badge-secondary">Processed</span>' : '<span class="badge badge-info">New</span>'}
          </td>
        </tr>`;
    });

    html += '</tbody></table></div>';
    document.getElementById('dealsContainer').innerHTML = html;
    document.getElementById('processForm').style.display = '';
    document.getElementById('selectAllBtn').style.display = '';

    // Auto-select all new deals
    document.querySelectorAll('.deal-check:not([disabled])').forEach(c => { c.checked = true; });
    updateSelection();
}

function toggleSelectAll(state) {
    const checks = document.querySelectorAll('.deal-check:not([disabled])');
    const master  = document.getElementById('masterCheck');
    const newState = (state !== undefined) ? state : (master ? !master.checked : true);
    checks.forEach(c => { c.checked = newState; });
    if (master) master.checked = newState;
    updateSelection();
}

function updateSelection() {
    const checks = document.querySelectorAll('.deal-check:not([disabled]):checked');
    let totalLots = 0;
    const inputs  = document.getElementById('processInputs');
    inputs.innerHTML = '';

    checks.forEach((c, i) => {
        totalLots += parseFloat(c.dataset.lots || 0);
        inputs.innerHTML += `<input type="hidden" name="deal_ids[${i}]"   value="${c.value}">`;
        inputs.innerHTML += `<input type="hidden" name="deal_vols[${i}]"  value="${c.dataset.lots}">`;
        inputs.innerHTML += `<input type="hidden" name="deal_symbs[${i}]" value="${c.dataset.symbol}">`;
    });

    document.getElementById('selectedCount').textContent = checks.length;
    document.getElementById('selectedLots').textContent  = totalLots.toFixed(2);
    document.getElementById('processBtn').disabled = (checks.length === 0);
}

// Client search filter
document.getElementById('clientSearch').addEventListener('input', function () {
    const q  = this.value.toLowerCase();
    document.querySelectorAll('#clientList a').forEach(a => {
        a.style.display = a.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
