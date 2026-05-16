<?php
/**
 * Admin — Copy Trading Profit Deduction
 *
 * Fetch real profit per slave account from MT5 API for any date range,
 * display under each master, deduct (credit to user wallets), or revert.
 *
 * Regular mode:  profit split 50/50 → user regular_wallet + company_profit_wallet
 * Compounding:   50% stays in MT5 account, 50% withdrawn → company_profit_wallet
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();

$pageTitle   = 'CT Profit Deduction';
$pageSection = 'ct_profit_deduction';

// ── Data ──────────────────────────────────────────────────────────────────────
$masters = pxRows("SELECT * FROM px_masters ORDER BY sort_order, display_name");
$selectedMasterId = (int)($_GET['master'] ?? 0);

// Stats
$totalDeducted   = (float)pxVal("SELECT COALESCE(SUM(deducted_amount),0) FROM px_profit_deductions WHERE status='applied'");
$totalReverted   = (float)pxVal("SELECT COALESCE(SUM(deducted_amount),0) FROM px_profit_deductions WHERE status='reverted'");
$deductionCount  = (int)pxVal("SELECT COUNT(*) FROM px_profit_deductions WHERE status='applied'");
$revertCount     = (int)pxVal("SELECT COUNT(*) FROM px_profit_deductions WHERE status='reverted'");

// History (all masters)
$historyFilter  = $_GET['hstatus'] ?? '';
$historyMaster  = (int)($_GET['hmaster'] ?? 0);
$historyWhere   = "1=1";
$historyParams  = [];
if ($historyFilter && in_array($historyFilter, ['applied','reverted','failed'])) {
    $historyWhere .= " AND d.status=?";
    $historyParams[] = $historyFilter;
}
if ($historyMaster > 0) {
    $historyWhere .= " AND a.master_id=?";
    $historyParams[] = $historyMaster;
}
$history = pxRows(
    "SELECT d.*, a.mt5_login, a.mode, CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email,
            m.display_name AS master_label
     FROM px_profit_deductions d
     JOIN px_mt5_accounts a ON a.id=d.account_id
     JOIN rank_user_profiles u ON u.id=d.user_id
     LEFT JOIN px_masters m ON m.id=a.master_id
     WHERE {$historyWhere}
     ORDER BY d.created_at DESC LIMIT 200",
    $historyParams
);

$tab = $_GET['tab'] ?? 'deduct';

// ── CSV Download (history tab) ────────────────────────────────────────────────
if ($tab === 'history' && isset($_GET['download'])) {
    $dlHistory = pxRows(
        "SELECT d.*, a.mt5_login, a.mode, CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email,
                m.display_name AS master_label
         FROM px_profit_deductions d
         JOIN px_mt5_accounts a ON a.id=d.account_id
         JOIN rank_user_profiles u ON u.id=d.user_id
         LEFT JOIN px_masters m ON m.id=a.master_id
         WHERE {$historyWhere}
         ORDER BY d.created_at DESC",
        $historyParams
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="px_ct_profit_history_'.date('Y-m-d').'.csv"');
    header('Pragma: no-cache');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID','MT5 Login','User','Email','Master','Mode','Period From','Period To','Gross Profit','Deducted','Regular Share','Company Share','Compounding Share','Status','Date','Reverted At']);
    foreach ($dlHistory as $h) {
        fputcsv($out, [
            $h->id, $h->mt5_login, $h->user_name, $h->email,
            $h->master_label ?? '',
            $h->mode ?? '',
            $h->period_from ?? '', $h->period_to ?? '',
            $h->gross_profit, $h->deducted_amount,
            $h->regular_share, $h->company_share, $h->compounding_share,
            $h->status, $h->created_at, $h->reverted_at ?? '',
        ]);
    }
    fclose($out);
    exit;
}

include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-money-bill-transfer" style="color:#f59e0b"></i> CT Profit Deduction</h1>
    <p>Fetch real P/L from MT5, deduct to user wallets (regular 50/50 or compounding 50% stays in MT5)</p>
  </div>
  <a href="<?=PX_ADMIN_URL?>/masters.php" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left"></i> Masters</a>
</div>

<!-- Stats -->
<div class="stat-grid">
  <div class="stat-card" style="border-color:rgba(52,211,153,.25)">
    <div class="label">Total Deducted</div>
    <div class="value" style="color:var(--green)"><?=money($totalDeducted)?></div>
    <div class="sub"><?=$deductionCount?> deductions</div>
  </div>
  <div class="stat-card" style="border-color:rgba(248,113,113,.25)">
    <div class="label">Total Reverted</div>
    <div class="value" style="color:var(--red)"><?=money($totalReverted)?></div>
    <div class="sub"><?=$revertCount?> reversals</div>
  </div>
  <div class="stat-card accent">
    <div class="label">Net Credited</div>
    <div class="value"><?=money($totalDeducted - $totalReverted)?></div>
    <div class="sub">Active in wallets</div>
  </div>
  <div class="stat-card">
    <div class="label">Active Masters</div>
    <div class="value"><?=count(array_filter($masters, fn($m)=>$m->is_active))?></div>
  </div>
</div>

<!-- Tabs -->
<div style="display:flex;gap:4px;margin-bottom:20px;flex-wrap:wrap">
  <?php foreach(['deduct'=>'Fetch & Deduct','history'=>'Deduction History'] as $tk=>$tl): ?>
  <a href="?tab=<?=$tk?><?=$selectedMasterId?"&master={$selectedMasterId}":""?>"
     style="padding:7px 14px;border-radius:8px;font-size:13px;text-decoration:none;font-weight:500;<?=$tab===$tk?'background:var(--acc-g);color:var(--acc);border:1px solid rgba(99,102,241,.3)':'background:var(--card);border:1px solid var(--bor);color:var(--fg2)'?>">
    <i class="fa <?=$tk==='deduct'?'fa-download':'fa-clock-rotate-left'?>"></i> <?=$tl?>
  </a>
  <?php endforeach; ?>
</div>

<?php if($tab === 'deduct'): ?>
<!-- ═══ FETCH & DEDUCT TAB ═══ -->

<div class="card" id="fetchCard">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">
    <i class="fa fa-satellite-dish" style="color:var(--acc)"></i> Fetch Profits from MT5
  </h3>
  <div style="font-size:13px;color:var(--fg2);margin-bottom:16px;background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.15);border-radius:10px;padding:12px">
    <i class="fa fa-info-circle" style="color:#f59e0b"></i>
    Select a master account and date range, then click <strong>Fetch</strong> to retrieve real trading P/L for each slave account from MT5.
    <br><br>
    <strong>Regular mode:</strong> Profit is split 50/50 — user wallet + company share.<br>
    <strong>Compounding mode:</strong> 100% goes to compounding wallet (unlocks when principal × multiplier is reached).
  </div>

  <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;margin-bottom:16px">
    <div style="flex:2;min-width:200px">
      <label class="form-label">Master Account</label>
      <select id="masterSelect" class="form-control">
        <option value="">— Select Master —</option>
        <?php foreach($masters as $m): if(!$m->is_active) continue; ?>
        <option value="<?=(int)$m->id?>" <?=$selectedMasterId===(int)$m->id?'selected':''?>>
          [<?=ucfirst($m->mode)?>] <?=e($m->display_name)?> (MT5 #<?=(int)$m->mt5_login?>)
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="flex:1;min-width:140px">
      <label class="form-label">Date From</label>
      <input type="date" id="dateFrom" class="form-control" value="<?=date('Y-m-01')?>">
    </div>
    <div style="flex:1;min-width:140px">
      <label class="form-label">Date To</label>
      <input type="date" id="dateTo" class="form-control" value="<?=date('Y-m-d')?>">
    </div>
    <div>
      <button id="fetchBtn" class="btn btn-primary" onclick="fetchProfits()">
        <i class="fa fa-download"></i> Fetch Profits
      </button>
    </div>
  </div>
</div>

<!-- Loading indicator -->
<div id="loadingBar" style="display:none;padding:24px;text-align:center">
  <i class="fa fa-spinner fa-spin fa-2x" style="color:var(--acc)"></i>
  <div style="margin-top:10px;font-size:13px;color:var(--fg2)">Fetching profit data from MT5 API... This may take a moment for large masters.</div>
</div>

<!-- Results area -->
<div id="resultsArea" style="display:none">
  <div id="summaryCard" class="card" style="margin-bottom:16px;border-color:rgba(52,211,153,.2)"></div>

  <div class="tbl-wrap" style="margin-bottom:16px">
    <div class="tbl-head" style="flex-wrap:wrap;gap:10px">
      <h3><i class="fa fa-table" style="color:var(--acc)"></i> Account Profits</h3>
      <div style="display:flex;gap:8px;align-items:center">
        <label style="font-size:12px;color:var(--fg2)">Show:</label>
        <select id="filterProfit" class="form-control" style="width:auto;padding:4px 10px;font-size:12px" onchange="filterResults()">
          <option value="all">All</option>
          <option value="positive">Profit &gt; 0</option>
          <option value="negative">Loss / Zero</option>
          <option value="deductable">Deductable Only</option>
        </select>
        <button class="btn btn-secondary btn-sm" onclick="downloadFetchedCSV()" id="downloadFetchBtn" style="display:none">
          <i class="fa fa-file-csv"></i> Download CSV
        </button>
        <button id="bulkDeductBtn" class="btn btn-success btn-sm" onclick="bulkDeduct()" style="display:none">
          <i class="fa fa-check-double"></i> Deduct All Positive
        </button>
      </div>
    </div>
    <div class="tbl-wrap-inner" style="overflow-x:auto">
      <table id="profitsTable">
        <thead>
          <tr>
            <th style="width:40px"><input type="checkbox" id="selectAll" onchange="toggleSelectAll(this)"></th>
            <th>MT5 Login</th>
            <th>User</th>
            <th>Mode</th>
            <th>Balance <span style="font-size:10px;font-weight:400;color:var(--acc);opacity:.8">live</span></th>
            <th>Equity <span style="font-size:10px;font-weight:400;color:var(--acc);opacity:.8">live</span></th>
            <th>Profit (P/L)</th>
            <th>Trades</th>
            <th>Principal</th>
            <th>Status</th>
            <th style="width:120px">Action</th>
          </tr>
        </thead>
        <tbody id="profitsBody"></tbody>
        <tfoot id="profitsFoot"></tfoot>
      </table>
    </div>
  </div>
</div>

<!-- Error area -->
<div id="errorArea" style="display:none" class="alert alert-danger"></div>

<?php elseif($tab === 'history'): ?>
<!-- ═══ DEDUCTION HISTORY TAB ═══ -->

<div class="card" style="margin-bottom:16px">
  <form method="GET" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end">
    <input type="hidden" name="tab" value="history">
    <div style="flex:1;min-width:160px">
      <label class="form-label">Master</label>
      <select name="hmaster" class="form-control">
        <option value="">All Masters</option>
        <?php foreach($masters as $m): ?>
        <option value="<?=(int)$m->id?>" <?=$historyMaster===(int)$m->id?'selected':''?>>[<?=ucfirst($m->mode)?>] <?=e($m->display_name)?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="flex:1;min-width:140px">
      <label class="form-label">Status</label>
      <select name="hstatus" class="form-control">
        <option value="">All</option>
        <option value="applied" <?=$historyFilter==='applied'?'selected':''?>>Applied</option>
        <option value="reverted" <?=$historyFilter==='reverted'?'selected':''?>>Reverted</option>
      </select>
    </div>
    <div><button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-filter"></i> Filter</button></div>
  </form>
</div>

<div class="tbl-wrap">
  <div class="tbl-head">
    <h3><i class="fa fa-clock-rotate-left" style="color:var(--ora)"></i> Deduction History</h3>
    <div style="display:flex;gap:8px;align-items:center">
      <span class="badge badge-secondary"><?=count($history)?> records</span>
      <a href="?tab=history&hmaster=<?=(int)$historyMaster?>&hstatus=<?=e($historyFilter)?>&download=1"
         class="btn btn-secondary btn-sm">
        <i class="fa fa-file-csv"></i> Download CSV
      </a>
    </div>
  </div>
  <div style="overflow-x:auto">
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>MT5 Login</th>
        <th>User</th>
        <th>Master</th>
        <th>Mode</th>
        <th>Period</th>
        <th>Deducted</th>
        <th>Split</th>
        <th>Status</th>
        <th>Date</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($history as $h): ?>
    <tr data-profit-id="<?=(int)$h->id?>">
      <td style="color:var(--fg3)">#<?=(int)$h->id?></td>
      <td style="font-weight:600">#<?=e($h->mt5_login)?></td>
      <td>
        <div style="font-weight:500;font-size:13px"><?=e($h->user_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($h->email)?></div>
      </td>
      <td><?=e($h->master_label ?? '—')?></td>
      <td>
        <?php if(($h->mode??'')==='compounding'):?>
          <span class="badge badge-info">Compound</span>
        <?php else:?>
          <span class="badge badge-secondary">Regular</span>
        <?php endif;?>
      </td>
      <td style="font-size:12px">
        <?php if($h->period_from): ?>
          <?=date('d M', strtotime($h->period_from))?> — <?=date('d M Y', strtotime($h->period_to))?>
        <?php else: ?>—<?php endif; ?>
      </td>
      <td style="font-weight:600;color:var(--green)">
        <?=money((float)$h->deducted_amount)?>
      </td>
      <td style="font-size:11px;color:var(--fg3)">
        <?php if((float)$h->regular_share > 0): ?>
          User: <?=money((float)$h->regular_share)?><br>Co: <?=money((float)$h->company_share)?>
        <?php elseif((float)$h->compounding_share > 0): ?>
          Comp: <?=money((float)$h->compounding_share)?>
        <?php else: ?>—<?php endif; ?>
      </td>
      <td>
        <?php if($h->status==='applied'): ?>
          <span class="badge badge-green">Applied</span>
        <?php elseif($h->status==='reverted'): ?>
          <span class="badge badge-danger">Reverted</span>
        <?php else: ?>
          <span class="badge badge-warning"><?=e($h->status)?></span>
        <?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg3)">
        <?=date('d M Y H:i', strtotime($h->created_at))?>
        <?php if(!empty($h->reverted_at)): ?>
          <br><span style="color:var(--red);font-size:11px">Rev: <?=date('d M Y H:i', strtotime($h->reverted_at))?></span>
        <?php endif; ?>
      </td>
      <td>
        <?php if($h->status==='applied'): ?>
          <button class="btn btn-sm btn-danger" onclick="revertProfit(<?=(int)$h->id?>, <?=e(json_encode(money((float)$h->deducted_amount)))?>)">
            <i class="fa fa-rotate-left"></i> Revert
          </button>
        <?php elseif($h->status==='reverted'): ?>
          <span style="font-size:11px;color:var(--fg3)">Reverted</span>
        <?php else: ?>
          <span style="font-size:11px;color:var(--fg3)"><?=e($h->status)?></span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$history): ?>
    <tr><td colspan="11" style="text-align:center;padding:30px;color:var(--fg2)">
      <i class="fa fa-inbox" style="font-size:24px;display:block;margin-bottom:8px"></i>
      No deduction records yet. Use the "Fetch & Deduct" tab to start.
    </td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php endif; ?>

<script>
const AJAX_URL = '<?=PX_ADMIN_URL?>/ajax_ct_profit.php';
let CSRF = '<?=px_csrf_token()?>';
let fetchedAccounts = [];

function updateCsrf(newToken) {
    if (newToken) CSRF = newToken;
}

function showError(msg) {
    const el = document.getElementById('errorArea');
    el.className = 'alert alert-danger';
    el.innerHTML = '<i class="fa fa-circle-xmark"></i> ' + msg;
    el.style.display = '';
    setTimeout(() => el.style.display = 'none', 8000);
}

function showSuccess(msg) {
    const el = document.getElementById('errorArea');
    el.className = 'alert alert-success';
    el.innerHTML = '<i class="fa fa-check-circle"></i> ' + msg;
    el.style.display = '';
    setTimeout(() => { el.style.display = 'none'; el.className = 'alert alert-danger'; }, 5000);
}

// ── Fetch Profits (chunked — avoids IIS 120s FastCGI timeout) ────────────────
const CHUNK_SIZE = 50;
let allSlaveAccounts = [];

async function fetchProfits() {
    const masterId = document.getElementById('masterSelect').value;
    const dateFrom = document.getElementById('dateFrom').value;
    const dateTo   = document.getElementById('dateTo').value;

    if (!masterId) return showError('Please select a master account.');
    if (!dateFrom || !dateTo) return showError('Please select a date range.');
    if (dateFrom > dateTo) return showError('Date from must be before date to.');

    const btn = document.getElementById('fetchBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Fetching…';
    document.getElementById('loadingBar').style.display = '';
    document.getElementById('resultsArea').style.display = 'none';
    document.getElementById('errorArea').style.display = 'none';
    document.getElementById('profitsBody').innerHTML = '';
    document.getElementById('profitsFoot').innerHTML = '';
    fetchedAccounts = [];

    try {
        // Step 1: Get account list from DB (instant)
        const fd0 = new FormData();
        fd0.append('action',    'get_slave_accounts');
        fd0.append('master_id', masterId);
        fd0.append('_csrf',     CSRF);
        const r0 = await fetch(AJAX_URL, { method: 'POST', body: fd0, credentials: 'same-origin' });
        const d0 = await r0.json();
        updateCsrf(d0._csrf);
        if (!d0.success) { showError(d0.error || 'Failed to load accounts.'); return; }

        allSlaveAccounts = d0.accounts || [];
        const total = allSlaveAccounts.length;
        if (total === 0) { showError('No active slave accounts under this master.'); return; }

        // Show progress
        document.getElementById('resultsArea').style.display = '';
        document.getElementById('summaryCard').innerHTML = `
            <div style="display:flex;align-items:center;gap:14px">
              <div style="flex:1">
                <div style="font-size:12px;color:var(--fg3);margin-bottom:6px">Fetching MT5 data for <strong>${total}</strong> accounts in batches of ${CHUNK_SIZE}…</div>
                <div style="background:var(--bg);border-radius:6px;height:10px;overflow:hidden">
                  <div id="chunkProgressBar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div>
                </div>
              </div>
              <div id="chunkProgressLabel" style="font-size:13px;font-weight:600;min-width:80px;text-align:right;color:var(--fg2)">0 / ${total}</div>
            </div>`;
        document.getElementById('bulkDeductBtn').style.display = 'none';

        // Step 2: Chunk through account IDs
        const allIds = allSlaveAccounts.map(a => a.account_id);
        let done = 0;
        let grandTotalProfit = 0;
        let grandErrors = 0;

        for (let offset = 0; offset < total; offset += CHUNK_SIZE) {
            const chunkIds = allIds.slice(offset, offset + CHUNK_SIZE);

            const fd = new FormData();
            fd.append('action',      'fetch_profits_chunk');
            fd.append('date_from',   dateFrom);
            fd.append('date_to',     dateTo);
            fd.append('account_ids', JSON.stringify(chunkIds));
            fd.append('_csrf',       CSRF);

            const resp = await fetch(AJAX_URL, { method: 'POST', body: fd, credentials: 'same-origin' });
            const data = await resp.json();
            updateCsrf(data._csrf);

            if (!data.success) {
                showError('Chunk error at offset ' + offset + ': ' + (data.error || 'Unknown error'));
            } else {
                const chunkAccounts = data.accounts || [];
                fetchedAccounts.push(...chunkAccounts);
                grandTotalProfit += data.total_profit || 0;
                grandErrors      += data.error_count  || 0;
                appendRows(chunkAccounts);
            }

            done += chunkIds.length;
            const pct = Math.round(done / total * 100);
            const bar = document.getElementById('chunkProgressBar');
            const lbl = document.getElementById('chunkProgressLabel');
            if (bar) bar.style.width = pct + '%';
            if (lbl) lbl.textContent = done + ' / ' + total;
        }

        // Step 3: Final summary
        const positiveCount = fetchedAccounts.filter(a => a.profit > 0 && !a.already_deducted).length;
        const positiveSum   = fetchedAccounts.filter(a => a.profit > 0 && !a.already_deducted).reduce((s, a) => s + a.profit, 0);
        const alreadyCount  = fetchedAccounts.filter(a => a.already_deducted).length;

        document.getElementById('summaryCard').innerHTML = `
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:14px">
                <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Total Accounts</div><div style="font-size:22px;font-weight:700">${total}</div></div>
                <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Total P/L</div><div style="font-size:22px;font-weight:700;color:${grandTotalProfit >= 0 ? 'var(--green)' : 'var(--red)'}">${money(grandTotalProfit)}</div></div>
                <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Deductable</div><div style="font-size:22px;font-weight:700;color:var(--green)">${positiveCount} accts / ${money(positiveSum)}</div></div>
                <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Already Deducted</div><div style="font-size:22px;font-weight:700;color:var(--ora)">${alreadyCount}</div></div>
                ${grandErrors > 0 ? `<div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">API Errors</div><div style="font-size:22px;font-weight:700;color:var(--red)">${grandErrors}</div></div>` : ''}
            </div>`;

        const grandTotal = fetchedAccounts.reduce((s, a) => s + a.profit, 0);
        document.getElementById('profitsFoot').innerHTML = `
            <tr style="font-weight:700;border-top:2px solid var(--bor)">
                <td colspan="6" style="text-align:right">Total (${fetchedAccounts.length} accounts):</td>
                <td style="color:${grandTotal >= 0 ? 'var(--green)' : 'var(--red)'}">${grandTotal >= 0 ? '+' : ''}${money(grandTotal)}</td>
                <td colspan="4"></td>
            </tr>`;

        document.getElementById('bulkDeductBtn').style.display = positiveCount > 0 ? '' : 'none';
        document.getElementById('downloadFetchBtn').style.display = fetchedAccounts.length > 0 ? '' : 'none';

    } catch(e) {
        showError('Network error: ' + e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa fa-download"></i> Fetch Profits';
        document.getElementById('loadingBar').style.display = 'none';
    }
}

// Append rows to the table as each chunk arrives
function appendRows(accounts) {
    const tbody = document.getElementById('profitsBody');
    accounts.forEach(a => {
        const profitColor = a.profit > 0 ? 'var(--green)' : (a.profit < 0 ? 'var(--red)' : 'var(--fg3)');
        const profitSign  = a.profit > 0 ? '+' : '';
        const profitPct   = a.balance > 0 ? (a.profit / a.balance * 100) : 0;
        const pctSign     = profitPct > 0 ? '+' : '';
        const pctHtml     = `<div style="font-size:11px;color:${profitColor};opacity:.75;margin-top:1px">${pctSign}${profitPct.toFixed(2)}% of bal</div>`;
        const modeLabel   = a.mode === 'compounding' ? '<span class="badge badge-info" style="font-size:10px">Comp</span>' : '<span class="badge badge-secondary" style="font-size:10px">Reg</span>';

        let statusHtml = '', actionHtml = '';
        if (a.already_deducted) {
            statusHtml = '<span class="badge badge-green">Deducted</span>';
            actionHtml = `<span style="font-size:11px;color:var(--fg3)">${money(a.existing_amount)}</span>`;
        } else if (a.profit > 0) {
            statusHtml = '<span class="badge badge-warning">Pending</span>';
            actionHtml = `<button class="btn btn-sm btn-success" data-acct-id="${a.account_id}" onclick="deductSingle(${a.account_id}, ${a.profit}, ${a.balance}, ${a.equity})">
                <i class="fa fa-check"></i> Deduct
            </button>`;
        } else if (a.error) {
            statusHtml = '<span class="badge badge-danger">Error</span>';
            actionHtml = `<span style="font-size:11px;color:var(--red)" title="${escHtml(a.error)}">API Error</span>`;
        } else {
            statusHtml = '<span class="badge badge-secondary">No Profit</span>';
            actionHtml = '—';
        }

        const row = document.createElement('tr');
        row.setAttribute('data-acct', a.account_id);
        row.setAttribute('data-profit', a.profit);
        row.setAttribute('data-deducted', a.already_deducted ? 1 : 0);
        row.innerHTML = `
            <td><input type="checkbox" class="acct-check" value="${a.account_id}" ${a.profit > 0 && !a.already_deducted ? '' : 'disabled'}></td>
            <td style="font-weight:600">#${a.mt5_login}</td>
            <td>
                <div style="font-weight:500;font-size:13px">${escHtml(a.user_name)}</div>
                <div style="font-size:11px;color:var(--fg3)">${escHtml(a.email)}</div>
            </td>
            <td>${modeLabel}</td>
            <td>${money(a.balance)}</td>
            <td>${money(a.equity)}</td>
            <td style="font-weight:700;color:${profitColor}">${profitSign}${money(a.profit)}${pctHtml}</td>
            <td style="color:var(--fg2)">${a.trades}</td>
            <td style="color:var(--fg2)">${money(a.principal)}</td>
            <td>${statusHtml}</td>
            <td>${actionHtml}</td>`;
        tbody.appendChild(row);
    });
}

// ── Download Fetched Results as CSV ─────────────────────────────────────────
function downloadFetchedCSV() {
    if (!fetchedAccounts.length) return;
    const dateFrom = document.getElementById('dateFrom').value;
    const dateTo   = document.getElementById('dateTo').value;

    const rows = [
        ['MT5 Login','User Name','Email','Mode','Principal','Balance (live)','Equity (live)','Profit/Loss','Trades','Status','Existing Amount'],
    ];
    fetchedAccounts.forEach(a => {
        rows.push([
            a.mt5_login, a.user_name, a.email, a.mode,
            a.principal, a.balance, a.equity, a.profit, a.trades,
            a.already_deducted ? 'Deducted' : (a.profit > 0 ? 'Pending' : (a.error ? 'Error' : 'No Profit')),
            a.already_deducted ? (a.existing_amount ?? '') : '',
        ]);
    });

    const csvContent = rows.map(row =>
        row.map(cell => {
            const s = String(cell ?? '');
            return s.includes(',') || s.includes('"') || s.includes('\n')
                ? '"' + s.replace(/"/g, '""') + '"' : s;
        }).join(',')
    ).join('\r\n');

    const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `px_ct_profits_${dateFrom}_to_${dateTo}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
}

// ── Filter / render ──────────────────────────────────────────────────────────
function filterResults() {
    renderTable(fetchedAccounts);
}

function renderTable(accounts) {
    const tbody = document.getElementById('profitsBody');
    const filter = document.getElementById('filterProfit').value;

    let filtered = accounts;
    if (filter === 'positive') filtered = accounts.filter(a => a.profit > 0);
    else if (filter === 'negative') filtered = accounts.filter(a => a.profit <= 0);
    else if (filter === 'deductable') filtered = accounts.filter(a => a.profit > 0 && !a.already_deducted);

    tbody.innerHTML = '';
    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="11" style="text-align:center;padding:20px;color:var(--fg2)">No accounts match this filter.</td></tr>';
        return;
    }

    let totalProfit = 0;
    filtered.forEach(a => {
        totalProfit += a.profit;
    });
    // Re-append using the appendRows pattern
    appendRows(filtered);

    document.getElementById('profitsFoot').innerHTML = `
        <tr style="font-weight:700;border-top:2px solid var(--bor)">
            <td colspan="6" style="text-align:right">Total (${filtered.length}):</td>
            <td style="color:${totalProfit >= 0 ? 'var(--green)' : 'var(--red)'}">${totalProfit >= 0 ? '+' : ''}${money(totalProfit)}</td>
            <td colspan="4"></td>
        </tr>`;
}

function toggleSelectAll(el) {
    document.querySelectorAll('.acct-check:not(:disabled)').forEach(cb => cb.checked = el.checked);
}

// ── Deduct Single ─────────────────────────────────────────────────────────────
async function deductSingle(accountId, profit, balance, equity) {
    if (!confirm(`Deduct $${profit.toFixed(2)} from this account and credit to user's wallet?\n\nThe split depends on account mode (regular 50/50 or compounding 100%).`)) return;

    const dateFrom = document.getElementById('dateFrom').value;
    const dateTo   = document.getElementById('dateTo').value;
    const btn = document.querySelector(`button[data-acct-id="${accountId}"]`);
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i>'; }

    try {
        const fd = new FormData();
        fd.append('action', 'deduct');
        fd.append('account_id', accountId);
        fd.append('profit', profit);
        fd.append('date_from', dateFrom);
        fd.append('date_to', dateTo);
        fd.append('balance', balance);
        fd.append('equity', equity);
        fd.append('_csrf', CSRF);

        const resp = await fetch(AJAX_URL, { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await resp.json();
        updateCsrf(data._csrf);

        if (data.success) {
            const acct = fetchedAccounts.find(a => a.account_id === accountId);
            if (acct) {
                acct.already_deducted = true;
                acct.existing_amount = profit;
            }
            renderTable(fetchedAccounts);
            showSuccess(`$${profit.toFixed(2)} deducted. ${data.mode === 'regular' ? 'User: $' + data.regular_share.toFixed(2) + ' / Company: $' + data.company_share.toFixed(2) : 'Compounding wallet credited.'}`);
        } else {
            showError(data.error || 'Deduction failed.');
            if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa fa-check"></i> Deduct'; }
        }
    } catch(e) {
        showError('Network error: ' + e.message);
        if (btn) { btn.disabled = false; btn.innerHTML = '<i class="fa fa-check"></i> Deduct'; }
    }
}

// ── Bulk Deduct ───────────────────────────────────────────────────────────────
async function bulkDeduct() {
    const selected = [];
    document.querySelectorAll('.acct-check:checked').forEach(cb => {
        const acctId = parseInt(cb.value);
        const acct = fetchedAccounts.find(a => a.account_id === acctId);
        if (acct && acct.profit > 0 && !acct.already_deducted) selected.push(acct);
    });

    let toDeduct = selected.length > 0 ? selected : fetchedAccounts.filter(a => a.profit > 0 && !a.already_deducted);
    if (toDeduct.length === 0) return showError('No accounts with positive profit to deduct.');

    const totalAmt = toDeduct.reduce((s, a) => s + a.profit, 0);
    if (!confirm(`Bulk deduct ${toDeduct.length} accounts totaling $${totalAmt.toFixed(2)}?\n\nProfits will be split based on each account's mode.`)) return;

    const masterId = document.getElementById('masterSelect').value;
    const dateFrom = document.getElementById('dateFrom').value;
    const dateTo   = document.getElementById('dateTo').value;
    const btn = document.getElementById('bulkDeductBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Processing…';

    try {
        const accountsData = toDeduct.map(a => ({
            account_id: a.account_id,
            profit: a.profit,
            balance: a.balance,
            equity: a.equity,
        }));

        const fd = new FormData();
        fd.append('action', 'bulk_deduct');
        fd.append('master_id', masterId);
        fd.append('date_from', dateFrom);
        fd.append('date_to', dateTo);
        fd.append('accounts', JSON.stringify(accountsData));
        fd.append('_csrf', CSRF);

        const resp = await fetch(AJAX_URL, { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await resp.json();
        updateCsrf(data._csrf);

        if (data.deducted > 0) {
            toDeduct.forEach(a => {
                const local = fetchedAccounts.find(la => la.account_id === a.account_id);
                if (local) {
                    local.already_deducted = true;
                    local.existing_amount = a.profit;
                }
            });
            renderTable(fetchedAccounts);
            showSuccess(`${data.deducted} accounts deducted — $${data.amount.toFixed(2)} credited. ${(data.errors||[]).length ? (data.errors.join(' | ')) : ''}`);
        } else {
            showError('No accounts were deducted. ' + (data.errors || []).join(' | '));
        }
    } catch(e) {
        showError('Network error: ' + e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa fa-check-double"></i> Deduct All Positive';
    }
}

// ── Revert (from history tab) ─────────────────────────────────────────────────
async function revertProfit(profitId, amountStr) {
    if (!confirm(`Revert deduction ${amountStr}?\n\nThis will:\n• Reverse wallet credits\n• Deposit the amount back to the MT5 account\n• Update wallet balances`)) return;

    const btn = event.target.closest('button');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i>';

    try {
        const fd = new FormData();
        fd.append('action', 'revert');
        fd.append('profit_id', profitId);
        fd.append('_csrf', CSRF);

        const resp = await fetch(AJAX_URL, { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await resp.json();
        updateCsrf(data._csrf);

        if (data.success) {
            const row = document.querySelector(`tr[data-profit-id="${profitId}"]`);
            if (row) {
                row.querySelector('td:nth-child(9)').innerHTML = '<span class="badge badge-danger">Reverted</span>';
                row.querySelector('td:last-child').innerHTML = '<span style="font-size:11px;color:var(--fg3)">Reverted</span>';
            }
            showSuccess(`Deduction ${amountStr} reverted successfully.`);
        } else {
            showError(data.error || 'Revert failed.');
            btn.disabled = false;
            btn.innerHTML = '<i class="fa fa-rotate-left"></i> Revert';
        }
    } catch(e) {
        showError('Network error: ' + e.message);
        btn.disabled = false;
        btn.innerHTML = '<i class="fa fa-rotate-left"></i> Revert';
    }
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function money(v) {
    return '$' + Number(v).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2});
}
function escHtml(s) {
    const el = document.createElement('span');
    el.textContent = s || '';
    return el.innerHTML;
}
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
