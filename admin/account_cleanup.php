<?php
/**
 * Admin — Account Cleanup
 * Find inactive MT5 accounts within a group and archive them (disables trading,
 * marks read-only, and records locally), or restore previously archived accounts.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';
$tab = $_GET['tab'] ?? 'inactive';
if (!in_array($tab, ['inactive','archived'], true)) $tab = 'inactive';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    $login = (int)($_POST['login'] ?? 0);

    if ($act === 'archive' && $login) {
        $tab = 'inactive';
        $reason = trim($_POST['reason'] ?? '');
        $res = apiPost("/api/cleanup/archive/{$login}", ['reason' => $reason ?: null, 'archivedBy' => $admin->name]);
        if ($res['archived'] ?? false) {
            audit($admin->id, $admin->name, 'archive_account', 'mt5_account', $login, "Reason: ".($reason ?: '—'));
            $msg = "Account #$login archived."; $msgType = 'success';
        } else {
            $msg = 'Failed to archive: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }

    } elseif ($act === 'restore' && $login) {
        $tab = 'archived';
        $res = apiPost("/api/cleanup/restore/{$login}", []);
        if ($res['restored'] ?? false) {
            audit($admin->id, $admin->name, 'restore_account', 'mt5_account', $login, '');
            $msg = "Account #$login restored."; $msgType = 'success';
        } else {
            $msg = 'Failed to restore: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }
    }
}

$mt5Groups = fetchMT5Groups();
$group = trim($_GET['group'] ?? ($_POST['group'] ?? ''));
$days  = max(1, (int)($_GET['days'] ?? $_POST['days'] ?? 90));

$inactive = [];
if ($tab === 'inactive' && $group !== '') {
    $res = apiGet("/api/cleanup/inactive/".rawurlencode($group)."?days={$days}");
    if (isset($res['error'])) {
        $msg = $msg ?: 'Could not load inactive accounts: '.$res['error'];
        $msgType = $msgType ?: 'danger';
    } else {
        $inactive = $res['accounts'] ?? [];
    }
}

$archived = [];
if ($tab === 'archived') {
    $res = apiGet('/api/cleanup/get-archive');
    if (!isset($res['error'])) $archived = $res['accounts'] ?? [];
}

$pageTitle = 'Account Cleanup'; $pageSection = 'account_cleanup';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-broom"></i> Account Cleanup</h1>
    <div class="breadcrumb">Find inactive accounts and archive/restore them</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="tabs" style="margin-bottom:16px">
  <a href="?tab=inactive" class="tab <?= $tab==='inactive'?'active':'' ?>"><i class="fa-solid fa-user-clock"></i> Inactive Accounts</a>
  <a href="?tab=archived" class="tab <?= $tab==='archived'?'active':'' ?>"><i class="fa-solid fa-box-archive"></i> Archived Accounts</a>
</div>

<?php if ($tab === 'inactive'): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-magnifying-glass"></i>Find Inactive Accounts</h2></div>
  <form method="GET" style="padding:16px;display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
    <input type="hidden" name="tab" value="inactive">
    <div class="form-group" style="margin-bottom:0;min-width:240px">
      <label class="form-label">MT5 Group</label>
      <?php if($mt5Groups): ?>
      <select name="group" class="form-control" required>
        <option value="">— Select Group —</option>
        <?php foreach($mt5Groups as $g): $gn = is_array($g)?($g['name']??$g['group']??''):(string)$g; ?>
        <option value="<?= e($gn) ?>" <?= $group===$gn?'selected':'' ?>><?= e($gn) ?></option>
        <?php endforeach; ?>
      </select>
      <?php else: ?>
      <input type="text" name="group" class="form-control" required value="<?= e($group) ?>" placeholder="real\standard">
      <?php endif; ?>
    </div>
    <div class="form-group" style="margin-bottom:0;width:140px">
      <label class="form-label">Inactive Days</label>
      <input type="number" name="days" class="form-control" value="<?= $days ?>" min="1">
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-search"></i> Search</button>
  </form>
</div>

<?php if ($group !== ''): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-user-clock"></i>Inactive Accounts — <?= e($group) ?> (&gt;<?= $days ?> days)</h2></div>
  <?php if (!$inactive): ?>
  <div class="empty"><i class="fa-solid fa-circle-check"></i><p>No inactive accounts found in this group.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:13px">
  <thead><tr><th>Login</th><th>Name</th><th>Group</th><th>Balance</th><th>Last Activity</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($inactive as $a):
    $aLogin = $a['login'] ?? $a['Login'] ?? 0;
    $aName  = $a['name'] ?? $a['Name'] ?? '—';
    $aGroup = $a['group'] ?? $a['Group'] ?? $group;
    $aBal   = $a['balance'] ?? $a['Balance'] ?? 0;
    $aLast  = $a['lastActivity'] ?? $a['lastAccess'] ?? $a['LastAccess'] ?? null;
  ?>
  <tr>
    <td style="font-weight:700"><?= (int)$aLogin ?></td>
    <td><?= e($aName) ?></td>
    <td style="font-family:monospace;font-size:11.5px"><?= e($aGroup) ?></td>
    <td><?= money($aBal) ?></td>
    <td><?= $aLast ? e(is_numeric($aLast) ? date('Y-m-d H:i', (int)$aLast) : $aLast) : '—' ?></td>
    <td>
      <form method="post" onsubmit="return confirm('Archive account #<?= (int)$aLogin ?>? This disables trading and login.')" style="display:flex;gap:6px;align-items:center">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="archive">
        <input type="hidden" name="login" value="<?= (int)$aLogin ?>">
        <input type="text" name="reason" class="form-control" placeholder="Reason (optional)" style="width:160px;font-size:12px">
        <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-box-archive"></i> Archive</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php else: ?>

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-box-archive"></i>Archived Accounts</h2></div>
  <?php if (!$archived): ?>
  <div class="empty"><i class="fa-solid fa-box-open"></i><p>No archived accounts.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:13px">
  <thead><tr><th>Login</th><th>Group</th><th>Reason</th><th>Archived By</th><th>Archived At</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($archived as $a): ?>
  <tr>
    <td style="font-weight:700"><?= (int)($a['login'] ?? $a['Login'] ?? 0) ?></td>
    <td style="font-family:monospace;font-size:11.5px"><?= e($a['group'] ?? $a['Group'] ?? '—') ?></td>
    <td><?= e($a['reason'] ?? $a['Reason'] ?? '—') ?></td>
    <td><?= e($a['archivedBy'] ?? $a['ArchivedBy'] ?? '—') ?></td>
    <td><?= e($a['archivedAt'] ?? $a['ArchivedAt'] ?? '—') ?></td>
    <td>
      <form method="post" onsubmit="return confirm('Restore account #<?= (int)($a['login'] ?? $a['Login'] ?? 0) ?>?')">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="restore">
        <input type="hidden" name="login" value="<?= (int)($a['login'] ?? $a['Login'] ?? 0) ?>">
        <button type="submit" class="btn btn-xs btn-success"><i class="fa-solid fa-rotate-left"></i> Restore</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</div>

<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
