<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// Permission gate
$_perms = getClientPermissions($client->id);
if (!(int)$_perms->can_deposit) {
    $pageTitle = 'Deposit'; $pageSection = 'deposit';
    ob_start(); ?>
    <div class="page-hdr"><div><h1><i class="fa-solid fa-download"></i>Make a Deposit</h1></div></div>
    <div class="alert alert-warning" style="margin-top:16px">
      <i class="fa-solid fa-lock"></i> <strong>Deposits are currently restricted on your account.</strong>
      Please contact support if you believe this is an error.
    </div>
    <?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; exit;
}

// Load all client MT5 accounts
$clientAccounts = getClientAccounts($client->id);

// Settings
$minDep     = (float)(dbVal("SELECT `value` FROM crm_settings WHERE `key`='min_deposit'") ?: 10);
$inrUsdRate = (float)(dbVal("SELECT `value` FROM crm_settings WHERE `key`='inr_usd_rate'") ?: 83);

// Payment methods
$pmRows = dbRows("SELECT * FROM crm_payment_methods WHERE enabled=1 AND type IN('deposit','both') ORDER BY sort_order,id");
if ($pmRows) {
    $methods     = $pmRows;
    $methodNames = array_column($pmRows, 'name');
} else {
    $methodsStr  = dbVal("SELECT `value` FROM crm_settings WHERE `key`='deposit_methods'") ?: 'Wire Transfer,Crypto,Card';
    $methodNames = array_map('trim', explode(',', $methodsStr));
    $methods     = array_map(fn($n) => (object)['name'=>$n,'instructions'=>'','wallet_address'=>'','bank_details'=>'','min_amount'=>0,'max_amount'=>0,'fee_pct'=>0,'fee_fixed'=>0,'logo'=>''], $methodNames);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $currency  = strtoupper(trim($_POST['currency'] ?? 'USD'));
    if (!in_array($currency, ['USD','INR'], true)) $currency = 'USD';

    $amountUsd = floatval($_POST['amount']    ?? 0);
    $amountInr = floatval($_POST['amount_inr'] ?? 0);

    $amount = $amountUsd;
    if ($currency === 'INR') {
        $amount = $inrUsdRate > 0 ? $amountInr / $inrUsdRate : 0;
    }

    $destination = in_array($_POST['destination'] ?? '', ['mt5','wallet']) ? $_POST['destination'] : 'mt5';
    $method      = trim($_POST['method']    ?? '');
    $reference   = trim($_POST['reference'] ?? '');
    $notes       = trim($_POST['notes']     ?? '');

    $errors = [];
    if ($currency === 'INR') {
        if ($inrUsdRate <= 0) $errors[] = 'INR conversion rate is not configured. Please contact support.';
        if ($amountInr <= 0)  $errors[] = 'Please enter INR amount.';
    }
    if ($amount < $minDep) $errors[] = "Minimum deposit amount is $" . number_format($minDep, 2);
    if (!$method) $errors[] = 'Please select a payment method.';

    // MT5 account only required when depositing to MT5
    $selectedLogin = 0;
    if ($destination === 'mt5') {
        $selectedLogin = (int)($_POST['mt5_login'] ?? 0);
        $validLogin = false;
        foreach ($clientAccounts as $acc) {
            if ((int)$acc->mt5_login === $selectedLogin) { $validLogin = true; break; }
        }
        if (!$selectedLogin || !$validLogin) $errors[] = 'Please select a valid MT5 trading account.';
    }

    // Receipt upload
    $receiptFile = null;
    if (!empty($_FILES['receipt']['name'])) {
        $allowExts = ['jpg','jpeg','png','pdf','webp'];
        $ext       = strtolower(pathinfo($_FILES['receipt']['name'], PATHINFO_EXTENSION));
        $maxSize   = 5 * 1024 * 1024;
        if (!in_array($ext, $allowExts))           $errors[] = 'Receipt: only JPG, PNG, PDF allowed.';
        elseif ($_FILES['receipt']['size'] > $maxSize) $errors[] = 'Receipt file too large (max 5MB).';
        else {
            $uploadDir = __DIR__ . '/../uploads/receipts/';
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0755, true);
            $receiptFile = uniqid('rcpt_', true) . '.' . $ext;
            if (!move_uploaded_file($_FILES['receipt']['tmp_name'], $uploadDir . $receiptFile)) {
                $errors[] = 'Failed to upload receipt.';
                $receiptFile = null;
            }
        }
    }

    if (!$errors) {
        if ($currency === 'INR') {
            $convLine = "INR deposit: " . number_format($amountInr, 2) . " INR @ rate " . number_format($inrUsdRate, 4) . " (USD amount: " . number_format($amount, 2) . ")";
            $notes    = $convLine . ($notes !== '' ? "\n" . $notes : '');
        }

        $depId = dbExec(
            "INSERT INTO crm_deposits (client_id,mt5_login,amount,method,reference,receipt_file,notes,destination,status) VALUES (?,?,?,?,?,?,?,?,'pending')",
            [$client->id, $selectedLogin, $amount, $method, $reference, $receiptFile, $notes, $destination]
        );

        $destLabel = $destination === 'wallet' ? 'your Wallet' : 'MT5 account #' . $selectedLogin;
        notify('client', (int)$client->id, 'Deposit Submitted',
            'Your deposit request of $' . number_format($amount, 2) . ' to ' . $destLabel . ' has been submitted and is pending review.');
        notify('admin', 0, 'New Deposit Request',
            $client->first_name . ' ' . $client->last_name . ' submitted a deposit of $' . number_format($amount, 2) . ' via ' . $method . ' to ' . $destLabel . '.',
            'deposits.php');
        $msg = 'Deposit request submitted! Our team will process it shortly.';
        $msgType = 'success';

        // Auto-approval (MT5 only — wallet deposits always require manual approval)
        if ($depId && !isDemoMode() && $destination === 'mt5') {
            $aarRules = dbRows("SELECT * FROM crm_auto_approval_rules WHERE is_active=1 ORDER BY sort_order, id");
            if ($aarRules) {
                $prevDeps = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id=? AND status='approved'", [$client->id]);
                $depObj   = (object)[
                    'id'         => $depId,
                    'client_id'  => $client->id,
                    'mt5_login'  => $selectedLogin,
                    'amount'     => $amount,
                    'method'     => $method,
                    'kyc_status' => $client->kyc_status ?? 'none',
                    'prev_deps'  => $prevDeps,
                ];
                $matched = _matchAutoApprovalRules($depObj, $aarRules);
                if ($matched) {
                    $res = apiPost('/api/balance/deposit', [
                        'login'   => $selectedLogin,
                        'amount'  => $amount,
                        'comment' => 'Auto-approved: rule "' . ($matched->label) . '"',
                    ]);
                    if (!empty($res['success'])) {
                        dbAffect("UPDATE crm_deposits SET status='approved',processed_by=0,processed_at=NOW(),auto_approved=1,deal_id=? WHERE id=?",
                            [$res['dealId'] ?? 0, $depId]);
                        dbAffect("UPDATE crm_clients SET last_deposit_at=NOW(),total_deposits_count=total_deposits_count+1,total_deposits_amount=total_deposits_amount+? WHERE id=?",
                            [$amount, $client->id]);
                        fireEventNotification('deposit_approved', ['client_id'=>$client->id,'amount'=>$amount,'method'=>$method]);
                        notify('client', $client->id, 'Deposit Approved',
                            'Your deposit of $' . number_format($amount, 2) . ' was automatically approved and credited to account #' . $selectedLogin . '.');
                        $msg = 'Deposit approved instantly and credited to your account!';
                        $msgType = 'success';
                    }
                }
            }
        }
    } else {
        $msg = implode("\n", $errors);
        $msgType = 'danger';
    }
}

$pendingDeps = dbRows("SELECT * FROM crm_deposits WHERE client_id=? ORDER BY created_at DESC LIMIT 10", [$client->id]);

// Wallet balance for display
$walletBalance = (float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?", [$client->id]) ?? 0);

// MT5 balance(s) for display on destination card
$mt5TotalBalance = 0.0;
$mt5BalanceLabel = '';
if ($clientAccounts) {
    foreach ($clientAccounts as $_acc) {
        $_data = apiGet('/api/account/' . (int)$_acc->mt5_login) ?: [];
        $mt5TotalBalance += (float)($_data['balance'] ?? 0);
    }
    $mt5BalanceLabel = count($clientAccounts) > 1
        ? money($mt5TotalBalance) . ' (' . count($clientAccounts) . ' accts)'
        : money($mt5TotalBalance);
}

$pageTitle = 'Deposit'; $pageSection = 'deposit';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-download"></i>Make a Deposit</h1>
    <div style="font-size:13px;color:var(--fg2)">Choose where to send your funds</div>
  </div>
</div>

<?php if ($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= nl2br(e($msg)) ?></div><?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:420px 1fr">

<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-plus-circle"></i>New Deposit Request</h2></div>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <!-- Destination toggle -->
    <div class="form-group" style="padding:16px 16px 0">
      <label class="form-label">Deposit To</label>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
        <label id="dest-mt5-card" onclick="setDestination('mt5')" style="cursor:pointer;border:2px solid var(--acc);border-radius:10px;padding:14px 12px;display:flex;flex-direction:column;align-items:center;gap:6px;background:rgba(108,140,255,.08);transition:all .2s">
          <i class="fa-solid fa-server" style="font-size:22px;color:var(--acc)"></i>
          <span style="font-weight:700;font-size:13px">MT5 Account</span>
          <span style="font-size:11px;color:var(--fg2);text-align:center">Credit directly to your trading account<?php if ($mt5BalanceLabel): ?> · Balance: <strong style="color:var(--acc)"><?= e($mt5BalanceLabel) ?></strong><?php endif; ?></span>
        </label>
        <label id="dest-wallet-card" onclick="setDestination('wallet')" style="cursor:pointer;border:2px solid var(--bor);border-radius:10px;padding:14px 12px;display:flex;flex-direction:column;align-items:center;gap:6px;transition:all .2s">
          <i class="fa-solid fa-wallet" style="font-size:22px;color:var(--fg2)"></i>
          <span style="font-weight:700;font-size:13px">My Wallet</span>
          <span style="font-size:11px;color:var(--fg2);text-align:center">Hold funds in CRM wallet<?php if ($walletBalance > 0): ?> · Balance: <strong style="color:#10b981"><?= money($walletBalance) ?></strong><?php endif; ?></span>
        </label>
      </div>
      <input type="hidden" name="destination" id="destination-input" value="mt5">
    </div>

    <!-- MT5 account selector (hidden when wallet selected) -->
    <div id="mt5-account-section" style="padding:0 16px">
      <?php if (!$clientAccounts): ?>
      <div class="alert alert-warning" style="margin-top:14px"><i class="fa-solid fa-triangle-exclamation"></i> No MT5 trading accounts found. Please <a href="<?= USER_BASE ?>/trading_accounts" style="color:inherit;text-decoration:underline">open a trading account</a> first, or deposit to your Wallet instead.</div>
      <?php else: ?>
      <div class="form-group" style="margin-top:14px">
        <label class="form-label">MT5 Trading Account</label>
        <?php if (count($clientAccounts) === 1): ?>
        <input type="hidden" name="mt5_login" value="<?= (int)$clientAccounts[0]->mt5_login ?>">
        <input type="text" class="form-control" value="#<?= (int)$clientAccounts[0]->mt5_login ?><?= $clientAccounts[0]->label ? ' — '.e($clientAccounts[0]->label) : '' ?><?= $clientAccounts[0]->mt5_group ? ' ('.e($clientAccounts[0]->mt5_group).')' : '' ?>" readonly style="opacity:.7">
        <?php else: ?>
        <select name="mt5_login" id="mt5-login-select" class="form-control">
          <option value="">— Select Account —</option>
          <?php foreach ($clientAccounts as $acc): ?>
          <option value="<?= (int)$acc->mt5_login ?>"<?= $acc->is_primary ? ' selected' : '' ?>>
            #<?= (int)$acc->mt5_login ?><?= $acc->label ? ' — '.e($acc->label) : '' ?><?= $acc->mt5_group ? ' ('.e($acc->mt5_group).')' : '' ?><?= $acc->is_primary ? ' ★ Primary' : '' ?>
          </option>
          <?php endforeach; ?>
        </select>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>

    <div style="padding:0 16px">
      <div class="form-group">
        <label class="form-label">Deposit Currency</label>
        <select name="currency" id="currencySelect" class="form-control" onchange="updateCurrencyMode()">
          <option value="USD" selected>USD</option>
          <option value="INR">INR (auto-convert to USD)</option>
        </select>
        <small id="rateHint" style="color:var(--fg2)">Fixed rate: 1 USD = ₹<?= number_format($inrUsdRate, 4) ?></small>
      </div>
      <div class="form-group" id="inrAmountWrap" style="display:none">
        <label class="form-label">Amount (INR)</label>
        <input type="number" name="amount_inr" id="amountInr" class="form-control" min="0" step="0.01" placeholder="e.g. 50000" oninput="syncUsdFromInr()">
      </div>
      <div class="form-group">
        <label class="form-label">Amount (USD) <span id="minDepHint" style="color:var(--fg2);font-size:12px">Min: $<?= number_format($minDep, 2) ?></span></label>
        <input type="number" name="amount" id="amountUsd" class="form-control" min="<?= $minDep ?>" step="0.01" required placeholder="e.g. 1000">
        <small id="convertedHint" style="display:none;color:var(--fg2)">Converted automatically from INR using fixed admin rate.</small>
      </div>
      <div class="form-group">
        <label class="form-label">Payment Method</label>
        <select name="method" class="form-control" required id="pmSelect" onchange="showMethodInfo(this.value)">
          <option value="">— Select Method —</option>
          <?php foreach ($methods as $pm): ?>
          <option value="<?= e($pm->name) ?>"><?= e($pm->name) ?><?= ($pm->min_amount??0) > 0 ? ' (min $'.$pm->min_amount.')' : '' ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <!-- Dynamic method info panels -->
      <?php foreach ($methods as $pm): ?>
      <div id="pmInfo_<?= e(base64_encode($pm->name)) ?>" class="pmInfo" style="display:none;background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px;margin-bottom:12px;font-size:13px">
        <?php if ($pm->logo): ?><img src="/uploads/payment_logos/<?= e($pm->logo) ?>" style="height:28px;margin-bottom:8px;object-fit:contain"><?php endif; ?>
        <?php if ($pm->wallet_address): ?><div style="margin-bottom:6px"><strong>Address:</strong> <code style="background:var(--bor);padding:2px 6px;border-radius:4px;user-select:all"><?= e($pm->wallet_address) ?></code></div><?php endif; ?>
        <?php if ($pm->bank_details): ?><div style="margin-bottom:6px;white-space:pre-line"><?= e($pm->bank_details) ?></div><?php endif; ?>
        <?php if ($pm->instructions): ?><div style="white-space:pre-line;color:var(--muted)"><?= e($pm->instructions) ?></div><?php endif; ?>
        <?php $feeStr=''; if(($pm->fee_pct??0)>0&&($pm->fee_fixed??0)>0) $feeStr=$pm->fee_pct.'% + $'.$pm->fee_fixed.' fee'; elseif(($pm->fee_pct??0)>0) $feeStr=$pm->fee_pct.'% fee'; elseif(($pm->fee_fixed??0)>0) $feeStr='$'.$pm->fee_fixed.' fixed fee'; ?>
        <?php if ($feeStr): ?><div style="margin-top:8px;color:#f59e0b"><i class="fa-solid fa-circle-info"></i> <?= e($feeStr) ?></div><?php endif; ?>
      </div>
      <?php endforeach; ?>
      <div class="form-group">
        <label class="form-label">Transaction Reference <span style="color:var(--fg2);font-size:12px">(optional)</span></label>
        <input type="text" name="reference" class="form-control" placeholder="Bank ref, TX hash, etc.">
      </div>
      <div class="form-group">
        <label class="form-label">Upload Receipt <span style="color:var(--fg2);font-size:12px">(JPG/PNG/PDF, max 5MB)</span></label>
        <div class="upload-box" id="upload-box" onclick="document.getElementById('receipt-input').click()">
          <i class="fa-solid fa-cloud-arrow-up"></i>
          <p>Click to select file</p>
          <span id="file-name" style="font-size:12px;color:var(--fg2)">No file selected</span>
        </div>
        <input type="file" id="receipt-input" name="receipt" accept=".jpg,.jpeg,.png,.pdf,.webp" style="display:none" onchange="document.getElementById('file-name').textContent=this.files[0]?this.files[0].name:'No file selected'">
      </div>
      <div class="form-group">
        <label class="form-label">Notes <span style="color:var(--fg2);font-size:12px">(optional)</span></label>
        <textarea name="notes" class="form-control" rows="2" placeholder="Additional notes…"></textarea>
      </div>
      <button type="submit" class="btn btn-primary" style="width:100%;margin-bottom:16px"><i class="fa-solid fa-paper-plane"></i> Submit Deposit Request</button>
    </div>
  </form>
</div>

<!-- Recent Deposits -->
<div class="card" style="margin-bottom:0">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i>My Deposit History</h2>
    <a href="transactions.php?type=deposit" class="btn btn-sm btn-outline">All</a>
  </div>
  <?php if (!$pendingDeps): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposits found.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>Date</th><th>Destination</th><th>Amount</th><th>Method</th><th>Reference</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($pendingDeps as $d): ?>
    <tr>
      <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i', strtotime($d->created_at)) ?></td>
      <td style="font-size:12px">
        <?php if (($d->destination ?? 'mt5') === 'wallet'): ?>
          <span style="color:#10b981"><i class="fa-solid fa-wallet"></i> Wallet</span>
        <?php else: ?>
          <code><?= (int)$d->mt5_login ?: '—' ?></code>
        <?php endif; ?>
      </td>
      <td class="text-green" style="font-weight:600"><?= money($d->amount) ?></td>
      <td style="font-size:12px"><?= e($d->method ?? '—') ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($d->reference ?? '') ?></td>
      <td><?= badge($d->status) ?>
        <?php if ($d->admin_notes && $d->status === 'rejected'): ?><div style="font-size:11px;color:var(--red)"><?= e($d->admin_notes) ?></div><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

</div>

<?php
$pmMap = [];
foreach ($methods as $pm) $pmMap[$pm->name] = base64_encode($pm->name);
?>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
var pmMap = <?= json_encode($pmMap) ?>;
var inrUsdRate = <?= json_encode($inrUsdRate) ?>;
var minDep = <?= json_encode($minDep) ?>;
var hasMt5Accounts = <?= json_encode(!empty($clientAccounts)) ?>;

function setDestination(dest) {
  document.getElementById('destination-input').value = dest;

  var mt5Card    = document.getElementById('dest-mt5-card');
  var walletCard = document.getElementById('dest-wallet-card');
  var mt5Section = document.getElementById('mt5-account-section');
  var loginSel   = document.getElementById('mt5-login-select');

  if (dest === 'mt5') {
    mt5Card.style.borderColor = 'var(--acc)';
    mt5Card.style.background  = 'rgba(108,140,255,.08)';
    mt5Card.querySelector('i').style.color = 'var(--acc)';
    walletCard.style.borderColor = 'var(--bor)';
    walletCard.style.background  = '';
    walletCard.querySelector('i').style.color = 'var(--fg2)';
    mt5Section.style.display = '';
    if (loginSel) loginSel.required = true;
  } else {
    walletCard.style.borderColor = '#10b981';
    walletCard.style.background  = 'rgba(16,185,129,.08)';
    walletCard.querySelector('i').style.color = '#10b981';
    mt5Card.style.borderColor = 'var(--bor)';
    mt5Card.style.background  = '';
    mt5Card.querySelector('i').style.color = 'var(--fg2)';
    mt5Section.style.display = 'none';
    if (loginSel) loginSel.required = false;
  }
}

function showMethodInfo(name) {
  document.querySelectorAll('.pmInfo').forEach(el => el.style.display = 'none');
  if (name && pmMap[name]) {
    var el = document.getElementById('pmInfo_' + pmMap[name]);
    if (el) el.style.display = 'block';
  }
}

function syncUsdFromInr() {
  var inrEl = document.getElementById('amountInr');
  var usdEl = document.getElementById('amountUsd');
  var inr = parseFloat(inrEl.value || '0');
  if (!Number.isFinite(inr) || inr <= 0 || !Number.isFinite(inrUsdRate) || inrUsdRate <= 0) { usdEl.value = ''; return; }
  usdEl.value = (inr / inrUsdRate).toFixed(2);
}

function updateCurrencyMode() {
  var currency = document.getElementById('currencySelect').value;
  var inrWrap  = document.getElementById('inrAmountWrap');
  var inrEl    = document.getElementById('amountInr');
  var usdEl    = document.getElementById('amountUsd');
  var hint     = document.getElementById('convertedHint');
  var minHint  = document.getElementById('minDepHint');
  if (currency === 'INR') {
    inrWrap.style.display = 'block'; inrEl.required = true;
    usdEl.readOnly = true; hint.style.display = 'inline';
    minHint.textContent = 'Min: $' + minDep.toFixed(2) + ' (approx ₹' + (minDep * inrUsdRate).toFixed(2) + ')';
    syncUsdFromInr();
  } else {
    inrWrap.style.display = 'none'; inrEl.required = false; inrEl.value = '';
    usdEl.readOnly = false; hint.style.display = 'none';
    minHint.textContent = 'Min: $' + minDep.toFixed(2);
  }
}

updateCurrencyMode();

// Pre-select wallet if client has no MT5 accounts, or if arriving from wallet page
var initDest = new URLSearchParams(location.search).get('dest');
if (!hasMt5Accounts || initDest === 'wallet') setDestination('wallet');
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
