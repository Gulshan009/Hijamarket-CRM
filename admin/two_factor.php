<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// Load existing 2FA record
$tfa = dbRow("SELECT * FROM crm_admin_2fa WHERE admin_id=?", [$admin->id]);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'setup') {
        // Generate new secret, store disabled until verified
        $secret = totp_new_secret();
        dbExec("INSERT INTO crm_admin_2fa (admin_id, secret, enabled) VALUES (?,?,0) ON DUPLICATE KEY UPDATE secret=?, enabled=0",
            [$admin->id, $secret, $secret]);
        $tfa = dbRow("SELECT * FROM crm_admin_2fa WHERE admin_id=?", [$admin->id]);
        $msg = 'Scan the QR code with your authenticator app, then verify a code below to enable 2FA.';
        $msgType = 'info';

    } elseif ($act === 'verify_enable') {
        $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
        if (!$tfa) { $msg='No 2FA secret found. Click Setup first.'; $msgType='danger'; }
        elseif (!totp_verify($tfa->secret, $code)) { $msg='Invalid code. Try again.'; $msgType='danger'; }
        else {
            // Generate 8 backup codes
            $backups = [];
            for ($i=0;$i<8;$i++) $backups[] = strtoupper(bin2hex(random_bytes(4)));
            $backupHash = json_encode(array_map(fn($b)=>password_hash($b,PASSWORD_BCRYPT),$backups));
            dbExec("UPDATE crm_admin_2fa SET enabled=1, backup_codes=? WHERE admin_id=?",
                [$backupHash, $admin->id]);
            audit($admin->id,$admin->name,'2fa_enabled','admin',$admin->id,'TOTP 2FA activated');
            $tfa = dbRow("SELECT * FROM crm_admin_2fa WHERE admin_id=?", [$admin->id]);
            $msg='<strong>2FA enabled!</strong> Save your backup codes — they will not be shown again:<br><code style="letter-spacing:2px">'.implode(' &nbsp; ',$backups).'</code>';
            $msgType='success';
        }

    } elseif ($act === 'disable') {
        $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
        if (!$tfa || !$tfa->enabled) { $msg='2FA is not enabled.'; $msgType='danger'; }
        elseif (!totp_verify($tfa->secret, $code)) { $msg='Invalid code.'; $msgType='danger'; }
        else {
            dbExec("DELETE FROM crm_admin_2fa WHERE admin_id=?", [$admin->id]);
            audit($admin->id,$admin->name,'2fa_disabled','admin',$admin->id,'TOTP 2FA removed');
            $tfa=null;
            $msg='2FA has been disabled.'; $msgType='warning';
        }
    }
}

// Build QR code URL (Google Charts API — no dependency)
$qrUrl = '';
if ($tfa && !$tfa->enabled) {
    $issuer = urlencode(CRM_BRAND);
    $acct   = urlencode($admin->email ?? $admin->name);
    $otpUri = "otpauth://totp/{$issuer}:{$acct}?secret={$tfa->secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";
    $qrUrl  = "https://chart.googleapis.com/chart?chs=200x200&cht=qr&chl=".urlencode($otpUri)."&choe=UTF-8";
}

$pageTitle = '2-Factor Authentication'; $pageSection = 'two_factor';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-shield-halved"></i>Two-Factor Authentication</h1>
    <div class="breadcrumb">Security · Admin account protection</div></div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div style="max-width:560px">
<?php if(!$tfa): ?>
<!-- 2FA not set up -->
<div class="card">
  <div style="text-align:center;padding:20px 0">
    <i class="fa-solid fa-shield-halved" style="font-size:48px;color:var(--acc);opacity:.7;margin-bottom:16px;display:block"></i>
    <h3 style="margin:0 0 8px;font-size:16px">Two-Factor Authentication is <span style="color:var(--red)">OFF</span></h3>
    <p style="color:var(--fg2);font-size:13px;max-width:360px;margin:0 auto 24px">
      Add a second layer of security to your admin account. You'll need an authenticator app like Google Authenticator, Authy, or 1Password.
    </p>
  </div>
  <form method="POST">
    <?= csrf_field() ?><input type="hidden" name="action" value="setup">
    <button class="btn btn-primary" style="width:100%"><i class="fa-solid fa-plus"></i> Set Up 2FA</button>
  </form>
</div>

<?php elseif(!$tfa->enabled): ?>
<!-- Setup in progress — show QR -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-qrcode"></i>Scan QR Code</h2></div>
  <div style="display:flex;gap:24px;align-items:flex-start;flex-wrap:wrap">
    <?php if($qrUrl): ?>
    <div style="flex-shrink:0;background:#fff;padding:12px;border-radius:10px;border:1px solid var(--bor)">
      <img src="<?= e($qrUrl) ?>" width="200" height="200" alt="QR Code" style="display:block">
    </div>
    <?php endif; ?>
    <div style="flex:1;min-width:220px">
      <p style="font-size:13px;color:var(--fg2);margin-top:0">Open your authenticator app and scan the QR code, or enter the secret manually:</p>
      <code style="display:block;word-break:break-all;padding:10px;background:var(--glass2);border:1px solid var(--bor);border-radius:8px;font-size:13px;letter-spacing:2px;margin-bottom:16px"><?= e($tfa->secret) ?></code>
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="verify_enable">
        <div class="form-group">
          <label>Enter the 6-digit code from your app</label>
          <input type="text" name="code" class="form-control" placeholder="000 000" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required autofocus style="font-size:22px;letter-spacing:6px;text-align:center">
        </div>
        <button class="btn btn-primary" style="width:100%"><i class="fa-solid fa-check"></i> Verify &amp; Enable</button>
      </form>
      <form method="POST" style="margin-top:8px">
        <?= csrf_field() ?><input type="hidden" name="action" value="setup">
        <button class="btn btn-outline" style="width:100%;font-size:12px"><i class="fa-solid fa-rotate"></i> Regenerate Secret</button>
      </form>
    </div>
  </div>
</div>

<?php else: ?>
<!-- 2FA enabled -->
<div class="card">
  <div style="display:flex;align-items:center;gap:14px;margin-bottom:20px">
    <div style="width:48px;height:48px;border-radius:50%;background:var(--green-g);border:1px solid var(--bor-green);display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="fa-solid fa-shield-check" style="color:var(--green);font-size:20px"></i>
    </div>
    <div>
      <div style="font-size:15px;font-weight:700;color:var(--green)">2FA is Active</div>
      <div style="font-size:12px;color:var(--fg2)">Your account requires a TOTP code on every login.</div>
    </div>
  </div>
  <hr style="border:none;border-top:1px solid var(--bor);margin:0 0 20px">
  <h3 style="font-size:13px;font-weight:700;margin:0 0 12px;color:var(--red)">Disable 2FA</h3>
  <form method="POST">
    <?= csrf_field() ?><input type="hidden" name="action" value="disable">
    <div class="form-group">
      <label>Confirm with your current 6-digit code</label>
      <input type="text" name="code" class="form-control" placeholder="000 000" maxlength="6" inputmode="numeric" required style="font-size:18px;letter-spacing:4px;text-align:center">
    </div>
    <button class="btn btn-danger" style="width:100%" onclick="return confirm('Disable 2FA? Your account will be less secure.')"><i class="fa-solid fa-shield-xmark"></i> Disable 2FA</button>
  </form>
</div>
<?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
