<?php
/**
 * Admin — Copy Trading Profit Deduction
 *
 * Fetch real profit per slave account from MT5 API for any date range,
 * display under each master, deduct (credit to user wallet), or revert.
 * Deducted profits trigger MLM level income commissions to upline chain.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'CT Profit Deduction';
$pageSection = 'ct_profit_deduction';

// ── Data ──────────────────────────────────────────────────────────────────────
$masters = CTMasterService::getAllMasters();
$selectedMasterId = (int)($_GET['master'] ?? 0);

// Stats
$totalDeducted   = (float)mlmVal("SELECT COALESCE(SUM(profit_amount),0) FROM mlm_ct_profits WHERE status='credited'");
$totalReverted   = (float)mlmVal("SELECT COALESCE(SUM(profit_amount),0) FROM mlm_ct_profits WHERE status='reverted'");
$deductionCount  = (int)mlmVal("SELECT COUNT(*) FROM mlm_ct_profits WHERE status='credited'");
$revertCount     = (int)mlmVal("SELECT COUNT(*) FROM mlm_ct_profits WHERE status='reverted'");

// Recent history (all masters)
$historyFilter  = $_GET['hstatus'] ?? '';
$historyMaster  = (int)($_GET['hmaster'] ?? 0);
$historyWhere   = "1=1";
$historyParams  = [];
if ($historyFilter && in_array($historyFilter, ['credited','reverted'])) {
    $historyWhere .= " AND p.status=?";
    $historyParams[] = $historyFilter;
}
if ($historyMaster > 0) {
    $historyWhere .= " AND p.master_id=?";
    $historyParams[] = $historyMaster;
}
$history = mlmRows(
    "SELECT p.*, a.mt5_login, CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email,
            m.label AS master_label
     FROM mlm_ct_profits p
     JOIN mlm_mt5_accounts a ON a.id=p.mt5_account_id
     JOIN mlm_users u ON u.id=p.user_id
     LEFT JOIN mlm_ct_masters m ON m.id=p.master_id
     WHERE {$historyWhere}
     ORDER BY p.created_at DESC LIMIT 200",
    $historyParams
);

$tab = $_GET['tab'] ?? 'deduct';

// ── CSV Download (history tab) ────────────────────────────────────────────────
if ($tab === 'history' && isset($_GET['download'])) {
    $dlHistory = mlmRows(
        "SELECT p.*, a.mt5_login, CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email,
                m.label AS master_label
         FROM mlm_ct_profits p
         JOIN mlm_mt5_accounts a ON a.id=p.mt5_account_id
         JOIN mlm_users u ON u.id=p.user_id
         LEFT JOIN mlm_ct_masters m ON m.id=p.master_id
         WHERE {$historyWhere}
         ORDER BY p.created_at DESC",
        $historyParams
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ct_profit_history_'.date('Y-m-d').'.csv"');
    header('Pragma: no-cache');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID','MT5 Login','User','Email','Master','Period From','Period To','Profit Amount','Balance','Equity','Trades','Status','Deducted At','Reverted At']);
    foreach ($dlHistory as $h) {
        $pFrom = $h->period_from ?? date('Y-m-01', mktime(0,0,0,(int)($h->profit_month??date('n')),1,(int)($h->profit_year??date('Y'))));
        $pTo   = $h->period_to   ?? date('Y-m-t',  mktime(0,0,0,(int)($h->profit_month??date('n')),1,(int)($h->profit_year??date('Y'))));
        fputcsv($out, [
            $h->id, $h->mt5_login, $h->user_name, $h->email,
            $h->master_label ?? '',
            $pFrom, $pTo,
            $h->profit_amount, $h->fetched_balance ?? '', $h->fetched_equity ?? '',
            $h->trade_count ?? '',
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
    <p>Fetch real P/L from MT5, deduct to user wallets, triggers MLM commissions</p>
  </div>
  <a href="<?=MLM_ADMIN_URL?>/ct_masters.php" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left"></i> CT Masters</a>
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
    <div class="value"><?=count(array_filter($masters, fn($m)=>$m->status==='active'))?></div>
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
    Positive profits can then be <strong>deducted</strong> (credited to user's withdrawal wallet) and will trigger MLM level income commissions.
  </div>

  <div style="display:flex;flex-wrap:wrap;gap:14px;align-items:flex-end;margin-bottom:16px">
    <div style="flex:2;min-width:200px">
      <label class="form-label">Master Account</label>
      <select id="masterSelect" class="form-control">
        <option value="">— Select Master —</option>
        <?php foreach($masters as $m): if($m->status!=='active') continue; ?>
        <option value="<?=(int)$m->id?>" <?=$selectedMasterId===(int)$m->id?'selected':''?>>
          <?=($m->service_type??'copy_trading')==='robofund'?'[RoboTrade] ':'[CT] '?><?=e($m->label)?> (MT5 #<?=(int)$m->mt5_login?>) — <?=(int)$m->active_slots?> accounts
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
  <!-- Summary -->
  <div id="summaryCard" class="card" style="margin-bottom:16px;border-color:rgba(52,211,153,.2)">
    <!-- Populated by JS -->
  </div>

  <!-- Profit table -->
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
    <div class="tbl-wrap-inner">
      <table id="profitsTable">
        <thead>
          <tr>
            <th style="width:40px"><input type="checkbox" id="selectAll" onchange="toggleSelectAll(this)"></th>
            <th>MT5 Login</th>
            <th>User</th>
            <th>Balance <span style="font-size:10px;font-weight:400;color:var(--acc);opacity:.8">live</span></th>
            <th>Equity <span style="font-size:10px;font-weight:400;color:var(--acc);opacity:.8">live</span></th>
            <th>Profit (P/L) <span style="font-size:10px;font-weight:400;color:var(--fg3)">% bal</span></th>
            <th>Trades</th>
            <th>Wallet</th>
            <th>Status</th>
            <th style="width:120px">Action</th>
          </tr>
        </thead>
        <tbody id="profitsBody">
          <!-- Populated by JS -->
        </tbody>
        <tfoot id="profitsFoot">
          <!-- Populated by JS -->
        </tfoot>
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
        <option value="<?=(int)$m->id?>" <?=$historyMaster===(int)$m->id?'selected':''?>><?=($m->service_type??'copy_trading')==='robofund'?'[Robo] ':''?><?=e($m->label)?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="flex:1;min-width:140px">
      <label class="form-label">Status</label>
      <select name="hstatus" class="form-control">
        <option value="">All</option>
        <option value="credited" <?=$historyFilter==='credited'?'selected':''?>>Credited</option>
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
  <div class="tbl-wrap-inner">
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>MT5 Login</th>
        <th>User</th>
        <th>Master</th>
        <th>Period</th>
        <th>Amount</th>
        <th>Balance/Equity</th>
        <th>Status</th>
        <th>Date</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($history as $h): ?>
    <tr data-profit-id="<?=(int)$h->id?>">
      <td style="color:var(--fg3)">#<?=(int)$h->id?></td>
      <td style="font-weight:600">#<?=(int)$h->mt5_login?></td>
      <td>
        <div style="font-weight:500;font-size:13px"><?=e($h->user_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($h->email)?></div>
      </td>
      <td><?=e($h->master_label ?? '—')?></td>
      <td style="font-size:12px">
        <?php if($h->period_from): ?>
          <?=date('d M', strtotime($h->period_from))?> — <?=date('d M Y', strtotime($h->period_to))?>
        <?php else: ?>
          <?=date('M Y', mktime(0,0,0,(int)$h->profit_month,1,(int)$h->profit_year))?>
        <?php endif; ?>
      </td>
      <td style="font-weight:600;color:var(--green)">
        <?=money((float)$h->profit_amount)?>
        <?php if($h->fetched_balance > 0): $pct = round((float)$h->profit_amount / (float)$h->fetched_balance * 100, 2); ?>
          <div style="font-size:11px;color:var(--green);opacity:.7">+<?=$pct?>% of bal</div>
        <?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg3)">
        <?php if($h->fetched_balance !== null): ?>
          B: <?=money((float)$h->fetched_balance)?><br>E: <?=money((float)$h->fetched_equity)?>
        <?php else: ?>—<?php endif; ?>
      </td>
      <td>
        <?php if($h->status==='credited'): ?>
          <span class="badge badge-green">Credited</span>
        <?php elseif($h->status==='reverted'): ?>
          <span class="badge badge-danger">Reverted</span>
        <?php else: ?>
          <span class="badge badge-warning">Recorded</span>
        <?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg3)">
        <?=date('d M Y H:i', strtotime($h->created_at))?>
        <?php if($h->reverted_at): ?>
          <br><span style="color:var(--red);font-size:11px">Reverted: <?=date('d M Y H:i', strtotime($h->reverted_at))?></span>
        <?php endif; ?>
      </td>
      <td>
        <?php if($h->status==='credited'): ?>
          <button class="btn btn-sm btn-danger" onclick="revertProfit(<?=(int)$h->id?>, <?=e(json_encode(money((float)$h->profit_amount)))?>)">
            <i class="fa fa-rotate-left"></i> Revert
          </button>
        <?php elseif($h->status==='reverted'): ?>
          <span style="font-size:11px;color:var(--fg3)">Reverted</span>
        <?php else: ?>
          <span style="font-size:11px;color:var(--fg3)">Pending</span>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$history): ?>
    <tr><td colspan="10" style="text-align:center;padding:30px;color:var(--fg2)">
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
const AJAX_URL = '<?=MLM_ADMIN_URL?>/ajax_ct_profit.php';
let CSRF = '<?=csrf_token()?>';
let fetchedAccounts = []; // Store fetched data for bulk ops

function updateCsrf(newToken) {
    if (newToken) CSRF = newToken;
}

function showError(msg) {
    const el = document.getElementById('errorArea');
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

// ── Fetch Profits (chunked — avoids IIS 120s FastCGI timeout for large masters) ─
const CHUNK_SIZE = 50;
let allSlaveAccounts = []; // full account list from DB (no MT5 data yet)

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
        // ── Step 1: Get account list from DB (instant) ────────────────────────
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

        // Show results area with skeleton progress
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

        // ── Step 2: Chunk through account IDs, call MT5 API in batches ────────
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
                // Don't stop — continue with next chunk so partial data is shown
            } else {
                const chunkAccounts = data.accounts || [];
                // Merge with DB meta (wallet etc already in chunk response)
                fetchedAccounts.push(...chunkAccounts);
                grandTotalProfit += data.total_profit || 0;
                grandErrors      += data.error_count  || 0;

                // Append rows to table as they arrive
                appendRows(chunkAccounts);
            }

            done += chunkIds.length;
            const pct = Math.round(done / total * 100);
            const bar = document.getElementById('chunkProgressBar');
            const lbl = document.getElementById('chunkProgressLabel');
            if (bar) bar.style.width = pct + '%';
            if (lbl) lbl.textContent = done + ' / ' + total;
        }

        // ── Step 3: Final summary ─────────────────────────────────────────────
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

        // Update footer totals
        const grandTotal = fetchedAccounts.reduce((s, a) => s + a.profit, 0);
        document.getElementById('profitsFoot').innerHTML = `
            <tr style="font-weight:700;border-top:2px solid var(--bor)">
                <td colspan="5" style="text-align:right">Total (${fetchedAccounts.length} accounts):</td>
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

// Append rows directly to the table as each chunk arrives
function appendRows(accounts) {
    const tbody = document.getElementById('profitsBody');
    accounts.forEach(a => {
        const profitColor = a.profit > 0 ? 'var(--green)' : (a.profit < 0 ? 'var(--red)' : 'var(--fg3)');
        const profitSign  = a.profit > 0 ? '+' : '';
        const profitPct   = a.balance > 0 ? (a.profit / a.balance * 100) : 0;
        const pctSign     = profitPct > 0 ? '+' : '';
        const pctHtml     = `<div style="font-size:11px;color:${profitColor};opacity:.75;margin-top:1px">${pctSign}${profitPct.toFixed(2)}% of bal</div>`;

        let statusHtml = '', actionHtml = '';
        if (a.already_deducted) {
            statusHtml = `<span class="badge badge-green">Deducted</span>`;
            actionHtml = `<span style="font-size:11px;color:var(--fg3)">${money(a.existing_amount)}</span>`;
        } else if (a.profit > 0) {
            statusHtml = `<span class="badge badge-warning">Pending</span>`;
            actionHtml = `<button class="btn btn-sm btn-success" data-acct-id="${a.account_id}" onclick="deductSingle(${a.account_id}, ${a.profit}, ${a.balance}, ${a.equity})">
                <i class="fa fa-check"></i> Deduct
            </button>`;
        } else if (a.error) {
            statusHtml = `<span class="badge badge-danger">Error</span>`;
            actionHtml = `<span style="font-size:11px;color:var(--red)" title="${escHtml(a.error)}">API Error</span>`;
        } else {
            statusHtml = `<span class="badge badge-secondary">No Profit</span>`;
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
            <td>${money(a.balance)}</td>
            <td>${money(a.equity)}</td>
            <td style="font-weight:700;color:${profitColor}">${profitSign}${money(a.profit)}${pctHtml}</td>
            <td style="color:var(--fg2)">${a.trades}</td>
            <td>${money(a.wallet)}</td>
            <td>${statusHtml}</td>
            <td>${actionHtml}</td>`;
        tbody.appendChild(row);
    });
}

// ── Download Fetched Results as CSV ─────────────────────────────────────────
function downloadFetchedCSV() {
    if (!fetchedAccounts.length) return;
    const masterId = document.getElementById('masterSelect').value;
    const masterText = document.getElementById('masterSelect').selectedOptions[0]?.text || 'master';
    const dateFrom   = document.getElementById('dateFrom').value;
    const dateTo     = document.getElementById('dateTo').value;

    const rows = [
        ['MT5 Login','User Name','Email','Initial Deposit','Current Equity','Balance (live)','Equity (live)','Profit/Loss','Trades','Wallet','Status','Existing Amount'],
    ];
    fetchedAccounts.forEach(a => {
        rows.push([
            a.mt5_login,
            a.user_name,
            a.email,
            a.initial_deposit,
            a.current_equity,
            a.balance,
            a.equity,
            a.profit,
            a.trades,
            a.wallet,
            a.already_deducted ? 'Deducted' : (a.profit > 0 ? 'Pending' : (a.error ? 'Error' : 'No Profit')),
            a.already_deducted ? (a.existing_amount ?? '') : '',
        ]);
    });

    const csvContent = rows.map(row =>
        row.map(cell => {
            const s = String(cell ?? '');
            return s.includes(',') || s.includes('"') || s.includes('\n')
                ? '"' + s.replace(/"/g, '""') + '"'
                : s;
        }).join(',')
    ).join('\r\n');

    const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `ct_profits_${dateFrom}_to_${dateTo}.csv`;
    a.click();
    URL.revokeObjectURL(a.href);
}

// ── Render Results ────────────────────────────────────────────────────────────
function renderResults(data) {
    const accounts = data.accounts || [];
    const area = document.getElementById('resultsArea');
    area.style.display = '';

    // Summary
    const positiveCount = accounts.filter(a => a.profit > 0 && !a.already_deducted).length;
    const positiveSum = accounts.filter(a => a.profit > 0 && !a.already_deducted).reduce((s,a) => s + a.profit, 0);
    const alreadyCount = accounts.filter(a => a.already_deducted).length;

    document.getElementById('summaryCard').innerHTML = `
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:14px">
            <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Total Accounts</div><div style="font-size:22px;font-weight:700">${accounts.length}</div></div>
            <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Total P/L</div><div style="font-size:22px;font-weight:700;color:${data.total_profit >= 0 ? 'var(--green)' : 'var(--red)'}">${money(data.total_profit)}</div></div>
            <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Deductable</div><div style="font-size:22px;font-weight:700;color:var(--green)">${positiveCount} accts / ${money(positiveSum)}</div></div>
            <div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">Already Deducted</div><div style="font-size:22px;font-weight:700;color:var(--ora)">${alreadyCount}</div></div>
            ${data.error_count > 0 ? `<div><div style="font-size:11px;color:var(--fg3);text-transform:uppercase">API Errors</div><div style="font-size:22px;font-weight:700;color:var(--red)">${data.error_count}</div></div>` : ''}
        </div>
    `;

    // Show/hide bulk button
    document.getElementById('bulkDeductBtn').style.display = positiveCount > 0 ? '' : 'none';

    // Render rows
    renderTable(accounts);
}

function renderTable(accounts) {
    const tbody = document.getElementById('profitsBody');
    const filter = document.getElementById('filterProfit').value;

    let filtered = accounts;
    if (filter === 'positive') filtered = accounts.filter(a => a.profit > 0);
    else if (filter === 'negative') filtered = accounts.filter(a => a.profit <= 0);
    else if (filter === 'deductable') filtered = accounts.filter(a => a.profit > 0 && !a.already_deducted);

    let totalProfit = 0;
    tbody.innerHTML = '';

    if (filtered.length === 0) {
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center;padding:20px;color:var(--fg2)">No accounts match this filter.</td></tr>';
        return;
    }

    filtered.forEach(a => {
        totalProfit += a.profit;
        const profitColor = a.profit > 0 ? 'var(--green)' : (a.profit < 0 ? 'var(--red)' : 'var(--fg3)');
        const profitSign = a.profit > 0 ? '+' : '';
        const profitPct  = a.balance > 0 ? (a.profit / a.balance * 100) : 0;
        const pctSign    = profitPct > 0 ? '+' : '';
        const pctHtml    = `<div style="font-size:11px;color:${profitColor};opacity:.75;margin-top:1px">${pctSign}${profitPct.toFixed(2)}% of bal</div>`;

        let statusHtml = '';
        let actionHtml = '';

        if (a.already_deducted) {
            statusHtml = `<span class="badge badge-green">Deducted</span>`;
            actionHtml = `<span style="font-size:11px;color:var(--fg3)">${money(a.existing_amount)}</span>`;
        } else if (a.profit > 0) {
            statusHtml = `<span class="badge badge-warning">Pending</span>`;
            actionHtml = `<button class="btn btn-sm btn-success" data-acct-id="${a.account_id}" onclick="deductSingle(${a.account_id}, ${a.profit}, ${a.balance}, ${a.equity})">
                <i class="fa fa-check"></i> Deduct
            </button>`;
        } else if (a.error) {
            statusHtml = `<span class="badge badge-danger">Error</span>`;
            actionHtml = `<span style="font-size:11px;color:var(--red)" title="${escHtml(a.error)}">API Error</span>`;
        } else {
            statusHtml = `<span class="badge badge-secondary">No Profit</span>`;
            actionHtml = '—';
        }

        tbody.innerHTML += `
        <tr data-acct="${a.account_id}" data-profit="${a.profit}" data-deducted="${a.already_deducted?1:0}">
            <td><input type="checkbox" class="acct-check" value="${a.account_id}" ${a.profit > 0 && !a.already_deducted ? '' : 'disabled'}></td>
            <td style="font-weight:600">#${a.mt5_login}</td>
            <td>
                <div style="font-weight:500;font-size:13px">${escHtml(a.user_name)}</div>
                <div style="font-size:11px;color:var(--fg3)">${escHtml(a.email)}</div>
            </td>
            <td>${money(a.balance)}</td>
            <td>${money(a.equity)}</td>
            <td style="font-weight:700;color:${profitColor}">${profitSign}${money(a.profit)}${pctHtml}</td>
            <td style="color:var(--fg2)">${a.trades}</td>
            <td>${money(a.wallet)}</td>
            <td>${statusHtml}</td>
            <td>${actionHtml}</td>
        </tr>`;
    });

    // Footer
    document.getElementById('profitsFoot').innerHTML = `
        <tr style="font-weight:700;border-top:2px solid var(--bor)">
            <td colspan="5" style="text-align:right">Total:</td>
            <td style="color:${totalProfit >= 0 ? 'var(--green)' : 'var(--red)'}">${totalProfit >= 0 ? '+' : ''}${money(totalProfit)}</td>
            <td colspan="4"></td>
        </tr>`;
}

function filterResults() {
    renderTable(fetchedAccounts);
}

function toggleSelectAll(el) {
    document.querySelectorAll('.acct-check:not(:disabled)').forEach(cb => cb.checked = el.checked);
}

// ── Deduct Single ─────────────────────────────────────────────────────────────
async function deductSingle(accountId, profit, balance, equity) {
    if (!confirm(`Deduct ${money(profit)} from this account and credit to user's withdrawal wallet?\n\nThis will also trigger MLM level income commissions to upline.`)) return;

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
            // Update local data with live balance/equity returned from server
            const acct = fetchedAccounts.find(a => a.account_id === accountId);
            if (acct) {
                acct.already_deducted = true;
                acct.existing_amount = profit;
                acct.existing_status = 'credited';
                acct.existing_profit_id = data.profit_id;
                if (data.live_balance !== undefined) acct.balance = data.live_balance;
                if (data.live_equity  !== undefined) acct.equity  = data.live_equity;
            }
            renderTable(fetchedAccounts);
            showSuccess(`${money(profit)} deducted and credited to user wallet. Level income distributed.`);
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
        if (acct && acct.profit > 0 && !acct.already_deducted) {
            selected.push(acct);
        }
    });

    // If none selected, deduct all positive
    let toDeduct = selected.length > 0 ? selected : fetchedAccounts.filter(a => a.profit > 0 && !a.already_deducted);
    if (toDeduct.length === 0) return showError('No accounts with positive profit to deduct.');

    const totalAmt = toDeduct.reduce((s, a) => s + a.profit, 0);
    if (!confirm(`Bulk deduct ${toDeduct.length} accounts totaling ${money(totalAmt)}?\n\nAll amounts will be credited to user wallets and trigger MLM commissions.`)) return;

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
            // Update local state
            toDeduct.forEach(a => {
                const local = fetchedAccounts.find(la => la.account_id === a.account_id);
                if (local) {
                    local.already_deducted = true;
                    local.existing_amount = a.profit;
                    local.existing_status = 'credited';
                }
            });
            renderTable(fetchedAccounts);
            showSuccess(`${data.deducted} accounts deducted — ${money(data.amount)} credited. ${data.errors.length ? data.errors.join(' | ') : ''}`);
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
    if (!confirm(`Revert profit ${amountStr}?\n\nThis will:\n• Remove amount from user's withdrawal wallet\n• Reverse all level income commissions from this profit\n• Notify the user`)) return;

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
            // Update row in place
            const row = document.querySelector(`tr[data-profit-id="${profitId}"]`);
            if (row) {
                row.querySelector('td:nth-child(8)').innerHTML = '<span class="badge badge-danger">Reverted</span>';
                row.querySelector('td:last-child').innerHTML = '<span style="font-size:11px;color:var(--fg3)">Reverted</span>';
            }
            showSuccess(`Profit ${amountStr} reverted. ${data.level_commissions_reverted} level income commissions reversed.`);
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
