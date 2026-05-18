<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();
if ($admin->role !== 'superadmin' && $admin->role !== 'admin') die('Access denied.');

$pageTitle   = 'Webhooks';
$pageSection = 'webhooks';

$ALL_EVENTS = [
    'deposit.approved'   => 'Deposit Approved',
    'deposit.rejected'   => 'Deposit Rejected',
    'withdrawal.approved'=> 'Withdrawal Approved',
    'withdrawal.rejected'=> 'Withdrawal Rejected',
    'kyc.approved'       => 'KYC Approved',
    'kyc.rejected'       => 'KYC Rejected',
    'client.registered'  => 'Client Registered',
    'client.status_changed'=> 'Client Status Changed',
    'lead.created'       => 'Lead Created',
    'lead.converted'     => 'Lead Converted',
    'ticket.opened'      => 'Support Ticket Opened',
    'ct.subscription_activated' => 'CT Subscription Activated',
    'leverage.approved'  => 'Leverage Change Approved',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create_webhook') {
        $name   = trim($_POST['name'] ?? '');
        $url    = trim($_POST['url'] ?? '');
        $secret = trim($_POST['secret'] ?? '') ?: bin2hex(random_bytes(16));
        $events = array_intersect(array_keys($ALL_EVENTS), (array)($_POST['events'] ?? []));
        if ($name && $url && $events && filter_var($url, FILTER_VALIDATE_URL)) {
            dbExec("INSERT INTO crm_webhooks (name,url,secret,events,created_by) VALUES (?,?,?,?,?)",
                [$name, $url, $secret, json_encode(array_values($events)), $admin->id]);
            $_SESSION['flash'] = ['msg'=>'Webhook created.','type'=>'success'];
        } else {
            $_SESSION['flash'] = ['msg'=>'Invalid URL or no events selected.','type'=>'danger'];
        }
        header('Location: webhooks'); exit;

    } elseif ($act === 'toggle_webhook') {
        $id = (int)($_POST['webhook_id'] ?? 0);
        dbAffect("UPDATE crm_webhooks SET is_active = 1 - is_active WHERE id=?", [$id]);
        header('Location: webhooks'); exit;

    } elseif ($act === 'delete_webhook') {
        $id = (int)($_POST['webhook_id'] ?? 0);
        dbAffect("DELETE FROM crm_webhooks WHERE id=?", [$id]);
        dbAffect("DELETE FROM crm_webhook_log WHERE webhook_id=?", [$id]);
        $_SESSION['flash'] = ['msg'=>'Webhook deleted.','type'=>'warning'];
        header('Location: webhooks'); exit;

    } elseif ($act === 'test_webhook') {
        $id = (int)($_POST['webhook_id'] ?? 0);
        $wh = dbRow("SELECT * FROM crm_webhooks WHERE id=?", [$id]);
        if ($wh) {
            $payload = ['event'=>'test','timestamp'=>time(),'data'=>['message'=>'This is a test ping from '.setting('brand_name',CRM_BRAND)]];
            $result  = fireWebhook($wh, 'test', $payload);
            $_SESSION['flash'] = ['msg'=>'Test sent — HTTP '.$result['code'].($result['code']>=200&&$result['code']<300?' (success)':' (failed)'), 'type'=>$result['code']>=200&&$result['code']<300?'success':'danger'];
        }
        header('Location: webhooks'); exit;
    }
}

function fireWebhook(object $wh, string $event, array $payload): array {
    $body = json_encode($payload);
    $sig  = 'sha256='.hash_hmac('sha256', $body, $wh->secret);
    $ch   = curl_init($wh->url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json','X-CRM-Event: '.$event,'X-CRM-Signature: '.$sig],
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ms   = (int)(curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000);
    curl_close($ch);
    try {
        dbExec("INSERT INTO crm_webhook_log (webhook_id,event,payload,response_code,response_body,duration_ms) VALUES (?,?,?,?,?,?)",
            [$wh->id, $event, json_encode($payload), $code, substr($resp,0,2000), $ms]);
        dbAffect("UPDATE crm_webhooks SET last_triggered=NOW(), fail_count=IF(?,0,fail_count+1) WHERE id=?",
            [$code >= 200 && $code < 300, $wh->id]);
    } catch(\Throwable $e){}
    return ['code'=>$code,'response'=>$resp];
}

$webhooks = dbRows("SELECT * FROM crm_webhooks ORDER BY created_at DESC");

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-code-branch"></i> Webhooks</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span>
      <a href="settings">Settings</a><span class="breadcrumb-sep">›</span> Webhooks</div>
  </div>
  <button class="btn btn-primary" onclick="openModal('modal-new-webhook')">
    <i class="fa-solid fa-plus"></i> Add Webhook
  </button>
</div>

<div class="alert alert-info"><i class="fa-solid fa-circle-info"></i>
  Webhooks send an HTTP POST to your URL when CRM events occur. Sign each request with HMAC-SHA256 using your secret (header: <code>X-CRM-Signature</code>).
</div>

<?php if (!$webhooks): ?>
<div class="card"><div class="empty"><i class="fa-solid fa-code-branch"></i><h3>No webhooks configured</h3>
<p>Add a webhook to push real-time events to your systems.</p></div></div>
<?php endif; ?>

<?php foreach ($webhooks as $wh):
  $events = json_decode($wh->events, true) ?? [];
  $logs   = dbRows("SELECT * FROM crm_webhook_log WHERE webhook_id=? ORDER BY sent_at DESC LIMIT 5", [$wh->id]);
?>
<div class="card" style="margin-bottom:14px">
  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px">
    <div style="flex:1;min-width:0">
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:4px">
        <strong style="font-size:14px"><?= e($wh->name) ?></strong>
        <?php if ($wh->is_active): ?>
        <span class="badge badge-green badge-nd">Active</span>
        <?php else: ?>
        <span class="badge badge-secondary badge-nd">Paused</span>
        <?php endif; ?>
        <?php if ($wh->fail_count > 3): ?>
        <span class="badge badge-red badge-nd"><i class="fa-solid fa-triangle-exclamation"></i> <?= $wh->fail_count ?> failures</span>
        <?php endif; ?>
      </div>
      <div class="copy-box" style="max-width:500px;margin-bottom:8px">
        <span style="font-size:12px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($wh->url) ?></span>
        <button class="copy-btn" onclick="copyText('<?= e($wh->url) ?>',this)">Copy</button>
      </div>
      <div style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px">
        <?php foreach($events as $ev): ?>
        <span class="badge badge-info badge-nd" style="font-size:10px"><?= e($ALL_EVENTS[$ev] ?? $ev) ?></span>
        <?php endforeach; ?>
      </div>
      <?php if ($wh->last_triggered): ?>
      <div style="font-size:11px;color:var(--fg2)">Last triggered: <?= ago($wh->last_triggered) ?></div>
      <?php endif; ?>
    </div>
    <div style="display:flex;gap:6px;flex-wrap:wrap;flex-shrink:0">
      <form method="POST" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="test_webhook">
        <input type="hidden" name="webhook_id" value="<?= $wh->id ?>">
        <button class="btn btn-outline btn-sm"><i class="fa-solid fa-flask"></i> Test</button>
      </form>
      <form method="POST" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="toggle_webhook">
        <input type="hidden" name="webhook_id" value="<?= $wh->id ?>">
        <button class="btn btn-<?= $wh->is_active?'warning':'success' ?> btn-sm">
          <i class="fa-solid fa-<?= $wh->is_active?'pause':'play' ?>"></i> <?= $wh->is_active?'Pause':'Enable' ?>
        </button>
      </form>
      <form method="POST" style="display:inline" onsubmit="return confirm('Delete this webhook?')">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete_webhook">
        <input type="hidden" name="webhook_id" value="<?= $wh->id ?>">
        <button class="btn btn-danger btn-sm"><i class="fa-solid fa-trash"></i></button>
      </form>
    </div>
  </div>

  <!-- Recent delivery log -->
  <?php if ($logs): ?>
  <div style="margin-top:14px;border-top:1px solid var(--bor);padding-top:12px">
    <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--fg2);margin-bottom:8px">Recent Deliveries</div>
    <?php foreach($logs as $l): $ok=$l->response_code>=200&&$l->response_code<300; ?>
    <div style="display:flex;align-items:center;gap:10px;padding:6px 0;border-bottom:1px solid var(--bor2);font-size:12px">
      <span class="badge <?= $ok?'badge-green':'badge-red' ?> badge-nd" style="font-size:10px"><?= $l->response_code ?></span>
      <span style="color:var(--fg2)"><?= e($l->event) ?></span>
      <span style="color:var(--muted)"><?= $l->duration_ms ?>ms</span>
      <span style="color:var(--muted);margin-left:auto"><?= ago($l->sent_at) ?></span>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<?php endforeach; ?>

<!-- Add Webhook Modal -->
<div class="modal-overlay" id="modal-new-webhook">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3><i class="fa-solid fa-plus"></i> Add Webhook Endpoint</h3>
      <button class="modal-close">&times;</button>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_webhook">
      <div class="form-row">
        <div class="form-group">
          <label>Webhook Name *</label>
          <input type="text" name="name" class="form-control" placeholder="e.g. Payment Gateway Sync" required>
        </div>
        <div class="form-group">
          <label>Endpoint URL *</label>
          <input type="url" name="url" class="form-control" placeholder="https://yourapp.com/webhooks/crm" required>
        </div>
      </div>
      <div class="form-group">
        <label>Secret Key (for HMAC verification)</label>
        <input type="text" name="secret" class="form-control" placeholder="Leave blank to auto-generate">
      </div>
      <div class="form-group">
        <label>Events to Subscribe *</label>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:8px;background:var(--inp);border:1px solid var(--bor);border-radius:8px;padding:14px">
          <?php foreach($ALL_EVENTS as $key=>$label): ?>
          <label class="toggle-wrap" style="margin:0">
            <input type="checkbox" name="events[]" value="<?= $key ?>">
            <span class="toggle-lbl" style="font-size:12px"><?= e($label) ?></span>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-new-webhook')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Webhook</button>
      </div>
    </form>
  </div>
</div>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
