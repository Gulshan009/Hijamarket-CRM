<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    if ($act==='update_profile') {
        $phone   = trim($_POST['phone']??'');
        $country = trim($_POST['country']??'');
        $city    = trim($_POST['city']??'');
        $address = trim($_POST['address']??'');
        dbAffect("UPDATE crm_clients SET phone=?,country=?,city=?,address=? WHERE id=?",
            [$phone,$country,$city,$address,$client->id]);
        $msg='Profile updated.'; $msgType='success';
        $client = dbRow("SELECT id,email,first_name,last_name,mt5_login,status,kyc_status,ib_id FROM crm_clients WHERE id=?",[$client->id]);
    } elseif ($act==='change_password') {
        $cur  = $_POST['current_password']??'';
        $new1 = $_POST['new_password']??'';
        $new2 = $_POST['confirm_password']??'';
        $row  = dbRow("SELECT password FROM crm_clients WHERE id=?",[$client->id]);
        if (!password_verify($cur,$row->password??'')) { $msg='Current password incorrect.'; $msgType='danger'; }
        elseif (strlen($new1)<6) { $msg='New password must be at least 6 characters.'; $msgType='danger'; }
        elseif ($new1!==$new2) { $msg='Passwords do not match.'; $msgType='danger'; }
        else { dbAffect("UPDATE crm_clients SET password=?,plain_password=? WHERE id=?",[password_hash($new1,PASSWORD_BCRYPT),$new1,$client->id]); $msg='Password changed.'; $msgType='success'; }
    }
}

$full = dbRow("SELECT * FROM crm_clients WHERE id=?",[$client->id]);

$pageTitle='Profile'; $pageSection='profile';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-user-gear"></i>My Profile</h1></div></div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="grid-2col" style="align-items:start">

<!-- Profile Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-id-card"></i>Personal Information</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="update_profile">
    <div class="form-row">
      <div class="form-group"><label class="form-label">First Name</label><input type="text" class="form-control" value="<?= e($full->first_name??'') ?>" readonly style="opacity:.7"></div>
      <div class="form-group"><label class="form-label">Last Name</label><input type="text" class="form-control" value="<?= e($full->last_name??'') ?>" readonly style="opacity:.7"></div>
    </div>
    <div class="form-group"><label class="form-label">Email</label><input type="email" class="form-control" value="<?= e($full->email??'') ?>" readonly style="opacity:.7"></div>
    <div class="form-group"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control" value="<?= e($full->phone??'') ?>"></div>
    <div class="form-group"><label class="form-label">Country</label><input type="text" name="country" class="form-control" value="<?= e($full->country??'') ?>"></div>
    <div class="form-group"><label class="form-label">City</label><input type="text" name="city" class="form-control" value="<?= e($full->city??'') ?>"></div>
    <div class="form-group"><label class="form-label">Address</label><textarea name="address" class="form-control" rows="2"><?= e($full->address??'') ?></textarea></div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save Changes</button>
  </form>
</div>

<div>
<!-- Account Status Card -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Account Status</h2></div>
  <div class="info-table">
    <div class="info-row"><div class="info-key">MT5 Accounts</div><div class="info-val">
      <?php $accts = getClientAccounts($full->id);
        if ($accts): foreach($accts as $_a): ?>
          <div><code><?= $_a->mt5_login ?></code><?= $_a->is_primary?' <span style="color:var(--acc);font-size:10px">PRIMARY</span>':'' ?><?= $_a->label?' <small style="color:var(--fg2)">'.e($_a->label).'</small>':'' ?></div>
        <?php endforeach; else: ?><span>-</span><?php endif; ?>
    </div></div>
    <div class="info-row"><div class="info-key">Account Status</div><div class="info-val"><?= badge($full->status) ?></div></div>
    <div class="info-row"><div class="info-key">KYC Status</div><div class="info-val"><?= badge($full->kyc_status) ?>
      <?php if($full->kyc_status!=='approved'): ?> <a href="documents.php" class="btn btn-xs btn-outline" style="margin-left:8px">Upload Docs</a><?php endif; ?>
    </div></div>
    <div class="info-row"><div class="info-key">Member Since</div><div class="info-val"><?= date('d M Y',strtotime($full->created_at)) ?></div></div>
    <div class="info-row"><div class="info-key">Last Login</div><div class="info-val"><?= $full->last_login?date('d M Y H:i',strtotime($full->last_login)):'—' ?></div></div>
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
</div>

</div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
