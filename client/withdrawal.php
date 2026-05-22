<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// Permission gate
$_perms = getClientPermissions($client->id);
if (!(int)$_perms->can_withdraw) {
    $pageTitle = 'Withdrawal'; $pageSection = 'withdrawal';
    ob_start(); ?>
    <div class="page-hdr"><div><h1><i class="fa-solid fa-upload"></i>Request a Withdrawal</h1></div></div>
    <div class="alert alert-warning" style="margin-top:16px">
      <i class="fa-solid fa-lock"></i> <strong>Withdrawals are currently restricted on your account.</strong>
      Please contact support if you believe this is an error.
    </div>
    <?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; exit;
}

$minWd      = (float)(dbVal("SELECT `value` FROM crm_settings WHERE `key`='min_withdrawal'") ?: 10);
$requireKyc = dbVal("SELECT `value` FROM crm_settings WHERE `key`='require_kyc'") === '1';

// Load payment methods from DB table (preferred) or fallback to settings string
$pmRows = dbRows("SELECT * FROM crm_payment_methods WHERE enabled=1 AND type IN('withdrawal','both') ORDER BY sort_order,id");
if ($pmRows) {
    $methods = $pmRows;
} else {
    $rawMethods = array_map('trim', explode(',', dbVal("SELECT `value` FROM crm_settings WHERE `key`='withdrawal_methods'") ?: 'Wire Transfer,Crypto'));
    $methods = array_map(fn($n) => (object)[
        'id'=>0,'name'=>$n,'instructions'=>'','wallet_address'=>'','bank_details'=>'',
        'min_amount'=>0,'max_amount'=>0,'fee_pct'=>0,'fee_fixed'=>0,'logo'=>'','currency'=>'USD'
    ], $rawMethods);
}

// Build lookup by name for per-method validation
$pmByName = [];
foreach ($methods as $pm) $pmByName[$pm->name] = $pm;

// Load all client MT5 accounts with live balances
$clientAccounts = getClientAccounts($client->id);
$accountBalances = [];
foreach ($clientAccounts as $acc) {
    $login = (int)$acc->mt5_login;
    try {
        $mt5 = apiGet("/api/account/$login");
        $accountBalances[$login] = (float)($mt5['balance'] ?? 0);
    } catch (\Throwable $e) {
        $accountBalances[$login] = 0;
    }
}

// For backwards compat: default to primary account balance
$balance = 0;
if ($client->mt5_login && isset($accountBalances[(int)$client->mt5_login])) {
    $balance = $accountBalances[(int)$client->mt5_login];
} elseif ($clientAccounts) {
    $balance = $accountBalances[(int)$clientAccounts[0]->mt5_login] ?? 0;
}

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $amount      = floatval($_POST['amount']??0);
    $method      = trim($_POST['method']??'');
    $bankName    = trim($_POST['bank_name']??'');
    $accountNum  = trim($_POST['account_number']??'');
    $accountName = trim($_POST['account_name']??'');
    $iban        = trim($_POST['iban']??'');
    $swiftCode   = trim($_POST['swift_code']??'');
    $walletAddr  = trim($_POST['wallet_address']??'');
    $notes       = trim($_POST['notes']??'');

    $errors = [];
    $selPm = $pmByName[$method] ?? null;

    // Validate selected MT5 account belongs to this client
    $selectedLogin = (int)($_POST['mt5_login']??0);
    $validLogin = false;
    foreach ($clientAccounts as $acc) {
        if ((int)$acc->mt5_login === $selectedLogin) { $validLogin = true; break; }
    }
    if (!$selectedLogin || !$validLogin) {
        $errors[] = "Please select a valid MT5 trading account.";
    } else {
        $selectedBalance = $accountBalances[$selectedLogin] ?? 0;
        if ($amount <= 0) $errors[] = "Please enter a valid amount.";
        elseif ($amount < $minWd) $errors[] = "Minimum withdrawal is $".number_format($minWd,2);
        elseif ($amount > $selectedBalance) $errors[] = "Insufficient balance on account #$selectedLogin. Available: $".number_format($selectedBalance,2);
    }
    if (!$method) $errors[] = "Please select a withdrawal method.";
    if ($selPm) {
        if (($selPm->min_amount??0) > 0 && $amount < (float)$selPm->min_amount)
            $errors[] = "Minimum for ".e($method)." is $".number_format($selPm->min_amount,2);
        if (($selPm->max_amount??0) > 0 && $amount > (float)$selPm->max_amount)
            $errors[] = "Maximum for ".e($method)." is $".number_format($selPm->max_amount,2);
    }
    if ($requireKyc && $client->kyc_status !== 'approved') $errors[] = "KYC verification is required before withdrawal. Please upload your documents.";
    if (dbCount("SELECT COUNT(*) FROM crm_withdrawals WHERE client_id=? AND mt5_login=? AND status='pending'",[$client->id,$selectedLogin])>0)
        $errors[] = "You already have a pending withdrawal request for account #$selectedLogin.";

    if (!$errors) {
        dbExec("INSERT INTO crm_withdrawals (client_id,mt5_login,amount,method,bank_name,account_number,account_name,iban,swift_code,wallet_address,notes,status) VALUES (?,?,?,?,?,?,?,?,?,?,?,'pending')",
            [$client->id,$selectedLogin,$amount,$method,$bankName,$accountNum,$accountName,$iban,$swiftCode,$walletAddr,$notes]);
        notify('client',(int)$client->id,'Withdrawal Submitted','Your withdrawal request of $'.number_format($amount,2).' is pending review.');
        notify('admin', 0, 'New Withdrawal Request', "{$client->first_name} {$client->last_name} requested \$".number_format($amount,2)." withdrawal.");
        fireEventNotification('withdrawal_request',['client_id'=>$client->id,'amount'=>$amount,'method'=>$method]);
        // Large withdrawal alert
        $largeThreshold = (float)(setting('large_withdrawal_threshold','5000'));
        if ($amount >= $largeThreshold) {
            fireEventNotification('large_withdrawal',['client_id'=>$client->id,'amount'=>$amount,'threshold'=>$largeThreshold,'method'=>$method]);
        }
        $msg='Withdrawal request submitted. Processing usually takes 1-3 business days.'; $msgType='success';
    } else {
        $msg = implode("\n",$errors); $msgType='danger';
    }
}

$myWithdrawals = dbRows("SELECT * FROM crm_withdrawals WHERE client_id=? ORDER BY created_at DESC LIMIT 10",[$client->id]);

// Build JS metadata for dynamic form behaviour (crypto detection)
$pmMeta = [];
foreach ($methods as $pm) {
    $nameLower = strtolower($pm->name ?? '');
    $cryptoKws = ['crypto','btc','bitcoin','eth','ethereum','usdt','usdc','trc20','erc20','tron','bep20','ltc','xrp','bnb','coin','wallet'];
    $isCrypto  = false;
    foreach ($cryptoKws as $kw) { if (str_contains($nameLower, $kw)) { $isCrypto = true; break; } }
    if (!$isCrypto && !empty($pm->wallet_address) && empty($pm->bank_details)) $isCrypto = true;
    $pmMeta[$pm->name] = [
        'isCrypto'     => $isCrypto,
        'minAmount'    => (float)($pm->min_amount ?? 0),
        'maxAmount'    => (float)($pm->max_amount ?? 0),
        'feePct'       => (float)($pm->fee_pct ?? 0),
        'feeFixed'     => (float)($pm->fee_fixed ?? 0),
        'logo'         => $pm->logo ?? '',
        'instructions' => $pm->instructions ?? '',
        'currency'     => $pm->currency ?? 'USD',
    ];
}

$pageTitle='Withdraw'; $pageSection='withdrawal';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-upload"></i>Request Withdrawal</h1></div></div>

<?php if($requireKyc && $client->kyc_status!=='approved'): ?>
<div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i><strong>KYC Required:</strong> Please <a href="documents.php" style="color:inherit;text-decoration:underline">verify your identity</a> before requesting a withdrawal.</div>
<?php endif; ?>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= nl2br(e($msg)) ?></div><?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:420px 1fr">

<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-money-bill-transfer"></i>Withdrawal Request</h2></div>
  <?php if(!$clientAccounts): ?>
  <div class="alert alert-warning" style="margin:16px"><i class="fa-solid fa-triangle-exclamation"></i>No MT5 trading accounts found. Please <a href="<?= USER_BASE ?>/trading_accounts" style="color:inherit;text-decoration:underline">open a trading account</a> first.</div>
  <?php else: ?>
  <form method="post" style="margin-top:8px" id="wd-form">
    <?= csrf_field() ?>
    <div class="form-group">
      <label class="form-label">MT5 Trading Account</label>
      <?php if(count($clientAccounts) === 1): ?>
      <input type="hidden" name="mt5_login" id="mt5-select" value="<?= (int)$clientAccounts[0]->mt5_login ?>">
      <input type="text" class="form-control" value="#<?= (int)$clientAccounts[0]->mt5_login ?><?= $clientAccounts[0]->label ? ' — '.e($clientAccounts[0]->label) : '' ?> — Balance: $<?= number_format($accountBalances[(int)$clientAccounts[0]->mt5_login] ?? 0, 2) ?>" readonly style="opacity:.7">
      <?php else: ?>
      <select name="mt5_login" id="mt5-select" class="form-control" required onchange="onAccountChange(this.value)">
        <option value="">— Select Account —</option>
        <?php foreach($clientAccounts as $acc): $bal = $accountBalances[(int)$acc->mt5_login] ?? 0; ?>
        <option value="<?= (int)$acc->mt5_login ?>" data-balance="<?= $bal ?>"<?= $acc->is_primary ? ' selected' : '' ?>>
          #<?= (int)$acc->mt5_login ?><?= $acc->label ? ' — '.e($acc->label) : '' ?><?= $acc->mt5_group ? ' ('.e($acc->mt5_group).')' : '' ?> — $<?= number_format($bal,2) ?><?= $acc->is_primary ? ' ★' : '' ?>
        </option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
    </div>
    <div id="balance-display" style="padding:2px 16px 8px;font-size:14px;color:var(--fg2)">Available balance: <strong id="balance-amount" style="color:var(--green)"><?= money($balance) ?></strong></div>
    <div class="form-group">
      <label class="form-label">Amount (USD) <span style="color:var(--fg2);font-size:12px">Min: $<?= number_format($minWd,2) ?></span></label>
      <input type="number" name="amount" id="wd-amount" class="form-control" min="<?= $minWd ?>" max="<?= $balance ?>" step="0.01" required placeholder="e.g. 500" oninput="updateFeePreview()">
    </div>
    <div class="form-group">
      <label class="form-label">Withdrawal Method</label>
      <select name="method" class="form-control" required id="pmSelect" onchange="onMethodChange(this.value)">
        <option value="">— Select Method —</option>
        <?php foreach($methods as $pm): ?>
        <option value="<?= e($pm->name) ?>"><?= e($pm->name) ?><?= ($pm->min_amount??0)>0?' (min $'.number_format((float)$pm->min_amount,2).')':'' ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <!-- Per-method info panel -->
    <div id="pm-info-panel" style="display:none;background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px;margin-bottom:12px;font-size:13px">
      <div id="pm-info-logo" style="margin-bottom:6px"></div>
      <div id="pm-info-instr" style="white-space:pre-line;color:var(--muted)"></div>
      <div id="pm-info-fee" style="color:#f59e0b;margin-top:6px"></div>
      <div id="pm-fee-preview" style="color:var(--fg2);font-size:12px;margin-top:4px"></div>
    </div>

    <!-- Crypto section: shown when selected method is crypto-type -->
    <div id="section-crypto" style="display:none">
      <div class="form-group">
        <label class="form-label">Your Wallet Address <span style="color:var(--red)">*</span></label>
        <input type="text" name="wallet_address" id="wallet_address" class="form-control" placeholder="Paste your wallet address here">
      </div>
    </div>

    <!-- Bank section: shown when selected method is bank/wire-type -->
    <div id="section-bank" style="display:none">
      <div style="background:var(--bg2);padding:12px;border-radius:8px;margin-bottom:12px">
        <div style="font-size:12px;font-weight:600;color:var(--fg2);margin-bottom:10px;text-transform:uppercase;letter-spacing:.5px">Your Bank Details</div>
        <div class="form-group"><label class="form-label">Bank Name</label><input type="text" name="bank_name" class="form-control" placeholder="Your bank name"></div>
        <div class="form-group"><label class="form-label">Account Number</label><input type="text" name="account_number" class="form-control" placeholder="Account number"></div>
        <div class="form-group"><label class="form-label">Account Holder Name</label><input type="text" name="account_name" class="form-control" placeholder="Name on account"></div>
        <div class="form-row">
          <div class="form-group"><label class="form-label">IBAN <span style="color:var(--fg2);font-size:11px">(optional)</span></label><input type="text" name="iban" class="form-control" placeholder="IBAN"></div>
          <div class="form-group"><label class="form-label">SWIFT/BIC <span style="color:var(--fg2);font-size:11px">(optional)</span></label><input type="text" name="swift_code" class="form-control" placeholder="SWIFT code"></div>
        </div>
      </div>
    </div>

    <div class="form-group"><label class="form-label">Notes <span style="color:var(--fg2);font-size:12px">(optional)</span></label><textarea name="notes" class="form-control" rows="2" placeholder="Any additional notes…"></textarea></div>
    <button type="submit" class="btn btn-warning" style="width:100%"><i class="fa-solid fa-paper-plane"></i> Submit Withdrawal Request</button>
  </form>
  <?php endif; ?>
</div>

<!-- Withdrawal History -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>Withdrawal History</h2><a href="transactions.php?type=withdrawal" class="btn btn-sm btn-outline">All</a></div>
  <?php if(!$myWithdrawals): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No withdrawals yet.</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>Date</th><th>MT5</th><th>Amount</th><th>Method</th><th>Status</th><th>Reason</th></tr></thead>
    <tbody>
    <?php foreach($myWithdrawals as $w): ?><tr>
      <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($w->created_at)) ?></td>
      <td style="font-size:12px"><code><?= $w->mt5_login ?></code></td>
      <td class="text-red" style="font-weight:600"><?= money($w->amount) ?></td>
      <td style="font-size:12px"><?= e($w->method??'—') ?></td>
      <td><?= badge($w->status) ?></td>
      <td style="font-size:11px;color:var(--red)"><?= $w->status==='rejected'?e($w->reject_reason??''):'' ?></td>
    </tr><?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var pmMeta = <?= json_encode($pmMeta, JSON_HEX_TAG) ?>;
var accountBalances = <?= json_encode($accountBalances, JSON_HEX_TAG) ?>;

function onAccountChange(login) {
  var bal = accountBalances[login] || 0;
  var balEl = document.getElementById('balance-amount');
  var amtEl = document.getElementById('wd-amount');
  if (balEl) balEl.textContent = '$' + bal.toFixed(2);
  if (amtEl) amtEl.max = bal;
  updateFeePreview();
}
// Initialize on page load
(function(){
  var sel = document.getElementById('mt5-select');
  if (sel && sel.value) onAccountChange(sel.value);
})();

function onMethodChange(name) {
  var panel = document.getElementById('pm-info-panel');
  var sCrypto = document.getElementById('section-crypto');
  var sBank   = document.getElementById('section-bank');
  var walletIn = document.getElementById('wallet_address');
  if (!name || !pmMeta[name]) {
    panel.style.display = 'none';
    sCrypto.style.display = 'none';
    sBank.style.display   = 'none';
    return;
  }
  var pm = pmMeta[name];
  // Logo
  document.getElementById('pm-info-logo').innerHTML =
    pm.logo ? '<img src="/uploads/payment_logos/'+pm.logo+'" style="height:28px;margin-bottom:4px;object-fit:contain">' : '';
  // Instructions
  document.getElementById('pm-info-instr').textContent = pm.instructions || '';
  // Fee label
  var feeStr = '';
  if (pm.feePct > 0 && pm.feeFixed > 0) feeStr = pm.feePct + '% + $' + pm.feeFixed.toFixed(2) + ' fee';
  else if (pm.feePct > 0) feeStr = pm.feePct + '% fee';
  else if (pm.feeFixed > 0) feeStr = '$' + pm.feeFixed.toFixed(2) + ' fixed fee';
  document.getElementById('pm-info-fee').innerHTML = feeStr ? '<i class="fa-solid fa-circle-info"></i> ' + feeStr : '';
  panel.style.display = (pm.instructions || pm.logo || feeStr) ? 'block' : 'none';
  updateFeePreview();
  // Dynamic form sections
  if (pm.isCrypto) {
    sCrypto.style.display = 'block';
    sBank.style.display   = 'none';
    if (walletIn) walletIn.required = true;
  } else {
    sCrypto.style.display = 'none';
    sBank.style.display   = 'block';
    if (walletIn) walletIn.required = false;
  }
}
function updateFeePreview() {
  var method = document.getElementById('pmSelect').value;
  var amount = parseFloat(document.getElementById('wd-amount').value) || 0;
  var el = document.getElementById('pm-fee-preview');
  if (!method || !pmMeta[method] || amount <= 0) { el.textContent = ''; return; }
  var pm = pmMeta[method];
  var fee = (amount * pm.feePct / 100) + pm.feeFixed;
  el.textContent = fee > 0
    ? 'Fee: $' + fee.toFixed(2) + '  →  You receive: $' + (amount - fee).toFixed(2)
    : 'No fee for this method';
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
