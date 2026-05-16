<?php
require_once dirname(__DIR__).'/bootstrap.php';

// Auto-login via CRM admin session
if (!empty($_SESSION['crm_admin_id']) || !empty($_SESSION['mlm_admin_id'])) {
    header('Location: '.MLM_ADMIN_URL.'/index.php'); exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $err = 'Security check failed.'; }
    else {
        $email    = strtolower(trim($_POST['email']??''));
        $password = $_POST['password']??'';
        $admin = mlmRow("SELECT * FROM mlm_admins WHERE email=? AND is_active=1", [$email]);
        if (!$admin || !password_verify($password, $admin->password_hash)) {
            $err = 'Invalid credentials.';
        } else {
            session_regenerate_id(true);
            $_SESSION['mlm_admin_id']   = (int)$admin->id;
            $_SESSION['mlm_admin_name'] = $admin->name;
            $_SESSION['mlm_admin_role'] = $admin->role;
            mlmAffect("UPDATE mlm_admins SET last_login=NOW() WHERE id=?", [(int)$admin->id]);
            header('Location: '.MLM_ADMIN_URL.'/index.php'); exit;
        }
    }
}
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Admin Login — <?=e(MLM_BRAND)?></title>
<?php include dirname(__DIR__).'/_style.php'; ?>
<style>body{background:var(--bg);display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.auth-card{background:var(--card);border:1px solid var(--bor);border-radius:22px;padding:36px 32px;width:100%;max-width:400px}
.auth-card h1{font-size:21px;font-weight:700;margin-bottom:6px}p.sub{color:var(--fg2);font-size:13px;margin-bottom:24px}
.form-group{margin-bottom:16px}.form-group label{display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500}
</style></head><body>
<div class="auth-card">
  <h1><i class="fa fa-shield-halved" style="color:#f59e0b;margin-right:8px"></i><?=e(MLM_BRAND)?></h1>
  <p class="sub">Admin Panel Login</p>
  <?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>
  <form method="POST">
    <?=csrf_field()?>
    <div class="form-group"><label>Email</label>
      <input type="email" name="email" class="form-control" required autofocus></div>
    <div class="form-group"><label>Password</label>
      <input type="password" name="password" class="form-control" required></div>
    <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center">
      <i class="fa fa-right-to-bracket"></i> Login</button>
  </form>
</div></body></html>
