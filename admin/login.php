<?php
require_once __DIR__.'/../config.php';
$err = '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!csrf_check()) { $err='Invalid request.'; }
    else {
        $u = trim($_POST['username']??'');
        $p = $_POST['password']??'';
        $row = dbRow("SELECT * FROM crm_admins WHERE username=?",[$u]);
        // Brute-force protection: check lockout
        if ($row && !empty($row->locked_until) && strtotime($row->locked_until) > time()) {
            $err = 'Account temporarily locked. Try again later.';
        } elseif ($row && password_verify($p,$row->password)) {
            // Reset failed attempts on success
            dbAffect("UPDATE crm_admins SET failed_logins=0, locked_until=NULL WHERE id=?",[$row->id]);
            // ── 2FA check ────────────────────────────────────────────────────
            $tfa = dbRow("SELECT secret,enabled FROM crm_admin_2fa WHERE admin_id=? AND enabled=1", [$row->id]);
            if ($tfa) {
                // Store pre-auth state — 2FA code required before session is granted
                $_SESSION['_2fa_pending_id']   = $row->id;
                $_SESSION['_2fa_pending_name'] = $row->name;
                $_SESSION['_2fa_pending_role'] = $row->role;
                $_SESSION['_2fa_secret']       = $tfa->secret;
                session_write_close();
                header('Location: two_factor_verify.php'); exit;
            }
            // No 2FA — proceed with full login
            session_regenerate_id(true);
            $_SESSION['crm_admin_id']   = $row->id;
            $_SESSION['crm_admin_name'] = $row->name;
            $_SESSION['crm_admin_role'] = $row->role;
            dbAffect("UPDATE crm_admins SET last_login=NOW() WHERE id=?",[$row->id]);
            session_write_close();
            // Redirect restricted admins to their first allowed section if they have no dashboard permission
            $loginRedirect = 'index.php';
            if ($row->role !== 'superadmin' && $row->permissions !== null) {
                $permsArr = json_decode($row->permissions, true);
                if (is_array($permsArr) && !in_array('dashboard', $permsArr, true)) {
                    $navPages = ['clients','leads','deposits','withdrawals','kyc','tickets','trading_accounts','ibs','ib_tree',
                                 'reports','risk_dashboard','risk_analysis','copy_trading','trade_monitor','bonuses',
                                 'balance_ops','leverage_requests','payment_methods','account_types','broadcast',
                                 'banners','notifications','audit_log','login_as','managers','settings',
                                 'portal_access','ib_group_commissions','ib_trade_commissions'];
                    foreach ($permsArr as $pk) {
                        if (in_array($pk, $navPages, true)) { $loginRedirect = $pk.'.php'; break; }
                    }
                }
            }
            header('Location: '.$loginRedirect); exit;
        } else {
            // Increment failed attempts
            if ($row) {
                $fails = (int)($row->failed_logins ?? 0) + 1;
                $lockUntil = $fails >= 5 ? date('Y-m-d H:i:s', time() + 900) : null; // 15 min lockout after 5 fails
                dbAffect("UPDATE crm_admins SET failed_logins=?, locked_until=? WHERE id=?", [$fails, $lockUntil, $row->id]);
            }
            $err = 'Invalid username or password.';
        }
    }
}
?><!DOCTYPE html><html><head><title>Admin Login — <?= CRM_BRAND ?></title>
<?php include __DIR__.'/../_style.php'; ?>
</head><body class="auth-page">
<div class="auth-wrap">
<div class="auth-box">
  <div class="logo">
    <i class="fa-solid fa-user-shield"></i>
    <h1><?= CRM_BRAND ?></h1>
    <p>Admin Portal</p>
  </div>
  <?php if($err): ?><div class="alert alert-danger"><i class="fa-solid fa-circle-xmark"></i><?= e($err) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <div class="form-group">
      <label class="form-label">Username</label>
      <div class="input-icon"><i class="fa-solid fa-user"></i>
        <input type="text" name="username" class="form-control" placeholder="Enter username" required autofocus value="<?= e($_POST['username']??'') ?>">
      </div>
    </div>
    <div class="form-group" style="margin-bottom:20px">
      <label class="form-label">Password</label>
      <div class="input-icon"><i class="fa-solid fa-lock"></i>
        <input type="password" name="password" class="form-control" placeholder="Enter password" required>
      </div>
    </div>
    <button class="btn btn-primary" style="width:100%"><i class="fa-solid fa-right-to-bracket"></i> Sign In</button>
  </form>
  <div class="auth-links" style="margin-top:20px">
    <a href="<?= USER_URL ?>/login">Client Portal</a> &nbsp;·&nbsp; <a href="<?= IB_URL ?>/login">IB Portal</a>
  </div>
</div>
</div>
</body></html>
