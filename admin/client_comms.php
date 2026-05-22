<?php
/**
 * Admin — Client Communication History Log
 * Unified log of all outbound and inbound communications per client:
 * emails sent, SMS, tickets, notes, calls, WhatsApp messages.
 * Admins can also log manual communications (calls, meetings).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';
$clientId = (int)($_GET['client_id'] ?? 0);
$client   = $clientId ? dbRow("SELECT id, first_name, last_name, email, phone FROM crm_clients WHERE id=?", [$clientId]) : null;

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'log_comm') {
        $cid     = (int)($_POST['client_id'] ?? 0);
        $channel = in_array($_POST['channel']??'',['email','sms','phone','whatsapp','meeting','note','ticket','system']) ? $_POST['channel'] : 'note';
        $dir     = ($_POST['direction']??'outbound')==='inbound' ? 'inbound' : 'outbound';
        $subject = trim($_POST['subject'] ?? '');
        $body    = trim($_POST['body'] ?? '');
        if ($cid && ($subject || $body)) {
            dbExec("INSERT INTO crm_client_comms (client_id,admin_id,channel,direction,subject,body,status) VALUES (?,?,?,?,?,?,'logged')",
                [$cid, $admin->id, $channel, $dir, $subject, $body]);
            logClientEvent($cid, 'COMM_LOGGED', "$channel ({$dir}) logged by {$admin->name}: $subject", $admin->id);
            $msg = 'Communication logged.'; $msgType = 'success';
        }

    } elseif ($act === 'send_email') {
        $cid     = (int)($_POST['client_id'] ?? 0);
        $subject = trim($_POST['email_subject'] ?? '');
        $body    = trim($_POST['email_body'] ?? '');
        if ($cid && $subject && $body) {
            $c    = dbRow("SELECT * FROM crm_clients WHERE id=?", [$cid]);
            $brand = defined('CRM_BRAND') ? CRM_BRAND : 'Platform';
            $full = emailTemplate($subject, "<p>Hi {$c->first_name},</p>$body", $brand);
            $ok   = sendEmail($c->email, $subject, $full, $c->first_name.' '.$c->last_name);
            dbExec("INSERT INTO crm_client_comms (client_id,admin_id,channel,direction,subject,body,status) VALUES (?,?,'email','outbound',?,?,?)",
                [$cid, $admin->id, $subject, $body, $ok?'sent':'failed']);
            if ($ok) logClientEvent($cid, 'EMAIL_SENT', "Email sent by {$admin->name}: $subject", $admin->id);
            $msg = $ok ? 'Email sent successfully.' : 'Email delivery failed.';
            $msgType = $ok ? 'success' : 'danger';
        }
    }
}

// Filters
$filterChannel = $_GET['channel'] ?? '';
$filterDir     = $_GET['dir'] ?? '';
$search        = trim($_GET['q'] ?? '');
$dateFrom      = trim($_GET['date_from'] ?? date('Y-m-d', strtotime('-30 days')));
$dateTo        = trim($_GET['date_to'] ?? date('Y-m-d'));
$page          = max(1, (int)($_GET['pg'] ?? 1));
$perPage       = 30;

$where = ['1=1']; $p = [];
if ($clientId)      { $where[] = 'cc.client_id=?'; $p[] = $clientId; }
if ($filterChannel) { $where[] = 'cc.channel=?'; $p[] = $filterChannel; }
if ($filterDir)     { $where[] = 'cc.direction=?'; $p[] = $filterDir; }
if ($search)        { $where[] = '(cc.subject LIKE ? OR cc.body LIKE ? OR c.first_name LIKE ? OR c.email LIKE ?)'; $s="%$search%"; $p=array_merge($p,[$s,$s,$s,$s]); }
if ($dateFrom)      { $where[] = 'cc.created_at >= ?'; $p[] = $dateFrom.' 00:00:00'; }
if ($dateTo)        { $where[] = 'cc.created_at <= ?'; $p[] = $dateTo.' 23:59:59'; }

$wStr  = implode(' AND ', $where);
$total = (int)dbVal("SELECT COUNT(*) FROM crm_client_comms cc JOIN crm_clients c ON c.id=cc.client_id WHERE $wStr", $p);
$rows  = dbRows(
    "SELECT cc.*, c.first_name, c.last_name, c.email, a.name AS admin_name
     FROM crm_client_comms cc
     JOIN crm_clients c ON c.id=cc.client_id
     LEFT JOIN crm_admins a ON a.id=cc.admin_id
     WHERE $wStr ORDER BY cc.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),
    $p
);
$pages = max(1, (int)ceil($total / $perPage));

// Channel icons and colours
$channelCfg = [
    'email'    => ['fa-envelope',        '#6c8cff'],
    'sms'      => ['fa-comment-sms',     '#10b981'],
    'phone'    => ['fa-phone',           '#f59e0b'],
    'whatsapp' => ['fa-brands fa-whatsapp', '#25d366'],
    'meeting'  => ['fa-users',           '#8b5cf6'],
    'note'     => ['fa-sticky-note',     '#94a3b8'],
    'ticket'   => ['fa-headset',         '#06b6d4'],
    'system'   => ['fa-robot',           '#64748b'],
];

$pageTitle = 'Communications Log'; $pageSection = 'client_comms';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-comments"></i>Communications Log</h1>
    <div style="font-size:13px;color:var(--fg2)">Unified history of all client communications</div>
  </div>
  <button onclick="document.getElementById('log-form').style.display=document.getElementById('log-form').style.display==='none'?'':'none'" class="btn btn-primary">
    <i class="fa-solid fa-plus"></i> Log Communication
  </button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<?php if($client): ?>
<div style="background:rgba(108,140,255,.07);border:1px solid rgba(108,140,255,.2);border-radius:10px;padding:12px 16px;margin-bottom:14px;display:flex;align-items:center;gap:12px">
  <i class="fa-solid fa-user" style="color:var(--acc);font-size:20px"></i>
  <div>
    <div style="font-weight:700"><?= e($client->first_name.' '.$client->last_name) ?></div>
    <div style="font-size:12px;color:var(--fg2)"><?= e($client->email) ?><?= $client->phone ? ' · '.e($client->phone) : '' ?></div>
  </div>
  <a href="client_view.php?id=<?= $clientId ?>" class="btn btn-xs btn-outline" style="margin-left:auto">View Client</a>
  <a href="client_comms.php" class="btn btn-xs btn-outline">All Comms</a>
</div>
<?php endif; ?>

<!-- Log Form -->
<div id="log-form" style="display:none">
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">

<!-- Log manual comm -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-pen-to-square"></i>Log Communication</h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="log_comm">
    <?php if(!$clientId): ?>
    <div class="form-group">
      <label class="form-label">Client ID</label>
      <input type="number" name="client_id" class="form-control" required placeholder="Client ID">
    </div>
    <?php else: ?>
    <input type="hidden" name="client_id" value="<?= $clientId ?>">
    <?php endif; ?>
    <div class="form-row">
      <div class="form-group">
        <label class="form-label">Channel</label>
        <select name="channel" class="form-control">
          <?php foreach($channelCfg as $ch=>[$ico,$col]): ?>
          <option value="<?= $ch ?>"><?= ucfirst($ch) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Direction</label>
        <select name="direction" class="form-control">
          <option value="outbound">Outbound (we contacted them)</option>
          <option value="inbound">Inbound (they contacted us)</option>
        </select>
      </div>
    </div>
    <div class="form-group">
      <label class="form-label">Subject / Summary</label>
      <input type="text" name="subject" class="form-control" required maxlength="255" placeholder="e.g. Follow-up call about deposit">
    </div>
    <div class="form-group">
      <label class="form-label">Notes <small style="color:var(--fg2)">(optional)</small></label>
      <textarea name="body" class="form-control" rows="3"></textarea>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-save"></i> Log</button>
  </form>
</div>

<!-- Send email -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-envelope"></i>Send Email to Client</h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="send_email">
    <?php if(!$clientId): ?>
    <div class="form-group"><label class="form-label">Client ID</label><input type="number" name="client_id" class="form-control" required></div>
    <?php else: ?>
    <input type="hidden" name="client_id" value="<?= $clientId ?>">
    <div style="font-size:13px;color:var(--fg2);margin-bottom:12px">To: <strong><?= e($client->first_name.' '.$client->last_name) ?></strong> &lt;<?= e($client->email) ?>&gt;</div>
    <?php endif; ?>
    <div class="form-group">
      <label class="form-label">Subject</label>
      <input type="text" name="email_subject" class="form-control" required maxlength="200">
    </div>
    <div class="form-group">
      <label class="form-label">Body (HTML)</label>
      <textarea name="email_body" class="form-control" rows="5" required placeholder="<p>Hi {first_name},</p><p>...</p>"></textarea>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-paper-plane"></i> Send Email</button>
  </form>
</div>

</div>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px;flex-wrap:wrap;gap:10px">
<form method="get">
  <?php if($clientId): ?><input type="hidden" name="client_id" value="<?= $clientId ?>"><?php endif; ?>
  <div class="filter-g"><label>Channel</label>
    <select name="channel" class="form-control" style="width:120px">
      <option value="">All</option>
      <?php foreach(array_keys($channelCfg) as $ch): ?>
      <option value="<?= $ch ?>" <?= $filterChannel===$ch?'selected':'' ?>><?= ucfirst($ch) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="filter-g"><label>Direction</label>
    <select name="dir" class="form-control" style="width:110px">
      <option value="">Both</option>
      <option value="outbound" <?= $filterDir==='outbound'?'selected':'' ?>>Outbound</option>
      <option value="inbound" <?= $filterDir==='inbound'?'selected':'' ?>>Inbound</option>
    </select>
  </div>
  <div class="filter-g"><label>From</label><input type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>"></div>
  <div class="filter-g"><label>To</label><input type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>"></div>
  <div class="filter-g"><label>Search</label><input type="text" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Subject, body, client…"></div>
  <div class="filter-g"><label>&nbsp;</label><div class="flex-row">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="client_comms<?= $clientId?'?client_id='.$clientId:'' ?>" class="btn btn-outline"><i class="fa-solid fa-xmark"></i></a>
  </div></div>
</form>
</div>

<!-- Communications Timeline -->
<div class="card">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-timeline"></i>Communications (<?= number_format($total) ?>)</h2>
    <span style="font-size:12px;color:var(--fg2)">Showing page <?= $page ?> of <?= $pages ?></span>
  </div>
  <?php if(!$rows): ?>
  <div class="empty"><i class="fa-solid fa-comments"></i><p>No communications found.</p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:0">
  <?php foreach($rows as $r):
    [$ico,$col] = $channelCfg[$r->channel] ?? ['fa-circle','#94a3b8'];
  ?>
  <div style="display:flex;gap:14px;padding:14px 16px;border-bottom:1px solid var(--bor)">
    <!-- Channel Icon -->
    <div style="width:38px;height:38px;border-radius:50%;background:<?= $col ?>18;border:2px solid <?= $col ?>40;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:2px">
      <i class="<?= $ico ?>" style="font-size:14px;color:<?= $col ?>"></i>
    </div>
    <!-- Content -->
    <div style="flex:1;min-width:0">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:3px">
        <?php if(!$clientId): ?>
        <a href="client_comms.php?client_id=<?= $r->client_id ?>" style="font-weight:700;color:var(--acc);font-size:13px">
          <?= e($r->first_name.' '.$r->last_name) ?>
        </a>
        <?php endif; ?>
        <span style="font-weight:600;font-size:12.5px"><?= e($r->subject ?: '(no subject)') ?></span>
        <span style="background:<?= $col ?>18;color:<?= $col ?>;border-radius:10px;padding:1px 7px;font-size:11px;white-space:nowrap">
          <?= ucfirst($r->channel) ?>
        </span>
        <span style="font-size:11px;color:<?= $r->direction==='outbound'?'#6c8cff':'#10b981' ?>">
          <?= $r->direction==='outbound' ? '↑ Outbound' : '↓ Inbound' ?>
        </span>
        <?= badge($r->status) ?>
      </div>
      <?php if($r->body): ?>
      <div style="font-size:12px;color:var(--fg2);line-height:1.5;max-height:60px;overflow:hidden;position:relative">
        <?= e(substr(strip_tags($r->body), 0, 200)) ?><?= strlen($r->body)>200?'…':'' ?>
      </div>
      <?php endif; ?>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px">
        <?= date('d M Y H:i', strtotime($r->created_at)) ?>
        <?php if($r->admin_name): ?> · by <strong><?= e($r->admin_name) ?></strong><?php endif; ?>
      </div>
    </div>
    <?php if(!$clientId): ?>
    <a href="client_view.php?id=<?= $r->client_id ?>" class="btn btn-xs btn-outline" style="flex-shrink:0"><i class="fa-solid fa-user"></i></a>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  </div>
  <?php if($pages>1): ?>
  <div class="pg">
    <div class="pg-btns">
      <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
      <a href="?<?= http_build_query(array_merge(['pg'=>$i], array_filter(['client_id'=>$clientId,'channel'=>$filterChannel,'dir'=>$filterDir,'q'=>$search,'date_from'=>$dateFrom,'date_to'=>$dateTo]))) ?>"
         class="pg-btn<?= $i===$page?' active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
