<?php
/**
 * Admin — Login As Client / IB
 * Allows superadmin to impersonate any client or IB for support purposes.
 * All impersonation sessions are fully audit-logged.
 * A persistent "You are impersonating…" banner is shown to the admin.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Only superadmin and admin roles can impersonate
if (!in_array($admin->role, ['superadmin','admin'])) {
    die('<div style="padding:40px;text-align:center;color:#ef4444">Access denied. Admin role required.</div>');
}

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act      = $_POST['action']??'';
    $userId   = (int)($_POST['user_id']??0);
    $userType = $_POST['user_type']??''; // client | ib

    if ($act==='impersonate' && $userId && in_array($userType,['client','ib'])) {

        if ($userType==='client') {
            $user = dbRow("SELECT id,email,first_name,last_name,status FROM crm_clients WHERE id=?",[$userId]);
            if (!$user) { header('Location: ?err=notfound'); exit; }

            // Store admin's original session before switching
            $_SESSION['crm_impersonating_admin_id']    = $admin->id;
            $_SESSION['crm_impersonating_admin_name']  = $admin->name;
            $_SESSION['crm_impersonating_return']      = 'client';

            // Set the client session
            $_SESSION['crm_client_id'] = $user->id;

            audit($admin->id,$admin->name,'impersonate_client','client',$userId,
                "Admin impersonated client: {$user->first_name} {$user->last_name} ({$user->email})");

            session_write_close();          // flush session to disk before cross-domain redirect
            header('Location: '.USER_URL.'/index'); exit;

        } elseif ($userType==='ib') {
            $user = dbRow("SELECT id,email,name,status FROM crm_ibs WHERE id=?",[$userId]);
            if (!$user) { header('Location: ?err=notfound'); exit; }

            $_SESSION['crm_impersonating_admin_id']    = $admin->id;
            $_SESSION['crm_impersonating_admin_name']  = $admin->name;
            $_SESSION['crm_impersonating_return']      = 'ib';

            $_SESSION['crm_ib_id'] = $user->id;

            audit($admin->id,$admin->name,'impersonate_ib','ib',$userId,
                "Admin impersonated IB: {$user->name} ({$user->email})");

            session_write_close();          // flush session to disk before cross-domain redirect
            header('Location: '.IB_URL.'/index'); exit;
        }
    }
}

// ── Filters ───────────────────────────────────────────────────────────────────
$tab    = $_GET['tab']??'clients';
$search = trim($_GET['q']??'');

if ($tab==='clients') {
    $where  = 'WHERE 1=1'; $params=[];
    if ($search) { $where.=' AND (first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR CAST(mt5_login AS CHAR) LIKE ?)'; $s="%$search%"; $params=[$s,$s,$s,$s]; }
    $users = dbRows("SELECT id,first_name,last_name,email,country,mt5_login,status,kyc_status,created_at FROM crm_clients $where ORDER BY id DESC LIMIT 50",$params);
} else {
    $where  = 'WHERE 1=1'; $params=[];
    if ($search) { $where.=' AND (name LIKE ? OR email LIKE ? OR referral_code LIKE ?)'; $s="%$search%"; $params=[$s,$s,$s]; }
    $users = dbRows("SELECT id,name,email,country,referral_code,status,created_at FROM crm_ibs $where ORDER BY id DESC LIMIT 50",$params);
}

$pageTitle='Login As User'; $pageSection='login_as';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-secret"></i>Login As User</h1>
    <div class="breadcrumb">Impersonate a client or IB to provide support</div>
  </div>
</div>

<div class="alert alert-warning" style="display:flex;align-items:flex-start;gap:10px">
  <i class="fa-solid fa-triangle-exclamation" style="font-size:18px;flex-shrink:0;margin-top:2px"></i>
  <div>
    <strong>Important:</strong> All impersonations are permanently recorded in the audit log with your admin name.
    A "<em>Return to Admin</em>" banner will be visible while you are impersonating. You will not be able to perform
    any destructive action that your admin account cannot do. Never use this to make financial changes without client consent.
  </div>
</div>

<!-- Tabs -->
<div style="display:flex;gap:8px;margin-bottom:14px">
  <a href="?tab=clients<?= $search?"&q=".urlencode($search):'' ?>" class="btn <?= $tab==='clients'?'btn-primary':'btn-outline' ?>"><i class="fa-solid fa-users"></i> Clients</a>
  <a href="?tab=ibs<?= $search?"&q=".urlencode($search):'' ?>" class="btn <?= $tab==='ibs'?'btn-primary':'btn-outline' ?>"><i class="fa-solid fa-handshake"></i> IB Partners</a>
</div>

<!-- Search -->
<form method="get" style="display:flex;gap:8px;margin-bottom:14px">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <input type="text" name="q" class="form-control" placeholder="Search name, email<?= $tab==='clients'?', MT5 login':', referral code' ?>…" value="<?= e($search) ?>" style="max-width:400px">
  <button class="btn btn-primary">Search</button>
</form>

<!-- User List -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i><?= count($users) ?> <?= $tab==='clients'?'clients':'IB partners' ?> shown</h2></div>
  <?php if(!$users): ?>
    <div class="empty"><p>No <?= $tab==='clients'?'clients':'IBs' ?> found.</p></div>
  <?php else: ?>
  <table class="data-table">
    <?php if($tab==='clients'): ?>
    <thead><tr><th>ID</th><th>Name</th><th>Email</th><th>Country</th><th>MT5</th><th>Status</th><th>KYC</th><th>Joined</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach($users as $u): ?>
    <tr>
      <td style="color:var(--muted)">#<?= $u->id ?></td>
      <td><strong><?= e($u->first_name.' '.$u->last_name) ?></strong></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($u->email) ?></td>
      <td style="font-size:12px"><?= e($u->country??'—') ?></td>
      <td><?= $u->mt5_login ? '<code>'.$u->mt5_login.'</code>' : '<span style="color:var(--muted)">—</span>' ?></td>
      <td><?= badge($u->status) ?></td>
      <td><?= badge($u->kyc_status??'none') ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= ago($u->created_at) ?></td>
      <td>
        <form method="post" onsubmit="return confirm('You will be impersonating <?= e(addslashes($u->first_name.' '.$u->last_name)) ?>. Continue?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="impersonate">
          <input type="hidden" name="user_id" value="<?= $u->id ?>">
          <input type="hidden" name="user_type" value="client">
          <button class="btn btn-xs btn-primary"><i class="fa-solid fa-right-to-bracket"></i> Login As</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    <?php else: ?>
    <thead><tr><th>ID</th><th>Name</th><th>Email</th><th>Country</th><th>Ref Code</th><th>Status</th><th>Joined</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach($users as $u): ?>
    <tr>
      <td style="color:var(--muted)">#<?= $u->id ?></td>
      <td><strong><?= e($u->name) ?></strong></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($u->email) ?></td>
      <td style="font-size:12px"><?= e($u->country??'—') ?></td>
      <td><code><?= e($u->referral_code) ?></code></td>
      <td><?= badge($u->status) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= ago($u->created_at) ?></td>
      <td>
        <form method="post" onsubmit="return confirm('You will be impersonating IB <?= e(addslashes($u->name)) ?>. Continue?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="impersonate">
          <input type="hidden" name="user_id" value="<?= $u->id ?>">
          <input type="hidden" name="user_type" value="ib">
          <button class="btn btn-xs btn-primary"><i class="fa-solid fa-right-to-bracket"></i> Login As</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    <?php endif; ?>
  </table>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
