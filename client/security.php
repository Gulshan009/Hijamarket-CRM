<?php
/**
 * Client Portal — Security Settings (2FA / TOTP setup)
 * Allows clients to enroll or remove TOTP-based two-factor authentication.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Reload client with 2FA fields
$client = dbRow("SELECT id,email,first_name,last_name,two_factor_enabled,two_factor_secret FROM crm_clients WHERE id=?", [$client->id]);

$msg = $msgType = '';
$brand = defined('CRM_BRAND') ? CRM_BRAND : 'Platform';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    // Start enrollment — generate new secret, store in session, show QR
    if ($act === 'begin_setup') {
        $secret = totp_new_secret();
        $_SESSION['_2fa_pending_secret'] = $secret;
        $msg = ''; // proceed to show QR

    // Verify and activate
    } elseif ($act === 'activate') {
        $secret = $_SESSION['_2fa_pending_secret'] ?? '';
        $code   = preg_replace('/\D/', '', $_POST['totp_code'] ?? '');
        if (!$secret) { $msg = 'Setup session expired. Please start again.'; $msgType = 'danger'; }
        elseif (!totp_verify($secret, $code)) { $msg = 'Incorrect code. Please check your authenticator app and try again.'; $msgType = 'danger'; }
        else {
            // Generate 8 single-use backup codes
            $backups = [];
            for ($i = 0; $i < 8; $i++) {
                $backups[] = strtoupper(bin2hex(random_bytes(4)));
            }
            dbAffect("UPDATE crm_clients SET two_factor_secret=?, two_factor_enabled=1, two_factor_backup_codes=? WHERE id=?",
                [$secret, json_encode($backups), $client->id]);
            unset($_SESSION['_2fa_pending_secret']);
            $client->two_factor_enabled = 1;
            $client->two_factor_secret  = $secret;
            $_SESSION['_2fa_backup_codes_show'] = $backups; // show once
            $msg = '2FA enabled successfully! Save your backup codes now — they will not be shown again.'; $msgType = 'success';
        }

    // Disable 2FA
    } elseif ($act === 'disable') {
        $code = preg_replace('/\D/', '', $_POST['totp_code'] ?? '');
        $pw   = $_POST['password'] ?? '';
        $full = dbRow("SELECT password, two_factor_secret FROM crm_clients WHERE id=?", [$client->id]);
        if (!password_verify($pw, $full->password ?? '')) { $msg = 'Incorrect password.'; $msgType = 'danger'; }
        elseif (!totp_verify($full->two_factor_secret ?? '', $code)) { $msg = 'Incorrect authenticator code.'; $msgType = 'danger'; }
        else {
            dbAffect("UPDATE crm_clients SET two_factor_enabled=0, two_factor_secret=NULL, two_factor_backup_codes=NULL WHERE id=?", [$client->id]);
            $client->two_factor_enabled = 0;
            unset($_SESSION['_2fa_pending_secret']);
            $msg = '2FA has been disabled on your account.'; $msgType = 'success';
        }

    // Change password
    } elseif ($act === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new1    = $_POST['new_password'] ?? '';
        $new2    = $_POST['confirm_password'] ?? '';
        $full    = dbRow("SELECT password FROM crm_clients WHERE id=?", [$client->id]);
        if (!password_verify($current, $full->password ?? '')) { $msg = 'Current password is incorrect.'; $msgType = 'danger'; }
        elseif (strlen($new1) < 8) { $msg = 'New password must be at least 8 characters.'; $msgType = 'danger'; }
        elseif ($new1 !== $new2) { $msg = 'New passwords do not match.'; $msgType = 'danger'; }
        else {
            dbAffect("UPDATE crm_clients SET password=? WHERE id=?", [password_hash($new1, PASSWORD_BCRYPT), $client->id]);
            $msg = 'Password changed successfully.'; $msgType = 'success';
        }
    }
}

// One-time backup codes to display
$backupCodesToShow = $_SESSION['_2fa_backup_codes_show'] ?? null;
if ($backupCodesToShow) unset($_SESSION['_2fa_backup_codes_show']);

$pendingSecret = $_SESSION['_2fa_pending_secret'] ?? null;

// Build TOTP URI for QR code
$totpUri = '';
if ($pendingSecret) {
    $issuer   = rawurlencode($brand);
    $account  = rawurlencode($client->email);
    $totpUri  = "otpauth://totp/{$issuer}:{$account}?secret={$pendingSecret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";
}

$pageTitle = 'Security Settings'; $pageSection = 'security';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-shield-halved"></i>Security Settings</h1>
    <div style="font-size:13px;color:var(--fg2)">Manage your account password and two-factor authentication</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;align-items:start">

<!-- 2FA Card -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-mobile-screen"></i>Two-Factor Authentication</h2>
    <?php if($client->two_factor_enabled): ?>
    <span style="background:#10b98120;color:#10b981;border:1px solid #10b98140;border-radius:20px;padding:3px 12px;font-size:11.5px;font-weight:700">
      <i class="fa-solid fa-check-circle"></i> Enabled
    </span>
    <?php else: ?>
    <span style="background:rgba(245,158,11,.12);color:#f59e0b;border:1px solid rgba(245,158,11,.3);border-radius:20px;padding:3px 12px;font-size:11.5px;font-weight:700">
      <i class="fa-solid fa-triangle-exclamation"></i> Not Enabled
    </span>
    <?php endif; ?>
  </div>

  <div style="padding:16px">
    <?php if($client->two_factor_enabled && !$pendingSecret): ?>
    <!-- 2FA is ON — show disable form -->
    <div style="margin-bottom:14px;font-size:13px;color:var(--fg2)">
      <i class="fa-solid fa-shield-check" style="color:#10b981"></i>
      Your account is protected with an authenticator app. Enter your current password and authenticator code to disable.
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="disable">
      <div class="form-group">
        <label class="form-label">Current Password</label>
        <input type="password" name="password" class="form-control" required autocomplete="current-password">
      </div>
      <div class="form-group">
        <label class="form-label">Authenticator Code</label>
        <input type="text" name="totp_code" class="form-control" maxlength="6" pattern="[0-9]{6}" required
               style="letter-spacing:6px;font-size:18px;font-weight:700;text-align:center" placeholder="000000">
      </div>
      <button type="submit" class="btn btn-outline" style="border-color:#ef4444;color:#ef4444;width:100%"
              onclick="return confirm('Disable 2FA? Your account will be less secure.')">
        <i class="fa-solid fa-lock-open"></i> Disable 2FA
      </button>
    </form>

    <?php elseif($pendingSecret): ?>
    <!-- Show QR Code for enrollment -->
    <div style="font-size:13px;color:var(--fg2);margin-bottom:14px;line-height:1.6">
      <strong>Step 1:</strong> Scan this QR code with your authenticator app<br>
      <span style="font-size:12px">(Google Authenticator, Authy, Microsoft Authenticator, etc.)</span>
    </div>
    <div style="display:flex;justify-content:center;margin-bottom:14px">
      <div id="qr-code" style="background:#fff;padding:12px;border-radius:10px;display:inline-block"></div>
    </div>
    <div style="background:var(--inp);border-radius:8px;padding:10px;text-align:center;margin-bottom:14px">
      <div style="font-size:11px;color:var(--fg2);margin-bottom:4px">Or enter this key manually:</div>
      <code style="font-size:13px;letter-spacing:2px;color:var(--acc)"><?= e($pendingSecret) ?></code>
    </div>
    <div style="font-size:13px;color:var(--fg2);margin-bottom:10px">
      <strong>Step 2:</strong> Enter the 6-digit code shown in your app to confirm setup.
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="activate">
      <div class="form-group">
        <label class="form-label">6-Digit Verification Code</label>
        <input type="text" name="totp_code" class="form-control" maxlength="6" pattern="[0-9]{6}" required autofocus
               style="letter-spacing:8px;font-size:22px;font-weight:700;text-align:center" placeholder="000000">
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-check"></i> Activate 2FA
      </button>
    </form>
    <form method="post" style="margin-top:8px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="begin_setup">
      <button type="submit" class="btn btn-outline" style="width:100%;font-size:12px">
        <i class="fa-solid fa-arrows-rotate"></i> Generate new QR code
      </button>
    </form>

    <?php else: ?>
    <!-- 2FA is OFF — show enable form -->
    <div style="margin-bottom:16px;font-size:13px;color:var(--fg2);line-height:1.6">
      Two-factor authentication adds a second layer of security. When enabled, you'll need both your password and a code from your phone to log in.
    </div>
    <div style="display:flex;flex-direction:column;gap:10px;margin-bottom:16px">
      <?php foreach([
        ['fa-shield-halved','Stronger Account Security','Even if your password is compromised, your account stays safe.'],
        ['fa-mobile-screen','Works with Any Authenticator App','Google Authenticator, Authy, Bitwarden, and more.'],
        ['fa-key','Backup Codes Included','8 single-use backup codes generated during setup.'],
      ] as [$ico,$t,$d]): ?>
      <div style="display:flex;gap:10px;align-items:flex-start">
        <i class="fa-solid <?= $ico ?>" style="color:var(--acc);margin-top:2px;flex-shrink:0"></i>
        <div><div style="font-size:12.5px;font-weight:600"><?= $t ?></div><div style="font-size:11.5px;color:var(--fg2)"><?= $d ?></div></div>
      </div>
      <?php endforeach; ?>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="begin_setup">
      <button type="submit" class="btn btn-primary" style="width:100%">
        <i class="fa-solid fa-lock"></i> Enable Two-Factor Authentication
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>

<!-- Password Change Card -->
<div style="display:flex;flex-direction:column;gap:20px">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-key"></i>Change Password</h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="change_password">
    <div class="form-group">
      <label class="form-label">Current Password</label>
      <input type="password" name="current_password" class="form-control" required autocomplete="current-password">
    </div>
    <div class="form-group">
      <label class="form-label">New Password</label>
      <div style="position:relative">
        <input type="password" name="new_password" id="new-pw" class="form-control" required
               autocomplete="new-password" minlength="8" placeholder="Min. 8 characters"
               style="padding-right:36px" oninput="checkNewPw(this.value)">
        <button type="button" onclick="var i=document.getElementById('new-pw');i.type=i.type==='text'?'password':'text'"
                style="background:none;border:none;cursor:pointer;color:var(--fg2);position:absolute;right:8px;top:50%;transform:translateY(-50%);padding:4px;font-size:13px">
          <i class="fa-solid fa-eye"></i>
        </button>
      </div>
      <div style="margin-top:6px;height:4px;background:var(--inp);border-radius:2px;overflow:hidden">
        <div id="npw-bar" style="height:100%;width:0;border-radius:2px;transition:width .3s,background .3s"></div>
      </div>
    </div>
    <div class="form-group">
      <label class="form-label">Confirm New Password</label>
      <input type="password" name="confirm_password" class="form-control" required autocomplete="new-password">
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-floppy-disk"></i> Change Password
    </button>
  </form>
</div>

<!-- Active Sessions Info -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-desktop"></i>Security Tips</h2></div>
  <div style="padding:14px;display:flex;flex-direction:column;gap:10px;font-size:13px">
    <?php foreach([
      ['fa-shield-halved','Use a strong, unique password','Avoid using the same password across sites.'],
      ['fa-mobile-screen','Enable 2FA for maximum protection','Authenticator apps are more secure than SMS.'],
      ['fa-eye-slash','Never share your login credentials','Our staff will never ask for your password.'],
      ['fa-wifi','Use secure networks','Avoid logging in over public Wi-Fi without VPN.'],
    ] as [$ico,$t,$d]): ?>
    <div style="display:flex;gap:10px;align-items:flex-start">
      <i class="fa-solid <?= $ico ?>" style="color:var(--acc);flex-shrink:0;margin-top:2px"></i>
      <div><div style="font-weight:600"><?= $t ?></div><div style="color:var(--fg2);font-size:12px"><?= $d ?></div></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
</div>
</div>

<?php if($backupCodesToShow): ?>
<!-- Backup Codes Modal -->
<div style="position:fixed;inset:0;background:rgba(0,0,0,.7);z-index:9999;display:flex;align-items:center;justify-content:center" id="backup-modal">
  <div style="background:var(--card);border-radius:16px;padding:28px;max-width:440px;width:100%;box-shadow:0 20px 60px rgba(0,0,0,.6)">
    <div style="text-align:center;margin-bottom:18px">
      <i class="fa-solid fa-key" style="font-size:36px;color:#f59e0b;margin-bottom:10px;display:block"></i>
      <div style="font-size:18px;font-weight:800">Save Your Backup Codes</div>
      <div style="font-size:13px;color:var(--fg2);margin-top:6px">These codes can be used to access your account if you lose your phone. Each code can only be used once.</div>
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:18px">
      <?php foreach($backupCodesToShow as $code): ?>
      <div style="background:var(--inp);border-radius:6px;padding:8px 12px;font-family:monospace;font-size:14px;font-weight:700;text-align:center;letter-spacing:2px"><?= e($code) ?></div>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:10px">
      <button onclick="copyBackups()" class="btn btn-outline" style="flex:1"><i class="fa-solid fa-copy"></i> Copy All</button>
      <button onclick="document.getElementById('backup-modal').style.display='none'" class="btn btn-primary" style="flex:1">
        <i class="fa-solid fa-check"></i> I've Saved Them
      </button>
    </div>
    <div style="text-align:center;font-size:11px;color:#ef4444;margin-top:10px">
      <i class="fa-solid fa-triangle-exclamation"></i> These codes will not be shown again
    </div>
  </div>
</div>
<script>
function copyBackups() {
  var codes = <?= json_encode(array_map('trim', $backupCodesToShow)) ?>;
  navigator.clipboard.writeText(codes.join('\n')).then(function(){
    var b = event.target.closest('button');
    b.innerHTML='<i class="fa-solid fa-check"></i> Copied!';
    b.style.color='#10b981';
  });
}
</script>
<?php endif; ?>

<?php if($pendingSecret && $totpUri): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
new QRCode(document.getElementById('qr-code'), {
  text: <?= json_encode($totpUri) ?>,
  width: 200, height: 200,
  colorDark: '#1e293b', colorLight: '#ffffff',
  correctLevel: QRCode.CorrectLevel.M
});
</script>
<?php endif; ?>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function checkNewPw(v) {
  var bar = document.getElementById('npw-bar');
  if (!bar) return;
  var s = 0;
  if (v.length >= 8) s++;
  if (/[A-Z]/.test(v)) s++;
  if (/[0-9]/.test(v)) s++;
  if (/[^A-Za-z0-9]/.test(v)) s++;
  var w = ['0%','30%','55%','80%','100%'][s];
  var c = ['#ef4444','#f97316','#f59e0b','#10b981','#10b981'][s];
  bar.style.width = w; bar.style.background = c;
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
