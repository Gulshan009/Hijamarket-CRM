<?php
/**
 * Admin — IB Commission Regeneration (Back-Date)
 *
 * Allows admin to regenerate IB trade commissions for ALL clients under IBs
 * from a chosen back date. This is useful when:
 *   - Commission rates were changed retroactively
 *   - New IB partnerships were established backdated
 *   - Commissions need to be recalculated after corrections
 *
 * Flow:
 *   1. Admin selects date range and mode (delete+recalc or add missing only)
 *   2. AJAX endpoint fetches all IB-linked clients with MT5 accounts
 *   3. For each client, fetches closed deals from MT5 API
 *   4. Runs calcIbTradeCommission() per deal (auto-dedup by deal_id)
 *   5. Shows live progress and summary
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// ── AJAX: Get list of clients to process ──────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'clients') {
    header('Content-Type: application/json');
    $_rcdemo = isDemoMode() ? ' AND c.is_demo=1' : '';
    $rows = dbRows(
        "SELECT c.id, c.first_name, c.last_name, c.mt5_login, c.mt5_group, c.ib_id, i.name AS ib_name
         FROM crm_clients c
         JOIN crm_ibs i ON i.id = c.ib_id AND i.status = 'active'
         WHERE c.mt5_login > 0 AND c.ib_id > 0$_rcdemo
         ORDER BY c.id"
    );
    // Also include secondary accounts
    $extra = [];
    foreach ($rows as $r) {
        $accounts = getClientAccounts((int)$r->id);
        foreach ($accounts as $a) {
            if ((int)$a->mt5_login !== (int)$r->mt5_login) {
                $clone = clone $r;
                $clone->mt5_login = (int)$a->mt5_login;
                $clone->mt5_group = $a->mt5_group ?: $r->mt5_group;
                $clone->_secondary = true;
                $extra[] = $clone;
            }
        }
    }
    $rows = array_merge($rows, $extra);

    // Warn if no lot rates are configured (commissions will all be $0)
    $hasGlobalRates  = (int)dbVal("SELECT COUNT(*) FROM crm_lot_commission_rates WHERE lot_rate > 0");
    $hasIbRates      = (int)dbVal("SELECT COUNT(*) FROM crm_ib_group_rates WHERE lot_rate > 0");
    $hasGlobalIbRate = (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE global_lot_rate > 0");
    $ratesConfigured = ($hasGlobalRates + $hasIbRates + $hasGlobalIbRate) > 0;

    echo json_encode(['ok' => true, 'clients' => $rows, 'rates_configured' => $ratesConfigured]);
    exit;
}

// ── AJAX: Process one client's trades for a date range ────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'process' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    ini_set('display_errors', '0');
    set_time_limit(0); // each client fetch can take several seconds; no overall limit

    $clientId = (int)($_POST['client_id'] ?? 0);
    $mt5Login = (int)($_POST['mt5_login'] ?? 0);
    $dateFrom = $_POST['date_from'] ?? '';
    $dateTo   = $_POST['date_to'] ?? '';
    $mode     = $_POST['mode'] ?? 'add_missing'; // 'add_missing' or 'delete_recalc'

    if (!$clientId || !$mt5Login || !$dateFrom || !$dateTo) {
        echo json_encode(['ok' => false, 'msg' => 'Missing parameters']);
        exit;
    }

    // Validate date format
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        echo json_encode(['ok' => false, 'msg' => 'Invalid date format']);
        exit;
    }

    try {
        // If delete+recalc mode: remove existing trade commissions for this client in this period
        $deleted = 0;
        if ($mode === 'delete_recalc') {
            $deleted = dbAffect(
                "DELETE FROM crm_ib_commissions
                 WHERE client_id = ? AND commission_type = 'trade'
                   AND DATE(created_at) BETWEEN ? AND ?",
                [$clientId, $dateFrom, $dateTo]
            );
            // Recalculate IB total_commission (subtract the deleted amounts)
            // We need to refresh from the remaining records
            // Get distinct IB IDs that had commissions for this client
            if ($deleted > 0) {
                $affectedIbs = dbRows(
                    "SELECT DISTINCT ib_id FROM crm_ib_commissions WHERE client_id = ?",
                    [$clientId]
                );
                // Also get IB IDs from the parent chain
                $client = dbRow("SELECT ib_id FROM crm_clients WHERE id=?", [$clientId]);
                if ($client && $client->ib_id) {
                    // Recalculate totals for affected IBs
                    $ibId = (int)$client->ib_id;
                    $visited = [];
                    while ($ibId && count($visited) < IB_MAX_LEVELS) {
                        if (in_array($ibId, $visited)) break;
                        $visited[] = $ibId;
                        $newTotal = (float)dbVal(
                            "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",
                            [$ibId]
                        );
                        $withdrawn = (float)dbVal(
                            "SELECT COALESCE(withdrawn_commission,0) FROM crm_ibs WHERE id=?",
                            [$ibId]
                        );
                        dbAffect("UPDATE crm_ibs SET total_commission=? WHERE id=?", [$newTotal, $ibId]);
                        $parentIb = dbRow("SELECT parent_ib_id FROM crm_ibs WHERE id=?", [$ibId]);
                        $ibId = $parentIb ? (int)$parentIb->parent_ib_id : 0;
                    }
                }
            }
        }

        // Fetch deals from MT5 API (long timeout — history ranges can be large)
        $dealRes = apiGetLong("/api/deal/{$mt5Login}/range?from={$dateFrom}&to={$dateTo}");

        // Surface any API-level error immediately
        if (!empty($dealRes['error'])) {
            echo json_encode(['ok' => false, 'msg' => 'MT5 API error: ' . $dealRes['error']]);
            exit;
        }
        if (isset($dealRes['success']) && $dealRes['success'] === false) {
            $apiMsg = $dealRes['message'] ?? $dealRes['title'] ?? 'API request failed';
            echo json_encode(['ok' => false, 'msg' => 'MT5 API: ' . $apiMsg]);
            exit;
        }

        $deals = $dealRes['deals'] ?? [];

        // Filter to closing trades only — handle both integer (0=BUY,1=SELL / 0=IN,1=OUT) and string enum values
        $closingDeals = array_filter($deals, function ($d) {
            $volume = (float)($d['volume'] ?? 0);
            if ($volume <= 0) return false;

            $entry  = $d['entry']  ?? null;  // int 0=IN,1=OUT,2=INOUT or string 'IN','OUT','INOUT'
            $action = $d['action'] ?? null;  // int 0=BUY,1=SELL,2=BALANCE… or string 'DEAL_BUY','DEAL_SELL'…

            // Must be a closing trade (OUT or INOUT)
            $isClosing = ($entry === 1 || $entry === 2              // integer
                       || $entry === '1' || $entry === '2'
                       || $entry === 'OUT' || $entry === 'INOUT'); // string

            // Must be a buy or sell trade (not balance/credit/etc.)
            $isTrade = ($action === 0 || $action === 1              // integer
                     || $action === '0' || $action === '1'
                     || $action === 'DEAL_BUY' || $action === 'DEAL_SELL'
                     || (is_string($action) && str_starts_with($action, 'DEAL_')
                         && !str_contains(strtoupper($action), 'BALANCE')
                         && !str_contains(strtoupper($action), 'CREDIT')));

            return $isClosing && $isTrade;
        });

        $processed = 0;
        $skipped   = 0;
        $commTotal = 0.0;

        foreach ($closingDeals as $d) {
            $dealId = (int)($d['dealId'] ?? $d['deal'] ?? $d['Deal'] ?? $d['ticket'] ?? $d['Ticket'] ?? 0);
            $lots   = (float)($d['volume'] ?? $d['Volume'] ?? 0);
            $symbol = (string)($d['symbol'] ?? $d['Symbol'] ?? '');

            if ($dealId <= 0 || $lots <= 0) continue;

            // In add_missing mode, check if already exists
            if ($mode === 'add_missing') {
                $exists = dbVal(
                    "SELECT COUNT(*) FROM crm_ib_commissions WHERE client_id=? AND deal_id=? AND commission_type='trade'",
                    [$clientId, $dealId]
                );
                if ($exists) { $skipped++; continue; }
            }

            // Capture commission amount before and after to track what was generated
            $beforeTotal = (float)dbVal(
                "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE client_id=? AND deal_id=? AND commission_type='trade'",
                [$clientId, $dealId]
            );

            calcIbTradeCommission($clientId, $lots, $dealId, $symbol);

            $afterTotal = (float)dbVal(
                "SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE client_id=? AND deal_id=? AND commission_type='trade'",
                [$clientId, $dealId]
            );

            $added = $afterTotal - $beforeTotal;
            if ($added > 0) {
                $commTotal += $added;
                $processed++;
            } else {
                $skipped++;
            }
        }

        echo json_encode([
            'ok'        => true,
            'deals'     => count($closingDeals),
            'processed' => $processed,
            'skipped'   => $skipped,
            'deleted'   => $deleted,
            'commission'=> round($commTotal, 2),
        ]);
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()]);
    }
    exit;
}

// ── AJAX: Get summary of existing commissions in a date range ─────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'summary') {
    header('Content-Type: application/json');
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo   = $_GET['date_to'] ?? '';

    $totalComm = dbRow(
        "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount),0) AS total, COUNT(DISTINCT client_id) AS clients, COUNT(DISTINCT ib_id) AS ibs
         FROM crm_ib_commissions WHERE commission_type='trade' AND DATE(created_at) BETWEEN ? AND ?",
        [$dateFrom, $dateTo]
    );
    echo json_encode([
        'ok'      => true,
        'records' => (int)$totalComm->cnt,
        'total'   => round((float)$totalComm->total, 2),
        'clients' => (int)$totalComm->clients,
        'ibs'     => (int)$totalComm->ibs,
    ]);
    exit;
}

// ── AJAX: Audit log entry (called via sendBeacon at end of regeneration) ──────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'audit' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $from      = $_POST['date_from'] ?? '';
    $to        = $_POST['date_to'] ?? '';
    $mode      = $_POST['mode'] ?? '';
    $clients   = (int)($_POST['clients'] ?? 0);
    $processed = (int)($_POST['processed'] ?? 0);
    $commission= $_POST['commission'] ?? '0';
    audit($admin->id, $admin->name, 'ib_commission_regen', 'system', 0,
        "Regenerated IB trade commissions {$from} → {$to} (mode: {$mode}). {$clients} clients, {$processed} new commissions, \${$commission} total.");
    http_response_code(204);
    exit;
}

$pageTitle = 'Regenerate IB Commissions'; $pageSection = 'ib_commission_regen';
ob_start(); ?>

<style>
.regen-card{max-width:900px}
.regen-form{padding:20px}
.regen-row{display:flex;align-items:center;gap:12px;margin-bottom:16px;flex-wrap:wrap}
.regen-row label{font-weight:600;min-width:120px;font-size:14px}
.regen-row .form-control{max-width:200px}
.regen-modes{display:flex;gap:12px;flex-wrap:wrap}
.regen-mode{display:flex;align-items:flex-start;gap:10px;cursor:pointer;padding:14px 16px;border:1px solid var(--bor);border-radius:8px;flex:1;min-width:240px;transition:all .2s}
.regen-mode:hover{border-color:var(--acc)}
.regen-mode.active{border-color:var(--acc);background:rgba(108,140,255,0.06)}
.regen-mode input[type=radio]{margin-top:3px}
.regen-mode-title{font-weight:700;font-size:14px;margin-bottom:4px}
.regen-mode-desc{font-size:12px;color:var(--muted);line-height:1.4}
.regen-existing{background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:14px 18px;margin:0 0 18px}
.regen-existing-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-top:10px}
.regen-existing-stat{text-align:center}
.regen-existing-stat .val{font-size:22px;font-weight:800}
.regen-existing-stat .lbl{font-size:11px;color:var(--muted);margin-top:2px}
.regen-progress{display:none;padding:20px}
.regen-progress-bar{background:var(--glass);border-radius:8px;height:28px;overflow:hidden;margin:12px 0}
.regen-progress-fill{background:linear-gradient(90deg,var(--acc),#22c55e);height:100%;border-radius:8px;transition:width .3s;width:0%}
.regen-log{max-height:300px;overflow-y:auto;background:var(--bg);border:1px solid var(--bor);border-radius:8px;padding:12px;font-size:12px;font-family:monospace;line-height:1.6}
.regen-log .log-ok{color:#22c55e}
.regen-log .log-skip{color:var(--muted)}
.regen-log .log-err{color:#ef4444}
.regen-log .log-info{color:var(--acc)}
.regen-summary{display:none;margin-top:18px}
.regen-summary-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px}
.regen-warn{background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.25);border-radius:8px;padding:12px 16px;margin-bottom:16px;font-size:13px}
.regen-warn i{color:#f59e0b}

@media(max-width:768px){
  .regen-card{max-width:100%}
  .regen-form{padding:14px}
  .regen-row{flex-direction:column;align-items:stretch}
  .regen-row label{min-width:auto}
  .regen-row .form-control{max-width:100%}
  .regen-modes{flex-direction:column}
  .regen-existing-grid{grid-template-columns:repeat(2,1fr)}
  .regen-summary-grid{grid-template-columns:repeat(2,1fr)}
}
@media(max-width:480px){
  .regen-existing-grid{grid-template-columns:1fr 1fr}
  .regen-summary-grid{grid-template-columns:1fr 1fr}
}
</style>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-arrows-rotate"></i> Regenerate IB Commissions</h1>
    <div class="breadcrumb">Recalculate trade-based IB commissions for all clients from a back date</div>
  </div>
  <div class="flex-row">
    <a href="ib_trade_commissions.php" class="btn btn-outline"><i class="fa-solid fa-chart-line"></i> Single Client</a>
    <a href="ib_group_commissions.php" class="btn btn-outline"><i class="fa-solid fa-percent"></i> Group Rates</a>
  </div>
</div>

<!-- Info Banner -->
<div style="background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px 18px;margin-bottom:18px">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> How Regeneration Works:</strong>
  <div style="font-size:13px;color:var(--fg2);margin-top:6px;line-height:1.5">
    This tool fetches <strong>all closed trades</strong> from the MT5 Manager API for every client under an active IB
    in the selected date range, then runs the commission calculation using <strong>current rate settings</strong>.
    Use <strong>Add Missing Only</strong> to process new deals without touching existing records, or
    <strong>Delete &amp; Recalculate</strong> to wipe old trade commissions and regenerate from scratch.
  </div>
</div>

<div class="card regen-card">
  <!-- Setup Form -->
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i> Configuration</h2></div>
  <div class="regen-form" id="regenForm">
    <div class="regen-row">
      <label><i class="fa-solid fa-calendar"></i> Date From</label>
      <input type="date" id="dateFrom" class="form-control" value="<?= date('Y-m-01', strtotime('-1 month')) ?>">
    </div>
    <div class="regen-row">
      <label><i class="fa-solid fa-calendar-check"></i> Date To</label>
      <input type="date" id="dateTo" class="form-control" value="<?= date('Y-m-d') ?>">
    </div>

    <div class="regen-row" style="align-items:flex-start">
      <label style="padding-top:14px"><i class="fa-solid fa-gear"></i> Mode</label>
      <div class="regen-modes">
        <label class="regen-mode active" id="modeAddMissing" onclick="selectMode('add_missing')">
          <input type="radio" name="mode" value="add_missing" checked>
          <div>
            <div class="regen-mode-title"><i class="fa-solid fa-plus-circle" style="color:#22c55e"></i> Add Missing Only</div>
            <div class="regen-mode-desc">Only process deals not yet recorded. Existing commission records are untouched. Safe for regular use.</div>
          </div>
        </label>
        <label class="regen-mode" id="modeDeleteRecalc" onclick="selectMode('delete_recalc')">
          <input type="radio" name="mode" value="delete_recalc">
          <div>
            <div class="regen-mode-title"><i class="fa-solid fa-trash-arrow-up" style="color:#f59e0b"></i> Delete &amp; Recalculate</div>
            <div class="regen-mode-desc">Deletes all trade commissions in the date range first, then recalculates everything. Use after changing rates.</div>
          </div>
        </label>
      </div>
    </div>

    <!-- Existing summary (loaded via AJAX) -->
    <div class="regen-existing" id="existingSummary" style="display:none">
      <strong><i class="fa-solid fa-database" style="color:var(--acc)"></i> Existing Trade Commissions in Range:</strong>
      <div class="regen-existing-grid">
        <div class="regen-existing-stat"><div class="val" id="exRecords">—</div><div class="lbl">Records</div></div>
        <div class="regen-existing-stat"><div class="val" id="exTotal">—</div><div class="lbl">Total Amount</div></div>
        <div class="regen-existing-stat"><div class="val" id="exClients">—</div><div class="lbl">Clients</div></div>
        <div class="regen-existing-stat"><div class="val" id="exIbs">—</div><div class="lbl">IBs</div></div>
      </div>
    </div>

    <div class="regen-warn" id="deleteWarning" style="display:none">
      <i class="fa-solid fa-triangle-exclamation"></i>
      <strong>Warning:</strong> Delete &amp; Recalculate mode will permanently remove all trade commission records
      in the selected date range before regenerating. This cannot be undone. Deposit commissions are <strong>not</strong> affected.
    </div>

    <div style="display:flex;gap:12px;flex-wrap:wrap">
      <button class="btn btn-primary" onclick="previewRegen()" id="previewBtn">
        <i class="fa-solid fa-magnifying-glass"></i> Preview &amp; Load Clients
      </button>
      <button class="btn btn-success" onclick="startRegen()" id="startBtn" style="display:none" disabled>
        <i class="fa-solid fa-play"></i> Start Regeneration
      </button>
    </div>
  </div>

  <!-- Progress Panel -->
  <div class="regen-progress" id="progressPanel">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
      <div>
        <span style="font-weight:700;font-size:16px" id="progressLabel">Processing…</span>
        <span style="font-size:13px;color:var(--muted);margin-left:8px" id="progressDetail"></span>
      </div>
      <button class="btn btn-outline btn-xs" onclick="cancelRegen()" id="cancelBtn">
        <i class="fa-solid fa-xmark"></i> Cancel
      </button>
    </div>
    <div class="regen-progress-bar">
      <div class="regen-progress-fill" id="progressFill"></div>
    </div>
    <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--muted);margin-bottom:12px">
      <span id="progressPct">0%</span>
      <span id="progressEta"></span>
    </div>
    <div class="regen-log" id="logContainer"></div>
  </div>

  <!-- Summary -->
  <div class="regen-summary" id="summaryPanel">
    <div class="card-header"><h2><i class="fa-solid fa-check-circle" style="color:#22c55e"></i> Regeneration Complete</h2></div>
    <div style="padding:18px">
      <div class="regen-summary-grid">
        <div class="stat-card"><div class="val" id="sumClients">0</div><div class="lbl">Clients Processed</div></div>
        <div class="stat-card green"><div class="val" id="sumDeals">0</div><div class="lbl">Deals Found</div></div>
        <div class="stat-card"><div class="val" id="sumProcessed">0</div><div class="lbl">New Commissions</div></div>
        <div class="stat-card"><div class="val" id="sumSkipped">0</div><div class="lbl">Skipped (Existing)</div></div>
        <div class="stat-card orange"><div class="val" id="sumComm">$0.00</div><div class="lbl">Total Commission</div></div>
        <div class="stat-card" id="sumDeletedCard" style="display:none"><div class="val" id="sumDeleted">0</div><div class="lbl">Records Deleted</div></div>
      </div>
      <div style="margin-top:18px;display:flex;gap:12px;flex-wrap:wrap">
        <button class="btn btn-primary" onclick="resetForm()"><i class="fa-solid fa-arrows-rotate"></i> Run Again</button>
        <a href="ib_trade_commissions.php" class="btn btn-outline"><i class="fa-solid fa-chart-line"></i> View Per Client</a>
        <a href="ibs.php" class="btn btn-outline"><i class="fa-solid fa-handshake"></i> IB Partners</a>
      </div>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
let clientsList = [];
let cancelled   = false;
let currentMode = 'add_missing';

function selectMode(mode) {
    currentMode = mode;
    document.getElementById('modeAddMissing').classList.toggle('active', mode === 'add_missing');
    document.getElementById('modeDeleteRecalc').classList.toggle('active', mode === 'delete_recalc');
    document.getElementById('deleteWarning').style.display = mode === 'delete_recalc' ? '' : 'none';
    document.querySelector('input[name=mode][value="' + mode + '"]').checked = true;
}

async function previewRegen() {
    const btn = document.getElementById('previewBtn');
    const from = document.getElementById('dateFrom').value;
    const to   = document.getElementById('dateTo').value;
    if (!from || !to) { alert('Please select both dates.'); return; }
    if (from > to) { alert('Date From must be before Date To.'); return; }

    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Loading…';

    try {
        // Load clients and existing summary in parallel
        const [clientsRes, summaryRes] = await Promise.all([
            fetch('ib_commission_regen.php?ajax=clients', { credentials: 'same-origin' }).then(r => r.json()),
            fetch(`ib_commission_regen.php?ajax=summary&date_from=${from}&date_to=${to}`, { credentials: 'same-origin' }).then(r => r.json())
        ]);

        if (!clientsRes.ok) { alert('Failed to load clients: ' + (clientsRes.msg || 'Unknown error')); return; }

        clientsList = clientsRes.clients || [];

        // Warn if no rates are configured
        if (!clientsRes.rates_configured) {
            logMsg('⚠ WARNING: No lot commission rates are configured. Commissions will be $0 for all deals. Go to Group Rates to set $ per lot rates first.', 'err');
        }

        // Warn if no clients found
        if (!clientsList.length) {
            logMsg('⚠ No eligible clients found. Clients must have an MT5 login and be assigned to an active IB.', 'err');
            btn.disabled = false;
            btn.innerHTML = '<i class="fa-solid fa-magnifying-glass"></i> Preview & Load Clients';
            return;
        }

        // Show existing summary
        if (summaryRes.ok) {
            document.getElementById('exRecords').textContent  = summaryRes.records.toLocaleString();
            document.getElementById('exTotal').textContent     = '$' + summaryRes.total.toLocaleString(undefined, {minimumFractionDigits:2});
            document.getElementById('exClients').textContent   = summaryRes.clients;
            document.getElementById('exIbs').textContent       = summaryRes.ibs;
            document.getElementById('existingSummary').style.display = '';
        }

        // Enable start button
        const startBtn = document.getElementById('startBtn');
        startBtn.style.display = '';
        startBtn.disabled = false;
        startBtn.innerHTML = `<i class="fa-solid fa-play"></i> Start — ${clientsList.length} Clients`;

        logMsg(`Loaded ${clientsList.length} client account(s) under active IBs.`, 'info');
        logMsg(`Existing trade commissions in range: ${summaryRes.records} records, $${summaryRes.total.toFixed(2)}.`, 'info');

    } catch (e) {
        alert('Error: ' + e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-magnifying-glass"></i> Preview & Load Clients';
    }
}

async function startRegen() {
    const from = document.getElementById('dateFrom').value;
    const to   = document.getElementById('dateTo').value;
    const mode = currentMode;

    if (!clientsList.length) { alert('No clients loaded. Click Preview first.'); return; }

    if (mode === 'delete_recalc') {
        if (!confirm('⚠️ DELETE & RECALCULATE\n\nThis will permanently delete all trade commission records between ' + from + ' and ' + to + ', then regenerate them.\n\nAre you sure?')) return;
    }

    // Switch UI
    document.getElementById('regenForm').style.display      = 'none';
    document.getElementById('progressPanel').style.display   = '';
    document.getElementById('summaryPanel').style.display    = 'none';
    document.getElementById('logContainer').innerHTML        = '';
    cancelled = false;

    let totalDeals = 0, totalProcessed = 0, totalSkipped = 0, totalComm = 0, totalDeleted = 0, errors = 0;
    const startTime = Date.now();

    for (let i = 0; i < clientsList.length; i++) {
        if (cancelled) { logMsg('Cancelled by admin.', 'err'); break; }

        const c = clientsList[i];
        const pct = Math.round(((i + 1) / clientsList.length) * 100);
        const elapsed = (Date.now() - startTime) / 1000;
        const perClient = elapsed / (i + 1);
        const remaining = Math.round(perClient * (clientsList.length - i - 1));

        document.getElementById('progressFill').style.width = pct + '%';
        document.getElementById('progressPct').textContent  = pct + '%';
        document.getElementById('progressLabel').textContent = `Processing ${i + 1} / ${clientsList.length}`;
        document.getElementById('progressDetail').textContent = `${c.first_name} ${c.last_name} (MT5 #${c.mt5_login})`;
        document.getElementById('progressEta').textContent = remaining > 0 ? `~${remaining}s remaining` : '';

        try {
            const fd = new FormData();
            fd.append('client_id', c.id);
            fd.append('mt5_login', c.mt5_login);
            fd.append('date_from', from);
            fd.append('date_to', to);
            fd.append('mode', mode);

            const res = await fetch('ib_commission_regen.php?ajax=process', {
                method: 'POST',
                credentials: 'same-origin',
                body: fd
            });

            let data;
            const rawText = await res.text();
            try { data = JSON.parse(rawText); }
            catch (parseErr) {
                errors++;
                const snippet = rawText.replace(/<[^>]+>/g,'').trim().slice(0, 200);
                logMsg(`${c.first_name} ${c.last_name} (MT5 #${c.mt5_login}): SERVER ERROR — ${snippet || 'Non-JSON response (HTTP ' + res.status + ')'}`, 'err');
                continue;
            }

            if (data.ok) {
                totalDeals     += data.deals || 0;
                totalProcessed += data.processed || 0;
                totalSkipped   += data.skipped || 0;
                totalComm      += data.commission || 0;
                totalDeleted   += data.deleted || 0;

                if (data.processed > 0) {
                    logMsg(`${c.first_name} ${c.last_name} (MT5 #${c.mt5_login}): ${data.deals} deals → ${data.processed} new, ${data.skipped} skipped, $${data.commission.toFixed(2)} commission` + (data.deleted ? `, ${data.deleted} deleted` : ''), 'ok');
                } else if (data.deals > 0) {
                    logMsg(`${c.first_name} ${c.last_name} (MT5 #${c.mt5_login}): ${data.deals} deals → all already processed`, 'skip');
                } else {
                    logMsg(`${c.first_name} ${c.last_name} (MT5 #${c.mt5_login}): no closed deals in range`, 'skip');
                }
            } else {
                errors++;
                logMsg(`${c.first_name} ${c.last_name} (MT5 #${c.mt5_login}): ERROR — ${data.msg || 'Unknown'}`, 'err');
            }
        } catch (e) {
            errors++;
            logMsg(`${c.first_name} ${c.last_name} (MT5 #${c.mt5_login}): FETCH ERROR — ${e.message}. Check the MT5 API connection in Settings → MT5 API.`, 'err');
        }
    }

    // Finished
    document.getElementById('progressLabel').textContent = cancelled ? 'Cancelled' : 'Complete';
    document.getElementById('progressDetail').textContent = '';
    document.getElementById('progressFill').style.width = '100%';
    document.getElementById('cancelBtn').style.display = 'none';

    // Show summary
    document.getElementById('sumClients').textContent   = clientsList.length;
    document.getElementById('sumDeals').textContent      = totalDeals.toLocaleString();
    document.getElementById('sumProcessed').textContent  = totalProcessed.toLocaleString();
    document.getElementById('sumSkipped').textContent    = totalSkipped.toLocaleString();
    document.getElementById('sumComm').textContent       = '$' + totalComm.toLocaleString(undefined, {minimumFractionDigits:2, maximumFractionDigits:2});
    if (totalDeleted > 0) {
        document.getElementById('sumDeleted').textContent     = totalDeleted.toLocaleString();
        document.getElementById('sumDeletedCard').style.display = '';
    }
    document.getElementById('summaryPanel').style.display = '';

    logMsg(`\nDone — ${totalProcessed} new commissions ($${totalComm.toFixed(2)}), ${totalSkipped} skipped, ${errors} errors.`, 'info');

    // Audit log via beacon
    const auditFd = new FormData();
    auditFd.append('_ajax', '1');
    auditFd.append('action', 'audit_regen');
    auditFd.append('date_from', from);
    auditFd.append('date_to', to);
    auditFd.append('mode', mode);
    auditFd.append('clients', clientsList.length);
    auditFd.append('processed', totalProcessed);
    auditFd.append('commission', totalComm.toFixed(2));
    navigator.sendBeacon('ib_commission_regen.php?ajax=audit', auditFd);
}

function cancelRegen() {
    if (confirm('Cancel the regeneration? Already processed records will remain.')) {
        cancelled = true;
    }
}

function resetForm() {
    document.getElementById('regenForm').style.display      = '';
    document.getElementById('progressPanel').style.display   = 'none';
    document.getElementById('summaryPanel').style.display    = 'none';
    document.getElementById('cancelBtn').style.display       = '';
    document.getElementById('startBtn').style.display        = 'none';
    document.getElementById('existingSummary').style.display  = 'none';
    clientsList = [];
}

function logMsg(text, type) {
    const el = document.getElementById('logContainer');
    const cls = type === 'ok' ? 'log-ok' : type === 'err' ? 'log-err' : type === 'skip' ? 'log-skip' : 'log-info';
    el.innerHTML += `<div class="${cls}">${escHtml(text)}</div>`;
    el.scrollTop = el.scrollHeight;
}

function escHtml(s) {
    return s.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
}

// Auto-load summary when dates change
document.getElementById('dateFrom').addEventListener('change', () => { document.getElementById('existingSummary').style.display = 'none'; document.getElementById('startBtn').style.display = 'none'; });
document.getElementById('dateTo').addEventListener('change', () => { document.getElementById('existingSummary').style.display = 'none'; document.getElementById('startBtn').style.display = 'none'; });
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
