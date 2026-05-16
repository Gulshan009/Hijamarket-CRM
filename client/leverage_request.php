<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$clientAccounts = getClientAccounts($client->id);

if (empty($clientAccounts)) {
    header('Location: index.php?err=no_mt5');
    exit;
}

// Determine which account to operate on
$selectedLogin = (int)($_REQUEST['mt5'] ?? 0);
if (!$selectedLogin || !array_filter($clientAccounts, fn($a) => (int)$a->mt5_login === $selectedLogin)) {
    $selectedLogin = (int)$clientAccounts[0]->mt5_login;
}

$msg = $msgType = '';

// Fetch current leverage from MT5
$mt5 = apiGet("/api/account/{$selectedLogin}");
$currentLev = (int)($mt5['leverage']??0);

// Check for existing pending request for this specific account
$pending = dbRow(
    "SELECT * FROM crm_leverage_requests WHERE client_id=? AND mt5_login=? AND status='pending' ORDER BY created_at DESC LIMIT 1",
    [$client->id, $selectedLogin]
);

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    if ($pending) {
        $msg='You already have a pending leverage request.'; $msgType='warning';
    } else {
        $req = (int)($_POST['requested_leverage']??0);
        $validLeverages = [1,2,5,10,20,25,50,100,200,400,500,1000];
        if (!in_array($req, $validLeverages)) {
            $msg='Invalid leverage value selected.'; $msgType='danger';
        } elseif ($req === $currentLev) {
            $msg='Requested leverage is the same as your current leverage.'; $msgType='warning';
        } else {
            $reason = trim($_POST['reason']??'');
            dbExec(
                "INSERT INTO crm_leverage_requests (client_id,mt5_login,current_leverage,requested_leverage,reason) VALUES (?,?,?,?,?)",
                [$client->id, $selectedLogin, $currentLev, $req, $reason]
            );
            logClientEvent($client->id,'LEVERAGE_REQUEST',"Requested leverage change on MT5 #$selectedLogin: 1:$currentLev → 1:$req");
            notify('admin', 0, 'Leverage Change Request',
                "{$client->first_name} {$client->last_name} (Login: {$selectedLogin}) requested leverage change from 1:{$currentLev} to 1:{$req}.");
            $msg='Leverage change request submitted successfully. An admin will review it shortly.';
            $msgType='success';
            $pending = dbRow("SELECT * FROM crm_leverage_requests WHERE client_id=? AND mt5_login=? AND status='pending' ORDER BY created_at DESC LIMIT 1",[$client->id, $selectedLogin]);
        }
    }
}

// Request history (all accounts)
$history = dbRows(
    "SELECT * FROM crm_leverage_requests WHERE client_id=? ORDER BY created_at DESC LIMIT 20",
    [$client->id]
);

$pageTitle='Leverage Change Request'; $pageSection='leverage_request';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-sliders"></i>Leverage Change Request</h1></div>
</div>

<?php if(count($clientAccounts)>1): ?>
<div class="card" style="margin-bottom:14px;padding:12px 16px">
  <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <label style="font-size:13px;font-weight:600;color:var(--fg2)"><i class="fa-solid fa-server"></i> Account:</label>
    <select name="mt5" class="form-control" style="width:200px" onchange="this.form.submit()">
      <?php foreach($clientAccounts as $_a): ?>
      <option value="<?= $_a->mt5_login ?>" <?= (int)$_a->mt5_login===$selectedLogin?'selected':'' ?>>
        #<?= $_a->mt5_login ?><?= $_a->label?' - '.e($_a->label):'' ?><?= $_a->is_primary?' \u2b50':'' ?>
      </option>
      <?php endforeach; ?>
    </select>
  </form>
</div>
<?php endif; ?>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= $msg ?></div><?php endif; ?>

<div class="grid-2" style="gap:18px;align-items:start">

<div>
<!-- Current Leverage -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Current Leverage</h2></div>
  <div class="card-padded" style="text-align:center">
    <div style="font-size:48px;font-weight:800;color:var(--acc);line-height:1">
      1:<?= $currentLev ?: '—' ?>
    </div>
    <div style="color:var(--fg2);font-size:13px;margin-top:8px">MT5 Login: <?= $selectedLogin ?></div>
    <?php if($pending): ?>
    <div style="margin-top:14px;padding:10px 14px;border-radius:8px;background:rgba(234,179,8,.08);border:1px solid rgba(234,179,8,.3);font-size:13px">
      <i class="fa-solid fa-clock" style="color:#eab308"></i>
      Pending request: 1:<?= $pending->current_leverage ?> → <strong>1:<?= $pending->requested_leverage ?></strong>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- Submit Request -->
<?php if(!$pending): ?>
<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Request Leverage Change</h2></div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="mt5" value="<?= $selectedLogin ?>">
    <div class="form-group">
      <label class="form-label">New Leverage</label>
      <select name="requested_leverage" class="form-control" required>
        <option value="">— Select leverage —</option>
        <?php foreach([1,2,5,10,20,25,50,100,200,400,500,1000] as $lv): ?>
        <option value="<?= $lv ?>" <?= $lv===$currentLev?'disabled':'' ?>>
          1:<?= $lv ?><?= $lv===$currentLev?' (current)':'' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label class="form-label">Reason (optional)</label>
      <textarea name="reason" class="form-control" rows="3" placeholder="Briefly explain why you need this leverage change..."></textarea>
    </div>
    <div style="padding:12px;border-radius:8px;background:rgba(239,68,68,.06);border:1px solid rgba(239,68,68,.2);font-size:12px;color:var(--fg2);margin-bottom:16px">
      <i class="fa-solid fa-triangle-exclamation" style="color:var(--red)"></i>
      <strong style="color:var(--fg)">Risk Warning:</strong> Higher leverage increases both potential profits and losses. Please ensure you understand the risks involved before requesting higher leverage.
    </div>
    <button type="submit" class="btn btn-primary btn-block">
      <i class="fa-solid fa-paper-plane"></i> Submit Request
    </button>
  </form>
</div>
<?php else: ?>
<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-hourglass"></i>Pending Request</h2></div>
  <div class="card-padded">
    <div class="info-table">
      <div class="info-row"><div class="info-key">Requested</div><div class="info-val">1:<?= $pending->requested_leverage ?></div></div>
      <div class="info-row"><div class="info-key">Submitted</div><div class="info-val"><?= date('d M Y H:i',strtotime($pending->created_at)) ?></div></div>
      <div class="info-row"><div class="info-key">Status</div><div class="info-val"><?= badge('pending') ?></div></div>
    </div>
    <p style="font-size:12px;color:var(--fg2);margin-top:12px">Your request is under review. You will be notified once it is processed.</p>
  </div>
</div>
<?php endif; ?>
</div>

<!-- History -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Request History</h2></div>
  <?php if(!$history): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No leverage requests yet.</p></div>
  <?php else: ?>
  <table>
    <thead><tr><th>Date</th><th>MT5</th><th>From</th><th>To</th><th>Status</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach($history as $h): ?>
    <tr>
      <td class="tbl-sub"><?= date('d M Y',strtotime($h->created_at)) ?></td>
      <td style="font-family:monospace;font-size:12px">#<?= $h->mt5_login ?></td>
      <td>1:<?= $h->current_leverage ?></td>
      <td class="fw-600">1:<?= $h->requested_leverage ?></td>
      <td><?= badge($h->status) ?></td>
      <td class="tbl-sub"><?= e($h->admin_note??'—') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

</div>
<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
