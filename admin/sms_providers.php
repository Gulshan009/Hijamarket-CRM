<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='save_provider') {
        $fields = [
            'sms_provider'      => in_array($_POST['sms_provider']??'',['twilio','nexmo','custom'])?$_POST['sms_provider']:'twilio',
            'sms_account_sid'   => trim($_POST['sms_account_sid']??''),
            'sms_auth_token'    => trim($_POST['sms_auth_token']??''),
            'sms_from_number'   => trim($_POST['sms_from_number']??''),
            'sms_api_url'       => trim($_POST['sms_api_url']??''),
            'sms_enabled'       => isset($_POST['sms_enabled'])?'1':'0',
            'sms_daily_limit'   => (string)max(0,(int)($_POST['sms_daily_limit']??100)),
        ];
        foreach ($fields as $k=>$v) {
            dbExec("INSERT INTO crm_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=?",[$k,$v,$v]);
        }
        $msg='SMS provider settings saved.'; $msgType='success';
        audit($admin->id,$admin->name,'SMS_PROVIDER_SAVE','settings',0,'Saved SMS provider configuration');

    } elseif ($act==='test_sms') {
        $testTo = trim($_POST['test_phone']??'');
        if (!preg_match('/^\+?[0-9]{7,15}$/',$testTo)) {
            $msg='Please enter a valid phone number (e.g. +1234567890).'; $msgType='danger';
        } else {
            $result = sendSms($testTo,'This is a test SMS from '.setting('brand_name',CRM_BRAND).' CRM. If you received this, your SMS provider is configured correctly.');
            $msg = $result ? "Test SMS sent to $testTo!" : "Failed to send test SMS. Check your provider credentials.";
            $msgType = $result ? 'success' : 'danger';
        }
    }
}

$s = fn($k,$d='') => setting($k,$d);

$pageTitle='SMS Providers'; $pageSection='sms_providers';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-mobile-screen-button"></i>SMS Providers</h1>
    <div class="breadcrumb">Configure SMS gateway for OTP, 2FA codes, and client alerts</div>
  </div>
  <?php if($s('sms_enabled')!=='1'): ?>
  <span class="badge badge-red" style="padding:8px 14px;font-size:13px"><i class="fa-solid fa-circle-xmark"></i> SMS Disabled</span>
  <?php else: ?>
  <span class="badge badge-green" style="padding:8px 14px;font-size:13px"><i class="fa-solid fa-circle-check"></i> SMS Enabled</span>
  <?php endif; ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="grid-2">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-plug"></i>Provider Configuration</h2></div>
  <form method="post" style="padding:16px 18px;display:flex;flex-direction:column;gap:12px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_provider">

    <label style="display:flex;align-items:center;gap:8px">
      <input type="checkbox" name="sms_enabled" <?= $s('sms_enabled')==='1'?'checked':'' ?>>
      <span style="font-size:14px;font-weight:600">Enable SMS Delivery</span>
    </label>

    <div class="form-group">
      <label class="form-label">Provider</label>
      <select name="sms_provider" class="form-control" id="provider-select" onchange="updateProviderFields()">
        <option value="twilio" <?= $s('sms_provider')==='twilio'?'selected':'' ?>>Twilio</option>
        <option value="nexmo" <?= $s('sms_provider')==='nexmo'?'selected':'' ?>>Vonage (Nexmo)</option>
        <option value="custom" <?= $s('sms_provider')==='custom'?'selected':'' ?>>Custom HTTP API</option>
      </select>
    </div>

    <div id="twilio-fields">
      <div class="form-group"><label class="form-label">Account SID</label><input type="text" name="sms_account_sid" class="form-control" value="<?= e($s('sms_account_sid')) ?>" placeholder="ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"></div>
      <div class="form-group"><label class="form-label">Auth Token</label><input type="password" name="sms_auth_token" class="form-control" value="<?= e($s('sms_auth_token')) ?>" placeholder="Auth token" autocomplete="new-password"></div>
    </div>

    <div class="form-group"><label class="form-label">From Phone Number</label><input type="text" name="sms_from_number" class="form-control" value="<?= e($s('sms_from_number')) ?>" placeholder="+1234567890"></div>

    <div id="custom-api-field" style="display:none">
      <div class="form-group">
        <label class="form-label">Custom API URL <small style="color:var(--fg2)">Use {to}, {message} placeholders</small></label>
        <input type="text" name="sms_api_url" class="form-control" value="<?= e($s('sms_api_url')) ?>" placeholder="https://api.example.com/sms?to={to}&msg={message}&key=XXX">
      </div>
    </div>

    <div class="form-group"><label class="form-label">Daily Limit per Recipient</label><input type="number" name="sms_daily_limit" class="form-control" value="<?= e($s('sms_daily_limit','100')) ?>" min="1" max="1000"></div>

    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Settings</button>
  </form>
</div>

<div>
  <!-- Test SMS -->
  <div class="card" style="margin-bottom:16px">
    <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Test SMS</h2></div>
    <form method="post" style="padding:16px 18px;display:flex;gap:8px">
      <?= csrf_field() ?><input type="hidden" name="action" value="test_sms">
      <input type="text" name="test_phone" class="form-control" placeholder="+1234567890" required style="flex:1">
      <button class="btn btn-outline"><i class="fa-solid fa-paper-plane"></i> Send Test</button>
    </form>
  </div>

  <!-- Provider guide -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Setup Guides</h2></div>
    <div style="padding:16px 18px;font-size:13px;color:var(--fg2);line-height:1.7">
      <p><strong style="color:var(--fg)">Twilio</strong> — Sign up at twilio.com. Get Account SID and Auth Token from the dashboard. Purchase a phone number for the sender.</p>
      <p><strong style="color:var(--fg)">Vonage (Nexmo)</strong> — Sign up at vonage.com. API Key = Account SID field, API Secret = Auth Token field.</p>
      <p><strong style="color:var(--fg)">Custom API</strong> — Provide an HTTP GET/POST URL with <code style="background:var(--bg2);padding:1px 5px;border-radius:3px">{to}</code> and <code style="background:var(--bg2);padding:1px 5px;border-radius:3px">{message}</code> placeholders replaced at runtime.</p>
      <p style="margin-top:12px;font-size:12px">SMS is used for: Login OTP, 2FA codes, withdrawal alerts, and event notifications when SMS channel is selected.</p>
    </div>
  </div>
</div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
function updateProviderFields() {
  const p = document.getElementById('provider-select').value;
  document.getElementById('custom-api-field').style.display = p==='custom'?'block':'none';
  document.getElementById('twilio-fields').style.display = p==='custom'?'none':'block';
}
updateProviderFields();
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
