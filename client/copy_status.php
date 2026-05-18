﻿<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// Load all client accounts and determine selected
$clientAccounts = getClientAccounts($client->id);
$selectedLogin = (int)($_REQUEST['mt5'] ?? 0);
if (!$selectedLogin || !array_filter($clientAccounts, fn($a) => (int)$a->mt5_login === $selectedLogin)) {
    $selectedLogin = $client->mt5_login ? (int)$client->mt5_login : ((int)($clientAccounts[0]->mt5_login ?? 0));
}

// Master account (loaded early — needed by payout POST handler)
$masterAcc = $selectedLogin ? dbRow(
    "SELECT * FROM crm_master_accounts WHERE client_id=? OR mt5_login=? LIMIT 1",
    [$client->id, $selectedLogin]) : null;

// â"€â"€ AJAX: unsubscribe â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax']) && csrf_check()) {
    header('Content-Type: application/json');
    $act = $_POST['action'] ?? '';

    if ($act === 'unsubscribe' && $selectedLogin) {
        $subId = (int)($_POST['sub_id'] ?? 0);
        if (!$subId) { echo json_encode(['ok'=>false,'msg'=>'Invalid subscription']); exit; }
        // Verify this subscription belongs to this client (follower check)
        $chk = apiGet("/api/copytrading/subscriptions/{$subId}");
        $subOwner = (int)($chk['subscription']['followerLogin'] ?? $chk['followerLogin'] ?? 0);
        // Check against all client accounts
        $clientLogins = array_map(fn($a) => (int)$a->mt5_login, $clientAccounts);
        if (!in_array($subOwner, $clientLogins)) {
            echo json_encode(['ok'=>false,'msg'=>'Permission denied']); exit;
        }
        $r = apiDelete("/api/copytrading/subscriptions/$subId");
        echo json_encode(['ok'=>!isset($r['error']),'msg'=>$r['message']??$r['error']??'Unsubscribed']);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// â"€â"€ Handle subscribe form â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax']) && csrf_check()) {
    $act = $_POST['action'] ?? '';
    if ($act === 'subscribe' && $selectedLogin) {
        $masterLogin = (int)($_POST['master_login'] ?? 0);
        $copyMode    = in_array($_POST['copy_mode'] ?? '', ['ratio','fixed','equity']) ? $_POST['copy_mode'] : 'ratio';
        $lotMult     = max(0.01, (float)($_POST['lot_multiplier'] ?? 1.0));
        $fixedLots   = max(0, (float)($_POST['fixed_lots'] ?? 0));
        $copySLTP    = !empty($_POST['copy_sltp']);
        $reverse     = !empty($_POST['reverse']);

        if (!$masterLogin) {
            $msg = 'Please enter a valid Master login number.'; $msgType = 'danger';
        } elseif ($masterLogin === $selectedLogin) {
            $msg = 'You cannot copy your own account.'; $msgType = 'danger';
        } else {
            // Verify master exists
            $masterAcct = apiGet("/api/account/$masterLogin");
            if (!($masterAcct['success'] ?? false)) {
                $msg = 'Master account #'.$masterLogin.' not found on the MT5 server.'; $msgType = 'danger';
            } else {
                $payload = [
                    'masterLogin'   => $masterLogin,
                    'followerLogin' => $selectedLogin,
                    'followerName'  => trim($client->first_name.' '.$client->last_name),
                    'copyMode'      => $copyMode,
                    'lotMultiplier' => $lotMult,
                    'fixedLots'     => $fixedLots,
                    'copySLTP'      => $copySLTP,
                    'reverse'       => $reverse,
                ];
                $r = apiPost('/api/copytrading/subscribe', $payload);
                if (isset($r['subscription']) || ($r['success'] ?? false)) {
                    notify('client', $client->id, 'Copy Trading Activated',
                        "You are now copying master account #$masterLogin.");
                    notify('admin', 0, 'New Copy Subscription',
                        "{$client->first_name} {$client->last_name} subscribed to copy master #$masterLogin.",
                        ADMIN_URL.'/copy_trading');
                    $msg = "Successfully subscribed to copy master account <strong>#$masterLogin</strong>!";
                    $msgType = 'success';
                } else {
                    $msg = 'Failed to create subscription: '.e($r['message'] ?? $r['error'] ?? 'API error');
                    $msgType = 'danger';
                }
            }
        }
    }
    if ($act === 'request_payout' && $masterAcc) {
        $masterPayout = dbRow(
            "SELECT * FROM crm_master_withdrawals WHERE master_id=? AND status='pending' LIMIT 1",
            [(int)$masterAcc->id]);
        if ($masterPayout) {
            $msg = 'You already have a pending payout request. Please wait for it to be processed.';
            $msgType = 'warning';
        } else {
            $amount  = (float)($_POST['amount'] ?? 0);
            $avail   = max(0, (float)$masterAcc->total_earned - (float)$masterAcc->withdrawn);
            if ($amount < 10) {
                $msg = 'Minimum payout amount is $10.'; $msgType = 'danger';
            } elseif ($amount > $avail) {
                $msg = 'Requested amount exceeds available balance ($'.number_format($avail,2).').'; $msgType = 'danger';
            } else {
                $method  = trim($_POST['method'] ?? '');
                $details = trim($_POST['account_details'] ?? '');
                dbExec(
                    "INSERT INTO crm_master_withdrawals (master_id, amount, method, account_details) VALUES (?,?,?,?)",
                    [(int)$masterAcc->id, $amount, $method, $details]);
                notify('admin', 0, 'Master Payout Request',
                    "{$client->first_name} {$client->last_name} requested a performance fee payout of \${$amount}.",
                    ADMIN_URL.'/copy_trading');
                $msg = 'Payout request of $'.number_format($amount,2).' submitted. Admin will process it within 1 - 2 business days.';
                $msgType = 'success';
                $masterPayout = dbRow("SELECT * FROM crm_master_withdrawals WHERE master_id=? AND status='pending' LIMIT 1",[(int)$masterAcc->id]);
            }
        }
    }
}

// â"€â"€ Load live data â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
$subscriptions = $masterSubs = $openPos = [];
$acct          = [];

if ($selectedLogin) {
    $r          = apiGet("/api/copytrading/subscriptions/follower/{$selectedLogin}");
    $subscriptions = $r['subscriptions'] ?? [];

    $masterR    = apiGet("/api/copytrading/subscriptions/master/{$selectedLogin}");
    $masterSubs = $masterR['subscriptions'] ?? [];

    $acct       = apiGet("/api/account/{$selectedLogin}");
    $posR       = apiGet("/api/position/{$selectedLogin}");
    $openPos    = $posR['positions'] ?? [];
}

// â"€â"€ Master earnings & payout data â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€
$masterEarnings     = [];
$masterPayout     ??= null;  // may already be set by POST handler
$masterAvailable    = 0;
$masterThisMonth    = 0;
$masterFollowerCount = 0;
if ($masterAcc) {
    $masterEarnings = dbRows(
        "SELECT * FROM crm_master_earnings WHERE master_id=? ORDER BY deal_closed_at DESC LIMIT 20",
        [(int)$masterAcc->id]);
    if (!isset($masterPayout)) {
        $masterPayout = dbRow(
            "SELECT * FROM crm_master_withdrawals WHERE master_id=? AND status='pending' LIMIT 1",
            [(int)$masterAcc->id]);
    }
    $masterAvailable = max(0, (float)$masterAcc->total_earned - (float)$masterAcc->withdrawn);
    $masterThisMonth = (float)dbVal(
        "SELECT COALESCE(SUM(fee_amount),0) FROM crm_master_earnings
         WHERE master_id=? AND MONTH(deal_closed_at)=MONTH(NOW()) AND YEAR(deal_closed_at)=YEAR(NOW())",
        [(int)$masterAcc->id]);
    if ($selectedLogin && empty($masterSubs)) {
        $mfr = apiGet("/api/copytrading/subscriptions/master/{$selectedLogin}");
        $masterFollowerCount = count($mfr['subscriptions'] ?? []);
    } else {
        $masterFollowerCount = count($masterSubs);
    }
}

$pageTitle = 'Copy Trading'; $pageSection = 'copy_status';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-copy"></i>Copy Trading</h1>
    <div class="breadcrumb">Manage your copy trading subscriptions</div>
  </div>
  <?php if ($selectedLogin && empty($subscriptions)): ?>
  <button class="btn btn-primary" onclick="document.getElementById('modal-subscribe').classList.add('open')">
    <i class="fa-solid fa-plus"></i> Subscribe to a Master
  </button>
  <?php endif; ?>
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

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>" style="margin-bottom:18px"><i class="fa-solid fa-circle-info"></i> <?= $msg ?></div>
<?php endif; ?>

<?php if (!$selectedLogin): ?>
<div class="alert alert-info">
  <i class="fa-solid fa-info-circle"></i>
  You need a trading account before using copy trading.
  <a href="trading_accounts.php" style="color:#fff;font-weight:600;margin-left:6px">Open one now →</a>
</div>
<?php else: ?>

<!-- Account stats strip -->
<?php if (!empty($acct) && !isset($acct['error'])): ?>
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-bottom:18px">
  <div class="stat-card green"><div class="val">$<?= number_format((float)($acct['balance']??0),2) ?></div><div class="lbl">Balance</div></div>
  <div class="stat-card <?= (float)($acct['equity']??0)>=(float)($acct['balance']??0)?'green':'red' ?>"><div class="val">$<?= number_format((float)($acct['equity']??0),2) ?></div><div class="lbl">Equity</div></div>
  <div class="stat-card"><div class="val">$<?= number_format((float)($acct['freeMargin']??$acct['margin']??0),2) ?></div><div class="lbl">Free Margin</div></div>
  <div class="stat-card purple"><div class="val"><?= count($openPos) ?></div><div class="lbl">Open Positions</div></div>
  <div class="stat-card <?= count($subscriptions)?'green':'' ?>"><div class="val"><?= count($subscriptions) ?></div><div class="lbl">Subscriptions</div></div>
  <?php if (!empty($masterSubs)): ?>
  <div class="stat-card orange"><div class="val"><?= count($masterSubs) ?></div><div class="lbl">Your Followers</div></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- â"€â"€ MASTER ACCOUNT PANEL â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php if ($masterAcc): ?>
<div class="card" style="margin-bottom:18px;border:1px solid rgba(245,158,11,0.25)">
  <div class="card-header" style="border-bottom:1px solid rgba(245,158,11,0.15)">
    <h2 style="color:#f59e0b"><i class="fa-solid fa-crown"></i> Master Account</h2>
    <?= badge($masterAcc->status) ?>
  </div>
  <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(120px,1fr));margin:14px 0 8px;padding:0 4px">
    <div class="stat-card green"><div class="val">$<?= number_format((float)$masterAcc->total_earned,2) ?></div><div class="lbl">Total Earned</div></div>
    <div class="stat-card orange"><div class="val">$<?= number_format($masterAvailable,2) ?></div><div class="lbl">Available</div></div>
    <div class="stat-card"><div class="val">$<?= number_format($masterThisMonth,2) ?></div><div class="lbl">This Month</div></div>
    <div class="stat-card purple"><div class="val"><?= $masterFollowerCount ?></div><div class="lbl">Followers</div></div>
    <div class="stat-card"><div class="val"><?= number_format((float)$masterAcc->performance_fee_pct,1) ?>%</div><div class="lbl">Your Fee Rate</div></div>
  </div>
  <div style="padding:0 4px 12px">
    <?php if ($masterPayout): ?>
    <div class="alert alert-info" style="font-size:13px;margin-bottom:0">
      <i class="fa-solid fa-clock"></i>
      Payout of <strong>$<?= number_format((float)$masterPayout->amount,2) ?></strong> is pending review.
    </div>
    <?php elseif ($masterAvailable >= 10): ?>
    <button class="btn btn-primary" onclick="document.getElementById('modal-payout').classList.add('open')">
      <i class="fa-solid fa-money-bill-transfer"></i> Request Payout &mdash; $<?= number_format($masterAvailable,2) ?> available
    </button>
    <?php else: ?>
    <p style="font-size:13px;color:var(--fg2);margin:4px 0">Minimum payout is $10. Keep earning!</p>
    <?php endif; ?>
  </div>
  <?php if (!empty($masterEarnings)): ?>
  <div style="border-top:1px solid var(--bor);padding:10px 16px 6px;font-weight:600;font-size:13px">
    <i class="fa-solid fa-receipt"></i> Recent Earnings
  </div>
  <div style="overflow-x:auto">
  <table class="data-table">
    <thead><tr><th>Date</th><th>Follower MT5</th><th>Symbol</th><th>Follower Profit</th><th>Your Fee (<?= $masterAcc->performance_fee_pct ?>%)</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($masterEarnings as $me): ?>
    <tr>
      <td style="font-size:11px;color:var(--fg2)"><?= $me->deal_closed_at ? date('d M Y',strtotime($me->deal_closed_at)) : ' - ' ?></td>
      <td style="font-family:monospace">#<?= $me->follower_mt5_login ?></td>
      <td><?= e($me->symbol ?: ' - ') ?></td>
      <td class="text-green">$<?= number_format((float)$me->follower_profit,2) ?></td>
      <td style="font-weight:700;color:#f59e0b">$<?= number_format((float)$me->fee_amount,2) ?></td>
      <td><?= badge($me->status) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php else: ?>
  <div style="padding:12px 16px;font-size:13px;color:var(--fg2);border-top:1px solid var(--bor)">
    <i class="fa-solid fa-info-circle"></i> No earnings recorded yet. Earnings appear here after admin syncs your follower deals.
  </div>
  <?php endif; ?>
</div>
<?php endif; // $masterAcc ?>

<!-- â"€â"€ SUBSCRIPTIONS AS FOLLOWER â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<div class="card" style="margin-bottom:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-users"></i>
      <?= count($subscriptions) ? 'Copying '.count($subscriptions).' master'.( count($subscriptions)!=1?'s':'') : 'Copy Subscriptions' ?>
    </h2>
    <?php if (!empty($subscriptions)): ?>
    <button class="btn btn-sm btn-primary" onclick="document.getElementById('modal-subscribe').classList.add('open')">
      <i class="fa-solid fa-plus"></i> Add Another
    </button>
    <?php endif; ?>
  </div>

  <?php if (empty($subscriptions)): ?>
  <div class="empty" style="padding:36px">
    <i class="fa-solid fa-copy" style="font-size:40px;color:var(--fg2);margin-bottom:12px;display:block"></i>
    <p style="font-size:15px;font-weight:600;margin-bottom:6px">Not copying any master yet</p>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:18px">Enter a master account login number to start automatically copying their trades.</p>
    <button class="btn btn-primary" onclick="document.getElementById('modal-subscribe').classList.add('open')">
      <i class="fa-solid fa-plus"></i> Subscribe to a Master
    </button>
  </div>
  <?php else: ?>
  <div style="overflow-x:auto">
    <table class="data-table">
      <thead>
        <tr><th>Master Login</th><th>Mode</th><th>Lots / Multiplier</th><th>Fees</th><th>Status</th><th>Subscribed</th><th>Action</th></tr>
      </thead>
      <tbody>
      <?php foreach ($subscriptions as $sub):
        $isActive = $sub['isActive'] ?? false;
      ?>
      <tr>
        <td>
          <code style="font-size:15px;font-weight:700;color:var(--acc)">#<?= (int)$sub['masterLogin'] ?></code>
        </td>
        <td style="font-size:13px">
          <?= e(ucfirst($sub['copyMode'] ?? 'proportional')) ?>
          <?php if ($sub['reverse'] ?? false): ?><br><span class="badge badge-warning" style="font-size:10px">Reverse</span><?php endif; ?>
          <?php if (!empty($sub['symbolFilter'])): ?><div style="font-size:10px;color:var(--fg2)">Filter: <?= e($sub['symbolFilter']) ?></div><?php endif; ?>
        </td>
        <td style="font-size:13px">
          <?php if (($sub['fixedLots'] ?? 0) > 0): ?>
          Fixed: <strong><?= $sub['fixedLots'] ?></strong>
          <?php else: ?>
          Multiplier: <strong><?= $sub['lotMultiplier'] ?? 1 ?>Ã—</strong>
          <?php endif; ?>
        </td>
        <td style="font-size:12px">
          <?php if (($sub['adminFeePercent'] ?? 0) > 0 || ($sub['instantFeePercent'] ?? 0) > 0): ?>
            <?php if ($sub['adminFeePercent'] ?? 0): ?><div>Admin: <?= $sub['adminFeePercent'] ?>%</div><?php endif; ?>
            <?php if ($sub['instantFeePercent'] ?? 0): ?><div>Instant: <?= $sub['instantFeePercent'] ?>%</div><?php endif; ?>
          <?php else: ?><span style="color:var(--fg2)">No fee</span><?php endif; ?>
        </td>
        <td>
          <span class="badge badge-<?= $isActive ? 'active' : 'warning' ?>"><?= $isActive ? 'Copying' : 'Paused' ?></span>
        </td>
        <td style="font-size:11px;color:var(--fg2)">
          <?= isset($sub['createdAt']) ? date('d M Y', strtotime($sub['createdAt'])) : ' - ' ?>
        </td>
        <td>
          <button class="btn btn-xs btn-danger" onclick="unsubscribe(<?= $sub['id'] ?>, <?= (int)$sub['masterLogin'] ?>, this)">
            <i class="fa-solid fa-link-slash"></i> Unsubscribe
          </button>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<!-- â"€â"€ AS MASTER â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php if (!empty($masterSubs)): ?>
<div class="card" style="margin-bottom:18px">
  <div class="card-header">
    <h2><i class="fa-solid fa-crown" style="color:#f59e0b"></i> Your Followers (<?= count($masterSubs) ?>)</h2>
  </div>
  <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th>Follower Login</th><th>Name</th><th>Mode</th><th>Lots</th><th>Status</th><th>Since</th></tr></thead>
      <tbody>
      <?php foreach ($masterSubs as $sub): ?>
      <tr>
        <td style="font-family:monospace;font-weight:600">#<?= (int)$sub['followerLogin'] ?></td>
        <td><?= e($sub['followerName'] ?? ' - ') ?></td>
        <td style="font-size:12px"><?= e(ucfirst($sub['copyMode'] ?? 'proportional')) ?></td>
        <td style="font-size:12px">
          <?php if (($sub['fixedLots'] ?? 0) > 0): ?>Fixed: <?= $sub['fixedLots'] ?>
          <?php else: ?><?= $sub['lotMultiplier'] ?? 1 ?>Ã—<?php endif; ?>
        </td>
        <td><span class="badge badge-<?= ($sub['isActive'] ?? false) ? 'active' : 'warning' ?>"><?= ($sub['isActive'] ?? false) ? 'Active' : 'Paused' ?></span></td>
        <td style="font-size:11px;color:var(--fg2)"><?= isset($sub['createdAt']) ? date('d M Y', strtotime($sub['createdAt'])) : ' - ' ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- â"€â"€ OPEN POSITIONS â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php if (!empty($openPos)): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-chart-line"></i>Open Positions (<?= count($openPos) ?>)</h2></div>
  <div style="overflow-x:auto">
    <table class="data-table">
      <thead><tr><th>Ticket</th><th>Symbol</th><th>Type</th><th>Volume</th><th>Open Price</th><th>Float P&amp;L</th><th>Open Time</th></tr></thead>
      <tbody>
      <?php foreach ($openPos as $p):
        $fl = (float)($p['profit'] ?? 0);
        $typeRaw = strtoupper($p['type'] ?? (match((int)($p['action'] ?? -1)) { 0=>'BUY', 1=>'SELL', default=>'' }));
      ?>
      <tr>
        <td style="font-family:monospace;font-size:12px"><?= e($p['position'] ?? $p['ticket'] ?? ' - ') ?></td>
        <td style="font-weight:600"><?= e($p['symbol'] ?? ' - ') ?></td>
        <td><span class="badge badge-<?= str_contains($typeRaw,'BUY')?'active':'danger' ?>"><?= $typeRaw ?: ' - ' ?></span></td>
        <td><?= number_format((float)($p['volume'] ?? 0) / 10000, 2) ?> lots</td>
        <td style="font-family:monospace;font-size:12px"><?= number_format((float)($p['priceOpen'] ?? $p['openPrice'] ?? 0), 5) ?></td>
        <td class="<?= $fl >= 0 ? 'text-green' : 'text-red' ?>" style="font-weight:700"><?= ($fl >= 0 ? '+' : '') . number_format($fl, 2) ?></td>
        <td style="font-size:11px;color:var(--fg2)">
          <?= isset($p['timeCreate']) ? date('d M Y H:i', strtotime($p['timeCreate'])) : (isset($p['openTime']) ? date('d M Y H:i', strtotime($p['openTime'])) : ' - ') ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php endif; // end mt5_login check ?>

<!-- â"€â"€ PAYOUT REQUEST MODAL â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<?php if ($masterAcc && $masterAvailable >= 10 && !$masterPayout): ?>
<div id="modal-payout" class="modal-overlay">
  <div class="modal" style="max-width:460px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-money-bill-transfer"></i> Request Performance Fee Payout</h3>
      <button class="modal-close" onclick="document.getElementById('modal-payout').classList.remove('open')">Ã—</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="request_payout">
      <div class="modal-body">
        <div style="background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.2);border-radius:8px;padding:12px;margin-bottom:16px;font-size:13px">
          <strong style="color:#f59e0b">Available balance: $<?= number_format($masterAvailable,2) ?></strong>
        </div>
        <div class="form-group">
          <label class="form-label">Amount ($) <span style="color:var(--red)">*</span></label>
          <input type="number" name="amount" class="form-control" step="0.01" min="10" max="<?= number_format($masterAvailable,2,'.','') ?>" required placeholder="e.g. 500.00">
        </div>
        <div class="form-group">
          <label class="form-label">Payment Method</label>
          <select name="method" class="form-control">
            <option value="Wire Transfer">Wire Transfer</option>
            <option value="USDT (TRC20)">USDT (TRC20)</option>
            <option value="USDT (ERC20)">USDT (ERC20)</option>
            <option value="Bitcoin">Bitcoin</option>
            <option value="MT5 Balance">Credit to MT5 Balance</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Account / Wallet Details <span style="color:var(--red)">*</span></label>
          <textarea name="account_details" class="form-control" rows="2" required placeholder="Bank account, IBAN, or wallet addressâ€¦"></textarea>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Submit Request</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- â"€â"€ SUBSCRIBE MODAL â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€â"€ -->
<div id="modal-subscribe" class="modal-overlay">
  <div class="modal" style="max-width:500px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-copy"></i> Subscribe to a Master</h3>
      <button class="modal-close" onclick="document.getElementById('modal-subscribe').classList.remove('open')">Ã—</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="subscribe">
      <input type="hidden" name="mt5" value="<?= $selectedLogin ?>">
      <div class="modal-body">
        <p style="font-size:13px;color:var(--fg2);margin-bottom:16px">
          Enter the MT5 login number of the master account you want to copy. Your trades will mirror theirs automatically.
        </p>
        <div class="form-group">
          <label>Master Account Login <span style="color:var(--red)">*</span></label>
          <input type="number" name="master_login" class="form-control" min="1" required placeholder="e.g. 10024">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label>Copy Mode</label>
            <select name="copy_mode" class="form-control" onchange="updateModeHint(this)">
              <option value="ratio">Proportional (Balance Ratio)</option>
              <option value="equity">Equity Proportional</option>
              <option value="fixed">Fixed Lots</option>
            </select>
            <div id="mode-hint" style="font-size:11px;color:var(--fg2);margin-top:4px">
              Copies trades scaled proportionally to your account balance.
            </div>
          </div>
          <div class="form-group" id="lot-mult-group">
            <label>Lot Multiplier</label>
            <input type="number" name="lot_multiplier" class="form-control" value="1" step="0.01" min="0.01">
          </div>
          <div class="form-group" id="fixed-lot-group" style="display:none">
            <label>Fixed Lots</label>
            <input type="number" name="fixed_lots" class="form-control" value="0.01" step="0.01" min="0.01">
          </div>
        </div>
        <div style="display:flex;gap:20px;margin-bottom:8px">
          <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
            <input type="checkbox" name="copy_sltp" value="1" checked> Copy SL / TP
          </label>
          <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
            <input type="checkbox" name="reverse" value="1"> Reverse copy
          </label>
        </div>
        <div style="background:rgba(108,140,255,0.07);border:1px solid rgba(108,140,255,0.18);border-radius:8px;padding:10px 12px;font-size:12px;color:var(--fg2)">
          <i class="fa-solid fa-circle-info" style="color:#6c8cff"></i>
          You can unsubscribe at any time. Existing open positions will <strong>not</strong> be closed automatically.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-copy"></i> Start Copying</button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const _csrf = <?= json_encode(csrf_token()) ?>;

function unsubscribe(subId, masterLogin, btn) {
  if (!confirm('Stop copying master #' + masterLogin + '? Existing open positions will NOT be closed automatically.')) return;
  btn.disabled = true;
  const fd = new FormData();
  fd.append('_ajax', '1');
  fd.append('action', 'unsubscribe');
  fd.append('sub_id', subId);
  fd.append('_csrf', _csrf);
  fetch('copy_status.php', { method:'POST', body:fd })
    .then(r => r.json())
    .then(d => {
      if (d.ok) btn.closest('tr').remove();
      else { alert(d.msg || 'Failed'); btn.disabled = false; }
    })
    .catch(() => { alert('Request failed'); btn.disabled = false; });
}

function updateModeHint(sel) {
  const hints = {
    ratio:  'Copies trades scaled proportionally to your account balance ratio.',
    equity: 'Copies trades proportionally based on your equity vs master equity.',
    fixed:  'Always copies with a fixed lot size regardless of master volume.',
  };
  document.getElementById('mode-hint').textContent = hints[sel.value] || '';
  document.getElementById('lot-mult-group').style.display  = sel.value === 'fixed' ? 'none' : '';
  document.getElementById('fixed-lot-group').style.display = sel.value === 'fixed' ? ''     : 'none';
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
