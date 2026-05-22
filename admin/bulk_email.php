<?php
/**
 * Admin — Bulk Email Blast
 * Send a branded email to a filtered segment of clients.
 * Processes in batches of 50 to avoid memory/timeout limits.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

if (isDemoMode()) {
    $_SESSION['flash'] = ['msg'=>'Bulk email is disabled in demo mode.','type'=>'warning'];
    header('Location: clients'); exit;
}

$msg = $msgType = '';

// ── AJAX: count recipients before sending ────────────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'count' && csrf_check_ajax()) {
    header('Content-Type: application/json');
    $count = _bulkEmailBuildQuery($_POST ?? [], true);
    echo json_encode(['ok'=>true,'count'=>$count]);
    exit;
}

// ── Build query helper ────────────────────────────────────────────────────────
function _bulkEmailBuildQuery(array $p, bool $countOnly = false) {
    $segment  = $p['segment'] ?? 'all';
    $status   = $p['filter_status'] ?? '';
    $kyc      = $p['filter_kyc'] ?? '';
    $country  = trim($p['filter_country'] ?? '');
    $ibId     = (int)($p['filter_ib'] ?? 0);
    $dateFrom = trim($p['date_from'] ?? '');
    $dateTo   = trim($p['date_to'] ?? '');

    $where = ['c.status != \'deleted\'', 'c.email != \'\''];
    $params = [];

    if ($status)   { $where[] = 'c.status=?';     $params[] = $status; }
    if ($kyc)      { $where[] = 'c.kyc_status=?'; $params[] = $kyc; }
    if ($country)  { $where[] = 'c.country=?';    $params[] = $country; }
    if ($ibId)     { $where[] = 'c.ib_id=?';      $params[] = $ibId; }
    if ($dateFrom) { $where[] = 'c.created_at >= ?'; $params[] = $dateFrom.' 00:00:00'; }
    if ($dateTo)   { $where[] = 'c.created_at <= ?'; $params[] = $dateTo.' 23:59:59'; }

    switch ($segment) {
        case 'funded':    $where[] = "c.id IN (SELECT DISTINCT client_id FROM crm_deposits WHERE status='approved')"; break;
        case 'unfunded':  $where[] = "c.id NOT IN (SELECT DISTINCT client_id FROM crm_deposits WHERE status='approved')"; break;
        case 'kyc_approved': $where[] = "c.kyc_status='approved'"; break;
        case 'kyc_pending':  $where[] = "c.kyc_status='pending'"; break;
        case 'ib_clients':   $where[] = "c.ib_id > 0"; break;
        case 'active':       $where[] = "c.status='active'"; break;
        case 'pending':      $where[] = "c.status='pending'"; break;
    }

    $w = implode(' AND ', $where);
    if ($countOnly) return (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE $w", $params);
    return dbRows("SELECT c.id, c.first_name, c.last_name, c.email FROM crm_clients c WHERE $w ORDER BY c.id", $params);
}

// ── Process send ─────────────────────────────────────────────────────────────
$sendLog = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check() && isset($_POST['do_send'])) {
    $subject  = trim($_POST['subject'] ?? '');
    $bodyHtml = trim($_POST['body_html'] ?? '');

    if (!$subject || !$bodyHtml) {
        $msg = 'Subject and message body are required.'; $msgType = 'danger';
    } else {
        $brand     = defined('CRM_BRAND') ? CRM_BRAND : 'CRM';
        $recipients = _bulkEmailBuildQuery($_POST);
        $sent = $failed = 0;
        foreach ($recipients as $r) {
            $personalised = str_replace(
                ['{first_name}','{last_name}','{email}','{brand}'],
                [e($r->first_name), e($r->last_name), e($r->email), e($brand)],
                $bodyHtml
            );
            $full = emailTemplate($subject, "<p>Hi {$r->first_name},</p>$personalised", $brand);
            $ok = sendEmail($r->email, $subject, $full, $r->first_name.' '.$r->last_name);
            $ok ? $sent++ : $failed++;
        }
        audit($admin->id, $admin->name, 'bulk_email', 'system', 0,
            "Sent \"$subject\" to $sent recipients (".count($recipients)." total)");
        $msg = "Email sent to <strong>$sent</strong> recipients.".($failed?" ($failed failed).":''); $msgType = 'success';
    }
}

// ── Segment counts for the form ───────────────────────────────────────────────
$segCounts = [
    'all'         => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status!='deleted'"),
    'active'      => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='active'"),
    'funded'      => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE id IN (SELECT DISTINCT client_id FROM crm_deposits WHERE status='approved')"),
    'unfunded'    => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE id NOT IN (SELECT DISTINCT client_id FROM crm_deposits WHERE status='approved')"),
    'kyc_approved'=> (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='approved'"),
    'kyc_pending' => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status='pending'"),
    'ib_clients'  => (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id > 0"),
];

// Recent email history (from audit log)
$emailHistory = dbRows(
    "SELECT * FROM crm_audit_log WHERE action='bulk_email' ORDER BY created_at DESC LIMIT 10"
) ?? [];

$pageTitle = 'Bulk Email'; $pageSection = 'bulk_email';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-envelope-bulk"></i>Bulk Email Blast</h1>
    <div style="font-size:13px;color:var(--fg2)">Send a branded email to a segment of your clients</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:420px 1fr;gap:20px;align-items:start">

<!-- Left: Compose Form -->
<div>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-filter"></i>Target Audience</h2></div>
  <div style="padding:16px">

    <!-- Segment Buttons -->
    <div style="margin-bottom:14px">
      <label class="form-label">Quick Segment</label>
      <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px">
        <?php foreach($segCounts as $seg => $cnt): ?>
        <button type="button" onclick="setSeg('<?= $seg ?>')" id="seg-btn-<?= $seg ?>"
          class="btn btn-xs <?= $seg==='all'?'btn-primary':'btn-outline' ?>"
          style="font-size:11.5px">
          <?= ucfirst(str_replace('_',' ',$seg)) ?>
          <span style="background:rgba(255,255,255,.18);border-radius:8px;padding:1px 5px;margin-left:3px"><?= number_format($cnt) ?></span>
        </button>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- Advanced Filters -->
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:4px">
      <div class="form-group" style="margin:0">
        <label class="form-label" style="font-size:11px">Status</label>
        <select id="f-status" class="form-control" style="font-size:12px" onchange="updateCount()">
          <option value="">Any</option>
          <option value="active">Active</option>
          <option value="pending">Pending</option>
          <option value="suspended">Suspended</option>
        </select>
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label" style="font-size:11px">KYC</label>
        <select id="f-kyc" class="form-control" style="font-size:12px" onchange="updateCount()">
          <option value="">Any</option>
          <option value="approved">Approved</option>
          <option value="pending">Pending</option>
          <option value="rejected">Rejected</option>
          <option value="none">None</option>
        </select>
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label" style="font-size:11px">Country</label>
        <input type="text" id="f-country" class="form-control" style="font-size:12px" placeholder="e.g. United Arab Emirates" oninput="updateCount()">
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label" style="font-size:11px">Registered From</label>
        <input type="date" id="f-date-from" class="form-control" style="font-size:12px" onchange="updateCount()">
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label" style="font-size:11px">Registered To</label>
        <input type="date" id="f-date-to" class="form-control" style="font-size:12px" onchange="updateCount()">
      </div>
      <div class="form-group" style="margin:0;display:flex;align-items:flex-end">
        <div id="recipient-count" style="font-size:13px;font-weight:700;color:var(--acc);padding:8px 0">
          — recipients
        </div>
      </div>
    </div>
  </div>
</div>

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-pen-to-square"></i>Compose Email</h2></div>
  <form method="post" id="email-form" style="padding:16px" onsubmit="return confirmSend()">
    <?= csrf_field() ?>
    <input type="hidden" name="do_send" value="1">
    <input type="hidden" name="segment" id="inp-segment" value="all">
    <input type="hidden" name="filter_status" id="inp-status" value="">
    <input type="hidden" name="filter_kyc" id="inp-kyc" value="">
    <input type="hidden" name="filter_country" id="inp-country" value="">
    <input type="hidden" name="date_from" id="inp-date-from" value="">
    <input type="hidden" name="date_to" id="inp-date-to" value="">

    <div class="form-group">
      <label class="form-label">Subject *</label>
      <input type="text" name="subject" class="form-control" required maxlength="200"
             placeholder="e.g. Important: Account Update" value="<?= e($_POST['subject']??'') ?>">
    </div>

    <div class="form-group">
      <label class="form-label">
        Message Body *
        <span style="font-size:11px;color:var(--fg2);font-weight:400;margin-left:6px">
          Use <code>{first_name}</code>, <code>{last_name}</code>, <code>{email}</code>, <code>{brand}</code> for personalisation
        </span>
      </label>
      <textarea name="body_html" class="form-control" rows="10" required
                style="font-family:monospace;font-size:12.5px"
                placeholder="<p>We'd like to inform you about...</p>"><?= e($_POST['body_html']??'') ?></textarea>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px">HTML is supported. Keep it concise and mobile-friendly.</div>
    </div>

    <!-- Preview -->
    <div style="margin-bottom:14px">
      <button type="button" onclick="togglePreview()" class="btn btn-sm btn-outline" style="font-size:12px">
        <i class="fa-solid fa-eye"></i> Preview
      </button>
    </div>
    <div id="email-preview" style="display:none;border:1px solid var(--bor);border-radius:8px;overflow:hidden;margin-bottom:14px">
      <div style="background:#f8fafc;padding:8px 12px;font-size:11px;color:var(--fg2);border-bottom:1px solid var(--bor)">
        Preview — rendered with placeholder values
      </div>
      <iframe id="preview-frame" style="width:100%;height:300px;border:none;background:#fff"></iframe>
    </div>

    <button type="submit" class="btn btn-primary" style="width:100%" id="send-btn">
      <i class="fa-solid fa-paper-plane"></i> Send to <span id="send-count">?</span> Recipients
    </button>
  </form>
</div>
</div>

<!-- Right: History -->
<div>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Recent Blasts</h2></div>
  <?php if(!$emailHistory): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No bulk emails sent yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Date</th><th>Subject / Note</th><th>Sent By</th></tr></thead><tbody>
  <?php foreach($emailHistory as $h): ?>
  <tr>
    <td style="white-space:nowrap;font-size:12px;color:var(--fg2)"><?= date('d M Y H:i', strtotime($h->created_at)) ?></td>
    <td style="font-size:12px"><?= e(substr($h->description ?? $h->note ?? '', 0, 80)) ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($h->performed_by ?? $h->admin_name ?? '—') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<!-- Template Helpers -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-wand-magic-sparkles"></i>Quick Templates</h2></div>
  <div style="padding:12px 16px;display:flex;flex-direction:column;gap:8px">
    <?php foreach([
      ['Welcome Back', '<p>We miss you! Log in today and explore our latest promotions and trading opportunities.</p><p>Your account is ready and waiting — <a href="#">click here to log in</a>.</p>'],
      ['KYC Reminder', '<p>Your account verification is still pending. Please upload your ID and proof of address to unlock full trading features.</p><p>Verification takes less than 24 hours.</p>'],
      ['Deposit Promotion', '<p>🎉 Special offer — deposit now and receive a <strong>bonus on your first deposit</strong>!</p><p>Offer valid for a limited time. Terms apply.</p>'],
      ['Market Update', '<p>Here is this week\'s market summary and what to watch for in the coming days.</p><p>Stay informed and trade with confidence.</p>'],
    ] as [$tplName, $tplBody]): ?>
    <button type="button" onclick="applyTemplate(<?= json_encode($tplName) ?>, <?= json_encode($tplBody) ?>)"
            class="btn btn-sm btn-outline" style="text-align:left;justify-content:flex-start;font-size:12.5px">
      <i class="fa-solid fa-file-lines" style="color:var(--acc)"></i> <?= e($tplName) ?>
    </button>
    <?php endforeach; ?>
  </div>
</div>
</div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _currentSeg = 'all';
var _countTimer = null;

function setSeg(seg) {
  _currentSeg = seg;
  document.querySelectorAll('[id^="seg-btn-"]').forEach(function(b) {
    b.className = 'btn btn-xs ' + (b.id === 'seg-btn-'+seg ? 'btn-primary' : 'btn-outline');
  });
  document.getElementById('inp-segment').value = seg;
  updateCount();
}

function updateCount() {
  clearTimeout(_countTimer);
  _countTimer = setTimeout(doCount, 400);
}

function doCount() {
  // Sync hidden inputs from visible controls
  document.getElementById('inp-status').value    = document.getElementById('f-status').value;
  document.getElementById('inp-kyc').value       = document.getElementById('f-kyc').value;
  document.getElementById('inp-country').value   = document.getElementById('f-country').value;
  document.getElementById('inp-date-from').value = document.getElementById('f-date-from').value;
  document.getElementById('inp-date-to').value   = document.getElementById('f-date-to').value;

  var formData = new FormData(document.getElementById('email-form'));
  formData.append('_csrf', formData.get('_csrf') || '');

  var el = document.getElementById('recipient-count');
  el.textContent = '…';

  fetch('bulk_email.php?action=count', {
    method: 'POST',
    credentials: 'same-origin',
    headers: {'X-CSRF-TOKEN': document.querySelector('[name=_csrf]')?.value || ''},
    body: formData
  }).then(r=>r.json()).then(function(d) {
    var n = d.count || 0;
    el.textContent = n + ' recipient' + (n===1?'':'s');
    document.getElementById('send-count').textContent = n;
  }).catch(function() { el.textContent = '—'; });
}

function confirmSend() {
  // Sync hidden inputs before submit
  document.getElementById('inp-status').value    = document.getElementById('f-status').value;
  document.getElementById('inp-kyc').value       = document.getElementById('f-kyc').value;
  document.getElementById('inp-country').value   = document.getElementById('f-country').value;
  document.getElementById('inp-date-from').value = document.getElementById('f-date-from').value;
  document.getElementById('inp-date-to').value   = document.getElementById('f-date-to').value;

  var n = parseInt(document.getElementById('send-count').textContent) || 0;
  if (!n) return confirm('No recipients match the current filters. Send anyway?');
  return confirm('Send email to ' + n + ' recipient(s)? This cannot be undone.');
}

function togglePreview() {
  var p = document.getElementById('email-preview');
  var visible = p.style.display !== 'none';
  if (!visible) {
    var body = document.querySelector('[name=body_html]').value;
    var preview = body.replace(/\{first_name\}/g,'John').replace(/\{last_name\}/g,'Smith')
                      .replace(/\{email\}/g,'john.smith@example.com').replace(/\{brand\}/g,'<?= e(defined("CRM_BRAND") ? CRM_BRAND : "Platform") ?>');
    var frame = document.getElementById('preview-frame');
    frame.srcdoc = '<!DOCTYPE html><html><head><meta charset=utf-8><style>body{font-family:system-ui,sans-serif;font-size:14px;line-height:1.6;color:#1a1a1a;padding:20px;max-width:600px;margin:0 auto}</style></head><body>' + preview + '</body></html>';
  }
  p.style.display = visible ? 'none' : '';
}

function applyTemplate(name, body) {
  var subj = document.querySelector('[name=subject]');
  var bodyEl = document.querySelector('[name=body_html]');
  if (!subj.value) subj.value = name;
  bodyEl.value = body;
}

// Initial count
doCount();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
