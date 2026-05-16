<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();

$msg = $err = '';

// ── Actions ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && px_csrf_check()) {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_master') {
        $mt5Login    = trim($_POST['mt5_login'] ?? '');
        $displayName = trim($_POST['display_name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $mode        = in_array($_POST['mode'] ?? '', ['compounding','regular']) ? $_POST['mode'] : 'regular';
        $sortOrder   = (int)($_POST['sort_order'] ?? 0);

        if (!$mt5Login || !$displayName) {
            $err = 'MT5 login and display name are required.';
        } else {
            $dup = pxRow("SELECT id FROM px_masters WHERE mt5_login=? AND mode=?", [(int)$mt5Login, $mode]);
            if ($dup) {
                $err = "A master with login $mt5Login already exists for mode $mode.";
            } else {
                pxExec("INSERT INTO px_masters (mt5_login,display_name,description,mode,sort_order) VALUES (?,?,?,?,?)",
                    [(int)$mt5Login, $displayName, $description, $mode, $sortOrder]);
                $msg = "Master '$displayName' (login $mt5Login, $mode) added successfully.";
                pxAudit('master_add', ['mt5_login'=>$mt5Login,'mode'=>$mode,'name'=>$displayName]);
            }
        }
    }

    if ($action === 'toggle_master') {
        $id = (int)($_POST['master_id'] ?? 0);
        $master = pxRow("SELECT * FROM px_masters WHERE id=?", [$id]);
        if ($master) {
            $newStatus = $master->is_active ? 0 : 1;
            pxAffect("UPDATE px_masters SET is_active=? WHERE id=?", [$newStatus, $id]);
            $msg = "Master '".e($master->display_name)."' ".($newStatus?'activated':'deactivated').".";
            pxAudit('master_toggle', ['id'=>$id,'is_active'=>$newStatus]);
        }
    }

    if ($action === 'edit_master') {
        $id          = (int)($_POST['master_id'] ?? 0);
        $displayName = trim($_POST['display_name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $sortOrder   = (int)($_POST['sort_order'] ?? 0);
        if ($id && $displayName) {
            pxAffect("UPDATE px_masters SET display_name=?, description=?, sort_order=? WHERE id=?",
                [$displayName, $description, $sortOrder, $id]);
            $msg = "Master updated.";
            pxAudit('master_edit', ['id'=>$id,'name'=>$displayName]);
        }
    }

    if ($action === 'delete_master') {
        $id = (int)($_POST['master_id'] ?? 0);
        // Only delete if no accounts linked
        $linked = (int)pxVal("SELECT COUNT(*) FROM px_mt5_accounts WHERE master_id=?", [$id]);
        if ($linked > 0) {
            $err = "Cannot delete master — $linked account(s) are linked to it. Deactivate instead.";
        } else {
            pxAffect("DELETE FROM px_masters WHERE id=?", [$id]);
            $msg = "Master deleted.";
            pxAudit('master_delete', ['id'=>$id]);
        }
    }
}

$masters = pxRows("SELECT m.*, (SELECT COUNT(*) FROM px_mt5_accounts a WHERE a.master_id=m.id) AS follower_count
                    FROM px_masters m ORDER BY m.mode, m.sort_order, m.id");

$pageTitle   = 'Masters Management';
$pageSection = 'masters';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-user-tie" style="color:var(--acc);margin-right:8px"></i>Masters Management</h1>
    <p>Manage copy-trading master accounts for Compounding & Regular modes</p>
  </div>
  <button type="button" class="btn btn-primary" onclick="document.getElementById('addModal').style.display='flex'">
    <i class="fa fa-plus"></i> Add Master
  </button>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Stats -->
<div class="stat-grid" style="margin-bottom:20px">
  <div class="stat-card">
    <div class="label">Total Masters</div>
    <div class="value"><?=count($masters)?></div>
  </div>
  <div class="stat-card">
    <div class="label">Compounding Masters</div>
    <div class="value"><?=count(array_filter($masters, fn($m)=>$m->mode==='compounding'))?></div>
  </div>
  <div class="stat-card">
    <div class="label">Regular Masters</div>
    <div class="value"><?=count(array_filter($masters, fn($m)=>$m->mode==='regular'))?></div>
  </div>
  <div class="stat-card">
    <div class="label">Active Followers</div>
    <div class="value"><?=array_sum(array_column($masters,'follower_count'))?></div>
  </div>
</div>

<!-- Masters table -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>All Masters</h3></div>
  <table>
    <thead>
      <tr><th>ID</th><th>MT5 Login</th><th>Display Name</th><th>Mode</th><th>Followers</th><th>Status</th><th>Sort</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach($masters as $m): ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$m->id?></td>
      <td><strong><?=e($m->mt5_login)?></strong></td>
      <td><?=e($m->display_name)?></td>
      <td>
        <span class="badge <?=$m->mode==='compounding'?'badge-info':'badge-primary'?>">
          <?=ucfirst($m->mode)?>
        </span>
      </td>
      <td><?=$m->follower_count?></td>
      <td><?=$m->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-red">Inactive</span>'?></td>
      <td style="color:var(--fg3)"><?=$m->sort_order?></td>
      <td>
        <div style="display:flex;gap:4px;flex-wrap:wrap">
          <form method="POST" style="display:inline">
            <?=px_csrf_field()?>
            <input type="hidden" name="action" value="toggle_master">
            <input type="hidden" name="master_id" value="<?=$m->id?>">
            <button class="btn btn-sm <?=$m->is_active?'btn-danger':'btn-success'?>"><?=$m->is_active?'Deactivate':'Activate'?></button>
          </form>
          <button class="btn btn-sm btn-secondary" onclick="editMaster(<?=e(json_encode($m))?>)">
            <i class="fa fa-pen"></i>
          </button>
          <?php if($m->follower_count == 0): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this master?')">
            <?=px_csrf_field()?>
            <input type="hidden" name="action" value="delete_master">
            <input type="hidden" name="master_id" value="<?=$m->id?>">
            <button class="btn btn-sm btn-danger"><i class="fa fa-trash"></i></button>
          </form>
          <?php endif; ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$masters):?><tr><td colspan="8" style="text-align:center;color:var(--fg3);padding:24px">No masters configured yet. Add one to get started.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>

<!-- Add Master Modal -->
<div id="addModal" style="display:none;position:fixed;inset:0;z-index:999;background:rgba(0,0,0,.6);backdrop-filter:blur(3px);align-items:center;justify-content:center">
  <div class="card" style="width:100%;max-width:480px;margin:20px">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:16px"><i class="fa fa-plus" style="color:var(--acc)"></i> Add Master Account</h3>
    <form method="POST">
      <?=px_csrf_field()?>
      <input type="hidden" name="action" value="add_master">
      <div class="form-group">
        <label class="form-label">MT5 Login *</label>
        <input type="number" name="mt5_login" class="form-control" required placeholder="e.g. 1000123">
      </div>
      <div class="form-group">
        <label class="form-label">Display Name *</label>
        <input type="text" name="display_name" class="form-control" required placeholder="e.g. Alpha Growth Fund">
      </div>
      <div class="form-group">
        <label class="form-label">Description</label>
        <textarea name="description" class="form-control" rows="2" placeholder="Short description…"></textarea>
      </div>
      <div class="form-group">
        <label class="form-label">Mode *</label>
        <select name="mode" class="form-control">
          <option value="compounding">Compounding</option>
          <option value="regular">Regular</option>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Sort Order</label>
        <input type="number" name="sort_order" class="form-control" value="0">
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" class="btn btn-secondary" onclick="document.getElementById('addModal').style.display='none'">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa fa-plus"></i> Add Master</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Master Modal -->
<div id="editModal" style="display:none;position:fixed;inset:0;z-index:999;background:rgba(0,0,0,.6);backdrop-filter:blur(3px);align-items:center;justify-content:center">
  <div class="card" style="width:100%;max-width:480px;margin:20px">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:16px"><i class="fa fa-pen" style="color:var(--acc)"></i> Edit Master</h3>
    <form method="POST">
      <?=px_csrf_field()?>
      <input type="hidden" name="action" value="edit_master">
      <input type="hidden" name="master_id" id="editId">
      <div class="form-group">
        <label class="form-label">Display Name *</label>
        <input type="text" name="display_name" id="editName" class="form-control" required>
      </div>
      <div class="form-group">
        <label class="form-label">Description</label>
        <textarea name="description" id="editDesc" class="form-control" rows="2"></textarea>
      </div>
      <div class="form-group">
        <label class="form-label">Sort Order</label>
        <input type="number" name="sort_order" id="editSort" class="form-control">
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" class="btn btn-secondary" onclick="document.getElementById('editModal').style.display='none'">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Changes</button>
      </div>
    </form>
  </div>
</div>

<script>
function editMaster(m){
  document.getElementById('editId').value=m.id;
  document.getElementById('editName').value=m.display_name;
  document.getElementById('editDesc').value=m.description||'';
  document.getElementById('editSort').value=m.sort_order;
  document.getElementById('editModal').style.display='flex';
}
// Close modals on backdrop click
document.querySelectorAll('#addModal,#editModal').forEach(function(el){
  el.addEventListener('click',function(e){if(e.target===el)el.style.display='none'});
});
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
