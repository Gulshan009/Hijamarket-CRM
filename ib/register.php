<?php
require_once __DIR__.'/../config.php';
if (!empty($_SESSION['crm_ib_id'])) { header('Location: '.IB_BASE.'/index.php'); exit; }

$err = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $name    = trim($_POST['name']??'');
    $email   = strtolower(trim($_POST['email']??''));
    $phone   = trim($_POST['phone']??'');
    $country = trim($_POST['country']??'');
    $pass    = $_POST['password']??'';
    $confirm = $_POST['confirm_password']??'';

    if (!$name||!$email||!$pass) { $err='Please fill in all required fields.'; }
    elseif (!filter_var($email,FILTER_VALIDATE_EMAIL)) { $err='Invalid email address.'; }
    elseif (strlen($pass)<6) { $err='Password must be at least 6 characters.'; }
    elseif ($pass!==$confirm) { $err='Passwords do not match.'; }
    elseif (dbCount("SELECT COUNT(*) FROM crm_ibs WHERE email=?",[$email])>0) { $err='Email already registered.'; }
    else {
        // Resolve optional parent IB
        $parentCode = trim($_POST['parent_ib_code']??$_GET['parent']??'');
        $parentId   = 0;
        if ($parentCode !== '') {
            $parentId = (int)dbVal("SELECT id FROM crm_ibs WHERE referral_code=? AND status='active' LIMIT 1",[$parentCode]);
        }
        // Generate unique referral code
        do {
            $code = strtoupper(substr(preg_replace('/[^A-Z0-9]/','',$name),0,4)).mt_rand(1000,9999);
        } while (dbCount("SELECT COUNT(*) FROM crm_ibs WHERE referral_code=?",[$code])>0);

        try {
            $ibId = dbExec("INSERT INTO crm_ibs (email,password,name,phone,country,referral_code,commission_type,parent_ib_id,status) VALUES (?,?,?,?,?,?,'lot',?,'pending')",
                [$email,password_hash($pass,PASSWORD_BCRYPT),$name,$phone,$country,$code,$parentId]);
            notify('admin',0,'New IB Application',$name.' '.$email.' applied to be an IB partner.');
            header('Location: '.IB_URL.'/login.php?registered=1'); exit;
        } catch (\Throwable $dbEx) {
            error_log('[IB Register] DB error: '.$dbEx->getMessage());
            $err = 'Registration failed due to a server error. Please try again or contact support.';
        }
    }
}
$brand = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>IB Partner Application — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
<style>:root{--acc:#e09028;--acc2:#d48320;--acc-g:rgba(224,144,40,.12);--bor-acc:rgba(224,144,40,.25)}</style>
</head><body class="auth-page">
<div class="auth-wrap">
  <div class="auth-box" style="max-width:460px">
    <div class="auth-brand"><i class="fa-solid fa-handshake"></i><?= e($brand) ?> Partners</div>
    <h2 class="auth-title">Apply as IB Partner</h2>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <?php $parentPre = htmlspecialchars($_GET['parent']??$_POST['parent_ib_code']??'',ENT_QUOTES); ?>
      <input type="hidden" name="parent_ib_code" value="<?= $parentPre ?>">
      <?php if($parentPre): ?>
      <div class="alert alert-info" style="font-size:12px"><i class="fa-solid fa-sitemap"></i> You are registering under IB partner: <strong><?= $parentPre ?></strong></div>
      <?php endif; ?>
      <div class="form-group"><label class="form-label">Full Name *</label><input type="text" name="name" class="form-control" required value="<?= e($_POST['name']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Email *</label><input type="email" name="email" class="form-control" required value="<?= e($_POST['email']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control" value="<?= e($_POST['phone']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Country</label><input type="text" name="country" class="form-control" value="<?= e($_POST['country']??'') ?>"></div>
      <div class="form-row">
        <div class="form-group"><label class="form-label">Password *</label><input type="password" name="password" class="form-control" required minlength="6"></div>
        <div class="form-group"><label class="form-label">Confirm *</label><input type="password" name="confirm_password" class="form-control" required minlength="6"></div>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px"><i class="fa-solid fa-handshake"></i> Submit Application</button>
    </form>
    <p class="auth-footer">Already a partner? <a href="login.php">Sign in</a></p>
  </div>
</div>
</body></html>
