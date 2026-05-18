<?php
require_once __DIR__.'/../config.php';

// Must have pending 2FA state from login
if (empty($_SESSION['_2fa_pending_id'])) {
    header('Location: login.php'); exit;
}

$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $code   = preg_replace('/\D/', '', $_POST['code'] ?? '');
    $secret = $_SESSION['_2fa_secret'] ?? '';
    $adminId = (int)$_SESSION['_2fa_pending_id'];

    $valid = totp_verify($secret, $code);

    // Try backup codes if TOTP fails
    if (!$valid && strlen($code) === 8) {
        $brow = dbRow("SELECT backup_codes FROM crm_admin_2fa WHERE admin_id=?", [$adminId]);
        if ($brow && $brow->backup_codes) {
            $codes = json_decode($brow->backup_codes, true) ?: [];
            foreach ($codes as $i => $hash) {
                if (password_verify(strtoupper($code), $hash)) {
                    // Invalidate used backup code
                    unset($codes[$i]);
                    dbExec("UPDATE crm_admin_2fa SET backup_codes=? WHERE admin_id=?",
                        [json_encode(array_values($codes)), $adminId]);
                    $valid = true; break;
                }
            }
        }
    }

    if ($valid) {
        session_regenerate_id(true);
        $_SESSION['crm_admin_id']   = $_SESSION['_2fa_pending_id'];
        $_SESSION['crm_admin_name'] = $_SESSION['_2fa_pending_name'];
        $_SESSION['crm_admin_role'] = $_SESSION['_2fa_pending_role'];
        unset($_SESSION['_2fa_pending_id'],$_SESSION['_2fa_pending_name'],$_SESSION['_2fa_pending_role'],$_SESSION['_2fa_secret']);
        dbAffect("UPDATE crm_admins SET last_login=NOW() WHERE id=?", [$adminId]);
        session_write_close();
        header('Location: index.php'); exit;
    } else {
        $err = 'Invalid code. Try again or use a backup code.';
    }
}

$brand = CRM_BRAND;
?><!DOCTYPE html><html><head><title>2FA Verify — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body class="auth-page">
<div class="auth-wrap">
<div class="auth-box">
  <div class="logo">
    <i class="fa-solid fa-shield-halved"></i>
    <h1><?= e($brand) ?></h1>
    <p>Two-Factor Authentication</p>
  </div>
  <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-xmark"></i><?= e($err) ?></div><?php endif; ?>
  <p style="font-size:13px;color:var(--fg2);text-align:center;margin-bottom:20px">Enter the 6-digit code from your authenticator app, or an 8-character backup code.</p>
  <form method="POST">
    <?= csrf_field() ?>
    <div class="form-group" style="margin-bottom:20px">
      <label class="form-label">Authentication Code</label>
      <input type="text" name="code" class="form-control" placeholder="000000" maxlength="8"
             inputmode="numeric" autocomplete="one-time-code" required autofocus
             style="font-size:24px;letter-spacing:8px;text-align:center">
    </div>
    <button class="btn btn-primary" style="width:100%"><i class="fa-solid fa-check"></i> Verify</button>
  </form>
  <div style="text-align:center;margin-top:16px">
    <a href="login.php" style="font-size:12px;color:var(--fg2)">← Back to login</a>
  </div>
</div>
</div>
</body></html>
