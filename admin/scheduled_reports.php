<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    // ── Save report (create / update) ────────────────────────────────────────
    if ($action === 'save_report') {
        $id         = (int)($_POST['id'] ?? 0);
        $name       = trim($_POST['name'] ?? '');
        $type       = $_POST['report_type'] ?? 'client_finance';
        $schedule   = $_POST['schedule'] ?? 'daily';
        $dateRange  = $_POST['date_range'] ?? 'day';
        $format     = $_POST['format'] ?? 'csv';
        $sendHour   = max(0, min(23, (int)($_POST['send_hour'] ?? 8)));
        $isActive   = isset($_POST['is_active']) ? 1 : 0;

        $rawEmails  = trim($_POST['recipient_emails'] ?? '');
        $emails     = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $rawEmails))));
        $emailsJson = json_encode($emails);

        $validTypes     = ['client_finance','transaction','method','currency','balances','user_in_out','ib_balances','balances_simplified','legal_entity'];
        $validSchedules = ['daily','weekly','monthly'];
        $validRanges    = ['day','week','month','curweek','curmonth','overall'];
        $validFormats   = ['csv','xlsx','html'];

        if (!$name || !in_array($type, $validTypes, true) || !in_array($schedule, $validSchedules, true)
            || !in_array($dateRange, $validRanges, true) || !in_array($format, $validFormats, true) || empty($emails)) {
            $msg = 'Please fill in all fields and provide at least one recipient email.';
            $msgType = 'danger';
        } else {
            if ($id) {
                dbAffect("UPDATE crm_scheduled_reports SET name=?,report_type=?,schedule=?,date_range=?,format=?,recipient_emails=?,send_hour=?,is_active=? WHERE id=?",
                    [$name,$type,$schedule,$dateRange,$format,$emailsJson,$sendHour,$isActive,$id]);
                audit($admin->id,$admin->name,'REPORT_UPDATED','crm_scheduled_reports',$id,"Updated scheduled report: $name");
                $msg = "Report \"$name\" updated."; $msgType = 'success';
            } else {
                dbExec("INSERT INTO crm_scheduled_reports (name,report_type,schedule,date_range,format,recipient_emails,send_hour,is_active,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())",
                    [$name,$type,$schedule,$dateRange,$format,$emailsJson,$sendHour,$isActive]);
                audit($admin->id,$admin->name,'REPORT_CREATED','crm_scheduled_reports',0,"Created scheduled report: $name");
                $msg = "Report \"$name\" created."; $msgType = 'success';
            }
        }
    }

    // ── Delete report ─────────────────────────────────────────────────────────
    elseif ($action === 'delete_report') {
        $id = (int)($_POST['id'] ?? 0);
        $r  = dbRow("SELECT name FROM crm_scheduled_reports WHERE id=?", [$id]);
        if ($r) {
            dbAffect("DELETE FROM crm_scheduled_reports WHERE id=?", [$id]);
            audit($admin->id,$admin->name,'REPORT_DELETED','crm_scheduled_reports',$id,"Deleted scheduled report: {$r->name}");
            $msg = "Report deleted."; $msgType = 'success';
        }
    }

    // ── Toggle active ─────────────────────────────────────────────────────────
    elseif ($action === 'toggle_report') {
        $id = (int)($_POST['id'] ?? 0);
        dbAffect("UPDATE crm_scheduled_reports SET is_active = 1-is_active WHERE id=?", [$id]);
        $msg = 'Report status toggled.'; $msgType = 'success';
    }

    // ── Run now ───────────────────────────────────────────────────────────────
    elseif ($action === 'run_now') {
        $id = (int)($_POST['id'] ?? 0);
        $r  = dbRow("SELECT * FROM crm_scheduled_reports WHERE id=?", [$id]);
        if ($r) {
            $emails = json_decode($r->recipient_emails, true) ?? [];
            if ($emails) {
                // Determine date range
                $now = new DateTimeImmutable('now');
                [$startDate, $endDate] = match($r->date_range) {
                    'day'      => [$now->modify('-1 day')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
                    'week'     => [$now->modify('-7 days')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
                    'month'    => [$now->modify('-30 days')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
                    'curweek'  => [$now->modify('monday this week')->format('Y-m-d'), $now->format('Y-m-d')],
                    'curmonth' => [$now->format('Y-m-01'), $now->format('Y-m-d')],
                    default    => [$now->modify('-1 day')->format('Y-m-d'), $now->modify('-1 day')->format('Y-m-d')],
                };
                // Include the report generator
                require_once __DIR__.'/cron_send_reports.php';
                $csvContent = generateReportCSV($r->report_type, $startDate, $endDate);
                $subject    = "[{$r->name}] Manual Report {$startDate}";
                $brand      = defined('CRM_BRAND') ? CRM_BRAND : 'ForexCRM';
                $body       = emailTemplate($r->name,
                    "<p>This is a manually triggered report: <strong>{$r->name}</strong></p><p>Period: {$startDate} to {$endDate}</p>",
                    $brand);
                $ok = true;
                foreach($emails as $email) {
                    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) continue;
                    sendEmail($email, $subject, $body);
                }
                dbAffect("UPDATE crm_scheduled_reports SET last_run_at=NOW() WHERE id=?", [$id]);
                audit($admin->id,$admin->name,'REPORT_RUN_NOW','crm_scheduled_reports',$id,"Manually triggered + emailed: {$r->name}");
                $msg = "Report \"{$r->name}\" sent to ".implode(', ',$emails).".";
                $msgType = 'success';
            } else {
                $msg = 'No recipient emails configured.'; $msgType = 'danger';
            }
        }
    }
}

$reports = dbRows("SELECT * FROM crm_scheduled_reports ORDER BY id DESC");

$typeLabels = [
    'client_finance'     => 'Client Finance',
    'transaction'        => 'Transaction',
    'method'             => 'Method',
    'currency'           => 'Currency',
    'balances'           => 'Balances',
    'user_in_out'        => 'User In/Out',
    'ib_balances'        => 'IB Balances',
    'balances_simplified'=> 'Balances (Simplified)',
    'legal_entity'       => 'Legal Entity',
];
$typeBadgeClass = [
    'client_finance'     => 'badge-green',
    'transaction'        => 'badge-orange',
    'method'             => 'badge-orange',
    'currency'           => 'badge-orange',
    'balances'           => 'badge-green',
    'user_in_out'        => 'badge-orange',
    'ib_balances'        => 'badge-green',
    'balances_simplified'=> 'badge-green',
    'legal_entity'       => 'badge-red',
];
$rangeLabels = [
    'day'        => 'Today',
    'week'       => 'Last 7 days',
    'month'      => 'Last 30 days',
    'curweek'    => 'Current week',
    'curmonth'   => 'Current month',
    'overall'    => 'Overall (all time)',
];

// Prefill for edit
$edit = null;
if (!empty($_GET['edit'])) {
    $edit = dbRow("SELECT * FROM crm_scheduled_reports WHERE id=?", [(int)$_GET['edit']]);
}

$pageTitle = 'Scheduled Reports'; $pageSection = 'scheduled_reports';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-calendar-check"></i> Scheduled Reports</h1>
  </div>
  <button class="btn btn-primary" onclick="openReportModal()">
    <i class="fa-solid fa-plus"></i> New Scheduled Report
  </button>
</div>

<!-- Info banner -->
<div class="alert" style="background:rgba(99,102,241,.13);border:1px solid rgba(99,102,241,.35);color:var(--fg);margin-bottom:20px">
  <i class="fa-solid fa-circle-info" style="color:#818cf8"></i>
  <div style="flex:1">
    <strong>How scheduled reports work:</strong> The cron job runs every hour and dispatches any active report whose
    <em>Send Hour</em> matches the current server hour. Reports are generated for the configured
    <em>Date Range</em> and emailed to all recipients in the chosen format (CSV / XLSX / HTML).
    Use <strong>Run Now</strong> to mark a report for immediate dispatch on the next cron tick.
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-circle-<?= $msgType === 'success' ? 'check' : 'exclamation' ?>"></i>
  <?= e($msg) ?>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i> <?= count($reports) ?> Report<?= count($reports) !== 1 ? 's' : '' ?></h2>
  </div>

  <?php if (!$reports): ?>
  <div class="empty">
    <i class="fa-solid fa-calendar-xmark"></i>
    <p>No scheduled reports yet. Click <strong>New Scheduled Report</strong> to get started.</p>
  </div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th style="width:54px">ID</th>
      <th>Name</th>
      <th>Type</th>
      <th>Schedule</th>
      <th>Date Range</th>
      <th>Format</th>
      <th>Recipients</th>
      <th>Send Hour</th>
      <th>Last Run</th>
      <th>Active</th>
      <th style="white-space:nowrap">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($reports as $r):
        $emails = json_decode($r->recipient_emails ?? '[]', true) ?: [];
    ?>
    <tr>
      <td style="color:var(--fg2);font-size:12px"><?= $r->id ?></td>
      <td style="font-weight:600"><?= e($r->name) ?></td>
      <td><span class="badge <?= $typeBadgeClass[$r->report_type] ?? 'badge-orange' ?>"><?= e($typeLabels[$r->report_type] ?? $r->report_type) ?></span></td>
      <td style="text-transform:capitalize"><?= e($r->schedule) ?></td>
      <td style="font-size:12px"><?= e($rangeLabels[$r->date_range] ?? $r->date_range) ?></td>
      <td><span class="badge" style="background:rgba(255,255,255,.08);color:var(--fg)"><?= strtoupper(e($r->format)) ?></span></td>
      <td style="font-size:11px;color:var(--fg2);max-width:200px">
        <?php foreach (array_slice($emails, 0, 3) as $em): ?>
          <div><?= e($em) ?></div>
        <?php endforeach; ?>
        <?php if (count($emails) > 3): ?><div style="color:var(--fg2)">+<?= count($emails)-3 ?> more</div><?php endif; ?>
      </td>
      <td style="text-align:center"><?= (int)$r->send_hour ?>:00</td>
      <td style="font-size:11px;color:var(--fg2)"><?= $r->last_run_at ? date('d M Y H:i', strtotime($r->last_run_at)) : '<span style="color:var(--fg3)">Never</span>' ?></td>
      <td>
        <form method="post" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="toggle_report">
          <input type="hidden" name="id" value="<?= $r->id ?>">
          <button type="submit" class="btn btn-xs <?= $r->is_active ? 'btn-success' : 'btn-outline' ?>" title="<?= $r->is_active ? 'Active — click to disable' : 'Inactive — click to enable' ?>">
            <i class="fa-solid fa-<?= $r->is_active ? 'toggle-on' : 'toggle-off' ?>"></i>
          </button>
        </form>
      </td>
      <td style="white-space:nowrap;display:flex;gap:4px;flex-wrap:wrap">
        <!-- Run Now -->
        <form method="post" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="run_now">
          <input type="hidden" name="id" value="<?= $r->id ?>">
          <button type="submit" class="btn btn-xs btn-outline" title="Run now" onclick="return confirm('Queue this report for immediate dispatch?')">
            <i class="fa-solid fa-bolt"></i>
          </button>
        </form>
        <!-- Edit -->
        <button class="btn btn-xs btn-outline" title="Edit"
          onclick='openReportModal(<?= htmlspecialchars(json_encode([
            "id"               => (int)$r->id,
            "name"             => $r->name,
            "report_type"      => $r->report_type,
            "schedule"         => $r->schedule,
            "date_range"       => $r->date_range,
            "format"           => $r->format,
            "recipient_emails" => implode("\n", $emails),
            "send_hour"        => (int)$r->send_hour,
            "is_active"        => (int)$r->is_active,
          ]), ENT_QUOTES) ?>)'>
          <i class="fa-solid fa-pen"></i>
        </button>
        <!-- Delete -->
        <form method="post" style="display:inline" onsubmit="return confirm('Delete this scheduled report?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete_report">
          <input type="hidden" name="id" value="<?= $r->id ?>">
          <button type="submit" class="btn btn-xs btn-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- Create / Edit Modal -->
<div class="modal-overlay" id="report-modal">
<div class="modal" style="max-width:560px">
  <div class="modal-header">
    <h3><i class="fa-solid fa-calendar-plus"></i> <span id="modal-title">New Scheduled Report</span></h3>
    <button class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
  </div>
  <form method="post" style="padding:20px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_report">
    <input type="hidden" name="id" id="rpt-id" value="0">

    <div class="form-row">
      <div class="form-group" style="flex:2">
        <label class="form-label">Report Name <span style="color:var(--red)">*</span></label>
        <input type="text" name="name" id="rpt-name" class="form-control" placeholder="e.g. Daily Client Finance" required>
      </div>
      <div class="form-group" style="flex:1">
        <label class="form-label">Format</label>
        <select name="format" id="rpt-format" class="form-control">
          <option value="csv">CSV</option>
          <option value="xlsx">XLSX</option>
          <option value="html">HTML</option>
        </select>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Report Type <span style="color:var(--red)">*</span></label>
      <select name="report_type" id="rpt-type" class="form-control">
        <option value="client_finance">Client Finance</option>
        <option value="transaction">Transaction</option>
        <option value="method">Method</option>
        <option value="currency">Currency</option>
        <option value="balances">Balances</option>
        <option value="user_in_out">User In/Out</option>
        <option value="ib_balances">IB Balances</option>
        <option value="balances_simplified">Balances (Simplified)</option>
        <option value="legal_entity">Legal Entity</option>
      </select>
    </div>

    <div class="form-row">
      <div class="form-group" style="flex:1">
        <label class="form-label">Schedule</label>
        <select name="schedule" id="rpt-schedule" class="form-control">
          <option value="daily">Daily</option>
          <option value="weekly">Weekly</option>
          <option value="monthly">Monthly</option>
        </select>
      </div>
      <div class="form-group" style="flex:1">
        <label class="form-label">Date Range</label>
        <select name="date_range" id="rpt-range" class="form-control">
          <option value="day">Today</option>
          <option value="week">Last 7 days</option>
          <option value="month">Last 30 days</option>
          <option value="curweek">Current week</option>
          <option value="curmonth">Current month</option>
          <option value="overall">Overall (all time)</option>
        </select>
      </div>
      <div class="form-group" style="flex:1">
        <label class="form-label">Send Hour (0–23)</label>
        <input type="number" name="send_hour" id="rpt-hour" class="form-control" min="0" max="23" value="8">
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Recipient Emails <span style="color:var(--red)">*</span> <span style="font-weight:400;color:var(--fg2)">(one per line)</span></label>
      <textarea name="recipient_emails" id="rpt-emails" class="form-control" rows="4" placeholder="user@example.com&#10;another@example.com" required></textarea>
    </div>

    <div class="form-group" style="display:flex;align-items:center;gap:10px">
      <input type="checkbox" name="is_active" id="rpt-active" value="1" checked style="width:16px;height:16px">
      <label for="rpt-active" class="form-label" style="margin:0">Active (will be included in scheduled runs)</label>
    </div>

    <div class="modal-footer" style="margin-top:8px">
      <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save Report</button>
    </div>
  </form>
</div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
function openReportModal(data) {
  const modal = document.getElementById('report-modal');
  if (data) {
    document.getElementById('modal-title').textContent  = 'Edit Scheduled Report';
    document.getElementById('rpt-id').value            = data.id;
    document.getElementById('rpt-name').value          = data.name;
    document.getElementById('rpt-type').value          = data.report_type;
    document.getElementById('rpt-schedule').value      = data.schedule;
    document.getElementById('rpt-range').value         = data.date_range;
    document.getElementById('rpt-format').value        = data.format;
    document.getElementById('rpt-emails').value        = data.recipient_emails;
    document.getElementById('rpt-hour').value          = data.send_hour;
    document.getElementById('rpt-active').checked      = data.is_active == 1;
  } else {
    document.getElementById('modal-title').textContent = 'New Scheduled Report';
    document.getElementById('rpt-id').value            = '0';
    document.getElementById('rpt-name').value          = '';
    document.getElementById('rpt-type').value          = 'client_finance';
    document.getElementById('rpt-schedule').value      = 'daily';
    document.getElementById('rpt-range').value         = 'day';
    document.getElementById('rpt-format').value        = 'csv';
    document.getElementById('rpt-emails').value        = '';
    document.getElementById('rpt-hour').value          = '8';
    document.getElementById('rpt-active').checked      = true;
  }
  modal.classList.add('open');
}
</script>

<?php $content = ob_get_clean(); include __DIR__ . '/_layout.php';
