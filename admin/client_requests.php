<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// Handle actions
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    $reqId = (int)($_POST['request_id']??0);

    if ($act==='approve' && $reqId) {
        $resolution = trim($_POST['resolution']??'Approved');
        dbAffect("UPDATE crm_client_requests SET status='approved',resolution=?,resolved_by=?,resolved_at=NOW() WHERE id=?",
            [$resolution,$admin->id,$reqId]);
        $req = dbRow("SELECT * FROM crm_client_requests WHERE id=?",[$reqId]);
        if ($req) {
            notify('client',$req->client_id,'Request Approved',"Your ".str_replace('_',' ',$req->request_type)." request #$reqId has been approved.");
            audit($admin->id,$admin->name,'REQUEST_APPROVED','client_request',$reqId,"Approved: $resolution");
        }
        $msg='Request approved.'; $msgType='success';
    } elseif ($act==='reject' && $reqId) {
        $resolution = trim($_POST['resolution']??'Rejected');
        dbAffect("UPDATE crm_client_requests SET status='rejected',resolution=?,resolved_by=?,resolved_at=NOW() WHERE id=?",
            [$resolution,$admin->id,$reqId]);
        $req = dbRow("SELECT * FROM crm_client_requests WHERE id=?",[$reqId]);
        if ($req) {
            notify('client',$req->client_id,'Request Rejected',"Your ".str_replace('_',' ',$req->request_type)." request #$reqId could not be approved. Reason: $resolution");
            audit($admin->id,$admin->name,'REQUEST_REJECTED','client_request',$reqId,"Rejected: $resolution");
        }
        $msg='Request rejected.'; $msgType='warning';
    } elseif ($act==='create') {
        $clientId   = (int)($_POST['client_id']??0);
        $reqType    = $_POST['request_type']??'other';
        $title      = trim($_POST['title']??'');
        $description= trim($_POST['description']??'');
        if ($clientId && $title) {
            dbExec("INSERT INTO crm_client_requests (client_id,request_type,title,description,status) VALUES (?,?,?,?,'pending')",
                [$clientId,$reqType,$title,$description]);
            notify('client',$clientId,'New Request Created',"A new request has been created for your account: $title");
            $msg='Request created.'; $msgType='success';
        } else { $msg='Client ID and title are required.'; $msgType='danger'; }
    }
}

$filter   = $_GET['filter'] ?? 'pending';
$typeFilter = $_GET['type'] ?? '';
$search   = trim($_GET['q'] ?? '');
$page     = max(1,(int)($_GET['page']??1));
$perPage  = 25;

$_dcr = isDemoMode() ? " AND r.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)" : '';
$where = ['1=1']; $params = [];
if (isDemoMode()) { $where[] = 'c.is_demo=1'; }
if ($filter && $filter !== 'all') { $where[] = 'r.status=?'; $params[] = $filter; }
if ($typeFilter) { $where[] = 'r.request_type=?'; $params[] = $typeFilter; }
if ($search) {
    $where[] = '(c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR r.title LIKE ?)';
    $s = "%$search%"; $params = array_merge($params,[$s,$s,$s,$s]);
}
$whereStr = implode(' AND ',$where);

$total   = (int)dbVal("SELECT COUNT(*) FROM crm_client_requests r LEFT JOIN crm_clients c ON c.id=r.client_id WHERE $whereStr",$params);
$requests= dbRows("SELECT r.*,c.first_name,c.last_name,c.email,a.name AS resolver_name
                   FROM crm_client_requests r
                   LEFT JOIN crm_clients c ON c.id=r.client_id
                   LEFT JOIN crm_admins a ON a.id=r.resolved_by
                   WHERE $whereStr ORDER BY r.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));
$pending = (int)dbVal("SELECT COUNT(*) FROM crm_client_requests WHERE status='pending'$_dcr");

$requestTypes = ['account','address','archive','avatar','deposit','payout','exchange','transfer','internal_transfer','verification','client_test','ib_enrollment','payment_assistance','other'];

$pageTitle = 'Client Requests'; $pageSection = 'client_requests';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-inbox"></i>Client Requests
      <?php if($pending): ?><span class="badge badge-orange" style="margin-left:8px"><?= $pending ?> pending</span><?php endif; ?>
    </h1>
    <div class="breadcrumb">Review and resolve client-submitted requests</div>
  </div>
  <button onclick="document.getElementById('create-req-modal').classList.add('open')" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create Request</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Filters -->
<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;align-items:center">
  <?php foreach(['all'=>'All','pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','cancelled'=>'Cancelled'] as $k=>$l): ?>
  <a href="?filter=<?= $k ?>&type=<?= urlencode($typeFilter) ?>&q=<?= urlencode($search) ?>" class="btn btn-sm <?= $filter===$k?'btn-primary':'btn-outline' ?>"><?= $l ?><?php if($k==='pending'&&$pending): ?> (<?= $pending ?>)<?php endif; ?></a>
  <?php endforeach; ?>
  <div style="flex:1"></div>
  <form method="get" style="display:flex;gap:6px">
    <input type="hidden" name="filter" value="<?= e($filter) ?>">
    <select name="type" class="form-control form-control-sm" style="width:160px">
      <option value="">All Types</option>
      <?php foreach($requestTypes as $t): ?><option value="<?= $t ?>" <?= $typeFilter===$t?'selected':'' ?>><?= ucwords(str_replace('_',' ',$t)) ?></option><?php endforeach; ?>
    </select>
    <input type="text" name="q" class="form-control form-control-sm" placeholder="Search client…" value="<?= e($search) ?>" style="width:180px">
    <button class="btn btn-sm btn-outline"><i class="fa-solid fa-search"></i></button>
  </form>
</div>

<div class="card" style="padding:0">
<?php if(!$requests): ?>
<div class="empty" style="padding:40px"><i class="fa-solid fa-inbox"></i><p>No requests found.</p></div>
<?php else: ?>
<div class="table-wrap"><table class="data-table">
<thead><tr><th>#</th><th>Client</th><th>Type</th><th>Title</th><th>Status</th><th>Date</th><th>Resolved By</th><th>Action</th></tr></thead>
<tbody>
<?php foreach($requests as $r): ?>
<tr>
  <td style="font-family:monospace;font-size:12px"><?= $r->id ?></td>
  <td>
    <a href="client_view.php?id=<?= $r->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($r->first_name.' '.$r->last_name) ?></a>
    <div style="font-size:11px;color:var(--fg2)"><?= e($r->email) ?></div>
  </td>
  <td><span class="badge badge-orange" style="font-size:11px"><?= ucwords(str_replace('_',' ',$r->request_type)) ?></span></td>
  <td>
    <div style="font-size:13px;font-weight:500"><?= e($r->title) ?></div>
    <?php if($r->description): ?><div style="font-size:11px;color:var(--fg2);margin-top:2px"><?= e(mb_strimwidth($r->description,0,60,'…')) ?></div><?php endif; ?>
  </td>
  <td><?= badge($r->status) ?></td>
  <td style="font-size:12px;color:var(--fg2)"><?= ago($r->created_at) ?></td>
  <td style="font-size:12px"><?= e($r->resolver_name??'—') ?><?php if($r->resolved_at): ?><div style="font-size:11px;color:var(--fg2)"><?= date('d M H:i',strtotime($r->resolved_at)) ?></div><?php endif; ?></td>
  <td>
    <?php if($r->status==='pending'): ?>
    <button onclick="openResolve(<?= $r->id ?>,'approve')" class="btn btn-xs btn-success"><i class="fa-solid fa-check"></i></button>
    <button onclick="openResolve(<?= $r->id ?>,'reject')" class="btn btn-xs btn-danger"><i class="fa-solid fa-times"></i></button>
    <?php else: ?>
    <span style="font-size:12px;color:var(--fg2)"><?= e(mb_strimwidth($r->resolution??'',0,30,'…')) ?></span>
    <?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>

<?php if($pages>1): ?>
<div style="display:flex;justify-content:center;gap:5px;padding:14px">
  <?php for($p=1;$p<=$pages;$p++): ?>
  <a href="?filter=<?= e($filter) ?>&type=<?= urlencode($typeFilter) ?>&q=<?= urlencode($search) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p===$page?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>
<?php endif; ?>
</div>

<!-- Resolve Modal -->
<div class="modal-overlay" id="resolve-modal">
<div class="modal" style="max-width:420px">
  <div class="modal-header"><h3 id="resolve-modal-title">Resolve Request</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" id="resolve-action" value="">
    <input type="hidden" name="request_id" id="resolve-req-id" value="">
    <div class="form-group" style="padding:16px 18px">
      <label class="form-label">Resolution Note <small style="color:var(--fg2)">(shown to client)</small></label>
      <textarea name="resolution" class="form-control" rows="3" placeholder="Explain the decision…" required></textarea>
    </div>
    <div style="padding:0 18px 16px;display:flex;gap:8px">
      <button type="submit" id="resolve-btn" class="btn btn-primary">Submit</button>
      <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
    </div>
  </form>
</div>
</div>

<!-- Create Request Modal -->
<div class="modal-overlay" id="create-req-modal">
<div class="modal" style="max-width:480px">
  <div class="modal-header"><h3>Create Request</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div style="padding:16px 18px;display:flex;flex-direction:column;gap:12px">
      <div class="form-group"><label class="form-label">Client ID</label><input type="number" name="client_id" class="form-control" placeholder="Enter client ID" required></div>
      <div class="form-group"><label class="form-label">Request Type</label>
        <select name="request_type" class="form-control">
          <?php foreach($requestTypes as $t): ?><option value="<?= $t ?>"><?= ucwords(str_replace('_',' ',$t)) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-group"><label class="form-label">Title</label><input type="text" name="title" class="form-control" placeholder="Short summary" required></div>
      <div class="form-group"><label class="form-label">Description</label><textarea name="description" class="form-control" rows="3" placeholder="Details…"></textarea></div>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create</button>
    </div>
  </form>
</div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
function openResolve(id, action) {
  document.getElementById('resolve-req-id').value = id;
  document.getElementById('resolve-action').value = action;
  document.getElementById('resolve-modal-title').textContent = action==='approve' ? 'Approve Request #'+id : 'Reject Request #'+id;
  document.getElementById('resolve-btn').textContent = action==='approve' ? 'Approve' : 'Reject';
  document.getElementById('resolve-btn').className = 'btn ' + (action==='approve'?'btn-success':'btn-danger');
  document.getElementById('resolve-modal').classList.add('open');
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
