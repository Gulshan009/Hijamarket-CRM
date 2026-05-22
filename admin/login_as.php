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

// In demo mode only demo-flagged users may be impersonated
$_demoMode = isDemoMode();

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act      = $_POST['action']??'';
    $userId   = (int)($_POST['user_id']??0);
    $userType = $_POST['user_type']??''; // client | ib

    if ($act==='impersonate' && $userId && in_array($userType,['client','ib'])) {

        if ($userType==='client') {
            $demoClause = $_demoMode ? ' AND is_demo=1' : '';
            $user = dbRow("SELECT id,email,first_name,last_name,status FROM crm_clients WHERE id=?$demoClause",[$userId]);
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
            $demoClause = $_demoMode ? ' AND is_demo=1' : '';
            $user = dbRow("SELECT id,email,name,status FROM crm_ibs WHERE id=?$demoClause",[$userId]);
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
    if ($_demoMode) { $where.=' AND is_demo=1'; }
    if ($search) { $where.=' AND (first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR CAST(mt5_login AS CHAR) LIKE ?)'; $s="%$search%"; $params=[$s,$s,$s,$s]; }
    $users = dbRows("SELECT id,first_name,last_name,email,country,mt5_login,status,kyc_status,created_at FROM crm_clients $where ORDER BY id DESC LIMIT 50",$params);
} else {
    $where  = 'WHERE 1=1'; $params=[];
    if ($_demoMode) { $where.=' AND is_demo=1'; }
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
<form method="get" style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap">
  <input type="hidden" name="tab" value="<?= e($tab) ?>">
  <input type="text" name="q" class="form-control" placeholder="Search name, email<?= $tab==='clients'?', MT5 login':', referral code' ?>…" value="<?= e($search) ?>" style="flex:1;min-width:180px;max-width:400px">
  <button class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
  <?php if($search): ?><a href="?tab=<?= e($tab) ?>" class="btn btn-outline">✕ Clear</a><?php endif; ?>
</form>

<!-- User List -->
<div class="card" style="padding:0;overflow:hidden">
  <div class="card-header" style="padding:16px 20px"><h2><i class="fa-solid fa-list"></i><?= count($users) ?> <?= $tab==='clients'?'clients':'IB partners' ?> shown</h2></div>

  <?php if(!$users): ?>
    <div class="empty" style="padding:32px"><i class="fa-solid fa-users-slash"></i><p>No <?= $tab==='clients'?'clients':'IBs' ?> found<?= $search?' matching "'.e($search).'"':'' ?>.</p></div>
  <?php else: ?>

  <?php
  // ── Impersonate form helper (avoids repeating CSRF field) ──────────────
  $impForm = function(int $id, string $type, string $label) {
      $confirmMsg = $type === 'client'
          ? "You will be impersonating {$label}. Continue?"
          : "You will be impersonating IB {$label}. Continue?";
      echo '<form method="post" onsubmit="return confirm(\''.addslashes($confirmMsg).'\')" style="display:inline">'.csrf_field()
          .'<input type="hidden" name="action" value="impersonate">'
          .'<input type="hidden" name="user_id" value="'.$id.'">'
          .'<input type="hidden" name="user_type" value="'.$type.'">'
          .'<button class="btn btn-sm btn-primary" style="white-space:nowrap"><i class="fa-solid fa-right-to-bracket"></i> Login As</button>'
          .'</form>';
  };
  ?>

  <?php if($tab==='clients'): ?>

  <!-- ── MOBILE CARD LIST (hidden on desktop) ─────────────────────────── -->
  <div class="la-cards">
    <?php foreach($users as $u): ?>
    <div class="la-card">
      <div class="la-card-row">
        <div class="la-card-main">
          <div class="la-card-name"><?= e($u->first_name.' '.$u->last_name) ?> <span class="la-card-id">#<?= $u->id ?></span></div>
          <div class="la-card-email"><?= e($u->email) ?></div>
        </div>
        <div class="la-card-badges">
          <?= badge($u->status) ?>
          <?= badge($u->kyc_status??'none') ?>
        </div>
      </div>
      <div class="la-card-meta">
        <?php if($u->mt5_login): ?><span><i class="fa-solid fa-chart-line"></i> MT5: <code><?= $u->mt5_login ?></code></span><?php endif; ?>
        <?php if($u->country): ?><span><i class="fa-solid fa-globe"></i> <?= e($u->country) ?></span><?php endif; ?>
        <span><i class="fa-regular fa-clock"></i> <?= ago($u->created_at) ?></span>
      </div>
      <div class="la-card-action">
        <?php $impForm($u->id, 'client', e($u->first_name.' '.$u->last_name)); ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── DESKTOP TABLE (hidden on mobile) ─────────────────────────────── -->
  <div class="table-wrap la-table-wrap">
  <table class="data-table">
    <thead><tr>
      <th>ID</th><th>Name</th><th>Email</th><th>Country</th>
      <th>MT5</th><th>Status</th><th>KYC</th><th>Joined</th><th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach($users as $u): ?>
    <tr>
      <td style="color:var(--muted);font-size:12px">#<?= $u->id ?></td>
      <td><strong><?= e($u->first_name.' '.$u->last_name) ?></strong></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($u->email) ?></td>
      <td style="font-size:12px"><?= e($u->country??'—') ?></td>
      <td><?= $u->mt5_login ? '<code>'.$u->mt5_login.'</code>' : '<span style="color:var(--muted)">—</span>' ?></td>
      <td><?= badge($u->status) ?></td>
      <td><?= badge($u->kyc_status??'none') ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= ago($u->created_at) ?></td>
      <td><?php $impForm($u->id, 'client', e($u->first_name.' '.$u->last_name)); ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <?php else: ?>

  <!-- ── MOBILE CARD LIST — IBs ──────────────────────────────────────── -->
  <div class="la-cards">
    <?php foreach($users as $u): ?>
    <div class="la-card">
      <div class="la-card-row">
        <div class="la-card-main">
          <div class="la-card-name"><?= e($u->name) ?> <span class="la-card-id">#<?= $u->id ?></span></div>
          <div class="la-card-email"><?= e($u->email) ?></div>
        </div>
        <div class="la-card-badges">
          <?= badge($u->status) ?>
        </div>
      </div>
      <div class="la-card-meta">
        <?php if($u->referral_code): ?><span><i class="fa-solid fa-code-branch"></i> <code><?= e($u->referral_code) ?></code></span><?php endif; ?>
        <?php if($u->country): ?><span><i class="fa-solid fa-globe"></i> <?= e($u->country) ?></span><?php endif; ?>
        <span><i class="fa-regular fa-clock"></i> <?= ago($u->created_at) ?></span>
      </div>
      <div class="la-card-action">
        <?php $impForm($u->id, 'ib', e($u->name)); ?>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- ── DESKTOP TABLE — IBs ──────────────────────────────────────────── -->
  <div class="table-wrap la-table-wrap">
  <table class="data-table">
    <thead><tr>
      <th>ID</th><th>Name</th><th>Email</th><th>Country</th>
      <th>Ref Code</th><th>Status</th><th>Joined</th><th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach($users as $u): ?>
    <tr>
      <td style="color:var(--muted);font-size:12px">#<?= $u->id ?></td>
      <td><strong><?= e($u->name) ?></strong></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($u->email) ?></td>
      <td style="font-size:12px"><?= e($u->country??'—') ?></td>
      <td><code><?= e($u->referral_code) ?></code></td>
      <td><?= badge($u->status) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= ago($u->created_at) ?></td>
      <td><?php $impForm($u->id, 'ib', e($u->name)); ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <?php endif; ?>
  <?php endif; ?>
</div>

<style>
/* ── Login-As page: mobile card / desktop table toggle ───────────────── */
.la-cards     { display:none }
.la-table-wrap{ display:block }

@media(max-width:768px){
  .la-table-wrap{ display:none }
  .la-cards     { display:flex;flex-direction:column;gap:0 }

  .la-card{
    padding:14px 16px;
    border-bottom:1px solid var(--bor2);
    transition:background var(--tr);
  }
  .la-card:last-child{ border-bottom:none }
  .la-card:active{ background:var(--glass-hover) }

  .la-card-row{
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:10px;
    margin-bottom:8px;
  }
  .la-card-main{ flex:1;min-width:0 }
  .la-card-name{
    font-weight:700;
    font-size:14px;
    color:var(--fg);
    display:flex;
    align-items:center;
    gap:6px;
    flex-wrap:wrap;
  }
  .la-card-id{
    font-size:11px;
    color:var(--muted);
    font-weight:400;
  }
  .la-card-email{
    font-size:12px;
    color:var(--fg2);
    margin-top:2px;
    word-break:break-all;
  }
  .la-card-badges{
    display:flex;
    flex-direction:column;
    gap:4px;
    align-items:flex-end;
    flex-shrink:0;
  }
  .la-card-meta{
    display:flex;
    flex-wrap:wrap;
    gap:10px;
    font-size:12px;
    color:var(--fg2);
    margin-bottom:10px;
  }
  .la-card-meta span{
    display:flex;
    align-items:center;
    gap:5px;
  }
  .la-card-meta i{ color:var(--muted);font-size:11px }
  .la-card-meta code{ font-size:11px }
  .la-card-action{ display:flex;justify-content:flex-end }
  .la-card-action .btn{ width:100%;justify-content:center }
}
</style>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
