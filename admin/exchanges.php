<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── POST handlers ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    // Create new admin-initiated exchange
    if ($action === 'create_exchange') {
        $clientId   = (int)($_POST['client_id'] ?? 0);
        $fromCurr   = strtoupper(trim($_POST['from_currency'] ?? ''));
        $toCurr     = strtoupper(trim($_POST['to_currency'] ?? ''));
        $fromAmt    = (float)($_POST['from_amount'] ?? 0);
        $markupPct  = (float)($_POST['markup_pct'] ?? 1.5);
        $notes      = substr(trim($_POST['notes'] ?? ''), 0, 500);

        $allowed = ['USD', 'EUR', 'GBP', 'BTC', 'ETH', 'USDT'];
        if (!$clientId)                         { $msg = 'Please select a client.'; $msgType = 'danger'; }
        elseif (!in_array($fromCurr, $allowed)) { $msg = 'Invalid from-currency.'; $msgType = 'danger'; }
        elseif (!in_array($toCurr, $allowed))   { $msg = 'Invalid to-currency.'; $msgType = 'danger'; }
        elseif ($fromCurr === $toCurr)          { $msg = 'From and to currency must differ.'; $msgType = 'danger'; }
        elseif ($fromAmt <= 0)                  { $msg = 'Amount must be greater than zero.'; $msgType = 'danger'; }
        else {
            // 1:1 ratio with markup for simplicity (no live rates)
            $rate    = 1 / (1 + ($markupPct / 100));
            $toAmt   = round($fromAmt * $rate, 8);
            $commission = round($fromAmt * ($markupPct / 100), 8);

            dbExec(
                "INSERT INTO crm_exchanges
                    (client_id, from_currency, to_currency, from_amount, to_amount, rate, markup_pct, commission, status, performed_by, notes, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'completed', ?, ?, NOW())",
                [$clientId, $fromCurr, $toCurr, $fromAmt, $toAmt, $rate, $markupPct, $commission, $admin->id, $notes]
            );
            $newId = (int)dbVal("SELECT LAST_INSERT_ID()");
            audit($admin->id, $admin->name, 'exchange_created', 'exchange', $newId,
                "Client #$clientId: $fromAmt $fromCurr → $toAmt $toCurr (markup $markupPct%)");
            $msg = 'Exchange created successfully.'; $msgType = 'success';
        }
    }

    // Cancel an exchange
    if ($action === 'cancel_exchange') {
        $xid = (int)($_POST['exchange_id'] ?? 0);
        if ($xid) {
            $affected = dbAffect("UPDATE crm_exchanges SET status='cancelled' WHERE id=? AND status='pending'", [$xid]);
            if ($affected) {
                audit($admin->id, $admin->name, 'exchange_cancelled', 'exchange', $xid, "Cancelled by admin");
                $msg = 'Exchange cancelled.'; $msgType = 'success';
            } else {
                $msg = 'Exchange not found or not cancellable.'; $msgType = 'danger';
            }
        }
    }
}

// ── Filters ────────────────────────────────────────────────────────────────────
$fStatus    = $_GET['status'] ?? 'all';
$fFromCurr  = strtoupper(trim($_GET['from_currency'] ?? ''));
$fToCurr    = strtoupper(trim($_GET['to_currency'] ?? ''));
$fDateFrom  = trim($_GET['date_from'] ?? '');
$fDateTo    = trim($_GET['date_to'] ?? '');
$fSearch    = trim($_GET['q'] ?? '');
$page       = max(1, (int)($_GET['p'] ?? 1));
$perPage    = 30;

$where  = "WHERE 1=1"; $params = [];
if (isDemoMode())                   { $where .= " AND c.is_demo=1"; }
if ($fStatus && $fStatus !== 'all') { $where .= " AND e.status=?";             $params[] = $fStatus; }
if ($fFromCurr)                     { $where .= " AND e.from_currency=?";       $params[] = $fFromCurr; }
if ($fToCurr)                       { $where .= " AND e.to_currency=?";         $params[] = $fToCurr; }
if ($fDateFrom)                     { $where .= " AND DATE(e.created_at)>=?";   $params[] = $fDateFrom; }
if ($fDateTo)                       { $where .= " AND DATE(e.created_at)<=?";   $params[] = $fDateTo; }
if ($fSearch) {
    $s = "%$fSearch%";
    $where .= " AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)";
    $params = array_merge($params, [$s, $s, $s]);
}

$total = (int)dbVal(
    "SELECT COUNT(*) FROM crm_exchanges e
     LEFT JOIN crm_clients c ON c.id = e.client_id
     $where", $params
);
$exchanges = dbRows(
    "SELECT e.*,
            c.first_name, c.last_name, c.email,
            a.name AS admin_name
     FROM crm_exchanges e
     LEFT JOIN crm_clients c ON c.id = e.client_id
     LEFT JOIN crm_admins  a ON a.id = e.performed_by
     $where
     ORDER BY e.created_at DESC
     LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
    $params
);
$pages = max(1, ceil($total / $perPage));

// ── Stats ──────────────────────────────────────────────────────────────────────
$statToday   = (int)dbVal("SELECT COUNT(*) FROM crm_exchanges WHERE DATE(created_at)=CURDATE()");
$statVolume  = (float)dbVal("SELECT IFNULL(SUM(from_amount),0) FROM crm_exchanges WHERE DATE(created_at)=CURDATE()");
$statAvgRate = (float)dbVal("SELECT IFNULL(AVG(rate),0) FROM crm_exchanges WHERE status='completed'");
$statPending = (int)dbVal("SELECT COUNT(*) FROM crm_exchanges WHERE status='pending'");

// ── Admins & clients for select ────────────────────────────────────────────────
$admins = dbRows("SELECT id, name FROM crm_admins ORDER BY name");

// ── Detail modal: single exchange ─────────────────────────────────────────────
$viewExchange = null;
if (!empty($_GET['view'])) {
    $_exvdc = isDemoMode() ? ' AND c.is_demo=1' : '';
    $viewExchange = dbRow("SELECT e.*, c.first_name, c.last_name, c.email, a.name AS admin_name
                           FROM crm_exchanges e
                           LEFT JOIN crm_clients c ON c.id=e.client_id
                           LEFT JOIN crm_admins a ON a.id=e.performed_by
                           WHERE e.id=?$_exvdc", [(int)$_GET['view']]);
}

$pageTitle = 'Currency Exchanges'; $pageSection = 'exchanges';
ob_start(); ?>

<style nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
.ex-stats { grid-template-columns: repeat(4, 1fr); margin-bottom: 16px; }
@media(max-width:900px){ .ex-stats{ grid-template-columns: repeat(2,1fr); } }
@media(max-width:480px){ .ex-stats{ grid-template-columns: 1fr; } }
.pair-pill { display:inline-flex;align-items:center;gap:4px;background:rgba(108,140,255,.12);border:1px solid rgba(108,140,255,.25);border-radius:20px;padding:2px 10px;font-size:12px;font-weight:700;letter-spacing:.3px }
.pair-pill .arr { color:var(--fg2);font-size:10px;margin:0 2px }
.ex-filter-bar form { display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end }
.ex-filter-bar .form-control { flex:0 0 auto }
.calc-preview { background:rgba(255,255,255,.04);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;margin:8px 0;font-size:13px }
.calc-preview .calc-row { display:flex;justify-content:space-between;align-items:center;margin-bottom:4px }
.calc-preview .calc-row:last-child { margin-bottom:0 }
.calc-preview .calc-lbl { color:var(--fg2) }
.calc-preview .calc-val { font-weight:700 }
</style>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-right-left"></i> Currency Exchanges</h1>
    <div class="breadcrumb">Manage client currency exchange operations</div>
  </div>
  <button class="btn btn-primary" onclick="openModal('modal-new-exchange')">
    <i class="fa-solid fa-plus"></i> New Exchange
  </button>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- Stats row -->
<div class="stats-grid ex-stats">
  <div class="stat-card">
    <div class="val"><?= number_format($statToday) ?></div>
    <div class="lbl"><i class="fa-solid fa-calendar-day"></i> Exchanges Today</div>
  </div>
  <div class="stat-card green">
    <div class="val"><?= money($statVolume) ?></div>
    <div class="lbl"><i class="fa-solid fa-chart-bar"></i> Volume Today</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= number_format($statAvgRate, 4) ?></div>
    <div class="lbl"><i class="fa-solid fa-percent"></i> Avg Rate (all time)</div>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= $statPending ?></div>
    <div class="lbl"><i class="fa-solid fa-hourglass-half"></i> Pending</div>
  </div>
</div>

<!-- Filters -->
<div class="ex-filter-bar card" style="padding:14px 18px;margin-bottom:14px">
  <form method="GET">
    <select name="status" class="form-control" style="width:130px">
      <option value="all"      <?= $fStatus==='all'       ?'selected':'' ?>>All Status</option>
      <option value="completed"<?= $fStatus==='completed' ?'selected':'' ?>>Completed</option>
      <option value="pending"  <?= $fStatus==='pending'   ?'selected':'' ?>>Pending</option>
      <option value="failed"   <?= $fStatus==='failed'    ?'selected':'' ?>>Failed</option>
      <option value="cancelled"<?= $fStatus==='cancelled' ?'selected':'' ?>>Cancelled</option>
    </select>
    <input type="text" name="from_currency" value="<?= e($fFromCurr) ?>" placeholder="From (USD)" class="form-control" style="width:100px">
    <input type="text" name="to_currency"   value="<?= e($fToCurr) ?>"   placeholder="To (EUR)"   class="form-control" style="width:100px">
    <input type="date"  name="date_from" value="<?= e($fDateFrom) ?>" class="form-control" style="width:140px">
    <input type="date"  name="date_to"   value="<?= e($fDateTo) ?>"   class="form-control" style="width:140px">
    <input type="text"  name="q"         value="<?= e($fSearch) ?>"   placeholder="Search client…" class="form-control" style="flex:1;min-width:160px">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="exchanges" class="btn btn-outline"><i class="fa-solid fa-xmark"></i> Reset</a>
  </form>
</div>

<!-- Table -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i> <?= number_format($total) ?> Exchange<?= $total !== 1 ? 's' : '' ?></h2>
  </div>
  <?php if (!$exchanges): ?>
  <div class="empty"><i class="fa-solid fa-right-left"></i><p>No exchanges found matching your filters.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>#</th>
          <th>Client</th>
          <th>From</th>
          <th>To</th>
          <th>Rate</th>
          <th>Markup %</th>
          <th>Commission</th>
          <th>Status</th>
          <th>Performed By</th>
          <th>Date</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($exchanges as $ex): ?>
      <tr>
        <td class="tbl-mono text-muted"><?= $ex->id ?></td>
        <td class="tbl-client">
          <a href="client_view.php?id=<?= $ex->client_id ?>" class="fw-600 text-acc">
            <?= e(trim(($ex->first_name ?? '') . ' ' . ($ex->last_name ?? ''))) ?: '—' ?>
          </a>
          <div class="tbl-sub"><?= e($ex->email ?? '') ?></div>
        </td>
        <td>
          <div class="fw-600"><?= money($ex->from_amount) ?></div>
          <div class="tbl-sub"><?= e($ex->from_currency) ?></div>
        </td>
        <td>
          <div class="fw-600"><?= number_format($ex->to_amount, 8) ?></div>
          <div class="tbl-sub"><?= e($ex->to_currency) ?></div>
        </td>
        <td class="tbl-mono"><?= number_format($ex->rate, 6) ?></td>
        <td><?= number_format($ex->markup_pct, 2) ?>%</td>
        <td><?= number_format($ex->commission, 6) ?></td>
        <td><?= badge($ex->status) ?></td>
        <td class="text-sm text-muted">
          <?php if ($ex->performed_by): ?>
            <i class="fa-solid fa-user-shield" style="color:var(--acc)"></i> <?= e($ex->admin_name ?? 'Admin') ?>
          <?php else: ?>
            <i class="fa-solid fa-user"></i> Client
          <?php endif; ?>
        </td>
        <td class="text-sm text-muted" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($ex->created_at)) ?></td>
        <td style="white-space:nowrap">
          <a href="?<?= http_build_query(array_merge($_GET, ['view' => $ex->id])) ?>#detail-modal"
             class="btn btn-sm btn-outline"><i class="fa-solid fa-eye"></i> View</a>
          <?php if ($ex->status === 'pending'): ?>
          <form method="post" style="display:inline" onsubmit="return confirm('Cancel this exchange?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cancel_exchange">
            <input type="hidden" name="exchange_id" value="<?= $ex->id ?>">
            <button class="btn btn-sm btn-danger"><i class="fa-solid fa-xmark"></i></button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pg">
    <span class="pg-info">Page <?= $page ?> of <?= $pages ?></span>
    <div class="pg-btns">
      <?php for ($p = max(1, $page - 3); $p <= min($pages, $page + 3); $p++): ?>
      <a href="?<?= http_build_query(array_merge($_GET, ['p' => $p])) ?>"
         class="pg-btn <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- ── New Exchange Modal ────────────────────────────────────────────────────── -->
<div id="modal-new-exchange" class="modal-overlay">
  <div class="modal" style="max-width:520px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-plus"></i> New Admin Exchange</h3>
      <button class="modal-close" onclick="closeModal('modal-new-exchange')">&#x2715;</button>
    </div>
    <form method="POST" id="form-new-exchange">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_exchange">

      <div class="form-group">
        <label class="form-label">Client ID <span style="color:var(--red)">*</span></label>
        <input type="number" name="client_id" id="ex-client-id" class="form-control"
               placeholder="Enter client ID" required min="1" oninput="exLookupClient(this.value)">
        <div id="ex-client-preview" style="font-size:12px;color:var(--fg2);margin-top:4px"></div>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label class="form-label">From Currency <span style="color:var(--red)">*</span></label>
          <select name="from_currency" id="ex-from-curr" class="form-control" required onchange="exCalc()">
            <option value="USD">USD — US Dollar</option>
            <option value="EUR">EUR — Euro</option>
            <option value="GBP">GBP — British Pound</option>
            <option value="BTC">BTC — Bitcoin</option>
            <option value="ETH">ETH — Ethereum</option>
            <option value="USDT">USDT — Tether</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">To Currency <span style="color:var(--red)">*</span></label>
          <select name="to_currency" id="ex-to-curr" class="form-control" required onchange="exCalc()">
            <option value="EUR">EUR — Euro</option>
            <option value="USD">USD — US Dollar</option>
            <option value="GBP">GBP — British Pound</option>
            <option value="BTC">BTC — Bitcoin</option>
            <option value="ETH">ETH — Ethereum</option>
            <option value="USDT">USDT — Tether</option>
          </select>
        </div>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label class="form-label">From Amount <span style="color:var(--red)">*</span></label>
          <input type="number" name="from_amount" id="ex-from-amt" class="form-control"
                 placeholder="0.00" min="0.000001" step="any" required oninput="exCalc()">
        </div>
        <div class="form-group">
          <label class="form-label">Markup % <span style="color:var(--red)">*</span></label>
          <input type="number" name="markup_pct" id="ex-markup" class="form-control"
                 value="1.5" min="0" max="100" step="0.01" required oninput="exCalc()">
        </div>
      </div>

      <!-- Calculated preview -->
      <div class="calc-preview" id="ex-calc-preview" style="display:none">
        <div class="calc-row">
          <span class="calc-lbl"><i class="fa-solid fa-right-left"></i> Exchange Rate</span>
          <span class="calc-val" id="ex-preview-rate">—</span>
        </div>
        <div class="calc-row">
          <span class="calc-lbl"><i class="fa-solid fa-arrow-right"></i> Client Receives</span>
          <span class="calc-val" id="ex-preview-toamt" style="color:var(--acc)">—</span>
        </div>
        <div class="calc-row">
          <span class="calc-lbl"><i class="fa-solid fa-percent"></i> Commission</span>
          <span class="calc-val" id="ex-preview-commission" style="color:var(--orange)">—</span>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Notes</label>
        <textarea name="notes" class="form-control" rows="2"
                  placeholder="Optional admin notes…" maxlength="500"></textarea>
      </div>

      <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-new-exchange')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Create Exchange</button>
      </div>
    </form>
  </div>
</div>

<!-- ── Detail View Modal ─────────────────────────────────────────────────────── -->
<?php if ($viewExchange): ?>
<div id="detail-modal" class="modal-overlay" style="display:flex" onclick="if(event.target===this)window.location='exchanges'">
  <div class="modal" style="max-width:540px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-right-left"></i> Exchange #<?= $viewExchange->id ?></h3>
      <a href="exchanges" class="modal-close">&#x2715;</a>
    </div>
    <div style="padding:6px 0">
      <!-- Pair pill -->
      <div style="text-align:center;margin-bottom:16px">
        <span class="pair-pill" style="font-size:15px;padding:6px 18px">
          <?= e($viewExchange->from_currency) ?> <span class="arr">&#x2192;</span> <?= e($viewExchange->to_currency) ?>
        </span>
      </div>
      <table style="width:100%;border-collapse:collapse;font-size:14px">
        <?php
        $rows = [
            ['Client',      '<a href="client_view.php?id='.e($viewExchange->client_id).'" style="color:var(--acc)">'.e(trim(($viewExchange->first_name??'').' '.($viewExchange->last_name??''))).'</a><br><small style="color:var(--fg2)">'.e($viewExchange->email??'').'</small>'],
            ['From Amount',  '<strong>'.money($viewExchange->from_amount).'</strong> '.e($viewExchange->from_currency)],
            ['To Amount',    '<strong>'.number_format($viewExchange->to_amount, 8).'</strong> '.e($viewExchange->to_currency)],
            ['Rate',         number_format($viewExchange->rate, 8)],
            ['Markup %',     number_format($viewExchange->markup_pct, 4).'%'],
            ['Commission',   number_format($viewExchange->commission, 8).' '.e($viewExchange->from_currency)],
            ['Status',       badge($viewExchange->status)],
            ['Performed By', $viewExchange->performed_by ? '<i class="fa-solid fa-user-shield" style="color:var(--acc)"></i> '.e($viewExchange->admin_name??'Admin') : '<i class="fa-solid fa-user"></i> Client'],
            ['Notes',        $viewExchange->notes ? e($viewExchange->notes) : '<span class="text-muted">—</span>'],
            ['Created',      date('d M Y H:i:s', strtotime($viewExchange->created_at))],
        ];
        foreach ($rows as [$lbl, $val]):
        ?>
        <tr style="border-bottom:1px solid var(--bor)">
          <td style="padding:9px 12px;color:var(--fg2);font-size:12px;width:38%;white-space:nowrap"><?= $lbl ?></td>
          <td style="padding:9px 12px;font-weight:500"><?= $val ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    </div>
    <div style="padding:14px 0 0;display:flex;justify-content:space-between;align-items:center">
      <?php if ($viewExchange->status === 'pending'): ?>
      <form method="post" onsubmit="return confirm('Cancel this exchange?')">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="cancel_exchange">
        <input type="hidden" name="exchange_id" value="<?= $viewExchange->id ?>">
        <button class="btn btn-danger btn-sm"><i class="fa-solid fa-ban"></i> Cancel Exchange</button>
      </form>
      <?php else: ?><span></span><?php endif; ?>
      <a href="exchanges" class="btn btn-outline btn-sm">Close</a>
    </div>
  </div>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
document.addEventListener('DOMContentLoaded', function() {
  var el = document.getElementById('detail-modal');
  if (el) el.style.display = 'flex';
});
</script>
<?php endif; ?>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
// Modal helpers
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

// Auto-calc preview
function exCalc() {
  var fromAmt  = parseFloat(document.getElementById('ex-from-amt').value) || 0;
  var markup   = parseFloat(document.getElementById('ex-markup').value) || 0;
  var fromCurr = document.getElementById('ex-from-curr').value;
  var toCurr   = document.getElementById('ex-to-curr').value;
  var preview  = document.getElementById('ex-calc-preview');

  if (fromAmt <= 0 || fromCurr === toCurr) { preview.style.display = 'none'; return; }

  var rate       = 1 / (1 + markup / 100);
  var toAmt      = fromAmt * rate;
  var commission = fromAmt * (markup / 100);

  document.getElementById('ex-preview-rate').textContent       = rate.toFixed(6);
  document.getElementById('ex-preview-toamt').textContent      = toAmt.toFixed(8) + ' ' + toCurr;
  document.getElementById('ex-preview-commission').textContent = commission.toFixed(8) + ' ' + fromCurr;
  preview.style.display = 'block';
}

// Client lookup
var _exLookupTimer;
function exLookupClient(val) {
  clearTimeout(_exLookupTimer);
  var box = document.getElementById('ex-client-preview');
  if (!val || parseInt(val) <= 0) { box.textContent = ''; return; }
  box.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Looking up…';
  _exLookupTimer = setTimeout(function() {
    fetch('ajax_sync_api?type=client_lookup&id=' + encodeURIComponent(val), {
      headers: {'X-Requested-With': 'XMLHttpRequest'}
    }).then(function(r) { return r.json(); })
      .then(function(d) {
        if (d && d.name) {
          box.innerHTML = '<i class="fa-solid fa-user-check" style="color:var(--green)"></i> <strong>' + d.name + '</strong>' + (d.email ? ' &middot; ' + d.email : '');
        } else {
          box.innerHTML = '<span style="color:var(--muted)">Client not found — please verify the ID</span>';
        }
      }).catch(function() { box.textContent = ''; });
  }, 400);
}

// Re-run calc on load if values are pre-filled
document.addEventListener('DOMContentLoaded', exCalc);
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
