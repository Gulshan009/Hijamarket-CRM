<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Leads contain real prospect PII — block in demo mode
if (isDemoMode()) { header('Location: index.php'); exit; }

$id = (int)($_GET['id']??0);
$lead = $id ? dbRow("SELECT * FROM crm_leads WHERE id=?",[$id]) : null;
if (!$lead) { header('Location: leads.php'); exit; }

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act=$_POST['action']??'';
    if ($act==='update') {
        dbAffect("UPDATE crm_leads SET first_name=?,last_name=?,email=?,phone=?,country=?,source=?,status=?,assigned_to=?,notes=?,last_contact=NOW() WHERE id=?",
            [trim($_POST['first_name']??''),trim($_POST['last_name']??''),trim($_POST['email']??''),trim($_POST['phone']??''),
             trim($_POST['country']??''),$_POST['source']??'website',$_POST['status']??'new',(int)($_POST['assigned_to']??0),
             trim($_POST['notes']??''),$id]);
        audit($admin->id,$admin->name,'lead_updated','lead',$id);
        $msg='Lead updated.'; $msgType='success';
        $lead=dbRow("SELECT * FROM crm_leads WHERE id=?",[$id]);
    } elseif ($act==='note') {
        $note=trim($_POST['note']??'');
        if ($note) {
            dbExec("INSERT INTO crm_lead_notes (lead_id,admin_id,admin_name,note) VALUES (?,?,?,?)",
                [$id,$admin->id,$admin->name,$note]);
            dbAffect("UPDATE crm_leads SET last_contact=NOW() WHERE id=?",[$id]);
            audit($admin->id,$admin->name,'lead_note_added','lead',$id);
            $msg='Note added.'; $msgType='success';
        }
    } elseif ($act==='convert') {
        $cid=dbExec("INSERT IGNORE INTO crm_clients (email,password,first_name,last_name,phone,country,status,email_verified) VALUES (?,?,?,?,?,?,'pending',1)",
            [$lead->email,'*LOCKED*',$lead->first_name,$lead->last_name,$lead->phone,$lead->country]);
        if ($cid) {
            dbAffect("UPDATE crm_leads SET status='converted',converted_client_id=? WHERE id=?",[$cid,$id]);
            $lead=dbRow("SELECT * FROM crm_leads WHERE id=?",[$id]);
            audit($admin->id,$admin->name,'lead_converted','lead',$id,"Client #$cid");
            $token    = generatePasswordResetToken($lead->email);
            $resetUrl = USER_URL.'/reset_password.php?token='.urlencode($token);
            $emailSent = sendPasswordResetEmail($lead->email, $lead->first_name, $resetUrl);
            $msg="Converted! Client #$cid created. ".($emailSent?"Password-setup email sent to {$lead->email}.":'Email failed — share reset link: '.e($resetUrl)); $msgType='success';
        } else { $msg='Email already registered.'; $msgType='danger'; }
    }
}

$notes  = dbRows("SELECT * FROM crm_lead_notes WHERE lead_id=? ORDER BY created_at DESC",[$id]);
$admins = dbRows("SELECT id,name FROM crm_admins ORDER BY name");

$pageTitle='Lead: '.e($lead->first_name.' '.$lead->last_name);
$pageSection='leads';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-user-plus"></i><?= e($lead->first_name.' '.$lead->last_name) ?></h1>
    <div class="breadcrumb"><a href="leads.php">Leads</a> → <?= e($lead->email) ?></div></div>
  <div class="flex-row">
    <?php if($lead->status!=='converted'): ?>
    <form method="POST"><<?= csrf_field() ?><input type="hidden" name="action" value="convert">
      <button class="btn btn-success" onclick="return confirm('Convert to client account?')"><i class="fa-solid fa-user-check"></i> Convert to Client</button>
    </form>
    <?php else: ?>
    <a href="client_view.php?id=<?= $lead->converted_client_id ?>" class="btn btn-success"><i class="fa-solid fa-user"></i> View Client</a>
    <?php endif; ?>
    <a href="leads.php" class="btn btn-outline">← Back</a>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="grid-2" style="gap:18px;align-items:start">

<!-- Edit Form -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-edit"></i>Lead Details</h2></div>
  <div class="card-body">
    <form method="POST">
      <?= csrf_field() ?><input type="hidden" name="action" value="update">
      <div class="grid-2" style="gap:12px">
        <div class="form-group"><label>First Name</label><input name="first_name" value="<?= e($lead->first_name) ?>" class="form-control" required></div>
        <div class="form-group"><label>Last Name</label><input name="last_name" value="<?= e($lead->last_name) ?>" class="form-control"></div>
        <div class="form-group"><label>Email</label><input name="email" type="email" value="<?= e($lead->email) ?>" class="form-control"></div>
        <div class="form-group"><label>Phone</label><input name="phone" value="<?= e($lead->phone) ?>" class="form-control"></div>
        <div class="form-group"><label>Country</label><input name="country" value="<?= e($lead->country) ?>" class="form-control"></div>
        <div class="form-group"><label>Source</label>
          <select name="source" class="form-control">
            <?php foreach(['website','referral','social','phone','email','other'] as $s): ?>
            <option value="<?= $s ?>" <?= $lead->source===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Status</label>
          <select name="status" class="form-control">
            <?php foreach(['new','contacted','qualified','converted','lost'] as $s): ?>
            <option value="<?= $s ?>" <?= $lead->status===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Assigned To</label>
          <select name="assigned_to" class="form-control">
            <option value="0">Unassigned</option>
            <?php foreach($admins as $a): ?>
            <option value="<?= $a->id ?>" <?= $lead->assigned_to==$a->id?'selected':'' ?>><?= e($a->name) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"><?= e($lead->notes) ?></textarea></div>
      <button class="btn btn-primary" type="submit">Save Changes</button>
    </form>
  </div>
</div>

<!-- Notes / Timeline -->
<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-info-circle"></i>Lead Info</h2></div>
    <div class="card-body" style="font-size:13px">
      <div style="display:flex;flex-direction:column;gap:8px">
        <div><span style="color:var(--muted)">Status:</span> <?= badge($lead->status) ?></div>
        <div><span style="color:var(--muted)">Source:</span> <?= e($lead->source) ?></div>
        <div><span style="color:var(--muted)">Last Contact:</span> <?= $lead->last_contact?ago($lead->last_contact):'Never' ?></div>
        <div><span style="color:var(--muted)">Created:</span> <?= ago($lead->created_at) ?></div>
        <?php if($lead->status==='converted'&&$lead->converted_client_id): ?>
        <div><span style="color:var(--muted)">Client:</span> <a href="client_view.php?id=<?= $lead->converted_client_id ?>" style="color:var(--acc)">#<?= $lead->converted_client_id ?></a></div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-comment"></i>Activity Notes</h2></div>
    <div class="card-body">
      <form method="POST" style="margin-bottom:14px">
        <?= csrf_field() ?><input type="hidden" name="action" value="note">
        <textarea name="note" class="form-control" rows="3" placeholder="Write a note…"></textarea>
        <button class="btn btn-primary btn-sm" style="margin-top:8px" type="submit"><i class="fa-solid fa-plus"></i> Add Note</button>
      </form>
      <?php if(!$notes): ?><div class="empty"><p>No notes yet</p></div>
      <?php else: ?>
      <div style="display:flex;flex-direction:column;gap:10px">
        <?php foreach($notes as $n): ?>
        <div class="notif-item">
          <div class="tbl-sub" style="margin-bottom:4px"><strong><?= e($n->admin_name) ?></strong> · <?= ago($n->created_at) ?></div>
          <div><?= nl2br(e($n->note)) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
