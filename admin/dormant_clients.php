<?php
/**
 * Admin — Dormant Client Reactivation
 * Identify clients who haven't traded or deposited in N days.
 * Send targeted reactivation emails and track responses.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'mark_dormant') {
        // Mark clients as dormant based on threshold
        $days = max(30, (int)($_POST['dormant_days'] ?? 60));
        $cutoff = date('Y-m-d', strtotime("-{$days} days"));
        $count = dbAffect(
            "UPDATE crm_clients SET is_dormant=1, dormant_since=CURDATE()
             WHERE status='active'
             AND is_dormant=0
             AND (last_deposit_at IS NULL OR last_deposit_at < ?)
             AND (last_trade_at IS NULL OR last_trade_at < ?)
             AND id NOT IN (SELECT DISTINCT client_id FROM crm_deposits WHERE status='approved' AND created_at > ?)",
            [$cutoff, $cutoff, $cutoff]
        );
        $msg = "Marked $count client(s) as dormant (inactive for {$days}+ days)."; $msgType = 'success';

    } elseif ($act === 'send_campaign' && !isDemoMode()) {
        $ids      = array_map('intval', (array)($_POST['sel'] ?? []));
        $campaign = trim($_POST['campaign_name'] ?? 'Reactivation Campaign');
        $subject  = trim($_POST['subject'] ?? 'We miss you! Come back and trade with us.');
        $bodyTpl  = trim($_POST['body_html'] ?? '');

        if (!$ids) { $msg = 'No clients selected.'; $msgType = 'warning'; goto skip_campaign; }
        if (!$bodyTpl) { $msg = 'Email body is required.'; $msgType = 'danger'; goto skip_campaign; }

        $brand = defined('CRM_BRAND') ? CRM_BRAND : 'Platform';
        $sent = $failed = 0;
        foreach ($ids as $cid) {
            $c = dbRow("SELECT id, first_name, last_name, email FROM crm_clients WHERE id=? AND status='active'", [$cid]);
            if (!$c) continue;
            $body = str_replace(['{first_name}','{brand}'], [$c->first_name, $brand], $bodyTpl);
            $full = emailTemplate($subject, "<p>Hi {$c->first_name},</p>{$body}", $brand);
            if (sendEmail($c->email, $subject, $full, $c->first_name.' '.$c->last_name)) {
                dbExec("INSERT INTO crm_reactivation_log (client_id, campaign) VALUES (?,?)", [$cid, $campaign]);
                $sent++;
            } else { $failed++; }
        }
        audit($admin->id, $admin->name, 'reactivation_campaign', 'system', 0,
            "Sent '$campaign' to $sent dormant clients");
        $msg = "Campaign sent to $sent client(s).".($failed?" ($failed failed)":''); $msgType = 'success';
        skip_campaign:;
    }
}

// Dormant client list
$dormantDays = max(30, (int)($_GET['days'] ?? 60));
$cutoff = date('Y-m-d', strtotime("-{$dormantDays} days"));
$sortBy = in_array($_GET['sort']??'', ['name','last_deposit','last_trade','dormant_since','deposits']) ? $_GET['sort'] : 'dormant_since';
$sortMap = ['name'=>'c.first_name','last_deposit'=>'c.last_deposit_at','last_trade'=>'c.last_trade_at','dormant_since'=>'c.dormant_since','deposits'=>'total_dep'];
$sortCol = $sortMap[$sortBy] ?? 'c.dormant_since';

$dormantClients = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.country, c.is_dormant,
            c.dormant_since, c.last_deposit_at, c.last_trade_at, c.last_login_at,
            c.ib_id, ib.name AS ib_name,
            COALESCE((SELECT SUM(d.amount) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved'),0) AS total_dep,
            (SELECT COUNT(*) FROM crm_reactivation_log rl WHERE rl.client_id=c.id) AS campaigns_sent
     FROM crm_clients c
     LEFT JOIN crm_ibs ib ON ib.id=c.ib_id
     WHERE c.status='active'
       AND (c.last_deposit_at IS NULL OR c.last_deposit_at < ?)
       AND (c.last_trade_at   IS NULL OR c.last_trade_at < ?)
     ORDER BY $sortCol ASC, c.id
     LIMIT 200",
    [$cutoff, $cutoff]
);

$totalDormant = count($dormantClients);
$totalDep     = array_sum(array_map(fn($c)=>(float)$c->total_dep, $dormantClients));
$neverDeposited = count(array_filter($dormantClients, fn($c)=>(float)$c->total_dep == 0));

// Pre-built campaign templates
$templates = [
    'comeback' => [
        'name'    => 'Come Back Campaign',
        'subject' => "We miss you — exclusive offer inside! — {brand}",
        'body'    => "<p>It's been a while since we last saw you in the markets!</p><p>As a valued client, we want to offer you something special to welcome you back. Log in now to discover your exclusive offer.</p><p style='text-align:center;margin:20px 0'><a href='".USER_URL."/client/index' style='background:#6c8cff;color:#fff;padding:12px 24px;border-radius:8px;text-decoration:none;font-weight:700'>Return to Trading →</a></p><p>The markets don't wait — come back and seize your next opportunity.</p>",
    ],
    'market_update' => [
        'name'    => 'Market Update',
        'subject' => "Big market moves this week — don't miss out",
        'body'    => "<p>There's a lot happening in the markets right now. Here's your weekly snapshot of what to watch:</p><ul><li>Volatility is elevated across major pairs</li><li>Key economic events this week</li><li>Opportunities in commodities and indices</li></ul><p>Log back into your account and start trading today.</p>",
    ],
    'deposit_bonus' => [
        'name'    => 'Deposit Bonus',
        'subject' => "Limited time: bonus on your next deposit",
        'body'    => "<p>We have a special offer exclusively for returning clients like you.</p><p><strong>Make a deposit this week and receive a bonus on your account.</strong></p><p style='text-align:center;margin:20px 0'><a href='".USER_URL."/client/deposit' style='background:#10b981;color:#fff;padding:12px 24px;border-radius:8px;text-decoration:none;font-weight:700'>Deposit & Claim Bonus →</a></p><p>Terms and conditions apply. Offer expires soon.</p>",
    ],
];

$pageTitle = 'Dormant Clients'; $pageSection = 'dormant_clients';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-clock"></i>Dormant Client Reactivation</h1>
    <div style="font-size:13px;color:var(--fg2)">Identify and re-engage inactive clients with targeted campaigns</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card orange"><div class="val"><?= number_format($totalDormant) ?></div><div class="lbl">Dormant Clients</div></div>
  <div class="stat-card"><div class="val"><?= number_format($neverDeposited) ?></div><div class="lbl">Never Deposited</div></div>
  <div class="stat-card green"><div class="val"><?= money($totalDep) ?></div><div class="lbl">Total Deposited (Dormant)</div></div>
  <div class="stat-card blue"><div class="val"><?= $dormantDays ?> days</div><div class="lbl">Inactivity Threshold</div></div>
</div>

<!-- Controls -->
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px;align-items:flex-end">
  <!-- Threshold selector -->
  <form method="get" style="display:flex;gap:8px;align-items:flex-end">
    <div class="form-group" style="margin:0">
      <label class="form-label" style="font-size:11.5px">Inactivity Threshold (days)</label>
      <select name="days" class="form-control" style="width:120px" onchange="this.form.submit()">
        <?php foreach([30,45,60,90,120,180] as $d): ?>
        <option value="<?= $d ?>" <?= $dormantDays===$d?'selected':'' ?>><?= $d ?> days</option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group" style="margin:0">
      <label class="form-label" style="font-size:11.5px">Sort by</label>
      <select name="sort" class="form-control" style="width:120px" onchange="this.form.submit()">
        <option value="dormant_since" <?= $sortBy==='dormant_since'?'selected':'' ?>>Dormant Since</option>
        <option value="deposits" <?= $sortBy==='deposits'?'selected':'' ?>>Total Deposits</option>
        <option value="last_deposit" <?= $sortBy==='last_deposit'?'selected':'' ?>>Last Deposit</option>
        <option value="name" <?= $sortBy==='name'?'selected':'' ?>>Name</option>
      </select>
    </div>
  </form>

  <!-- Mark dormant button -->
  <form method="post" style="display:flex;gap:8px;align-items:flex-end">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="mark_dormant">
    <input type="hidden" name="dormant_days" value="<?= $dormantDays ?>">
    <button type="submit" class="btn btn-outline" style="font-size:13px">
      <i class="fa-solid fa-flag"></i> Flag All as Dormant
    </button>
  </form>
</div>

<!-- Client Table + Campaign Form -->
<form method="post" id="campaign-form">
<?= csrf_field() ?>
<input type="hidden" name="action" value="send_campaign">

<div class="card" style="margin-bottom:14px">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-users"></i>Dormant Clients (<?= $totalDormant ?>)</h2>
    <div style="display:flex;gap:8px">
      <label style="display:flex;align-items:center;gap:6px;font-size:12px;cursor:pointer">
        <input type="checkbox" id="sel-all" onchange="document.querySelectorAll('[name=\'sel[]\']').forEach(c=>c.checked=this.checked)">
        Select All
      </label>
    </div>
  </div>
  <?php if(!$dormantClients): ?>
  <div class="empty"><i class="fa-solid fa-check-circle" style="color:#10b981"></i><p>No dormant clients for the selected threshold.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th style="width:30px"></th>
    <th>Client</th>
    <th>Country</th>
    <th>IB</th>
    <th>Total Deposited</th>
    <th>Last Deposit</th>
    <th>Last Login</th>
    <th>Dormant Since</th>
    <th>Campaigns</th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php foreach($dormantClients as $c): ?>
  <tr>
    <td><input type="checkbox" name="sel[]" value="<?= $c->id ?>"></td>
    <td>
      <a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc);font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></a>
      <div style="font-size:11px;color:var(--fg2)"><?= e($c->email) ?></div>
    </td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($c->country ?? '—') ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($c->ib_name ?? '—') ?></td>
    <td style="font-weight:700;color:<?= (float)$c->total_dep > 0 ? 'var(--fg)' : '#ef4444' ?>">
      <?= money($c->total_dep) ?>
    </td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= $c->last_deposit_at ? date('d M Y', strtotime($c->last_deposit_at)) : '<span style="color:#ef4444">Never</span>' ?></td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= $c->last_login_at ? date('d M Y', strtotime($c->last_login_at)) : '—' ?></td>
    <td style="font-size:11.5px;color:#f59e0b"><?= $c->dormant_since ? date('d M Y', strtotime($c->dormant_since)) : '—' ?></td>
    <td style="text-align:center;font-size:12px"><?= $c->campaigns_sent > 0 ? '<span style="color:var(--acc)">'.$c->campaigns_sent.'</span>' : '—' ?></td>
    <td><a href="client_view.php?id=<?= $c->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-eye"></i></a></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<!-- Campaign Composer -->
<?php if($dormantClients && !isDemoMode()): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Send Reactivation Campaign to Selected</h2></div>
  <div style="padding:16px;display:grid;grid-template-columns:1fr 1fr;gap:16px">
    <div>
      <div class="form-group">
        <label class="form-label">Campaign Name <small style="color:var(--fg2)">(internal reference)</small></label>
        <input type="text" name="campaign_name" class="form-control" value="Reactivation <?= date('M Y') ?>" maxlength="100">
      </div>
      <div class="form-group">
        <label class="form-label">Email Subject</label>
        <input type="text" name="subject" class="form-control" value="We miss you — come back and trade!" maxlength="200">
      </div>
      <div class="form-group">
        <label class="form-label">Message Body (HTML)</label>
        <textarea name="body_html" class="form-control" rows="6" required
                  placeholder="Use {first_name} and {brand} for personalisation"
                  id="camp-body"></textarea>
      </div>
    </div>
    <div>
      <div class="form-label" style="margin-bottom:8px">Quick Templates</div>
      <?php foreach($templates as $key=>$tpl): ?>
      <button type="button" onclick="applyTpl(<?= json_encode($tpl['subject']) ?>,<?= json_encode($tpl['body']) ?>)"
              class="btn btn-sm btn-outline" style="width:100%;text-align:left;margin-bottom:8px;font-size:12.5px">
        <i class="fa-solid fa-wand-magic-sparkles" style="color:var(--acc)"></i> <?= e($tpl['name']) ?>
      </button>
      <?php endforeach; ?>
      <div style="background:rgba(245,158,11,.1);border:1px solid rgba(245,158,11,.25);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--fg2);margin-top:8px">
        <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b"></i>
        Campaign will be sent to all <strong>selected</strong> clients in the table above.
      </div>
    </div>
  </div>
  <div style="padding:0 16px 16px">
    <button type="submit" class="btn btn-primary" onclick="return confirmCampaign()">
      <i class="fa-solid fa-paper-plane"></i> Send Campaign
    </button>
  </div>
</div>
<?php endif; ?>

</form>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function applyTpl(subject, body) {
  document.querySelector('[name=subject]').value = subject.replace('{brand}','<?= e(defined("CRM_BRAND")?CRM_BRAND:"Platform") ?>');
  document.getElementById('camp-body').value = body;
}
function confirmCampaign() {
  var sel = document.querySelectorAll('[name="sel[]"]:checked');
  if (!sel.length) { alert('Please select at least one client.'); return false; }
  var subj = document.querySelector('[name=subject]').value;
  return confirm('Send reactivation email to ' + sel.length + ' client(s)?\n\nSubject: ' + subj + '\n\nThis cannot be undone.');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
