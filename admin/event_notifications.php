<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Seeded event types ─────────────────────────────────────────────────────────
$eventTypes = [
    'new_registration'   => 'New Registration',
    'new_deposit'        => 'New Deposit',
    'deposit_approved'   => 'Deposit Approved',
    'withdrawal_request' => 'Withdrawal Request',
    'withdrawal_approved'=> 'Withdrawal Approved',
    'kyc_submitted'      => 'KYC Submitted',
    'kyc_approved'       => 'KYC Approved',
    'kyc_rejected'       => 'KYC Rejected',
    'ticket_opened'      => 'Ticket Opened',
    'large_withdrawal'   => 'Large Withdrawal',
    'login_failed_5x'    => 'Login Failed 5×',
    'ib_new_client'      => 'IB New Client',
    'risk_alert'         => 'Risk Alert (P&L / Margin)',
    'ct_master_application' => 'CT Master Application',
];

$channels = ['email' => 'Email', 'sms' => 'SMS', 'slack' => 'Slack', 'telegram' => 'Telegram'];
$channelIcons = ['email' => 'fa-envelope', 'sms' => 'fa-mobile-screen', 'slack' => 'fa-slack', 'telegram' => 'fa-telegram'];

// ── POST handlers ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    // Save (create or update)
    if ($action === 'save_notification') {
        $id             = (int)($_POST['notif_id'] ?? 0);
        $eventType      = trim($_POST['event_type'] ?? '');
        $description    = trim($_POST['description'] ?? '');
        $channel        = trim($_POST['channel'] ?? 'email');
        $recipAdminId   = (int)($_POST['recipient_admin_id'] ?? 0) ?: null;
        $recipEmail     = trim($_POST['recipient_email'] ?? '');
        $isActive       = isset($_POST['is_active']) ? 1 : 0;

        if (!$eventType)                         { $msg = 'Event type is required.'; $msgType = 'danger'; }
        elseif (!array_key_exists($channel, $channels)) { $msg = 'Invalid channel.'; $msgType = 'danger'; }
        elseif ($channel === 'email' && !$recipAdminId && !filter_var($recipEmail, FILTER_VALIDATE_EMAIL)) {
            $msg = 'A valid email address is required for email channel.'; $msgType = 'danger';
        } else {
            if ($id) {
                dbAffect(
                    "UPDATE crm_event_notifications
                     SET event_type=?, description=?, channel=?, recipient_admin_id=?, recipient_email=?, is_active=?
                     WHERE id=?",
                    [$eventType, $description, $channel, $recipAdminId, $recipEmail, $isActive, $id]
                );
                audit($admin->id, $admin->name, 'event_notif_updated', 'event_notification', $id, "$eventType via $channel");
                $msg = 'Notification rule updated.'; $msgType = 'success';
            } else {
                dbExec(
                    "INSERT INTO crm_event_notifications
                        (event_type, description, channel, recipient_admin_id, recipient_email, is_active, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, NOW())",
                    [$eventType, $description, $channel, $recipAdminId, $recipEmail, $isActive]
                );
                $newId = (int)dbVal("SELECT LAST_INSERT_ID()");
                audit($admin->id, $admin->name, 'event_notif_created', 'event_notification', $newId, "$eventType via $channel");
                $msg = 'Notification rule created.'; $msgType = 'success';
            }
        }
    }

    // Delete
    if ($action === 'delete_notification') {
        $id = (int)($_POST['notif_id'] ?? 0);
        if ($id) {
            dbAffect("DELETE FROM crm_event_notifications WHERE id=?", [$id]);
            audit($admin->id, $admin->name, 'event_notif_deleted', 'event_notification', $id, "Deleted by admin");
            $msg = 'Notification rule deleted.'; $msgType = 'success';
        }
    }

    // Toggle active/inactive
    if ($action === 'toggle_notification') {
        $id = (int)($_POST['notif_id'] ?? 0);
        if ($id) {
            dbAffect("UPDATE crm_event_notifications SET is_active = NOT is_active WHERE id=?", [$id]);
            $newState = (int)dbVal("SELECT is_active FROM crm_event_notifications WHERE id=?", [$id]);
            audit($admin->id, $admin->name, 'event_notif_toggled', 'event_notification', $id,
                  ($newState ? 'Enabled' : 'Disabled'));
            $msg = 'Notification ' . ($newState ? 'enabled' : 'disabled') . '.'; $msgType = 'success';
        }
    }

    // Quick subscribe: bulk-enable common events for admin email
    if ($action === 'quick_subscribe') {
        $events        = $_POST['quick_events'] ?? [];
        $adminEmail    = trim($_POST['quick_email'] ?? $admin->email ?? '');
        $quickChannel  = trim($_POST['quick_channel'] ?? 'email');
        if (!is_array($events) || empty($events)) {
            $msg = 'Select at least one event to subscribe.'; $msgType = 'danger';
        } elseif (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $msg = 'A valid email address is required.'; $msgType = 'danger';
        } else {
            $created = 0;
            foreach ($events as $evt) {
                $evt = trim($evt);
                if (!$evt) continue;
                // Skip if an identical active rule already exists
                $exists = (int)dbVal(
                    "SELECT COUNT(*) FROM crm_event_notifications
                     WHERE event_type=? AND channel=? AND recipient_email=? AND is_active=1",
                    [$evt, $quickChannel, $adminEmail]
                );
                if (!$exists) {
                    $label = $eventTypes[$evt] ?? $evt;
                    dbExec(
                        "INSERT INTO crm_event_notifications
                            (event_type, description, channel, recipient_admin_id, recipient_email, is_active, created_at)
                         VALUES (?, ?, ?, NULL, ?, 1, NOW())",
                        [$evt, "Auto-subscribed: $label", $quickChannel, $adminEmail]
                    );
                    $created++;
                }
            }
            audit($admin->id, $admin->name, 'event_notif_quick_subscribe', 'event_notification', 0,
                  "$created rule(s) created for $adminEmail via $quickChannel");
            $msg = $created ? "$created notification rule(s) created successfully." : 'All selected events already have active rules for this email.';
            $msgType = $created ? 'success' : 'info';
        }
    }
}

// ── Load data ─────────────────────────────────────────────────────────────────
$notifs = dbRows(
    "SELECT n.*, a.name AS admin_name, a.email AS admin_email
     FROM crm_event_notifications n
     LEFT JOIN crm_admins a ON a.id = n.recipient_admin_id
     ORDER BY n.is_active DESC, n.event_type ASC, n.created_at DESC"
);
$admins = dbRows("SELECT id, name, email FROM crm_admins ORDER BY name");
$activeCount = (int)dbVal("SELECT COUNT(*) FROM crm_event_notifications WHERE is_active=1");
$totalCount  = count($notifs ?? []);

// ── Edit prefill (from ?edit=id) ──────────────────────────────────────────────
$editNotif = null;
if (!empty($_GET['edit'])) {
    $editNotif = dbRow("SELECT * FROM crm_event_notifications WHERE id=?", [(int)$_GET['edit']]);
}

$pageTitle = 'Event Notifications'; $pageSection = 'event_notifications';
ob_start(); ?>

<style nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
.en-channel-badge {
  display:inline-flex;align-items:center;gap:5px;
  padding:3px 10px;border-radius:12px;font-size:11px;font-weight:700;letter-spacing:.3px;
}
.en-ch-email    { background:rgba(56,189,248,.15); color:#38bdf8; border:1px solid rgba(56,189,248,.3); }
.en-ch-sms      { background:rgba(52,211,153,.15); color:#34d399; border:1px solid rgba(52,211,153,.3); }
.en-ch-slack    { background:rgba(236,72,153,.15);  color:#ec4899; border:1px solid rgba(236,72,153,.3); }
.en-ch-telegram { background:rgba(108,140,255,.15); color:#6c8cff; border:1px solid rgba(108,140,255,.3); }
.en-toggle { cursor:pointer;background:none;border:none;padding:0 }
.en-toggle .on  { color:var(--green,#34d399) }
.en-toggle .off { color:var(--muted) }
.en-event-badge { font-family:monospace;font-size:11px;background:var(--bor);padding:2px 7px;border-radius:4px }
.qs-grid { display:grid;grid-template-columns:repeat(3,1fr);gap:6px }
@media(max-width:700px){ .qs-grid { grid-template-columns:repeat(2,1fr); } }
@media(max-width:450px){ .qs-grid { grid-template-columns:1fr; } }
.qs-item { display:flex;align-items:center;gap:7px;font-size:13px;cursor:pointer;padding:5px 8px;border-radius:6px;border:1px solid var(--bor) }
.qs-item:hover { background:rgba(108,140,255,.07) }
.qs-item input[type=checkbox] { cursor:pointer }
.en-info-box { background:rgba(108,140,255,.07);border:1px solid rgba(108,140,255,.25);border-radius:10px;padding:14px 18px;margin-bottom:18px;font-size:13px;line-height:1.7 }
.en-info-box p { margin:0 0 4px }
</style>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-bell-ring"></i> Event Notifications</h1>
    <div class="breadcrumb">Configure automated alerts for key CRM events</div>
  </div>
  <button class="btn btn-primary" onclick="openEnModal()">
    <i class="fa-solid fa-plus"></i> Add Notification
  </button>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- No active notifications warning -->
<?php if ($activeCount === 0): ?>
<div class="alert alert-danger" style="display:flex;align-items:center;gap:10px;font-size:14px">
  <i class="fa-solid fa-triangle-exclamation" style="font-size:20px;flex-shrink:0"></i>
  <div>
    <strong>No event notifications are active</strong> — You won't be alerted on key events such as deposits, withdrawals, KYC submissions, or new registrations.
    Use the <strong>Quick Subscribe</strong> section below to get started in seconds.
  </div>
</div>
<?php endif; ?>

<!-- How it works -->
<div class="en-info-box">
  <p><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> <strong>How Event Notifications Work</strong></p>
  <p>Each rule watches for a specific CRM event (e.g. a new deposit) and dispatches an alert via your chosen channel. Rules with <strong>no recipient admin</strong> selected are sent to <em>All Admins</em>. Multiple rules for the same event are all triggered.</p>
  <p style="margin:0"><i class="fa-solid fa-lightbulb" style="color:var(--yellow)"></i> Use the <strong>Quick Subscribe</strong> panel at the bottom to instantly enable the most common alerts with one click.</p>
</div>

<!-- Notifications table -->
<div class="card">
  <div class="card-header">
    <h2>
      <i class="fa-solid fa-list"></i>
      Notification Rules
      <span class="badge badge-<?= $activeCount > 0 ? 'green' : 'red' ?>" style="margin-left:6px"><?= $activeCount ?> active</span>
      <?php if ($totalCount > $activeCount): ?>
      <span class="badge" style="margin-left:4px"><?= $totalCount - $activeCount ?> inactive</span>
      <?php endif; ?>
    </h2>
    <span style="font-size:12px;color:var(--muted)"><?= $totalCount ?> rule<?= $totalCount !== 1 ? 's' : '' ?> total</span>
  </div>

  <?php if (!$notifs): ?>
  <div class="empty">
    <i class="fa-solid fa-bell-slash"></i>
    <p>No notification rules configured yet.</p>
    <button class="btn btn-primary" onclick="openEnModal()"><i class="fa-solid fa-plus"></i> Add First Rule</button>
  </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th>Event Type</th>
          <th>Description</th>
          <th>Channel</th>
          <th>Recipient</th>
          <th>Active</th>
          <th>Last Triggered</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($notifs as $n): ?>
      <tr style="<?= !$n->is_active ? 'opacity:.55' : '' ?>">
        <td>
          <code class="en-event-badge"><?= e($n->event_type) ?></code>
          <?php if (isset($eventTypes[$n->event_type])): ?>
          <div class="tbl-sub" style="margin-top:3px"><?= e($eventTypes[$n->event_type]) ?></div>
          <?php endif; ?>
        </td>
        <td class="text-sm" style="max-width:200px;white-space:normal">
          <?= $n->description ? e($n->description) : '<span class="text-muted">—</span>' ?>
        </td>
        <td>
          <span class="en-channel-badge en-ch-<?= e($n->channel) ?>">
            <i class="fa-brands <?= isset($channelIcons[$n->channel]) ? e($channelIcons[$n->channel]) : 'fa-bell' ?>"></i>
            <?= e(ucfirst($n->channel)) ?>
          </span>
        </td>
        <td class="text-sm">
          <?php if ($n->recipient_admin_id && $n->admin_name): ?>
            <i class="fa-solid fa-user-shield" style="color:var(--acc)"></i> <?= e($n->admin_name) ?>
            <div class="tbl-sub"><?= e($n->admin_email ?? '') ?></div>
          <?php elseif ($n->recipient_email): ?>
            <i class="fa-solid fa-envelope" style="color:var(--fg2)"></i> <?= e($n->recipient_email) ?>
          <?php else: ?>
            <span style="color:var(--acc)"><i class="fa-solid fa-users"></i> All Admins</span>
          <?php endif; ?>
        </td>
        <td>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action"   value="toggle_notification">
            <input type="hidden" name="notif_id" value="<?= $n->id ?>">
            <button type="submit" class="en-toggle" title="Click to toggle">
              <?php if ($n->is_active): ?>
                <span class="on"><i class="fa-solid fa-toggle-on" style="font-size:22px"></i></span>
              <?php else: ?>
                <span class="off"><i class="fa-solid fa-toggle-off" style="font-size:22px"></i></span>
              <?php endif; ?>
            </button>
          </form>
        </td>
        <td class="text-sm text-muted">
          <?php if ($n->last_triggered_at): ?>
            <?= ago($n->last_triggered_at) ?>
            <div class="tbl-sub"><?= date('d M Y H:i', strtotime($n->last_triggered_at)) ?></div>
          <?php else: ?>
            <span class="text-muted">Never</span>
          <?php endif; ?>
        </td>
        <td style="white-space:nowrap">
          <button class="btn btn-sm btn-outline"
                  onclick="openEnModal(<?= htmlspecialchars(json_encode([
                      'id'                 => $n->id,
                      'event_type'         => $n->event_type,
                      'description'        => $n->description,
                      'channel'            => $n->channel,
                      'recipient_admin_id' => $n->recipient_admin_id,
                      'recipient_email'    => $n->recipient_email,
                      'is_active'          => $n->is_active,
                  ]), ENT_QUOTES) ?>)">
            <i class="fa-solid fa-pen"></i>
          </button>
          <form method="post" style="display:inline"
                onsubmit="return confirm('Delete this notification rule permanently?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action"   value="delete_notification">
            <input type="hidden" name="notif_id" value="<?= $n->id ?>">
            <button class="btn btn-sm btn-danger"><i class="fa-solid fa-trash"></i></button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<!-- ── Quick Subscribe ────────────────────────────────────────────────────────── -->
<div class="card" style="margin-top:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-bolt" style="color:var(--yellow)"></i> Quick Subscribe</h2>
    <span style="font-size:12px;color:var(--muted)">Instantly enable common event alerts for an email address</span>
  </div>
  <div style="padding:18px">
    <p style="font-size:13px;color:var(--fg2);margin:0 0 14px">
      Select the events you want to monitor, enter an email address, choose a channel, and click <strong>Subscribe</strong>.
      Existing active rules for the same event + email are skipped automatically.
    </p>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="quick_subscribe">

      <div class="qs-grid" style="margin-bottom:16px">
        <?php foreach ($eventTypes as $key => $label): ?>
        <label class="qs-item">
          <input type="checkbox" name="quick_events[]" value="<?= e($key) ?>">
          <span><?= e($label) ?></span>
        </label>
        <?php endforeach; ?>
      </div>

      <div style="display:flex;gap:6px;margin-bottom:8px">
        <button type="button" class="btn btn-sm btn-outline" onclick="qsToggleAll(true)">
          <i class="fa-solid fa-check-double"></i> Select All
        </button>
        <button type="button" class="btn btn-sm btn-outline" onclick="qsToggleAll(false)">
          <i class="fa-solid fa-xmark"></i> Clear
        </button>
      </div>

      <div class="form-row" style="margin-top:14px;align-items:flex-end">
        <div class="form-group" style="flex:1">
          <label class="form-label">Email Address <span style="color:var(--red)">*</span></label>
          <input type="email" name="quick_email" class="form-control"
                 value="<?= e($admin->email ?? '') ?>"
                 placeholder="admin@example.com" required>
        </div>
        <div class="form-group" style="width:160px">
          <label class="form-label">Channel</label>
          <select name="quick_channel" class="form-control">
            <?php foreach ($channels as $val => $lbl): ?>
            <option value="<?= e($val) ?>"><?= e($lbl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group" style="padding-bottom:1px">
          <button type="submit" class="btn btn-primary"
                  onclick="return document.querySelectorAll('.qs-item input:checked').length>0||alert('Select at least one event.')||false">
            <i class="fa-solid fa-bolt"></i> Subscribe
          </button>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- ── Add / Edit Modal ───────────────────────────────────────────────────────── -->
<div id="modal-en" class="modal-overlay">
  <div class="modal" style="max-width:540px">
    <div class="modal-header">
      <h3 id="en-modal-title"><i class="fa-solid fa-bell"></i> Add Notification Rule</h3>
      <button class="modal-close" onclick="closeModal('modal-en')">&#x2715;</button>
    </div>
    <form method="POST" id="form-en">
      <?= csrf_field() ?>
      <input type="hidden" name="action"   value="save_notification">
      <input type="hidden" name="notif_id" id="en-notif-id" value="0">

      <div class="form-group">
        <label class="form-label">Event Type <span style="color:var(--red)">*</span></label>
        <select name="event_type" id="en-event-type" class="form-control" required>
          <option value="">— Select event —</option>
          <?php foreach ($eventTypes as $key => $label): ?>
          <option value="<?= e($key) ?>"><?= e($label) ?> <span style="opacity:.6">(<?= e($key) ?>)</span></option>
          <?php endforeach; ?>
          <option value="__custom__">Custom event type…</option>
        </select>
        <input type="text" id="en-event-custom" name="_custom_event" class="form-control"
               placeholder="e.g. account_suspended" style="display:none;margin-top:6px"
               oninput="document.getElementById('en-event-type').value=this.value">
      </div>

      <div class="form-group">
        <label class="form-label">Description</label>
        <input type="text" name="description" id="en-description" class="form-control"
               placeholder="e.g. Notify compliance team on large withdrawals" maxlength="255">
      </div>

      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Channel <span style="color:var(--red)">*</span></label>
          <select name="channel" id="en-channel" class="form-control" required onchange="enToggleEmail()">
            <?php foreach ($channels as $val => $lbl): ?>
            <option value="<?= e($val) ?>"><?= e($lbl) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Active</label>
          <label style="display:flex;align-items:center;gap:8px;margin-top:8px;cursor:pointer">
            <input type="checkbox" name="is_active" id="en-is-active" value="1" checked style="width:16px;height:16px;cursor:pointer">
            <span style="font-size:13px">Enable this rule</span>
          </label>
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">Recipient Admin <small style="color:var(--muted)">(leave empty = all admins)</small></label>
        <select name="recipient_admin_id" id="en-admin-id" class="form-control">
          <option value="">— All Admins —</option>
          <?php foreach ($admins as $a): ?>
          <option value="<?= $a->id ?>"><?= e($a->name) ?> — <?= e($a->email) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="form-group" id="en-email-group">
        <label class="form-label">Recipient Email <small style="color:var(--muted)">(required for email channel; overrides admin selection)</small></label>
        <input type="email" name="recipient_email" id="en-recipient-email" class="form-control"
               placeholder="alerts@example.com">
      </div>

      <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:14px">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-en')">Cancel</button>
        <button type="submit" class="btn btn-primary" id="en-submit-btn">
          <i class="fa-solid fa-save"></i> Save Rule
        </button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }

// Open the Add/Edit modal and optionally pre-fill
function openEnModal(data) {
  var modal = document.getElementById('modal-en');
  var title = document.getElementById('en-modal-title');

  if (data) {
    title.innerHTML = '<i class="fa-solid fa-pen"></i> Edit Notification Rule';
    document.getElementById('en-notif-id').value            = data.id || 0;
    document.getElementById('en-event-type').value          = data.event_type || '';
    document.getElementById('en-description').value         = data.description || '';
    document.getElementById('en-channel').value             = data.channel || 'email';
    document.getElementById('en-admin-id').value            = data.recipient_admin_id || '';
    document.getElementById('en-recipient-email').value     = data.recipient_email || '';
    document.getElementById('en-is-active').checked         = !!parseInt(data.is_active);
    document.getElementById('en-submit-btn').innerHTML      = '<i class="fa-solid fa-save"></i> Update Rule';
  } else {
    title.innerHTML = '<i class="fa-solid fa-bell"></i> Add Notification Rule';
    document.getElementById('en-notif-id').value            = '0';
    document.getElementById('en-event-type').value          = '';
    document.getElementById('en-description').value         = '';
    document.getElementById('en-channel').value             = 'email';
    document.getElementById('en-admin-id').value            = '';
    document.getElementById('en-recipient-email').value     = '';
    document.getElementById('en-is-active').checked         = true;
    document.getElementById('en-submit-btn').innerHTML      = '<i class="fa-solid fa-save"></i> Save Rule';
  }

  enToggleEmail();
  modal.classList.add('open');
}

// Show/hide email field based on channel
function enToggleEmail() {
  var ch    = document.getElementById('en-channel').value;
  var grp   = document.getElementById('en-email-group');
  var input = document.getElementById('en-recipient-email');
  if (ch === 'email') {
    grp.style.display = '';
    input.required = false; // still optional — admin selection is alternative
  } else {
    grp.style.display = 'none';
    input.required = false;
  }
}

// Custom event type toggling
document.getElementById('en-event-type').addEventListener('change', function() {
  var custom = document.getElementById('en-event-custom');
  if (this.value === '__custom__') {
    custom.style.display = '';
    custom.required = true;
    custom.focus();
  } else {
    custom.style.display = 'none';
    custom.required = false;
    custom.value = '';
  }
});

// Quick subscribe: select/deselect all
function qsToggleAll(state) {
  document.querySelectorAll('.qs-item input[type=checkbox]').forEach(function(c) {
    c.checked = state;
  });
}

// Auto-open edit modal if ?edit= is present
<?php if ($editNotif): ?>
document.addEventListener('DOMContentLoaded', function() {
  openEnModal(<?= json_encode([
    'id'                 => $editNotif->id,
    'event_type'         => $editNotif->event_type,
    'description'        => $editNotif->description,
    'channel'            => $editNotif->channel,
    'recipient_admin_id' => $editNotif->recipient_admin_id,
    'recipient_email'    => $editNotif->recipient_email,
    'is_active'          => $editNotif->is_active,
  ]) ?>);
});
<?php endif; ?>

// Run once on load
document.addEventListener('DOMContentLoaded', enToggleEmail);
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
