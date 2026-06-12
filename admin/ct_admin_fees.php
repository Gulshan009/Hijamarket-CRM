<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('ct_admin_fees');
// Demo: page visible in view-only mode

/* ── AJAX ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    if (isDemoMode()) { header('Content-Type: application/json'); echo json_encode(['ok'=>false,'demo_blocked'=>true,'msg'=>'View-only demo mode.']); exit; }
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'save_config') {
        $body = [
            'masterLogin'      => (int)($_POST['master_login'] ?? 0),
            'adminAccountLogin'=> (int)($_POST['admin_login'] ?? 0),
            'isActive'         => true,
        ];
        $id = (int)($_POST['edit_id'] ?? 0);
        $r  = $id ? apiPut("/api/adminfee/config/$id", $body)
                  : apiPost('/api/adminfee/config', $body);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'delete_config') {
        $r = apiDelete('/api/adminfee/config/'.(int)($_POST['id'] ?? 0));
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'preview') {
        $master = (int)($_POST['master_login'] ?? 0);
        $r = apiGet("/api/adminfee/preview/{$master}");
        echo json_encode(['ok' => true, 'data' => $r]);
        exit;
    }
    if ($act === 'settle') {
        $r = apiPost('/api/adminfee/settle', [
            'masterLogin'  => (int)($_POST['master_login'] ?? 0),
            'feePercent'   => (float)($_POST['fee_percent'] ?? 50),
        ]);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'set_categories') {
        $r = apiPost('/api/adminfee/categories', [
            'masterLogin'    => (int)($_POST['master_login'] ?? 0),
            'followerLogins' => array_map('intval', explode(',', $_POST['follower_logins'] ?? '')),
            'adminFeePercent'=> (int)($_POST['fee_percent'] ?? 50),
        ]);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown']); exit;
}

/* ── Data ─────────────────────────────────────────────────────────────── */
$tab     = $_GET['tab'] ?? 'configs';
$cfgsRaw = apiGet('/api/adminfee/configs');
$configs = $cfgsRaw['configs'] ?? $cfgsRaw['data'] ?? (is_array($cfgsRaw) && !isset($cfgsRaw['error']) ? $cfgsRaw : []);
if (!is_array($configs)) $configs = [];

$logsRaw = apiGet('/api/adminfee/logs?limit=200');
$logs    = $logsRaw['logs'] ?? $logsRaw['data'] ?? [];
if (!is_array($logs)) $logs = [];

$summRaw = apiGet('/api/adminfee/logs/summary');
$summary = $summRaw['monthly'] ?? $summRaw['data'] ?? [];

$pageTitle   = 'Admin Fee Settlement';
$pageSection = 'ct_admin_fees';
ob_start(); ?>
<?php demoViewOnlyNotice(); ?>

<div class="toast-wrap" id="tw"></div>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-building-columns" style="color:var(--ora)"></i> Admin Fee Settlement</h1>
    <div class="breadcrumb">Layer 2 — company/admin account collects a share of master trader earnings</div>
  </div>
  <div class="page-hdr-right">
    <button class="btn btn-primary" onclick="openCreate()"><i class="fa-solid fa-plus"></i> New Config</button>
  </div>
</div>

<div class="tabs">
  <a class="tab <?= $tab==='configs'?'active':'' ?>" href="?tab=configs"><i class="fa-solid fa-gear"></i> Configs</a>
  <a class="tab <?= $tab==='settle'?'active':'' ?>"  href="?tab=settle"><i class="fa-solid fa-coins"></i> Settle</a>
  <a class="tab <?= $tab==='logs'?'active':'' ?>"    href="?tab=logs"><i class="fa-solid fa-clock-rotate-left"></i> Logs</a>
  <a class="tab <?= $tab==='summary'?'active':'' ?>" href="?tab=summary"><i class="fa-solid fa-calendar"></i> Monthly</a>
</div>

<?php if ($tab === 'configs'): ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th>Master Login</th><th>Admin Account</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
      <?php if (empty($configs)): ?>
      <tr><td colspan="5"><div class="empty"><i class="fa-solid fa-building-columns"></i><h3>No Configs</h3><p>Add a config linking a master account to the company account that receives fees.</p></div></td></tr>
      <?php endif; ?>
      <?php foreach ($configs as $c): ?>
      <tr>
        <td class="text-sm text-muted">#<?= (int)($c['id']??0) ?></td>
        <td><code><?= (int)($c['masterLogin']??0) ?></code></td>
        <td><code><?= (int)($c['adminAccountLogin']??0) ?></code></td>
        <td><span class="badge <?= ($c['isActive']??true)?'badge-green':'badge-secondary' ?>"><?= ($c['isActive']??true)?'Active':'Inactive' ?></span></td>
        <td>
          <div class="tbl-actions">
            <button class="btn btn-xs btn-outline" onclick='openEdit(<?= json_encode($c) ?>)'><i class="fa-solid fa-pen"></i></button>
            <button class="btn btn-xs btn-outline" onclick="previewSettle(<?= (int)($c['masterLogin']??0) ?>)" title="Preview accumulated earnings"><i class="fa-solid fa-eye" style="color:var(--acc)"></i></button>
            <button class="btn btn-xs btn-danger" onclick="delConfig(<?= (int)($c['id']??0) ?>)"><i class="fa-solid fa-trash"></i></button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'settle'): ?>
<div class="card" style="max-width:520px">
  <div class="card-header"><h2><i class="fa-solid fa-coins" style="color:var(--ora)"></i> Execute Settlement</h2></div>
  <div class="alert alert-warning" style="margin-bottom:18px"><i class="fa-solid fa-triangle-exclamation"></i> This will transfer funds from the master account to the admin/company account. Always preview first.</div>
  <div class="form-group"><label>Master Login</label><input type="number" id="stMaster" class="form-control" placeholder="Master MT5 login"></div>
  <div class="form-group"><label>Fee Percentage (%)</label>
    <select id="stFee" class="form-control">
      <option value="50">50% — standard</option>
      <option value="100">100% — full withdrawal</option>
    </select>
  </div>
  <div id="previewBox" style="display:none;background:var(--inp);border:1px solid var(--bor);border-radius:10px;padding:16px;margin-bottom:16px"></div>
  <div style="display:flex;gap:10px">
    <button class="btn btn-outline" onclick="previewSettleForm()"><i class="fa-solid fa-eye"></i> Preview</button>
    <button class="btn btn-warning" onclick="executeSettle()"><i class="fa-solid fa-coins"></i> Settle Now</button>
  </div>
</div>

<?php elseif ($tab === 'logs'): ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>Master</th><th>Admin Account</th><th>Fee %</th><th>Master Earnings</th><th>Fee Collected</th><th>Period</th><th>Status</th></tr></thead>
      <tbody>
      <?php if (empty($logs)): ?>
      <tr><td colspan="8"><div class="empty"><i class="fa-solid fa-clock-rotate-left"></i><h3>No Logs</h3></div></td></tr>
      <?php endif; ?>
      <?php foreach ($logs as $l): $ok=($l['status']??'ok')==='ok'; ?>
      <tr>
        <td class="text-sm"><?= !empty($l['processedAt'])?date('d M Y H:i',strtotime($l['processedAt'])):'—' ?></td>
        <td><code><?= (int)($l['masterLogin']??0) ?></code></td>
        <td><code><?= (int)($l['adminAccountLogin']??0) ?></code></td>
        <td><?= number_format((float)($l['feePercent']??0),0) ?>%</td>
        <td>$<?= number_format((float)($l['masterAccumulatedProfit']??0),2) ?></td>
        <td style="font-weight:700;color:var(--green)">$<?= number_format((float)($l['feeAmount']??0),2) ?></td>
        <td class="text-sm text-muted"><?= !empty($l['periodStart'])?date('d M',strtotime($l['periodStart'])):'?' ?> – <?= !empty($l['periodEnd'])?date('d M Y',strtotime($l['periodEnd'])):'?' ?></td>
        <td><span class="badge <?= $ok?'badge-green':'badge-red' ?>"><?= ucfirst($l['status']??'ok') ?></span></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'summary'): ?>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead><tr><th>Month</th><th>Master Login</th><th>Settlements</th><th>Total Collected</th></tr></thead>
      <tbody>
      <?php if (empty($summary)): ?>
      <tr><td colspan="4"><div class="empty"><i class="fa-solid fa-calendar"></i><h3>No Data</h3></div></td></tr>
      <?php endif; ?>
      <?php foreach ($summary as $m): ?>
      <tr>
        <td><?= e($m['month']??'—') ?></td>
        <td><code><?= (int)($m['masterLogin']??0) ?></code></td>
        <td><?= (int)($m['count']??0) ?></td>
        <td style="font-weight:700;color:var(--green)">$<?= number_format((float)($m['totalFees']??0),2) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- ══ Config Modal ═══════════════════════════════════════════════════ -->
<div class="modal-overlay" id="cfgModal" onclick="if(event.target===this)closeModal('cfgModal')">
  <div class="modal">
    <div class="modal-header">
      <h3 id="cfgTitle"><i class="fa-solid fa-plus"></i> New Admin Fee Config</h3>
      <button class="modal-close" onclick="closeModal('cfgModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="form-group"><label>Master Login *</label><input type="number" id="fMaster" class="form-control" placeholder="Master MT5 login"></div>
    <div class="form-group"><label>Admin/Company Account Login *</label><input type="number" id="fAdmin" class="form-control" placeholder="Company MT5 account that receives fees"></div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="closeModal('cfgModal')">Cancel</button>
      <button class="btn btn-primary" id="cfgSave" onclick="saveCfg()"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    </div>
  </div>
</div>

<!-- ══ Preview Modal ══════════════════════════════════════════════════ -->
<div class="modal-overlay" id="previewModal" onclick="if(event.target===this)closeModal('previewModal')">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3><i class="fa-solid fa-eye" style="color:var(--acc)"></i> Settlement Preview</h3>
      <button class="modal-close" onclick="closeModal('previewModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div id="previewContent" style="min-height:80px"><div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin fa-2x" style="color:var(--fg2)"></i></div></div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="closeModal('previewModal')">Close</button>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const CSRF='<?= csrf_token() ?>';
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){document.getElementById(id).classList.remove('open');}
function openCreate(){
  document.getElementById('cfgTitle').innerHTML='<i class="fa-solid fa-plus"></i> New Config';
  document.getElementById('cfgSave').dataset.editId='';
  document.getElementById('fMaster').value='';document.getElementById('fAdmin').value='';
  openModal('cfgModal');
}
function openEdit(c){
  document.getElementById('cfgTitle').innerHTML='<i class="fa-solid fa-pen"></i> Edit Config';
  document.getElementById('cfgSave').dataset.editId=c.id;
  document.getElementById('fMaster').value=c.masterLogin||'';
  document.getElementById('fAdmin').value=c.adminAccountLogin||'';
  openModal('cfgModal');
}
function saveCfg(){
  const editId=document.getElementById('cfgSave').dataset.editId||'';
  ajax({action:'save_config',edit_id:editId,master_login:document.getElementById('fMaster').value,admin_login:document.getElementById('fAdmin').value},
    r=>{if(r.ok){toast('Saved','success');closeModal('cfgModal');setTimeout(()=>location.reload(),600);}else toast(r.msg||'Error','error');});
}
function delConfig(id){if(!confirm('Delete this config?'))return;ajax({action:'delete_config',id},r=>{if(r.ok){toast('Deleted','success');setTimeout(()=>location.reload(),600);}else toast(r.msg||'Error','error');});}
function previewSettle(master){
  document.getElementById('previewContent').innerHTML='<div style="text-align:center;padding:30px"><i class="fa-solid fa-spinner fa-spin fa-2x" style="color:var(--fg2)"></i></div>';
  openModal('previewModal');
  ajax({action:'preview',master_login:master},r=>{
    if(!r.ok){document.getElementById('previewContent').innerHTML='<div class="alert alert-danger">Could not load preview.</div>';return;}
    const d=r.data;
    document.getElementById('previewContent').innerHTML=`
      <div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
        <div class="stat-card" style="margin:0"><div class="val">$${(d.accumulatedProfit||0).toFixed(2)}</div><div class="lbl">Accumulated</div></div>
        <div class="stat-card green" style="margin:0"><div class="val">$${(d.fee50pct||d.feeAt50||0).toFixed(2)}</div><div class="lbl">50% Fee</div></div>
        <div class="stat-card orange" style="margin:0"><div class="val">$${(d.accumulatedProfit||0).toFixed(2)}</div><div class="lbl">100% Fee</div></div>
      </div>
      <p style="font-size:12px;color:var(--fg2)">Period: ${d.periodStart||'—'} to ${d.periodEnd||'—'}</p>
    `;
  });
}
function previewSettleForm(){
  const m=document.getElementById('stMaster').value;
  if(!m){toast('Enter master login','error');return;}
  previewSettle(parseInt(m));
}
function executeSettle(){
  const m=document.getElementById('stMaster').value;const fee=document.getElementById('stFee').value;
  if(!m){toast('Enter master login','error');return;}
  if(!confirm(`Settle ${fee}% of master #${m} accumulated earnings?`))return;
  ajax({action:'settle',master_login:m,fee_percent:fee},r=>{toast(r.msg||(r.ok?'Settled':'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),800);});
}
function ajax(data,cb){data._csrf=CSRF;data._ajax=1;fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)}).then(r=>r.json()).then(cb).catch(()=>toast('Network error','error'));}
function toast(msg,type){const w=document.getElementById('tw');const t=document.createElement('div');t.className='toast toast-'+(type==='error'?'error':type==='success'?'success':'info');t.innerHTML='<i class="fa-solid fa-'+(type==='error'?'circle-xmark':'circle-check')+'"></i> '+msg;w.appendChild(t);setTimeout(()=>t.remove(),4200);}
</script>
<?php $content=ob_get_clean(); include __DIR__.'/_layout.php'; ?>
