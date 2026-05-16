<?php
require_once dirname(__DIR__).'/bootstrap.php';

// Auto-redirect if already logged in
if (!empty($_SESSION['px_admin_id']) || !empty($_SESSION['crm_admin_id'])) {
    header('Location: '.PX_ADMIN_URL.'/index.php'); exit;
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) {
        $err = 'Security check failed. Please try again.';
    } else {
        $email    = strtolower(trim($_POST['email']??''));
        $password = $_POST['password']??'';
        $admin = pxRow("SELECT * FROM px_admins WHERE email=? AND is_active=1", [$email]);
        if (!$admin || !password_verify($password, $admin->password_hash)) {
            $err = 'Invalid email or password.';
        } else {
            session_regenerate_id(true);
            $_SESSION['px_admin_id']   = (int)$admin->id;
            $_SESSION['px_admin_name'] = $admin->name;
            $_SESSION['px_admin_role'] = $admin->role;
            pxAffect("UPDATE px_admins SET last_login=NOW() WHERE id=?", [(int)$admin->id]);
            AuditLogger::log('admin_login', ['email'=>$email], (int)$admin->id);
            header('Location: '.PX_ADMIN_URL.'/index.php'); exit;
        }
    }
}
?><!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Admin Login — <?=PX_BRAND?></title>
<?php include dirname(__DIR__).'/_style.php'; ?>
<style>
body{background:var(--bg);display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px}
.auth-card{background:var(--card);border:1px solid var(--bor);border-radius:22px;padding:36px 32px;width:100%;max-width:400px}
.auth-card h1{font-size:22px;font-weight:700;margin-bottom:6px}
.auth-card .sub{color:var(--fg2);font-size:13px;margin-bottom:24px}
.form-group{margin-bottom:16px}
.form-group label{display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500}
.form-control{display:block;width:100%;background:rgba(255,255,255,.05);border:1px solid var(--bor);border-radius:8px;padding:9px 12px;font-size:14px;color:var(--fg);font-family:inherit;outline:none;transition:border-color .2s;box-sizing:border-box}
.form-control:focus{border-color:var(--acc)}
.btn-primary{background:var(--acc);color:#fff;width:100%;justify-content:center}
.btn-primary:hover{filter:brightness(1.1)}
.alert-danger{background:rgba(248,113,113,.1);border:1px solid rgba(248,113,113,.2);color:#f87171;padding:10px 14px;border-radius:8px;font-size:13px;margin-bottom:16px}
</style>
</head>
<body>
<div class="auth-card">
  <h1><i class="fa fa-crown" style="color:var(--acc);margin-right:8px"></i><?=PX_BRAND?></h1>
  <p class="sub">Rank Management — Admin Login</p>
  <?php if($err):?><div class="alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>
  <form method="POST">
    <?=px_csrf_field()?>
    <div class="form-group">
      <label>Email Address</label>
      <input type="email" name="email" class="form-control" required autofocus>
    </div>
    <div class="form-group">
      <label>Password</label>
      <input type="password" name="password" class="form-control" required>
    </div>
    <button type="submit" class="btn btn-primary">
      <i class="fa fa-right-to-bracket"></i> Sign In
    </button>
  </form>
  <div style="margin-top:16px;font-size:12px;color:var(--fg3);text-align:center">
    CRM admins can log in automatically via the CRM admin session.
  </div>
</div>
</body></html>
