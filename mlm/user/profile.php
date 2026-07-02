<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Profile';
$pageSection = 'profile';
$err = $ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'change_investor_pw') {
        $acctId   = (int)($_POST['mt5_account_id'] ?? 0);
        $newInvPw = trim($_POST['investor_password'] ?? '');
        if (strlen($newInvPw) < 6) {
            $err = 'Investor password must be at least 6 characters.';
        } else {
            $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=? AND user_id=?",
                           [$acctId, (int)$user->id]);
            if (!$acct) {
                $err = 'MT5 account not found.';
            } else {
                $res = mt5Post("/api/User/{$acct->mt5_login}/password/investor",
                               ['password' => $newInvPw]);
                if (!empty($res['success']) || (isset($res['retCode']) && (int)$res['retCode'] === 0)) {
                    $ok = 'Investor password updated for MT5 account #'.(int)$acct->mt5_login.'.';
                    AuditLogger::log('mt5_investor_pw_change', 'mlm_mt5_accounts', $acctId, [],
                        ['user_id' => (int)$user->id, 'mt5_login' => (int)$acct->mt5_login]);
                } else {
                    $err = 'Could not change password: '.e($res['error'] ?? $res['message'] ?? 'MT5 API error');
                }
            }
        }
    } elseif ($action === 'update') {
        $fn      = trim($_POST['first_name']??'');
        $ln      = trim($_POST['last_name']??'');
        $phone   = trim($_POST['phone']??'');
        $country = trim($_POST['country']??'');
        if (!$fn) $err = 'First name required.';
        else {
            mlmAffect("UPDATE mlm_users SET first_name=?,last_name=?,phone=?,country=? WHERE id=?",
                [$fn,$ln,$phone,$country,(int)$user->id]);
            $ok = 'Profile updated.';
            $user = mlmRow("SELECT * FROM mlm_users WHERE id=?", [(int)$user->id]);
        }
    } elseif ($action === 'password') {
        $cur = $_POST['current_password']??'';
        $new = $_POST['new_password']??'';
        $cnf = $_POST['confirm_password']??'';
        if (!password_verify($cur, $user->password_hash)) $err = 'Current password incorrect.';
        elseif (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) $err = 'Password must be at least 8 characters and include a letter and a number.';
        elseif ($new !== $cnf) $err = 'Passwords do not match.';
        else {
            $hash = password_hash($new, PASSWORD_BCRYPT, ['cost'=>12]);
            mlmAffect("UPDATE mlm_users SET password_hash=? WHERE id=?", [$hash, (int)$user->id]);
            $ok = 'Password changed successfully.';
        }
    }
}

include __DIR__.'/_layout.php';
?>
<div class="page-header"><div><h1>Profile</h1><p>Manage your account settings</p></div></div>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;max-width:820px">
<div class="card">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">Personal Information</h3>
  <form method="POST">
    <?=csrf_field()?><input type="hidden" name="action" value="update">
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px">
      <div><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">First Name</label>
        <input type="text" name="first_name" class="form-control" value="<?=e($user->first_name)?>" required></div>
      <div><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">Last Name</label>
        <input type="text" name="last_name" class="form-control" value="<?=e($user->last_name??'')?>"></div>
    </div>
    <div style="margin-bottom:12px"><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">Email (readonly)</label>
      <input type="email" class="form-control" value="<?=e($user->email)?>" readonly style="opacity:.6"></div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px">
      <div><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">Phone</label>
        <input type="tel" name="phone" class="form-control" value="<?=e($user->phone??'')?>"></div>
      <div><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">Country</label>
        <input type="text" name="country" class="form-control" value="<?=e($user->country??'')?>"></div>
    </div>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save Profile</button>
  </form>
</div>

<div class="card">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">Change Password</h3>
  <form method="POST">
    <?=csrf_field()?><input type="hidden" name="action" value="password">
    <div style="margin-bottom:12px"><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">Current Password</label>
      <input type="password" name="current_password" class="form-control" required></div>
    <div style="margin-bottom:12px"><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">New Password</label>
      <input type="password" name="new_password" class="form-control" required minlength="8"></div>
    <div style="margin-bottom:16px"><label style="font-size:12px;color:var(--fg2);display:block;margin-bottom:5px">Confirm Password</label>
      <input type="password" name="confirm_password" class="form-control" required></div>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-key"></i> Update Password</button>
  </form>

  <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--bor)">
    <h4 style="font-size:13px;font-weight:600;margin-bottom:8px;color:var(--fg2)">Account Info</h4>
    <div style="font-size:12px;color:var(--fg3);line-height:1.8">
      <div>Member since: <?=date('d M Y',strtotime($user->created_at))?></div>
      <div>Current Level: <b style="color:var(--acc)">Level <?=(int)$user->current_level?></b></div>
      <div>KYC Status: <?=badge($user->kyc_status)?></div>
      <?php if($user->crm_client_id): ?>
      <div style="color:var(--green)"><i class="fa fa-link"></i> Linked to CRM account</div>
      <?php endif; ?>
    </div>
  </div>
</div>
</div>

<?php
// ── Copy Trading MT5 Accounts ──────────────────────────────────────────────
$ctCount = (int)mlmVal("SELECT COUNT(*) FROM mlm_mt5_accounts WHERE user_id=?", [(int)$user->id]);
?>
<?php if ($ctCount > 0): ?>
<div style="max-width:820px;margin-top:24px">
  <div class="card" style="border-color:rgba(59,130,246,.25);background:rgba(59,130,246,.04);display:flex;align-items:center;gap:16px;padding:18px 22px;flex-wrap:wrap">
    <div style="width:44px;height:44px;border-radius:12px;background:rgba(59,130,246,.15);border:1.5px solid rgba(59,130,246,.25);display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="fa fa-chart-line" style="color:#3b82f6;font-size:18px"></i>
    </div>
    <div style="flex:1;min-width:180px">
      <div style="font-weight:700;font-size:15px;color:#3b82f6">Copy Trading Accounts (<?=$ctCount?>)</div>
      <div style="font-size:12px;color:var(--fg2);margin-top:2px">View account details, equity, withdrawals and change your investor password</div>
    </div>
    <a href="copy_trading.php" class="btn btn-sm" style="background:rgba(59,130,246,.15);color:#3b82f6;border:1px solid rgba(59,130,246,.25)">
      <i class="fa fa-arrow-right"></i> Manage Accounts
    </a>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
