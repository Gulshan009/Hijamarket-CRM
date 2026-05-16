<?php
require_once __DIR__.'/../config.php';
if (!empty($_SESSION['crm_ib_id'])) { header('Location: '.IB_BASE.'/index.php'); exit; }

$err = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $email = strtolower(trim($_POST['email']??''));
    $pass  = $_POST['password']??'';
    if ($email && $pass) {
        $rlKey = loginRateKey($email);
        if (isRateLimited($rlKey)) {
            $err = 'Too many failed attempts. Please wait 15 minutes before trying again.';
        } else {
            $ib = dbRow("SELECT * FROM crm_ibs WHERE email=?",[$email]);
            if ($ib && password_verify($pass,$ib->password)) {
                clearLoginFails($rlKey);
                if ($ib->status==='suspended') { $err='Your partner account is suspended. Contact support.'; }
                elseif ($ib->status==='pending') { $err='Your account is pending approval. You will be notified when activated.'; }
                else {
                    session_regenerate_id(true);
                    $_SESSION['crm_ib_id']   = $ib->id;
                    $_SESSION['crm_ib_name'] = $ib->name;
                    dbAffect("UPDATE crm_ibs SET last_login=NOW() WHERE id=?",[$ib->id]);
                    session_write_close();
                    header('Location: '.IB_BASE.'/index.php'); exit;
                }
            } else {
                $fails = recordLoginFail($rlKey);
                $remaining = max(0, 5 - $fails);
                $err = $remaining > 0
                    ? 'Invalid email or password. '.$remaining.' attempt(s) remaining.'
                    : 'Too many failed attempts. Please wait 15 minutes before trying again.';
            }
        }
    } else { $err='Please fill in all fields.'; }
}
$brand = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>IB Login — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
<style>:root{--acc:#e09028;--acc2:#d48320;--acc-g:rgba(224,144,40,.12);--bor-acc:rgba(224,144,40,.25)}</style>
</head><body class="auth-page">
<div class="auth-wrap">
  <div class="auth-box">
    <div class="auth-brand"><i class="fa-solid fa-handshake"></i><?= e($brand) ?> Partners</div>
    <h2 class="auth-title">IB Partner Login</h2>
    <?php if(isset($_GET['err'])&&$_GET['err']==='suspended'): ?><div class="alert alert-danger">Your account is suspended.</div><?php endif; ?>
    <?php if(isset($_GET['registered'])): ?><div class="alert alert-success"><i class="fa-solid fa-check-circle"></i>Registration submitted! We'll review and activate your account.</div><?php endif; ?>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-group"><label class="form-label">Email</label><input type="email" name="email" class="form-control" required autofocus value="<?= e($_POST['email']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Password</label><input type="password" name="password" class="form-control" required></div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px">Sign In</button>
    </form>
    <p class="auth-footer">Not a partner yet? <a href="register.php">Apply here</a></p>
  </div>
</div>
</body></html>
