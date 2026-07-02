<?php
require_once __DIR__.'/../config.php';
if (!empty($_SESSION['crm_client_id'])) { header('Location: '.USER_BASE.'/index'); exit; }

$err = '';
$sent = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $email = strtolower(trim($_POST['email'] ?? ''));
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'Please enter a valid email address.';
    } else {
        $rlKey = loginRateKey('pwreset:'.$email);
        if (isRateLimited($rlKey, 3, 900)) {
            $err = 'Too many reset requests. Please wait 15 minutes and try again.';
        } else {
            recordLoginFail($rlKey);
            $cl = dbRow("SELECT id, first_name, email FROM crm_clients WHERE email=?", [$email]);
            if ($cl) {
                $token    = generatePasswordResetToken($cl->email);
                $resetUrl = USER_URL.'/reset_password.php?token='.urlencode($token);
                sendPasswordResetEmail($cl->email, $cl->first_name, $resetUrl);
            }
            // Always show the same message, whether or not the email exists,
            // to avoid leaking which addresses have accounts.
            $sent = true;
        }
    }
}

$brand = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: CRM_BRAND;
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Forgot Password — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body class="auth-page">
<div class="auth-wrap">
  <div class="auth-box">
    <div class="auth-brand"><i class="fa-solid fa-chart-pie"></i><?= e($brand) ?></div>

<?php if($sent): ?>
    <h2 class="auth-title">Check Your Email</h2>
    <div class="alert alert-success">
      <i class="fa-solid fa-check-circle"></i>
      If an account exists for that email, we've sent a password reset link. It expires in 2 hours.
    </div>
    <p class="auth-footer"><a href="login"><i class="fa-solid fa-arrow-left"></i> Back to login</a></p>
<?php else: ?>
    <h2 class="auth-title">Forgot Password</h2>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:16px;text-align:center">
      Enter your account email and we'll send you a link to reset your password.
    </p>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-group">
        <label class="form-label">Email Address</label>
        <input type="email" name="email" class="form-control" required autofocus value="<?= e($_POST['email']??'') ?>">
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px">
        <i class="fa-solid fa-paper-plane"></i> Send Reset Link
      </button>
    </form>
    <p class="auth-footer"><a href="login"><i class="fa-solid fa-arrow-left"></i> Back to login</a></p>
<?php endif; ?>
  </div>
</div>
</body></html>
