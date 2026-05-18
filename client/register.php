<?php
require_once __DIR__.'/../config.php';
if (!empty($_SESSION['crm_client_id'])) { header('Location: '.USER_BASE.'/index.php'); exit; }

$err = $success = '';
$countries = ['Afghanistan','Albania','Algeria','Andorra','Angola','Argentina','Armenia','Australia','Austria','Azerbaijan','Bahamas','Bahrain','Bangladesh','Belarus','Belgium','Belize','Benin','Bolivia','Bosnia and Herzegovina','Botswana','Brazil','Brunei','Bulgaria','Burkina Faso','Cambodia','Cameroon','Canada','Chile','China','Colombia','Congo','Croatia','Cuba','Cyprus','Czech Republic','Denmark','Dominican Republic','Ecuador','Egypt','El Salvador','Estonia','Ethiopia','Fiji','Finland','France','Georgia','Germany','Ghana','Greece','Guatemala','Guinea','Honduras','Hungary','Iceland','India','Indonesia','Iran','Iraq','Ireland','Israel','Italy','Jamaica','Japan','Jordan','Kazakhstan','Kenya','Kosovo','Kuwait','Kyrgyzstan','Laos','Latvia','Lebanon','Libya','Liechtenstein','Lithuania','Luxembourg','Malaysia','Maldives','Mali','Malta','Mexico','Moldova','Mongolia','Montenegro','Morocco','Mozambique','Myanmar','Namibia','Nepal','Netherlands','New Zealand','Nicaragua','Niger','Nigeria','North Macedonia','Norway','Oman','Pakistan','Palestine','Panama','Papua New Guinea','Paraguay','Peru','Philippines','Poland','Portugal','Qatar','Romania','Russia','Rwanda','Saudi Arabia','Senegal','Serbia','Singapore','Slovakia','Slovenia','Somalia','South Africa','South Korea','South Sudan','Spain','Sri Lanka','Sudan','Sweden','Switzerland','Syria','Taiwan','Tajikistan','Tanzania','Thailand','Togo','Trinidad and Tobago','Tunisia','Turkey','Turkmenistan','Uganda','Ukraine','United Arab Emirates','United Kingdom','United States','Uruguay','Uzbekistan','Venezuela','Vietnam','Yemen','Zambia','Zimbabwe'];

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $firstName = trim($_POST['first_name']??'');
    $lastName  = trim($_POST['last_name']??'');
    $email     = strtolower(trim($_POST['email']??''));
    $phone     = trim($_POST['phone']??'');
    $country   = trim($_POST['country']??'');
    $password  = $_POST['password']??'';
    $confirm   = $_POST['confirm_password']??'';
    $refCode   = trim($_POST['referral_code']??'');

    if (!$firstName||!$lastName||!$email||!$password) { $err='Please fill in all required fields.'; }
    elseif (!filter_var($email,FILTER_VALIDATE_EMAIL)) { $err='Please enter a valid email address.'; }
    elseif (strlen($password)<6) { $err='Password must be at least 6 characters.'; }
    elseif ($password!==$confirm) { $err='Passwords do not match.'; }
    elseif (dbCount("SELECT COUNT(*) FROM crm_clients WHERE email=?",[$email])>0) { $err='An account with this email already exists.'; }
    else {
        $ibId = 0;
        if ($refCode) {
            $ib = dbRow("SELECT id FROM crm_ibs WHERE referral_code=? AND status='active'",[$refCode]);
            if ($ib) $ibId = $ib->id;
        }
        try {
            $clientId = dbExec(
                "INSERT INTO crm_clients (first_name,last_name,email,password,phone,country,ib_id,status,kyc_status,email_verify_token) VALUES (?,?,?,?,?,?,?,'pending','none',?)",
                [$firstName,$lastName,$email,password_hash($password,PASSWORD_BCRYPT),$phone,$country,$ibId,bin2hex(random_bytes(32))]
            );
            if ($ibId) {
                // increment IB client count
                dbAffect("UPDATE crm_ibs SET total_clients=total_clients+1 WHERE id=?",[$ibId]);
            }
            // ── PrimeX Rank System: auto-provision profile & link referrer ──
            try {
                $pxNewClientId = $clientId; $pxEmail = $email;
                $pxFirstName = $firstName; $pxLastName = $lastName;
                require_once dirname(__DIR__).'/primex/hooks/on_crm_registration.php';
            } catch (\Throwable $_pxEx) { error_log('[PrimeX] registration hook for client #'.$clientId.': '.$_pxEx->getMessage()); }
            notify('client',$clientId,'Welcome to '.CRM_BRAND,'Your account has been created and is pending approval. We will notify you once activated.');
            notify('admin', 0,'New Client Registered',$firstName.' '.$lastName.' registered. Please review and activate.');
            // Auto-assign manager based on country
            try {
                $defaultMgr = dbRow("SELECT cm.admin_id FROM crm_managers cm WHERE cm.is_enabled=1 AND cm.is_default=1 LIMIT 1");
                if (!$defaultMgr) {
                    // Sequential assignment: next enabled manager by sort_order
                    $lastAssigned = (int)dbVal("SELECT manager_id FROM crm_clients WHERE manager_id IS NOT NULL ORDER BY id DESC LIMIT 1");
                    $mgrs = dbRows("SELECT cm.admin_id FROM crm_managers cm WHERE cm.is_enabled=1 ORDER BY cm.sort_order,cm.admin_id");
                    if ($mgrs) {
                        $idx = 0;
                        foreach($mgrs as $i=>$m) { if($m->admin_id === $lastAssigned) { $idx=($i+1)%count($mgrs); break; } }
                        $defaultMgr = $mgrs[$idx];
                    }
                }
                if ($defaultMgr) {
                    // Check geo restrictions
                    $mgrRow = dbRow("SELECT geo_mode,allowed_countries FROM crm_managers WHERE admin_id=?",[$defaultMgr->admin_id]);
                    $canAssign = true;
                    if ($mgrRow && $mgrRow->allowed_countries) {
                        $allowed = json_decode($mgrRow->allowed_countries,true)??[];
                        $clientCountry = strtoupper($country);
                        $canAssign = $mgrRow->geo_mode==='allow' ? in_array($clientCountry,$allowed) : !in_array($clientCountry,$allowed);
                    }
                    if ($canAssign) dbAffect("UPDATE crm_clients SET manager_id=? WHERE id=?",[$defaultMgr->admin_id,$clientId]);
                }
            } catch(\Throwable $e) {}
            // Fire event notification
            fireEventNotification('new_registration',['client_id'=>$clientId,'name'=>"$firstName $lastName",'email'=>$email,'country'=>$country]);
            header('Location: '.USER_URL.'/login.php?registered=1'); exit;
        } catch (\Throwable $dbEx) {
            error_log('[Register] DB error: '.$dbEx->getMessage());
            $err = 'Registration failed due to a server error. Please try again or contact support.';
        }
    }
}
$brand = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: 'ForexCRM';
?><!DOCTYPE html>
<html lang="en"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Register — <?= e($brand) ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body class="auth-page">
<div class="auth-wrap">
  <div class="auth-box" style="max-width:480px">
    <div class="auth-brand"><i class="fa-solid fa-chart-pie"></i><?= e($brand) ?></div>
    <h2 class="auth-title">Open an Account</h2>
    <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><?= e($err) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-row">
        <div class="form-group"><label class="form-label">First Name *</label><input type="text" name="first_name" class="form-control" required value="<?= e($_POST['first_name']??'') ?>"></div>
        <div class="form-group"><label class="form-label">Last Name *</label><input type="text" name="last_name" class="form-control" required value="<?= e($_POST['last_name']??'') ?>"></div>
      </div>
      <div class="form-group"><label class="form-label">Email Address *</label><input type="email" name="email" class="form-control" required value="<?= e($_POST['email']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Phone</label><input type="tel" name="phone" class="form-control" value="<?= e($_POST['phone']??'') ?>"></div>
      <div class="form-group"><label class="form-label">Country *</label>
        <select name="country" class="form-control" required>
          <option value="">— Select Country —</option>
          <?php foreach($countries as $c): ?><option value="<?= e($c) ?>" <?= ($_POST['country']??'')===$c?'selected':'' ?>><?= e($c) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="form-row">
        <div class="form-group"><label class="form-label">Password *</label><input type="password" name="password" class="form-control" required minlength="6"></div>
        <div class="form-group"><label class="form-label">Confirm Password *</label><input type="password" name="confirm_password" class="form-control" required minlength="6"></div>
      </div>
      <div class="form-group"><label class="form-label">Referral Code <span style="color:var(--fg2);font-weight:normal">(optional)</span></label>
        <input type="text" name="referral_code" class="form-control" placeholder="Enter IB referral code if you have one" value="<?= e($_GET['ref']??$_POST['referral_code']??'') ?>">
      </div>
      <div style="margin-bottom:16px;font-size:12px;color:var(--fg2)">By registering you agree to our terms and conditions.</div>
      <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-user-plus"></i> Create Account</button>
    </form>
    <p class="auth-footer">Already have an account? <a href="login.php">Sign in</a></p>
  </div>
</div>
</body></html>
