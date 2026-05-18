<?php
/**
 * Admin — Promotional Banners
 * Create and manage image banners/promotions shown to clients and IBs.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Ensure uploads/banners directory exists ───────────────────────────────────
$bannersDir = __DIR__.'/../uploads/banners';
if (!is_dir($bannersDir)) @mkdir($bannersDir, 0755, true);

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create_banner') {
        $title    = trim(strip_tags($_POST['title'] ?? ''));
        $linkUrl  = trim($_POST['link_url'] ?? '');
        $target   = in_array($_POST['target']??'', ['all','clients','ibs']) ? $_POST['target'] : 'all';
        $startsAt = trim($_POST['starts_at'] ?? '') ?: null;
        $expiresAt= trim($_POST['expires_at'] ?? '') ?: null;

        // Resolve image URL — file upload takes priority over URL field
        $imageUrl = '';
        if (!empty($_FILES['banner_image']['tmp_name']) && is_uploaded_file($_FILES['banner_image']['tmp_name'])) {
            $ext  = strtolower(pathinfo($_FILES['banner_image']['name'], PATHINFO_EXTENSION));
            $allowed = ['jpg','jpeg','png','gif','webp'];
            if (!in_array($ext, $allowed)) {
                $msg = 'Invalid image type. Allowed: '.implode(', ', $allowed); $msgType = 'danger';
            } elseif ($_FILES['banner_image']['size'] > 5 * 1024 * 1024) {
                $msg = 'Image too large (max 5 MB).'; $msgType = 'danger';
            } else {
                $fname = 'banner_'.time().'_'.bin2hex(random_bytes(4)).'.'.$ext;
                if (move_uploaded_file($_FILES['banner_image']['tmp_name'], $bannersDir.'/'.$fname)) {
                    $imageUrl = '/uploads/banners/'.$fname;
                } else {
                    $msg = 'Failed to save uploaded image.'; $msgType = 'danger';
                }
            }
        }
        if (!$imageUrl) {
            $imgUrlRaw = trim($_POST['image_url'] ?? '');
            // Only allow http/https URLs (no javascript:, data:, etc.)
            if ($imgUrlRaw && preg_match('#^https?://#i', $imgUrlRaw)) {
                $imageUrl = $imgUrlRaw;
            } elseif ($imgUrlRaw) {
                $msg = 'Image URL must start with http:// or https://'; $msgType = 'danger';
            }
        }
        if (!$msg) {
            if (!$title)     { $msg = 'Banner title is required.'; $msgType = 'danger'; }
            elseif (!$imageUrl) { $msg = 'Please upload an image or provide a valid image URL.'; $msgType = 'danger'; }
            else {
                $targetCountries  = array_filter(array_map('trim', explode(',', $_POST['target_countries']??'')));
                $targetKycLevels  = array_filter(array_map('intval', explode(',', $_POST['target_kyc_levels']??'')));
                $targetClientTypes= array_filter(array_map('intval', explode(',', $_POST['target_client_types']??'')));
                $priority         = (int)($_POST['priority']??0);
                dbExec("INSERT INTO crm_banners (title, image_url, link_url, target, starts_at, expires_at, is_active, created_by, target_countries, target_kyc_levels, target_client_types, priority)
                        VALUES (?,?,?,?,?,?,1,?,?,?,?,?)",
                    [$title, $imageUrl, $linkUrl, $target, $startsAt, $expiresAt, $admin->id,
                     $targetCountries ? json_encode($targetCountries) : null,
                     $targetKycLevels ? json_encode($targetKycLevels) : null,
                     $targetClientTypes ? json_encode($targetClientTypes) : null,
                     $priority]);
                audit($admin->id, $admin->name, 'create_banner', 'banner', 0, "Created banner: $title → $target");
                $msg = 'Banner created successfully.'; $msgType = 'success';
            }
        }
    }

    if ($act === 'toggle_banner') {
        $id     = (int)($_POST['banner_id'] ?? 0);
        $active = (int)($_POST['is_active'] ?? 0);
        dbAffect("UPDATE crm_banners SET is_active=? WHERE id=?", [$active, $id]);
        $msg = 'Banner '.($active ? 'activated' : 'deactivated').'.';  $msgType = 'success';
    }

    if ($act === 'delete_banner') {
        $id = (int)($_POST['banner_id'] ?? 0);
        $b  = dbRow("SELECT * FROM crm_banners WHERE id=?", [$id]);
        if ($b) {
            // Remove local file if uploaded
            if (str_starts_with($b->image_url, '/uploads/banners/')) {
                $fp = __DIR__.'/../uploads/banners/'.basename($b->image_url);
                if (file_exists($fp)) @unlink($fp);
            }
            dbAffect("DELETE FROM crm_banners WHERE id=?", [$id]);
            audit($admin->id, $admin->name, 'delete_banner', 'banner', $id, "Deleted banner: {$b->title}");
            $msg = 'Banner deleted.'; $msgType = 'success';
        }
    }

    if ($act === 'edit_banner') {
        $id       = (int)($_POST['banner_id'] ?? 0);
        $title    = trim(strip_tags($_POST['title'] ?? ''));
        $linkUrl  = trim($_POST['link_url'] ?? '');
        $target   = in_array($_POST['target']??'', ['all','clients','ibs']) ? $_POST['target'] : 'all';
        $startsAt = trim($_POST['starts_at'] ?? '') ?: null;
        $expiresAt= trim($_POST['expires_at'] ?? '') ?: null;
        if ($title && $id) {
            $targetCountries  = array_filter(array_map('trim', explode(',', $_POST['target_countries']??'')));
            $targetKycLevels  = array_filter(array_map('intval', explode(',', $_POST['target_kyc_levels']??'')));
            $targetClientTypes= array_filter(array_map('intval', explode(',', $_POST['target_client_types']??'')));
            $priority         = (int)($_POST['priority']??0);
            dbAffect("UPDATE crm_banners SET title=?,link_url=?,target=?,starts_at=?,expires_at=?,target_countries=?,target_kyc_levels=?,target_client_types=?,priority=? WHERE id=?",
                [$title, $linkUrl, $target, $startsAt, $expiresAt,
                 $targetCountries ? json_encode($targetCountries) : null,
                 $targetKycLevels ? json_encode($targetKycLevels) : null,
                 $targetClientTypes ? json_encode($targetClientTypes) : null,
                 $priority, $id]);
            $msg = 'Banner updated.'; $msgType = 'success';
        }
    }
}

$banners = dbRows("SELECT b.*, a.name AS creator FROM crm_banners b LEFT JOIN crm_admins a ON a.id=b.created_by ORDER BY b.id DESC");

$pageTitle = 'Promotional Banners'; $pageSection = 'banners';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-rectangle-ad"></i> Promotional Banners</h1>
    <div class="breadcrumb">Create image banners/promotions shown to clients and IBs on their dashboards</div>
  </div>
  <button class="btn btn-primary" onclick="document.getElementById('modal-create-banner').classList.add('open')">
    <i class="fa-solid fa-plus"></i> New Banner
  </button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<!-- Info box -->
<div style="background:rgba(79,140,255,0.08);border:1px solid rgba(79,140,255,0.2);border-radius:10px;padding:14px 18px;margin-bottom:18px;font-size:13px">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> How banners work:</strong>
  Active banners are shown as a dismissible image strip at the top of the client/IB portal dashboard.
  You can control who sees each banner (all users, clients only, or IBs only), set optional start/end dates, and link to an external URL.
</div>

<!-- Banners table -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-images"></i> All Banners (<?= count($banners) ?>)</h2></div>
  <?php if(!$banners): ?>
    <div class="empty"><i class="fa-solid fa-rectangle-ad"></i><p>No banners yet. Click <strong>New Banner</strong> to create the first one.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th style="width:60px">Preview</th><th>Title</th><th>Target</th><th>Schedule</th><th>Status</th><th>Created</th><th>Actions</th></tr></thead>
      <tbody>
        <?php foreach($banners as $b):
          $now = date('Y-m-d H:i:s');
          $scheduled = $b->starts_at && $b->starts_at > $now;
          $expired   = $b->expires_at && $b->expires_at < $now;
          $live = $b->is_active && !$scheduled && !$expired;
        ?>
        <tr>
          <td>
            <a href="<?= e($b->image_url) ?>" target="_blank">
              <img src="<?= e($b->image_url) ?>" alt="banner" loading="lazy"
                style="width:56px;height:32px;object-fit:cover;border-radius:4px;border:1px solid var(--bor)">
            </a>
          </td>
          <td>
            <div style="font-weight:600"><?= e($b->title) ?></div>
            <?php if($b->link_url): ?><div style="font-size:11px;color:var(--acc)"><i class="fa-solid fa-arrow-up-right-from-square"></i> <?= e(substr($b->link_url,0,60)) ?><?= strlen($b->link_url)>60?'…':'' ?></div><?php endif; ?>
          </td>
          <td>
            <?php $tc=['all'=>['#6c8cff','All Users'],'clients'=>['#22c55e','Clients Only'],'ibs'=>['#f59e0b','IBs Only']][$b->target]??['#999','?']; ?>
            <span style="background:<?= $tc[0] ?>22;color:<?= $tc[0] ?>;padding:2px 10px;border-radius:20px;font-size:12px;font-weight:600"><?= $tc[1] ?></span>
          </td>
          <td style="font-size:12px">
            <?php if($b->starts_at): ?><div>From: <?= date('M j Y', strtotime($b->starts_at)) ?></div><?php endif; ?>
            <?php if($b->expires_at): ?><div>Until: <?= date('M j Y', strtotime($b->expires_at)) ?></div><?php endif; ?>
            <?php if(!$b->starts_at && !$b->expires_at): ?><span style="color:var(--muted)">No schedule</span><?php endif; ?>
          </td>
          <td>
            <?php if($expired): ?>
              <span class="badge badge-secondary">Expired</span>
            <?php elseif($scheduled): ?>
              <span class="badge badge-warning">Scheduled</span>
            <?php elseif($live): ?>
              <span class="badge badge-success">Live</span>
            <?php else: ?>
              <span class="badge badge-secondary">Inactive</span>
            <?php endif; ?>
          </td>
          <td style="font-size:12px;color:var(--muted)">
            <?= date('M j Y', strtotime($b->created_at)) ?>
            <?php if($b->creator): ?><br><?= e($b->creator) ?><?php endif; ?>
          </td>
          <td style="white-space:nowrap">
            <!-- Toggle active -->
            <form method="post" style="display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle_banner">
              <input type="hidden" name="banner_id" value="<?= $b->id ?>">
              <input type="hidden" name="is_active" value="<?= $b->is_active ? 0 : 1 ?>">
              <button class="btn btn-xs <?= $b->is_active ? 'btn-warning' : 'btn-primary' ?>" title="<?= $b->is_active ? 'Deactivate' : 'Activate' ?>">
                <i class="fa-solid fa-<?= $b->is_active ? 'eye-slash' : 'eye' ?>"></i>
                <?= $b->is_active ? 'Hide' : 'Show' ?>
              </button>
            </form>
            <!-- Edit -->
            <button class="btn btn-xs btn-outline" title="Edit"
              onclick="editBanner(<?= e(json_encode(['id'=>(int)$b->id,'title'=>$b->title,'link_url'=>$b->link_url,'target'=>$b->target,'starts_at'=>$b->starts_at??'','expires_at'=>$b->expires_at??''])) ?>)">
              <i class="fa-solid fa-pen"></i>
            </button>
            <!-- Delete -->
            <form method="post" style="display:inline" onsubmit="return confirm('Delete this banner permanently?')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="delete_banner">
              <input type="hidden" name="banner_id" value="<?= $b->id ?>">
              <button class="btn btn-xs btn-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<!-- Create Banner Modal -->
<div id="modal-create-banner" class="modal-overlay">
  <div class="modal" style="max-width:540px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-rectangle-ad"></i> New Promotional Banner</h3>
      <button class="modal-close">×</button>
    </div>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_banner">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Banner Title <span style="color:var(--red)">*</span></label>
          <input type="text" name="title" class="form-control" required placeholder="e.g. Summer Bonus — 50% Deposit match">
        </div>
        <div class="form-group">
          <label class="form-label">Upload Image <span style="font-size:11px;color:var(--muted)">(JPG/PNG/GIF/WebP, max 5 MB)</span></label>
          <input type="file" name="banner_image" class="form-control" accept="image/jpeg,image/png,image/gif,image/webp">
        </div>
        <div class="form-group">
          <label class="form-label">— OR — Image URL <span style="font-size:11px;color:var(--muted)">(external image link)</span></label>
          <input type="url" name="image_url" class="form-control" placeholder="https://example.com/banner.jpg">
        </div>
        <div class="form-group">
          <label class="form-label">Click-through URL <span style="font-size:11px;color:var(--muted)">(optional — opens when client clicks banner)</span></label>
          <input type="url" name="link_url" class="form-control" placeholder="https://...">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Show To</label>
            <select name="target" class="form-control">
              <option value="all">All Users</option>
              <option value="clients">Clients Only</option>
              <option value="ibs">IBs Only</option>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Starts At <span style="font-size:11px;color:var(--muted)">(optional)</span></label>
            <input type="datetime-local" name="starts_at" class="form-control">
          </div>
          <div class="form-group">
            <label class="form-label">Expires At <span style="font-size:11px;color:var(--muted)">(optional)</span></label>
            <input type="datetime-local" name="expires_at" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create Banner</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit Banner Modal -->
<div id="modal-edit-banner" class="modal-overlay">
  <div class="modal" style="max-width:480px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-pen"></i> Edit Banner</h3>
      <button class="modal-close">×</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_banner">
      <input type="hidden" name="banner_id" id="eb-id">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Title</label>
          <input type="text" name="title" id="eb-title" class="form-control" required>
        </div>
        <div class="form-group">
          <label class="form-label">Click-through URL</label>
          <input type="url" name="link_url" id="eb-link" class="form-control" placeholder="https://...">
        </div>
        <div class="form-group">
          <label class="form-label">Show To</label>
          <select name="target" id="eb-target" class="form-control">
            <option value="all">All Users</option>
            <option value="clients">Clients Only</option>
            <option value="ibs">IBs Only</option>
          </select>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label">Starts At</label>
            <input type="datetime-local" name="starts_at" id="eb-starts" class="form-control">
          </div>
          <div class="form-group">
            <label class="form-label">Expires At</label>
            <input type="datetime-local" name="expires_at" id="eb-expires" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save</button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function editBanner(d) {
  document.getElementById('eb-id').value     = d.id;
  document.getElementById('eb-title').value  = d.title;
  document.getElementById('eb-link').value   = d.link_url || '';
  document.getElementById('eb-target').value = d.target || 'all';
  // Convert "2026-01-01 10:00:00" → "2026-01-01T10:00"
  function toLocal(dt) { return dt ? dt.replace(' ','T').substring(0,16) : ''; }
  document.getElementById('eb-starts').value  = toLocal(d.starts_at);
  document.getElementById('eb-expires').value = toLocal(d.expires_at);
  document.getElementById('modal-edit-banner').classList.add('open');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
