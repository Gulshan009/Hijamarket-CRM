<?php
/**
 * Admin — KYC Reminder Management
 * View reminder stats, trigger manually, adjust settings.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// Ensure table exists (cron will also do this, but do it here too)
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_kyc_reminders (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        email VARCHAR(255) NOT NULL DEFAULT '',
        reminder_no TINYINT UNSIGNED NOT NULL DEFAULT 1,
        INDEX idx_client(client_id),
        INDEX idx_sent(sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

// AJAX: run now
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    if (!isDemoMode()) {
        ob_start();
        require __DIR__.'/cron_kyc_reminders.php';
        $out = ob_get_clean();
        $data = json_decode($out, true);
        if ($data && $data['ok']) {
            $msg = "Sent {$data['sent']} KYC reminder(s).".($data['failed']?" ({$data['failed']} failed)":''); $msgType = 'success';
        } else {
            $msg = 'Run complete — no eligible clients found.'; $msgType = 'info';
        }
    } else {
        $msg = 'Disabled in demo mode.'; $msgType = 'warning';
    }
}

// Stats
$totalPending      = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE kyc_status IN ('none','pending') AND status='active'");
$totalRemindedToday= (int)dbVal("SELECT COUNT(*) FROM crm_kyc_reminders WHERE DATE(sent_at)=CURDATE()");
$totalRemindedMonth= (int)dbVal("SELECT COUNT(*) FROM crm_kyc_reminders WHERE YEAR(sent_at)=YEAR(NOW()) AND MONTH(sent_at)=MONTH(NOW())");
$totalRemindedAll  = (int)dbVal("SELECT COUNT(*) FROM crm_kyc_reminders");
$neverReminded     = (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE c.kyc_status IN ('none','pending') AND c.status='active' AND c.id NOT IN (SELECT DISTINCT client_id FROM crm_kyc_reminders)");

// Recent reminder history
$history = dbRows(
    "SELECT r.*, c.first_name, c.last_name
     FROM crm_kyc_reminders r
     JOIN crm_clients c ON c.id=r.client_id
     ORDER BY r.sent_at DESC LIMIT 50"
);

// Clients still pending after max reminders
$maxedOut = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.created_at, COUNT(r.id) AS reminder_count
     FROM crm_clients c
     JOIN crm_kyc_reminders r ON r.client_id=c.id
     WHERE c.kyc_status IN ('none','pending') AND c.status='active'
     GROUP BY c.id
     HAVING reminder_count >= 4
     ORDER BY c.created_at ASC LIMIT 20"
);

$pageTitle = 'KYC Reminders'; $pageSection = 'kyc_reminders';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-id-card-clip"></i>KYC Reminders</h1>
    <div style="font-size:13px;color:var(--fg2)">Automatically remind clients to complete identity verification</div>
  </div>
  <form method="post">
    <?= csrf_field() ?>
    <button type="submit" class="btn btn-primary" <?= isDemoMode()?'disabled':'' ?>>
      <i class="fa-solid fa-paper-plane"></i> Run Now
    </button>
  </form>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card orange"><div class="val"><?= number_format($totalPending) ?></div><div class="lbl">Pending KYC Clients</div></div>
  <div class="stat-card orange"><div class="val"><?= number_format($neverReminded) ?></div><div class="lbl">Never Reminded</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($totalRemindedToday) ?></div><div class="lbl">Sent Today</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalRemindedMonth) ?></div><div class="lbl">Sent This Month</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalRemindedAll) ?></div><div class="lbl">Total Sent</div></div>
</div>

<!-- Settings Info -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-gear"></i>Reminder Settings</h2></div>
  <div style="padding:14px 16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;font-size:13px">
    <div>
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;margin-bottom:3px">Eligible After</div>
      <div style="font-weight:700">3 days since registration</div>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;margin-bottom:3px">Re-Remind Interval</div>
      <div style="font-weight:700">Every 7 days</div>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;margin-bottom:3px">Max Reminders</div>
      <div style="font-weight:700">4 per client</div>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;margin-bottom:3px">Cron Schedule</div>
      <div style="font-weight:700;font-family:monospace">0 10 * * * php admin/cron_kyc_reminders.php</div>
    </div>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px">

<!-- Recent History -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Recent Reminders (last 50)</h2></div>
  <?php if(!$history): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No reminders sent yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Client</th><th>Email</th><th>#</th><th>Sent</th></tr></thead><tbody>
  <?php foreach($history as $h): ?>
  <tr>
    <td><a href="client_view.php?id=<?= $h->client_id ?>" style="color:var(--acc);font-size:12px"><?= e($h->first_name.' '.$h->last_name) ?></a></td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= e($h->email) ?></td>
    <td>
      <span style="background:<?= ['','rgba(16,185,129,.15)','rgba(245,158,11,.15)','rgba(239,68,68,.15)','rgba(239,68,68,.15)'][$h->reminder_no]??'var(--inp)' ?>;
                  color:<?= ['','#10b981','#f59e0b','#ef4444','#ef4444'][$h->reminder_no]??'var(--fg)' ?>;
                  border-radius:10px;padding:2px 7px;font-size:11px;font-weight:700">
        #<?= $h->reminder_no ?>
      </span>
    </td>
    <td style="font-size:11.5px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($h->sent_at)) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<!-- Maxed Out Clients (still pending after 4 reminders) -->
<div class="card" style="margin-bottom:0">
  <div class="card-header">
    <h2><i class="fa-solid fa-triangle-exclamation" style="color:#ef4444"></i>Max Reminders Reached (<?= count($maxedOut) ?>)</h2>
  </div>
  <?php if(!$maxedOut): ?>
  <div class="empty"><i class="fa-solid fa-check-circle" style="color:#10b981"></i><p>No clients have hit the reminder limit.</p></div>
  <?php else: ?>
  <div style="padding:12px 16px;font-size:12.5px;color:var(--fg2);background:rgba(239,68,68,.06);border-bottom:1px solid rgba(239,68,68,.15)">
    These clients received all 4 reminders but still haven't completed KYC. Consider manual outreach or account restrictions.
  </div>
  <div class="table-wrap"><table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Client</th><th>Registered</th><th>Reminders</th><th>Action</th></tr></thead><tbody>
  <?php foreach($maxedOut as $c): ?>
  <tr>
    <td>
      <div><a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc)"><?= e($c->first_name.' '.$c->last_name) ?></a></div>
      <div style="font-size:11px;color:var(--fg2)"><?= e($c->email) ?></div>
    </td>
    <td style="font-size:11px;color:var(--fg2)"><?= date('d M Y', strtotime($c->created_at)) ?></td>
    <td style="color:#ef4444;font-weight:700"><?= $c->reminder_count ?></td>
    <td>
      <a href="client_view.php?id=<?= $c->id ?>#tab-kyc" class="btn btn-xs btn-outline">View</a>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
