<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

if (isDemoMode()) { header('Location: index.php'); exit; }

$pageTitle   = 'GDPR & Privacy';
$pageSection = 'gdpr';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'process_request') {
        $id     = (int)($_POST['request_id'] ?? 0);
        $status = in_array($_POST['status']??'', ['in_progress','completed','rejected']) ? $_POST['status'] : 'in_progress';
        $notes  = trim($_POST['admin_notes'] ?? '');
        dbAffect("UPDATE crm_data_requests SET status=?,admin_notes=?,processed_by=?,processed_at=? WHERE id=?",
            [$status, $notes, $admin->id, $status==='completed'?date('Y-m-d H:i:s'):null, $id]);

        // If erasure completed — anonymise the client
        if ($status === 'completed') {
            $req = dbRow("SELECT * FROM crm_data_requests WHERE id=?", [$id]);
            if ($req && $req->request_type === 'erasure') {
                $cid = (int)$req->client_id;
                $anon = 'deleted_'.md5($cid.time());
                dbAffect("UPDATE crm_clients SET
                    first_name='[Deleted]', last_name='[Deleted]',
                    email=?, phone='', country='',
                    city='', address='', notes='[Erasure requested - GDPR]',
                    status='suspended'
                    WHERE id=?", ["$anon@deleted.invalid", $cid]);
                // Remove KYC docs
                $docs = dbRows("SELECT file_path FROM crm_documents WHERE client_id=?", [$cid]);
                foreach ($docs as $d) {
                    $fp = UPLOAD_DIR . ltrim($d->file_path, '/');
                    if (file_exists($fp)) @unlink($fp);
                }
                dbAffect("DELETE FROM crm_documents WHERE client_id=?", [$cid]);
                audit($admin->id,$admin->name,'GDPR_ERASURE','client',$cid,"Data erased per GDPR request #$id");
            }
        }
        $_SESSION['flash'] = ['msg'=>'Request updated to: '.ucfirst($status),'type'=>'success'];
        header('Location: gdpr'); exit;

    } elseif ($act === 'save_settings') {
        saveSetting('gdpr_enabled',         isset($_POST['gdpr_enabled']) ? '1' : '0');
        saveSetting('gdpr_terms_version',   trim($_POST['terms_version'] ?? '1.0'));
        saveSetting('gdpr_privacy_version', trim($_POST['privacy_version'] ?? '1.0'));
        saveSetting('gdpr_dpo_email',       trim($_POST['dpo_email'] ?? ''));
        $_SESSION['flash'] = ['msg'=>'GDPR settings saved.','type'=>'success'];
        header('Location: gdpr'); exit;

    } elseif ($act === 'export_client_data') {
        $cid = (int)($_POST['client_id'] ?? 0);
        if (!$cid) { $_SESSION['flash']=['msg'=>'Invalid client.','type'=>'danger']; header('Location: gdpr'); exit; }
        // Build JSON data export
        $data = [
            'exported_at' => date('c'),
            'client'      => dbRow("SELECT id,first_name,last_name,email,phone,country,city,status,kyc_status,created_at FROM crm_clients WHERE id=?",$cid),
            'deposits'    => dbRows("SELECT id,amount,method,status,created_at FROM crm_deposits WHERE client_id=?",$cid),
            'withdrawals' => dbRows("SELECT id,amount,method,status,created_at FROM crm_withdrawals WHERE client_id=?",$cid),
            'tickets'     => dbRows("SELECT id,subject,status,created_at FROM crm_tickets WHERE client_id=?",$cid),
            'consents'    => dbRows("SELECT * FROM crm_consents WHERE client_id=?",$cid),
        ];
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="client_'.$cid.'_export_'.date('Ymd').'.json"');
        echo json_encode($data, JSON_PRETTY_PRINT);
        exit;
    }
}

// ── Data ──────────────────────────────────────────────────────────────────
$fStatus = $_GET['status'] ?? '';
$w = $fStatus ? "AND r.status=?" : '';
$p = $fStatus ? [$fStatus] : [];
$requests = dbRows("SELECT r.*, c.first_name, c.last_name, c.email FROM crm_data_requests r
    JOIN crm_clients c ON c.id=r.client_id WHERE 1=1 $w ORDER BY r.created_at DESC LIMIT 50", $p);

$consentStats = [
    'total_clients'   => (int)dbVal("SELECT COUNT(*) FROM crm_clients"),
    'marketing_email' => (int)dbVal("SELECT COUNT(*) FROM crm_consents WHERE consent_type='marketing_email' AND granted=1 AND revoked_at IS NULL"),
    'marketing_sms'   => (int)dbVal("SELECT COUNT(*) FROM crm_consents WHERE consent_type='marketing_sms' AND granted=1 AND revoked_at IS NULL"),
    'pending_requests'=> (int)dbVal("SELECT COUNT(*) FROM crm_data_requests WHERE status='pending'"),
];

$typeColors = ['export'=>'badge-info','erasure'=>'badge-red','rectification'=>'badge-orange','restriction'=>'badge-orange','portability'=>'badge-purple'];
$statusColors = ['pending'=>'badge-orange','in_progress'=>'badge-sky','completed'=>'badge-green','rejected'=>'badge-red'];

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-shield"></i> GDPR & Privacy</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Compliance<span class="breadcrumb-sep">›</span> GDPR</div>
  </div>
  <button class="btn btn-outline" onclick="openModal('modal-export')"><i class="fa-solid fa-download"></i> Export Client Data</button>
</div>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="val"><?= number_format($consentStats['total_clients']) ?></div>
    <div class="lbl">Total Clients</div>
  </div>
  <div class="stat-card green">
    <div class="val"><?= number_format($consentStats['marketing_email']) ?></div>
    <div class="lbl">Email Marketing Consented</div>
  </div>
  <div class="stat-card sky">
    <div class="val"><?= number_format($consentStats['marketing_sms']) ?></div>
    <div class="lbl">SMS Marketing Consented</div>
  </div>
  <div class="stat-card <?= $consentStats['pending_requests']>0?'orange':'' ?>">
    <div class="val"><?= $consentStats['pending_requests'] ?></div>
    <div class="lbl">Pending Requests</div>
  </div>
</div>

<!-- Requests table -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-inbox"></i> Data Subject Requests</h2>
    <form method="GET" style="display:flex;gap:8px">
      <select name="status" class="form-control" style="width:140px">
        <option value="">All Statuses</option>
        <?php foreach(['pending','in_progress','completed','rejected'] as $s): ?>
        <option value="<?= $s ?>" <?= $fStatus===$s?'selected':'' ?>><?= ucwords(str_replace('_',' ',$s)) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-outline btn-sm">Filter</button>
    </form>
  </div>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Client</th><th>Request Type</th><th>Status</th><th>Submitted</th><th>Notes</th><th>Actions</th></tr></thead>
      <tbody>
        <?php if (!$requests): ?>
        <tr><td colspan="6" class="empty" style="padding:40px">No data requests found.</td></tr>
        <?php endif; ?>
        <?php foreach ($requests as $r): ?>
        <tr>
          <td>
            <a href="client_view?id=<?= $r->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($r->first_name.' '.$r->last_name) ?></a>
            <div class="tbl-sub"><?= e($r->email) ?></div>
          </td>
          <td><span class="badge <?= $typeColors[$r->request_type] ?? 'badge-secondary' ?>"><?= ucfirst($r->request_type) ?></span></td>
          <td><span class="badge <?= $statusColors[$r->status] ?? 'badge-secondary' ?>"><?= ucwords(str_replace('_',' ',$r->status)) ?></span></td>
          <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i', strtotime($r->created_at)) ?><br><?= ago($r->created_at) ?></td>
          <td style="font-size:12px;max-width:220px;color:var(--fg2)"><?= e($r->notes ?: '—') ?></td>
          <td>
            <?php if ($r->status === 'pending' || $r->status === 'in_progress'): ?>
            <button class="btn btn-primary btn-xs" onclick="processRequest(<?= htmlspecialchars(json_encode($r)) ?>)">
              <i class="fa-solid fa-gavel"></i> Process
            </button>
            <?php endif; ?>
            <?php if ($r->request_type === 'export' && $r->status === 'completed'): ?>
            <form method="POST" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="export_client_data">
              <input type="hidden" name="client_id" value="<?= $r->client_id ?>">
              <button class="btn btn-sky btn-xs"><i class="fa-solid fa-download"></i> Download</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Settings -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i> GDPR Settings</h2></div>
  <form method="POST">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_settings">
    <div class="form-row cols4">
      <div class="form-group">
        <label>Terms Version</label>
        <input type="text" name="terms_version" class="form-control" value="<?= e(setting('gdpr_terms_version','1.0')) ?>">
      </div>
      <div class="form-group">
        <label>Privacy Policy Version</label>
        <input type="text" name="privacy_version" class="form-control" value="<?= e(setting('gdpr_privacy_version','1.0')) ?>">
      </div>
      <div class="form-group">
        <label>DPO Email</label>
        <input type="email" name="dpo_email" class="form-control" placeholder="dpo@yourcompany.com" value="<?= e(setting('gdpr_dpo_email','')) ?>">
      </div>
    </div>
    <label class="toggle-wrap">
      <input type="checkbox" name="gdpr_enabled" <?= setting('gdpr_enabled','1')==='1'?'checked':'' ?>>
      <span class="toggle-lbl">Enable GDPR consent collection on registration</span>
    </label>
    <div style="margin-top:12px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Settings</button>
    </div>
  </form>
</div>

<!-- Process modal -->
<div class="modal-overlay" id="modal-process">
  <div class="modal">
    <div class="modal-header"><h3><i class="fa-solid fa-gavel"></i> Process Data Request</h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="process_request">
      <input type="hidden" name="request_id" id="reqId">
      <div id="reqInfo" style="background:var(--inp);border:1px solid var(--bor);border-radius:8px;padding:12px;margin-bottom:14px;font-size:13px"></div>
      <div class="form-group">
        <label>Update Status</label>
        <select name="status" id="reqStatus" class="form-control">
          <option value="in_progress">In Progress</option>
          <option value="completed">Completed</option>
          <option value="rejected">Rejected</option>
        </select>
      </div>
      <div class="form-group">
        <label>Admin Notes</label>
        <textarea name="admin_notes" class="form-control" rows="4" placeholder="Describe the action taken…"></textarea>
      </div>
      <div class="alert alert-warning" id="erasureWarning" style="display:none">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <strong>Warning:</strong> Completing an erasure request will <strong>permanently anonymise</strong> client data and delete KYC documents. This cannot be undone.
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-process')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Confirm</button>
      </div>
    </form>
  </div>
</div>

<!-- Export modal -->
<div class="modal-overlay" id="modal-export">
  <div class="modal">
    <div class="modal-header"><h3><i class="fa-solid fa-download"></i> Export Client Data (GDPR)</h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="export_client_data">
      <div class="form-group">
        <label>Client ID</label>
        <input type="number" name="client_id" class="form-control" placeholder="Enter client ID" min="1" required>
      </div>
      <div class="form-hint">Exports all personal data as JSON (deposits, withdrawals, tickets, consents).</div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-export')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-download"></i> Export</button>
      </div>
    </form>
  </div>
</div>

<script>
function processRequest(r) {
  document.getElementById('reqId').value    = r.id;
  document.getElementById('reqStatus').value = r.status === 'pending' ? 'in_progress' : 'completed';
  document.getElementById('reqInfo').innerHTML = '<strong>'+r.first_name+' '+r.last_name+'</strong> ('+r.email+')<br>Request: <strong>'+r.request_type+'</strong> — Submitted: '+r.created_at;
  document.getElementById('erasureWarning').style.display = r.request_type === 'erasure' ? 'flex' : 'none';
  document.getElementById('reqStatus').onchange = function() {
    document.getElementById('erasureWarning').style.display = (r.request_type==='erasure'&&this.value==='completed') ? 'flex' : 'none';
  };
  openModal('modal-process');
}
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
