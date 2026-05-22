<?php
/**
 * Client Portal — Swap-Free / Islamic Account Request
 * Allows clients to request conversion of their account to swap-free (Islamic) trading.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';
$clientAccounts = getClientAccounts($client->id);
if ($client->mt5_login && !array_filter($clientAccounts, fn($a)=>(int)$a->mt5_login===(int)$client->mt5_login)) {
    $leg = new stdClass(); $leg->mt5_login=$client->mt5_login; $leg->is_primary=1; $leg->label='Primary';
    array_unshift($clientAccounts, $leg);
}

// Existing requests
$existingRequests = dbRows(
    "SELECT * FROM crm_islamic_requests WHERE client_id=? ORDER BY created_at DESC",
    [$client->id]
) ?: [];

$hasPendingRequest = (bool)array_filter($existingRequests, fn($r)=>$r->status==='pending');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $mt5Login = (int)($_POST['mt5_login'] ?? 0);
    $reason   = trim($_POST['reason'] ?? '');

    $validLogins = array_map(fn($a)=>(int)$a->mt5_login, $clientAccounts);

    if ($hasPendingRequest) {
        $msg = 'You already have a pending Islamic account request.'; $msgType = 'warning';
    } elseif (!in_array($mt5Login, $validLogins)) {
        $msg = 'Invalid MT5 account selected.'; $msgType = 'danger';
    } else {
        dbExec("INSERT INTO crm_islamic_requests (client_id, mt5_login, reason) VALUES (?,?,?)",
            [$client->id, $mt5Login, $reason]);
        notify('admin', 0, 'Islamic Account Request',
            "{$client->first_name} {$client->last_name} requested swap-free conversion for MT5 #{$mt5Login}.");
        fireEventNotification('islamic_account_request', [
            'client_id' => $client->id,
            'mt5_login' => $mt5Login,
        ]);
        $hasPendingRequest = true;
        $msg = 'Your request has been submitted. Our team will review it within 1 business day.'; $msgType = 'success';
        $existingRequests = dbRows("SELECT * FROM crm_islamic_requests WHERE client_id=? ORDER BY created_at DESC", [$client->id]) ?: [];
    }
}

$pageTitle = 'Islamic Account'; $pageSection = 'islamic_account';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-moon"></i>Islamic (Swap-Free) Account</h1>
    <div style="font-size:13px;color:var(--fg2)">Request conversion of your account to swap-free trading</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;align-items:start">

<!-- Info + Form -->
<div>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>What is a Swap-Free Account?</h2></div>
  <div style="padding:16px;display:flex;flex-direction:column;gap:14px">
    <?php foreach([
      ['fa-ban','No Overnight Swap Charges','Swap-free accounts do not incur overnight rollover fees (swap/interest) on open positions, making them compliant with Islamic finance principles.'],
      ['fa-equals','Same Trading Conditions','All other trading conditions remain identical — same spreads, leverage, instruments, and execution speed.'],
      ['fa-shield-halved','Shariah Compliant','Designed for Muslim traders who observe Islamic finance rules that prohibit earning or paying interest (riba).'],
      ['fa-clock','Same-Day Processing','Approved requests are typically processed within 1 business day.'],
    ] as [$ico,$t,$d]): ?>
    <div style="display:flex;gap:12px;align-items:flex-start">
      <div style="width:38px;height:38px;border-radius:9px;background:rgba(99,130,245,.1);display:flex;align-items:center;justify-content:center;flex-shrink:0;color:var(--acc)">
        <i class="fa-solid <?= $ico ?>"></i>
      </div>
      <div>
        <div style="font-weight:700;font-size:13px;margin-bottom:2px"><?= $t ?></div>
        <div style="font-size:12px;color:var(--fg2);line-height:1.5"><?= $d ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- Request Form -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Submit Request</h2></div>
  <?php if($hasPendingRequest): ?>
  <div style="padding:20px;text-align:center">
    <i class="fa-solid fa-clock" style="font-size:36px;color:#f59e0b;margin-bottom:12px;display:block"></i>
    <div style="font-size:15px;font-weight:700;color:#f59e0b;margin-bottom:6px">Request Pending</div>
    <div style="font-size:13px;color:var(--fg2)">Your request is under review. We'll notify you once it's processed.</div>
  </div>
  <?php else: ?>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <div class="form-group">
      <label class="form-label">Select Account to Convert *</label>
      <select name="mt5_login" class="form-control" required>
        <option value="">— Select MT5 account —</option>
        <?php foreach($clientAccounts as $acc): ?>
        <option value="<?= (int)$acc->mt5_login ?>">
          MT5 #<?= (int)$acc->mt5_login ?><?= $acc->is_primary?' (Primary)':'' ?><?= $acc->label?' — '.$acc->label:'' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label class="form-label">Reason / Declaration <small style="color:var(--fg2)">(optional)</small></label>
      <textarea name="reason" class="form-control" rows="3" maxlength="500"
                placeholder="e.g. I am a Muslim trader and require a swap-free account in accordance with Islamic finance principles."></textarea>
    </div>
    <div style="background:rgba(37,99,235,.07);border-radius:8px;padding:11px 14px;font-size:12.5px;color:var(--fg2);margin-bottom:14px">
      <i class="fa-solid fa-info-circle" style="color:var(--acc)"></i>
      By submitting this request, you confirm that you require a swap-free account based on your religious beliefs. Misuse of Islamic accounts may result in account restrictions.
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-moon"></i> Submit Islamic Account Request
    </button>
  </form>
  <?php endif; ?>
</div>
</div>

<!-- Request History -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>Request History</h2></div>
  <?php if(!$existingRequests): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No requests yet.</p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:1px">
  <?php foreach($existingRequests as $r): ?>
  <div style="padding:14px 16px;border-bottom:1px solid var(--bor)">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
      <div style="font-weight:700;font-size:13px">MT5 #<?= $r->mt5_login ?></div>
      <?php
        $stCfg = match($r->status) {
            'approved' => ['#10b981','fa-circle-check','Approved'],
            'rejected' => ['#ef4444','fa-circle-xmark','Rejected'],
            default    => ['#f59e0b','fa-clock','Pending Review'],
        };
      ?>
      <span style="background:<?= $stCfg[0] ?>18;color:<?= $stCfg[0] ?>;border:1px solid <?= $stCfg[0] ?>40;border-radius:12px;padding:3px 10px;font-size:11.5px;font-weight:700">
        <i class="fa-solid <?= $stCfg[1] ?>"></i> <?= $stCfg[2] ?>
      </span>
    </div>
    <?php if($r->reason): ?>
    <div style="font-size:12px;color:var(--fg2);margin-bottom:4px"><?= e(substr($r->reason,0,120)) ?></div>
    <?php endif; ?>
    <?php if($r->admin_note && $r->status !== 'pending'): ?>
    <div style="font-size:12px;background:var(--inp);padding:6px 10px;border-radius:6px;margin-top:6px">
      <i class="fa-solid fa-comment" style="color:var(--acc);font-size:11px"></i>
      <strong>Admin:</strong> <?= e($r->admin_note) ?>
    </div>
    <?php endif; ?>
    <div style="font-size:11px;color:var(--fg2);margin-top:6px"><?= date('d M Y H:i', strtotime($r->created_at)) ?></div>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
