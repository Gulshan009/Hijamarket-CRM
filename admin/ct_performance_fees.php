<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('ct_performance_fees');
// Demo: page visible in view-only mode

/* ── AJAX ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax'])) {
    if (isDemoMode()) { header('Content-Type: application/json'); echo json_encode(['ok'=>false,'demo_blocked'=>true,'msg'=>'View-only demo mode.']); exit; }
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'save_config') {
        $body = [
            'masterLogin'  => (int)($_POST['master_login'] ?? 0),
            'followerLogin'=> (int)($_POST['follower_login'] ?? 0),
            'feePercent'   => (float)($_POST['fee_percent'] ?? 20),
            'schedule'     => $_POST['schedule'] ?? 'monthly',
            'scheduleHour' => (int)($_POST['schedule_hour'] ?? 0),
            'scheduleDay'  => (int)($_POST['schedule_day'] ?? 1),
            'isActive'     => true,
        ];
        $id = (int)($_POST['edit_id'] ?? 0);
        $r = $id ? apiPut("/api/performancefee/config/$id", $body)
                 : apiPost('/api/performancefee/config', $body);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'toggle_active') {
        $id  = (int)($_POST['id'] ?? 0);
        $cur = (int)($_POST['is_active'] ?? 1);
        $r   = apiPut("/api/performancefee/config/$id", ['isActive' => !$cur]);
        echo json_encode(['ok' => $r['success'] ?? false]);
        exit;
    }
    if ($act === 'delete_config') {
        $r = apiDelete('/api/performancefee/config/'.(int)($_POST['id'] ?? 0));
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'process') {
        $r = apiPost('/api/performancefee/process/'.(int)($_POST['id'] ?? 0));
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? 'Done']);
        exit;
    }
    if ($act === 'reverse_log') {
        $r = apiPost('/api/performancefee/logs/'.(int)($_POST['log_id'] ?? 0).'/reverse');
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    if ($act === 'manual_credit') {
        $r = apiPost('/api/performancefee/manual-credit', [
            'masterLogin'  => (int)($_POST['master_login'] ?? 0),
            'followerLogin'=> (int)($_POST['follower_login'] ?? 0),
            'feeAmount'    => (float)($_POST['fee_amount'] ?? 0),
            'comment'      => trim($_POST['comment'] ?? 'Manual fee credit'),
        ]);
        echo json_encode(['ok' => $r['success'] ?? false, 'msg' => $r['message'] ?? $r['error'] ?? '']);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

/* ── Data ─────────────────────────────────────────────────────────────── */
$tab      = $_GET['tab'] ?? 'configs';
$configs  = apiGet('/api/performancefee/configs')['configs'] ?? apiGet('/api/performancefee/configs')['data'] ?? [];
// Normalise — API returns array directly or wrapped
if (!is_array($configs) || (isset($configs[0]) && !is_array($configs[0]))) $configs = [];

$logPage  = max(1,(int)($_GET['lp'] ?? 1));
$logMaster= (int)($_GET['lm'] ?? 0);
$logsUrl  = $logMaster ? "/api/performancefee/logs/{$logMaster}" : '/api/performancefee/logs?limit=200';
$logsData = apiGet($logsUrl);
$logs     = $logsData['logs'] ?? $logsData['data'] ?? (is_array($logsData) && !isset($logsData['error']) ? $logsData : []);
if (!is_array($logs)) $logs = [];

$summary  = apiGet('/api/performancefee/logs/monthly-summary');
$monthly  = $summary['monthly'] ?? $summary['data'] ?? [];

$pageTitle   = 'Performance Fees';
$pageSection = 'ct_performance_fees';
ob_start(); ?>
<?php demoViewOnlyNotice(); ?>

<!-- Toast -->
<div class="toast-wrap" id="tw"></div>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-percent" style="color:var(--pur)"></i> Performance Fees</h1>
    <div class="breadcrumb">Configure fee % between master and follower accounts; manually trigger or reverse settlements</div>
  </div>
  <div class="page-hdr-right">
    <button class="btn btn-primary" onclick="openCreate()"><i class="fa-solid fa-plus"></i> New Config</button>
  </div>
</div>

<!-- Tabs -->
<div class="tabs">
  <a class="tab <?= $tab==='configs'?'active':'' ?>" href="?tab=configs"><i class="fa-solid fa-gear"></i> Configs (<?= count($configs) ?>)</a>
  <a class="tab <?= $tab==='logs'?'active':'' ?>"    href="?tab=logs"><i class="fa-solid fa-clock-rotate-left"></i> Settlement Logs</a>
  <a class="tab <?= $tab==='monthly'?'active':'' ?>" href="?tab=monthly"><i class="fa-solid fa-calendar"></i> Monthly Summary</a>
</div>

<?php if ($tab === 'configs'): ?>
<!-- ── CONFIGS ──────────────────────────────────────────────────────── -->
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead><tr><th>#</th><th>Master Login</th><th>Follower Login</th><th>Fee %</th><th>Schedule</th><th>Last Run</th><th>Active</th><th>Actions</th></tr></thead>
      <tbody>
      <?php if (empty($configs)): ?>
      <tr><td colspan="8"><div class="empty"><i class="fa-solid fa-percent"></i><h3>No Configs</h3><p>Add a fee config to start earning performance fees.</p></div></td></tr>
      <?php endif; ?>
      <?php foreach ($configs as $c): ?>
      <tr>
        <td class="text-muted text-sm">#<?= (int)($c['id']??0) ?></td>
        <td><code><?= (int)($c['masterLogin']??0) ?></code></td>
        <td><code><?= (int)($c['followerLogin']??0) ?></code></td>
        <td><strong><?= number_format((float)($c['feePercent']??0),1) ?>%</strong></td>
        <td>
          <span class="badge badge-info badge-nd"><?= ucfirst($c['schedule']??'monthly') ?></span>
          <span class="text-muted text-xs" style="display:block;margin-top:2px">
            Day <?= $c['scheduleDay']??1 ?> at <?= str_pad($c['scheduleHour']??0,2,'0',STR_PAD_LEFT) ?>:00
          </span>
        </td>
        <td class="text-muted text-sm"><?= !empty($c['lastProcessedAt']) ? date('d M Y H:i', strtotime($c['lastProcessedAt'])) : '—' ?></td>
        <td>
          <button class="btn btn-xs <?= ($c['isActive']??true)?'btn-success':'btn-outline' ?>"
                  onclick="toggleActive(<?= (int)($c['id']??0) ?>,<?= ($c['isActive']??true)?1:0 ?>,this)">
            <?= ($c['isActive']??true)?'Active':'Inactive' ?>
          </button>
        </td>
        <td>
          <div class="tbl-actions">
            <button class="btn btn-xs btn-outline" title="Edit" onclick='openEdit(<?= json_encode($c) ?>)'><i class="fa-solid fa-pen"></i></button>
            <button class="btn btn-xs btn-outline" title="Process now" onclick="processNow(<?= (int)($c['id']??0) ?>,<?= (int)($c['masterLogin']??0) ?>,<?= (int)($c['followerLogin']??0) ?>)"><i class="fa-solid fa-bolt" style="color:var(--green)"></i></button>
            <button class="btn btn-xs btn-danger" title="Delete" onclick="delConfig(<?= (int)($c['id']??0) ?>)"><i class="fa-solid fa-trash"></i></button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'logs'): ?>
<!-- ── LOGS ─────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:14px">
  <form method="GET" class="flex-filter" style="margin-bottom:0">
    <input type="hidden" name="tab" value="logs">
    <div class="form-group" style="margin-bottom:0">
      <label>Filter by Master Login</label>
      <input type="number" name="lm" value="<?= $logMaster?:'' ?>" class="form-control" style="width:160px" placeholder="Any master">
    </div>
    <button type="submit" class="btn btn-outline" style="align-self:flex-end"><i class="fa-solid fa-filter"></i> Filter</button>
    <?php if ($logMaster): ?><a href="?tab=logs" class="btn btn-outline" style="align-self:flex-end">Clear</a><?php endif; ?>
  </form>
</div>
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>Master</th><th>Follower</th><th>Fee %</th><th>Follower Profit</th><th>Fee Amount</th><th>Period</th><th>Status</th><th>Action</th></tr></thead>
      <tbody>
      <?php if (empty($logs)): ?>
      <tr><td colspan="9"><div class="empty"><i class="fa-solid fa-clock-rotate-left"></i><h3>No Logs</h3><p>No settlements recorded yet.</p></div></td></tr>
      <?php endif; ?>
      <?php foreach ($logs as $l): $ok = ($l['status']??'ok')==='ok'; ?>
      <tr>
        <td class="text-sm"><?= !empty($l['processedAt']) ? date('d M Y H:i', strtotime($l['processedAt'])) : '—' ?></td>
        <td><code><?= (int)($l['masterLogin']??0) ?></code></td>
        <td><code><?= (int)($l['followerLogin']??0) ?></code></td>
        <td><?= number_format((float)($l['feePercent']??0),1) ?>%</td>
        <td class="<?= (float)($l['followerProfit']??0)>=0?'text-green':'text-red' ?>">$<?= number_format((float)($l['followerProfit']??0),2) ?></td>
        <td style="font-weight:700">$<?= number_format((float)($l['feeAmount']??0),2) ?></td>
        <td class="text-sm text-muted"><?= !empty($l['periodStart'])?date('d M',(int)strtotime($l['periodStart'])):'?' ?> – <?= !empty($l['periodEnd'])?date('d M Y',(int)strtotime($l['periodEnd'])):'?' ?></td>
        <td><span class="badge <?= $ok?'badge-green':($l['status']==='skipped'?'badge-secondary':'badge-red') ?>"><?= ucfirst($l['status']??'ok') ?></span></td>
        <td>
          <?php if ($ok && (float)($l['feeAmount']??0) > 0): ?>
          <button class="btn btn-xs btn-outline" onclick="reverseLog(<?= (int)($l['id']??0) ?>)" title="Reverse this settlement"><i class="fa-solid fa-rotate-left" style="color:var(--red)"></i></button>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php elseif ($tab === 'monthly'): ?>
<!-- ── MONTHLY ──────────────────────────────────────────────────────── -->
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table>
      <thead><tr><th>Month</th><th>Master Login</th><th>Total Settlements</th><th>Total Fees Collected</th></tr></thead>
      <tbody>
      <?php if (empty($monthly)): ?>
      <tr><td colspan="4"><div class="empty"><i class="fa-solid fa-calendar"></i><h3>No Data</h3><p>Monthly summaries appear after the first settlement.</p></div></td></tr>
      <?php endif; ?>
      <?php foreach ($monthly as $m): ?>
      <tr>
        <td><?= e($m['month'] ?? '—') ?></td>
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

<!-- ══ Create/Edit Modal ══════════════════════════════════════════════ -->
<div class="modal-overlay" id="cfgModal" onclick="if(event.target===this)closeModal('cfgModal')">
  <div class="modal">
    <div class="modal-header">
      <h3 id="cfgTitle"><i class="fa-solid fa-percent" style="color:var(--pur)"></i> New Fee Config</h3>
      <button class="modal-close" onclick="closeModal('cfgModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="form-row">
      <div class="form-group"><label>Master Login *</label><input type="number" id="fMaster" class="form-control" placeholder="MT5 master login"></div>
      <div class="form-group"><label>Follower Login *</label><input type="number" id="fFollower" class="form-control" placeholder="MT5 follower login"></div>
    </div>
    <div class="form-group"><label>Fee Percentage (%)</label>
      <input type="number" id="fFee" class="form-control" value="20" min="0" max="100" step="0.5">
    </div>
    <div class="form-row">
      <div class="form-group"><label>Schedule</label>
        <select id="fSchedule" class="form-control">
          <option value="daily">Daily</option>
          <option value="weekly">Weekly</option>
          <option value="monthly" selected>Monthly</option>
        </select>
      </div>
      <div class="form-group"><label>Run Hour (0–23 UTC)</label>
        <input type="number" id="fHour" class="form-control" value="0" min="0" max="23">
      </div>
      <div class="form-group"><label>Day (1–28 / weekday)</label>
        <input type="number" id="fDay" class="form-control" value="1" min="1" max="28">
      </div>
    </div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="closeModal('cfgModal')">Cancel</button>
      <button class="btn btn-primary" id="cfgSaveBtn" onclick="saveCfg()"><i class="fa-solid fa-floppy-disk"></i> Save</button>
    </div>
  </div>
</div>

<!-- ══ Manual Credit Modal ═══════════════════════════════════════════ -->
<div class="modal-overlay" id="manualModal" onclick="if(event.target===this)closeModal('manualModal')">
  <div class="modal">
    <div class="modal-header">
      <h3><i class="fa-solid fa-bolt" style="color:var(--green)"></i> Manual Fee Credit</h3>
      <button class="modal-close" onclick="closeModal('manualModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="alert alert-info"><i class="fa-solid fa-circle-info"></i> Manually deposits a fee amount from the follower to the master without waiting for the schedule.</div>
    <div class="form-row">
      <div class="form-group"><label>Master Login</label><input type="number" id="mcMaster" class="form-control" readonly></div>
      <div class="form-group"><label>Follower Login</label><input type="number" id="mcFollower" class="form-control" readonly></div>
    </div>
    <div class="form-group"><label>Fee Amount ($)</label><input type="number" id="mcAmount" class="form-control" step="0.01" placeholder="e.g. 50.00"></div>
    <div class="form-group"><label>Comment</label><input type="text" id="mcComment" class="form-control" value="Manual performance fee credit"></div>
    <div class="modal-footer">
      <button class="btn btn-outline" onclick="closeModal('manualModal')">Cancel</button>
      <button class="btn btn-success" onclick="submitManual()"><i class="fa-solid fa-bolt"></i> Credit Now</button>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const CSRF = '<?= csrf_token() ?>';
function openModal(id){document.getElementById(id).classList.add('open');}
function closeModal(id){document.getElementById(id).classList.remove('open');}

function openCreate(){
  document.getElementById('cfgTitle').innerHTML='<i class="fa-solid fa-plus"></i> New Fee Config';
  document.getElementById('cfgSaveBtn').dataset.editId='';
  document.getElementById('fMaster').value='';document.getElementById('fFollower').value='';
  document.getElementById('fFee').value='20';document.getElementById('fSchedule').value='monthly';
  document.getElementById('fHour').value='0';document.getElementById('fDay').value='1';
  openModal('cfgModal');
}
function openEdit(c){
  document.getElementById('cfgTitle').innerHTML='<i class="fa-solid fa-pen"></i> Edit Fee Config';
  document.getElementById('cfgSaveBtn').dataset.editId=c.id;
  document.getElementById('fMaster').value=c.masterLogin||'';
  document.getElementById('fFollower').value=c.followerLogin||'';
  document.getElementById('fFee').value=c.feePercent||20;
  document.getElementById('fSchedule').value=c.schedule||'monthly';
  document.getElementById('fHour').value=c.scheduleHour||0;
  document.getElementById('fDay').value=c.scheduleDay||1;
  openModal('cfgModal');
}
function saveCfg(){
  const btn=document.getElementById('cfgSaveBtn');
  const editId=btn.dataset.editId||'';
  ajax({action:'save_config',edit_id:editId,master_login:document.getElementById('fMaster').value,
    follower_login:document.getElementById('fFollower').value,fee_percent:document.getElementById('fFee').value,
    schedule:document.getElementById('fSchedule').value,schedule_hour:document.getElementById('fHour').value,
    schedule_day:document.getElementById('fDay').value},
  r=>{if(r.ok){toast('Saved','success');closeModal('cfgModal');setTimeout(()=>location.reload(),600);}else toast(r.msg||'Error','error');});
}
function toggleActive(id,cur,btn){
  ajax({action:'toggle_active',id,is_active:cur},r=>{
    if(r.ok){btn.textContent=cur?'Inactive':'Active';btn.className='btn btn-xs '+(cur?'btn-outline':'btn-success');}
    else toast('Error','error');
  });
}
function processNow(id,master,follower){
  if(!confirm(`Process fee for master #${master} → follower #${follower} now?`))return;
  ajax({action:'process',id},r=>{toast(r.msg||(r.ok?'Processed':'Failed'),r.ok?'success':'error');});
}
function delConfig(id){
  if(!confirm('Delete this fee config?'))return;
  ajax({action:'delete_config',id},r=>{if(r.ok){toast('Deleted','success');setTimeout(()=>location.reload(),600);}else toast(r.msg||'Error','error');});
}
function reverseLog(logId){
  if(!confirm('Reverse this settlement? Funds will be returned.'))return;
  ajax({action:'reverse_log',log_id:logId},r=>{toast(r.msg||(r.ok?'Reversed':'Failed'),r.ok?'success':'error');if(r.ok)setTimeout(()=>location.reload(),800);});
}
function openManual(master,follower){
  document.getElementById('mcMaster').value=master;document.getElementById('mcFollower').value=follower;
  document.getElementById('mcAmount').value='';openModal('manualModal');
}
function submitManual(){
  ajax({action:'manual_credit',master_login:document.getElementById('mcMaster').value,
    follower_login:document.getElementById('mcFollower').value,
    fee_amount:document.getElementById('mcAmount').value,
    comment:document.getElementById('mcComment').value},
  r=>{toast(r.msg||(r.ok?'Credited':'Failed'),r.ok?'success':'error');if(r.ok){closeModal('manualModal');setTimeout(()=>location.reload(),600);}});
}
function ajax(data,cb){
  data._csrf=CSRF;data._ajax=1;
  fetch('',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data)})
    .then(r=>r.json()).then(cb).catch(()=>toast('Network error','error'));
}
function toast(msg,type){
  const w=document.getElementById('tw');const t=document.createElement('div');
  t.className='toast toast-'+(type==='error'?'error':type==='success'?'success':'info');
  t.innerHTML='<i class="fa-solid fa-'+(type==='error'?'circle-xmark':'circle-check')+'"></i> '+msg;
  w.appendChild(t);setTimeout(()=>t.remove(),4200);
}
</script>
<?php $content=ob_get_clean(); include __DIR__.'/_layout.php'; ?>
