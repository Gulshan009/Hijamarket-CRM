<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Email Campaigns';
$pageSection = 'email_campaigns';

$msg = $msgType = '';

// ── Actions ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create_campaign') {
        $name    = trim($_POST['name'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $body    = trim($_POST['body_html'] ?? '');
        $sched   = trim($_POST['scheduled_at'] ?? '') ?: null;

        // Build segment JSON from filter fields
        $segment = array_filter([
            'country'     => trim($_POST['seg_country'] ?? ''),
            'kyc_status'  => trim($_POST['seg_kyc'] ?? ''),
            'min_deposit' => (float)($_POST['seg_min_deposit'] ?? 0) > 0 ? (float)$_POST['seg_min_deposit'] : null,
            'max_deposit' => (float)($_POST['seg_max_deposit'] ?? 0) > 0 ? (float)$_POST['seg_max_deposit'] : null,
            'status'      => trim($_POST['seg_status'] ?? ''),
            'no_deposit_days' => (int)($_POST['seg_no_deposit_days'] ?? 0) > 0 ? (int)$_POST['seg_no_deposit_days'] : null,
        ]);

        if ($name && $subject && $body) {
            $id = dbExec("INSERT INTO crm_campaigns (name,subject,body_html,segment_json,scheduled_at,status,created_by)
                VALUES (?,?,?,?,?,?,?)",
                [$name, $subject, $body, $segment ? json_encode($segment) : null,
                 $sched, $sched ? 'scheduled' : 'draft', $admin->id]);
            audit($admin->id, $admin->name, 'CAMPAIGN_CREATED', 'campaign', $id, $name);
            $_SESSION['flash'] = ['msg' => "Campaign '$name' created.", 'type' => 'success'];
            header('Location: email_campaigns'); exit;
        }
        $msg = 'Name, subject and body are required.'; $msgType = 'danger';

    } elseif ($act === 'delete_campaign') {
        $cid = (int)($_POST['campaign_id'] ?? 0);
        $c   = dbRow("SELECT name FROM crm_campaigns WHERE id=?", [$cid]);
        if ($c) {
            dbAffect("DELETE FROM crm_campaign_recipients WHERE campaign_id=?", [$cid]);
            dbAffect("DELETE FROM crm_campaigns WHERE id=?", [$cid]);
            $_SESSION['flash'] = ['msg' => "Campaign deleted.", 'type' => 'warning'];
        }
        header('Location: email_campaigns'); exit;

    } elseif ($act === 'send_now') {
        $cid = (int)($_POST['campaign_id'] ?? 0);
        header('Location: ajax_campaign_send?id='.$cid.'&_csrf='.csrf_token()); exit;

    } elseif ($act === 'preview_count') {
        // AJAX: count recipients for current segment filters
        header('Content-Type: application/json');
        $seg = [
            'country'     => trim($_POST['seg_country'] ?? ''),
            'kyc_status'  => trim($_POST['seg_kyc'] ?? ''),
            'min_deposit' => (float)($_POST['seg_min_deposit'] ?? 0),
            'max_deposit' => (float)($_POST['seg_max_deposit'] ?? 0),
            'status'      => trim($_POST['seg_status'] ?? ''),
        ];
        $cnt = countSegmentRecipients($seg);
        echo json_encode(['count' => $cnt]);
        exit;
    }
}

function countSegmentRecipients(array $seg): int {
    $w = ["c.status='active'"]; $p = [];
    if (!empty($seg['country']))    { $w[] = "c.country=?"; $p[] = $seg['country']; }
    if (!empty($seg['kyc_status'])) { $w[] = "c.kyc_status=?"; $p[] = $seg['kyc_status']; }
    if (!empty($seg['status']))     { $w[] = "c.status=?"; $p[] = $seg['status']; }
    if (!empty($seg['min_deposit'])) {
        $w[] = "(SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=c.id AND status='approved') >= ?";
        $p[] = $seg['min_deposit'];
    }
    if (!empty($seg['max_deposit'])) {
        $w[] = "(SELECT COALESCE(SUM(amount),0) FROM crm_deposits WHERE client_id=c.id AND status='approved') <= ?";
        $p[] = $seg['max_deposit'];
    }
    return (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE ".implode(' AND ',$w), $p);
}

// ── List campaigns ─────────────────────────────────────────────────────────
$campaigns = dbRows("SELECT c.*, a.name AS creator_name FROM crm_campaigns c LEFT JOIN crm_admins a ON a.id=c.created_by ORDER BY c.created_at DESC LIMIT 50");

$statusColors = ['draft'=>'badge-secondary','scheduled'=>'badge-info','sending'=>'badge-orange','sent'=>'badge-green','cancelled'=>'badge-red'];

// Countries and segments for filters
$countries = dbRows("SELECT DISTINCT country FROM crm_clients WHERE country != '' ORDER BY country LIMIT 200");

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-envelope-open-text"></i> Email Campaigns</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Campaigns</div>
  </div>
  <button class="btn btn-primary" onclick="openModal('modal-new-campaign')">
    <i class="fa-solid fa-plus"></i> New Campaign
  </button>
</div>

<?php if ($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<!-- Campaign cards -->
<?php if (!$campaigns): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-envelope"></i><h3>No campaigns yet</h3><p>Create your first email campaign to reach your clients.</p></div></div>
<?php endif; ?>

<div class="grid-2" style="align-items:start">
<?php foreach ($campaigns as $c):
  $seg = $c->segment_json ? json_decode($c->segment_json, true) : [];
  $openRate = $c->total_sent > 0 ? round($c->total_opened / $c->total_sent * 100, 1) : 0;
?>
<div class="card">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px">
    <div>
      <div style="font-weight:700;font-size:15px"><?= e($c->name) ?></div>
      <div style="font-size:12px;color:var(--fg2);margin-top:2px"><?= e($c->subject) ?></div>
    </div>
    <span class="badge <?= $statusColors[$c->status] ?? 'badge-secondary' ?>"><?= ucfirst($c->status) ?></span>
  </div>

  <?php if ($c->status === 'sent'): ?>
  <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:14px">
    <div style="text-align:center;padding:10px;background:var(--inp);border-radius:8px;border:1px solid var(--bor)">
      <div style="font-size:18px;font-weight:800;color:var(--acc)"><?= number_format((int)$c->total_sent) ?></div>
      <div style="font-size:10px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Sent</div>
    </div>
    <div style="text-align:center;padding:10px;background:var(--inp);border-radius:8px;border:1px solid var(--bor)">
      <div style="font-size:18px;font-weight:800;color:var(--green)"><?= $openRate ?>%</div>
      <div style="font-size:10px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Open Rate</div>
    </div>
    <div style="text-align:center;padding:10px;background:var(--inp);border-radius:8px;border:1px solid var(--bor)">
      <div style="font-size:18px;font-weight:800;color:var(--sky)"><?= number_format((int)$c->total_clicked) ?></div>
      <div style="font-size:10px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Clicked</div>
    </div>
  </div>
  <?php endif; ?>

  <?php if ($seg): ?>
  <div style="margin-bottom:12px;display:flex;flex-wrap:wrap;gap:6px">
    <span style="font-size:10px;color:var(--fg2);font-weight:700;text-transform:uppercase">Segment:</span>
    <?php foreach($seg as $k=>$v): if(!$v) continue; ?>
    <span class="badge badge-info badge-nd" style="font-size:10px"><?= e(str_replace('_',' ',$k)).': '.e($v) ?></span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <div style="font-size:11px;color:var(--fg2);margin-bottom:12px">
    Created by <?= e($c->creator_name ?? 'Admin') ?> · <?= ago($c->created_at) ?>
    <?php if ($c->scheduled_at): ?> · Scheduled: <?= date('d M Y H:i', strtotime($c->scheduled_at)) ?><?php endif; ?>
    <?php if ($c->sent_at): ?> · Sent: <?= date('d M Y H:i', strtotime($c->sent_at)) ?><?php endif; ?>
  </div>

  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if (in_array($c->status, ['draft','scheduled'])): ?>
    <form method="POST" onsubmit="return confirm('Send this campaign NOW to all matching recipients?')">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="send_now">
      <input type="hidden" name="campaign_id" value="<?= $c->id ?>">
      <button class="btn btn-primary btn-sm"><i class="fa-solid fa-paper-plane"></i> Send Now</button>
    </form>
    <?php endif; ?>
    <button class="btn btn-outline btn-sm" onclick="previewCampaign(<?= $c->id ?>, <?= htmlspecialchars(json_encode($c->subject)) ?>, <?= htmlspecialchars(json_encode($c->body_html)) ?>)">
      <i class="fa-solid fa-eye"></i> Preview
    </button>
    <?php if ($c->status === 'draft'): ?>
    <form method="POST" onsubmit="return confirm('Delete this campaign?')">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="delete_campaign">
      <input type="hidden" name="campaign_id" value="<?= $c->id ?>">
      <button class="btn btn-danger btn-sm"><i class="fa-solid fa-trash"></i></button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>
</div>

<!-- New Campaign Modal -->
<div class="modal-overlay" id="modal-new-campaign">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3><i class="fa-solid fa-envelope-open-text"></i> New Email Campaign</h3>
      <button class="modal-close">&times;</button>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_campaign">
      <div class="form-row">
        <div class="form-group">
          <label>Campaign Name *</label>
          <input type="text" name="name" class="form-control" placeholder="e.g. June Welcome Back Campaign" required>
        </div>
        <div class="form-group">
          <label>Email Subject *</label>
          <input type="text" name="subject" class="form-control" placeholder="e.g. We miss you! Come back and trade today" required>
        </div>
      </div>

      <div style="margin-bottom:20px">
        <label style="font-size:11px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:10px">
          Audience Segment <span style="font-weight:400;color:var(--muted)">(leave blank = all active clients)</span>
        </label>
        <div class="form-row cols4" style="background:var(--inp);border:1px solid var(--bor);border-radius:8px;padding:14px">
          <div class="form-group" style="margin:0">
            <label>Country</label>
            <select name="seg_country" class="form-control">
              <option value="">Any</option>
              <?php foreach($countries as $co): ?><option><?= e($co->country) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="form-group" style="margin:0">
            <label>KYC Status</label>
            <select name="seg_kyc" class="form-control">
              <option value="">Any</option>
              <option value="none">Not Started</option>
              <option value="pending">Pending</option>
              <option value="approved">Approved</option>
              <option value="rejected">Rejected</option>
            </select>
          </div>
          <div class="form-group" style="margin:0">
            <label>Min Total Deposit ($)</label>
            <input type="number" name="seg_min_deposit" class="form-control" placeholder="0" min="0" step="1">
          </div>
          <div class="form-group" style="margin:0">
            <label>Max Total Deposit ($)</label>
            <input type="number" name="seg_max_deposit" class="form-control" placeholder="Unlimited" min="0" step="1">
          </div>
        </div>
        <div style="margin-top:8px;text-align:right">
          <span id="recipientCount" style="font-size:12px;color:var(--fg2)">— recipients</span>
          <button type="button" onclick="previewCount()" class="btn btn-outline btn-xs" style="margin-left:8px">
            <i class="fa-solid fa-users"></i> Count Recipients
          </button>
        </div>
      </div>

      <div class="form-group">
        <label>Email Body (HTML) *</label>
        <textarea name="body_html" class="form-control" rows="12" placeholder="Write HTML email content here. Use {{first_name}}, {{email}}, {{brand_name}} as placeholders." required></textarea>
        <div class="form-hint">Supports HTML. Variables: <code>{{first_name}}</code> <code>{{last_name}}</code> <code>{{email}}</code> <code>{{brand_name}}</code></div>
      </div>

      <div class="form-group">
        <label>Schedule (optional — leave blank to save as draft)</label>
        <input type="datetime-local" name="scheduled_at" class="form-control" style="max-width:300px">
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-new-campaign')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Campaign</button>
      </div>
    </form>
  </div>
</div>

<!-- Preview Modal -->
<div class="modal-overlay" id="modal-preview">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3><i class="fa-solid fa-eye"></i> Email Preview</h3>
      <button class="modal-close">&times;</button>
    </div>
    <div id="previewSubject" style="font-weight:700;padding:0 0 12px;border-bottom:1px solid var(--bor);margin-bottom:16px;font-size:15px"></div>
    <iframe id="previewFrame" style="width:100%;min-height:420px;border:1px solid var(--bor);border-radius:8px"></iframe>
  </div>
</div>

<script>
function previewCount() {
  const form = document.querySelector('#modal-new-campaign form');
  const fd = new FormData(form);
  fd.set('action','preview_count');
  fd.set('_csrf', '<?= csrf_token() ?>');
  fetch('email_campaigns',{method:'POST',body:fd})
    .then(r=>r.json())
    .then(d=>{ document.getElementById('recipientCount').textContent = d.count.toLocaleString() + ' recipients'; });
}
function previewCampaign(id, subject, body) {
  document.getElementById('previewSubject').textContent = subject;
  const frame = document.getElementById('previewFrame');
  frame.srcdoc = body;
  openModal('modal-preview');
}
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
