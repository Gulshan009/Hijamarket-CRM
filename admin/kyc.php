<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $docId    = (int)($_POST['doc_id'] ?? 0);
    $action   = $_POST['action'] ?? '';
    $clientId = (int)($_POST['client_id'] ?? 0);

    // Manual KYC override — superadmin only + reason required
    if ($action === 'override_kyc' && $clientId) {
        if ($admin->role !== 'superadmin') {
            $msg = 'Manual KYC override requires superadmin access.'; $msgType = 'danger';
        } else {
            $reason = trim($_POST['override_reason'] ?? '');
            if (!$reason) { $msg='Override reason is required.'; $msgType='danger'; }
            else {
                dbAffect("UPDATE crm_clients SET kyc_status='approved' WHERE id=?", [$clientId]);
                $_kycdmo = isDemoMode() ? ' AND is_demo=1' : '';
                $c = dbRow("SELECT first_name,last_name,email FROM crm_clients WHERE id=?$_kycdmo", [$clientId]);
                audit($admin->id, $admin->name, 'kyc_manual_override', 'client', $clientId,
                    "MANUAL OVERRIDE — ".($c ? $c->first_name.' '.$c->last_name : "client #$clientId").
                    " — Reason: $reason");
                notify('client', $clientId, 'KYC Approved', 'Your identity verification has been approved.');
                fireEventNotification('kyc_approved',['client_id'=>$clientId]);
                $msg = "KYC manually approved for client #{$clientId}."; $msgType = 'success';
            }
        }
    }

    // Document expiry date update
    if ($action === 'set_expiry' && $docId) {
        $expiry = trim($_POST['doc_expiry_date'] ?? '');
        if ($expiry && strtotime($expiry) !== false) {
            dbAffect("UPDATE crm_documents SET doc_expiry_date=? WHERE id=?",[$expiry,$docId]);
            $msg="Document expiry date set to ".date('d M Y',strtotime($expiry)).'.'; $msgType='success';
        }
    }

    $doc = $docId ? dbRow("SELECT * FROM crm_documents WHERE id=?", [$docId]) : null;

    if ($doc) {
        if ($action==='approve') {
            dbAffect("UPDATE crm_documents SET status='approved',reviewed_by=?,reviewed_at=NOW() WHERE id=?",[$admin->id,$docId]);
        } elseif ($action==='reject') {
            $reason = trim($_POST['reason']??'');
            dbAffect("UPDATE crm_documents SET status='rejected',reviewed_by=?,reviewed_at=NOW(),reject_reason=? WHERE id=?",[$admin->id,$reason,$docId]);
        }
        // Update client KYC status based on remaining docs
        $pending = dbCount("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='pending'",[(int)$doc->client_id]);
        $rejected = dbCount("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='rejected'",[(int)$doc->client_id]);
        $approved = dbCount("SELECT COUNT(*) FROM crm_documents WHERE client_id=? AND status='approved'",[(int)$doc->client_id]);
        $total    = dbCount("SELECT COUNT(*) FROM crm_documents WHERE client_id=?",[(int)$doc->client_id]);

        if ($rejected>0 && $pending==0) {
            dbAffect("UPDATE crm_clients SET kyc_status='rejected' WHERE id=?",[(int)$doc->client_id]);
            notify('client',(int)$doc->client_id,'KYC Update','One of your documents was rejected. Please re-upload.');
            fireEventNotification('kyc_rejected',['client_id'=>(int)$doc->client_id,'reason'=>$reason??'Review required']);
        } elseif ($pending==0 && $approved>0) {
            dbAffect("UPDATE crm_clients SET kyc_status='approved' WHERE id=?",[  (int)$doc->client_id]);
            notify('client',(int)$doc->client_id,'KYC Approved','Your identity verification has been approved!');
            fireEventNotification('kyc_approved',['client_id'=>(int)$doc->client_id]);
            // Send client a congratulation email
            $_kc = dbRow("SELECT first_name,last_name,email FROM crm_clients WHERE id=?",[  (int)$doc->client_id]);
            if ($_kc && $_kc->email) {
                $brand = setting('brand_name',CRM_BRAND);
                $kycBody = "<p>Hi {$_kc->first_name},</p><p>Great news! Your identity verification (KYC) has been <strong style='color:#10b981'>approved</strong>.</p><p>You can now make deposits and withdrawals without restrictions. Thank you for completing the verification process.</p>";
                sendEmail($_kc->email, "KYC Verification Approved — {$brand}", emailTemplate('KYC Approved ✓', $kycBody, $brand), "{$_kc->first_name} {$_kc->last_name}");
            }
        }
        $msg="Document #$docId ".($action==='approve'?'approved':'rejected').'.'; $msgType=$action==='approve'?'success':'warning';
    }
}

$status  = $_GET['status']??'pending';
$search  = trim($_GET['q']??'');
$page    = max(1,(int)($_GET['p']??1));
$perPage = 24;
$where   = 'WHERE 1=1'; $params=[];
if (isDemoMode()) { $where.=' AND d.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)'; }
if ($status && $status!=='all' && $status!=='override') { $where.=' AND d.status=?'; $params[]=$status; }
if ($search) { $where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR d.doc_type LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s]); }

$total = $status==='override' ? 0 : (int)dbVal("SELECT COUNT(*) FROM crm_documents d LEFT JOIN crm_clients c ON c.id=d.client_id $where",$params);
$docs  = ($status==='override') ? [] : dbRows("SELECT d.*,c.first_name,c.last_name,c.email FROM crm_documents d LEFT JOIN crm_clients c ON c.id=d.client_id $where ORDER BY d.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages = max(1,ceil($total/$perPage));

$cnt = [];
foreach(['pending','approved','rejected'] as $s)
    $cnt[$s] = dbCount("SELECT COUNT(*) FROM crm_documents WHERE status=?",[$s]);

// Clients eligible for manual override (no approved docs, not already approved)
$overrideClients = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.kyc_status,
            (SELECT COUNT(*) FROM crm_documents d WHERE d.client_id=c.id) AS doc_count
     FROM crm_clients c
     WHERE c.kyc_status != 'approved'
     ORDER BY c.created_at DESC LIMIT 100"
);

$pageTitle='KYC Review'; $pageSection='kyc';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-id-card-clip"></i>KYC Document Review</h1></div></div>

<div class="summary-strip">
  <a href="?status=pending"  class="<?= $status=='pending'?'active':'' ?>">Pending <span class="badge badge-orange"><?= $cnt['pending'] ?></span></a>
  <a href="?status=approved" class="<?= $status=='approved'?'active':'' ?>">Approved <span class="badge badge-green"><?= $cnt['approved'] ?></span></a>
  <a href="?status=rejected" class="<?= $status=='rejected'?'active':'' ?>">Rejected <span class="badge badge-red"><?= $cnt['rejected'] ?></span></a>
  <a href="?status=all"      class="<?= $status=='all'?'active':'' ?>">All</a>
  <a href="?status=override" class="<?= $status=='override'?'active':'' ?>" title="Approve KYC without documents"><i class="fa-solid fa-user-check"></i> Manual Override</a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<?php if($status === 'override'): ?>
<!-- ── Manual KYC Override Panel ── -->
<div class="card" style="margin-bottom:18px">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <h2><i class="fa-solid fa-user-check"></i> Manual KYC Override</h2>
    <span style="font-size:12px;color:var(--muted)">For special cases — no document required</span>
  </div>
  <div style="padding:12px 16px;background:rgba(245,158,11,0.05);border-bottom:1px solid var(--bor);font-size:13px">
    <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b"></i>
    Use this only for <strong>special cases</strong> where you need to approve a client's KYC without uploaded documents.
    All overrides are recorded in the Audit Log.
  </div>
  <?php if(!$overrideClients): ?>
  <div class="empty"><i class="fa-solid fa-circle-check"></i><p>All clients are already KYC approved.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>Client</th><th>Email</th><th>KYC Status</th><th>Docs Uploaded</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach($overrideClients as $oc): ?>
    <tr>
      <td><strong><?= e($oc->first_name.' '.$oc->last_name) ?></strong></td>
      <td style="font-size:13px;color:var(--muted)"><?= e($oc->email) ?></td>
      <td><?= badge($oc->kyc_status ?: 'none') ?></td>
      <td style="text-align:center">
        <?php if($oc->doc_count > 0): ?>
        <span style="color:#f59e0b"><?= (int)$oc->doc_count ?> docs</span>
        <?php else: ?>
        <span style="color:var(--muted)">None</span>
        <?php endif; ?>
      </td>
      <td>
        <button class="btn btn-xs btn-success" onclick="openOverride(<?= $oc->id ?>, '<?= addslashes(e($oc->first_name.' '.$oc->last_name)) ?>')">
          <i class="fa-solid fa-user-check"></i> Approve KYC
        </button>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php else: ?>

<div class="card">
  <div class="card-header" style="gap:10px;flex-wrap:wrap">
    <h2><i class="fa-solid fa-folder-open"></i><?= number_format($total) ?> documents</h2>
    <form method="get" style="display:flex;gap:8px;align-items:center;flex:1;max-width:380px">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="text" name="q" class="form-control" placeholder="Search client name / email / doc type…" value="<?= e($search) ?>">
      <button type="submit" class="btn btn-primary" style="padding:6px 14px"><i class="fa-solid fa-magnifying-glass"></i></button>
      <?php if($search): ?><a href="?status=<?= e($status) ?>" class="btn btn-outline" style="padding:6px 12px">✕</a><?php endif; ?>
    </form>
  </div>
  <?php if(!$docs): ?><div class="empty"><i class="fa-solid fa-folder-open"></i><p>No documents found.</p></div><?php else: ?>
  <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px;padding:16px">
    <?php foreach($docs as $d):
      $ext = strtolower(pathinfo($d->stored_name??'', PATHINFO_EXTENSION));
      $isImg = in_array($ext,['jpg','jpeg','png','gif','webp']);
    ?>
    <div class="card" style="margin:0;padding:0;overflow:hidden">
      <!-- Preview -->
      <?php
        $kycProxyUrl = '/uploads/kyc/'.rawurlencode($d->stored_name??'');
      ?>
      <?php if($isImg): ?>
      <a href="<?= $kycProxyUrl ?>" target="_blank">
        <img src="<?= $kycProxyUrl ?>" alt="document" style="width:100%;height:160px;object-fit:cover;border-bottom:1px solid var(--bor)"
             onerror="this.style.display='none';this.nextElementSibling.style.display='flex'">
        <div style="display:none;height:160px;align-items:center;justify-content:center;border-bottom:1px solid var(--bor);background:var(--inp)">
          <div style="text-align:center;color:var(--fg2)"><i class="fa-solid fa-image-slash" style="font-size:32px;opacity:.4"></i><div style="font-size:11px;margin-top:6px">Preview unavailable</div></div>
        </div>
      </a>
      <?php else: ?>
      <a href="<?= $kycProxyUrl ?>" target="_blank" style="display:flex;height:160px;background:var(--inp);align-items:center;justify-content:center;text-decoration:none;border-bottom:1px solid var(--bor)">
        <div style="text-align:center;color:var(--fg2)"><i class="fa-solid fa-file-pdf" style="font-size:48px;color:var(--red)"></i><div style="font-size:12px;margin-top:8px">Click to view</div></div>
      </a>
      <?php endif; ?>

      <div style="padding:12px">
        <div style="font-weight:600;margin-bottom:4px"><?= e(ucwords(str_replace('_',' ',$d->doc_type??''))) ?></div>
        <div style="font-size:12px;color:var(--fg2);margin-bottom:2px"><?= e($d->first_name.' '.$d->last_name) ?></div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:8px"><?= e($d->email??'') ?></div>
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
          <?= badge($d->status) ?>
          <span style="font-size:11px;color:var(--fg2)"><?= date('d M Y',strtotime($d->created_at)) ?></span>
        </div>
        <?php if($d->reject_reason): ?><div style="font-size:11px;color:var(--red);margin-bottom:8px"><?= e($d->reject_reason) ?></div><?php endif; ?>
        <?php if($d->status==='pending'): ?>
        <div style="display:flex;gap:8px">
          <form method="post" style="flex:1">
            <?= csrf_field() ?><input type="hidden" name="doc_id" value="<?= $d->id ?>"><input type="hidden" name="action" value="approve">
            <button type="submit" class="btn btn-success" style="width:100%;font-size:12px"><i class="fa-solid fa-check"></i> Approve</button>
          </form>
          <button onclick="openReject(<?= $d->id ?>)" class="btn btn-danger" style="flex:1;font-size:12px"><i class="fa-solid fa-xmark"></i> Reject</button>
        </div>
        <?php else: ?>
        <a href="client_view.php?id=<?= $d->client_id ?>" class="btn btn-outline" style="width:100%;font-size:12px;text-align:center">View Client</a>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php if($pages > 1): ?>
  <div class="pg">
    <div class="pg-info">Page <?= $page ?> of <?= $pages ?> &middot; <?= number_format($total) ?> total</div>
    <div class="pg-btns">
      <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
      <a href="?status=<?= urlencode($status) ?>&q=<?= urlencode($search) ?>&p=<?= $i ?>"
         class="pg-btn<?= $i===$page?' active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Reject Modal -->
<div class="modal-overlay" id="reject-modal">
<div class="modal" style="max-width:400px">
  <div class="modal-header"><h3><i class="fa-solid fa-xmark-circle"></i>Reject Document</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="doc_id" id="rej-doc-id"><input type="hidden" name="action" value="reject">
    <div class="form-group" style="margin-bottom:16px"><label class="form-label">Reason</label><textarea name="reason" class="form-control" rows="3" placeholder="e.g. Document is blurry, expired, or incorrect type"></textarea></div>
    <div class="modal-footer"><button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button><button type="submit" class="btn btn-danger">Reject</button></div>
  </form>
</div></div>

<?php endif; // end override/docs if-else ?>

<!-- Manual Override Modal -->
<div class="modal-overlay" id="override-modal">
<div class="modal" style="max-width:420px">
  <div class="modal-header"><h3><i class="fa-solid fa-user-check"></i> Manual KYC Approval</h3><button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button></div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="override_kyc">
    <input type="hidden" name="client_id" id="override-client-id">
    <input type="hidden" name="status" value="override">
    <div style="padding:16px">
      <p style="margin:0 0 12px;font-size:14px">Approving KYC for: <strong id="override-client-name"></strong></p>
      <div class="form-group" style="margin-bottom:0"><label class="form-label">Reason / Notes <span style="color:var(--fg2);font-size:12px">(optional)</span></label>
        <textarea name="override_reason" class="form-control" rows="3" placeholder="e.g. Verified via video call, physical document review, etc."></textarea>
      </div>
    </div>
    <div class="modal-footer">
      <button type="button" onclick="this.closest('.modal-overlay').classList.remove('open')" class="btn btn-outline">Cancel</button>
      <button type="submit" class="btn btn-success"><i class="fa-solid fa-check"></i> Approve KYC</button>
    </div>
  </form>
</div></div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openReject(id){document.getElementById('rej-doc-id').value=id;document.getElementById('reject-modal').classList.add('open');}
function openOverride(clientId, name){
    document.getElementById('override-client-id').value = clientId;
    document.getElementById('override-client-name').textContent = name;
    document.getElementById('override-modal').classList.add('open');
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
