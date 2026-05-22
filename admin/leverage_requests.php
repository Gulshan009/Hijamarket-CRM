<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    $reqId = (int)($_POST['req_id']??0);

    if ($act==='approve' && $reqId) {
        $req = dbRow("SELECT lr.*,c.mt5_login FROM crm_leverage_requests lr JOIN crm_clients c ON c.id=lr.client_id WHERE lr.id=? AND lr.status='pending'",[$reqId]);
        if (!$req) { $msg='Request not found or already processed.'; $msgType='warning'; }
        else {
            $res = apiPut("/api/User/{$req->mt5_login}", ['leverage'=>(int)$req->requested_leverage]);
            if (!empty($res['success']) || (isset($res['retCode']) && $res['retCode']==0)) {
                $note = trim($_POST['admin_note']??'');
                dbAffect("UPDATE crm_leverage_requests SET status='approved',admin_note=?,processed_by=?,processed_at=NOW() WHERE id=?",
                    [$note,$admin->id,$reqId]);
                logClientEvent($req->client_id,'LEVERAGE_APPROVED',
                    "Leverage changed from 1:{$req->current_leverage} to 1:{$req->requested_leverage} by admin #{$admin->id}",$admin->id);
                audit($admin->id,$admin->name,'LEVERAGE_APPROVE','leverage_request',$reqId,
                    "Approved: 1:{$req->current_leverage}→1:{$req->requested_leverage} for login {$req->mt5_login}");
                notify('client',$req->client_id,'Leverage Request Approved',
                    "Your leverage change from 1:{$req->current_leverage} to 1:{$req->requested_leverage} has been approved.");
                $msg='Leverage change approved and applied to MT5.'; $msgType='success';
            } else {
                $errMsg = $res['message']??$res['error']??'MT5 error';
                $msg='Failed to apply leverage on MT5: '.e($errMsg); $msgType='danger';
            }
        }

    } elseif ($act==='reject' && $reqId) {
        $req = dbRow("SELECT * FROM crm_leverage_requests WHERE id=? AND status='pending'",[$reqId]);
        if (!$req) { $msg='Request not found.'; $msgType='warning'; }
        else {
            $note = trim($_POST['admin_note']??'Rejected by admin.');
            dbAffect("UPDATE crm_leverage_requests SET status='rejected',admin_note=?,processed_by=?,processed_at=NOW() WHERE id=?",
                [$note,$admin->id,$reqId]);
            logClientEvent($req->client_id,'LEVERAGE_REJECTED',
                "Leverage request 1:{$req->current_leverage}→1:{$req->requested_leverage} rejected. Note: $note",$admin->id);
            audit($admin->id,$admin->name,'LEVERAGE_REJECT','leverage_request',$reqId,"Rejected for login {$req->mt5_login}. Note: $note");
            notify('client',$req->client_id,'Leverage Request Rejected',
                "Your leverage change request (1:{$req->requested_leverage}) was not approved. Reason: $note");
            $msg='Request rejected.'; $msgType='success';
        }
    }
}

$filter = $_GET['status']??'pending';
$validFilters = ['pending','approved','rejected','all'];
if (!in_array($filter,$validFilters)) $filter='pending';

$_dlr  = isDemoMode() ? ' AND c.is_demo=1' : '';
$_dlrc = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$whereStatus = 'WHERE 1=1';
$params      = [];
if ($filter !== 'all') { $whereStatus .= ' AND lr.status=?'; $params[] = $filter; }
$whereStatus .= $_dlr;

$requests = dbRows(
    "SELECT lr.*,c.first_name,c.last_name,c.email,c.mt5_login AS login
     FROM crm_leverage_requests lr
     JOIN crm_clients c ON c.id=lr.client_id
     $whereStatus
     ORDER BY lr.created_at DESC
     LIMIT 200",
    $params
);

$pendingCount = dbCount("SELECT COUNT(*) FROM crm_leverage_requests WHERE status='pending'$_dlrc");

$pageTitle='Leverage Requests'; $pageSection='leverage_requests';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-sliders"></i>Leverage Requests
      <?php if($pendingCount): ?><span class="badge badge-orange" style="font-size:14px"><?= $pendingCount ?> pending</span><?php endif; ?>
    </h1>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= $msg ?></div><?php endif; ?>

<!-- Filter tabs -->
<div style="display:flex;gap:6px;margin-bottom:16px;flex-wrap:wrap">
  <?php foreach(['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','all'=>'All'] as $k=>$v): ?>
  <a href="?status=<?= $k ?>" class="tab-btn <?= $filter===$k?'active':'' ?>"><?= $v ?></a>
  <?php endforeach; ?>
</div>

<?php if(!$requests): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-check-double"></i><p>No <?= $filter ?> leverage requests.</p></div></div>
<?php else: ?>
<div class="card">
  <div class="table-wrap"><table>
    <thead>
      <tr>
        <th>#</th>
        <th>Client</th>
        <th>Login</th>
        <th>Current</th>
        <th>Requested</th>
        <th>Date</th>
        <th>Status</th>
        <th>Admin Note</th>
        <?php if($filter==='pending'): ?><th>Actions</th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php foreach($requests as $r): ?>
    <tr>
      <td style="color:var(--fg2);font-size:12px">#<?= $r->id ?></td>
      <td>
        <a href="client_view.php?id=<?= $r->client_id ?>" style="color:var(--acc)"><?= e($r->first_name.' '.$r->last_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($r->email) ?></div>
      </td>
      <td><code><?= $r->login ?></code></td>
      <td>1:<?= $r->current_leverage ?></td>
      <td style="font-weight:700;color:var(--acc)">1:<?= $r->requested_leverage ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($r->created_at)) ?></td>
      <td><?= badge($r->status) ?></td>
      <td style="font-size:12px;color:var(--fg2);max-width:180px"><?= e($r->admin_note??'—') ?></td>
      <?php if($filter==='pending'): ?>
      <td>
        <button class="btn btn-sm btn-primary" onclick="openAction(<?= $r->id ?>,'approve')"><i class="fa-solid fa-check"></i> Approve</button>
        <button class="btn btn-sm btn-danger" style="margin-top:4px" onclick="openAction(<?= $r->id ?>,'reject')"><i class="fa-solid fa-times"></i> Reject</button>
      </td>
      <?php endif; ?>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>

<!-- Action Modal -->
<div id="action-modal" class="modal-overlay" style="display:none">
  <div class="modal" style="max-width:420px">
    <div class="modal-header">
      <h3 id="modal-title">Process Request</h3>
      <button class="modal-close" onclick="closeModal()">×</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="req_id" id="modal-req-id">
      <input type="hidden" name="action" id="modal-action">
      <div class="form-group">
        <label class="form-label">Admin Note (optional)</label>
        <textarea name="admin_note" class="form-control" rows="3" placeholder="Reason or notes for the client..."></textarea>
      </div>
      <div style="display:flex;gap:10px;justify-content:flex-end">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" id="modal-submit" class="btn btn-primary">Confirm</button>
      </div>
    </form>
  </div>
</div>

<style>
.tab-btn{padding:8px 16px;border-radius:8px;border:1px solid var(--bor);background:transparent;color:var(--fg2);cursor:pointer;font-size:13px;font-weight:500;transition:.15s;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
.tab-btn.active,.tab-btn:hover{background:var(--acc);color:#fff;border-color:var(--acc)}
</style>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openAction(id,act){
  document.getElementById('modal-req-id').value=id;
  document.getElementById('modal-action').value=act;
  document.getElementById('modal-title').textContent=act==='approve'?'Approve Leverage Request':'Reject Leverage Request';
  document.getElementById('modal-submit').className='btn '+(act==='approve'?'btn-primary':'btn-danger');
  document.getElementById('modal-submit').textContent=act==='approve'?'Approve':'Reject';
  document.getElementById('action-modal').style.display='flex';
}
function closeModal(){document.getElementById('action-modal').style.display='none'}
document.getElementById('action-modal').addEventListener('click',function(e){if(e.target===this)closeModal()});
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
