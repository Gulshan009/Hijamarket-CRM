<?php
require_once __DIR__.'/../config.php';

$token  = trim($_GET['token'] ?? '');
$email  = $token ? validatePasswordResetToken($token) : null;
$err    = $success = '';

// Token was just consumed — store email in session so the POST can use it
// (validatePasswordResetToken marks it used on first call, so we session it)
if ($email && empty($_SESSION['_pwreset_email'])) {
    $_SESSION['_pwreset_email'] = $email;
}
$email = $_SESSION['_pwreset_email'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check() && $email) {
    $new1 = $_POST['password'] ?? '';
    $new2 = $_POST['confirm']  ?? '';
    if (strlen($new1) < 8)       { $err = 'Password must be at least 8 characters.'; }
    elseif ($new1 !== $new2)     { $err = 'Passwords do not match.'; }
    else {
        dbAffect("UPDATE crm_clients SET password=?,email_verified=1 WHERE email=?",
            [password_hash($new1, PASSWORD_BCRYPT), $email]);
        unset($_SESSION['_pwreset_email']);
        $success = 'Your password has been set. You can now log in.';
        $email   = null; // hide the form
    }
} elseif (!$email && !$success) {
    $err = 'This reset link is invalid or has expired. Please request a new one.';
}

$brand = defined('CRM_BRAND') ? CRM_BRAND : 'ForexCRM';
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Set Password — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body class="auth-page">
<div class="auth-wrap">
  <div class="auth-box" style="max-width:400px">
    <div class="auth-brand"><i class="fa-solid fa-key"></i><?= e($brand) ?></div>
    <h2 class="auth-title">Set Your Password</h2>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <?php if($success): ?>
    <div class="alert alert-success"><i class="fa-solid fa-check-circle"></i><?= e($success) ?>
      <br><a href="login.php" style="color:var(--acc)">Go to Login →</a>
    </div>
    <?php elseif($email): ?>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:18px">Setting password for <strong style="color:var(--fg)"><?= e($email) ?></strong>.</p>
    <form method="POST">
      <?= csrf_field() ?>
      <div class="form-group">
        <label class="form-label">New Password (min 8 characters)</label>
        <input type="password" name="password" class="form-control" required minlength="8" autofocus>
      </div>
      <div class="form-group">
        <label class="form-label">Confirm Password</label>
        <input type="password" name="confirm" class="form-control" required minlength="8">
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-lock"></i> Set Password</button>
    </form>
    <?php endif; ?>
    <p class="auth-footer"><a href="login.php">Back to Login</a></p>
  </div>
</div>
</body></html>
