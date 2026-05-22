<?php
/**
 * Admin — Payment Gateway Webhook Log Viewer
 * Shows incoming webhook events from payment gateways, their status, and payload.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Ensure table
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_payment_webhook_log (
        id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        gateway     VARCHAR(50)  NOT NULL DEFAULT '',
        event_type  VARCHAR(100) NOT NULL DEFAULT '',
        payload     MEDIUMTEXT,
        headers     TEXT,
        ip          VARCHAR(45)  NOT NULL DEFAULT '',
        status      ENUM('received','processed','failed','duplicate','ignored') NOT NULL DEFAULT 'received',
        error_msg   VARCHAR(500) NOT NULL DEFAULT '',
        matched_dep INT UNSIGNED NOT NULL DEFAULT 0,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_gateway(gateway),
        INDEX idx_status(status),
        INDEX idx_created(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e){}

$msg = $msgType = '';

// Replay action — re-process a webhook
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $wid = (int)($_POST['wid'] ?? 0);
    if ($wid && $_POST['action'] === 'replay') {
        $w = dbRow("SELECT * FROM crm_payment_webhook_log WHERE id=?", [$wid]);
        if ($w) {
            // Mark for manual review
            dbAffect("UPDATE crm_payment_webhook_log SET status='received', error_msg='Manual replay by admin' WHERE id=?", [$wid]);
            $msg = "Webhook #$wid marked for reprocessing."; $msgType = 'info';
        }
    } elseif ($_POST['action'] === 'purge_old') {
        $days = max(7, (int)($_POST['days'] ?? 30));
        $n = dbAffect("DELETE FROM crm_payment_webhook_log WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY) AND status IN ('processed','ignored')", [$days]);
        $msg = "Purged $n webhook log entries older than $days days."; $msgType = 'success';
    }
}

// Filters
$gateway     = trim($_GET['gateway'] ?? '');
$status      = $_GET['status'] ?? '';
$eventType   = trim($_GET['event'] ?? '');
$dateFrom    = trim($_GET['date_from'] ?? '');
$dateTo      = trim($_GET['date_to'] ?? '');
$search      = trim($_GET['q'] ?? '');
$page        = max(1, (int)($_GET['pg'] ?? 1));
$perPage     = 25;

$where = ['1=1']; $params = [];
if ($gateway)   { $where[] = 'gateway=?'; $params[] = $gateway; }
if ($status)    { $where[] = 'status=?';  $params[] = $status; }
if ($eventType) { $where[] = 'event_type LIKE ?'; $params[] = "%$eventType%"; }
if ($dateFrom)  { $where[] = 'created_at >= ?'; $params[] = $dateFrom.' 00:00:00'; }
if ($dateTo)    { $where[] = 'created_at <= ?'; $params[] = $dateTo.' 23:59:59'; }
if ($search)    { $where[] = 'payload LIKE ?'; $params[] = "%$search%"; }

$whereStr = implode(' AND ', $where);
$total    = (int)dbVal("SELECT COUNT(*) FROM crm_payment_webhook_log WHERE $whereStr", $params);
$rows     = dbRows("SELECT * FROM crm_payment_webhook_log WHERE $whereStr ORDER BY created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage), $params);
$pages    = max(1, (int)ceil($total / $perPage));

// Summary counts
$counts = [];
foreach(['received','processed','failed','duplicate','ignored'] as $s) {
    $counts[$s] = (int)dbVal("SELECT COUNT(*) FROM crm_payment_webhook_log WHERE status=?", [$s]);
}
$gateways = dbRows("SELECT DISTINCT gateway FROM crm_payment_webhook_log ORDER BY gateway");

// Viewed webhook detail
$viewId = (int)($_GET['view'] ?? 0);
$viewRow = $viewId ? dbRow("SELECT * FROM crm_payment_webhook_log WHERE id=?", [$viewId]) : null;

$pageTitle = 'Webhook Log'; $pageSection = 'webhook_log';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-plug-circle-bolt"></i>Webhook Log</h1>
    <div style="font-size:13px;color:var(--fg2)">Incoming payment gateway webhook events</div>
  </div>
  <form method="post" style="display:inline">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="purge_old">
    <input type="hidden" name="days" value="30">
    <button type="submit" class="btn btn-outline" style="font-size:12.5px" onclick="return confirm('Purge processed/ignored webhooks older than 30 days?')">
      <i class="fa-solid fa-trash"></i> Purge Old
    </button>
  </form>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-bottom:16px">
  <div class="stat-card green"><div class="val"><?= $counts['processed'] ?></div><div class="lbl">Processed</div></div>
  <div class="stat-card orange"><div class="val"><?= $counts['received'] ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card red"><div class="val"><?= $counts['failed'] ?></div><div class="lbl">Failed</div></div>
  <div class="stat-card"><div class="val"><?= $counts['duplicate'] ?></div><div class="lbl">Duplicates</div></div>
  <div class="stat-card"><div class="val"><?= $counts['ignored'] ?></div><div class="lbl">Ignored</div></div>
</div>

<?php if($viewRow): ?>
<!-- Webhook Detail -->
<div class="card" style="margin-bottom:16px;border-left:4px solid var(--acc)">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-circle-info"></i> Webhook #<?= $viewRow->id ?> — <?= e($viewRow->gateway) ?></h2>
    <a href="?" class="btn btn-xs btn-outline">✕ Close</a>
  </div>
  <div style="padding:14px 16px;display:grid;grid-template-columns:1fr 1fr;gap:14px;font-size:13px">
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:2px">Event Type</div><?= e($viewRow->event_type) ?></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:2px">Status</div><?= badge($viewRow->status) ?></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:2px">IP</div><?= e($viewRow->ip) ?></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:2px">Received</div><?= date('d M Y H:i:s', strtotime($viewRow->created_at)) ?></div>
    <?php if($viewRow->matched_dep): ?>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:2px">Matched Deposit</div>
         <a href="deposits.php?id=<?= $viewRow->matched_dep ?>" class="btn btn-xs btn-outline">Deposit #<?= $viewRow->matched_dep ?></a></div>
    <?php endif; ?>
    <?php if($viewRow->error_msg): ?>
    <div><div style="font-size:11px;color:#ef4444;font-weight:700;margin-bottom:2px">Error</div><?= e($viewRow->error_msg) ?></div>
    <?php endif; ?>
  </div>
  <div style="padding:0 16px 14px">
    <div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:6px">PAYLOAD</div>
    <pre style="background:var(--inp);border-radius:8px;padding:12px;font-size:12px;overflow-x:auto;white-space:pre-wrap;max-height:300px"><?= e(json_encode(json_decode($viewRow->payload), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?: $viewRow->payload) ?></pre>
  </div>
  <?php if(in_array($viewRow->status, ['failed','received'])): ?>
  <div style="padding:0 16px 14px">
    <form method="post" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="replay">
      <input type="hidden" name="wid" value="<?= $viewRow->id ?>">
      <button type="submit" class="btn btn-sm btn-outline"><i class="fa-solid fa-rotate-right"></i> Mark for Replay</button>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:10px">
<form method="get">
  <?php if($viewId): ?><input type="hidden" name="view" value="<?= $viewId ?>"><?php endif; ?>
  <div class="filter-g"><label>Gateway</label>
    <select name="gateway" class="form-control" style="width:130px">
      <option value="">All</option>
      <?php foreach($gateways as $g): ?>
      <option value="<?= e($g->gateway) ?>" <?= $gateway===$g->gateway?'selected':'' ?>><?= e($g->gateway) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="filter-g"><label>Status</label>
    <select name="status" class="form-control" style="width:120px">
      <option value="">All</option>
      <?php foreach(['received','processed','failed','duplicate','ignored'] as $s): ?>
      <option value="<?= $s ?>" <?= $status===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="filter-g"><label>Event Type</label><input type="text" name="event" class="form-control" value="<?= e($eventType) ?>" placeholder="payment.success…" style="width:140px"></div>
  <div class="filter-g"><label>From</label><input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>"></div>
  <div class="filter-g"><label>To</label><input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>"></div>
  <div class="filter-g"><label>Search Payload</label><input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="tx_id, email…"></div>
  <div class="filter-g"><label>&nbsp;</label><div class="flex-row">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="?" class="btn btn-outline"><i class="fa-solid fa-xmark"></i></a>
  </div></div>
</form>
</div>

<!-- Table -->
<div class="card">
<?php if(!$rows): ?>
<div class="empty"><i class="fa-solid fa-plug-circle-bolt"></i><p>No webhook events match your filters.</p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table" style="font-size:12.5px">
<thead><tr><th>#</th><th>Gateway</th><th>Event Type</th><th>IP</th><th>Status</th><th>Error</th><th>Deposit</th><th>Received</th><th></th></tr></thead>
<tbody>
<?php foreach($rows as $r): ?>
<tr style="<?= $r->status==='failed'?'background:rgba(239,68,68,.05)':'' ?>">
  <td style="color:var(--fg2);font-size:11px">#<?= $r->id ?></td>
  <td><span style="background:var(--inp);border-radius:5px;padding:2px 8px;font-size:11.5px;font-weight:600"><?= e($r->gateway ?: '—') ?></span></td>
  <td style="font-family:monospace;font-size:11.5px"><?= e($r->event_type ?: '—') ?></td>
  <td style="font-size:11.5px;color:var(--fg2)"><?= e($r->ip) ?></td>
  <td><?= badge($r->status) ?></td>
  <td style="font-size:11.5px;color:#ef4444;max-width:150px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= $r->error_msg ? e(substr($r->error_msg,0,60)) : '—' ?></td>
  <td><?= $r->matched_dep ? '<a href="deposits.php?id='.$r->matched_dep.'" style="color:var(--acc);font-size:12px">#'.$r->matched_dep.'</a>' : '—' ?></td>
  <td style="font-size:11.5px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
  <td><a href="?view=<?= $r->id ?>&<?= http_build_query(['gateway'=>$gateway,'status'=>$status,'pg'=>$page]) ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-eye"></i></a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if($pages>1): ?>
<div class="pg">
  <div class="pg-info">Page <?= $page ?> of <?= $pages ?> (<?= number_format($total) ?> total)</div>
  <div class="pg-btns">
    <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
    <a href="?gateway=<?= urlencode($gateway) ?>&status=<?= urlencode($status) ?>&pg=<?= $i ?>" class="pg-btn<?= $i===$page?' active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
