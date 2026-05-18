<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_jurisdiction') {
        $id          = (int)($_POST['jur_id'] ?? 0);
        $caption     = trim($_POST['caption'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $is_active   = isset($_POST['is_active']) ? 1 : 0;

        // Countries: one per line → JSON array of uppercased codes
        $rawCountries = array_filter(array_map(
            fn($c) => strtoupper(trim($c)),
            explode("\n", $_POST['countries'] ?? '')
        ));
        $countriesJson = json_encode(array_values($rawCountries));

        // Client type IDs: checkboxes
        $typeIds = [];
        if (!empty($_POST['client_type_ids']) && is_array($_POST['client_type_ids'])) {
            $typeIds = array_map('intval', $_POST['client_type_ids']);
        }
        $typeIdsJson = json_encode(array_values($typeIds));

        // Tags: comma-separated → JSON array
        $rawTags = array_filter(array_map('trim', explode(',', $_POST['tags'] ?? '')));
        $tagsJson = json_encode(array_values($rawTags));

        if (!$caption) {
            $msg = 'Caption is required.'; $msgType = 'danger';
        } else {
            if ($id) {
                dbAffect(
                    "UPDATE crm_jurisdictions SET caption=?,description=?,countries=?,client_type_ids=?,tags=?,is_active=? WHERE id=?",
                    [$caption, $description, $countriesJson, $typeIdsJson, $tagsJson, $is_active, $id]
                );
                audit($admin->id, $admin->name, 'edit_jurisdiction', 'jurisdiction', $id, "Edited: $caption");
                $msg = "Jurisdiction '$caption' updated."; $msgType = 'success';
            } else {
                $newId = dbExec(
                    "INSERT INTO crm_jurisdictions (caption,description,countries,client_type_ids,tags,is_active) VALUES (?,?,?,?,?,?)",
                    [$caption, $description, $countriesJson, $typeIdsJson, $tagsJson, $is_active]
                );
                audit($admin->id, $admin->name, 'add_jurisdiction', 'jurisdiction', $newId, "Added: $caption");
                $msg = "Jurisdiction '$caption' added."; $msgType = 'success';
            }
        }

    } elseif ($act === 'delete_jurisdiction') {
        $id  = (int)($_POST['jur_id'] ?? 0);
        $cnt = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE jurisdiction_id=?", [$id]);
        if ($cnt > 0) {
            $msg = "Cannot delete: $cnt client(s) are assigned to this jurisdiction."; $msgType = 'danger';
        } else {
            $row = dbRow("SELECT caption FROM crm_jurisdictions WHERE id=?", [$id]);
            dbAffect("DELETE FROM crm_jurisdictions WHERE id=?", [$id]);
            audit($admin->id, $admin->name, 'delete_jurisdiction', 'jurisdiction', $id, "Deleted: " . ($row->caption ?? ''));
            $msg = 'Jurisdiction deleted.'; $msgType = 'success';
        }
    }
}

// Load edit target
$editJur = null;
if (isset($_GET['edit'])) {
    $editJur = dbRow("SELECT * FROM crm_jurisdictions WHERE id=?", [(int)$_GET['edit']]);
    if ($editJur) {
        $editJur->countries_text = implode("\n", json_decode($editJur->countries ?? '[]', true) ?? []);
        $editJur->type_ids_arr   = json_decode($editJur->client_type_ids ?? '[]', true) ?? [];
        $editJur->tags_text      = implode(', ', json_decode($editJur->tags ?? '[]', true) ?? []);
    }
}

$jurisdictions = dbRows("
    SELECT j.*,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.jurisdiction_id = j.id) AS client_count
    FROM crm_jurisdictions j
    ORDER BY j.id ASC
");

$clientTypes = dbRows("SELECT id, name FROM crm_client_types WHERE is_enabled=1 ORDER BY sort_order ASC, id ASC");

$pageTitle = 'Jurisdictions'; $pageSection = 'jurisdictions';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-globe"></i> Jurisdictions</h1>
    <div class="breadcrumb">Define regulatory jurisdictions and auto-assignment rules for client registration</div>
  </div>
  <a href="?add=1" class="btn btn-primary">
    <i class="fa-solid fa-plus"></i> Add Jurisdiction
  </a>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-circle-info"></i> <?= e($msg) ?>
</div>
<?php endif; ?>

<!-- Info box -->
<div style="background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px 18px;margin-bottom:18px;font-size:13px">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> How Jurisdictions Work:</strong>
  <ul style="margin:8px 0 0 20px;line-height:2">
    <li>Jurisdictions <strong>auto-assign</strong> when a client's <strong>country + type</strong> matches during registration.</li>
    <li>Countries are matched by ISO country code (e.g. <code>US</code>, <code>GB</code>, <code>AE</code>).</li>
    <li>Leave <em>Countries</em> empty to allow any country; leave <em>Client Types</em> unchecked to match all types.</li>
    <li>The <strong>Global</strong> jurisdiction acts as the catch-all fallback if no other jurisdiction matches.</li>
  </ul>
</div>

<!-- Jurisdictions Table -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-map"></i> All Jurisdictions (<?= count($jurisdictions) ?>)</h2>
  </div>
  <?php if (!$jurisdictions): ?>
    <div class="empty"><i class="fa-solid fa-globe"></i><p>No jurisdictions defined yet.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:50px">#</th>
          <th>Caption</th>
          <th>Description</th>
          <th style="width:100px">Countries</th>
          <th style="width:110px">Client Types</th>
          <th style="width:80px">Status</th>
          <th style="width:80px">Clients</th>
          <th style="width:120px">Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($jurisdictions as $j):
        $jCountries = json_decode($j->countries ?? '[]', true) ?? [];
        $jTypeIds   = json_decode($j->client_type_ids ?? '[]', true) ?? [];
        $jTags      = json_decode($j->tags ?? '[]', true) ?? [];
        $descSnip   = mb_strimwidth($j->description ?? '', 0, 60, '…');
      ?>
      <tr>
        <td style="font-family:monospace;color:var(--muted)"><?= $j->id ?></td>
        <td>
          <strong><?= e($j->caption) ?></strong>
          <?php if ($jTags): ?>
            <div style="margin-top:4px;display:flex;flex-wrap:wrap;gap:4px">
              <?php foreach ($jTags as $tag): ?>
                <span style="background:rgba(108,140,255,0.12);color:var(--acc);font-size:10px;padding:1px 6px;border-radius:3px"><?= e($tag) ?></span>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </td>
        <td style="color:var(--fg2);font-size:13px"><?= $descSnip ? e($descSnip) : '<span style="color:var(--muted)">—</span>' ?></td>
        <td>
          <?php if (count($jCountries) === 0): ?>
            <span style="color:var(--muted);font-size:12px">Any</span>
          <?php else: ?>
            <span class="badge badge-orange"><?= count($jCountries) ?></span>
            <div style="font-size:10px;color:var(--muted);margin-top:3px;max-width:90px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
              <?= e(implode(', ', array_slice($jCountries, 0, 4))) ?><?= count($jCountries) > 4 ? '…' : '' ?>
            </div>
          <?php endif; ?>
        </td>
        <td>
          <?php if (count($jTypeIds) === 0): ?>
            <span style="color:var(--muted);font-size:12px">All types</span>
          <?php else: ?>
            <span class="badge badge-orange"><?= count($jTypeIds) ?></span>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($j->is_active): ?>
            <span class="badge badge-green">Active</span>
          <?php else: ?>
            <span class="badge badge-red">Inactive</span>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($j->client_count > 0): ?>
            <span class="badge badge-orange"><?= $j->client_count ?></span>
          <?php else: ?>
            <span style="color:var(--muted);font-size:12px">0</span>
          <?php endif; ?>
        </td>
        <td>
          <div style="display:flex;gap:6px">
            <a href="?edit=<?= $j->id ?>" class="btn btn-sm btn-outline">
              <i class="fa-solid fa-pen"></i> Edit
            </a>
            <form method="post" style="display:inline"
              onsubmit="return confirm('<?= $j->client_count > 0 ? 'Warning: ' . $j->client_count . ' client(s) assigned. ' : '' ?>Delete this jurisdiction?')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_jurisdiction">
              <input type="hidden" name="jur_id" value="<?= $j->id ?>">
              <button type="submit" class="btn btn-sm btn-danger"
                <?= $j->client_count > 0 ? 'title="Has ' . $j->client_count . ' clients assigned"' : '' ?>>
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
<?php
$isModalOpen = ($editJur !== null) || isset($_GET['add']);
$ed = $editJur;
?>
<div class="modal-overlay <?= $isModalOpen ? 'open' : '' ?>" id="jurModal">
  <div class="modal" style="max-width:680px">
    <div class="modal-header">
      <h3><?= $ed ? 'Edit Jurisdiction' : 'Add Jurisdiction' ?></h3>
      <a href="jurisdictions" class="modal-close" style="text-decoration:none">×</a>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_jurisdiction">
      <input type="hidden" name="jur_id" value="<?= $ed->id ?? 0 ?>">

      <div class="modal-body" style="max-height:72vh;overflow-y:auto">
        <div class="form-group">
          <label class="form-label">Caption <span style="color:#ef4444">*</span></label>
          <input type="text" name="caption" class="form-control" required
            value="<?= e($ed->caption ?? '') ?>"
            placeholder="e.g. European Union, GCC Region, Global">
        </div>

        <div class="form-group">
          <label class="form-label">Description</label>
          <textarea name="description" class="form-control" rows="3"
            placeholder="Optional description of this jurisdiction's regulatory context..."><?= e($ed->description ?? '') ?></textarea>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label class="form-label">
              Countries
              <span style="font-size:11px;color:var(--muted)">(ISO codes, one per line — leave blank for any)</span>
            </label>
            <textarea name="countries" class="form-control" rows="6"
              style="font-family:monospace;font-size:13px;resize:vertical"
              placeholder="US&#10;GB&#10;AE&#10;DE"><?= e($ed->countries_text ?? '') ?></textarea>
          </div>
          <div class="form-group">
            <label class="form-label">
              Applicable Client Types
              <span style="font-size:11px;color:var(--muted)">(leave unchecked = all types)</span>
            </label>
            <div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:12px 14px;display:flex;flex-direction:column;gap:10px">
              <?php foreach ($clientTypes as $ct): ?>
              <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px">
                <input type="checkbox" name="client_type_ids[]" value="<?= $ct->id ?>"
                  <?= (!empty($ed->type_ids_arr) && in_array($ct->id, $ed->type_ids_arr)) ? 'checked' : '' ?>>
                <?= e($ct->name) ?>
              </label>
              <?php endforeach; ?>
              <?php if (!$clientTypes): ?>
                <span style="color:var(--muted);font-size:12px">No client types defined yet.</span>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">
            Tags
            <span style="font-size:11px;color:var(--muted)">(comma separated, e.g. FSCA, EU, high-risk)</span>
          </label>
          <input type="text" name="tags" class="form-control"
            value="<?= e($ed->tags_text ?? '') ?>"
            placeholder="FSCA, MiFID, offshore">
        </div>

        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:14px">
          <input type="checkbox" name="is_active" value="1"
            <?= ($ed === null || $ed->is_active) ? 'checked' : '' ?>>
          Active (enabled for auto-assignment)
        </label>
      </div>

      <div class="modal-footer">
        <a href="jurisdictions" class="btn btn-outline">Cancel</a>
        <button type="submit" class="btn btn-primary">
          <i class="fa-solid fa-save"></i> <?= $ed ? 'Save Changes' : 'Add Jurisdiction' ?>
        </button>
      </div>
    </form>
  </div>
</div>

<?php if ($isModalOpen): ?>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
document.addEventListener('DOMContentLoaded', function() {
  document.getElementById('jurModal').classList.add('open');
});
</script>
<?php else: ?>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
document.addEventListener('DOMContentLoaded', function() {
  // Override modal-close to redirect rather than just hide
  document.querySelectorAll('#jurModal .modal-close').forEach(function(el) {
    el.addEventListener('click', function(e) {
      window.location.href = 'jurisdictions';
    });
  });
});
</script>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
