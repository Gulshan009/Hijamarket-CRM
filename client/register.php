<?php
require_once __DIR__.'/../config.php';
if (!empty($_SESSION['crm_client_id'])) { header('Location: '.USER_BASE.'/index.php'); exit; }

// ── Click tracking for referral links ────────────────────────────────────────
$_refCode = trim($_GET['ref'] ?? $_SESSION['_ref_code'] ?? '');
if ($_refCode) $_SESSION['_ref_code'] = $_refCode; // persist across POST

if ($_refCode && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        // Resolve which IB owns this code
        $isBase   = dbRow("SELECT id FROM crm_ibs WHERE referral_code=? AND status='active'", [$_refCode]);
        $_clickIb = $isBase ?: null;
        if (!$_clickIb) {
            $customLink = dbRow("SELECT ib_id FROM crm_ib_referral_links WHERE code=? AND is_active=1", [$_refCode]);
            if ($customLink) {
                $_clickIb = (object)['id' => $customLink->ib_id];
                dbAffect("UPDATE crm_ib_referral_links SET clicks=clicks+1 WHERE code=? AND is_active=1", [$_refCode]);
            }
        }
        if ($_clickIb) {
            // Detect device
            $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
            $device = preg_match('/Mobi|Android|iPhone/i', $ua) ? 'mobile'
                    : (preg_match('/Tablet|iPad/i', $ua) ? 'tablet' : 'desktop');
            $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? ''));
            // Insert click record (one per IP hash per day per IB to avoid inflation)
            $alreadyToday = dbVal(
                "SELECT COUNT(*) FROM crm_ib_link_clicks WHERE ib_id=? AND ip_hash=? AND DATE(clicked_at)=CURDATE()",
                [$_clickIb->id, $ipHash]
            );
            if (!$alreadyToday) {
                $clickId = dbExec(
                    "INSERT INTO crm_ib_link_clicks (ib_id,referral_code,utm_source,utm_medium,utm_campaign,utm_content,ip_hash,device,clicked_at) VALUES (?,?,?,?,?,?,?,?,NOW())",
                    [$_clickIb->id, $_refCode,
                     $_GET['utm_source'] ?? '', $_GET['utm_medium'] ?? '',
                     $_GET['utm_campaign'] ?? '', $_GET['utm_content'] ?? '',
                     $ipHash, $device]
                );
                dbAffect("UPDATE crm_ibs SET total_link_clicks=total_link_clicks+1 WHERE id=?", [$_clickIb->id]);
                $_SESSION['_click_id'] = $clickId;
            }
        }
    } catch(\Throwable $e) {}
}

$err = $success = '';
$countries = ['Afghanistan','Albania','Algeria','Andorra','Angola','Argentina','Armenia','Australia','Austria','Azerbaijan','Bahamas','Bahrain','Bangladesh','Belarus','Belgium','Belize','Benin','Bolivia','Bosnia and Herzegovina','Botswana','Brazil','Brunei','Bulgaria','Burkina Faso','Cambodia','Cameroon','Canada','Chile','China','Colombia','Congo','Croatia','Cuba','Cyprus','Czech Republic','Denmark','Dominican Republic','Ecuador','Egypt','El Salvador','Estonia','Ethiopia','Fiji','Finland','France','Georgia','Germany','Ghana','Greece','Guatemala','Guinea','Honduras','Hungary','Iceland','India','Indonesia','Iran','Iraq','Ireland','Israel','Italy','Jamaica','Japan','Jordan','Kazakhstan','Kenya','Kosovo','Kuwait','Kyrgyzstan','Laos','Latvia','Lebanon','Libya','Liechtenstein','Lithuania','Luxembourg','Malaysia','Maldives','Mali','Malta','Mexico','Moldova','Mongolia','Montenegro','Morocco','Mozambique','Myanmar','Namibia','Nepal','Netherlands','New Zealand','Nicaragua','Niger','Nigeria','North Macedonia','Norway','Oman','Pakistan','Palestine','Panama','Papua New Guinea','Paraguay','Peru','Philippines','Poland','Portugal','Qatar','Romania','Russia','Rwanda','Saudi Arabia','Senegal','Serbia','Singapore','Slovakia','Slovenia','Somalia','South Africa','South Korea','South Sudan','Spain','Sri Lanka','Sudan','Sweden','Switzerland','Syria','Taiwan','Tajikistan','Tanzania','Thailand','Togo','Trinidad and Tobago','Tunisia','Turkey','Turkmenistan','Uganda','Ukraine','United Arab Emirates','United Kingdom','United States','Uruguay','Uzbekistan','Venezuela','Vietnam','Yemen','Zambia','Zimbabwe'];

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $firstName = trim($_POST['first_name']??'');
    $lastName  = trim($_POST['last_name']??'');
    $email     = strtolower(trim($_POST['email']??''));
    $phoneDial = trim($_POST['phone_dial']??'');
    $phoneDial = explode(' ', $phoneDial)[0]; // extract +XX part only
    $phone     = $phoneDial ? $phoneDial.' '.trim($_POST['phone']??'') : trim($_POST['phone']??'');
    $country   = trim($_POST['country']??'');
    $password  = $_POST['password']??'';
    $confirm   = $_POST['confirm_password']??'';
    $refCode   = trim($_POST['referral_code']??'');

    $agreeTerms = !empty($_POST['agree_terms']);
    $agreeRisk  = !empty($_POST['agree_risk']);
    if (!$firstName||!$lastName||!$email||!$password) { $err='Please fill in all required fields.'; }
    elseif (!filter_var($email,FILTER_VALIDATE_EMAIL)) { $err='Please enter a valid email address.'; }
    elseif (strlen($password)<6) { $err='Password must be at least 6 characters.'; }
    elseif ($password!==$confirm) { $err='Passwords do not match.'; }
    elseif (!$agreeTerms) { $err='You must agree to the Terms &amp; Conditions and Privacy Policy.'; }
    elseif (!$agreeRisk)  { $err='You must acknowledge the Risk Disclosure.'; }
    elseif (dbCount("SELECT COUNT(*) FROM crm_clients WHERE email=?",[$email])>0) { $err='An account with this email already exists.'; }
    else {
        $ibId = 0; $clientReferrerId = 0;
        if ($refCode) {
            // Check base referral code first
            $ibByCode = dbRow("SELECT id FROM crm_ibs WHERE referral_code=? AND status='active'", [$refCode]);
            if ($ibByCode) {
                $ibId = $ibByCode->id;
            } else {
                // Try as a custom referral link code
                try {
                    $customLink = dbRow("SELECT ib_id FROM crm_ib_referral_links WHERE code=? AND is_active=1", [$refCode]);
                    if ($customLink) $ibId = $customLink->ib_id;
                } catch(\Throwable $e) {}
                // Try as a client personal referral code (crm_clients.ref_code)
                if (!$ibId) {
                    try {
                        $refClient = dbRow("SELECT id FROM crm_clients WHERE ref_code=?", [$refCode]);
                        if ($refClient) $clientReferrerId = (int)$refClient->id;
                    } catch(\Throwable $e) {}
                }
            }
        }
        try {
            $clientId = dbExec(
                "INSERT INTO crm_clients (first_name,last_name,email,password,phone,country,ib_id,status,kyc_status,email_verify_token) VALUES (?,?,?,?,?,?,?,'pending','none',?)",
                [$firstName,$lastName,$email,password_hash($password,PASSWORD_BCRYPT),$phone,$country,$ibId,bin2hex(random_bytes(32))]
            );
            if ($ibId) {
                dbAffect("UPDATE crm_ibs SET total_clients=total_clients+1, total_conversions=total_conversions+1 WHERE id=?",[$ibId]);
                // Increment registration count on custom referral link if used
                if ($refCode) {
                    try {
                        $isBase = dbVal("SELECT 1 FROM crm_ibs WHERE referral_code=? AND status='active'", [$refCode]);
                        if (!$isBase) {
                            dbAffect("UPDATE crm_ib_referral_links SET registrations=registrations+1 WHERE code=? AND is_active=1", [$refCode]);
                        }
                    } catch(\Throwable $e) {}
                }
                // Mark click record as converted
                try {
                    $clickId = $_SESSION['_click_id'] ?? 0;
                    if ($clickId) {
                        dbAffect("UPDATE crm_ib_link_clicks SET converted=1, client_id=?, converted_at=NOW() WHERE id=?",
                            [$clientId, $clickId]);
                    } else {
                        // Fallback: mark the most recent click from same session
                        $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? ''));
                        dbAffect("UPDATE crm_ib_link_clicks SET converted=1, client_id=?, converted_at=NOW() WHERE ib_id=? AND ip_hash=? AND converted=0 ORDER BY clicked_at DESC LIMIT 1",
                            [$clientId, $ibId, $ipHash]);
                    }
                    unset($_SESSION['_click_id'], $_SESSION['_ref_code']);
                } catch(\Throwable $e) {}
            }
            // Record client-to-client referral
            if ($clientReferrerId > 0 && $clientReferrerId !== $clientId) {
                try {
                    dbExec("INSERT IGNORE INTO crm_client_referrals (referrer_id, referred_id) VALUES (?,?)",
                        [$clientReferrerId, $clientId]);
                } catch(\Throwable $e) {}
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
      <div class="form-group"><label class="form-label">Phone</label>
        <div style="display:flex;gap:6px">
          <select name="phone_dial" style="width:130px;flex-shrink:0" class="form-control">
            <?php
            $dialCodes = ['+1 🇺🇸 US','+1 🇨🇦 CA','+7 🇷🇺 RU','+20 🇪🇬 EG','+27 🇿🇦 ZA','+30 🇬🇷 GR','+31 🇳🇱 NL','+32 🇧🇪 BE','+33 🇫🇷 FR','+34 🇪🇸 ES','+36 🇭🇺 HU','+39 🇮🇹 IT','+40 🇷🇴 RO','+41 🇨🇭 CH','+43 🇦🇹 AT','+44 🇬🇧 GB','+45 🇩🇰 DK','+46 🇸🇪 SE','+47 🇳🇴 NO','+48 🇵🇱 PL','+49 🇩🇪 DE','+51 🇵🇪 PE','+52 🇲🇽 MX','+54 🇦🇷 AR','+55 🇧🇷 BR','+56 🇨🇱 CL','+57 🇨🇴 CO','+58 🇻🇪 VE','+60 🇲🇾 MY','+61 🇦🇺 AU','+62 🇮🇩 ID','+63 🇵🇭 PH','+64 🇳🇿 NZ','+65 🇸🇬 SG','+66 🇹🇭 TH','+81 🇯🇵 JP','+82 🇰🇷 KR','+84 🇻🇳 VN','+86 🇨🇳 CN','+90 🇹🇷 TR','+91 🇮🇳 IN','+92 🇵🇰 PK','+93 🇦🇫 AF','+94 🇱🇰 LK','+95 🇲🇲 MM','+98 🇮🇷 IR','+212 🇲🇦 MA','+213 🇩🇿 DZ','+216 🇹🇳 TN','+218 🇱🇾 LY','+220 🇬🇲 GM','+221 🇸🇳 SN','+234 🇳🇬 NG','+251 🇪🇹 ET','+254 🇰🇪 KE','+255 🇹🇿 TZ','+256 🇺🇬 UG','+260 🇿🇲 ZM','+263 🇿🇼 ZW','+966 🇸🇦 SA','+971 🇦🇪 AE','+972 🇮🇱 IL','+973 🇧🇭 BH','+974 🇶🇦 QA','+975 🇧🇹 BT','+976 🇲🇳 MN','+977 🇳🇵 NP','+994 🇦🇿 AZ','+995 🇬🇪 GE','+998 🇺🇿 UZ'];
            $selDial = $_POST['phone_dial'] ?? '+1 🇺🇸 US';
            foreach ($dialCodes as $dc): $dcVal = explode(' ',$dc)[0]; ?>
            <option value="<?= e($dc) ?>" <?= $selDial===$dc?'selected':'' ?>><?= e($dc) ?></option>
            <?php endforeach; ?>
          </select>
          <input type="tel" name="phone" class="form-control" placeholder="Phone number" value="<?= e($_POST['phone']??'') ?>" style="flex:1">
        </div>
      </div>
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
      <?php
        $_rTerms   = dbVal("SELECT `value` FROM crm_settings WHERE `key`='terms_url'")   ?: '#';
        $_rPrivacy = dbVal("SELECT `value` FROM crm_settings WHERE `key`='privacy_url'") ?: '#';
        $_rRisk    = dbVal("SELECT `value` FROM crm_settings WHERE `key`='risk_disclosure_url'") ?: '#';
      ?>
      <div style="margin-bottom:16px;background:rgba(239,68,68,.07);border:1px solid rgba(239,68,68,.25);border-radius:8px;padding:12px 14px;font-size:12px">
        <div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:8px">
          <input type="checkbox" id="agree_terms" name="agree_terms" required style="margin-top:2px;flex-shrink:0;accent-color:var(--acc)">
          <label for="agree_terms" style="cursor:pointer;line-height:1.55;color:var(--fg)">
            I have read and agree to the
            <a href="<?= e($_rTerms) ?>" target="_blank" rel="noopener" style="color:var(--acc);font-weight:600">Terms &amp; Conditions</a>
            and
            <a href="<?= e($_rPrivacy) ?>" target="_blank" rel="noopener" style="color:var(--acc);font-weight:600">Privacy Policy</a>.
          </label>
        </div>
        <div style="display:flex;align-items:flex-start;gap:10px">
          <input type="checkbox" id="agree_risk" name="agree_risk" required style="margin-top:2px;flex-shrink:0;accent-color:var(--red,#ef4444)">
          <label for="agree_risk" style="cursor:pointer;line-height:1.55;color:var(--fg)">
            I understand that trading CFDs and Forex involves substantial risk of loss and is not suitable for all investors.
            I have read the <a href="<?= e($_rRisk) ?>" target="_blank" rel="noopener" style="color:var(--red,#ef4444);font-weight:600">Risk Disclosure</a>.
          </label>
        </div>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-user-plus"></i> Create Account</button>
    </form>
    <p class="auth-footer">Already have an account? <a href="login.php">Sign in</a></p>
  </div>
</div>
</body></html>
