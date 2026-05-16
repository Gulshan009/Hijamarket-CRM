<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    if ($act==='update') {
        dbAffect("UPDATE crm_ibs SET name=?,phone=?,country=? WHERE id=?",
            [trim($_POST['name']??''),trim($_POST['phone']??''),trim($_POST['country']??''),$ib->id]);
        $msg='Profile updated.'; $msgType='success';
        $ib = dbRow("SELECT id,email,name,referral_code,status,total_commission,withdrawn_commission FROM crm_ibs WHERE id=?",[$ib->id]);
    } elseif ($act==='change_password') {
        $cur  = $_POST['current_password']??'';
        $new1 = $_POST['new_password']??'';
        $new2 = $_POST['confirm_password']??'';
        $row  = dbRow("SELECT password FROM crm_ibs WHERE id=?",[$ib->id]);
        if (!password_verify($cur,$row->password??'')) { $msg='Current password is incorrect.'; $msgType='danger'; }
        elseif (strlen($new1)<6) { $msg='New password must be at least 6 characters.'; $msgType='danger'; }
        elseif ($new1!==$new2) { $msg='Passwords do not match.'; $msgType='danger'; }
        else { dbAffect("UPDATE crm_ibs SET password=? WHERE id=?",[password_hash($new1,PASSWORD_BCRYPT),$ib->id]); $msg='Password changed.'; $msgType='success'; }
    }
}

$full = dbRow("SELECT * FROM crm_ibs WHERE id=?",[$ib->id]);
$pendingComm = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",[$ib->id]);

$pageTitle='Profile'; $pageSection='profile';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-user-gear"></i>My Profile</h1></div></div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="grid-2col" style="align-items:start">

<!-- Profile Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-id-card"></i>Personal Info</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="update">
    <div class="form-group"><label class="form-label">Full Name</label><input type="text" name="name" class="form-control" required value="<?= e($full->name??'') ?>"></div>
    <div class="form-group"><label class="form-label">Email (read-only)</label><input type="email" class="form-control" value="<?= e($full->email??'') ?>" readonly style="opacity:.7"></div>
    <div class="form-group"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control" value="<?= e($full->phone??'') ?>"></div>
    <div class="form-group"><label class="form-label">Country</label><input type="text" name="country" class="form-control" value="<?= e($full->country??'') ?>"></div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save Changes</button>
  </form>
</div>

<div>
<!-- IB Stats -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Account Info</h2></div>
  <div class="info-table">
    <div class="info-row"><div class="info-key">Referral Code</div><div class="info-val"><code style="font-size:18px;color:var(--acc)"><?= e($full->referral_code??'') ?></code></div></div>
    <div class="info-row"><div class="info-key">Status</div><div class="info-val"><?= badge($full->status) ?></div></div>
    <div class="info-row"><div class="info-key">Available Balance</div><div class="info-val"><strong style="color:var(--ora)"><?= money($pendingComm) ?></strong></div></div>
    <div class="info-row"><div class="info-key">Total Paid Out</div><div class="info-val"><?= money($full->withdrawn_commission??0) ?></div></div>
    <div class="info-row"><div class="info-key">Member Since</div><div class="info-val"><?= date('d M Y',strtotime($full->created_at)) ?></div></div>
  </div>
</div>

<!-- Change Password -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-lock"></i>Change Password</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="change_password">
    <div class="form-group"><label class="form-label">Current Password</label><input type="password" name="current_password" class="form-control" required></div>
    <div class="form-group"><label class="form-label">New Password</label><input type="password" name="new_password" class="form-control" required minlength="6"></div>
    <div class="form-group"><label class="form-label">Confirm New Password</label><input type="password" name="confirm_password" class="form-control" required minlength="6"></div>
    <button type="submit" class="btn btn-warning btn-block"><i class="fa-solid fa-key"></i> Change Password</button>
  </form>
</div>

</div></div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
