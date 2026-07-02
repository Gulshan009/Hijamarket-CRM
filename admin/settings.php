<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();
if ($admin->role !== 'superadmin' && $admin->role !== 'admin') {
    die('<div style="padding:40px;text-align:center;color:#f00">Access denied. Superadmin only.</div>');
}
if (isDemoMode()) { header('Location: index.php'); exit; }

$msg = $msgType = '';

// Load all settings into keyâ†'value map
$settingsRaw = dbRows("SELECT `key`,`value` FROM crm_settings");
$settings = [];
foreach ($settingsRaw as $s) $settings[$s->key] = $s->value;
$get = fn(string $k, string $d='') => $settings[$k] ?? $d;

// Save helper
if (!function_exists('saveSetting')) {
    function saveSetting(string $key, string $val): void {
        dbExec("INSERT INTO crm_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=?, updated_at=NOW()",[$key,$val,$val]);
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    // â"€â"€ General settings â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    if ($act==='save_general') {
        $fields = [
            'brand_name'           => trim($_POST['brand_name']??'ForexCRM'),
            'min_deposit'          => (string)max(0,(float)($_POST['min_deposit']??10)),
            'min_withdrawal'       => (string)max(0,(float)($_POST['min_withdrawal']??10)),
          'inr_usd_rate'         => (string)max(0.0001,(float)($_POST['inr_usd_rate']??83)),
            'require_kyc'          => isset($_POST['require_kyc'])?'1':'0',
            'maintenance_mode'     => isset($_POST['maintenance_mode'])?'1':'0',
            'deposit_methods'      => trim($_POST['deposit_methods']??''),
            'withdrawal_methods'   => trim($_POST['withdrawal_methods']??''),
            'company_address'      => trim($_POST['company_address']??''),
            'support_email'        => strtolower(trim($_POST['support_email']??'')),
            'support_phone'        => trim($_POST['support_phone']??''),
            'support_whatsapp'     => preg_replace('/[^0-9+]/','',$_POST['support_whatsapp']??''),
            'welcome_message'      => trim($_POST['welcome_message']??''),
            'show_whatsapp_button'          => isset($_POST['show_whatsapp_button']) ? '1' : '0',
            'large_withdrawal_threshold'   => (string)max(0,(float)($_POST['large_withdrawal_threshold']??5000)),
            'terms_url'               => trim($_POST['terms_url']??''),
            'privacy_url'             => trim($_POST['privacy_url']??''),
            'risk_disclosure_url'     => trim($_POST['risk_disclosure_url']??''),
            'legal_company_name'      => trim($_POST['legal_company_name']??''),
        ];
        foreach ($fields as $key => $val) saveSetting($key, $val);
        $msg='General settings saved.'; $msgType='success';

    // â"€â"€ SMTP settings â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    } elseif ($act==='save_smtp') {
        $smtpFields = [
            'smtp_host'            => trim($_POST['smtp_host']??''),
            'smtp_port'            => (string)(int)($_POST['smtp_port']??587),
            'smtp_user'            => trim($_POST['smtp_user']??''),
            'smtp_from'            => trim($_POST['smtp_from']??''),
            'smtp_enc'             => in_array($_POST['smtp_enc']??'', ['tls','ssl','none']) ? ($_POST['smtp_enc']??'tls') : 'tls',
            'email_notifications'  => isset($_POST['email_notifications'])?'1':'0',
            'otp_login'            => isset($_POST['otp_login'])?'1':'0',
        ];
        foreach ($smtpFields as $key => $val) saveSetting($key, $val);
        // Only save pass if non-empty (don't overwrite with blank)
        if (!empty($_POST['smtp_pass'])) saveSetting('smtp_pass', $_POST['smtp_pass']);
        $msg='SMTP settings saved.'; $msgType='success';

    // â"€â"€ Auto-approval rules â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    } elseif ($act==='save_autoapprove') {
        $autoFields = [
            'auto_approve_deposits'       => isset($_POST['auto_approve_deposits'])?'1':'0',
            'auto_approve_max_amount'     => (string)max(0,(float)($_POST['auto_approve_max_amount']??500)),
            'auto_approve_kyc_required'   => isset($_POST['auto_approve_kyc_required'])?'1':'0',
            'auto_reject_unverified'      => isset($_POST['auto_reject_unverified'])?'1':'0',
            // Withdrawal auto-approve
            'auto_approve_withdrawals'    => isset($_POST['auto_approve_withdrawals'])?'1':'0',
            'auto_approve_withdrawal_max' => (string)max(0,(float)($_POST['auto_approve_withdrawal_max']??200)),
            'auto_approve_wd_kyc_required'=> isset($_POST['auto_approve_wd_kyc_required'])?'1':'0',
            // Retention
            'retention_enabled'               => isset($_POST['retention_enabled'])?'1':'0',
            'retention_dormancy_login_days'   => (string)max(1,(int)($_POST['retention_dormancy_login_days']??30)),
            'retention_dormancy_trade_days'   => (string)max(1,(int)($_POST['retention_dormancy_trade_days']??60)),
        ];
        foreach ($autoFields as $key => $val) saveSetting($key, $val);
        $msg='Auto-approval rules saved.'; $msgType='success';

    // â"€â"€ Admin password change â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    
    } elseif ($act==='save_mlm') {
        $newVal = isset($_POST['mlm_enabled']) ? '1' : '0';
        saveSetting('mlm_enabled', $newVal);
        $msg = 'MLM system ' . ($newVal==='1' ? 'enabled' : 'disabled') . ' successfully.';
        $msgType = $newVal==='1' ? 'success' : 'warning';
    } elseif ($act==='save_primex') {
        // PrimeX uses its own database — connect directly
        try {
            $pxDb = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4', 'root', '', [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
            ]);
            $newVal = isset($_POST['primex_enabled']) ? '1' : '0';
            $pxDb->prepare("INSERT INTO px_settings (setting_key, setting_value) VALUES ('primex_enabled', ?)
                            ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$newVal, $newVal]);
            $msg = 'PrimeX Ranks portal ' . ($newVal==='1' ? 'enabled' : 'disabled') . ' successfully.';
            $msgType = $newVal==='1' ? 'success' : 'warning';
        } catch (PDOException $ex) {
            $msg = 'Failed to update PrimeX setting: ' . $ex->getMessage();
            $msgType = 'danger';
        }
    } elseif ($act==='save_mt5_behaviour') {
        saveSetting('mt5_send_phone', isset($_POST['mt5_send_phone']) ? '1' : '0');
        $msg='MT5 settings saved.'; $msgType='success';
    } elseif ($act==='change_password') {
        $cur  = $_POST['current_password']??'';
        $new1 = $_POST['new_password']??'';
        $new2 = $_POST['confirm_password']??'';
        $adminData = dbRow("SELECT password FROM crm_admins WHERE id=?",[$admin->id]);
        if (!password_verify($cur,$adminData->password??'')) {
            $msg='Current password incorrect.'; $msgType='danger';
        } elseif (strlen($new1)<8) {
            $msg='New password must be at least 8 characters.'; $msgType='danger';
        } elseif ($new1!==$new2) {
            $msg='Passwords do not match.'; $msgType='danger';
        } else {
            dbAffect("UPDATE crm_admins SET password=? WHERE id=?",[password_hash($new1,PASSWORD_BCRYPT),$admin->id]);
            audit($admin->id,$admin->name,'PASSWORD_CHANGE','admin',$admin->id,'Admin changed own password');
            $msg='Password changed successfully.'; $msgType='success';
        }

    // â"€â"€ Test SMTP â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
    } elseif ($act==='test_smtp') {
        $testTo = trim($_POST['test_email']??'');
        if (!filter_var($testTo,FILTER_VALIDATE_EMAIL)) {
            $msg='Please enter a valid test email.'; $msgType='danger';
        } else {
            // Reload updated settings
            $settingsRaw = dbRows("SELECT `key`,`value` FROM crm_settings");
            $settings = []; foreach ($settingsRaw as $s) $settings[$s->key] = $s->value;
            $brand = $get('brand_name','ForexCRM');
            $ok = sendEmail($testTo,"SMTP Test  -  $brand","<h2>SMTP Test OK</h2><p>This is a test email from $brand CRM. If you received this, your SMTP is configured correctly.</p>");
            $msg = $ok ? "Test email sent to $testTo!" : "Failed to send test email  -  check SMTP credentials.";
            $msgType = $ok ? 'success' : 'danger';
        }

    }

    // Reload settings after save
    $settingsRaw = dbRows("SELECT `key`,`value` FROM crm_settings");
    $settings = []; foreach ($settingsRaw as $s) $settings[$s->key] = $s->value;
}

$activeTab = $_GET['tab'] ?? (($_POST['action']??'')==='run_query' ? 'database' : (($_POST['action']??'')==='save_mlm' ? 'mlm' : (($_POST['action']??'')==='save_primex' ? 'primex' : (($_POST['action']??'')==='save_mt5_behaviour' ? 'mt5' : 'general'))));
if (!in_array($activeTab, ['general','smtp','autoapprove','security','mt5','mlm','primex','system','cron'])) $activeTab = 'general';
$pageTitle='Settings'; $pageSection='settings';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-gear"></i>CRM Settings</h1></div></div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Tab nav -->
<div class="tab-bar">
  <a href="?tab=general"  class="tab-btn <?= $activeTab==='general'?'active':'' ?>"><i class="fa-solid fa-sliders"></i> General</a>
  <a href="?tab=smtp"     class="tab-btn <?= $activeTab==='smtp'?'active':'' ?>"><i class="fa-solid fa-envelope"></i> Email / SMTP</a>
  <a href="?tab=autoapprove" class="tab-btn <?= $activeTab==='autoapprove'?'active':'' ?>"><i class="fa-solid fa-bolt"></i> Auto-Approval</a>
  <a href="?tab=security" class="tab-btn <?= $activeTab==='security'?'active':'' ?>"><i class="fa-solid fa-shield"></i> Security</a>
  <a href="?tab=mt5"      class="tab-btn <?= $activeTab==='mt5'?'active':'' ?>"><i class="fa-solid fa-plug"></i> MT5 API</a>
  <a href="?tab=mlm"      class="tab-btn <?= $activeTab==='mlm'?'active':'' ?>" style="<?= $get('mlm_enabled','1')==='0'?'color:var(--red)':'' ?>"><i class="fa-solid fa-diagram-project"></i> MLM System</a>
  <?php
    // Read PrimeX enabled state from its own database
    $_pxEnabled = '1';
    try {
        $_pxDb = new PDO('mysql:host=localhost;dbname=primex_rank;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $_pxS = $_pxDb->prepare("SELECT setting_value FROM px_settings WHERE setting_key='primex_enabled' LIMIT 1");
        $_pxS->execute();
        $_pxV = $_pxS->fetchColumn();
        if ($_pxV !== false) $_pxEnabled = $_pxV;
        unset($_pxDb, $_pxS, $_pxV);
    } catch (PDOException $e) { /* DB not available */ }
  ?>
  <a href="?tab=primex"   class="tab-btn <?= $activeTab==='primex'?'active':'' ?>" style="<?= $_pxEnabled==='0'?'color:var(--red)':'' ?>"><i class="fa-solid fa-crown"></i> PrimeX Ranks</a>
  <a href="?tab=system"   class="tab-btn <?= $activeTab==='system'?'active':'' ?>"><i class="fa-solid fa-server"></i> System Info</a>
  <a href="?tab=cron"     class="tab-btn <?= $activeTab==='cron'?'active':'' ?>"><i class="fa-solid fa-clock"></i> Cron Jobs</a>
</div>

<!-- â"€â"€ GENERAL TAB â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php if($activeTab==='general'): ?>

<!-- ── Demo Mode status banner ── -->
<?php $demoOn = $get('demo_mode_enabled','1') === '1'; ?>
<div class="card" style="margin-bottom:20px;border-top:3px solid <?= $demoOn ? 'var(--green,#22c55e)' : 'var(--red,#ef4444)' ?>">
  <div class="card-header" style="justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div>
      <h2 style="margin:0"><i class="fa-solid fa-flask" style="color:<?= $demoOn ? 'var(--green,#22c55e)' : 'var(--red,#ef4444)' ?>"></i> Demo Portal</h2>
      <div style="font-size:12px;color:var(--fg2);margin-top:4px">
        Status: <strong style="color:<?= $demoOn ? 'var(--green,#22c55e)' : 'var(--red,#ef4444)' ?>"><?= $demoOn ? 'ENABLED' : 'DISABLED' ?></strong>
        &nbsp;·&nbsp; Public demo at <a href="<?= e(ADMIN_URL) ?>/demo/" target="_blank" style="color:var(--acc)"><?= e(ADMIN_URL) ?>/demo/</a>
      </div>
    </div>
    <a href="demo_toggle.php" class="btn <?= $demoOn ? 'btn-danger' : 'btn-success' ?>" style="min-width:160px">
      <i class="fa-solid fa-flask"></i>
      <?= $demoOn ? 'Disable Demo Mode' : 'Enable Demo Mode' ?>
    </a>
  </div>
</div>

<div class="grid-2">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i>General Settings</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_general">
    <div class="form-group"><label class="form-label">Brand Name</label><input type="text" name="brand_name" class="form-control" value="<?= e($get('brand_name','ForexCRM')) ?>"></div>
    <div class="form-group"><label class="form-label">Support Email</label><input type="email" name="support_email" class="form-control" value="<?= e($get('support_email')) ?>"></div>
    <div class="form-group"><label class="form-label">Support Phone</label><input type="text" name="support_phone" class="form-control" value="<?= e($get('support_phone')) ?>"></div>
    <div class="form-group">
      <label class="form-label">WhatsApp Support Number <small style="color:var(--muted);font-weight:400">(with country code, e.g. +971501234567)</small></label>
        <div style="display:flex;align-items:center;gap:8px">
          <span style="color:#25D366;font-size:18px"><i class="fa-brands fa-whatsapp"></i></span>
          <input type="text" name="support_whatsapp" class="form-control" placeholder="+971501234567" value="<?= e($get('support_whatsapp')) ?>">
        </div>
        <div style="margin-top:6px">
          <label style="font-weight:400;font-size:13px"><input type="checkbox" name="show_whatsapp_button" value="1" <?= $get('show_whatsapp_button','1')==='1'?'checked':'' ?>> Show WhatsApp button in user panel</label>
        </div>
        <small style="color:var(--muted)">Leave blank to hide the WhatsApp button from the client portal.</small>
      </div><textarea name="company_address" class="form-control" rows="2"><?= e($get('company_address')) ?></textarea></div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">Min Deposit ($)</label><input type="number" name="min_deposit" class="form-control" min="0" step="0.01" value="<?= e($get('min_deposit','10')) ?>"></div>
      <div class="form-group"><label class="form-label">Min Withdrawal ($)</label><input type="number" name="min_withdrawal" class="form-control" min="0" step="0.01" value="<?= e($get('min_withdrawal','10')) ?>"></div>
    </div>
    <div class="form-group">
      <label class="form-label">INR per 1 USD (Fixed FX Rate)</label>
      <input type="number" name="inr_usd_rate" class="form-control" min="0.0001" step="0.0001" value="<?= e($get('inr_usd_rate','83')) ?>">
      <small style="color:var(--fg2)">Used in client deposit form when users choose INR. Example: 83 means $1 = $83.</small>
    </div>
    <div class="form-group"><label class="form-label">Deposit Methods (comma-separated)</label><input type="text" name="deposit_methods" class="form-control" value="<?= e($get('deposit_methods','Wire Transfer,Crypto,Card')) ?>"></div>
    <div class="form-group"><label class="form-label">Withdrawal Methods (comma-separated)</label><input type="text" name="withdrawal_methods" class="form-control" value="<?= e($get('withdrawal_methods','Wire Transfer,Crypto')) ?>"></div>
    <div class="form-group"><label class="form-label">Large Withdrawal Alert Threshold ($)</label><input type="number" name="large_withdrawal_threshold" class="form-control" min="0" step="100" value="<?= e($get('large_withdrawal_threshold','5000')) ?>"><small style="color:var(--fg2)">Withdrawals above this amount trigger a <strong>large_withdrawal</strong> event notification alert</small></div>
    <div class="form-group"><label class="form-label">Client Welcome Message</label><textarea name="welcome_message" class="form-control" rows="3"><?= e($get('welcome_message','Welcome to '.($get('brand_name','ForexCRM')).'!')) ?></textarea></div>
    <hr style="border:none;border-top:1px solid var(--bor);margin:18px 0">
    <div style="font-weight:600;font-size:13px;color:var(--fg2);text-transform:uppercase;letter-spacing:.6px;margin-bottom:12px"><i class="fa-solid fa-scale-balanced"></i> Legal &amp; Compliance URLs</div>
    <div class="form-group"><label class="form-label">Legal / Registered Company Name</label><input type="text" name="legal_company_name" class="form-control" value="<?= e($get('legal_company_name','')) ?>" placeholder="e.g. XYZ Markets Ltd"></div>
    <div class="grid-2col" style="gap:14px">
      <div class="form-group"><label class="form-label">Terms &amp; Conditions URL</label><input type="url" name="terms_url" class="form-control" value="<?= e($get('terms_url','')) ?>" placeholder="https://yourdomain.com/terms"></div>
      <div class="form-group"><label class="form-label">Privacy Policy URL</label><input type="url" name="privacy_url" class="form-control" value="<?= e($get('privacy_url','')) ?>" placeholder="https://yourdomain.com/privacy"></div>
    </div>
    <div class="form-group"><label class="form-label">Risk Disclosure URL</label><input type="url" name="risk_disclosure_url" class="form-control" value="<?= e($get('risk_disclosure_url','')) ?>" placeholder="https://yourdomain.com/risk-disclosure"></div>
    <div style="background:rgba(239,68,68,.07);border:1px solid rgba(239,68,68,.2);border-radius:8px;padding:10px 14px;font-size:12px;color:var(--fg2);margin-bottom:16px">
      <i class="fa-solid fa-triangle-exclamation" style="color:var(--red)"></i> These URLs appear in the client portal footer, registration page, and risk warnings. Ensure they are publicly accessible. Empty URLs will show <code>#</code> as a placeholder.
    </div>
    <div style="display:flex;gap:18px;margin-bottom:18px;flex-wrap:wrap">
      <label class="toggle-wrap">
        <input type="checkbox" name="require_kyc" <?= $get('require_kyc','1')=='1'?'checked':'' ?>>
        <span class="toggle-lbl">Require KYC before withdrawal</span>
      </label>
      <label class="toggle-wrap">
        <input type="checkbox" name="maintenance_mode" <?= $get('maintenance_mode')=='1'?'checked':'' ?>>
        <span class="toggle-lbl" style="color:var(--red)">Maintenance Mode</span>
      </label>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save General Settings</button>
  </form>
</div>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-lock"></i>Change Admin Password</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="change_password">
    <div class="form-group"><label class="form-label">Current Password</label><input type="password" name="current_password" class="form-control" required></div>
    <div class="form-group"><label class="form-label">New Password</label><input type="password" name="new_password" class="form-control" required minlength="8"></div>
    <div class="form-group"><label class="form-label">Confirm New Password</label><input type="password" name="confirm_password" class="form-control" required minlength="8"></div>
    <button type="submit" class="btn btn-warning btn-block"><i class="fa-solid fa-key"></i> Change Password</button>
  </form>
</div>
</div>

<!-- â"€â"€ SMTP TAB â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php elseif($activeTab==='smtp'): ?>
<div class="grid-2">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-envelope"></i>SMTP Email Configuration</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_smtp">
    <div class="form-group"><label class="form-label">SMTP Host</label><input type="text" name="smtp_host" class="form-control" placeholder="smtp.gmail.com" value="<?= e($get('smtp_host')) ?>"></div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">SMTP Port</label><input type="number" name="smtp_port" class="form-control" value="<?= e($get('smtp_port','587')) ?>"></div>
      <div class="form-group"><label class="form-label">Encryption</label>
        <select name="smtp_enc" class="form-control">
          <option value="tls" <?= $get('smtp_enc','tls')==='tls'?'selected':'' ?>>TLS (STARTTLS)  -  Port 587</option>
          <option value="ssl" <?= $get('smtp_enc')==='ssl'?'selected':'' ?>>SSL  -  Port 465</option>
          <option value="none" <?= $get('smtp_enc')==='none'?'selected':'' ?>>None (insecure)</option>
        </select>
      </div>
    </div>
    <div class="form-group"><label class="form-label">SMTP Username (Email)</label><input type="email" name="smtp_user" class="form-control" value="<?= e($get('smtp_user')) ?>"></div>
    <div class="form-group"><label class="form-label">SMTP Password <small style="color:var(--fg2)">(leave blank to keep current)</small></label><input type="password" name="smtp_pass" class="form-control" autocomplete="new-password" placeholder="â€¢â€¢â€¢â€¢â€¢â€¢â€¢â€¢"></div>
    <div class="form-group"><label class="form-label">From Address (if different from username)</label><input type="email" name="smtp_from" class="form-control" placeholder="noreply@yourdomain.com" value="<?= e($get('smtp_from')) ?>"></div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save SMTP Settings</button>
    <div style="margin-top:18px;padding:16px;border:1px solid rgba(108,140,255,.2);border-radius:10px;background:rgba(108,140,255,.04)">
      <div style="font-size:12px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:12px">Notification Options</div>
      <label class="toggle-wrap" style="margin-bottom:10px">
        <input type="checkbox" name="email_notifications" <?= $get('email_notifications','1')==='1'?'checked':'' ?>>
        <span class="toggle-lbl">Send email notifications to clients (deposit, withdrawal, KYC updates)</span>
      </label>
      <label class="toggle-wrap">
        <input type="checkbox" name="otp_login" <?= $get('otp_login','0')==='1'?'checked':'' ?>>
        <span class="toggle-lbl">Require OTP (2FA) on client login — sends a 6-digit code by email</span>
      </label>
    </div>
  </form>
</div>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Test SMTP Connection</h2></div>
  <p style="color:var(--fg2);font-size:13px">Send a test email to verify your SMTP configuration.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="test_smtp">
    <div class="form-group"><label class="form-label">Test Email Address</label><input type="email" name="test_email" class="form-control" placeholder="you@example.com" required></div>
    <button type="submit" class="btn btn-outline btn-block"><i class="fa-solid fa-envelope-circle-check"></i> Send Test Email</button>
  </form>
  <div style="margin-top:14px;padding:12px;background:rgba(108,140,255,.06);border-radius:8px;border:1px solid var(--bor)">
    <div style="font-size:12px;color:var(--fg2);margin-bottom:8px;font-weight:600">COMMON SMTP SETTINGS</div>
    <div style="font-size:12px;color:var(--fg2);line-height:1.8">
      <strong style="color:var(--fg)">Gmail:</strong> smtp.gmail.com:587 TLS (use App Password)<br>
      <strong style="color:var(--fg)">Outlook:</strong> smtp-mail.outlook.com:587 TLS<br>
      <strong style="color:var(--fg)">SendGrid:</strong> smtp.sendgrid.net:587 TLS (user: apikey)<br>
      <strong style="color:var(--fg)">Mailgun:</strong> smtp.mailgun.org:587 TLS<br>
      <strong style="color:var(--fg)">Local:</strong> localhost:25 None
    </div>
  </div>
</div>
</div>

<!-- â"€â"€ AUTO-APPROVAL TAB â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php elseif($activeTab==='autoapprove'): ?>
<div class="card" style="max-width:600px">
  <div class="card-header"><h2><i class="fa-solid fa-bolt"></i>Auto-Approval Rules</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">Configure rules for automatic deposit/withdrawal processing. Use carefully  -  auto-approved deposits will be immediately credited to MT5.</p>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_autoapprove">
    <div style="padding:16px;border:1px solid rgba(108,140,255,.25);border-radius:10px;margin-bottom:16px;background:rgba(108,140,255,.04)">
    <label class="toggle-wrap" style="font-weight:600;margin-bottom:14px">
        <input type="checkbox" name="auto_approve_deposits" <?= $get('auto_approve_deposits')=='1'?'checked':'' ?>>
        <span class="toggle-lbl">Enable Auto-Approval for Deposits</span>
      </label>
      <div class="form-group" style="margin-bottom:10px">
        <label class="form-label">Maximum Auto-Approve Amount ($)</label>
        <input type="number" name="auto_approve_max_amount" class="form-control" min="0" step="0.01" value="<?= e($get('auto_approve_max_amount','500')) ?>">
        <small style="color:var(--fg2)">Deposits above this amount will always require manual review.</small>
      </div>
      <label class="toggle-wrap">
        <input type="checkbox" name="auto_approve_kyc_required" <?= $get('auto_approve_kyc_required','1')=='1'?'checked':'' ?>>
        <span class="toggle-lbl">Only auto-approve if client has approved KYC</span>
      </label>
    </div>
    <div style="padding:16px;border:1px solid rgba(239,68,68,.2);border-radius:10px;margin-bottom:16px;background:rgba(239,68,68,.04)">
      <label class="toggle-wrap">
        <input type="checkbox" name="auto_reject_unverified" <?= $get('auto_reject_unverified')=='1'?'checked':'' ?>>
        <span class="toggle-lbl">Auto-reject withdrawals from unverified (no KYC) clients</span>
      </label>
    </div>
    <div style="padding:16px;border:1px solid rgba(5,150,105,.25);border-radius:10px;margin-bottom:16px;background:rgba(5,150,105,.04)">
      <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:12px">Withdrawal Auto-Approval</div>
      <label class="toggle-wrap" style="margin-bottom:12px">
        <input type="checkbox" name="auto_approve_withdrawals" <?= $get('auto_approve_withdrawals','0')==='1'?'checked':'' ?>>
        <span class="toggle-lbl">Enable Auto-Approval for Withdrawals</span>
      </label>
      <div class="form-group" style="margin-bottom:10px">
        <label class="form-label">Max Auto-Approve Amount ($)</label>
        <input type="number" name="auto_approve_withdrawal_max" class="form-control" style="max-width:200px" min="0" step="0.01" value="<?= e($get('auto_approve_withdrawal_max','200')) ?>">
        <small style="color:var(--fg2)">Withdrawals above this amount require dual approval.</small>
      </div>
      <label class="toggle-wrap">
        <input type="checkbox" name="auto_approve_wd_kyc_required" <?= $get('auto_approve_wd_kyc_required','1')==='1'?'checked':'' ?>>
        <span class="toggle-lbl">Only auto-approve if client has approved KYC</span>
      </label>
    </div>
    <div style="padding:16px;border:1px solid var(--bor);border-radius:10px;margin-bottom:16px;background:var(--inp)">
      <div style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);margin-bottom:12px">Client Retention Automation</div>
      <label class="toggle-wrap" style="margin-bottom:12px">
        <input type="checkbox" name="retention_enabled" <?= $get('retention_enabled','1')==='1'?'checked':'' ?>>
        <span class="toggle-lbl">Enable dormancy detection & retention notifications</span>
      </label>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Dormant if no login for (days)</label>
          <input type="number" name="retention_dormancy_login_days" class="form-control" min="1" value="<?= e($get('retention_dormancy_login_days','30')) ?>">
        </div>
        <div class="form-group">
          <label class="form-label">Dormant if no trade for (days)</label>
          <input type="number" name="retention_dormancy_trade_days" class="form-control" min="1" value="<?= e($get('retention_dormancy_trade_days','60')) ?>">
        </div>
      </div>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save Auto-Approval Rules</button>
  </form>
</div>

<!-- ── MT5 API TAB ─────────────────────────────────────────────────────── -->
<?php elseif($activeTab==='mt5'): ?>
<div class="grid-2">

<!-- Status card -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-plug"></i>MT5 Manager Connection</h2></div>

  <div id="mt5-mismatch-banner" style="display:none;margin-bottom:14px;padding:12px 14px;border-radius:10px;font-size:13px;background:rgba(239,68,68,.1);border:1.5px solid rgba(239,68,68,.4);color:#ef4444;font-weight:600">
    <i class="fa-solid fa-triangle-exclamation"></i> This service is connected to a <u>different</u> broker than the one configured in <code>appsettings.json</code> — likely left over from a reconnect test. Click <strong>Reconnect</strong> below to restore the configured broker.
  </div>

  <div id="mt5-status-box" style="padding:18px 14px;border-radius:10px;border:1px solid var(--bor);margin-bottom:18px;background:rgba(0,0,0,.03);min-height:110px">
    <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px">
      <span id="mt5-dot" style="width:14px;height:14px;border-radius:50%;background:#6b7280;flex-shrink:0;display:inline-block;transition:background .3s"></span>
      <span id="mt5-label" style="font-weight:700;font-size:15px">Checking…</span>
    </div>
    <div id="mt5-details" style="font-size:13px;color:var(--fg2);line-height:1.9"></div>
  </div>

  <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px">
    <button class="btn btn-primary" onclick="mt5Action('reconnect')" id="btn-reconnect">
      <i class="fa-solid fa-rotate"></i> Reconnect
    </button>
    <button class="btn btn-danger" onclick="mt5Action('disconnect')" id="btn-disconnect">
      <i class="fa-solid fa-plug-circle-xmark"></i> Disconnect
    </button>
    <button class="btn btn-outline" onclick="mt5RefreshStatus()" id="btn-refresh">
      <i class="fa-solid fa-arrows-rotate"></i> Refresh
    </button>
  </div>

  <div id="mt5-action-msg" style="display:none;padding:10px 14px;border-radius:8px;font-size:13px;margin-bottom:14px"></div>

  <div style="padding:14px;border:1px solid var(--bor);border-radius:10px;background:rgba(108,140,255,.04)">
    <div style="font-size:12px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px">Current Configuration (config.php)</div>
    <div style="font-size:13px;line-height:2;font-family:monospace">
      <span style="color:var(--fg2)">API URL:</span> <strong><?= API_URL ?></strong><br>
      <span style="color:var(--fg2)">API Key:</span> <strong><?= substr(API_KEY,0,12) ?>…</strong>
    </div>
  </div>
</div>

<!-- Override credentials card -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i>Override MT5 Credentials</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:16px">Reconnect to a different MT5 server without editing <code>appsettings.json</code>. Leave blank to use the configured defaults.</p>
  <div id="mt5-override-badge" style="display:none;margin-bottom:14px;padding:8px 12px;border-radius:8px;font-size:12px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);color:#10b981">
    <i class="fa-solid fa-thumbtack"></i> A persisted override is currently active — it will survive a service restart.
    <button type="button" class="btn btn-xs btn-outline" id="btn-mt5-clear-override" style="margin-left:8px" onclick="mt5ClearOverride()">Revert to defaults</button>
  </div>
  <div class="form-group">
    <label class="form-label">MT5 Server (IP:Port)</label>
    <input type="text" id="mt5-server" class="form-control" placeholder="e.g. 194.163.188.207:1950">
  </div>
  <div class="form-group">
    <label class="form-label">Manager Login</label>
    <input type="number" id="mt5-login" class="form-control" placeholder="e.g. 7032">
  </div>
  <div class="form-group">
    <label class="form-label">Manager Password</label>
    <input type="password" id="mt5-password" class="form-control" placeholder="Leave blank to use appsettings.json">
  </div>
  <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px;margin-bottom:14px">
    <input type="checkbox" id="mt5-persist"> Persist this override (survive service restart / app pool recycle)
  </label>
  <button class="btn btn-primary btn-block" id="btn-mt5-connect-custom" onclick="mt5ConnectCustom()">
    <i class="fa-solid fa-plug-circle-check"></i> Connect with These Credentials
  </button>
  <div id="mt5-connecting-msg" style="display:none;margin-top:12px;padding:10px 14px;border-radius:8px;border:1px solid rgba(245,158,11,.3);background:rgba(245,158,11,.08);font-size:12px;color:#f59e0b">
    <i class="fa-solid fa-spinner fa-spin"></i> Connecting… a bad address can take up to ~50s to time out, please wait.
  </div>
  <div style="margin-top:16px;padding:12px 14px;border-radius:8px;border:1px solid rgba(239,68,68,.2);background:rgba(239,68,68,.04);font-size:12px;color:var(--fg2)">
    <i class="fa-solid fa-triangle-exclamation" style="color:#ef4444"></i>
    Unless "Persist" is checked, custom credentials apply for this session only and revert to <code>appsettings.json</code> on the next restart.
  </div>
</div>

</div><!-- /grid-2 -->

<!-- MT5 account behaviour settings -->
<form method="post" style="margin-top:16px">
  <?= csrf_field() ?><input type="hidden" name="action" value="save_mt5_behaviour">
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-gear"></i>MT5 Account Behaviour</h2></div>
    <div style="padding:4px 0 8px">
      <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid var(--bor)">
        <div>
          <div style="font-weight:600;font-size:14px">Record phone number in MT5 Manager</div>
          <div style="font-size:12px;color:var(--fg2);margin-top:3px">When enabled, the client's phone number is sent to MT5 when a new trading account is opened.</div>
        </div>
        <label style="flex-shrink:0;margin-left:20px;display:inline-flex;align-items:center;cursor:pointer">
          <input type="checkbox" name="mt5_send_phone" value="1" <?= ($get('mt5_send_phone','1')==='1')?'checked':'' ?> style="display:none" class="__ts-cb">
          <span class="__ts-track" style="width:44px;height:24px;background:var(--bor);border-radius:12px;position:relative;transition:background .2s;display:block;flex-shrink:0">
            <span class="__ts-thumb" style="position:absolute;width:18px;height:18px;background:#fff;border-radius:50%;top:3px;left:3px;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.25)"></span>
          </span>
        </label>
        <script>
        (function(){
          var lbl = document.currentScript.parentElement;
          var cb = lbl.querySelector('.__ts-cb');
          var track = lbl.querySelector('.__ts-track');
          var thumb = lbl.querySelector('.__ts-thumb');
          function sync(){ track.style.background=cb.checked?'var(--acc)':'var(--bor)'; thumb.style.transform=cb.checked?'translateX(20px)':''; }
          sync(); cb.addEventListener('change', sync);
        })();
        </script>
      </div>
    </div>
    <div style="padding:14px 18px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save MT5 Settings</button>
    </div>
  </div>
</form>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  function setBtn(disabled){
    ['btn-reconnect','btn-disconnect','btn-refresh'].forEach(function(id){
      var b=document.getElementById(id); if(b) b.disabled=disabled;
    });
  }
  function showMsg(text,type){
    var el=document.getElementById('mt5-action-msg');
    el.style.display='block';
    el.style.background=type==='ok'?'rgba(16,185,129,.12)':'rgba(239,68,68,.12)';
    el.style.border=type==='ok'?'1px solid rgba(16,185,129,.3)':'1px solid rgba(239,68,68,.3)';
    el.style.color=type==='ok'?'#10b981':'#ef4444';
    el.innerHTML=(type==='ok'?'&#10003; ':'&#9888; ')+text;
  }
  function renderStatus(d,errMsg){
    var dot=document.getElementById('mt5-dot'),
        label=document.getElementById('mt5-label'),
        det=document.getElementById('mt5-details');
    if(!d||d.ok===false){
      dot.style.background='#ef4444'; dot.style.boxShadow='0 0 0 4px rgba(239,68,68,.2)';
      label.textContent='MT5 WebAPI Unreachable';
      var reason=errMsg||d&&d.error||'Service not responding';
      det.innerHTML='<span style="color:#ef4444;font-weight:600"><i class="fa-solid fa-triangle-exclamation"></i> '+reason+'</span>'
        +'<br><span style="color:var(--fg2)">The MT5 WebAPI Windows Service is not running.</span>'
        +'<br><br><strong>To start it, run in PowerShell on this server:</strong>'
        +'<br><code style="display:block;margin-top:6px;padding:8px 10px;background:rgba(0,0,0,.12);border-radius:6px;font-size:12px">Start-Service MT5WebAPI; Start-Service MT5RestartWatcher</code>';
      return;
    }
    var ok=d.connected===true;
    dot.style.background=ok?'#10b981':'#ef4444';
    dot.style.boxShadow=ok?'0 0 0 4px rgba(16,185,129,.2)':'0 0 0 4px rgba(239,68,68,.2)';
    if(ok){
      label.textContent='Connected to MT5';
    } else if(d.manuallyDisconnected){
      label.textContent='MT5 Disconnected (by admin — auto-reconnect suppressed)';
    } else {
      label.textContent='MT5 Disconnected';
    }
    var html='';
    if(d.configMismatch){
      html+='<span style="color:var(--fg2)">Server:</span> <strong style="color:#ef4444">'+d.server+' &#9888; unexpected</strong><br>';
      html+='<span style="color:var(--fg2)">Login:</span> <strong style="color:#ef4444">'+d.login+' &#9888; unexpected</strong><br>';
      html+='<span style="color:var(--fg2)">Configured Server:</span> <strong>'+(d.configuredServer||'—')+'</strong><br>';
      html+='<span style="color:var(--fg2)">Configured Login:</span> <strong>'+(d.configuredLogin||'—')+'</strong><br>';
    } else {
      if(d.server)  html+='<span style="color:var(--fg2)">Server:</span> <strong>'+d.server+'</strong><br>';
      if(d.login)   html+='<span style="color:var(--fg2)">Login:</span> <strong>'+d.login+'</strong><br>';
    }
    if(d.copyEngine){
      var ce=d.copyEngine;
      html+='<span style="color:var(--fg2)">Copy Engine:</span> <strong>'+(ce.running?'Running':'Stopped')+'</strong><br>';
      if(ce.subscriptions!=null) html+='<span style="color:var(--fg2)">Subscriptions:</span> <strong>'+ce.subscriptions+'</strong><br>';
      if(ce.copiedTrades!=null)  html+='<span style="color:var(--fg2)">Copied Trades:</span> <strong>'+ce.copiedTrades+'</strong><br>';
      if(ce.lastPoll)            html+='<span style="color:var(--fg2)">Last Poll:</span> <strong>'+ce.lastPoll+'</strong><br>';
    }
    det.innerHTML=html||'(no details)';
    var badge=document.getElementById('mt5-override-badge');
    if(badge) badge.style.display=d.persistedOverride?'':'none';
    var mismatchBanner=document.getElementById('mt5-mismatch-banner');
    if(mismatchBanner) mismatchBanner.style.display=d.configMismatch?'':'none';
  }
  // ── All MT5 calls go through the PHP proxy (browser can't reach localhost:5199) ──
  var PROXY='ajax_mt5_proxy.php';
  function proxyPost(params,cb,timeoutMs){
    var fd=new FormData();
    Object.keys(params).forEach(function(k){fd.append(k,params[k]);});
    fd.append('_csrf','<?= csrf_token() ?>');
    fetch(PROXY,{method:'POST',body:fd,signal:AbortSignal.timeout(timeoutMs||30000)})
      .then(function(r){return r.json();})
      .then(cb)
      .catch(function(e){cb({ok:false,error:'Proxy error: '+e.message});});
  }
  // reconnect/clear_override can legitimately take up to ~46s server-side (4 retry
  // attempts x 10s each against a bad address) — give the browser fetch enough room
  // that it reflects the real result instead of aborting first.
  var RECONNECT_TIMEOUT_MS=70000;
  window.mt5RefreshStatus=function(){
    document.getElementById('mt5-dot').style.background='#f59e0b';
    proxyPost({action:'status'},function(d){
      if(d.ok===false&&d.error) renderStatus(null,d.error);
      else renderStatus(d);
    });
  };
  window.mt5Action=function(action){
    setBtn(true);
    var el=document.getElementById('mt5-action-msg'); if(el) el.style.display='none';
    proxyPost({action:action},function(res){
      showMsg(res.message||res.error||action+' done',res.ok?'ok':'err');
      setTimeout(mt5RefreshStatus,1200);
      setBtn(false);
    });
  };
  function setOverrideBtns(disabled){
    var connectBtn=document.getElementById('btn-mt5-connect-custom');
    var clearBtn=document.getElementById('btn-mt5-clear-override');
    if(connectBtn) connectBtn.disabled=disabled;
    if(clearBtn) clearBtn.disabled=disabled;
    var connecting=document.getElementById('mt5-connecting-msg');
    if(connecting) connecting.style.display=disabled?'block':'none';
  }
  window.mt5ConnectCustom=function(){
    var params={action:'reconnect'};
    var s=document.getElementById('mt5-server').value.trim();
    var l=document.getElementById('mt5-login').value.trim();
    var p=document.getElementById('mt5-password').value;
    var persist=document.getElementById('mt5-persist').checked;
    if(s) params.server=s;
    if(l) params.login=l;
    if(p) params.password=p;
    if(persist) params.persist='1';
    setBtn(true); setOverrideBtns(true);
    var el=document.getElementById('mt5-action-msg'); if(el) el.style.display='none';
    proxyPost(params,function(res){
      showMsg(res.message||res.error||'Done',res.ok?'ok':'err');
      setTimeout(mt5RefreshStatus,1200);
      setBtn(false); setOverrideBtns(false);
    },RECONNECT_TIMEOUT_MS);
  };
  window.mt5ClearOverride=function(){
    setBtn(true); setOverrideBtns(true);
    var el=document.getElementById('mt5-action-msg'); if(el) el.style.display='none';
    proxyPost({action:'clear_override'},function(res){
      showMsg(res.message||res.error||'Done',res.ok?'ok':'err');
      setTimeout(mt5RefreshStatus,1200);
      setBtn(false); setOverrideBtns(false);
    },RECONNECT_TIMEOUT_MS);
  };
  mt5RefreshStatus();
})();
</script>

<!-- ── SECURITY TAB ──────────────────────────────────────────────────────── -->
<?php elseif($activeTab==='security'): ?>
<div class="card" style="max-width:600px">
  <div class="card-header"><h2><i class="fa-solid fa-lock"></i>Change Admin Password</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="change_password">
    <div class="form-group"><label class="form-label">Current Password</label><input type="password" name="current_password" class="form-control" required></div>
    <div class="form-group"><label class="form-label">New Password</label><input type="password" name="new_password" class="form-control" required minlength="8"></div>
    <div class="form-group"><label class="form-label">Confirm New Password</label><input type="password" name="confirm_password" class="form-control" required minlength="8"></div>
    <button type="submit" class="btn btn-warning btn-block"><i class="fa-solid fa-key"></i> Change Password</button>
  </form>
</div>
<div class="card" style="max-width:600px;margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Recent Admin Logins</h2></div>
  <?php try { $logins = dbRows("SELECT l.*,a.name AS admin_name FROM crm_admin_logins l LEFT JOIN crm_admins a ON a.id=l.admin_id ORDER BY l.created_at DESC LIMIT 10"); } catch(Throwable $e) { $logins = []; } ?>
  <?php if($logins): ?>
  <table><thead><tr><th>Admin</th><th>IP</th><th>Time</th><th>Status</th></tr></thead><tbody>
  <?php foreach($logins as $lo): ?>
  <tr>
    <td><?= e($lo->admin_name??' - ') ?></td>
    <td><code><?= e($lo->ip??' - ') ?></code></td>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($lo->created_at)) ?></td>
    <td><?= badge($lo->status??'success') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  <?php else: ?><div class="empty"><i class="fa-solid fa-clock"></i><p>No login history yet.</p></div><?php endif; ?>
</div>

<!-- â"€â"€ SYSTEM TAB â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php elseif($activeTab==='system'): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-server"></i>System Info</h2></div>
  <div class="info-table">
    <?php
      $stats = [
        'Total Clients'        => dbCount("SELECT COUNT(*) FROM crm_clients"),
        'Active Clients'       => dbCount("SELECT COUNT(*) FROM crm_clients WHERE status='active'"),
        'Flagged Clients'      => dbCount("SELECT COUNT(*) FROM crm_clients WHERE is_flagged=1"),
        'Total IB Partners'    => dbCount("SELECT COUNT(*) FROM crm_ibs"),
        'Total Deposits'       => '$'.number_format((float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE status='approved'"),2),
        'Total Withdrawals'    => '$'.number_format((float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_withdrawals WHERE status='approved'"),2),
        'Pending KYC'          => dbCount("SELECT COUNT(*) FROM crm_documents WHERE status='pending'"),
        'Open Tickets'         => dbCount("SELECT COUNT(*) FROM crm_tickets WHERE status='open'"),
        'Audit Log Entries'    => dbCount("SELECT COUNT(*) FROM crm_audit_log"),
        'PHP Version'          => PHP_VERSION,
        'MySQL'                => dbVal("SELECT VERSION()"),
        'Database'             => CRM_DB_NAME,
        'MT5 API URL'          => API_URL,
        'Upload Dir'           => UPLOAD_DIR,
        'Session ID'           => session_id(),
      ];
      foreach ($stats as $label => $value): ?>
    <div class="info-row"><div class="info-key"><?= e($label) ?></div><div class="info-val" style="font-family:monospace"><?= e((string)$value) ?></div></div>
    <?php endforeach; ?>
  </div>
</div>

<?php elseif($activeTab==='mlm'): ?>
<!-- ══ MLM SYSTEM TAB ═══════════════════════════════════════════ -->
<?php $mlmOn = $get('mlm_enabled','1') !== '0'; ?>
<div class="card" style="max-width:640px">
  <div class="card-header" style="border-bottom-color:<?= $mlmOn?'rgba(52,211,153,.25)':'rgba(239,68,68,.25)' ?>">
    <h2><i class="fa-solid fa-diagram-project" style="color:<?= $mlmOn?'var(--green)':'var(--red)' ?>"></i> MLM System
      <span class="badge <?= $mlmOn?'badge-green':'badge-danger' ?>" style="margin-left:8px;font-size:12px"><?= $mlmOn?'ENABLED':'DISABLED' ?></span>
    </h2>
  </div>

  <?php if(!$mlmOn): ?>
  <div class="alert alert-danger" style="margin-bottom:18px">
    <i class="fa-solid fa-circle-xmark"></i>
    <strong>MLM is currently disabled.</strong> The MLM user portal is inaccessible and the MLM Network link is hidden from the client portal. CRM continues to work normally.
  </div>
  <?php endif; ?>

  <p style="color:var(--fg2);font-size:13px;margin-bottom:22px">
    Toggle the entire MLM system on or off with a single click. When disabled:
    <ul style="color:var(--fg2);font-size:13px;margin:8px 0 0 18px;line-height:2">
      <li>The <strong>MLM user portal</strong> shows a maintenance page to clients</li>
      <li>The <strong>MLM Network</strong> link disappears from the client sidebar</li>
      <li>The <strong>CRM, admin panel and IB portal</strong> are unaffected</li>
      <li>All MLM data is preserved — nothing is deleted</li>
    </ul>
  </p>

  <form method="post" action="?tab=mlm">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_mlm">
    <div style="display:flex;align-items:center;gap:20px;padding:20px;border-radius:12px;margin-bottom:22px;background:<?= $mlmOn?'rgba(52,211,153,.06)':'rgba(239,68,68,.06)' ?>;border:1px solid <?= $mlmOn?'rgba(52,211,153,.25)':'rgba(239,68,68,.25)' ?>">
      <label class="toggle-wrap" style="scale:1.4;margin-left:8px">
        <input type="checkbox" name="mlm_enabled" <?= $mlmOn?'checked':'' ?> onchange="this.form.submit()">
        <span class="toggle-lbl"></span>
      </label>
      <div style="margin-left:12px">
        <div style="font-weight:700;font-size:16px;color:<?= $mlmOn?'var(--green)':'var(--red)' ?>"><?= $mlmOn?'MLM System Active':'MLM System Disabled' ?></div>
        <div style="font-size:12px;color:var(--fg2);margin-top:3px"><?= $mlmOn?'Clients can access the MLM network portal.':'MLM portal is blocked. CRM works normally.' ?></div>
      </div>
    </div>
    <button type="submit" class="btn <?= $mlmOn?'btn-danger':'btn-success' ?> btn-block">
      <i class="fa-solid fa-power-off"></i> <?= $mlmOn?'Disable MLM System':'Enable MLM System' ?>
    </button>
  </form>
</div>

<?php elseif($activeTab==='primex'): ?>
<!-- ══ PRIMEX RANKS TAB ═══════════════════════════════════════════ -->
<?php
  $pxOn = $_pxEnabled !== '0';
?>
<div class="card" style="max-width:640px">
  <div class="card-header" style="border-bottom-color:<?= $pxOn?'rgba(52,211,153,.25)':'rgba(239,68,68,.25)' ?>">
    <h2><i class="fa-solid fa-crown" style="color:<?= $pxOn?'var(--green)':'var(--red)' ?>"></i> PrimeX Ranks Portal
      <span class="badge <?= $pxOn?'badge-green':'badge-danger' ?>" style="margin-left:8px;font-size:12px"><?= $pxOn?'ENABLED':'DISABLED' ?></span>
    </h2>
  </div>

  <?php if(!$pxOn): ?>
  <div class="alert alert-danger" style="margin-bottom:18px">
    <i class="fa-solid fa-circle-xmark"></i>
    <strong>PrimeX Ranks is currently disabled.</strong> The user portal is inaccessible. The admin panel continues to work normally.
  </div>
  <?php endif; ?>

  <p style="color:var(--fg2);font-size:13px;margin-bottom:22px">
    Toggle the PrimeX Ranks system on or off. When disabled:
    <ul style="color:var(--fg2);font-size:13px;margin:8px 0 0 18px;line-height:2">
      <li>The <strong>PrimeX user portal</strong> shows a maintenance page to clients</li>
      <li>The <strong>PrimeX admin panel</strong> is unaffected — admins can still manage</li>
      <li>The <strong>CRM, IB portal and MLM</strong> are unaffected</li>
      <li>All rank data, wallets and MT5 accounts are preserved — nothing is deleted</li>
    </ul>
  </p>

  <form method="post" action="?tab=primex">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_primex">
    <div style="display:flex;align-items:center;gap:20px;padding:20px;border-radius:12px;margin-bottom:22px;background:<?= $pxOn?'rgba(52,211,153,.06)':'rgba(239,68,68,.06)' ?>;border:1px solid <?= $pxOn?'rgba(52,211,153,.25)':'rgba(239,68,68,.25)' ?>">
      <label class="toggle-wrap" style="scale:1.4;margin-left:8px">
        <input type="checkbox" name="primex_enabled" <?= $pxOn?'checked':'' ?> onchange="this.form.submit()">
        <span class="toggle-lbl"></span>
      </label>
      <div style="margin-left:12px">
        <div style="font-weight:700;font-size:16px;color:<?= $pxOn?'var(--green)':'var(--red)' ?>"><?= $pxOn?'PrimeX Ranks Active':'PrimeX Ranks Disabled' ?></div>
        <div style="font-size:12px;color:var(--fg2);margin-top:3px"><?= $pxOn?'Users can access the PrimeX Ranks portal.':'PrimeX portal is blocked. CRM works normally.' ?></div>
      </div>
    </div>
    <button type="submit" class="btn <?= $pxOn?'btn-danger':'btn-success' ?> btn-block">
      <i class="fa-solid fa-power-off"></i> <?= $pxOn?'Disable PrimeX Ranks':'Enable PrimeX Ranks' ?>
    </button>
  </form>

  <!-- Quick links -->
  <div style="margin-top:22px;padding-top:18px;border-top:1px solid var(--bor)">
    <div style="font-size:12px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:10px">Quick Links</div>
    <div style="display:flex;gap:10px;flex-wrap:wrap">
      <a href="/primex/admin/" class="btn btn-secondary btn-sm" target="_blank"><i class="fa-solid fa-arrow-up-right-from-square"></i> PrimeX Admin Panel</a>
      <a href="/primex/admin/settings.php" class="btn btn-secondary btn-sm" target="_blank"><i class="fa-solid fa-gear"></i> PrimeX Settings</a>
    </div>
  </div>
</div>

<?php elseif($activeTab==='cron'): ?>
<?php
$cronLogDir  = dirname(__DIR__).'/logs';
$cronLogFile = $cronLogDir.'/ib_commission_sync_'.date('Y-m').'.log';
$lastLines   = [];
if (is_file($cronLogFile)) {
    $lines     = file($cronLogFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $lastLines = array_slice($lines, -20);
}
$cronPath = str_replace('/', DIRECTORY_SEPARATOR, dirname(__DIR__).'/cron/ib_commission_sync.php');

// MLM level advancement
$mlmLogFile   = dirname(__DIR__).'/mlm/logs/level_advancement.log';
$mlmLastLines = [];
if (is_file($mlmLogFile)) {
    $mlmLines     = file($mlmLogFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $mlmLastLines = array_slice($mlmLines, -20);
}
$mlmCronPath = str_replace('/', DIRECTORY_SEPARATOR, dirname(__DIR__).'/mlm/cron/level_advancement.php');

// Daily Sync
$mlmDailySyncPath  = str_replace('/', DIRECTORY_SEPARATOR, dirname(__DIR__).'/mlm/cron/daily_sync.php');
$mlmDailySyncLog   = dirname(__DIR__).'/mlm/logs/daily_sync.log';
$mlmDailySyncLines = is_file($mlmDailySyncLog) ? array_slice(file($mlmDailySyncLog, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES), -20) : [];

// MT5 Sync
$mlmMt5Path  = str_replace('/', DIRECTORY_SEPARATOR, dirname(__DIR__).'/mlm/cron/sync_mt5.php');
$mlmMt5Log   = dirname(__DIR__).'/mlm/logs/sync_mt5.log';
$mlmMt5Lines = is_file($mlmMt5Log) ? array_slice(file($mlmMt5Log, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES), -20) : [];

// Booster Tracking
$mlmBoosterPath  = str_replace('/', DIRECTORY_SEPARATOR, dirname(__DIR__).'/mlm/cron/booster_tracking.php');
$mlmBoosterLog   = dirname(__DIR__).'/mlm/logs/booster_tracking.log';
$mlmBoosterLines = is_file($mlmBoosterLog) ? array_slice(file($mlmBoosterLog, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES), -20) : [];

// Binary Matching
$mlmBinaryPath  = str_replace('/', DIRECTORY_SEPARATOR, dirname(__DIR__).'/mlm/cron/binary_matching.php');
$mlmBinaryLog   = dirname(__DIR__).'/mlm/logs/binary_matching.log';
$mlmBinaryLines = is_file($mlmBinaryLog) ? array_slice(file($mlmBinaryLog, FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES), -20) : [];
?>
<div class="grid-2" style="align-items:start">

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-clock"></i> IB Commission Auto-Sync Cron</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">
    IB commissions are calculated from MT5 closed trades. Schedule this script to run automatically
    so you never have to use the manual regen tool.
  </p>

  <div style="margin-bottom:20px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-linux"></i> Linux / cPanel Cron (every hour)</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;font-family:monospace;font-size:13px;color:var(--fg);user-select:all">
      0 * * * * php <?= e($cronPath) ?>
    </div>
  </div>

  <div style="margin-bottom:20px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-windows"></i> Windows Task Scheduler</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;font-size:12px;color:var(--fg2);line-height:2">
      <strong>Program:</strong> <code>php.exe</code><br>
      <strong>Arguments:</strong> <code><?= e($cronPath) ?></code><br>
      <strong>Schedule:</strong> Every 1 hour<br>
      <strong>Run as:</strong> IIS app pool user (with PHP access)
    </div>
  </div>

  <div style="margin-bottom:20px">
    <div class="form-label" style="margin-bottom:6px">Optional CLI flags</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;font-family:monospace;font-size:12px;color:var(--fg2);line-height:2.2">
      --hours=2 &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;# process last N hours only<br>
      --client=123 &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;# single client<br>
      --dry-run &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;# preview, no writes<br>
      --verbose &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;# detailed per-client log
    </div>
  </div>

  <div class="alert alert-info" style="font-size:12px">
    <i class="fa-solid fa-circle-info"></i>
    Safe to run multiple times — commissions deduplicate by MT5 deal ID automatically.
    Log: <code>logs/ib_commission_sync_YYYY-MM.log</code>
  </div>
</div>

<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Run Sync Now</h2></div>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">
      Trigger an immediate sync from the browser — same as running the cron on the server.
    </p>
    <div style="display:flex;gap:10px;align-items:center;margin-bottom:14px;flex-wrap:wrap">
      <label class="form-label" style="margin:0;white-space:nowrap">Look back</label>
      <select id="sync-hours" class="form-control" style="width:160px">
        <option value="1">Last 1 hour</option>
        <option value="6">Last 6 hours</option>
        <option value="24" selected>Last 24 hours</option>
        <option value="48">Last 48 hours</option>
        <option value="168">Last 7 days</option>
      </select>
      <button id="sync-btn" class="btn btn-primary" onclick="runSync()"><i class="fa-solid fa-play"></i> Run Now</button>
    </div>
    <div id="sync-progress" style="display:none">
      <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:13px">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px">
          <span id="sync-status" style="color:var(--fg2)">Starting...</span>
          <span id="sync-counter" style="color:var(--fg2);font-size:12px"></span>
        </div>
        <div style="background:var(--bg);border-radius:4px;height:6px;overflow:hidden;margin-bottom:10px">
          <div id="sync-bar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div>
        </div>
        <div id="sync-result" style="font-size:12px;color:var(--fg2)"></div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header" style="justify-content:space-between">
      <h2><i class="fa-solid fa-file-lines"></i> Recent Log (this month)</h2>
      <span style="font-size:11px;color:var(--fg2)"><?= e(basename($cronLogFile)) ?></span>
    </div>
    <?php if ($lastLines): ?>
    <div style="background:var(--bg3);border-radius:0 0 8px 8px;padding:12px 14px;font-family:monospace;font-size:11px;line-height:1.7;max-height:260px;overflow-y:auto">
      <?php foreach (array_reverse($lastLines) as $ll): ?>
      <div style="color:<?= (str_contains($ll,'ERROR')||str_contains($ll,'FATAL'))?'var(--red)':(str_contains($ll,'DONE')?'var(--green)':'var(--fg2)') ?>"><?= e($ll) ?></div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty"><i class="fa-solid fa-file-circle-question"></i><p>No log entries yet. Run the cron or click Run Now above.</p></div>
    <?php endif; ?>
  </div>
</div>
</div>

<hr style="border:none;border-top:1px solid var(--bor);margin:28px 0">

<div class="grid-2" style="align-items:start">

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-arrow-trend-up"></i> MLM Level Advancement Cron</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">
    Checks every active Auro Network user and automatically promotes them if they meet the rank
    criteria (direct referrals + business volume). Schedule this to run hourly so users advance
    in real-time without manual intervention.
  </p>

  <div style="margin-bottom:20px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-linux"></i> Linux / cPanel Cron (every hour)</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;font-family:monospace;font-size:13px;color:var(--fg);user-select:all">
      0 * * * * php <?= e($mlmCronPath) ?>
    </div>
  </div>

  <div style="margin-bottom:20px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-windows"></i> Windows Task Scheduler</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;font-size:12px;color:var(--fg2);line-height:2">
      <strong>Program:</strong> <code>php.exe</code><br>
      <strong>Arguments:</strong> <code><?= e($mlmCronPath) ?></code><br>
      <strong>Schedule:</strong> Every 1 hour<br>
      <strong>Run as:</strong> IIS app pool user (with PHP access)
    </div>
  </div>

  <div class="alert alert-info" style="font-size:12px">
    <i class="fa-solid fa-circle-info"></i>
    Safe to run multiple times — promotions are idempotent (already-promoted users are skipped).
    Cascades: if a user qualifies for multiple levels, all are awarded in one pass.
    Log: <code>mlm/logs/level_advancement.log</code>
  </div>
</div>

<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Run Level Check Now</h2></div>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">
      Trigger an immediate rank advancement check for all active users from the browser.
    </p>
    <div style="display:flex;gap:10px;align-items:center;margin-bottom:14px;flex-wrap:wrap">
      <button id="lvl-btn" class="btn btn-primary" onclick="runLevelSync()"><i class="fa-solid fa-play"></i> Run Now</button>
    </div>
    <div id="lvl-progress" style="display:none">
      <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:13px">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px">
          <span id="lvl-status" style="color:var(--fg2)">Starting...</span>
          <span id="lvl-counter" style="color:var(--fg2);font-size:12px"></span>
        </div>
        <div style="background:var(--bg);border-radius:4px;height:6px;overflow:hidden;margin-bottom:10px">
          <div id="lvl-bar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div>
        </div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header" style="justify-content:space-between">
      <h2><i class="fa-solid fa-file-lines"></i> Recent Log</h2>
      <span style="font-size:11px;color:var(--fg2)">mlm/logs/level_advancement.log</span>
    </div>
    <?php if ($mlmLastLines): ?>
    <div style="background:var(--bg3);border-radius:0 0 8px 8px;padding:12px 14px;font-family:monospace;font-size:11px;line-height:1.7;max-height:260px;overflow-y:auto">
      <?php foreach (array_reverse($mlmLastLines) as $ll): ?>
      <div style="color:<?= (str_contains($ll,'ERROR')||str_contains($ll,'FATAL'))?'var(--red)':(str_contains($ll,'promoted')?'var(--green)':'var(--fg2)') ?>"><?= e($ll) ?></div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty"><i class="fa-solid fa-file-circle-question"></i><p>No log entries yet. Run the cron or click Run Now above.</p></div>
    <?php endif; ?>
  </div>
</div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function runLevelSync() {
  var btn  = document.getElementById('lvl-btn');
  var prog = document.getElementById('lvl-progress');
  var bar  = document.getElementById('lvl-bar');
  var stat = document.getElementById('lvl-status');
  var ctr  = document.getElementById('lvl-counter');

  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Starting...';
  prog.style.display = 'block';
  bar.style.width = '0%';
  stat.textContent = 'Sending request...';
  ctr.textContent  = '';

  var form = new FormData();
  form.append('_csrf', '<?= csrf_token() ?>');

  fetch('ajax_mlm_level_sync.php', { method: 'POST', body: form })
    .then(function(r) {
      if (!r.ok) throw new Error('Server returned HTTP ' + r.status);
      return r.json();
    })
    .then(function(d) {
      if (!d.success) {
        bar.style.width = '0%';
        stat.innerHTML = '<span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> '
          + (d.error || 'Failed to start') + '</span>';
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-play"></i> Run Now';
        return;
      }

      bar.style.transition = 'width 15s linear';
      bar.style.width = '95%';
      stat.innerHTML = '<i class="fa-solid fa-circle-check" style="color:var(--green)"></i> '
        + 'Level check running in background. Page will refresh automatically.';

      var secs = 15;
      var interval = setInterval(function() {
        secs--;
        ctr.textContent = 'Refreshing in ' + secs + 's\u2026';
        if (secs <= 0) {
          clearInterval(interval);
          location.reload();
        }
      }, 1000);

      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-rotate"></i> Refresh Now';
      btn.onclick = function() { location.reload(); };
    })
    .catch(function(err) {
      bar.style.width = '0%';
      stat.innerHTML = '<span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> '
        + err.message + '</span>';
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-play"></i> Run Now';
    });
}
</script>

<?php
// Helper: render a log block
function renderCronLog(array $lines, string $okWord = 'OK'): string {
    if (!$lines) return '<div class="empty"><i class="fa-solid fa-file-circle-question"></i><p>No log entries yet.</p></div>';
    $out = '<div style="background:var(--bg3);border-radius:0 0 8px 8px;padding:12px 14px;font-family:monospace;font-size:11px;line-height:1.7;max-height:220px;overflow-y:auto">';
    foreach (array_reverse($lines) as $ll) {
        $col = (str_contains($ll,'ERROR')||str_contains($ll,'FATAL')) ? 'var(--red)' : (str_contains($ll,$okWord) ? 'var(--green)' : 'var(--fg2)');
        $out .= '<div style="color:'.$col.'">'.htmlspecialchars($ll,ENT_QUOTES).'</div>';
    }
    return $out.'</div>';
}
?>

<hr style="border:none;border-top:1px solid var(--bor);margin:28px 0">

<!-- ═══ MLM DAILY SYNC ═══════════════════════════════════════════════════ -->
<div class="grid-2" style="align-items:start">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-rotate"></i> MLM Daily Sync Cron</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">
    Backfills <code>mlm_transactions</code> from approved CRM deposits, recalculates each user's
    <code>total_invested</code>, syncs MT5 <code>initial_deposit</code>, then runs a full level
    advancement pass. This is the most important MLM cron — run it at minimum twice daily.
  </p>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-linux"></i> Linux / cPanel</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-family:monospace;font-size:12px;color:var(--fg);user-select:all">0 6,18 * * * php <?= e($mlmDailySyncPath) ?></div>
  </div>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-windows"></i> Windows Task Scheduler</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:12px;color:var(--fg2);line-height:2">
      <strong>Program:</strong> <code>php.exe</code><br><strong>Arguments:</strong> <code><?= e($mlmDailySyncPath) ?></code><br><strong>Schedule:</strong> Every 12 hours (06:00 &amp; 18:00)
    </div>
  </div>
  <div class="alert alert-info" style="font-size:12px"><i class="fa-solid fa-circle-info"></i> Idempotent — duplicate deposits are skipped via <code>crm_deposit_id</code> unique guard. Log: <code>mlm/logs/daily_sync.log</code></div>
</div>
<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Run Daily Sync Now</h2></div>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">Trigger an immediate full sync from the browser.</p>
    <button id="ds-btn" class="btn btn-primary" onclick="runMlmJob({btn:'ds-btn',prog:'ds-prog',bar:'ds-bar',stat:'ds-stat',ctr:'ds-ctr',endpoint:'ajax_mlm_daily_sync.php',secs:35,label:'Daily sync'})"><i class="fa-solid fa-play"></i> Run Now</button>
    <div id="ds-prog" style="display:none;margin-top:14px">
      <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:13px">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px"><span id="ds-stat" style="color:var(--fg2)">Starting...</span><span id="ds-ctr" style="color:var(--fg2);font-size:12px"></span></div>
        <div style="background:var(--bg);border-radius:4px;height:6px;overflow:hidden"><div id="ds-bar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div></div>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-header" style="justify-content:space-between"><h2><i class="fa-solid fa-file-lines"></i> Recent Log</h2><span style="font-size:11px;color:var(--fg2)">mlm/logs/daily_sync.log</span></div>
    <?= renderCronLog($mlmDailySyncLines, 'DONE') ?>
  </div>
</div>
</div>

<hr style="border:none;border-top:1px solid var(--bor);margin:28px 0">

<!-- ═══ MT5 ACCOUNT SYNC ══════════════════════════════════════════════════ -->
<div class="grid-2" style="align-items:start">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-server"></i> MLM MT5 Account Sync Cron</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">
    Syncs balance, equity and status for every active Auro Network MT5 account directly from the
    MT5 API. Keeps dashboard account cards current. Run every 15 minutes.
  </p>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-linux"></i> Linux / cPanel</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-family:monospace;font-size:12px;color:var(--fg);user-select:all">*/15 * * * * php <?= e($mlmMt5Path) ?></div>
  </div>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-windows"></i> Windows Task Scheduler</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:12px;color:var(--fg2);line-height:2">
      <strong>Program:</strong> <code>php.exe</code><br><strong>Arguments:</strong> <code><?= e($mlmMt5Path) ?></code><br><strong>Schedule:</strong> Every 15 minutes
    </div>
  </div>
  <div class="alert alert-info" style="font-size:12px"><i class="fa-solid fa-circle-info"></i> Safe to run anytime. Only queries active accounts. Log: <code>mlm/logs/sync_mt5.log</code></div>
</div>
<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Run MT5 Sync Now</h2></div>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">Trigger an immediate MT5 account balance sync.</p>
    <button id="mt5s-btn" class="btn btn-primary" onclick="runMlmJob({btn:'mt5s-btn',prog:'mt5s-prog',bar:'mt5s-bar',stat:'mt5s-stat',ctr:'mt5s-ctr',endpoint:'ajax_mlm_sync_mt5.php',secs:15,label:'MT5 sync'})"><i class="fa-solid fa-play"></i> Run Now</button>
    <div id="mt5s-prog" style="display:none;margin-top:14px">
      <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:13px">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px"><span id="mt5s-stat" style="color:var(--fg2)">Starting...</span><span id="mt5s-ctr" style="color:var(--fg2);font-size:12px"></span></div>
        <div style="background:var(--bg);border-radius:4px;height:6px;overflow:hidden"><div id="mt5s-bar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div></div>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-header" style="justify-content:space-between"><h2><i class="fa-solid fa-file-lines"></i> Recent Log</h2><span style="font-size:11px;color:var(--fg2)">mlm/logs/sync_mt5.log</span></div>
    <?= renderCronLog($mlmMt5Lines, 'synced') ?>
  </div>
</div>
</div>

<hr style="border:none;border-top:1px solid var(--bor);margin:28px 0">

<!-- ═══ BOOSTER TRACKING ══════════════════════════════════════════════════ -->
<div class="grid-2" style="align-items:start">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-rocket"></i> MLM Booster Tracking Cron</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">
    Refreshes rolling referral counts in <code>mlm_booster_tracking</code> for every user. The
    BoosterIncomeCalculator reads this table to determine booster bonus eligibility — keeping it
    current ensures correct booster payouts. Run once daily.
  </p>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-linux"></i> Linux / cPanel</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-family:monospace;font-size:12px;color:var(--fg);user-select:all">0 2 * * * php <?= e($mlmBoosterPath) ?></div>
  </div>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-windows"></i> Windows Task Scheduler</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:12px;color:var(--fg2);line-height:2">
      <strong>Program:</strong> <code>php.exe</code><br><strong>Arguments:</strong> <code><?= e($mlmBoosterPath) ?></code><br><strong>Schedule:</strong> Daily at 02:00
    </div>
  </div>
  <div class="alert alert-info" style="font-size:12px"><i class="fa-solid fa-circle-info"></i> Safe to re-run — overwrites aggregate counts. Log: <code>mlm/logs/booster_tracking.log</code></div>
</div>
<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Run Booster Refresh Now</h2></div>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">Trigger an immediate booster tracking table refresh.</p>
    <button id="bst-btn" class="btn btn-primary" onclick="runMlmJob({btn:'bst-btn',prog:'bst-prog',bar:'bst-bar',stat:'bst-stat',ctr:'bst-ctr',endpoint:'ajax_mlm_booster_tracking.php',secs:20,label:'Booster refresh'})"><i class="fa-solid fa-play"></i> Run Now</button>
    <div id="bst-prog" style="display:none;margin-top:14px">
      <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:13px">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px"><span id="bst-stat" style="color:var(--fg2)">Starting...</span><span id="bst-ctr" style="color:var(--fg2);font-size:12px"></span></div>
        <div style="background:var(--bg);border-radius:4px;height:6px;overflow:hidden"><div id="bst-bar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div></div>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-header" style="justify-content:space-between"><h2><i class="fa-solid fa-file-lines"></i> Recent Log</h2><span style="font-size:11px;color:var(--fg2)">mlm/logs/booster_tracking.log</span></div>
    <?= renderCronLog($mlmBoosterLines, 'updated') ?>
  </div>
</div>
</div>

<hr style="border:none;border-top:1px solid var(--bor);margin:28px 0">

<!-- ═══ BINARY MATCHING ════════════════════════════════════════════════════ -->
<div class="grid-2" style="align-items:start">
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-code-branch"></i> MLM Binary Matching Income</h2></div>
  <p style="color:var(--fg2);font-size:13px;margin-bottom:18px">
    Calculates binary matching income for a specific date range. Run weekly or monthly after
    confirming team volumes. Accepts an optional custom percentage override.
  </p>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px"><i class="fa-brands fa-linux"></i> Example (last week)</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-family:monospace;font-size:11px;color:var(--fg);user-select:all">php <?= e($mlmBinaryPath) ?> --period_from=2026-03-16 --period_to=2026-03-22</div>
  </div>
  <div style="margin-bottom:16px">
    <div class="form-label" style="margin-bottom:6px">Optional flags</div>
    <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-family:monospace;font-size:11px;color:var(--fg2);line-height:2.2">
      --period_from=YYYY-MM-DD &nbsp; # start date (inclusive)<br>
      --period_to=YYYY-MM-DD &nbsp;&nbsp;&nbsp; # end date (inclusive)<br>
      --pct=0.03 &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp; # override matching % (default from settings)
    </div>
  </div>
  <div class="alert alert-warning" style="font-size:12px"><i class="fa-solid fa-triangle-exclamation"></i> <strong>Not idempotent</strong> — running the same period twice will create duplicate payouts. Always check the log before re-running. Log: <code>mlm/logs/binary_matching.log</code></div>
</div>
<div>
  <div class="card" style="margin-bottom:14px">
    <div class="card-header"><h2><i class="fa-solid fa-bolt"></i> Run Binary Matching Now</h2></div>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:14px">Select the period and optional pct override, then trigger.</p>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px">
      <div>
        <div class="form-label" style="font-size:12px;margin-bottom:4px">Period From</div>
        <input type="date" id="bm-from" class="form-control" value="<?= date('Y-m-d', strtotime('last monday')) ?>">
      </div>
      <div>
        <div class="form-label" style="font-size:12px;margin-bottom:4px">Period To</div>
        <input type="date" id="bm-to" class="form-control" value="<?= date('Y-m-d', strtotime('last sunday')) ?>">
      </div>
    </div>
    <div style="display:flex;gap:10px;align-items:flex-end;margin-bottom:14px">
      <div style="flex:1">
        <div class="form-label" style="font-size:12px;margin-bottom:4px">Custom % <span style="color:var(--fg2);font-weight:400">(optional, e.g. 0.03)</span></div>
        <input type="number" id="bm-pct" class="form-control" placeholder="Leave blank for default" step="0.001" min="0.001" max="1">
      </div>
      <button id="bm-btn" class="btn btn-primary" onclick="runBinaryMatching()"><i class="fa-solid fa-play"></i> Run Now</button>
    </div>
    <div id="bm-prog" style="display:none">
      <div style="background:var(--bg3);border:1px solid var(--bor);border-radius:8px;padding:10px 14px;font-size:13px">
        <div style="display:flex;justify-content:space-between;margin-bottom:8px"><span id="bm-stat" style="color:var(--fg2)">Starting...</span><span id="bm-ctr" style="color:var(--fg2);font-size:12px"></span></div>
        <div style="background:var(--bg);border-radius:4px;height:6px;overflow:hidden"><div id="bm-bar" style="height:100%;width:0%;background:var(--acc);transition:width .3s"></div></div>
      </div>
    </div>
  </div>
  <div class="card">
    <div class="card-header" style="justify-content:space-between"><h2><i class="fa-solid fa-file-lines"></i> Recent Log</h2><span style="font-size:11px;color:var(--fg2)">mlm/logs/binary_matching.log</span></div>
    <?= renderCronLog($mlmBinaryLines, 'DONE') ?>
  </div>
</div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// Generic MLM cron job runner — used by Daily Sync, MT5 Sync, Booster
function runMlmJob(opts) {
  var btn  = document.getElementById(opts.btn);
  var prog = document.getElementById(opts.prog);
  var bar  = document.getElementById(opts.bar);
  var stat = document.getElementById(opts.stat);
  var ctr  = document.getElementById(opts.ctr);
  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Starting...';
  prog.style.display = 'block';
  bar.style.width = '0%';
  stat.textContent = 'Sending request...';
  ctr.textContent = '';
  var form = new FormData();
  form.append('_csrf', '<?= csrf_token() ?>');
  if (opts.extra) opts.extra(form);
  fetch(opts.endpoint, {method:'POST', body:form})
    .then(function(r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
    .then(function(d) {
      if (!d.success) {
        bar.style.width = '0%';
        stat.innerHTML = '<span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> ' + (d.error || 'Failed') + '</span>';
        btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-play"></i> Run Now'; return;
      }
      bar.style.transition = 'width ' + opts.secs + 's linear';
      bar.style.width = '95%';
      stat.innerHTML = '<i class="fa-solid fa-circle-check" style="color:var(--green)"></i> ' + opts.label + ' running in background. Page will refresh automatically.';
      var s = opts.secs;
      var iv = setInterval(function() {
        s--; ctr.textContent = 'Refreshing in ' + s + 's\u2026';
        if (s <= 0) { clearInterval(iv); location.reload(); }
      }, 1000);
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-rotate"></i> Refresh Now';
      btn.onclick = function() { location.reload(); };
    })
    .catch(function(err) {
      bar.style.width = '0%';
      stat.innerHTML = '<span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> ' + err.message + '</span>';
      btn.disabled = false; btn.innerHTML = '<i class="fa-solid fa-play"></i> Run Now';
    });
}

function runBinaryMatching() {
  var from = document.getElementById('bm-from').value;
  var to   = document.getElementById('bm-to').value;
  var pct  = document.getElementById('bm-pct').value;
  if (!from || !to) { alert('Please select both period dates.'); return; }
  if (from > to) { alert('Period From must be on or before Period To.'); return; }
  runMlmJob({
    btn: 'bm-btn', prog: 'bm-prog', bar: 'bm-bar', stat: 'bm-stat', ctr: 'bm-ctr',
    endpoint: 'ajax_mlm_binary_matching.php',
    secs: 30,
    label: 'Binary matching (' + from + ' \u2192 ' + to + ')',
    extra: function(form) {
      form.append('period_from', from);
      form.append('period_to', to);
      if (pct) form.append('pct', pct);
    }
  });
}
</script>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function runSync() {
  var hours = document.getElementById('sync-hours').value;
  var btn   = document.getElementById('sync-btn');
  var prog  = document.getElementById('sync-progress');
  var bar   = document.getElementById('sync-bar');
  var stat  = document.getElementById('sync-status');
  var ctr   = document.getElementById('sync-counter');
  var res   = document.getElementById('sync-result');

  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Starting...';
  prog.style.display = 'block';
  bar.style.width = '0%';
  stat.textContent = 'Sending request...';
  ctr.textContent  = '';
  res.innerHTML    = '';

  var form = new FormData();
  form.append('hours', hours);
  form.append('_csrf', '<?= csrf_token() ?>');

  fetch('ajax_ib_commission_sync.php', { method: 'POST', body: form })
    .then(function(r) {
      if (!r.ok) throw new Error('Server returned HTTP ' + r.status);
      return r.json();
    })
    .then(function(d) {
      if (!d.success) {
        bar.style.width = '0%';
        stat.innerHTML = '<span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> '
          + (d.error || 'Failed to start sync') + '</span>';
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-play"></i> Run Now';
        return;
      }

      // Background process started — animate bar and count down to refresh
      bar.style.transition = 'width 30s linear';
      bar.style.width = '95%';
      stat.innerHTML = '<i class="fa-solid fa-circle-check" style="color:var(--green)"></i> '
        + 'Sync running in background for the last <strong>' + d.hours + 'h</strong>. '
        + 'Page will refresh automatically with results.';
      ctr.textContent = '';
      res.innerHTML   = '';

      var secs = 35;
      var interval = setInterval(function() {
        secs--;
        ctr.textContent = 'Refreshing in ' + secs + 's…';
        if (secs <= 0) {
          clearInterval(interval);
          location.reload();
        }
      }, 1000);

      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-rotate"></i> Refresh Now';
      btn.onclick = function() { location.reload(); };
    })
    .catch(function(err) {
      bar.style.width = '0%';
      stat.innerHTML = '<span style="color:var(--red)"><i class="fa-solid fa-circle-xmark"></i> '
        + err.message + '</span>';
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-play"></i> Run Now';
    });
}
</script>

<?php endif; ?>

<style>
/* System info rows use a fixed-width key column */
.info-row{display:grid;grid-template-columns:200px 1fr;padding:9px 16px;border-bottom:1px solid var(--bor);font-size:13px}
.info-key{color:var(--fg2)} .info-val{color:var(--fg);font-weight:500}
@media(max-width:768px){.info-row{grid-template-columns:1fr;gap:2px;padding:8px 12px}.info-key{font-size:12px}}
</style>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';

