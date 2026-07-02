<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// --- AJAX: quick balance operation from modal ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) {
        echo json_encode(['ok' => false, 'msg' => 'CSRF token mismatch']); exit;
    }
    $login   = (int)trim($_POST['mt5_login'] ?? 0);
    $opType  = $_POST['op_type'] ?? '';
    $amount  = (float)($_POST['amount'] ?? 0);
    $comment = substr(trim($_POST['comment'] ?? ''), 0, 200);
    $allowed = ['deposit','withdraw','credit','credit_remove','bonus','correction',
        'charge','commission','commission_daily','commission_monthly','interest',
        'dividend','dividend_franked','tax','agent_commission','agent_commission_daily',
        'agent_commission_monthly','stop_out_compensation'];
    if (!$login || !in_array($opType, $allowed, true) || $amount <= 0) {
        echo json_encode(['ok' => false, 'msg' => 'Invalid parameters']);
        exit;
    }
    $ep = match($opType) {
        'deposit'                  => '/api/balance/deposit',
        'withdraw'                 => '/api/balance/withdraw',
        'credit'                   => '/api/balance/credit',
        'credit_remove'            => '/api/balance/credit/remove',
        'bonus'                    => '/api/balance/bonus',
        'correction'               => '/api/balance/correction',
        'charge'                   => '/api/balance/charge',
        'commission'               => '/api/balance/commission',
        'commission_daily'         => '/api/balance/commission/daily',
        'commission_monthly'       => '/api/balance/commission/monthly',
        'interest'                 => '/api/balance/interest',
        'dividend'                 => '/api/balance/dividend',
        'dividend_franked'         => '/api/balance/dividend/franked',
        'tax'                      => '/api/balance/tax',
        'agent_commission'         => '/api/balance/agent-commission',
        'agent_commission_daily'   => '/api/balance/agent-commission/daily',
        'agent_commission_monthly' => '/api/balance/agent-commission/monthly',
        'stop_out_compensation'    => '/api/balance/stop-out-compensation',
    };
    $res = apiPost($ep, ['login' => $login, 'amount' => $amount, 'comment' => $comment]);
    $ok = ($res['success'] ?? false) || isset($res['dealId']);
    // Find client_id for log (check both legacy and multi-account tables)
    $clientId = (int)dbVal("SELECT id FROM crm_clients WHERE mt5_login=?", [$login]);
    if (!$clientId) {
        $clientId = (int)dbVal("SELECT client_id FROM crm_client_accounts WHERE mt5_login=? LIMIT 1", [$login]);
    }
    dbExec("INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,deal_id,comment,performed_by,status,error_msg) VALUES (?,?,?,?,?,?,?,?,?)",
        [$clientId, $login, $opType, $amount, $res['dealId'] ?? 0, $comment, $admin->id, $ok ? 'ok' : 'failed', $ok ? null : ($res['error'] ?? 'Unknown error')]);
    if ($clientId && $ok) {
        notify('client', $clientId, 'Balance Updated', ucfirst(str_replace('_', ' ', $opType))." of \$$amount applied.");
    }
    echo json_encode(['ok' => $ok, 'msg' => $ok ? "Done. Deal ID: ".($res['dealId'] ?? 'N/A') : ($res['error'] ?? 'MT5 error')]);
    exit;
}

// --- AJAX: Profit Fetch & Deduct ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax_profit'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok' => false, 'msg' => 'CSRF token mismatch']); exit; }
    $action = $_POST['action'] ?? '';

    // ─── Fetch trading profit per account in date range ───────────────────────
    if ($action === 'fetch_profit') {
        $rawLogins = trim($_POST['logins'] ?? '');
        $dateFrom  = $_POST['date_from'] ?? date('Y-m-01');
        $dateTo    = $_POST['date_to']   ?? date('Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = date('Y-m-01');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = date('Y-m-d');
        if ($dateFrom > $dateTo) [$dateFrom, $dateTo] = [$dateTo, $dateFrom];

        $loginList = [];
        foreach (preg_split('/[\s,;]+/', $rawLogins) as $tok) {
            $tok = trim($tok);
            if ($tok !== '' && ctype_digit($tok) && (int)$tok > 0) $loginList[] = (int)$tok;
        }
        $loginList = array_values(array_unique($loginList));
        if (empty($loginList))         { echo json_encode(['ok' => false, 'msg' => 'No valid MT5 account numbers provided.']); exit; }
        if (count($loginList) > 1000)  { echo json_encode(['ok' => false, 'msg' => 'Maximum 1000 accounts per request.']);     exit; }

        set_time_limit(max(600, count($loginList) * 3));
        $toNext  = date('Y-m-d', strtotime($dateTo . ' +1 day'));

        // action-int normaliser (mirrors ajax_mt5_lookup logic)
        $dealActionInt = function($raw): int {
            if (is_numeric($raw)) return (int)$raw;
            $map = [
                'DEAL_TYPE_BUY'=>0,'BUY'=>0,
                'DEAL_TYPE_SELL'=>1,'SELL'=>1,
                'DEAL_TYPE_BALANCE'=>2,'BALANCE'=>2,'DEAL_BALANCE'=>2,
                'DEAL_TYPE_CREDIT'=>3,'CREDIT'=>3,
                'DEAL_TYPE_CHARGE'=>4,'CHARGE'=>4,
                'DEAL_TYPE_CORRECTION'=>5,'CORRECTION'=>5,
                'DEAL_TYPE_BONUS'=>6,'BONUS'=>6,
            ];
            return $map[strtoupper(trim((string)$raw))] ?? -1;
        };

        $rows = [];
        foreach ($loginList as $login) {
            $row = ['login' => $login, 'name' => '', 'group' => '', 'balance' => null,
                    'equity' => null, 'profit' => 0.0, 'trade_count' => 0,
                    'error' => null, 'account_ok' => false, 'deals_ok' => false];

            // account snapshot
            $acct = apiGet("/api/account/{$login}/profile");
            if (!($acct['success'] ?? false)) $acct = apiGet("/api/accounts/{$login}");
            if ($acct['success'] ?? false) {
                $a = $acct['account'] ?? $acct;
                $row['balance']     = round((float)($a['Balance'] ?? $a['balance'] ?? 0), 2);
                $row['equity']      = round((float)($a['Equity']  ?? $a['equity']  ?? 0), 2);
                $row['name']        = (string)($a['Name']  ?? $a['name']  ?? '');
                $row['group']       = (string)($a['Group'] ?? $a['group'] ?? '');
                $row['account_ok']  = true;
            } else {
                $row['error'] = 'Account not found';
            }

            // deal history
            $dealRes = apiGetLong("/api/deal/{$login}/range?from={$dateFrom}&to={$toNext}");
            if ($dealRes['success'] ?? false) {
                $row['deals_ok'] = true;
                foreach ($dealRes['deals'] ?? [] as $deal) {
                    $ai  = $dealActionInt($deal['action'] ?? $deal['Action'] ?? -1);
                    $pnl = (float)($deal['profit'] ?? $deal['Profit'] ?? 0);
                    if ($ai === 0 || $ai === 1) {        // BUY / SELL trade
                        $row['profit']      += $pnl;
                        $row['trade_count'] += 1;
                    }
                }
                $row['profit'] = round($row['profit'], 2);
            } else {
                $row['error'] = ($row['error'] ? $row['error'] . '; ' : '') . 'Deals API error';
                $row['deals_ok'] = false;
            }
            $rows[] = $row;
        }
        echo json_encode(['ok' => true, 'results' => $rows, 'date_from' => $dateFrom, 'date_to' => $dateTo]);
        exit;
    }

    // ─── Execute profit deductions (batch withdraw) ────────────────────────────
    if ($action === 'deduct_profit') {
        $deductions = json_decode($_POST['deductions'] ?? '[]', true);
        $comment    = substr(trim($_POST['comment'] ?? 'Profit deduction'), 0, 200);
        if (!is_array($deductions) || empty($deductions)) {
            echo json_encode(['ok' => false, 'msg' => 'No deductions provided']); exit;
        }

        $results = [];
        foreach ($deductions as $d) {
            $login  = (int)($d['login']  ?? 0);
            $amount = (float)($d['amount'] ?? 0);
            if (!$login || $amount <= 0) {
                $results[] = ['login' => $login, 'ok' => false, 'msg' => 'Invalid login or zero amount']; continue;
            }
            $res = apiPost('/api/balance/withdraw', ['login' => $login, 'amount' => $amount, 'comment' => $comment]);
            $ok  = ($res['success'] ?? false) || isset($res['dealId']);
            $cid = (int)dbVal("SELECT id FROM crm_clients WHERE mt5_login=?", [$login]);
            if (!$cid) $cid = (int)dbVal("SELECT client_id FROM crm_client_accounts WHERE mt5_login=? LIMIT 1", [$login]);
            dbExec("INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,deal_id,comment,performed_by,status,error_msg) VALUES (?,?,?,?,?,?,?,?,?)",
                [$cid, $login, 'withdraw', $amount, $res['dealId'] ?? 0, $comment, $admin->id,
                 $ok ? 'ok' : 'failed', $ok ? null : ($res['error'] ?? 'Unknown error')]);
            $results[] = ['login' => $login, 'ok' => $ok,
                          'deal_id' => $res['dealId'] ?? null,
                          'msg' => $ok ? 'Deal ID: '.($res['dealId'] ?? 'N/A') : ($res['error'] ?? 'MT5 error')];
        }
        $sc = count(array_filter($results, fn($r) => $r['ok']));
        $fc = count($results) - $sc;
        echo json_encode(['ok' => true, 'results' => $results, 'success_count' => $sc, 'failed_count' => $fc]);
        exit;
    }

    echo json_encode(['ok' => false, 'msg' => 'Unknown action']); exit;
}

$search  = trim($_GET['q']??'');
$opType  = $_GET['op_type']??'';
$dateFrom= trim($_GET['date_from']??'');
$dateTo  = trim($_GET['date_to']??'');
$page    = max(1,(int)($_GET['page']??1));
$perPage = 30;

$_dbo = isDemoMode() ? ' AND c.is_demo=1' : '';
$where='WHERE 1=1'; $params=[];
if (isDemoMode()) { $where.=' AND (b.client_id IS NULL OR b.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1))'; }
if($search){$where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR b.mt5_login LIKE ?)';$s="%$search%";$params=array_merge($params,[$s,$s,$s,$s]);}
if($opType){$where.=' AND b.op_type=?';$params[]=$opType;}
if($dateFrom){$where.=' AND DATE(b.created_at)>=?';$params[]=$dateFrom;}
if($dateTo){$where.=' AND DATE(b.created_at)<=?';$params[]=$dateTo;}

$total=(int)dbVal("SELECT COUNT(*) FROM crm_balance_ops b LEFT JOIN crm_clients c ON c.id=b.client_id $where",$params);
$ops=dbRows("SELECT b.*,c.first_name,c.last_name,c.email,a.name AS admin_name FROM crm_balance_ops b LEFT JOIN crm_clients c ON c.id=b.client_id LEFT JOIN crm_admins a ON a.id=b.performed_by $where ORDER BY b.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages=max(1,ceil($total/$perPage));
$opTypes=dbRows("SELECT DISTINCT op_type FROM crm_balance_ops WHERE op_type!='' ORDER BY op_type");

$pageTitle='Balance Operations'; $pageSection='balance_ops';
ob_start(); ?>

<style>
/* Balance Ops — desktop */
.bo-stats{grid-template-columns:repeat(5,1fr);margin-bottom:14px}
.bo-filter-search{flex:1;min-width:160px}
.bo-filter-select{width:150px}
.bo-filter-date{width:140px}
.bo-login-row{display:flex;gap:8px;align-items:center}
.bo-login-preview{font-size:12px;color:var(--muted);white-space:nowrap;max-width:220px;overflow:hidden;text-overflow:ellipsis;flex-shrink:0}

/* Tablet (≤ 900px) */
@media(max-width:900px){
  .bo-stats{grid-template-columns:repeat(3,1fr)}
}

/* Mobile (≤ 768px) */
@media(max-width:768px){
  .bo-stats{grid-template-columns:repeat(2,1fr);gap:10px}
  .bo-filter-search,
  .bo-filter-select,
  .bo-filter-date{width:100%;min-width:0;flex:none}
  .bo-login-row{flex-direction:column;gap:4px}
  .bo-login-preview{align-self:flex-start}
}

/* Small mobile (≤ 480px) */
@media(max-width:480px){
  .bo-stats{grid-template-columns:1fr}
}

/* ── Profit Deduction Tool ── */
.pdt-profit-pos{color:var(--green,#34d399);font-weight:700}
.pdt-profit-neg{color:var(--red,#f87171);font-weight:700}
.pdt-profit-zero{color:var(--muted);font-weight:600}
.pdt-deduct-input{width:110px;text-align:right;font-weight:600}
.pdt-set-all-row{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;margin-bottom:12px}
.pdt-result-ok{color:var(--green,#34d399)}
.pdt-result-err{color:var(--red,#f87171)}
@media(max-width:768px){.pdt-deduct-input{width:90px}}
</style>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-coins"></i>Balance Operations</h1>
    <div class="breadcrumb">All MT5 balance operations log</div></div>
  <button class="btn btn-primary" onclick="document.getElementById('modal-balop').classList.add('open')">
    <i class="fa-solid fa-plus"></i> New Operation
  </button>
</div>

<!-- Quick Balance Op Modal -->
<div id="modal-balop" class="modal-overlay">
  <div class="modal">
    <div class="modal-header">
      <h3><i class="fa-solid fa-coins"></i> New Balance Operation</h3>
      <button class="modal-close" onclick="closeModal('modal-balop')">✕</button>
    </div>
    <form id="form-balop">
      <?= csrf_field() ?>
      <input type="hidden" name="_ajax" value="1">
      <div class="form-group">
        <label class="form-label">MT5 Login</label>
        <div class="bo-login-row">
          <input type="number" name="mt5_login" id="bo_login" class="form-control" placeholder="MT5 account number" required oninput="lookupAccount(this.value)" style="flex:1;width:auto;min-width:0">
          <div id="bo_preview" class="bo-login-preview"></div>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Operation Type</label>
          <select name="op_type" class="form-control" required>
            <option value="deposit">Deposit</option>
            <option value="withdraw">Withdraw</option>
            <option value="credit">Credit</option>
            <option value="credit_remove">Credit Remove</option>
            <option value="bonus">Bonus</option>
            <option value="correction">Correction</option>
            <optgroup label="Finance Operations">
              <option value="charge">Charge / Fee</option>
              <option value="commission">Commission</option>
              <option value="commission_daily">Daily Commission</option>
              <option value="commission_monthly">Monthly Commission</option>
              <option value="interest">Interest</option>
              <option value="dividend">Dividend</option>
              <option value="dividend_franked">Franked Dividend</option>
              <option value="tax">Tax</option>
              <option value="agent_commission">Agent Commission</option>
              <option value="agent_commission_daily">Agent Daily Commission</option>
              <option value="agent_commission_monthly">Agent Monthly Commission</option>
              <option value="stop_out_compensation">Stop-Out Compensation</option>
            </optgroup>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Amount</label>
          <input type="number" name="amount" class="form-control" min="0.01" step="0.01" placeholder="0.00" required>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label">Comment</label>
        <input type="text" name="comment" class="form-control" placeholder="Admin note / reference…" maxlength="200">
      </div>
      <div id="balop-msg" style="display:none;margin-bottom:10px"></div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-balop')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Execute</button>
      </div>
    </form>
  </div>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px">
  <form method="GET">
    <input name="q" value="<?= e($search) ?>" placeholder="Search client…" class="form-control bo-filter-search">
    <select name="op_type" class="form-control bo-filter-select">
      <option value="">All Types</option>
      <?php foreach($opTypes as $t): ?>
      <option value="<?= e($t->op_type) ?>" <?= $opType===$t->op_type?'selected':'' ?>><?= e(ucfirst($t->op_type)) ?></option>
      <?php endforeach; ?>
    </select>
    <input type="date" name="date_from" value="<?= e($dateFrom) ?>" class="form-control bo-filter-date">
    <input type="date" name="date_to" value="<?= e($dateTo) ?>" class="form-control bo-filter-date">
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="balance_ops.php" class="btn btn-outline"><i class="fa-solid fa-xmark"></i> Reset</a>
  </form>
</div>

<!-- Summary -->
<div class="stats-grid bo-stats">
  <?php
  $_bos = isDemoMode() ? ' AND (client_id IS NULL OR client_id IN (SELECT id FROM crm_clients WHERE is_demo=1))' : '';
  ?>
  <div class="stat-card"><div class="val"><?= (int)dbVal("SELECT COUNT(*) FROM crm_balance_ops WHERE 1=1$_bos") ?></div><div class="lbl">Total Operations</div></div>
  <div class="stat-card green"><div class="val"><?= money(dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_balance_ops WHERE op_type IN ('deposit','bonus','credit','deposit_restore')$_bos")) ?></div><div class="lbl">Total Credited</div></div>
  <div class="stat-card red"><div class="val"><?= money(dbVal("SELECT IFNULL(SUM(ABS(amount)),0) FROM crm_balance_ops WHERE op_type IN ('withdraw','credit_remove','withdrawal_restore')$_bos")) ?></div><div class="lbl">Total Debited</div></div>
  <div class="stat-card orange"><div class="val"><?= (int)dbVal("SELECT COUNT(*) FROM crm_balance_ops WHERE status='failed'$_bos") ?></div><div class="lbl">Failed Ops</div></div>
  <?php
  $todayIn  = (float)dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_balance_ops WHERE op_type IN ('deposit','bonus','credit','deposit_restore') AND DATE(created_at)=CURDATE()$_bos");
  $todayOut = (float)dbVal("SELECT IFNULL(SUM(ABS(amount)),0) FROM crm_balance_ops WHERE op_type IN ('withdraw','credit_remove','withdrawal_restore') AND DATE(created_at)=CURDATE()$_bos");
  $netToday = $todayIn - $todayOut;
  ?>
  <div class="stat-card <?= $netToday>=0?'green':'red' ?>"><div class="val"><?= money($netToday) ?></div><div class="lbl">Net Flow Today</div><div class="sub">In: <?= money($todayIn) ?> / Out: <?= money($todayOut) ?></div></div>
</div>

<div class="card">
  <div class="card-header"><h2>Operations Log (<?= number_format($total) ?>)</h2></div>
  <?php if(!$ops): ?>
    <div class="empty"><i class="fa-solid fa-coins"></i><p>No operations yet.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr><th>Date</th><th>Client</th><th>MT5 Login</th><th>Type</th><th>Amount</th><th>Deal ID</th><th>Comment</th><th>Status</th><th>By</th></tr></thead>
    <tbody>
    <?php foreach($ops as $op): ?>
    <tr>
      <td class="text-xs text-muted" style="white-space:nowrap"><?= date('Y-m-d H:i',strtotime($op->created_at)) ?></td>
      <td class="tbl-client"><a href="client_view.php?id=<?= $op->client_id ?>"><?= e($op->first_name.' '.$op->last_name) ?></a></td>
      <td><code><?= $op->mt5_login ?></code></td>
      <td><?= badge($op->op_type) ?></td>
      <td class="<?= in_array($op->op_type,['deposit','bonus','credit','deposit_restore'])?'text-green':'text-red' ?> fw-700">
        <?= in_array($op->op_type,['deposit','bonus','credit','deposit_restore'])?'+':'-' ?><?= money(abs($op->amount)) ?>
      </td>
      <td><code><?= $op->deal_id?:'-' ?></code></td>
      <td class="text-sm text-muted"><?= e($op->comment?:'-') ?></td>
      <td><?= badge($op->status) ?>
        <?php if($op->error_msg): ?><div style="font-size:10px;color:var(--red)" title="<?= e($op->error_msg) ?>">⚠ error</div><?php endif; ?>
      </td>
      <td class="text-sm text-muted"><?= e($op->admin_name??'System') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if($pages>1): ?>
  <div class="pg">
    <span class="pg-info">Page <?= $page ?> of <?= $pages ?></span>
    <div class="pg-btns">
      <?php for($p=1;$p<=$pages;$p++): ?>
      <a href="?<?= http_build_query(array_merge($_GET,['page'=>$p])) ?>" class="pg-btn <?= $page===$p?'active':'' ?>"><?= $p ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  </div>
  <?php endif; ?>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const csrf = <?= json_encode(csrf_token()) ?>;

// Account preview lookup
let lookupTimer;
function lookupAccount(val) {
  clearTimeout(lookupTimer);
  const box = document.getElementById('bo_preview');
  if (!val || val.length < 3) { box.textContent = ''; return; }
  lookupTimer = setTimeout(() => {
    box.textContent = '⏳ Looking up…';
    fetch('ajax_mt5_account?login=' + encodeURIComponent(val),
      { headers: {'X-Requested-With': 'XMLHttpRequest'} })
      .then(r => r.json()).then(d => {
        const a = d.account;
        if (a && a.name) box.innerHTML = `<strong style="color:var(--acc)">${a.name}</strong> · $${parseFloat(a.balance||0).toFixed(2)} · ${a.group||''}`;
        else box.textContent = d.error || 'Not found';
      }).catch(() => box.textContent = '');
  }, 400);
}

// Form submit
document.getElementById('form-balop').addEventListener('submit', function(e) {
  e.preventDefault();
  const fd = new FormData(this);
  const btn = this.querySelector('[type=submit]');
  const msg = document.getElementById('balop-msg');
  btn.disabled = true;
  fetch('balance_ops', { method: 'POST', body: fd })
    .then(r => r.json()).then(r => {
      msg.style.display = 'block';
      msg.className = r.ok ? 'alert alert-success' : 'alert alert-danger';
      msg.innerHTML = (r.ok ? '✔ ' : '✘ ') + r.msg;
      btn.disabled = false;
      if (r.ok) setTimeout(() => location.reload(), 1500);
    }).catch(e => { btn.disabled = false; msg.style.display='block'; msg.className='alert alert-danger'; msg.textContent='Error: '+e.message; });
});
</script>

<!-- ══════════════════════════════════════════════════════
     MT5 Data Lookup
     ════════════════════════════════════════════════════ -->
<div class="card" style="margin-top:20px" id="mt5-lookup-card">
  <div class="card-header" style="padding:14px 18px 0;border-bottom:none">
    <h2 style="font-size:15px;font-weight:700;margin:0">
      <i class="fa-solid fa-magnifying-glass-chart" style="color:var(--info,#38bdf8);margin-right:6px"></i>
      MT5 Data Lookup
      <span class="badge badge-info" style="font-size:10px;margin-left:6px;vertical-align:middle">Live MT5</span>
    </h2>
    <p style="font-size:12px;color:var(--muted);margin:4px 0 14px">
      Retrieve deposits, withdrawals, bonus, balance, equity and lots for one or multiple MT5 accounts within a date range.
      Paste account numbers comma-separated for a bulk report.
    </p>
  </div>

  <!-- Input row -->
  <div style="padding:0 18px 14px">
    <div class="form-group">
      <label class="form-label">MT5 Account Number(s) <small style="font-weight:400;color:var(--muted)">— one or many, comma / space / newline separated (max 1000)</small></label>
      <textarea id="mt5lu-logins" class="form-control" rows="3"
                placeholder="e.g.  100001, 100002, 100003"
                style="resize:vertical;font-family:monospace;font-size:13px"></textarea>
      <div id="mt5lu-count" style="font-size:11px;color:var(--muted);margin-top:6px;display:none">
        Detected: <strong id="mt5lu-count-val">0</strong> unique accounts
      </div>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
      <div class="form-group" style="margin:0;min-width:150px">
        <label class="form-label">Date From</label>
        <input type="date" id="mt5lu-from" class="form-control" value="<?= date('Y-m-01') ?>">
      </div>
      <div class="form-group" style="margin:0;min-width:150px">
        <label class="form-label">Date To</label>
        <input type="date" id="mt5lu-to" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div style="display:flex;gap:8px;padding-bottom:1px">
        <button type="button" class="btn btn-primary" id="mt5lu-fetch-btn" onclick="mt5LuFetch(false)">
          <i class="fa-solid fa-magnifying-glass"></i> Fetch Data
        </button>
        <button type="button" class="btn btn-outline" id="mt5lu-dl-xlsx" onclick="mt5LuFetch('xlsx')" disabled title="Download Excel (XLSX)">
          <i class="fa-solid fa-file-excel"></i> XLSX
        </button>
        <button type="button" class="btn btn-outline" id="mt5lu-dl-pdf" onclick="mt5LuFetch('pdf')" disabled title="Print / Save as PDF">
          <i class="fa-solid fa-file-pdf"></i> PDF
        </button>
        <button type="button" class="btn btn-outline" id="mt5lu-dl-csv" onclick="mt5LuFetch('csv')" disabled title="Download CSV">
          <i class="fa-solid fa-file-csv"></i> CSV
        </button>
        <select id="mt5lu-theme" class="form-control" style="width:120px;font-size:13px">
          <option value="dark">🌙 Dark Theme</option>
          <option value="light">☀️ Light Theme</option>
        </select>
      </div>
    </div>

    <!-- Quick-range shortcuts -->
    <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <span style="font-size:11px;color:var(--muted)">Quick:</span>
      <?php
      $mt5lu_ranges = [
        'Today'        => [date('Y-m-d'), date('Y-m-d')],
        'This Month'   => [date('Y-m-01'), date('Y-m-d')],
        'Last Month'   => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
        'Last 7 Days'  => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')],
        'Last 30 Days' => [date('Y-m-d', strtotime('-29 days')), date('Y-m-d')],
        'This Year'    => [date('Y-01-01'), date('Y-m-d')],
      ];
      foreach ($mt5lu_ranges as $rl => [$rf, $rt]): ?>
      <button type="button" class="btn btn-xs btn-outline"
              onclick="document.getElementById('mt5lu-from').value='<?= $rf ?>';document.getElementById('mt5lu-to').value='<?= $rt ?>'">
        <?= e($rl) ?>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Spinner -->
  <div id="mt5lu-status" style="display:none;padding:10px 18px;font-size:13px;color:var(--muted);gap:8px;align-items:center">
    <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--info,#38bdf8)"></i>
    <span id="mt5lu-status-text">Fetching from MT5…</span>
  </div>

  <!-- Results -->
  <div id="mt5lu-results" style="display:none;padding:0 18px 18px">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;flex-wrap:wrap;gap:8px">
      <div id="mt5lu-summary" style="font-size:13px;color:var(--muted)"></div>
      <div style="display:flex;gap:7px;flex-wrap:wrap">
        <button type="button" class="btn btn-outline" onclick="mt5LuFetch('xlsx')" title="Download Excel">
          <i class="fa-solid fa-file-excel"></i> XLSX
        </button>
        <button type="button" class="btn btn-outline" onclick="mt5LuFetch('pdf')" title="Print / Save as PDF">
          <i class="fa-solid fa-file-pdf"></i> PDF
        </button>
        <button type="button" class="btn btn-outline" onclick="mt5LuFetch('csv')" title="Download CSV">
          <i class="fa-solid fa-file-csv"></i> CSV
        </button>
      </div>
    </div>

    <!-- Totals tiles -->
    <div id="mt5lu-totals" class="stats-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr));margin-bottom:14px"></div>

    <!-- Table -->
    <div class="table-wrap">
      <table class="data-table" id="mt5lu-table" style="min-width:860px">
        <thead>
          <tr>
            <th>MT5 Login</th><th>Name</th><th>Group</th>
            <th class="text-right">Balance</th><th class="text-right">Equity</th>
            <th class="text-right">Deposits</th><th class="text-right">Withdrawals</th>
            <th class="text-right">Bonus</th><th class="text-right">Lots</th>
            <th class="text-right">Trades</th><th>Status</th>
          </tr>
        </thead>
        <tbody id="mt5lu-tbody"></tbody>
      </table>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  'use strict';
  function fmt(n){if(n===null||n===undefined||n==='')return '<span class="text-muted">—</span>';return '$'+parseFloat(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});}
  function fmtLots(n){if(n===null||n===undefined)return '<span class="text-muted">—</span>';return parseFloat(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});}
  function fmtNum(n){return parseInt(n||0).toLocaleString();}

  // Live account counter
  const loginsEl = document.getElementById('mt5lu-logins');
  if (loginsEl) {
    loginsEl.addEventListener('input', function(){
      const logins = this.value.trim();
      if (!logins) {
        document.getElementById('mt5lu-count').style.display = 'none';
        return;
      }
      const loginsArr = logins.split(/[\s,;]+/).filter(l => l && !isNaN(l));
      const unique = [...new Set(loginsArr)];
      document.getElementById('mt5lu-count-val').textContent = unique.length;
      document.getElementById('mt5lu-count').style.display = 'block';
    });
  }

  // Split array into chunks
  function chunkArray(arr, size) {
    const chunks = [];
    for (let i = 0; i < arr.length; i += size) chunks.push(arr.slice(i, i + size));
    return chunks;
  }

  window.mt5LuFetch = function(format){
    const logins   = document.getElementById('mt5lu-logins').value.trim();
    const dateFrom = document.getElementById('mt5lu-from').value;
    const dateTo   = document.getElementById('mt5lu-to').value;
    if(!logins){alert('Please enter at least one MT5 account number.');return;}
    if(!dateFrom||!dateTo){alert('Please select a date range.');return;}
    
    // Parse and validate account count
    const loginsArr = logins.split(/[\s,;]+/).filter(l => l && !isNaN(l));
    const unique = [...new Set(loginsArr)];
    if(unique.length === 0){alert('No valid MT5 accounts found.');return;}
    if(unique.length > 1000){alert('Maximum 1000 accounts at a time. You have: '+unique.length);return;}

    if(format && format !== false){
      const form = document.createElement('form');
      form.method='POST'; form.action='/ajax_mt5_lookup'; form.target='_blank';
      const theme = document.getElementById('mt5lu-theme').value;
      [['logins',logins],['date_from',dateFrom],['date_to',dateTo],['format',format],['theme',theme]].forEach(([k,v])=>{
        const i=document.createElement('input');i.type='hidden';i.name=k;i.value=v;form.appendChild(i);
      });
      document.body.appendChild(form); form.submit(); document.body.removeChild(form);
      return;
    }

    const btn    = document.getElementById('mt5lu-fetch-btn');
    const dlBtns = ['mt5lu-dl-xlsx','mt5lu-dl-pdf','mt5lu-dl-csv'].map(id=>document.getElementById(id));
    const status = document.getElementById('mt5lu-status');
    const results= document.getElementById('mt5lu-results');
    btn.disabled=true; dlBtns.forEach(b=>b&&(b.disabled=true));
    status.style.display='flex'; results.style.display='none';

    const BATCH_SIZE = 25;
    const chunks = chunkArray(unique, BATCH_SIZE);
    const statusText = document.getElementById('mt5lu-status-text');
    const theme = document.getElementById('mt5lu-theme').value;
    let allResults = [];
    let batchDone = 0;

    async function processBatches() {
      for (let i = 0; i < chunks.length; i++) {
        statusText.textContent = 'Fetching from MT5… batch ' + (i+1) + '/' + chunks.length +
          ' (' + allResults.length + '/' + unique.length + ' accounts done)';

        const batchLogins = chunks[i].join(',');
        const resp = await fetch('/ajax_mt5_lookup', {
          method: 'POST',
          headers: {'Content-Type': 'application/x-www-form-urlencoded'},
          body: new URLSearchParams({logins: batchLogins, date_from: dateFrom, date_to: dateTo, theme: theme}).toString()
        });

        const text = await resp.text();
        let data;
        try { data = JSON.parse(text); } catch(e) {
          throw new Error('Batch ' + (i+1) + ' returned invalid response (server timeout or error)');
        }

        if (!data.success) {
          throw new Error('Batch ' + (i+1) + ': ' + (data.error || 'Unknown error'));
        }

        allResults = allResults.concat(data.results || []);
        batchDone++;
      }
    }

    processBatches().then(() => {
      btn.disabled=false; status.style.display='none';
      renderResults({
        success: true,
        date_from: dateFrom,
        date_to: dateTo,
        results: allResults
      });
      dlBtns.forEach(b=>b&&(b.disabled=false));
    }).catch(e => {
      btn.disabled=false; status.style.display='none';
      // If we have partial results, show them
      if (allResults.length > 0) {
        renderResults({
          success: true,
          date_from: dateFrom,
          date_to: dateTo,
          results: allResults
        });
        dlBtns.forEach(b=>b&&(b.disabled=false));
        alert('Partial results: ' + allResults.length + '/' + unique.length + ' accounts loaded.\n\n' + e.message);
      } else {
        alert('Request failed: ' + e.message);
      }
    });
  };

  function renderResults(data){
    const rows=data.results||[];
    const results=document.getElementById('mt5lu-results');
    const tbody  =document.getElementById('mt5lu-tbody');
    const summary=document.getElementById('mt5lu-summary');
    const totelsEl=document.getElementById('mt5lu-totals');

    let totDep=0,totWd=0,totBon=0,totBal=0,totEq=0,totLots=0,errCount=0;
    rows.forEach(r=>{
      totDep +=r.deposits||0; totWd+=r.withdrawals||0; totBon+=r.bonus||0;
      totBal +=r.balance||0;  totEq+=r.equity||0;     totLots+=r.lots||0;
      if(!r.account_ok||!r.deals_ok) errCount++;
    });

    summary.innerHTML='<strong>'+rows.length+'</strong> account'+(rows.length!==1?'s':'')+
      ' &nbsp;·&nbsp; <strong>'+data.date_from+'</strong> → <strong>'+data.date_to+'</strong>'+
      (errCount?' &nbsp;·&nbsp;<span class="text-red"><i class="fa-solid fa-triangle-exclamation"></i> '+errCount+' error(s)</span>':'');

    const tiles=[
      {label:'Total Balance',    v:totBal,  color:'var(--blue,#6c8cff)',  icon:'fa-wallet'},
      {label:'Total Equity',     v:totEq,   color:'var(--green,#34d399)', icon:'fa-chart-line'},
      {label:'Total Deposits',   v:totDep,  color:'var(--green,#34d399)', icon:'fa-arrow-down'},
      {label:'Total Withdrawals',v:totWd,   color:'var(--red,#f87171)',   icon:'fa-arrow-up'},
      {label:'Total Bonus',      v:totBon,  color:'var(--yellow,#fbbf24)',icon:'fa-gift'},
      {label:'Total Lots',       v:null, raw:fmtLots(totLots)+' lots',color:'var(--purple,#a78bfa)',icon:'fa-chart-bar'},
    ];
    totelsEl.innerHTML=tiles.map(t=>
      '<div class="stat-card"><div class="val" style="color:'+t.color+';font-size:20px">'+
        (t.raw||fmt(t.v))+'</div><div class="lbl"><i class="fa-solid '+t.icon+'" style="color:'+t.color+';margin-right:4px"></i>'+t.label+'</div></div>'
    ).join('');

    tbody.innerHTML=rows.map(r=>{
      const hasErr=!r.account_ok||!r.deals_ok;
      const st=hasErr
        ?'<span class="badge badge-red" title="'+(r.error||'').replace(/"/g,"'")+'"><i class="fa-solid fa-triangle-exclamation"></i> Error</span>'
        :'<span class="badge badge-green"><i class="fa-solid fa-check"></i> OK</span>';
      return '<tr>'+'<td><code>'+r.login+'</code></td>'+
        '<td class="fw-600" style="max-width:160px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+
          (r.name||'<span class="text-muted">—</span>')+'</td>'+
        '<td class="text-xs text-muted" style="max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">'+
          (r.group||'—')+'</td>'+
        '<td class="text-right fw-600">'+fmt(r.balance)+'</td>'+
        '<td class="text-right fw-600" style="color:'+(r.equity>=r.balance?'var(--green,#34d399)':'var(--red,#f87171)')+'">'+fmt(r.equity)+'</td>'+
        '<td class="text-right text-green">'+fmt(r.deposits)+'</td>'+
        '<td class="text-right text-red">'+fmt(r.withdrawals)+'</td>'+
        '<td class="text-right" style="color:var(--yellow,#fbbf24)">'+fmt(r.bonus)+'</td>'+
        '<td class="text-right" style="color:var(--purple,#a78bfa);font-weight:600">'+fmtLots(r.lots)+'</td>'+
        '<td class="text-right text-muted text-xs">'+fmtNum(r.trade_count)+'</td>'+
        '<td>'+st+'</td></tr>';
    }).join('');

    results.style.display='block';
  }
})();
</script>

<!-- ━━━━ MT5 History Manager ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━ -->
<div class="card" id="mt5hm-card" style="margin-top:24px">
  <div class="card-header">
    <div>
      <h3 class="card-title"><i class="fa-solid fa-trash-can" style="color:var(--red,#f87171);margin-right:8px"></i>MT5 History Manager</h3>
      <p class="card-subtitle">Browse deal history directly from your MT5 server and permanently delete selected deals.</p>
    </div>
  </div>
  <div style="padding:16px 18px 0">
    <!-- Filter form -->
    <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end">
      <div>
        <label class="form-label">MT5 Login</label>
        <input type="number" id="mt5hm-login" class="form-control" placeholder="e.g. 100042" style="width:140px">
      </div>
      <div>
        <label class="form-label">Date From</label>
        <input type="date" id="mt5hm-from" class="form-control" value="<?= date('Y-m-01') ?>">
      </div>
      <div>
        <label class="form-label">Date To</label>
        <input type="date" id="mt5hm-to" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div>
        <label class="form-label">Type</label>
        <select id="mt5hm-type" class="form-control" style="width:160px">
          <option value="all">All Types</option>
          <option value="deposit">Deposits</option>
          <option value="withdrawal">Withdrawals</option>
          <option value="bonus">Bonus</option>
          <option value="credit">Credit</option>
          <option value="correction">Corrections</option>
          <option value="trade">Trades</option>
        </select>
      </div>
      <button type="button" class="btn btn-primary" id="mt5hm-search-btn" onclick="mt5HmSearch()">
        <i class="fa-solid fa-magnifying-glass"></i> Search
      </button>
    </div>
    <!-- Quick ranges -->
    <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <span style="font-size:11px;color:var(--muted)">Quick:</span>
      <?php foreach ($mt5lu_ranges as $rl => [$rf, $rt]): ?>
      <button type="button" class="btn btn-xs btn-outline"
              onclick="document.getElementById('mt5hm-from').value='<?= $rf ?>';document.getElementById('mt5hm-to').value='<?= $rt ?>'">
        <?= e($rl) ?>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Status -->
  <div id="mt5hm-status" style="display:none;padding:10px 18px;font-size:13px;color:var(--muted);display:none;gap:8px;align-items:center">
    <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--info,#38bdf8)"></i>
    <span id="mt5hm-status-text">Fetching deals…</span>
  </div>

  <!-- Results -->
  <div id="mt5hm-results" style="display:none;padding:16px 18px 18px">

    <!-- Toolbar -->
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px">
      <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;user-select:none">
        <input type="checkbox" id="mt5hm-select-all" onchange="mt5HmToggleAll(this.checked)" style="cursor:pointer">
        <span>Select all</span>
      </label>
      <span id="mt5hm-sel-count" style="font-size:12px;color:var(--muted)">0 selected</span>
      <span style="flex:1"></span>
      <button type="button" class="btn btn-danger" id="mt5hm-delete-btn" onclick="mt5HmDeleteSelected()" disabled>
        <i class="fa-solid fa-trash-can"></i> Delete from MT5
      </button>
    </div>

    <!-- Note -->
    <div style="background:rgba(248,113,113,.08);border:1px solid rgba(248,113,113,.2);border-radius:8px;padding:10px 14px;font-size:12px;color:var(--muted);margin-bottom:12px">
      <i class="fa-solid fa-triangle-exclamation" style="color:var(--red,#f87171);margin-right:6px"></i>
      <strong style="color:var(--fg,#c9d1d9)">Warning:</strong>
      Deleting deals from the MT5 server is <strong>permanent and irreversible</strong>. The deal will be completely removed from MT5 account history.
    </div>

    <div id="mt5hm-summary" style="font-size:13px;color:var(--muted);margin-bottom:10px"></div>

    <div class="table-wrap">
      <table class="data-table" id="mt5hm-table">
        <thead>
          <tr>
            <th style="width:30px"></th>
            <th>Deal #</th>
            <th>Type</th>
            <th>Date/Time</th>
            <th>Symbol</th>
            <th class="text-right">Amount / P&L</th>
            <th class="text-right">Volume</th>
            <th>Swap</th>
            <th>Commission</th>
            <th>Comment</th>
          </tr>
        </thead>
        <tbody id="mt5hm-tbody"></tbody>
      </table>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  'use strict';

  let hmDeals = [];
  // csrf is provided by the outer <script> block: const csrf = <?= json_encode(csrf_token()) ?>;

  function fmtAmt(v){ return v === null ? '—' : (v >= 0 ? '+' : '') + parseFloat(v).toLocaleString(undefined, {minimumFractionDigits:2,maximumFractionDigits:2}); }
  function fmtVol(v){ return v > 0 ? parseFloat(v).toFixed(2) : ''; }

  window.mt5HmSearch = function() {
    const login    = document.getElementById('mt5hm-login').value.trim();
    const dateFrom = document.getElementById('mt5hm-from').value;
    const dateTo   = document.getElementById('mt5hm-to').value;
    const type     = document.getElementById('mt5hm-type').value;
    if (!login) { alert('Please enter an MT5 login number.'); return; }
    if (!dateFrom || !dateTo) { alert('Please select a date range.'); return; }

    const statusEl = document.getElementById('mt5hm-status');
    const resultsEl = document.getElementById('mt5hm-results');
    const btn = document.getElementById('mt5hm-search-btn');
    btn.disabled = true;
    statusEl.style.display = 'flex';
    resultsEl.style.display = 'none';
    document.getElementById('mt5hm-status-text').textContent = 'Fetching deals from MT5…';

    const body = new URLSearchParams({
      action: 'fetch', _csrf: csrf,
      mt5_login: login, date_from: dateFrom, date_to: dateTo, type_filter: type
    });

    fetch('/ajax_mt5_history_delete', { method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: body.toString() })
      .then(r => r.json())
      .then(data => {
        btn.disabled = false; statusEl.style.display = 'none';
        if (!data.success) {
          let errMsg = 'Error: ' + (data.error || 'Unknown error');
          if (data.raw_response) errMsg += '\n\nRaw API: ' + JSON.stringify(data.raw_response);
          alert(errMsg);
          return;
        }
        hmDeals = data.deals || [];
        renderHmTable(data);
      })
      .catch(e => { btn.disabled = false; statusEl.style.display = 'none'; alert('Request failed: ' + e.message); });
  };

  function renderHmTable(data) {
    const tbody   = document.getElementById('mt5hm-tbody');
    const results = document.getElementById('mt5hm-results');
    const summary = document.getElementById('mt5hm-summary');
    document.getElementById('mt5hm-select-all').checked = false;
    document.getElementById('mt5hm-sel-count').textContent = '0 selected';
    document.getElementById('mt5hm-delete-btn').disabled = true;

    const rawInfo = (data.raw_count !== undefined && data.raw_count !== data.count) ? ' ('+data.raw_count+' from MT5, '+data.count+' after filter)' : ' ('+data.count+' deals)';
    const mtMsg = data.mt5_message ? '  ·  MT5: ' + data.mt5_message : '';
    summary.textContent = 'MT5 #' + data.mt5_login + '  ·  ' + data.date_from + ' → ' + data.date_to + rawInfo + mtMsg;

    const catColors = {
      deposit:    'var(--green,#34d399)',
      withdrawal: 'var(--red,#f87171)',
      bonus:      'var(--yellow,#fbbf24)',
      credit:     'var(--blue,#6c8cff)',
      correction: 'var(--orange,#fb923c)',
      trade:      'var(--muted)',
      other:      'var(--muted)',
    };

    if (data.count === 0) {
      const hint = (data.raw_count > 0)
        ? 'MT5 returned ' + data.raw_count + ' deal(s) but all were filtered out. Try "All Types" or widen the date range.'
        : 'No deals found on the MT5 server for this login and date range.';
      tbody.innerHTML = '<tr><td colspan="10" class="text-center text-muted" style="padding:24px">' + hint + '</td></tr>';
      results.style.display = 'block';
      return;
    }

    tbody.innerHTML = hmDeals.map((d, i) => {
      const col = catColors[d.category] || 'var(--muted)';
      const amtVal = d.action >= 2 ? d.profit : (d.profit !== 0 ? d.profit : null);
      const swapStr = d.swap ? fmtAmt(d.swap) : '';
      const commStr = d.commission ? fmtAmt(d.commission) : '';
      return '<tr data-idx="'+i+'">' +
        '<td><input type="checkbox" class="mt5hm-chk" data-idx="'+i+'" onchange="mt5HmUpdateSel()" style="cursor:pointer"></td>' +
        '<td><code style="font-size:11px">'+d.deal_id+'</code></td>' +
        '<td><span style="color:'+col+';font-weight:700;font-size:11px">'+d.label+'</span></td>' +
        '<td class="text-xs text-muted">'+( d.time ? d.time.replace('T',' ').substring(0,19) : '—' )+'</td>' +
        '<td class="text-xs text-muted">'+( d.symbol || '—' )+'</td>' +
        '<td class="text-right fw-600" style="color:'+col+'">'+(amtVal!==null?fmtAmt(amtVal):'—')+'</td>' +
        '<td class="text-right text-xs text-muted">'+( d.volume > 0 ? fmtVol(d.volume) : '' )+'</td>' +
        '<td class="text-right text-xs text-muted">'+swapStr+'</td>' +
        '<td class="text-right text-xs text-muted">'+commStr+'</td>' +
        '<td class="text-xs text-muted" style="max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="'+d.comment.replace(/"/g,"'")+'">'+
          (d.comment || '<em>—</em>')+'</td>' +
        '</tr>';
    }).join('');

    results.style.display = 'block';
  }

  window.mt5HmToggleAll = function(checked) {
    document.querySelectorAll('.mt5hm-chk').forEach(c => c.checked = checked);
    mt5HmUpdateSel();
  };

  window.mt5HmUpdateSel = function() {
    const all  = document.querySelectorAll('.mt5hm-chk');
    const sel  = document.querySelectorAll('.mt5hm-chk:checked');
    const sa   = document.getElementById('mt5hm-select-all');
    sa.checked       = sel.length === all.length && all.length > 0;
    sa.indeterminate = sel.length > 0 && sel.length < all.length;
    document.getElementById('mt5hm-sel-count').textContent = sel.length + ' selected';
    document.getElementById('mt5hm-delete-btn').disabled = sel.length === 0;
  };

  window.mt5HmDeleteSelected = function() {
    const checked = document.querySelectorAll('.mt5hm-chk:checked');
    if (checked.length === 0) { alert('Select at least one deal.'); return; }

    if (!confirm(
      '⚠ DELETE ' + checked.length + ' deal(s) from MT5 history?\n\n' +
      'For each deleted balance deal, a counter-correction will be posted automatically to fix the MT5 account balance.\n\n' +
      'This action CANNOT be undone.'
    )) return;

    const selected = [];
    checked.forEach(c => {
      const d = hmDeals[parseInt(c.dataset.idx)];
      if (d) selected.push(d);
    });

    const btn = document.getElementById('mt5hm-delete-btn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Deleting…';

    const body = new URLSearchParams({
      action: 'delete', _csrf: csrf,
      mt5_login: document.getElementById('mt5hm-login').value.trim(),
      deals: JSON.stringify(selected),
    });

    fetch('/ajax_mt5_history_delete', { method: 'POST', headers: {'Content-Type': 'application/x-www-form-urlencoded'}, body: body.toString() })
      .then(r => r.json())
      .then(data => {
        btn.innerHTML = '<i class="fa-solid fa-trash-can"></i> Delete from MT5';
        if (!data.success) { btn.disabled = false; alert('Error: ' + (data.error || 'Unknown')); return; }

        let msg = '✓ Deleted from MT5: ' + data.deleted + ' / ' + data.total;
        if (data.failed > 0) msg += '\nFailed: ' + data.failed;

        if (data.corrections_count > 0) {
          msg += '\n\nBalance corrections posted: ' + data.corrections_count;
          data.balance_corrections.forEach(c => {
            const sign = c.correction > 0 ? '+' : '';
            msg += '\n  Deal #' + c.deal_id + ' (' + c.label + '): ' + sign + parseFloat(c.correction).toFixed(2);
          });
        }

        if (data.errors && data.errors.length > 0) msg += '\n\nErrors:\n' + data.errors.join('\n');
        alert(msg);

        btn.disabled = false;
        mt5HmSearch();
      })
      .catch(e => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-trash-can"></i> Delete from MT5';
        alert('Request failed: ' + e.message);
      });
  };

})();
</script>


<!-- ━━━━ Profit Finder & Deduction Tool ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━ -->
<div class="card" id="pdt-card" style="margin-top:24px">
  <div class="card-header">
    <div>
      <h3 class="card-title">
        <i class="fa-solid fa-chart-line-down" style="color:var(--red,#f87171);margin-right:8px"></i>
        Profit Finder &amp; Deduction
        <span class="badge badge-warning" style="font-size:10px;margin-left:6px;vertical-align:middle">Live MT5</span>
      </h3>
      <p class="card-subtitle">
        Find trading profit for one or multiple MT5 accounts within a date range, then deduct a custom amount — all at once or per account.
      </p>
    </div>
  </div>

  <div style="padding:16px 18px 0">
    <!-- Account numbers -->
    <div class="form-group">
      <label class="form-label">
        MT5 Account Number(s)
        <small style="font-weight:400;color:var(--muted)">— comma, space, or newline separated (max 1000)</small>
      </label>
      <textarea id="pdt-logins" class="form-control" rows="3"
                placeholder="e.g.  100001, 100002  or  100001 100002"
                style="resize:vertical;font-family:monospace;font-size:13px"></textarea>
      <div id="pdt-count" style="font-size:11px;color:var(--muted);margin-top:5px;display:none">
        Detected: <strong id="pdt-count-val">0</strong> unique accounts
      </div>
    </div>

    <!-- Date range -->
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px">
      <div class="form-group" style="margin:0;min-width:150px">
        <label class="form-label">Date From</label>
        <input type="date" id="pdt-from" class="form-control" value="<?= date('Y-m-01') ?>">
      </div>
      <div class="form-group" style="margin:0;min-width:150px">
        <label class="form-label">Date To</label>
        <input type="date" id="pdt-to" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div style="padding-bottom:1px">
        <button type="button" class="btn btn-primary" id="pdt-fetch-btn" onclick="pdtFetch()">
          <i class="fa-solid fa-magnifying-glass-chart"></i> Find Profit
        </button>
      </div>
    </div>

    <!-- Quick ranges -->
    <div style="margin-bottom:14px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <span style="font-size:11px;color:var(--muted)">Quick:</span>
      <?php foreach ($mt5lu_ranges as $rl => [$rf, $rt]): ?>
      <button type="button" class="btn btn-xs btn-outline"
              onclick="document.getElementById('pdt-from').value='<?= $rf ?>';document.getElementById('pdt-to').value='<?= $rt ?>'">
        <?= e($rl) ?>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Spinner -->
  <div id="pdt-status" style="display:none;padding:10px 18px;font-size:13px;color:var(--muted);gap:8px;align-items:center">
    <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--red,#f87171)"></i>
    <span id="pdt-status-text">Fetching profit data…</span>
  </div>

  <!-- Results -->
  <div id="pdt-results" style="display:none;padding:0 18px 18px">

    <!-- Summary tiles -->
    <div id="pdt-tiles" class="stats-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr));margin-bottom:14px"></div>

    <!-- "Set all deduct" toolbar -->
    <div id="pdt-toolbar" style="background:rgba(255,255,255,.03);border:1px solid var(--bor,#21262d);border-radius:8px;padding:12px 14px;margin-bottom:4px">
      <label class="form-label" style="font-size:12px;margin-bottom:10px;display:block">Bulk-set deduct amounts for ALL accounts</label>

      <div style="display:flex;flex-direction:column;gap:10px">

        <!-- Row 1: Fixed amount -->
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <span style="font-size:12px;color:var(--muted);min-width:110px"><i class="fa-solid fa-dollar-sign" style="color:var(--blue,#6c8cff);margin-right:4px"></i>Fixed amount:</span>
          <input type="number" id="pdt-setall-amount" class="form-control pdt-deduct-input"
                 min="0" step="0.01" placeholder="e.g. 50.00" style="width:120px">
          <button type="button" class="btn btn-outline btn-sm" onclick="pdtSetAll('fixed')">
            <i class="fa-solid fa-arrow-right-to-bracket"></i> Apply Fixed to All
          </button>
        </div>

        <!-- Row 2: Percentage of profit -->
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <span style="font-size:12px;color:var(--muted);min-width:110px"><i class="fa-solid fa-percent" style="color:var(--green,#34d399);margin-right:4px"></i>% of profit:</span>
          <input type="number" id="pdt-setall-pct" class="form-control pdt-deduct-input"
                 min="0" max="100" step="0.01" placeholder="e.g. 50" style="width:110px"
                 oninput="pdtLivePreviewPct(this.value)">
          <span style="font-size:12px;color:var(--muted)">%</span>
          <button type="button" class="btn btn-outline btn-sm" onclick="pdtSetAll('pct')" style="border-color:var(--green,#34d399);color:var(--green,#34d399)">
            <i class="fa-solid fa-percent"></i> Apply % of Profit to All
          </button>
          <button type="button" class="btn btn-outline btn-sm" onclick="pdtSetAll('full')" title="Deduct 100% of each account's profit">
            <i class="fa-solid fa-equals"></i> Full Profit (100%)
          </button>
        </div>

        <!-- Row 3: Totals + clear -->
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding-top:4px;border-top:1px solid var(--bor,#21262d)">
          <button type="button" class="btn btn-outline btn-sm" onclick="pdtSetAll('zero')">
            <i class="fa-solid fa-xmark"></i> Clear All
          </button>
          <span style="font-size:12px;color:var(--muted)">
            Total to deduct: <strong id="pdt-total-deduct" style="color:var(--red,#f87171)">$0.00</strong>
          </span>
          <span id="pdt-pct-preview" style="font-size:11px;color:var(--green,#34d399)"></span>
        </div>
      </div>
    </div>

    <!-- Deduction comment -->
    <div class="form-group" style="margin:12px 0 10px">
      <label class="form-label">Comment / Reference</label>
      <input type="text" id="pdt-comment" class="form-control" value="Profit deduction"
             placeholder="Admin comment for the withdrawal…" maxlength="200" style="max-width:420px">
    </div>

    <!-- Warning notice -->
    <div style="background:rgba(248,113,113,.08);border:1px solid rgba(248,113,113,.2);border-radius:8px;padding:10px 14px;font-size:12px;color:var(--muted);margin-bottom:12px">
      <i class="fa-solid fa-triangle-exclamation" style="color:var(--red,#f87171);margin-right:6px"></i>
      <strong style="color:var(--fg,#c9d1d9)">Warning:</strong>
      This will <strong>withdraw</strong> the entered amount from each MT5 account. Only accounts with a deduct amount &gt; 0 will be processed. This action is logged in the Balance Operations log.
    </div>

    <!-- Execute button -->
    <div style="margin-bottom:14px">
      <button type="button" class="btn btn-danger" id="pdt-execute-btn" onclick="pdtExecute()">
        <i class="fa-solid fa-bolt"></i> Execute Deductions
      </button>
      <span id="pdt-exec-info" style="font-size:12px;color:var(--muted);margin-left:10px"></span>
    </div>

    <!-- Per-account table -->
    <div class="table-wrap">
      <table class="data-table" id="pdt-table" style="min-width:700px">
        <thead>
          <tr>
            <th style="width:32px">
              <input type="checkbox" id="pdt-chk-all" onchange="pdtToggleAll(this.checked)" title="Select / deselect all" style="cursor:pointer">
            </th>
            <th>MT5 Login</th>
            <th>Name / Group</th>
            <th class="text-right">Balance</th>
            <th class="text-right">Equity</th>
            <th class="text-right" title="Sum of BUY/SELL deal profits in the selected date range">Trade Profit</th>
            <th class="text-right">Trades</th>
            <th class="text-right" style="min-width:130px">Deduct Amount</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody id="pdt-tbody"></tbody>
      </table>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  'use strict';
  let pdtData = []; // stores fetched rows

  // ── Live account counter ──────────────────────────────────────────────────
  const loginsEl = document.getElementById('pdt-logins');
  if (loginsEl) {
    loginsEl.addEventListener('input', function(){
      const v = this.value.trim();
      if (!v) { document.getElementById('pdt-count').style.display='none'; return; }
      const u = [...new Set(v.split(/[\s,;]+/).filter(l => l && !isNaN(l)))];
      document.getElementById('pdt-count-val').textContent = u.length;
      document.getElementById('pdt-count').style.display = 'block';
    });
  }

  // ── Format helpers ────────────────────────────────────────────────────────
  function fmtMoney(n){
    if(n===null||n===undefined)return '<span class="text-muted">—</span>';
    return '$'+parseFloat(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
  }
  function fmtPlain(n){ return n===null?'—':'$'+parseFloat(n).toFixed(2); }

  // ── Fetch profit ──────────────────────────────────────────────────────────
  window.pdtFetch = function(){
    const logins = document.getElementById('pdt-logins').value.trim();
    const df     = document.getElementById('pdt-from').value;
    const dt     = document.getElementById('pdt-to').value;
    if(!logins){alert('Please enter at least one MT5 account number.');return;}
    if(!df||!dt){alert('Please select a date range.');return;}

    const arr = [...new Set(logins.split(/[\s,;]+/).filter(l=>l&&!isNaN(l)))];
    if(!arr.length){alert('No valid MT5 account numbers found.');return;}
    if(arr.length>1000){alert('Maximum 1000 accounts per request. You entered: '+arr.length);return;}

    const btn    = document.getElementById('pdt-fetch-btn');
    const status = document.getElementById('pdt-status');
    const results= document.getElementById('pdt-results');
    btn.disabled=true; status.style.display='flex'; results.style.display='none';
    document.getElementById('pdt-status-text').textContent='Fetching profit data from MT5…';

    const body = new URLSearchParams({
      _ajax_profit:'1', action:'fetch_profit', _csrf: csrf,
      logins: logins, date_from: df, date_to: dt
    });

    fetch('balance_ops',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()})
      .then(r=>r.json())
      .then(data=>{
        btn.disabled=false; status.style.display='none';
        if(!data.ok){alert('Error: '+(data.msg||'Unknown error'));return;}
        pdtData = data.results||[];
        pdtRender(data.date_from, data.date_to);
      })
      .catch(e=>{btn.disabled=false;status.style.display='none';alert('Request failed: '+e.message);});
  };

  // ── Render results table ──────────────────────────────────────────────────
  function pdtRender(dateFrom, dateTo){
    const tbody   = document.getElementById('pdt-tbody');
    const results = document.getElementById('pdt-results');
    const tilesEl = document.getElementById('pdt-tiles');

    // totals
    let totBal=0,totEq=0,totProfit=0,totTrades=0,errCount=0;
    pdtData.forEach(r=>{
      totBal   += r.balance||0; totEq += r.equity||0;
      totProfit+= r.profit||0;  totTrades += r.trade_count||0;
      if(!r.account_ok||!r.deals_ok) errCount++;
    });

    tilesEl.innerHTML=[
      {label:'Accounts',      raw:pdtData.length,             color:'var(--blue,#6c8cff)',  icon:'fa-users'},
      {label:'Total Balance',  v:totBal,                       color:'var(--blue,#6c8cff)',  icon:'fa-wallet'},
      {label:'Total Equity',   v:totEq,                        color:'var(--green,#34d399)', icon:'fa-chart-line'},
      {label:'Total Profit',   v:totProfit, signed:true,       color: totProfit>=0?'var(--green,#34d399)':'var(--red,#f87171)', icon:'fa-sack-dollar'},
      {label:'Total Trades',   raw:totTrades.toLocaleString(), color:'var(--purple,#a78bfa)',icon:'fa-arrow-right-arrow-left'},
      {label:'Period',         raw:dateFrom+' → '+dateTo,      color:'var(--muted)',         icon:'fa-calendar-days'},
    ].map(t=>{
      const disp = t.raw!==undefined ? t.raw
        : (t.signed ? (t.v>=0?'+':'')+fmtPlain(t.v) : fmtPlain(t.v));
      return '<div class="stat-card"><div class="val" style="color:'+t.color+';font-size:18px">'+disp+'</div>'+
             '<div class="lbl"><i class="fa-solid '+t.icon+'" style="color:'+t.color+';margin-right:4px"></i>'+t.label+'</div></div>';
    }).join('');

    tbody.innerHTML = pdtData.map((r,i)=>{
      const profitClass = r.profit>0?'pdt-profit-pos': r.profit<0?'pdt-profit-neg':'pdt-profit-zero';
      const profitStr   = (r.profit>0?'+':'')+fmtPlain(r.profit);
      const errBadge    = (!r.account_ok||!r.deals_ok)
        ? '<div><span class="badge badge-red" style="font-size:10px" title="'+(r.error||'').replace(/"/g,"'")+'"><i class="fa-solid fa-triangle-exclamation"></i> Error</span></div>' : '';
      return `<tr data-idx="${i}">
        <td><input type="checkbox" class="pdt-chk" data-idx="${i}" checked onchange="pdtUpdateSel()" style="cursor:pointer"></td>
        <td><code>${r.login}</code></td>
        <td>
          <div style="font-weight:600;font-size:13px">${r.name||'<span class="text-muted">—</span>'}</div>
          <div style="font-size:11px;color:var(--muted)">${r.group||''}</div>
          ${errBadge}
        </td>
        <td class="text-right fw-600">${fmtMoney(r.balance)}</td>
        <td class="text-right fw-600" style="color:${(r.equity||0)>=(r.balance||0)?'var(--green,#34d399)':'var(--red,#f87171)'}">${fmtMoney(r.equity)}</td>
        <td class="text-right ${profitClass}">${profitStr}</td>
        <td class="text-right text-muted text-xs">${(r.trade_count||0).toLocaleString()}</td>
        <td class="text-right">
          <input type="number" class="form-control pdt-deduct-input pdt-row-amount"
                 data-idx="${i}" id="pdt-amount-${i}"
                 min="0" step="0.01" value=""
                 placeholder="0.00" oninput="pdtUpdateTotal()">
        </td>
        <td id="pdt-status-${i}"></td>
      </tr>`;
    }).join('');

    pdtUpdateSel();
    pdtUpdateTotal();
    results.style.display='block';
  }

  // ── Set all deduct amounts ────────────────────────────────────────────────
  window.pdtSetAll = function(mode){
    const fixedAmt = parseFloat(document.getElementById('pdt-setall-amount').value) || 0;
    const pct      = parseFloat(document.getElementById('pdt-setall-pct').value)    || 0;

    document.querySelectorAll('.pdt-row-amount').forEach(inp => {
      const idx = parseInt(inp.dataset.idx);
      const r   = pdtData[idx];

      if (mode === 'fixed') {
        // Apply the same fixed dollar amount to every account
        inp.value = fixedAmt > 0 ? fixedAmt.toFixed(2) : '';

      } else if (mode === 'pct') {
        // Compute pct% of THIS account's individual profit
        if (r && r.profit > 0 && pct > 0) {
          const deductAmt = parseFloat((r.profit * pct / 100).toFixed(2));
          inp.value = deductAmt > 0 ? deductAmt.toFixed(2) : '';
        } else {
          inp.value = '';
        }

      } else if (mode === 'full') {
        // 100% of each account's profit
        inp.value = (r && r.profit > 0) ? r.profit.toFixed(2) : '';

      } else if (mode === 'zero') {
        inp.value = '';
      }
    });

    // Update preview strip for pct mode
    const prevEl = document.getElementById('pdt-pct-preview');
    if (mode === 'pct' && pct > 0) {
      const positiveRows = pdtData.filter(r => r.profit > 0);
      const shown = positiveRows.slice(0, 4).map(r => {
        const d = parseFloat((r.profit * pct / 100).toFixed(2));
        return '<span title="Login #'+r.login+'">$'+r.profit.toFixed(2)+'×'+pct+'%=<strong>$'+d.toFixed(2)+'</strong></span>';
      });
      const more = positiveRows.length > 4 ? ' <em>+' + (positiveRows.length - 4) + ' more</em>' : '';
      prevEl.innerHTML = '<i class="fa-solid fa-check-circle"></i> Applied: ' + shown.join(' &nbsp;·&nbsp; ') + more;
    } else if (mode === 'zero') {
      prevEl.innerHTML = '';
    }

    pdtUpdateTotal();
  };

  // Live preview while typing in the % field (updates deduct column inline)
  window.pdtLivePreviewPct = function(val) {
    const pct = parseFloat(val) || 0;
    const prevEl = document.getElementById('pdt-pct-preview');
    if (!pdtData.length || pct <= 0) { prevEl.innerHTML = ''; return; }
    const positiveRows = pdtData.filter(r => r.profit > 0);
    if (!positiveRows.length) { prevEl.innerHTML = '<span style="color:var(--red,#f87171)">No accounts with positive profit found</span>'; return; }
    const shown = positiveRows.slice(0, 4).map(r => {
      const d = parseFloat((r.profit * pct / 100).toFixed(2));
      return '<span>$'+r.profit.toFixed(2)+'&times;'+pct+'%=<strong>$'+d.toFixed(2)+'</strong></span>';
    });
    const more = positiveRows.length > 4 ? ' +' + (positiveRows.length - 4) + ' more' : '';
    prevEl.innerHTML = '<i class="fa-solid fa-eye"></i> Preview: ' + shown.join(' · ') + more + ' &nbsp;— click <em>Apply % of Profit to All</em> to fill deduct column';
  };

  // ── Toggle all checkboxes ─────────────────────────────────────────────────
  window.pdtToggleAll = function(checked){
    document.querySelectorAll('.pdt-chk').forEach(c=>c.checked=checked);
    pdtUpdateSel();
  };

  window.pdtUpdateSel = function(){
    const all = document.querySelectorAll('.pdt-chk');
    const sel = document.querySelectorAll('.pdt-chk:checked');
    const sa  = document.getElementById('pdt-chk-all');
    if(sa){ sa.checked=sel.length===all.length&&all.length>0; sa.indeterminate=sel.length>0&&sel.length<all.length; }
  };

  // ── Update total deduct display ───────────────────────────────────────────
  window.pdtUpdateTotal = function(){
    let total=0;
    document.querySelectorAll('.pdt-chk:checked').forEach(chk=>{
      const idx = parseInt(chk.dataset.idx);
      const inp = document.getElementById('pdt-amount-'+idx);
      if(inp) total += parseFloat(inp.value)||0;
    });
    const el = document.getElementById('pdt-total-deduct');
    if(el) el.textContent = '$'+total.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
    const infoEl = document.getElementById('pdt-exec-info');
    const readyCount = document.querySelectorAll('.pdt-chk:checked').length;
    if(infoEl){ const withAmt=([...document.querySelectorAll('.pdt-chk:checked')].filter(c=>{const a=document.getElementById('pdt-amount-'+c.dataset.idx);return a&&parseFloat(a.value)>0;}).length);
      infoEl.textContent = `${readyCount} account(s) selected · ${withAmt} with amount > 0`; }
  };

  // ── Execute deductions ────────────────────────────────────────────────────
  window.pdtExecute = function(){
    const deductions=[];
    document.querySelectorAll('.pdt-chk:checked').forEach(chk=>{
      const idx = parseInt(chk.dataset.idx);
      const inp = document.getElementById('pdt-amount-'+idx);
      const amt = parseFloat(inp&&inp.value||0);
      if(amt>0&&pdtData[idx]) deductions.push({login:pdtData[idx].login,amount:amt});
    });
    if(!deductions.length){alert('No accounts with a deduct amount > 0 are selected.\n\nEnter an amount for at least one account.');return;}

    const total = deductions.reduce((s,d)=>s+d.amount,0);
    if(!confirm(
      `⚠ PROFIT DEDUCTION CONFIRMATION\n\n`+
      `You are about to withdraw from ${deductions.length} MT5 account(s).\n`+
      `Total amount to deduct: $${total.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})}\n\n`+
      `This will be recorded as a withdrawal in the Balance Operations log.\n\n`+
      `Proceed?`
    )) return;

    const comment = document.getElementById('pdt-comment').value.trim() || 'Profit deduction';
    const btn     = document.getElementById('pdt-execute-btn');
    btn.disabled  = true;
    btn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin"></i> Processing…';

    // clear old status cells
    pdtData.forEach((_,i)=>{ const s=document.getElementById('pdt-status-'+i); if(s) s.innerHTML=''; });

    const body = new URLSearchParams({
      _ajax_profit:'1', action:'deduct_profit', _csrf: csrf,
      deductions: JSON.stringify(deductions),
      comment: comment,
    });

    fetch('balance_ops',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()})
      .then(r=>r.json())
      .then(data=>{
        btn.disabled=false;
        btn.innerHTML='<i class="fa-solid fa-bolt"></i> Execute Deductions';
        if(!data.ok&&!data.results){alert('Error: '+(data.msg||'Unknown'));return;}

        // Mark status per row
        (data.results||[]).forEach(res=>{
          const rowIdx = pdtData.findIndex(r=>r.login===res.login);
          if(rowIdx<0) return;
          const cell = document.getElementById('pdt-status-'+rowIdx);
          if(!cell) return;
          cell.innerHTML = res.ok
            ? `<span class="pdt-result-ok" title="Deal ${res.deal_id}"><i class="fa-solid fa-check-circle"></i> Done&nbsp;<small>${res.msg||''}</small></span>`
            : `<span class="pdt-result-err" title="${(res.msg||'').replace(/"/g,"'")}"><i class="fa-solid fa-xmark-circle"></i> Failed</span>`;
        });

        // Summary alert
        let msg = `✓ Deductions complete!\n\n`+
          `Successful: ${data.success_count}\nFailed: ${data.failed_count}`;
        if(data.failed_count>0){
          const fails = (data.results||[]).filter(r=>!r.ok);
          msg += '\n\nFailed accounts:\n' + fails.map(r=>`  #${r.login}: ${r.msg}`).join('\n');
        }
        alert(msg);
        if(data.success_count>0){
          document.getElementById('pdt-exec-info').innerHTML =
            '<span class="pdt-result-ok"><i class="fa-solid fa-check"></i> '+
            data.success_count+' deduction(s) applied successfully</span>';
        }
      })
      .catch(e=>{ btn.disabled=false; btn.innerHTML='<i class="fa-solid fa-bolt"></i> Execute Deductions'; alert('Request failed: '+e.message); });
  };

})();
</script>

<!-- ━━━━ Daily Profit Snapshot ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━ -->
<div class="card" id="dps-card" style="margin-top:24px">
  <div class="card-header">
    <div>
      <h3 class="card-title">
        <i class="fa-solid fa-calendar-day" style="color:var(--green,#34d399);margin-right:8px"></i>
        Daily Profit Snapshot
        <span class="badge badge-info" style="font-size:10px;margin-left:6px;vertical-align:middle">Live MT5</span>
      </h3>
      <p class="card-subtitle">
        See the exact trading profit and profit % (relative to balance) for one or more MT5 accounts on a single date or date range.
      </p>
    </div>
  </div>

  <div style="padding:16px 18px 0">
    <div class="form-group">
      <label class="form-label">
        MT5 Account Number(s)
        <small style="font-weight:400;color:var(--muted)">— comma, space, or newline separated (max 1000)</small>
      </label>
      <textarea id="dps-logins" class="form-control" rows="2"
                placeholder="e.g.  100001, 100002  or  100001 100002"
                style="resize:vertical;font-family:monospace;font-size:13px"></textarea>
      <div id="dps-count" style="font-size:11px;color:var(--muted);margin-top:5px;display:none">
        Detected: <strong id="dps-count-val">0</strong> unique accounts
      </div>
    </div>

    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px">
      <div class="form-group" style="margin:0;min-width:150px">
        <label class="form-label">Date From</label>
        <input type="date" id="dps-from" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div class="form-group" style="margin:0;min-width:150px">
        <label class="form-label">Date To <small style="font-weight:400;color:var(--muted)">— same as From for a single day</small></label>
        <input type="date" id="dps-to" class="form-control" value="<?= date('Y-m-d') ?>">
      </div>
      <div style="padding-bottom:1px">
        <button type="button" class="btn btn-primary" id="dps-fetch-btn" onclick="dpsFetch()">
          <i class="fa-solid fa-magnifying-glass-chart"></i> Get Profit
        </button>
      </div>
    </div>

    <!-- Quick ranges -->
    <div style="margin-bottom:14px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
      <span style="font-size:11px;color:var(--muted)">Quick:</span>
      <button type="button" class="btn btn-xs btn-outline"
              onclick="document.getElementById('dps-from').value='<?= date('Y-m-d', strtotime('-1 day')) ?>';document.getElementById('dps-to').value='<?= date('Y-m-d', strtotime('-1 day')) ?>'">Yesterday</button>
      <?php foreach ($mt5lu_ranges as $rl => [$rf, $rt]): ?>
      <button type="button" class="btn btn-xs btn-outline"
              onclick="document.getElementById('dps-from').value='<?= $rf ?>';document.getElementById('dps-to').value='<?= $rt ?>'">
        <?= e($rl) ?>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Spinner -->
  <div id="dps-status" style="display:none;padding:10px 18px;font-size:13px;color:var(--muted);gap:8px;align-items:center">
    <i class="fa-solid fa-circle-notch fa-spin" style="color:var(--green,#34d399)"></i>
    <span id="dps-status-text">Fetching profit data…</span>
  </div>

  <!-- Results -->
  <div id="dps-results" style="display:none;padding:0 18px 18px">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;flex-wrap:wrap;gap:8px">
      <div id="dps-summary" style="font-size:13px;color:var(--muted)"></div>
      <div style="display:flex;gap:7px;flex-wrap:wrap;align-items:center">
        <button type="button" class="btn btn-outline" onclick="dpsDownload('xlsx')" title="Download Excel">
          <i class="fa-solid fa-file-excel"></i> XLSX
        </button>
        <button type="button" class="btn btn-outline" onclick="dpsDownload('pdf')" title="Print / Save as PDF">
          <i class="fa-solid fa-file-pdf"></i> PDF
        </button>
        <button type="button" class="btn btn-outline" onclick="dpsDownload('csv')" title="Download CSV">
          <i class="fa-solid fa-file-csv"></i> CSV
        </button>
        <select id="dps-theme" class="form-control" style="width:120px;font-size:13px">
          <option value="dark">🌙 Dark Theme</option>
          <option value="light">☀️ Light Theme</option>
        </select>
      </div>
    </div>

    <div id="dps-tiles" class="stats-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr));margin-bottom:14px"></div>

    <div class="table-wrap">
      <table class="data-table" id="dps-table" style="min-width:680px">
        <thead>
          <tr>
            <th>MT5 Login</th><th>Name / Group</th>
            <th class="text-right">Balance</th>
            <th class="text-right" title="Sum of BUY/SELL deal profits on the selected date">Profit</th>
            <th class="text-right" title="Profit as a percentage of account balance">Profit %</th>
            <th class="text-right">Trades</th><th>Status</th>
          </tr>
        </thead>
        <tbody id="dps-tbody"></tbody>
      </table>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  'use strict';
  let dpsData = [];

  const dpsLoginsEl = document.getElementById('dps-logins');
  if (dpsLoginsEl) {
    dpsLoginsEl.addEventListener('input', function(){
      const v = this.value.trim();
      if (!v) { document.getElementById('dps-count').style.display='none'; return; }
      const u = [...new Set(v.split(/[\s,;]+/).filter(l => l && !isNaN(l)))];
      document.getElementById('dps-count-val').textContent = u.length;
      document.getElementById('dps-count').style.display = 'block';
    });
  }

  function fmtMoney(n){
    if(n===null||n===undefined)return '<span class="text-muted">—</span>';
    return '$'+parseFloat(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
  }
  function fmtPlain(n){ return n===null?'—':'$'+parseFloat(n).toFixed(2); }
  function fmtPct(n){ return (n>0?'+':'')+n.toFixed(2)+'%'; }

  window.dpsFetch = function(){
    const logins = document.getElementById('dps-logins').value.trim();
    const df     = document.getElementById('dps-from').value;
    const dt     = document.getElementById('dps-to').value;
    if(!logins){alert('Please enter at least one MT5 account number.');return;}
    if(!df||!dt){alert('Please select a date range.');return;}

    const arr = [...new Set(logins.split(/[\s,;]+/).filter(l=>l&&!isNaN(l)))];
    if(!arr.length){alert('No valid MT5 account numbers found.');return;}
    if(arr.length>1000){alert('Maximum 1000 accounts per request. You entered: '+arr.length);return;}

    const btn    = document.getElementById('dps-fetch-btn');
    const status = document.getElementById('dps-status');
    const results= document.getElementById('dps-results');
    btn.disabled=true; status.style.display='flex'; results.style.display='none';
    document.getElementById('dps-status-text').textContent='Fetching profit data from MT5…';

    const body = new URLSearchParams({
      _ajax_profit:'1', action:'fetch_profit', _csrf: csrf,
      logins: logins, date_from: df, date_to: dt
    });

    fetch('balance_ops',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()})
      .then(r=>r.json())
      .then(data=>{
        btn.disabled=false; status.style.display='none';
        if(!data.ok){alert('Error: '+(data.msg||'Unknown error'));return;}
        dpsData = data.results||[];
        dpsRender(data.date_from, data.date_to);
      })
      .catch(e=>{btn.disabled=false;status.style.display='none';alert('Request failed: '+e.message);});
  };

  window.dpsDownload = function(format){
    const logins = document.getElementById('dps-logins').value.trim();
    const df     = document.getElementById('dps-from').value;
    const dt     = document.getElementById('dps-to').value;
    if(!logins){alert('Please enter at least one MT5 account number.');return;}
    if(!df||!dt){alert('Please select a date range.');return;}

    const theme = document.getElementById('dps-theme').value;
    const form  = document.createElement('form');
    form.method='POST'; form.action='/ajax_profit_report'; form.target='_blank';
    [['logins',logins],['date_from',df],['date_to',dt],['format',format],['theme',theme]].forEach(([k,v])=>{
      const i=document.createElement('input'); i.type='hidden'; i.name=k; i.value=v; form.appendChild(i);
    });
    document.body.appendChild(form); form.submit(); document.body.removeChild(form);
  };

  function dpsRender(dateFrom, dateTo){
    const tbody   = document.getElementById('dps-tbody');
    const results = document.getElementById('dps-results');
    const tilesEl = document.getElementById('dps-tiles');
    const summary = document.getElementById('dps-summary');
    const period  = dateFrom===dateTo ? dateFrom : (dateFrom+' → '+dateTo);

    let totBal=0,totProfit=0,totTrades=0,errCount=0;
    dpsData.forEach(r=>{
      totBal+=r.balance||0; totProfit+=r.profit||0; totTrades+=r.trade_count||0;
      if(!r.account_ok||!r.deals_ok) errCount++;
    });
    const totPct = totBal>0 ? (totProfit/totBal*100) : 0;

    summary.innerHTML='<strong>'+dpsData.length+'</strong> account'+(dpsData.length!==1?'s':'')+
      ' &nbsp;·&nbsp; <strong>'+period+'</strong>'+
      (errCount?' &nbsp;·&nbsp;<span class="text-red"><i class="fa-solid fa-triangle-exclamation"></i> '+errCount+' error(s)</span>':'');

    tilesEl.innerHTML=[
      {label:'Accounts',      raw:dpsData.length,                              color:'var(--blue,#6c8cff)',  icon:'fa-users'},
      {label:'Total Balance', v:totBal,                                        color:'var(--blue,#6c8cff)',  icon:'fa-wallet'},
      {label:'Total Profit',  v:totProfit, signed:true,                        color: totProfit>=0?'var(--green,#34d399)':'var(--red,#f87171)', icon:'fa-sack-dollar'},
      {label:'Profit %',      raw:(totPct>=0?'+':'')+totPct.toFixed(2)+'%',    color: totPct>=0?'var(--green,#34d399)':'var(--red,#f87171)',     icon:'fa-percent'},
      {label:'Period',        raw:period,                                      color:'var(--muted)',         icon:'fa-calendar-days'},
    ].map(t=>{
      const disp = t.raw!==undefined ? t.raw
        : (t.signed ? (t.v>=0?'+':'')+fmtPlain(t.v) : fmtPlain(t.v));
      return '<div class="stat-card"><div class="val" style="color:'+t.color+';font-size:18px">'+disp+'</div>'+
             '<div class="lbl"><i class="fa-solid '+t.icon+'" style="color:'+t.color+';margin-right:4px"></i>'+t.label+'</div></div>';
    }).join('');

    tbody.innerHTML = dpsData.map(r=>{
      const pct = (r.balance>0) ? (r.profit/r.balance*100) : null;
      const profitClass = r.profit>0?'pdt-profit-pos': r.profit<0?'pdt-profit-neg':'pdt-profit-zero';
      const pctClass    = pct===null ? 'pdt-profit-zero' : (pct>0?'pdt-profit-pos':pct<0?'pdt-profit-neg':'pdt-profit-zero');
      const profitStr   = (r.profit>0?'+':'')+fmtPlain(r.profit);
      const pctStr      = pct===null ? '—' : fmtPct(pct);
      const st = (!r.account_ok||!r.deals_ok)
        ? '<span class="badge badge-red" title="'+(r.error||'').replace(/"/g,"'")+'"><i class="fa-solid fa-triangle-exclamation"></i> Error</span>'
        : '<span class="badge badge-green"><i class="fa-solid fa-check"></i> OK</span>';
      return `<tr>
        <td><code>${r.login}</code></td>
        <td>
          <div style="font-weight:600;font-size:13px">${r.name||'<span class="text-muted">—</span>'}</div>
          <div style="font-size:11px;color:var(--muted)">${r.group||''}</div>
        </td>
        <td class="text-right fw-600">${fmtMoney(r.balance)}</td>
        <td class="text-right ${profitClass}">${profitStr}</td>
        <td class="text-right ${pctClass}">${pctStr}</td>
        <td class="text-right text-muted text-xs">${(r.trade_count||0).toLocaleString()}</td>
        <td>${st}</td>
      </tr>`;
    }).join('');

    results.style.display='block';
  }
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
