<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    // ── Save announcement (create / update) ───────────────────────────────────
    if ($action === 'save_announcement') {
        $id          = (int)($_POST['id'] ?? 0);
        $title       = trim($_POST['title'] ?? '');
        $body        = trim($_POST['body'] ?? '');
        $type        = $_POST['type'] ?? 'optional';
        $btnLabel    = trim($_POST['button_label'] ?? '');
        $btnUrl      = trim($_POST['button_url'] ?? '');
        $portal      = $_POST['target_portal'] ?? 'all';
        $expiresRaw  = trim($_POST['expires_at'] ?? '');
        $isActive    = isset($_POST['is_active']) ? 1 : 0;

        $rawEmails   = trim($_POST['target_emails'] ?? '');
        $emails      = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $rawEmails))));
        $emailsJson  = $emails ? json_encode($emails) : null;

        $expiresAt   = $expiresRaw ? date('Y-m-d H:i:s', strtotime($expiresRaw)) : null;

        if (!$title || !$body || !in_array($type, ['required','optional'], true) || !in_array($portal, ['clients','ibs','all'], true)) {
            $msg = 'Please fill in all required fields (title, body, type, portal).';
            $msgType = 'danger';
        } else {
            if ($id) {
                dbAffect("UPDATE crm_announcements SET title=?,body=?,type=?,button_label=?,button_url=?,target_portal=?,target_emails=?,expires_at=?,is_active=? WHERE id=?",
                    [$title,$body,$type,$btnLabel,$btnUrl,$portal,$emailsJson,$expiresAt,$isActive,$id]);
                audit($admin->id,$admin->name,'ANNOUNCEMENT_UPDATED','crm_announcements',$id,"Updated announcement: $title");
                $msg = "Announcement \"$title\" updated."; $msgType = 'success';
            } else {
                dbExec("INSERT INTO crm_announcements (title,body,type,button_label,button_url,target_portal,target_emails,is_active,created_by,created_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,NOW(),?)",
                    [$title,$body,$type,$btnLabel,$btnUrl,$portal,$emailsJson,$isActive,$admin->id,$expiresAt]);
                audit($admin->id,$admin->name,'ANNOUNCEMENT_CREATED','crm_announcements',0,"Created announcement: $title");
                $msg = "Announcement \"$title\" created."; $msgType = 'success';
            }
        }
    }

    // ── Delete announcement ───────────────────────────────────────────────────
    elseif ($action === 'delete_announcement') {
        $id = (int)($_POST['id'] ?? 0);
        $a  = dbRow("SELECT title FROM crm_announcements WHERE id=?", [$id]);
        if ($a) {
            dbAffect("DELETE FROM crm_announcement_views WHERE announcement_id=?", [$id]);
            dbAffect("DELETE FROM crm_announcements WHERE id=?", [$id]);
            audit($admin->id,$admin->name,'ANNOUNCEMENT_DELETED','crm_announcements',$id,"Deleted announcement: {$a->title}");
            $msg = 'Announcement deleted.'; $msgType = 'success';
        }
    }

    // ── Toggle active ─────────────────────────────────────────────────────────
    elseif ($action === 'toggle_announcement') {
        $id = (int)($_POST['id'] ?? 0);
        dbAffect("UPDATE crm_announcements SET is_active = 1-is_active WHERE id=?", [$id]);
        $msg = 'Announcement status toggled.'; $msgType = 'success';
    }
}

// ── Stats ─────────────────────────────────────────────────────────────────────
$totalActive   = (int)dbVal("SELECT COUNT(*) FROM crm_announcements WHERE is_active=1 AND (expires_at IS NULL OR expires_at>NOW())");
$requiredCount = (int)dbVal("SELECT COUNT(*) FROM crm_announcements WHERE is_active=1 AND type='required'");
$optionalCount = (int)dbVal("SELECT COUNT(*) FROM crm_announcements WHERE is_active=1 AND type='optional'");
$totalViews    = (int)dbVal("SELECT COUNT(*) FROM crm_announcement_views WHERE action='viewed'");
$totalClicks   = (int)dbVal("SELECT COUNT(*) FROM crm_announcement_views WHERE action='clicked'");

// ── List ──────────────────────────────────────────────────────────────────────
$announcements = dbRows("SELECT a.*,
    (SELECT COUNT(*) FROM crm_announcement_views v WHERE v.announcement_id=a.id AND v.action='viewed')  AS view_count,
    (SELECT COUNT(*) FROM crm_announcement_views v WHERE v.announcement_id=a.id AND v.action='clicked') AS click_count
    FROM crm_announcements a ORDER BY a.id DESC");

// ── Engagement detail for a specific announcement ─────────────────────────────
$engageId   = (int)($_GET['engage'] ?? 0);
$engageRows = [];
$engageAnn  = null;
if ($engageId) {
    $engageAnn  = dbRow("SELECT * FROM crm_announcements WHERE id=?", [$engageId]);
    $_andemo = isDemoMode() ? ' AND (v.client_id IS NULL OR c.is_demo=1) AND (v.ib_id IS NULL OR ib.is_demo=1)' : '';
    $engageRows = dbRows("SELECT v.*, c.first_name, c.last_name, c.email AS client_email,
        ib.name AS ib_name, ib.email AS ib_email
        FROM crm_announcement_views v
        LEFT JOIN crm_clients c  ON c.id = v.client_id
        LEFT JOIN crm_ibs    ib  ON ib.id = v.ib_id
        WHERE v.announcement_id=?$_andemo ORDER BY v.created_at DESC", [$engageId]);
}

$pageTitle = 'Announcements'; $pageSection = 'announcements';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-bullhorn"></i> Announcements</h1></div>
  <button class="btn btn-primary" onclick="openAnnModal()">
    <i class="fa-solid fa-plus"></i> New Announcement
  </button>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-circle-<?= $msgType === 'success' ? 'check' : 'exclamation' ?>"></i>
  <?= e($msg) ?>
</div>
<?php endif; ?>

<!-- Stats strip -->
<div class="grid-2" style="grid-template-columns:repeat(5,1fr);gap:12px;margin-bottom:20px">
  <?php
  $stats = [
    ['Active',    $totalActive,   '#22c55e', 'fa-circle-check'],
    ['Required',  $requiredCount, '#ef4444', 'fa-circle-exclamation'],
    ['Optional',  $optionalCount, '#3b82f6', 'fa-circle-info'],
    ['Views',     $totalViews,    '#a78bfa', 'fa-eye'],
    ['Clicks',    $totalClicks,   '#f59e0b', 'fa-arrow-pointer'],
  ];
  foreach ($stats as [$lbl, $val, $col, $icon]): ?>
  <div class="card" style="padding:16px 20px;display:flex;align-items:center;gap:14px">
    <i class="fa-solid <?= $icon ?>" style="font-size:22px;color:<?= $col ?>"></i>
    <div>
      <div style="font-size:22px;font-weight:700;line-height:1"><?= number_format($val) ?></div>
      <div style="font-size:12px;color:var(--fg2);margin-top:3px"><?= $lbl ?></div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- Announcements table -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i> <?= count($announcements) ?> Announcement<?= count($announcements) !== 1 ? 's' : '' ?></h2>
  </div>

  <?php if (!$announcements): ?>
  <div class="empty">
    <i class="fa-solid fa-bullhorn"></i>
    <p>No announcements yet. Click <strong>New Announcement</strong> to create one.</p>
  </div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th style="width:54px">ID</th>
      <th>Title</th>
      <th>Type</th>
      <th>Portal</th>
      <th>Expires</th>
      <th>Active</th>
      <th style="text-align:center"><i class="fa-solid fa-eye"></i> Views</th>
      <th style="text-align:center"><i class="fa-solid fa-arrow-pointer"></i> Clicks</th>
      <th style="white-space:nowrap">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($announcements as $a): ?>
    <tr style="cursor:pointer" onclick="window.location='?engage=<?= $a->id ?>'" title="Click to view engagement details">
      <td style="color:var(--fg2);font-size:12px"><?= $a->id ?></td>
      <td>
        <div style="font-weight:600"><?= e($a->title) ?></div>
        <?php if ($a->button_label): ?>
          <div style="font-size:11px;color:var(--fg2)"><i class="fa-solid fa-link"></i> <?= e($a->button_label) ?></div>
        <?php endif; ?>
      </td>
      <td>
        <span class="badge <?= $a->type === 'required' ? 'badge-red' : 'badge-green' ?>">
          <?= $a->type === 'required' ? 'Required' : 'Optional' ?>
        </span>
      </td>
      <td style="text-transform:capitalize"><?= e($a->target_portal) ?></td>
      <td style="font-size:12px;color:var(--fg2)">
        <?php if ($a->expires_at): ?>
          <?php $exp = strtotime($a->expires_at); ?>
          <span <?= $exp < time() ? 'style="color:var(--red)"' : '' ?>>
            <?= date('d M Y H:i', $exp) ?>
          </span>
        <?php else: ?>
          <span style="color:var(--fg3)">Never</span>
        <?php endif; ?>
      </td>
      <td>
        <form method="post" style="display:inline" onclick="event.stopPropagation()">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="toggle_announcement">
          <input type="hidden" name="id" value="<?= $a->id ?>">
          <button type="submit" class="btn btn-xs <?= $a->is_active ? 'btn-success' : 'btn-outline' ?>">
            <i class="fa-solid fa-<?= $a->is_active ? 'toggle-on' : 'toggle-off' ?>"></i>
          </button>
        </form>
      </td>
      <td style="text-align:center;font-weight:600"><?= number_format($a->view_count) ?></td>
      <td style="text-align:center;font-weight:600;color:var(--acc)"><?= number_format($a->click_count) ?></td>
      <td style="white-space:nowrap" onclick="event.stopPropagation()">
        <a href="?engage=<?= $a->id ?>" class="btn btn-xs btn-outline" title="Engagement details">
          <i class="fa-solid fa-chart-bar"></i>
        </a>
        <button class="btn btn-xs btn-outline" title="Edit"
          onclick='openAnnModal(<?= htmlspecialchars(json_encode([
            "id"            => (int)$a->id,
            "title"         => $a->title,
            "body"          => $a->body,
            "type"          => $a->type,
            "button_label"  => $a->button_label,
            "button_url"    => $a->button_url,
            "target_portal" => $a->target_portal,
            "target_emails" => implode("\n", json_decode($a->target_emails ?? '[]', true) ?: []),
            "expires_at"    => $a->expires_at ? date('Y-m-d\TH:i', strtotime($a->expires_at)) : '',
            "is_active"     => (int)$a->is_active,
          ]), ENT_QUOTES) ?>)'>
          <i class="fa-solid fa-pen"></i>
        </button>
        <form method="post" style="display:inline" onsubmit="return confirm('Permanently delete this announcement and all view records?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete_announcement">
          <input type="hidden" name="id" value="<?= $a->id ?>">
          <button type="submit" class="btn btn-xs btn-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- Engagement detail panel -->
<?php if ($engageAnn): ?>
<div class="card" style="margin-top:24px">
  <div class="card-header">
    <h2><i class="fa-solid fa-chart-bar"></i> Engagement: <?= e($engageAnn->title) ?></h2>
    <a href="announcements.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-xmark"></i> Close</a>
  </div>
  <?php if (!$engageRows): ?>
  <div class="empty"><i class="fa-solid fa-eye-slash"></i><p>No engagement data yet for this announcement.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th>User</th>
      <th>Email</th>
      <th>Portal</th>
      <th>Action</th>
      <th>When</th>
    </tr></thead>
    <tbody>
    <?php foreach ($engageRows as $v):
        $isClient = $v->client_id > 0;
        $name  = $isClient ? trim($v->first_name.' '.$v->last_name) : ($v->ib_name ?? '—');
        $email = $isClient ? $v->client_email : $v->ib_email;
        $portal = $isClient ? 'Client' : 'IB';
    ?>
    <tr>
      <td style="font-weight:600">
        <?php if ($isClient): ?>
          <a href="client_view.php?id=<?= $v->client_id ?>" style="color:var(--acc)"><?= e($name) ?></a>
        <?php else: ?>
          <a href="ib_view.php?id=<?= $v->ib_id ?>" style="color:var(--acc)"><?= e($name) ?></a>
        <?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($email) ?></td>
      <td><?= $portal ?></td>
      <td>
        <?php if ($v->action === 'viewed'): ?>
          <span class="badge" style="background:rgba(99,102,241,.2);color:#a78bfa"><i class="fa-solid fa-eye"></i> Viewed</span>
        <?php elseif ($v->action === 'clicked'): ?>
          <span class="badge badge-green"><i class="fa-solid fa-arrow-pointer"></i> Clicked</span>
        <?php else: ?>
          <span class="badge badge-orange"><?= e($v->action) ?></span>
        <?php endif; ?>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?= ago($v->created_at) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Create / Edit Modal -->
<div class="modal-overlay" id="ann-modal">
<div class="modal" style="max-width:600px">
  <div class="modal-header">
    <h3><i class="fa-solid fa-bullhorn"></i> <span id="ann-modal-title">New Announcement</span></h3>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
  </div>
  <form method="post" style="padding:20px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_announcement">
    <input type="hidden" name="id" id="ann-id" value="0">

    <div class="form-group">
      <label class="form-label">Title <span style="color:var(--red)">*</span></label>
      <input type="text" name="title" id="ann-title" class="form-control" placeholder="Announcement headline" required>
    </div>

    <div class="form-group">
      <label class="form-label">Body <span style="color:var(--red)">*</span></label>
      <textarea name="body" id="ann-body" class="form-control" rows="5" placeholder="Full announcement text…" required></textarea>
    </div>

    <div class="form-row">
      <div class="form-group" style="flex:1">
        <label class="form-label">Type</label>
        <select name="type" id="ann-type" class="form-control">
          <option value="optional">Optional (dismissible)</option>
          <option value="required">Required (must acknowledge)</option>
        </select>
      </div>
      <div class="form-group" style="flex:1">
        <label class="form-label">Target Portal</label>
        <select name="target_portal" id="ann-portal" class="form-control">
          <option value="all">All Portals</option>
          <option value="clients">Clients Only</option>
          <option value="ibs">IBs Only</option>
        </select>
      </div>
    </div>

    <div class="form-row">
      <div class="form-group" style="flex:1">
        <label class="form-label">Button Label <span style="color:var(--fg2);font-weight:400">(optional)</span></label>
        <input type="text" name="button_label" id="ann-btn-label" class="form-control" placeholder="e.g. Learn More">
      </div>
      <div class="form-group" style="flex:1">
        <label class="form-label">Button URL</label>
        <input type="url" name="button_url" id="ann-btn-url" class="form-control" placeholder="https://…">
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Target Emails <span style="color:var(--fg2);font-weight:400">(one per line — leave blank to target all users)</span></label>
      <textarea name="target_emails" id="ann-emails" class="form-control" rows="3" placeholder="user@example.com&#10;another@example.com"></textarea>
    </div>

    <div class="form-row">
      <div class="form-group" style="flex:1">
        <label class="form-label">Expires At <span style="color:var(--fg2);font-weight:400">(optional)</span></label>
        <input type="datetime-local" name="expires_at" id="ann-expires" class="form-control">
      </div>
      <div class="form-group" style="flex:1;display:flex;align-items:flex-end;gap:10px;padding-bottom:4px">
        <input type="checkbox" name="is_active" id="ann-active" value="1" checked style="width:16px;height:16px">
        <label for="ann-active" class="form-label" style="margin:0">Active</label>
      </div>
    </div>

    <div class="modal-footer" style="margin-top:8px">
      <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save Announcement</button>
    </div>
  </form>
</div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
function openAnnModal(data) {
  const modal = document.getElementById('ann-modal');
  if (data) {
    document.getElementById('ann-modal-title').textContent = 'Edit Announcement';
    document.getElementById('ann-id').value         = data.id;
    document.getElementById('ann-title').value      = data.title;
    document.getElementById('ann-body').value       = data.body;
    document.getElementById('ann-type').value       = data.type;
    document.getElementById('ann-portal').value     = data.target_portal;
    document.getElementById('ann-btn-label').value  = data.button_label;
    document.getElementById('ann-btn-url').value    = data.button_url;
    document.getElementById('ann-emails').value     = data.target_emails;
    document.getElementById('ann-expires').value    = data.expires_at;
    document.getElementById('ann-active').checked   = data.is_active == 1;
  } else {
    document.getElementById('ann-modal-title').textContent = 'New Announcement';
    document.getElementById('ann-id').value         = '0';
    document.getElementById('ann-title').value      = '';
    document.getElementById('ann-body').value       = '';
    document.getElementById('ann-type').value       = 'optional';
    document.getElementById('ann-portal').value     = 'all';
    document.getElementById('ann-btn-label').value  = '';
    document.getElementById('ann-btn-url').value    = '';
    document.getElementById('ann-emails').value     = '';
    document.getElementById('ann-expires').value    = '';
    document.getElementById('ann-active').checked   = true;
  }
  modal.classList.add('open');
}
</script>

<?php $content = ob_get_clean(); include __DIR__ . '/_layout.php';
