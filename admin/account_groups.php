<?php
/**
 * Admin — MT5 Account Groups / Account Types
 * Manage the account types offered to clients (Standard, VIP, Islamic, Demo…).
 * Stored in crm_account_groups; synced to MT5 groups via Manager API where possible.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Ensure table exists
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_account_groups (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name            VARCHAR(80) NOT NULL,
        label           VARCHAR(80) NOT NULL DEFAULT '',
        mt5_group       VARCHAR(120) NOT NULL DEFAULT '',
        account_type    ENUM('live','demo','contest') NOT NULL DEFAULT 'live',
        leverage_max    INT UNSIGNED NOT NULL DEFAULT 500,
        min_deposit     DECIMAL(12,2) NOT NULL DEFAULT 100.00,
        currency        VARCHAR(10) NOT NULL DEFAULT 'USD',
        description     TEXT,
        is_default      TINYINT(1) NOT NULL DEFAULT 0,
        is_active       TINYINT(1) NOT NULL DEFAULT 1,
        sort_order      SMALLINT NOT NULL DEFAULT 0,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_name(name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if (in_array($act, ['save','save_new'])) {
        $gid  = (int)($_POST['gid'] ?? 0);
        $data = [
            'name'         => trim($_POST['name'] ?? ''),
            'label'        => trim($_POST['label'] ?? ''),
            'mt5_group'    => trim($_POST['mt5_group'] ?? ''),
            'account_type' => in_array($_POST['account_type']??'',['live','demo','contest']) ? $_POST['account_type'] : 'live',
            'leverage_max' => max(1, (int)($_POST['leverage_max'] ?? 500)),
            'min_deposit'  => max(0, (float)($_POST['min_deposit'] ?? 100)),
            'currency'     => preg_replace('/[^A-Z]/', '', strtoupper(trim($_POST['currency'] ?? 'USD'))),
            'description'  => trim($_POST['description'] ?? ''),
            'is_default'   => isset($_POST['is_default']) ? 1 : 0,
            'is_active'    => isset($_POST['is_active'])  ? 1 : 0,
            'sort_order'   => (int)($_POST['sort_order'] ?? 0),
        ];
        if (!$data['name']) { $msg = 'Group name is required.'; $msgType = 'danger'; goto skip_save; }

        if ($data['is_default']) {
            dbAffect("UPDATE crm_account_groups SET is_default=0");
        }

        if ($gid) {
            $cols = implode('=?,', array_keys($data)).'=?';
            dbAffect("UPDATE crm_account_groups SET $cols WHERE id=?", array_merge(array_values($data), [$gid]));
            audit($admin->id, $admin->name, 'edit_account_group', 'account_group', $gid, "Updated: {$data['name']}");
            $msg = 'Group updated.'; $msgType = 'success';
        } else {
            $cols = implode(',', array_keys($data));
            $ph   = implode(',', array_fill(0, count($data), '?'));
            dbExec("INSERT INTO crm_account_groups ($cols) VALUES ($ph)", array_values($data));
            audit($admin->id, $admin->name, 'create_account_group', 'account_group', 0, "Created: {$data['name']}");
            $msg = 'Account group created.'; $msgType = 'success';
        }
        skip_save:;

    } elseif ($act === 'delete') {
        $gid = (int)($_POST['gid'] ?? 0);
        if ($gid) {
            dbAffect("DELETE FROM crm_account_groups WHERE id=?", [$gid]);
            $msg = 'Group deleted.'; $msgType = 'success';
        }

    } elseif ($act === 'toggle') {
        $gid = (int)($_POST['gid'] ?? 0);
        if ($gid) {
            dbAffect("UPDATE crm_account_groups SET is_active=1-is_active WHERE id=?", [$gid]);
        }
        header("Location: account_groups.php"); exit;
    }
}

$groups = dbRows("SELECT * FROM crm_account_groups ORDER BY sort_order, name");

// Fetch MT5 group list from API (non-fatal)
$mt5Groups = [];
try {
    $res = apiGet('/api/groups');
    $mt5Groups = $res['groups'] ?? $res['data'] ?? [];
} catch(\Throwable $e){}

// Editing state
$editing = null;
if (isset($_GET['edit'])) {
    $editing = dbRow("SELECT * FROM crm_account_groups WHERE id=?", [(int)$_GET['edit']]);
}

$pageTitle = 'Account Groups'; $pageSection = 'account_groups';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-layer-group"></i>Account Groups</h1>
    <div style="font-size:13px;color:var(--fg2)">Define account types offered to clients — Standard, VIP, Islamic, Demo…</div>
  </div>
  <button onclick="document.getElementById('add-form').style.display=document.getElementById('add-form').style.display?'':'none'" class="btn btn-primary">
    <i class="fa-solid fa-plus"></i> Add Group
  </button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<!-- Add/Edit Form -->
<div id="add-form" style="<?= $editing ? '' : 'display:none' ?>">
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><?= $editing ? '<i class="fa-solid fa-pen"></i> Edit: '.e($editing->name) : '<i class="fa-solid fa-plus"></i> New Account Group' ?></h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="gid" value="<?= $editing ? (int)$editing->id : 0 ?>">

    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px">
      <div class="form-group">
        <label class="form-label">Internal Name * <small style="color:var(--fg2)">(unique slug)</small></label>
        <input type="text" name="name" class="form-control" required maxlength="80"
               value="<?= e($editing->name ?? '') ?>" placeholder="standard_usd">
      </div>
      <div class="form-group">
        <label class="form-label">Display Label</label>
        <input type="text" name="label" class="form-control" maxlength="80"
               value="<?= e($editing->label ?? '') ?>" placeholder="Standard Account">
      </div>
      <div class="form-group">
        <label class="form-label">MT5 Group Path
          <?php if($mt5Groups): ?><small style="color:var(--acc)">— from API</small><?php endif; ?>
        </label>
        <?php if($mt5Groups): ?>
        <select name="mt5_group" class="form-control">
          <option value="">— None —</option>
          <?php foreach($mt5Groups as $g): $gn = is_array($g)?($g['name']??$g['group']??''):(string)$g; ?>
          <option value="<?= e($gn) ?>" <?= ($editing->mt5_group??'')===$gn?'selected':'' ?>><?= e($gn) ?></option>
          <?php endforeach; ?>
        </select>
        <?php else: ?>
        <input type="text" name="mt5_group" class="form-control" maxlength="120"
               value="<?= e($editing->mt5_group ?? '') ?>" placeholder="real\standard">
        <?php endif; ?>
      </div>
      <div class="form-group">
        <label class="form-label">Account Type</label>
        <select name="account_type" class="form-control">
          <option value="live"    <?= ($editing->account_type??'')==='live'    ?'selected':'' ?>>Live</option>
          <option value="demo"    <?= ($editing->account_type??'')==='demo'    ?'selected':'' ?>>Demo</option>
          <option value="contest" <?= ($editing->account_type??'')==='contest' ?'selected':'' ?>>Contest</option>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Max Leverage</label>
        <select name="leverage_max" class="form-control">
          <?php foreach([50,100,200,300,400,500,1000] as $l): ?>
          <option value="<?= $l ?>" <?= ($editing->leverage_max??500)===$l?'selected':'' ?>>1:<?= $l ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Min Deposit (USD)</label>
        <input type="number" name="min_deposit" class="form-control" min="0" step="10"
               value="<?= $editing->min_deposit ?? 100 ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Base Currency</label>
        <input type="text" name="currency" class="form-control" maxlength="10" style="text-transform:uppercase"
               value="<?= e($editing->currency ?? 'USD') ?>" placeholder="USD">
      </div>
      <div class="form-group">
        <label class="form-label">Sort Order</label>
        <input type="number" name="sort_order" class="form-control" value="<?= $editing->sort_order ?? 0 ?>">
      </div>
      <div class="form-group" style="display:flex;flex-direction:column;justify-content:flex-end;gap:8px">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px">
          <input type="checkbox" name="is_default" <?= ($editing->is_default??0)?'checked':'' ?>> Set as default group
        </label>
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px">
          <input type="checkbox" name="is_active" <?= ($editing->is_active??1)?'checked':'' ?>> Active
        </label>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Description</label>
      <textarea name="description" class="form-control" rows="2" maxlength="500"
                placeholder="e.g. Standard account with tight spreads, suitable for all traders."><?= e($editing->description ?? '') ?></textarea>
    </div>

    <div style="display:flex;gap:10px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> <?= $editing ? 'Save Changes' : 'Create Group' ?></button>
      <a href="account_groups.php" class="btn btn-outline">Cancel</a>
    </div>
  </form>
</div>
</div>

<!-- Groups Table -->
<div class="card">
<?php if(!$groups): ?>
<div class="empty"><i class="fa-solid fa-layer-group"></i><p>No account groups defined yet. Add one to get started.</p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table" style="font-size:13px">
<thead><tr>
  <th style="width:30px">#</th>
  <th>Name / Label</th>
  <th>MT5 Group</th>
  <th>Type</th>
  <th>Max Leverage</th>
  <th>Min Deposit</th>
  <th>Currency</th>
  <th>Default</th>
  <th>Status</th>
  <th>Actions</th>
</tr></thead>
<tbody>
<?php foreach($groups as $g): ?>
<tr style="<?= !$g->is_active?'opacity:.6':'' ?>">
  <td style="color:var(--fg2);font-size:11px"><?= $g->sort_order ?></td>
  <td>
    <div style="font-weight:700"><?= e($g->label ?: $g->name) ?></div>
    <div style="font-size:11px;color:var(--fg2);font-family:monospace"><?= e($g->name) ?></div>
    <?php if($g->description): ?><div style="font-size:11px;color:var(--fg2);max-width:200px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($g->description) ?></div><?php endif; ?>
  </td>
  <td style="font-family:monospace;font-size:11.5px"><?= e($g->mt5_group ?: '—') ?></td>
  <td><?= badge($g->account_type) ?></td>
  <td style="font-weight:600">1:<?= $g->leverage_max ?></td>
  <td style="font-weight:600"><?= money($g->min_deposit) ?></td>
  <td style="font-size:12px"><?= e($g->currency) ?></td>
  <td><?php if($g->is_default): ?><i class="fa-solid fa-star" style="color:#f59e0b"></i><?php else: ?><span style="color:var(--fg2)">—</span><?php endif; ?></td>
  <td>
    <form method="post" style="display:inline">
      <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="gid" value="<?= $g->id ?>">
      <button type="submit" class="btn btn-xs <?= $g->is_active?'btn-success':'btn-outline' ?>" style="font-size:11px;padding:2px 8px">
        <?= $g->is_active ? 'Active' : 'Inactive' ?>
      </button>
    </form>
  </td>
  <td>
    <div style="display:flex;gap:6px">
      <a href="?edit=<?= $g->id ?>" class="btn btn-xs btn-outline" onclick="document.getElementById('add-form').style.display=''">
        <i class="fa-solid fa-pen"></i>
      </a>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete group \'<?= e(addslashes($g->name)) ?>\'?')">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="gid" value="<?= $g->id ?>">
        <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444">
          <i class="fa-solid fa-trash"></i>
        </button>
      </form>
    </div>
  </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div>

<?php if($mt5Groups): ?>
<!-- MT5 Groups Reference -->
<div class="card" style="margin-top:16px">
  <div class="card-header"><h2><i class="fa-solid fa-satellite-dish"></i>MT5 Groups (from API)</h2></div>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>MT5 Group Name</th><th>Mapped To</th></tr></thead>
  <tbody>
  <?php foreach($mt5Groups as $g):
    $gn = is_array($g)?($g['name']??$g['group']??''):(string)$g;
    $mapped = null;
    foreach($groups as $cg) { if($cg->mt5_group === $gn) { $mapped=$cg; break; } }
  ?>
  <tr>
    <td style="font-family:monospace"><?= e($gn) ?></td>
    <td><?= $mapped ? '<span style="color:#10b981"><i class="fa-solid fa-check-circle"></i> '.e($mapped->label ?: $mapped->name).'</span>' : '<span style="color:var(--fg2)">—</span>' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
