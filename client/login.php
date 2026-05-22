<?php
require_once __DIR__.'/../config.php';
if (!empty($_SESSION['crm_client_id'])) { header('Location: '.USER_BASE.'/index'); exit; }

$err = '';
$otpMode  = !empty($_SESSION['crm_otp_pending']);
$totpMode = !empty($_SESSION['crm_totp_pending']);

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {

    // ── Phase 2b: verify TOTP (authenticator app) ─────────────────
    if (!empty($_POST['totp_code']) && $totpMode) {
        // Strip spaces/dashes but keep alphanumeric (supports both 6-digit TOTP and 8-char backup codes)
        $rawCode  = strtoupper(preg_replace('/[\s\-]/', '', $_POST['totp_code'] ?? ''));
        $numCode  = preg_replace('/\D/', '', $rawCode); // digits only for TOTP
        $state    = $_SESSION['crm_totp_pending'];
        $cl       = dbRow("SELECT * FROM crm_clients WHERE id=?", [$state['id']]);
        $valid    = false;

        if ($cl && $cl->two_factor_enabled) {
            // Try 6-digit TOTP first
            if (strlen($numCode) === 6 && totp_verify($cl->two_factor_secret, $numCode)) {
                $valid = true;
            } else {
                // Try backup code (8-char hex, case-insensitive)
                $backups = json_decode($cl->two_factor_backup_codes ?? '[]', true) ?: [];
                $idx = array_search($rawCode, array_map('strtoupper', $backups));
                if ($idx !== false) {
                    array_splice($backups, $idx, 1);
                    dbAffect("UPDATE crm_clients SET two_factor_backup_codes=? WHERE id=?",
                        [json_encode($backups), $cl->id]);
                    $valid = true;
                }
            }
        }

        if ($valid) {
            unset($_SESSION['crm_totp_pending']);
            $totpMode = false;
            session_regenerate_id(false);
            $_SESSION['crm_client_id']   = $cl->id;
            $_SESSION['crm_client_name'] = $cl->first_name.' '.$cl->last_name;
            dbAffect("UPDATE crm_clients SET last_login=NOW() WHERE id=?", [$cl->id]);
            session_write_close();
            header('Location: '.USER_BASE.'/index'); exit;
        } else {
            $_SESSION['crm_totp_pending']['attempts'] = ($state['attempts'] ?? 0) + 1;
            if (($_SESSION['crm_totp_pending']['attempts'] ?? 0) >= 5) {
                unset($_SESSION['crm_totp_pending']); $totpMode = false;
                $err = 'Too many failed attempts. Please log in again.';
            } else {
                $err = 'Incorrect code. Please check your authenticator app.';
            }
        }

    // ── Phase 2a: verify OTP email ─────────────────────────────────
    } elseif (!empty($_POST['otp_code']) && $otpMode) {
        $entered = trim($_POST['otp_code']??'');
        $otp     = $_SESSION['crm_otp_pending'];

        if (time() > $otp['expires']) {
            unset($_SESSION['crm_otp_pending']);
            $err = 'OTP expired. Please log in again.';
            $otpMode = false;
        } elseif (($otp['attempts'] ?? 0) >= 5) {
            unset($_SESSION['crm_otp_pending']);
            $err = 'Too many incorrect attempts. Please log in again.';
            $otpMode = false;
        } elseif (!hash_equals((string)$otp['code'], $entered)) {
            $_SESSION['crm_otp_pending']['attempts'] = ($otp['attempts'] ?? 0) + 1;
            $err = 'Incorrect OTP. ' . (4 - ($_SESSION['crm_otp_pending']['attempts'] - 1)) . ' attempt(s) remaining.';
        } else {
            // OTP correct — complete login
            unset($_SESSION['crm_otp_pending']);
            $cl = dbRow("SELECT * FROM crm_clients WHERE id=?", [$otp['id']]);
            if ($cl && $cl->status !== 'suspended') {
                session_regenerate_id(false);
                $_SESSION['crm_client_id']   = $cl->id;
                $_SESSION['crm_client_name'] = $cl->first_name . ' ' . $cl->last_name;
                dbAffect("UPDATE crm_clients SET last_login=NOW() WHERE id=?", [$cl->id]);
                session_write_close();
                header('Location: '.USER_BASE.'/index'); exit;
            }
            $err = 'Account error. Please contact support.';
        }

    // ── Phase 1: email + password ──────────────────────────────────
    } elseif (!empty($_POST['email'])) {
        $email = strtolower(trim($_POST['email']??''));
        $pass  = $_POST['password']??'';
        if ($email && $pass) {
            $rlKey = loginRateKey($email);
            if (isRateLimited($rlKey)) {
                $err = 'Too many failed login attempts. Please wait 15 minutes.';
            } else {
                $cl = dbRow("SELECT * FROM crm_clients WHERE email=?", [$email]);
                if ($cl && password_verify($pass, $cl->password)) {
                    clearLoginFails($rlKey);
                    // Record device/session
                    try {
                        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
                        $os = preg_match('/Windows/i',$ua)?'Windows':(preg_match('/Mac OS/i',$ua)?'macOS':(preg_match('/Linux/i',$ua)?'Linux':(preg_match('/Android/i',$ua)?'Android':(preg_match('/iOS|iPhone|iPad/i',$ua)?'iOS':'Unknown'))));
                        $br = preg_match('/Chrome/i',$ua)&&!preg_match('/Chromium|OPR|Edge/i',$ua)?'Chrome':(preg_match('/Firefox/i',$ua)?'Firefox':(preg_match('/Safari/i',$ua)&&!preg_match('/Chrome/i',$ua)?'Safari':(preg_match('/Edge/i',$ua)?'Edge':(preg_match('/OPR/i',$ua)?'Opera':'Other'))));
                        dbExec("INSERT INTO crm_client_devices (client_id,ip_address,user_agent,os,browser,login_status) VALUES (?,?,?,?,?,'success')",[$cl->id,$ip,$ua,$os,$br]);
                    } catch(\Throwable $e){}
                    if ($cl->status === 'suspended') {
                        try { dbAffect("UPDATE crm_client_devices SET login_status='failed' WHERE client_id=? ORDER BY id DESC LIMIT 1",[$cl->id]); } catch(\Throwable $e){}
                        $err = 'Your account is suspended. Contact support.';
                    } elseif (!empty($cl->two_factor_enabled) && !empty($cl->two_factor_secret)) {
                        // TOTP 2FA is enabled — require authenticator code
                        $_SESSION['crm_totp_pending'] = ['id' => $cl->id, 'attempts' => 0];
                        $totpMode = true;
                    } elseif (setting('otp_login', '0') === '1') {
                        // Generate OTP and send by email
                        $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                        $_SESSION['crm_otp_pending'] = [
                            'id'       => $cl->id,
                            'email'    => $cl->email,
                            'code'     => $code,
                            'expires'  => time() + 600,
                            'attempts' => 0,
                        ];
                        $brand = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: CRM_BRAND;
                        $body  = '<p>Hello <strong>'.htmlspecialchars($cl->first_name,ENT_QUOTES).'</strong>,</p>'
                               . '<p>Your login verification code is:</p>'
                               . '<p style="font-size:32px;font-weight:800;letter-spacing:8px;color:#6c8cff;text-align:center;margin:24px 0">'.$code.'</p>'
                               . '<p>This code expires in <strong>10 minutes</strong>. If you did not attempt to log in, please ignore this email.</p>';
                        sendEmail($cl->email, "Login OTP — {$brand}", emailTemplate('Your Login Code', $body, $brand), $cl->first_name);
                        $otpMode = true;
                    } else {
                        session_regenerate_id(false);
                        $_SESSION['crm_client_id']   = $cl->id;
                        $_SESSION['crm_client_name'] = $cl->first_name.' '.$cl->last_name;
                        dbAffect("UPDATE crm_clients SET last_login=NOW() WHERE id=?", [$cl->id]);
                        session_write_close();
                        header('Location: '.USER_BASE.'/index'); exit;
                    }
                } else {
                    // Record failed device attempt
                    try {
                        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
                        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
                        if ($cl) dbExec("INSERT INTO crm_client_devices (client_id,ip_address,user_agent,login_status) VALUES (?,?,?,'failed')",[$cl->id,$ip,$ua]);
                    } catch(\Throwable $e){}
                    $fails = recordLoginFail($rlKey);
                    $remaining = max(0, 5 - $fails);
                    $err = $remaining > 0
                        ? 'Invalid email or password. '.$remaining.' attempt(s) remaining.'
                        : 'Too many failed login attempts. Please wait 15 minutes.';
                }
            }
        } else { $err = 'Please fill in all fields.'; }
    }
}

$brand = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: CRM_BRAND;
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Client Login — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body class="auth-page">
<div class="auth-wrap">
  <div class="auth-box">
    <div class="auth-brand"><i class="fa-solid fa-chart-pie"></i><?= e($brand) ?></div>

<?php if($totpMode): ?>
    <h2 class="auth-title">Two-Factor Authentication</h2>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:16px;text-align:center">
      <i class="fa-solid fa-mobile-screen" style="color:var(--acc);margin-right:4px"></i>
      Enter the 6-digit code from your authenticator app.
    </p>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-group">
        <label class="form-label">Authenticator Code</label>
        <input type="text" name="totp_code" class="form-control" maxlength="10" required autofocus
               placeholder="000000 or backup code"
               style="font-size:22px;letter-spacing:6px;text-align:center;font-weight:700;text-transform:uppercase"
               inputmode="text" autocomplete="one-time-code">
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px">
        <i class="fa-solid fa-shield-check"></i> Verify & Sign In
      </button>
    </form>
    <div style="margin-top:12px;text-align:center">
      <details style="cursor:pointer">
        <summary style="font-size:12px;color:var(--fg2)">Lost access to your authenticator?</summary>
        <div style="margin-top:8px;font-size:12px;color:var(--fg2);line-height:1.6">
          Enter one of your 8-character backup codes in the field above. Each code can only be used once.<br>
          If you've lost your backup codes, contact support.
        </div>
      </details>
    </div>
    <p class="auth-footer"><a href="login" style="color:var(--fg2)" onclick="<?= "fetch('login.php',{method:'POST',body:new URLSearchParams({_cancel_2fa:1})});" ?>"><i class="fa-solid fa-arrow-left"></i> Back to login</a></p>

<?php elseif($otpMode): ?>
    <h2 class="auth-title">Verify Your Identity</h2>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:16px;text-align:center">
      A 6-digit code was sent to <strong style="color:var(--fg)"><?= e($_SESSION['crm_otp_pending']['email'] ?? '') ?></strong>.<br>
      It expires in 10 minutes.
    </p>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-group">
        <label class="form-label">6-Digit OTP Code</label>
        <input type="text" name="otp_code" class="form-control" maxlength="6" pattern="[0-9]{6}" required autofocus
               placeholder="000000" style="font-size:22px;letter-spacing:8px;text-align:center;font-weight:700">
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px"><i class="fa-solid fa-shield-check"></i> Verify & Sign In</button>
    </form>
    <p class="auth-footer"><a href="login" style="color:var(--fg2)"><i class="fa-solid fa-arrow-left"></i> Back to login</a></p>

<?php else: ?>
    <h2 class="auth-title">Client Portal</h2>
    <?php if(isset($_GET['err'])&&$_GET['err']==='suspended'): ?><div class="alert alert-danger">Your account is suspended.</div><?php endif; ?>
    <?php if(isset($_GET['registered'])): ?><div class="alert alert-success"><i class="fa-solid fa-check-circle"></i>Registration successful! You can now log in.</div><?php endif; ?>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <div class="alert alert-info" style="font-size:13px;line-height:1.5;margin-bottom:16px">
      <i class="fa-solid fa-circle-info" style="margin-right:6px"></i>
      <strong>First time logging in?</strong> Your temporary password is <strong>Temp@1234</strong>.<br>
      Please change it after login via <em>Profile &rarr; Change Password</em>.
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-group"><label class="form-label">Email Address</label><input type="email" name="email" class="form-control" required autofocus value="<?= e($_POST['email']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Password</label><input type="password" name="password" class="form-control" required></div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-top:8px">Sign In</button>
    </form>
    <p class="auth-footer">Don't have an account? <a href="register">Register here</a></p>

<?php endif; ?>
  </div>
</div>
</body></html>
