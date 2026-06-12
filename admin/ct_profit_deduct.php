<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('ct_profit_deduct');
// Demo: page visible in view-only mode

/* ── AJAX ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    if (isDemoMode()) { header('Content-Type: application/json'); echo json_encode(['ok'=>false,'demo_blocked'=>true,'msg'=>'View-only demo mode.']); exit; }
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'fetch_group') {
        $group   = trim($_POST['group'] ?? '');
        $from    = preg_replace('/[^0-9\-]/', '', $_POST['from'] ?? date('Y-m-01'));
        $to      = preg_replace('/[^0-9\-]/', '', $_POST['to']   ?? date('Y-m-d'));
        $r = apiGet("/api/profitfee/accounts?group=".urlencode($group)."&from={$from}&to={$to}");
        echo json_encode(['ok' => true, 'accounts' => $r['accounts'] ?? $r['data'] ?? []]);
        exit;
    }
    if ($act === 'deduct') {
        $logins  = json_decode($_POST['logins'] ?? '[]', true);
        $fee     = (float)($_POST['fee_percent'] ?? 0);
        $from    = $_POST['date_from'] ?? date('Y-m-01');
        $to      = $_POST['date_to']   ?? date('Y-m-d');
        $comment = trim($_POST['comment'] ?? 'Profit fee deduction');
        if (empty($logins) || $fee <= 0) { echo json_encode(['ok'=>false,'msg'=>'Select accounts and set fee %']); exit; }
        $r = apiPost('/api/profitfee/deduct', [
            'logins'     => array_map('intval', $logins),
            'feePercent' => $fee,
            'dateFrom'   => $from,
            'dateTo'     => $to,
            'comment'    => $comment,
        ]);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '',
            'results' => $r['results'] ?? []]);
        exit;
    }
    if ($act === 'reverse') {
        $r = apiPost('/api/profitfee/reverse/'.(int)($_POST['id'] ?? 0));
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'bulk_reverse') {
        $ids = json_decode($_POST['ids'] ?? '[]', true);
        $r   = apiPost('/api/profitfee/bulk-reverse', ['ids' => array_map('intval', $ids)]);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown']); exit;
}

/* ── Data ─────────────────────────────────────────────────────────────── */
$tab    = $_GET['tab'] ?? 'deduct';
$groups = apiGet('/api/profitfee/groups')['groups'] ?? apiGet('/api/profitfee/groups') ?? [];
if (!is_array($groups)) $groups = [];

$histRaw = apiGet('/api/profitfee/history?limit=300');
$history = $histRaw['deductions'] ?? $histRaw['data'] ?? (is_array($histRaw)&&!isset($histRaw['error'])?$histRaw:[]);
if (!is_array($history)) $history = [];

$pageTitle   = 'Profit Fee Deduction';
$pageSection = 'ct_profit_deduct';
ob_start(); ?>
<?php demoViewOnlyNotice(); ?>

<div class="toast-wrap" id="tw"></div>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-money-bill-transfer" style="color:var(--green)"></i> Profit Fee Deduction</h1>
    <div class="breadcrumb">Deduct a fee percentage from accounts based on trading profit in a date range</div>
  </div>
</div>

<div class="tabs">
  <a class="tab <?= $tab==='deduct'?'active':'' ?>"  href="?tab=deduct"><i class="fa-solid fa-coins"></i> Deduct</a>
  <a class="tab <?= $tab==='history'?'active':'' ?>" href="?tab=history"><i class="fa-solid fa-clock-rotate-left"></i> History (<?= count($history) ?>)</a>
</div>

<?php if ($tab === 'deduct'): ?>

<!-- Step 1: Filters -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i> Step 1 — Select Group & Period</h2></div>
  <div class="form-row">
    <div class="form-group">
      <label>MT5 Group *</label>
      <select id="selGroup" class="form-control">
        <option value="">— select a group —</option>
        <?php foreach ($groups as $g): ?>
        <option value="<?= e(is_string($g)?$g:($g['name']??$g['group']??'')) ?>"><?= e(is_string($g)?$g:($g['name']??$g['group']??'')) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label>Date From</label>
      <input type="date" id="selFrom" class="form-control" value="<?= date('Y-m-01') ?>">
    </div>
    <div class="form-group">
      <label>Date To</label>
      <input type="date" id="selTo" class="form-control" value="<?= date('Y-m-d') ?>">
    </div>
  </div>
  <button class="btn btn-primary" onclick="fetchGroup()"><i class="fa-solid fa-search"></i> Load Accounts</button>
</div>

<!-- Step 2: Account table -->
<div id="accountsSection" style="display:none">
<div class="card" style="margin-bottom:16px">
  <div class="card-header">
    <h2><i class="fa-solid fa-users"></i> Step 2 — Select Accounts to Deduct</h2>
    <div style="display:flex;gap:8px;align-items:center">
      <label style="display:flex;align-items:center;gap:6px;font-weight:600;font-size:12px;cursor:pointer;margin:0">
        <input type="checkbox" id="chkAll" onchange="toggleAll(this)"> Select All
      </label>
      <span id="selCount" class="badge badge-info badge-nd">0 selected</span>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th style="width:36px"></th><th>Login</th><th>Name</th><th>Group</th><th>Trading Profit</th><th>Balance</th></tr></thead>
      <tbody id="acctTbody"></tbody>
    </table>
  </div>
</div>

<!-- Step 3: Fee settings -->
<div class="card" style="max-width:480px">
  <div class="card-header"><h2><i class="fa-solid fa-percent"></i> Step 3 — Fee Settings</h2></div>
  <div class="form-row">
    <div class="form-group">
      <label>Fee Percentage (%)</label>
      <input type="number" id="feePercent" class="form-control" value="10" min="0.01" max="100" step="0.01">
    </div>
  </div>
  <div class="form-group">
    <label>Comment (appears in MT5 deal)</label>
    <input type="text" id="feeComment" class="form-control" value="Profit fee deduction">
  </div>
  <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i> Only accounts with <strong>positive profit</strong> will be deducted. Zero-profit accounts are skipped automatically.</div>
  <button class="btn btn-warning" onclick="executeDeduct()"><i class="fa-solid fa-money-bill-transfer"></i> Execute Deduction</button>
</div>
</div>

<!-- Results -->
<div id="resultsSection" style="display:none" class="card">
  <div class="card-header"><h2><i class="fa-solid fa-circle-check" style="color:var(--green)"></i> Deduction Results</h2></div>
  <div id="resultsBody"></div>
</div>

<?php elseif ($tab === 'history'): ?>

<?php
$totalDeducted = array_sum(array_column($history, 'feeAmount'));
$okCount = count(array_filter($history, fn($h) => ($h['status']??'ok') === 'ok'));
?>
<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
  <div class="stat-card green"><div class="val">$<?= number_format($totalDeducted,2) ?></div><div class="lbl">Total Deducted</div></div>
  <div class="stat-card"><div class="val"><?= count($history) ?></div><div class="lbl">Total Records</div></div>
  <div class="stat-card"><div class="val"><?= $okCount ?></div><div class="lbl">Successful</div></div>
</div>

<div class="card" style="padding:0">
  <div class="card-header" style="padding:14px 16px">
    <h2><i class="fa-solid fa-clock-rotate-left"></i> Deduction History</h2>
    <button class="btn btn-xs btn-outline" id="bulkRevBtn" style="display:none" onclick="bulkReverse()"><i class="fa-solid fa-rotate-left"></i> Reverse Selected</button>
  </div>
  <div class="table-wrap">
    <table>
      <thead><tr><th><input type="checkbox" id="hChkAll" onchange="toggleHistAll(this)"></th><th>Date</th><th>Login</th><th>Name</th><th>Group</th><th>Profit</th><th>Fee %</th><th>Deducted</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php if (empty($history)): ?>
      <tr><td colspan="10"><div class="empty"><i class="fa-solid fa-money-bill-transfer"></i><h3>No History</h3><p>Execute a deduction to see records here.</p></div></td></tr>
      <?php endif; ?>
      <?php foreach ($history as $h):
        $ok = ($h['status']??'ok') === 'ok';
        $reversed = ($h['status']??'') === 'reversed';
      ?>
      <tr>
        <td><?php if ($ok && !$reversed): ?><input type="checkbox" class="hist-chk" value="<?= (int)($h['id']??0) ?>" onchange="updateBulkBtn()"><?php endif; ?></td>
        <td class="text-sm"><?= !empty($h['deductedAt'])?date('d M Y H:i',strtotime($h['deductedAt'])):'—' ?></td>
        <td><code><?= (int)($h['login']??0) ?></code></td>
        <td class="text-sm"><?= e($h['name']??'—') ?></td>
        <td class="text-sm text-muted"><?= e($h['group']??'—') ?></td>
        <td class="<?= (float)($h['tradingProfit']??0)>=0?'text-green':'text-red' ?>">$<?= number_format((float)($h['tradingProfit']??0),2) ?></td>
        <td><?= number_format((float)($h['feePercent']??0),1) ?>%</td>
        <td style="font-weight:700">$<?= number_format((float)($h['feeAmount']??0),2) ?></td>
        <td><span class="badge <?= $reversed?'badge-secondary':($ok?'badge-green':'badge-red') ?>"><?= ucfirst($h['status']??'ok') ?></span></td>
        <td>
          <?php if ($ok && !$reversed): ?>
          <button class="btn btn-xs btn-outline" onclick="reverseOne(<?= (int)($h['id']??0) ?>)" title="Reverse"><i class="fa-solid fa-rotate-left" style="color:var(--red)"></i></button>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const CSRF='<?= csrf_token() ?>';
let _accts=[];

function fetchGroup(){
  const g=document.getElementById('selGroup').value;
  if(!g){toast('Select a group first','error');return;}
  document.getElementById('accountsSection').style.display='none';
  ajax({action:'fetch_group',group:g,from:document.getElementById('selFrom').value,to:document.getElementById('selTo').value},r=>{
    if(!r.ok){toast('Failed to load','error');return;}
    _accts=r.accounts||[];
    const tbody=document.getElementById('acctTbody');
    tbody.innerHTML='';
    if(!_accts.length){toast('No accounts with profit data in this group','info');return;}
    _accts.forEach((a,i)=>{
      const profit=(a.tradingProfit||a.profit||0);
      const pos=profit>=0;
      tbody.innerHTML+=`<tr>
        <td><input type="checkbox" class="acct-chk" value="${a.login||a.Login||0}" ${pos?'':'disabled title="No profit"'} onchange="updateSelCount()"></td>
        <td><code>${a.login||a.Login||'—'}</code></td>
        <td>${esc(a.name||a.Name||'—')}</td>
        <td class="text-sm text-muted">${esc(a.group||a.Group||'—')}</td>
        <td class="${pos?'text-green':'text-red'}" style="font-weight:700">$${Number(profit).toFixed(2)}</td>
        <td>$${Number(a.balance||0).toFixed(2)}</td>
      </tr>`;
    });
    document.getElementById('accountsSection').style.display='';
    document.getElementById('resultsSection').style.display='none';
    updateSelCount();
  });
}

function toggleAll(chk){document.querySelectorAll('.acct-chk:not([disabled])').forEach(c=>c.checked=chk.checked);updateSelCount();}
function updateSelCount(){
  const sel=document.querySelectorAll('.acct-chk:checked').length;
  document.getElementById('selCount').textContent=sel+' selected';
}

function executeDeduct(){
  const logins=[...document.querySelectorAll('.acct-chk:checked')].map(c=>c.value);
  if(!logins.length){toast('Select at least one account','error');return;}
  const fee=document.getElementById('feePercent').value;
  if(!confirm(`Deduct ${fee}% from ${logins.length} account(s)?`))return;
  ajax({action:'deduct',logins:JSON.stringify(logins),fee_percent:fee,
    date_from:document.getElementById('selFrom').value,date_to:document.getElementById('selTo').value,
    comment:document.getElementById('feeComment').value},
  r=>{
    toast(r.msg||(r.ok?'Done':'Failed'),r.ok?'success':'error');
    if(r.ok&&r.results){
      const rb=document.getElementById('resultsBody');
      let html='<div class="table-wrap"><table><thead><tr><th>Login</th><th>Profit</th><th>Deducted</th><th>Status</th></tr></thead><tbody>';
      (r.results||[]).forEach(x=>{
        const ok2=x.success||x.ok;
        html+=`<tr><td><code>${x.login||'—'}</code></td><td>$${Number(x.profit||0).toFixed(2)}</td><td>$${Number(x.feeAmount||x.amount||0).toFixed(2)}</td><td><span class="badge ${ok2?'badge-green':'badge-red'}">${ok2?'OK':esc(x.error||'Failed')}</span></td></tr>`;
      });
      html+='</tbody></table></div>';
      rb.innerHTML=html;
      document.getElementById('resultsSection').style.display='';
    }
  });
}

function reverseOne(id){
  if(!confirm('Reverse this deduction? The amount will be re-deposited.'))return;
  ajax({action:'reverse',id},r=>{toast(r.msg||(r.ok?'Reversed':'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),800);});
}
function toggleHistAll(chk){document.querySelectorAll('.hist-chk').forEach(c=>c.checked=chk.checked);updateBulkBtn();}
function updateBulkBtn(){const n=document.querySelectorAll('.hist-chk:checked').length;const b=document.getElementById('bulkRevBtn');if(b){b.style.display=n>0?'':'none';b.innerHTML=`<i class="fa-solid fa-rotate-left"></i> Reverse ${n} Selected`;}}
function bulkReverse(){
  const ids=[...document.querySelectorAll('.hist-chk:checked')].map(c=>c.value);
  if(!ids.length)return;
  if(!confirm(`Reverse ${ids.length} deduction(s)?`))return;
  ajax({action:'bulk_reverse',ids:JSON.stringify(ids)},r=>{toast(r.msg||(r.ok?'Reversed':'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),800);});
}

function ajax(data,cb){data._csrf=CSRF;data._ajax=1;fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)}).then(r=>r.json()).then(cb).catch(()=>toast('Network error','error'));}
function toast(msg,type){const w=document.getElementById('tw');const t=document.createElement('div');t.className='toast toast-'+(type==='error'?'error':type==='success'?'success':'info');t.innerHTML='<i class="fa-solid fa-'+(type==='error'?'circle-xmark':'circle-check')+'"></i> '+msg;w.appendChild(t);setTimeout(()=>t.remove(),4200);}
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}
</script>
<?php $content=ob_get_clean(); include __DIR__.'/_layout.php'; ?>
