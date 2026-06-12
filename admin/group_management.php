<?php
/**
 * Admin — Group Management
 * List MT5 groups configured on the server, clone a group to create a new one,
 * and delete groups that are no longer needed.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

/* ── AJAX: group stats ───────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax_stats'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['error'=>'CSRF']); exit; }
    $name = trim($_POST['name'] ?? '');
    if ($name === '') { echo json_encode(['error'=>'Group name required']); exit; }
    echo json_encode(apiGet('/api/group/'.rawurlencode($name).'/stats'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'add') {
        $name   = trim($_POST['name'] ?? '');
        $source = trim($_POST['source_group'] ?? '');
        if ($name === '' || $source === '') {
            $msg = 'New group name and source group are both required.'; $msgType = 'danger';
        } else {
            $res = apiPost('/api/group/add', ['name' => $name, 'sourceGroup' => $source]);
            if ($res['success'] ?? false) {
                audit($admin->id, $admin->name, 'add_mt5_group', 'mt5_group', 0, "Created '$name' from '$source'");
                $msg = "Group '$name' created from '$source'."; $msgType = 'success';
            } else {
                $msg = 'Failed to create group: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
            }
        }

    } elseif ($act === 'delete') {
        $name = trim($_POST['name'] ?? '');
        if ($name !== '') {
            $res = apiDelete('/api/group/'.rawurlencode($name));
            if ($res['success'] ?? false) {
                audit($admin->id, $admin->name, 'delete_mt5_group', 'mt5_group', 0, "Deleted '$name'");
                $msg = "Group '$name' deleted."; $msgType = 'success';
            } else {
                $msg = 'Failed to delete group: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
            }
        }
    }
}

$mt5Groups = fetchMT5Groups();
$totalRes  = apiGet('/api/group/total');
$total     = $totalRes['total'] ?? (is_array($mt5Groups) ? count($mt5Groups) : 0);

$pageTitle = 'Group Management'; $pageSection = 'group_management';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-server"></i> Group Management</h1>
    <div class="breadcrumb">MT5 server groups — clone existing groups or remove unused ones</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
  <div class="stat-card"><div class="val"><?= (int)$total ?></div><div class="lbl">Total Groups</div></div>
</div>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-clone"></i>Clone Group</h2></div>
  <form method="post" style="padding:16px;display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap" onsubmit="return confirm('Create a new group cloned from the selected source group?')">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add">
    <div class="form-group" style="margin-bottom:0;min-width:240px">
      <label class="form-label">Source Group</label>
      <select name="source_group" class="form-control" required>
        <option value="">— Select Source —</option>
        <?php foreach($mt5Groups as $g): $gn = is_array($g)?($g['name']??$g['group']??''):(string)$g; ?>
        <option value="<?= e($gn) ?>"><?= e($gn) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group" style="margin-bottom:0;min-width:240px">
      <label class="form-label">New Group Name</label>
      <input type="text" name="name" class="form-control" required placeholder="real\new-group">
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create Group</button>
  </form>
</div>

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>MT5 Groups</h2></div>
  <?php if (!$mt5Groups): ?>
  <div class="empty"><i class="fa-solid fa-server"></i><p>Could not load groups from MT5 server.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:13px">
  <thead><tr><th>Group Name</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($mt5Groups as $g): $gn = is_array($g)?($g['name']??$g['group']??''):(string)$g; ?>
  <tr>
    <td style="font-family:monospace"><?= e($gn) ?></td>
    <td style="white-space:nowrap">
      <button type="button" class="btn btn-xs btn-outline" onclick="viewStats('<?= e(addslashes($gn)) ?>')"><i class="fa-solid fa-chart-pie"></i> Stats</button>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete MT5 group \'<?= e(addslashes($gn)) ?>\'? This cannot be undone.')">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="name" value="<?= e($gn) ?>">
        <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-trash"></i> Delete</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</div>

<!-- Group Stats Modal -->
<div id="modal-group-stats" class="modal-overlay">
  <div class="modal">
    <div class="modal-header">
      <h3><i class="fa-solid fa-chart-pie"></i> Group Stats — <span id="gs_name"></span></h3>
      <button class="modal-close" onclick="closeModal('modal-group-stats')">✕</button>
    </div>
    <div id="gs_body" style="padding:16px">
      <div class="empty"><i class="fa-solid fa-spinner fa-spin"></i><p>Loading…</p></div>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const GM_CSRF='<?= csrf_token() ?>';
function viewStats(name){
  document.getElementById('gs_name').textContent=name;
  document.getElementById('gs_body').innerHTML='<div class="empty"><i class="fa-solid fa-spinner fa-spin"></i><p>Loading…</p></div>';
  document.getElementById('modal-group-stats').classList.add('open');
  fetch('group_management',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({_ajax_stats:1,name:name,_csrf:GM_CSRF})})
  .then(r=>r.json())
  .then(d=>{
    var body=document.getElementById('gs_body');
    if(d.error){body.innerHTML='<div class="alert alert-danger">'+String(d.error).replace(/</g,'&lt;')+'</div>';return;}
    body.innerHTML=
      '<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);gap:10px">'+
      '<div class="stat-card"><div class="val">'+(d.accounts??'—')+'</div><div class="lbl">Accounts</div></div>'+
      '<div class="stat-card"><div class="val">'+(d.activeTraders??'—')+'</div><div class="lbl">Active Traders</div></div>'+
      '<div class="stat-card"><div class="val">'+(d.totalOpenPositions??'—')+'</div><div class="lbl">Open Positions</div></div>'+
      '<div class="stat-card"><div class="val">'+(d.totalBalance!=null?Number(d.totalBalance).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}):'—')+'</div><div class="lbl">Total Balance</div></div>'+
      '<div class="stat-card"><div class="val">'+(d.totalCredit!=null?Number(d.totalCredit).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}):'—')+'</div><div class="lbl">Total Credit</div></div>'+
      '<div class="stat-card"><div class="val" style="color:'+((d.totalOpenPnL||0)>=0?'var(--green)':'var(--red)')+'">'+(d.totalOpenPnL!=null?Number(d.totalOpenPnL).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}):'—')+'</div><div class="lbl">Open P&L</div></div>'+
      '<div class="stat-card"><div class="val">'+(d.avgBalance!=null?Number(d.avgBalance).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}):'—')+'</div><div class="lbl">Avg Balance</div></div>'+
      '</div>';
  })
  .catch(()=>{document.getElementById('gs_body').innerHTML='<div class="alert alert-danger">Network error</div>';});
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
