<?php
require_once dirname(__DIR__).'/bootstrap.php';

// MLM registration is only accessible via CRM — require CRM client session
if (empty($_SESSION['crm_client_id']) && empty($_SESSION['mlm_user_id'])) {
    header('Location: '.CRM_USER_URL.'/login?redirect='.urlencode(MLM_USER_URL.'/register.php?crm=1')); exit;
}

// If already logged into MLM, go to dashboard
if (!empty($_SESSION['mlm_user_id'])) {
    header('Location: '.MLM_USER_URL.'/index.php'); exit;
}

// Force crm=1 flag when CRM session is present
if (!empty($_SESSION['crm_client_id']) && empty($_GET['crm'])) {
    header('Location: '.MLM_USER_URL.'/register.php?crm=1'.(!empty($_GET['ref'])?'&ref='.urlencode($_GET['ref']):'')); exit;
}

$err = '';
$ref = trim($_GET['ref'] ?? '');
$fromCrm = !empty($_GET['crm']) && !empty($_SESSION['crm_client_id']);

// Pre-fill from CRM session if coming from CRM portal
$crmPrefill = null;
if ($fromCrm && $crm_db) {
    $crmPrefill = crmRow(
        "SELECT id, email, first_name, last_name, phone, country FROM crm_clients WHERE id=?",
        [(int)$_SESSION['crm_client_id']]
    );
    // If MLM account already exists for this CRM client, just auto-login
    if ($crmPrefill) {
        $existing = mlmRow("SELECT id FROM mlm_users WHERE crm_client_id=?", [(int)$crmPrefill->id]);
        if ($existing) {
            $_SESSION['mlm_user_id'] = $existing->id;
            header('Location: '.MLM_USER_URL.'/index.php'); exit;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $err = 'Security check failed.'; }
    else {
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $fn       = trim($_POST['first_name'] ?? '');
        $ln       = trim($_POST['last_name'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $country  = trim($_POST['country'] ?? '');
        $refCode  = trim($_POST['ref_code'] ?? $ref);

        if (!$email || !$password || !$fn) { $err = 'Name, email and password are required.'; }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $err = 'Invalid email.'; }
        elseif (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) { $err = 'Password must be at least 8 characters and include a letter and a number.'; }
        elseif (mlmVal("SELECT id FROM mlm_users WHERE email=?", [$email])) { $err = 'Email already registered.'; }
        else {
            // Resolve referrer
            $referrerId = null;
            if ($refCode) {
                $refUser = mlmRow("SELECT id FROM mlm_users WHERE referral_code=?", [$refCode]);
                if ($refUser) $referrerId = (int)$refUser->id;
            }

            // Generate unique referral code
            do {
                $myRefCode = strtoupper(substr(md5(uniqid($email, true)), 0, 8));
            } while (mlmVal("SELECT id FROM mlm_users WHERE referral_code=?", [$myRefCode]));

            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost'=>12]);
            $userId = mlmExec(
                "INSERT INTO mlm_users
                 (email, first_name, last_name, phone, country, password_hash, referral_code, referrer_id, status, email_verified)
                 VALUES (?,?,?,?,?,?,?,?,'active',1)",
                [$email, $fn, $ln, $phone ?: null, $country ?: null, $hash, $myRefCode, $referrerId]
            );

            if ($referrerId) {
                mlmExec(
                    "INSERT INTO mlm_referrals (referrer_id, user_id, level_at_time)
                     SELECT ?,?,current_level FROM mlm_users WHERE id=?",
                    [$referrerId, $userId, $referrerId]
                );
                mlmNotify($referrerId, 'New Referral!', $fn.' '.$ln.' joined using your referral link.', 'success');
                // Check if referrer can now advance
                LevelAdvancementService::checkAndPromote($referrerId);
            }

            // Link CRM account: prefer session crm_client_id, fallback to email lookup
            $linkCrmId = !empty($_SESSION['crm_client_id']) ? (int)$_SESSION['crm_client_id'] : null;
            if (!$linkCrmId && $crm_db) {
                $crmClient = crmRow("SELECT id FROM crm_clients WHERE email=?", [$email]);
                if ($crmClient) $linkCrmId = (int)$crmClient->id;
            }
            if ($linkCrmId) {
                mlmAffect("UPDATE mlm_users SET crm_client_id=? WHERE id=?", [$linkCrmId, $userId]);
            }

            session_regenerate_id(true);
            $_SESSION['mlm_user_id'] = $userId;
            header('Location: '.MLM_USER_URL.'/index.php'); exit;
        }
    }
}
$pageTitle = 'Register';
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Register — <?=e(MLM_BRAND)?></title>
<?php include dirname(__DIR__).'/_style.php'; ?>
<style>
body{background:var(--bg);display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.auth-card{background:var(--card);border:1px solid var(--bor);border-radius:var(--rr,22px);padding:36px 32px;width:100%;max-width:480px}
.auth-card h1{font-size:22px;font-weight:700;margin-bottom:6px}
.auth-card p.sub{color:var(--fg2);font-size:13px;margin-bottom:24px}
.form-group{margin-bottom:16px}
.form-group label{display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500}
.row-2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
</style>
</head><body>
<div class="auth-card">
  <h1><i class="fa fa-network-wired" style="color:var(--acc);margin-right:8px"></i><?=e(MLM_BRAND)?></h1>
  <p class="sub"><?= $fromCrm ? 'Complete your Auro Network profile' : 'Create your account and start earning' ?></p>

  <?php if($fromCrm && $crmPrefill):?>
  <div class="alert alert-info" style="margin-bottom:16px"><i class="fa fa-link"></i> Setting up MLM account for <strong><?=e($crmPrefill->email)?></strong></div>
  <?php endif; ?>

  <?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

  <form method="POST">
    <?=csrf_field()?>
    <?php if($ref):?><input type="hidden" name="ref_code" value="<?=e($ref)?>">
    <div class="alert alert-info" style="margin-bottom:16px"><i class="fa fa-link"></i> Referred by code: <b><?=e($ref)?></b></div>
    <?php endif; ?>

    <div class="row-2">
      <div class="form-group">
        <label>First Name *</label>
        <input type="text" name="first_name" class="form-control" required value="<?=e($_POST['first_name'] ?? $crmPrefill->first_name ?? '')?>">
      </div>
      <div class="form-group">
        <label>Last Name</label>
        <input type="text" name="last_name" class="form-control" value="<?=e($_POST['last_name'] ?? $crmPrefill->last_name ?? '')?>">
      </div>
    </div>
    <div class="form-group">
      <label>Email Address *</label>
      <input type="email" name="email" class="form-control" required
             value="<?=e($_POST['email'] ?? $crmPrefill->email ?? '')?>"
             <?=$fromCrm && $crmPrefill ? 'readonly style="background:rgba(108,140,255,.06)"' : ''?>>
    </div>
    <div class="form-group">
      <label>Password * (min 6 characters)</label>
      <input type="password" name="password" class="form-control" required minlength="8">
    </div>
    <div class="row-2">
      <div class="form-group">
        <label>Phone</label>
        <input type="tel" name="phone" class="form-control" value="<?=e($_POST['phone'] ?? $crmPrefill->phone ?? '')?>">
      </div>
      <div class="form-group">
        <label>Country</label>
        <input type="text" name="country" class="form-control" value="<?=e($_POST['country'] ?? $crmPrefill->country ?? '')?>">
      </div>
    </div>
    <?php if(!$ref):?>
    <div class="form-group">
      <label>Referral Code (optional)</label>
      <input type="text" name="ref_code" class="form-control" value="" placeholder="Leave blank if none">
    </div>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;margin-top:4px">
      <i class="fa fa-user-plus"></i> Create Account
    </button>
  </form>
  <p style="text-align:center;margin-top:16px;font-size:13px;color:var(--fg2)">
    Already have an account? <a href="login.php" style="color:var(--acc)">Login</a>
  </p>
</div>
</body></html>
