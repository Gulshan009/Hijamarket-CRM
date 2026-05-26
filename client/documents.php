<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

$docTypes = [
    'passport'       => 'Passport',
    'national_id'    => 'National ID',
    'driving_license'=> 'Driving License',
    'utility_bill'   => 'Utility Bill (address proof)',
    'bank_statement' => 'Bank Statement',
    'selfie'         => 'Selfie with ID',
    'other'          => 'Other Document',
];

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $docType = $_POST['doc_type']??'';
    if (!isset($docTypes[$docType])) { $msg='Invalid document type.'; $msgType='danger'; }
    elseif (empty($_FILES['document']['name'])) { $msg='Please select a file.'; $msgType='danger'; }
    else {
        $allowed  = ['jpg','jpeg','png','pdf','gif','webp'];
        $ext      = strtolower(pathinfo($_FILES['document']['name'], PATHINFO_EXTENSION));
        $maxSize  = 8 * 1024 * 1024; // 8MB
        if (!in_array($ext,$allowed)) { $msg='File type not allowed. Use JPG, PNG, or PDF.'; $msgType='danger'; }
        elseif ($_FILES['document']['size'] > $maxSize) { $msg='File too large. Max 8MB.'; $msgType='danger'; }
        elseif ($_FILES['document']['error']!==0) { $msg='Upload error. Please try again.'; $msgType='danger'; }
        else {
            $uploadDir = __DIR__.'/../uploads/kyc/';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
            $storedName = 'kyc_'.$client->id.'_'.$docType.'_'.uniqid().'.'.$ext;
            if (move_uploaded_file($_FILES['document']['tmp_name'], $uploadDir.$storedName)) {
                // Remove old pending/rejected doc of same type
                $old = dbRow("SELECT stored_name FROM crm_documents WHERE client_id=? AND doc_type=? AND status!='approved'",[$client->id,$docType]);
                if ($old && $old->stored_name && file_exists($uploadDir.$old->stored_name)) {
                    @unlink($uploadDir.$old->stored_name);
                }
                dbAffect("DELETE FROM crm_documents WHERE client_id=? AND doc_type=? AND status!='approved'",[$client->id,$docType]);
                dbExec("INSERT INTO crm_documents (client_id,doc_type,original_name,stored_name,file_size,status) VALUES (?,?,?,?,?,'pending')",
                    [$client->id,$docType,$_FILES['document']['name'],$storedName,$_FILES['document']['size']]);
                // Update KYC status to pending if was none
                if ($client->kyc_status==='none') {
                    dbAffect("UPDATE crm_clients SET kyc_status='pending' WHERE id=?",[$client->id]);
                }
                notify('admin',0,'New KYC Document',$client->first_name.' '.$client->last_name.' uploaded a '.($docTypes[$docType]??$docType).'.');
                $msg='Document uploaded successfully. Our team will review it shortly.'; $msgType='success';
            } else { $msg='Failed to save file. Please try again.'; $msgType='danger'; }
        }
    }
}

$myDocs = dbRows("SELECT * FROM crm_documents WHERE client_id=? ORDER BY created_at DESC",[$client->id]);
$full   = dbRow("SELECT kyc_status FROM crm_clients WHERE id=?",[$client->id]);

$pageTitle='KYC Documents'; $pageSection='documents';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-id-card"></i>Identity Verification</h1></div></div>

<?php if($full->kyc_status==='approved'): ?>
<div class="alert alert-success"><i class="fa-solid fa-shield-check"></i><strong>Identity Verified!</strong> Your account is fully verified.</div>
<?php elseif($full->kyc_status==='pending'): ?>
<div class="alert alert-warning"><i class="fa-solid fa-clock"></i><strong>Under Review:</strong> Your documents are being reviewed. This usually takes 1-2 business days.</div>
<?php else: ?>
<div class="alert alert-info"><i class="fa-solid fa-circle-info"></i>To verify your identity, please upload a government-issued photo ID and proof of address.</div>
<?php endif; ?>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:380px 1fr">

<!-- Upload Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-cloud-arrow-up"></i>Upload Document</h2></div>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="form-group">
      <label class="form-label">Document Type</label>
      <select name="doc_type" class="form-control" required>
        <option value="">— Select Document Type —</option>
        <?php foreach($docTypes as $key=>$label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label class="form-label">File <span style="color:var(--fg2);font-size:12px">(JPG, PNG, PDF — max 8MB)</span></label>
      <div class="upload-box" onclick="document.getElementById('doc-file').click()">
        <i class="fa-solid fa-id-card"></i>
        <p>Click to select document</p>
        <span id="doc-file-name" style="font-size:12px;color:var(--fg2)">No file selected</span>
      </div>
      <input type="file" id="doc-file" name="document" accept=".jpg,.jpeg,.png,.pdf,.gif,.webp" style="display:none" onchange="document.getElementById('doc-file-name').textContent=this.files[0]?this.files[0].name:'No file selected'">
    </div>
    <div class="card-padded" style="background:var(--bg2);border-radius:8px;margin-bottom:16px;font-size:12px;color:var(--fg2)">
      <strong style="color:var(--fg)">Requirements:</strong>
      <ul style="margin:6px 0 0 16px;padding:0">
        <li>Documents must be clear and readable</li>
        <li>All corners must be visible</li>
        <li>Photos must be recent (within 6 months)</li>
        <li>No black-and-white copies accepted</li>
      </ul>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-cloud-arrow-up"></i> Upload Document</button>
  </form>
</div>

<!-- My Documents -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-folder-open"></i>My Documents</h2></div>
  <?php if(!$myDocs): ?><div class="empty"><i class="fa-solid fa-folder-open"></i><p>No documents uploaded yet.<br>Upload your first document to start verification.</p></div><?php else: ?>
  <div class="doc-grid">
    <?php foreach($myDocs as $d):
      $ext   = strtolower(pathinfo($d->stored_name??'', PATHINFO_EXTENSION));
      $isImg = in_array($ext,['jpg','jpeg','png','gif','webp']);
    ?>
    <div class="doc-card">
      <?php if($isImg): ?>
      <a href="<?= USER_BASE.'/kyc_doc?f='.rawurlencode($d->stored_name??'') ?>" target="_blank" class="doc-card-file"><img src="<?= USER_BASE.'/kyc_doc?f='.rawurlencode($d->stored_name??'') ?>" class="doc-card-preview"></a>
      <?php else: ?>
      <a href="<?= USER_BASE.'/kyc_doc?f='.rawurlencode($d->stored_name??'') ?>" target="_blank" class="doc-card-file" style="display:flex;align-items:center;justify-content:center;height:130px;background:var(--bg2)"><i class="fa-solid fa-file-pdf" style="font-size:40px;color:var(--red)"></i></a>
      <?php endif; ?>
      <div class="doc-card-body">
        <div class="doc-card-type"><?= e($docTypes[$d->doc_type]??$d->doc_type) ?></div>
        <div class="doc-card-meta"><?= badge($d->status) ?></div>
        <?php if($d->reject_reason): ?><div class="doc-card-reason"><?= e($d->reject_reason) ?></div><?php endif; ?>
        <div class="doc-card-meta"><?= date('d M Y',strtotime($d->created_at)) ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
