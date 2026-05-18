<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_type') {
        $id        = (int)($_POST['type_id'] ?? 0);
        $name      = trim($_POST['name'] ?? '');
        $caption   = trim($_POST['caption'] ?? '');
        $sort      = max(0, (int)($_POST['sort_order'] ?? 0));
        $enabled   = isset($_POST['is_enabled']) ? 1 : 0;
        $is_def    = isset($_POST['is_default']) ? 1 : 0;

        if (!$name) {
            $msg = 'Name is required.'; $msgType = 'danger';
        } else {
            if ($is_def) {
                // Unset all others first
                dbAffect("UPDATE crm_client_types SET is_default=0");
            }
            if ($id) {
                dbAffect(
                    "UPDATE crm_client_types SET name=?,caption=?,sort_order=?,is_enabled=?,is_default=? WHERE id=?",
                    [$name, $caption, $sort, $enabled, $is_def, $id]
                );
                audit($admin->id, $admin->name, 'edit_client_type', 'client_type', $id, "Edited: $name");
                $msg = "Client type '$name' updated."; $msgType = 'success';
            } else {
                $newId = dbExec(
                    "INSERT INTO crm_client_types (name,caption,sort_order,is_enabled,is_default) VALUES (?,?,?,?,?)",
                    [$name, $caption, $sort, $enabled, $is_def]
                );
                audit($admin->id, $admin->name, 'add_client_type', 'client_type', $newId, "Added: $name");
                $msg = "Client type '$name' added."; $msgType = 'success';
            }
        }

    } elseif ($act === 'delete_type') {
        $id  = (int)($_POST['type_id'] ?? 0);
        $cnt = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE type_id=?", [$id]);
        if ($cnt > 0) {
            $msg = 'Cannot delete: this client type has clients assigned.'; $msgType = 'danger';
        } else {
            $row = dbRow("SELECT name FROM crm_client_types WHERE id=?", [$id]);
            dbAffect("DELETE FROM crm_client_types WHERE id=?", [$id]);
            audit($admin->id, $admin->name, 'delete_client_type', 'client_type', $id, "Deleted: " . ($row->name ?? ''));
            $msg = 'Client type deleted.'; $msgType = 'success';
        }

    } elseif ($act === 'set_default') {
        $id = (int)($_POST['type_id'] ?? 0);
        dbAffect("UPDATE crm_client_types SET is_default=0");
        dbAffect("UPDATE crm_client_types SET is_default=1 WHERE id=?", [$id]);
        audit($admin->id, $admin->name, 'set_default_client_type', 'client_type', $id, "Set default");
        $msg = 'Default client type updated.'; $msgType = 'success';

    } elseif ($act === 'move_up' || $act === 'move_down') {
        $id  = (int)($_POST['type_id'] ?? 0);
        $row = dbRow("SELECT id, sort_order FROM crm_client_types WHERE id=?", [$id]);
        if ($row) {
            if ($act === 'move_up') {
                $swap = dbRow("SELECT id, sort_order FROM crm_client_types WHERE sort_order < ? ORDER BY sort_order DESC LIMIT 1", [$row->sort_order]);
            } else {
                $swap = dbRow("SELECT id, sort_order FROM crm_client_types WHERE sort_order > ? ORDER BY sort_order ASC LIMIT 1", [$row->sort_order]);
            }
            if ($swap) {
                dbAffect("UPDATE crm_client_types SET sort_order=? WHERE id=?", [$swap->sort_order, $row->id]);
                dbAffect("UPDATE crm_client_types SET sort_order=? WHERE id=?", [$row->sort_order, $swap->id]);
                $msg = 'Order updated.'; $msgType = 'success';
            }
        }
    }
}

// Load edit target for modal pre-fill
$editType = null;
if (isset($_GET['edit'])) {
    $editType = dbRow("SELECT * FROM crm_client_types WHERE id=?", [(int)$_GET['edit']]);
}

$clientTypes = dbRows("
    SELECT ct.*,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.type_id = ct.id) AS client_count
    FROM crm_client_types ct
    ORDER BY ct.sort_order ASC, ct.id ASC
");

$pageTitle = 'Client Types'; $pageSection = 'client_types';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-id-card-clip"></i> Client Types</h1>
    <div class="breadcrumb">Define client classification types (Individual, Corporate, Professional, etc.)</div>
  </div>
  <button class="btn btn-primary" onclick="openTypeModal(0)">
    <i class="fa-solid fa-plus"></i> Add Client Type
  </button>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-circle-info"></i> <?= e($msg) ?>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i> All Client Types (<?= count($clientTypes) ?>)</h2>
  </div>
  <?php if (!$clientTypes): ?>
    <div class="empty"><i class="fa-solid fa-id-card-clip"></i><p>No client types defined yet.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:50px">#</th>
          <th>Name</th>
          <th>Caption</th>
          <th style="width:80px">Enabled</th>
          <th style="width:80px">Default</th>
          <th style="width:90px">Clients</th>
          <th style="width:80px">Order</th>
          <th style="width:160px">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($clientTypes as $ct): ?>
      <tr>
        <td class="text-muted" style="font-family:monospace"><?= $ct->id ?></td>
        <td><strong><?= e($ct->name) ?></strong></td>
        <td style="color:var(--fg2);font-size:13px"><?= e($ct->caption) ?></td>
        <td>
          <?php if ($ct->is_enabled): ?>
            <span class="badge badge-green">Yes</span>
          <?php else: ?>
            <span class="badge badge-red">No</span>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($ct->is_default): ?>
            <span class="badge badge-green"><i class="fa-solid fa-check"></i> Default</span>
          <?php else: ?>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="set_default">
              <input type="hidden" name="type_id" value="<?= $ct->id ?>">
              <button type="submit" class="btn btn-sm btn-outline" style="font-size:11px;padding:2px 8px">
                Set Default
              </button>
            </form>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($ct->client_count > 0): ?>
            <span class="badge badge-orange"><?= $ct->client_count ?></span>
          <?php else: ?>
            <span style="color:var(--muted);font-size:12px">0</span>
          <?php endif; ?>
        </td>
        <td>
          <div style="display:flex;gap:4px;align-items:center">
            <span style="font-size:12px;color:var(--muted);min-width:20px;text-align:center"><?= $ct->sort_order ?></span>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="move_up">
              <input type="hidden" name="type_id" value="<?= $ct->id ?>">
              <button type="submit" class="btn btn-sm btn-outline" style="padding:2px 6px" title="Move up">
                <i class="fa-solid fa-angle-up"></i>
              </button>
            </form>
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="move_down">
              <input type="hidden" name="type_id" value="<?= $ct->id ?>">
              <button type="submit" class="btn btn-sm btn-outline" style="padding:2px 6px" title="Move down">
                <i class="fa-solid fa-angle-down"></i>
              </button>
            </form>
          </div>
        </td>
        <td>
          <div style="display:flex;gap:6px">
            <button class="btn btn-sm btn-outline" onclick="openTypeModal(<?= $ct->id ?>)"
              data-id="<?= $ct->id ?>"
              data-name="<?= e(addslashes($ct->name)) ?>"
              data-caption="<?= e(addslashes($ct->caption)) ?>"
              data-sort="<?= (int)$ct->sort_order ?>"
              data-enabled="<?= (int)$ct->is_enabled ?>"
              data-default="<?= (int)$ct->is_default ?>">
              <i class="fa-solid fa-pen"></i> Edit
            </button>
            <form method="post" style="display:inline"
              onsubmit="return confirm('Delete this client type?')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_type">
              <input type="hidden" name="type_id" value="<?= $ct->id ?>">
              <button type="submit" class="btn btn-sm btn-danger"
                <?= $ct->client_count > 0 ? 'disabled title="Cannot delete: has clients assigned"' : '' ?>>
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

<!-- Add / Edit Modal -->
<div class="modal-overlay" id="typeModal">
  <div class="modal" style="max-width:520px">
    <div class="modal-header">
      <h3 id="typeModalTitle">Add Client Type</h3>
      <button class="modal-close" type="button">×</button>
    </div>
    <form method="post" id="typeForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_type">
      <input type="hidden" name="type_id" id="typeId" value="0">
      <div class="modal-body">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Name <span style="color:#ef4444">*</span></label>
            <input type="text" name="name" id="typeName" class="form-control" required
              placeholder="e.g. Individual, Corporate, Professional">
          </div>
          <div class="form-group">
            <label class="form-label">Sort Order</label>
            <input type="number" name="sort_order" id="typeSortOrder" class="form-control"
              min="0" value="0">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label">Caption <span style="color:var(--muted);font-size:11px">(shown to clients)</span></label>
          <input type="text" name="caption" id="typeCaption" class="form-control"
            placeholder="e.g. Personal account for individual traders">
        </div>
        <div style="display:flex;gap:24px;margin-top:4px">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
            <input type="checkbox" name="is_enabled" id="typeEnabled" value="1" checked>
            Enabled
          </label>
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
            <input type="checkbox" name="is_default" id="typeDefault" value="1">
            Set as Default
          </label>
        </div>
        <p style="font-size:11px;color:var(--muted);margin-top:8px">
          <i class="fa-solid fa-circle-info"></i>
          Setting a new default will uncheck the current default type automatically.
        </p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary" id="typeSubmitBtn">
          <i class="fa-solid fa-save"></i> Save
        </button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
function openTypeModal(id) {
  var modal = document.getElementById('typeModal');
  var title = document.getElementById('typeModalTitle');
  var typeId = document.getElementById('typeId');
  var name = document.getElementById('typeName');
  var caption = document.getElementById('typeCaption');
  var sort = document.getElementById('typeSortOrder');
  var enabled = document.getElementById('typeEnabled');
  var isDefault = document.getElementById('typeDefault');
  var submitBtn = document.getElementById('typeSubmitBtn');

  if (id === 0) {
    title.textContent = 'Add Client Type';
    typeId.value = '0';
    name.value = '';
    caption.value = '';
    sort.value = '0';
    enabled.checked = true;
    isDefault.checked = false;
    submitBtn.innerHTML = '<i class="fa-solid fa-plus"></i> Add Type';
  } else {
    // Find the edit button with this id and read data attrs
    var btn = document.querySelector('[data-id="' + id + '"]');
    if (!btn) return;
    title.textContent = 'Edit Client Type';
    typeId.value = id;
    name.value = btn.dataset.name || '';
    caption.value = btn.dataset.caption || '';
    sort.value = btn.dataset.sort || '0';
    enabled.checked = btn.dataset.enabled === '1';
    isDefault.checked = btn.dataset.default === '1';
    submitBtn.innerHTML = '<i class="fa-solid fa-save"></i> Save Changes';
  }

  modal.classList.add('open');
  setTimeout(function() { name.focus(); }, 80);
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
