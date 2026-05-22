<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// ── AJAX: look up a client by email to get their MT5 login(s) ──────────────
if (isset($_GET['action']) && $_GET['action'] === 'lookup_email' && isset($_GET['email'])) {
    header('Content-Type: application/json');
    $email  = strtolower(trim($_GET['email']));
    $_ibwdc = isDemoMode() ? ' AND is_demo=1' : '';
    $client = dbRow("SELECT id, first_name, last_name, mt5_login FROM crm_clients WHERE email=? AND mt5_login > 0$_ibwdc", [$email]);
    if ($client) {
        // Also get all accounts for this client
        $allAccounts = dbRows("SELECT mt5_login, label, is_primary FROM crm_client_accounts WHERE client_id=? ORDER BY is_primary DESC", [$client->id]);
        $accounts = [];
        foreach ($allAccounts as $a) $accounts[] = ['mt5_login' => (int)$a->mt5_login, 'label' => $a->label, 'is_primary' => (int)$a->is_primary];
        echo json_encode(['found' => true, 'name' => $client->first_name.' '.$client->last_name, 'mt5_login' => (int)$client->mt5_login, 'accounts' => $accounts]);
    } else {
        echo json_encode(['found' => false]);
    }
    exit;
}

$msg = $msgType = '';

// Prefer wallet balance if available, fall back to sum of pending commissions
$_wallet = null;
try { $_wallet = dbRow("SELECT * FROM crm_ib_wallets WHERE ib_id=?",[$ib->id]); } catch(\Throwable $e){}
$walletCommAcc   = $_wallet ? (float)$_wallet->comm_balance   : 0;
$walletWithdrawW = $_wallet ? (float)$_wallet->wallet_balance  : 0;
$pendingComm     = $_wallet
    ? $walletWithdrawW   // withdrawal wallet is what they can actually request
    : (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'",[$ib->id]);

// Get IB's own MT5 logins via linked client account
$ibOwnMt5 = 0;
$ibAllAccounts = [];
if (!empty($ib->client_id)) {
    $ibOwnMt5 = (int)dbVal("SELECT mt5_login FROM crm_clients WHERE id=? AND mt5_login > 0", [(int)$ib->client_id]);
    $ibAllAccounts = getClientAccounts((int)$ib->client_id);
}

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $transferType = $_POST['transfer_type'] ?? 'bank';
    $amount       = floatval($_POST['amount'] ?? 0);

    $errors = [];
    if ($amount <= 0)                    $errors[] = 'Please enter a valid amount.';
    elseif ($amount > $pendingComm)      $errors[] = 'Amount exceeds available commission ('.money($pendingComm).').';
    if (dbCount("SELECT COUNT(*) FROM crm_ib_withdrawals WHERE ib_id=? AND status='pending'", [$ib->id]) > 0)
        $errors[] = 'You already have a pending withdrawal request.';

    if ($transferType === 'mt5') {
        // MT5 transfer
        $targetType = $_POST['mt5_target'] ?? 'self';
        $mt5Login   = 0;

        if ($targetType === 'self') {
            // If a specific MT5 login was selected, use it (validate it belongs to IB)
            $selectedMt5 = (int)($_POST['mt5_login'] ?? 0);
            if ($selectedMt5 && !empty($ibAllAccounts)) {
                $validIbLogins = array_map(fn($a) => (int)$a->mt5_login, $ibAllAccounts);
                if (in_array($selectedMt5, $validIbLogins)) {
                    $mt5Login = $selectedMt5;
                } else {
                    $mt5Login = $ibOwnMt5;
                }
            } else {
                $mt5Login = $ibOwnMt5;
            }
            if (!$mt5Login) $errors[] = 'No MT5 account linked to your IB profile. Contact support.';
        } else {
            $targetEmail  = strtolower(trim($_POST['target_email'] ?? ''));
            if (!$targetEmail) {
                $errors[] = 'Please enter the target user email.';
            } else {
                $targetClient = dbRow("SELECT id, first_name, last_name, mt5_login FROM crm_clients WHERE email=? AND mt5_login > 0", [$targetEmail]);
                if (!$targetClient) $errors[] = 'No user with that email or no MT5 account found.';
                else {
                    // Allow explicit target mt5_login selection if provided
                    $targetMt5Selected = (int)($_POST['target_mt5_login'] ?? 0);
                    if ($targetMt5Selected) {
                        $validTarget = dbVal("SELECT 1 FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$targetClient->id, $targetMt5Selected]);
                        $mt5Login = $validTarget ? $targetMt5Selected : (int)$targetClient->mt5_login;
                    } else {
                        $mt5Login = (int)$targetClient->mt5_login;
                    }
                }
            }
        }

        if (!$errors) {
            // Call MT5 API to deposit
            $comment = 'IB Commission Transfer — IB #'.$ib->id.' ('.$ib->name.')';
            $apiRes  = apiPost('/api/balance/deposit', ['login' => $mt5Login, 'amount' => $amount, 'comment' => $comment]);
            if (!empty($apiRes['success'])) {
                // Mark commissions as paid (FIFO up to amount)
                $commsToMark = dbRows("SELECT id, amount FROM crm_ib_commissions WHERE ib_id=? AND status='pending' ORDER BY created_at ASC", [$ib->id]);
                $remaining = $amount;
                foreach ($commsToMark as $c) {
                    if ($remaining <= 0) break;
                    if ((float)$c->amount <= $remaining) {
                        dbAffect("UPDATE crm_ib_commissions SET status='paid' WHERE id=?", [$c->id]);
                        $remaining -= (float)$c->amount;
                    } else {
                        // Partial: we don't split rows — mark whole ones only
                        break;
                    }
                }
                // Deduct from wallet_balance and log txn
                if ($_wallet) {
                    try {
                        dbAffect("UPDATE crm_ib_wallets SET wallet_balance=wallet_balance-? WHERE ib_id=? AND wallet_balance>=?",
                            [$amount, $ib->id, $amount]);
                        $wAfter = dbRow("SELECT comm_balance, wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib->id]);
                        dbExec("INSERT INTO crm_ib_wallet_txns (ib_id,txn_type,amount,balance_after_comm,balance_after_wallet,note,performed_by) VALUES (?,'wallet_debit',?,?,?,?,0)",
                            [$ib->id, -$amount, (float)($wAfter->comm_balance??0), (float)($wAfter->wallet_balance??0),
                             "MT5 transfer to #$mt5Login"]);
                    } catch(\Throwable $e){}
                }
                // Log the transfer
                dbExec("INSERT INTO crm_ib_withdrawals (ib_id,amount,method,bank_name,account_number,account_name,admin_notes,status,processed_at) VALUES (?,?,?,?,?,?,?,  'approved',NOW())",
                    [$ib->id, $amount, 'MT5 Transfer', 'MT5 Account', (string)$mt5Login,
                     $targetType === 'self' ? $ib->name : ($targetClient->first_name ?? '').' '.($targetClient->last_name ?? ''),
                     "Transferred to MT5 login $mt5Login"]);
                notify('admin', 0, 'IB MT5 Transfer', "{$ib->name} transferred commission $".number_format($amount,2)." to MT5 #$mt5Login");
                $msg = "Successfully transferred ".money($amount)." to MT5 account #$mt5Login."; $msgType = 'success';
            } else {
                $errors[] = 'MT5 API error: '.($apiRes['message'] ?? $apiRes['error'] ?? 'Transfer failed. Please try again.');
            }
        }
        if ($errors) { $msg = implode('<br>', $errors); $msgType = 'danger'; }

    } else {
        // Bank/crypto withdrawal (existing logic)
        $method      = trim($_POST['method'] ?? '');
        $bankName    = trim($_POST['bank_name'] ?? '');
        $accountNum  = trim($_POST['account_number'] ?? '');
        $accountName = trim($_POST['account_name'] ?? '');
        $notes       = trim($_POST['notes'] ?? '');

        if (!$method) $errors[] = 'Please select a payment method.';

        if (!$errors) {
            dbExec("INSERT INTO crm_ib_withdrawals (ib_id,amount,method,bank_name,account_number,account_name,admin_notes,status) VALUES (?,?,?,?,?,?,?,'pending')",
                [$ib->id, $amount, $method, $bankName, $accountNum, $accountName, $notes]);
            // Hold funds from wallet_balance pending admin approval
            if ($_wallet) {
                try {
                    dbAffect("UPDATE crm_ib_wallets SET wallet_balance=wallet_balance-? WHERE ib_id=? AND wallet_balance>=?",
                        [$amount, $ib->id, $amount]);
                    $wAfter2 = dbRow("SELECT comm_balance, wallet_balance FROM crm_ib_wallets WHERE ib_id=?", [$ib->id]);
                    dbExec("INSERT INTO crm_ib_wallet_txns (ib_id,txn_type,amount,balance_after_comm,balance_after_wallet,note,performed_by) VALUES (?,'wallet_debit',?,?,?,?,0)",
                        [$ib->id, -$amount, (float)($wAfter2->comm_balance??0), (float)($wAfter2->wallet_balance??0),
                         "Withdrawal hold: $method — pending approval"]);
                } catch(\Throwable $e){}
            }
            notify('admin', 0, 'IB Commission Withdrawal', "{$ib->name} requested commission withdrawal of $".number_format($amount,2));
            $msg = 'Withdrawal request submitted successfully!'; $msgType = 'success';
        } else {
            $msg = implode('<br>', $errors); $msgType = 'danger';
        }
    }

    // Refresh balances after action
    try { $_wallet = dbRow("SELECT * FROM crm_ib_wallets WHERE ib_id=?",[$ib->id]); } catch(\Throwable $e){}
    $walletCommAcc   = $_wallet ? (float)$_wallet->comm_balance   : 0;
    $walletWithdrawW = $_wallet ? (float)$_wallet->wallet_balance  : 0;
    $pendingComm     = $_wallet
        ? $walletWithdrawW
        : (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=? AND status='pending'", [$ib->id]);
}

$methods = ['Wire Transfer','USDT (TRC20)','USDT (ERC20)','Bitcoin','Other'];
$history = dbRows("SELECT * FROM crm_ib_withdrawals WHERE ib_id=? ORDER BY created_at DESC LIMIT 20", [$ib->id]);

$pageTitle = 'Withdraw Commission'; $pageSection = 'withdrawal';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-money-bill-transfer"></i>Withdraw Commission</h1></div></div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= $msg ?></div><?php endif; ?>

<div class="grid-sidebar" style="grid-template-columns:460px 1fr">

<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-plus-circle"></i>New Withdrawal Request</h2></div>
  <div style="padding:12px 16px 0;display:flex;gap:12px;flex-wrap:wrap">
    <?php if($_wallet): ?>
    <div style="background:rgba(16,185,129,.07);border:1px solid rgba(16,185,129,.2);border-radius:8px;padding:8px 14px;font-size:13px;flex:1;min-width:140px">
      <div style="font-size:10px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">Available to Withdraw</div>
      <div style="font-size:17px;font-weight:800;color:#10b981"><?= money($walletWithdrawW) ?></div>
    </div>
    <div style="background:rgba(108,140,255,.07);border:1px solid rgba(108,140,255,.2);border-radius:8px;padding:8px 14px;font-size:13px;flex:1;min-width:140px">
      <div style="font-size:10px;font-weight:700;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px">Commission Earned</div>
      <div style="font-size:17px;font-weight:800;color:var(--acc)"><?= money($walletCommAcc) ?></div>
    </div>
    <?php else: ?>
    <div style="font-size:14px">Available: <strong style="color:var(--green)"><?= money($pendingComm) ?></strong></div>
    <?php endif; ?>
  </div>

  <!-- Transfer Type Tabs -->
  <div style="display:flex;gap:0;padding:10px 16px 0;border-bottom:1px solid var(--bor);margin-top:10px">
    <button type="button" id="tab-bank" onclick="switchTab('bank')" class="btn btn-xs btn-primary" style="border-radius:6px 0 0 6px;border-right:none">
      <i class="fa-solid fa-building-columns"></i> Bank / Crypto
    </button>
    <button type="button" id="tab-mt5" onclick="switchTab('mt5')" class="btn btn-xs btn-outline" style="border-radius:0 6px 6px 0">
      <i class="fa-solid fa-chart-line"></i> Transfer to MT5
    </button>
  </div>

  <!-- ── Bank / Crypto Form ── -->
  <form method="post" id="form-bank" style="padding-top:4px">
    <?= csrf_field() ?>
    <input type="hidden" name="transfer_type" value="bank">
    <div class="form-group"><label class="form-label">Amount</label>
      <input type="number" name="amount" class="form-control" min="0.01" max="<?= $pendingComm ?>" step="0.01" required placeholder="e.g. 250">
    </div>
    <div class="form-group"><label class="form-label">Payment Method</label>
      <select name="method" class="form-control" required>
        <option value="">— Select —</option>
        <?php foreach($methods as $m): ?><option value="<?= e($m) ?>"><?= e($m) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label class="form-label">Bank / Wallet Name</label><input type="text" name="bank_name" class="form-control" placeholder="Bank name or exchange"></div>
    <div class="form-group"><label class="form-label">Account / Wallet Address</label><input type="text" name="account_number" class="form-control" required placeholder="Account number or wallet address"></div>
    <div class="form-group"><label class="form-label">Account Holder / Name</label><input type="text" name="account_name" class="form-control" placeholder="Name on account"></div>
    <div class="form-group"><label class="form-label">Notes <span style="color:var(--fg2);font-size:12px">(optional)</span></label><textarea name="notes" class="form-control" rows="2"></textarea></div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-paper-plane"></i> Submit Withdrawal</button>
  </form>

  <!-- ── MT5 Transfer Form ── -->
  <form method="post" id="form-mt5" style="display:none;padding-top:4px">
    <?= csrf_field() ?>
    <input type="hidden" name="transfer_type" value="mt5">
    <div style="margin:0 16px 12px;padding:10px;background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;font-size:13px">
      <i class="fa-solid fa-bolt" style="color:var(--acc)"></i>
      Funds are credited <strong>instantly</strong> to the MT5 account. No admin approval required.
    </div>
    <div class="form-group"><label class="form-label">Amount</label>
      <input type="number" name="amount" class="form-control" min="0.01" max="<?= $pendingComm ?>" step="0.01" required placeholder="e.g. 250">
    </div>
    <div class="form-group"><label class="form-label">Transfer To</label>
      <div style="display:flex;flex-direction:column;gap:8px;margin-top:4px">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;padding:8px 12px;border:1px solid var(--bor);border-radius:7px">
          <input type="radio" name="mt5_target" value="self" checked onchange="toggleMT5Target(this.value)">
          <div>
            <div style="font-weight:600">My MT5 Account<?php if($ibOwnMt5): ?> <span style="color:var(--acc);font-size:12px">(#<?= $ibOwnMt5 ?>)</span><?php endif; ?></div>
            <?php if(!$ibOwnMt5): ?><div style="font-size:11px;color:var(--red)">No MT5 account linked — contact support</div><?php endif; ?>
          </div>
        </label>
<?php if(count($ibAllAccounts) > 1): ?>
        <div id="self-mt5-select" style="margin:-4px 0 0 28px">
          <select name="mt5_login" class="form-control" style="max-width:260px;font-size:13px">
            <?php foreach($ibAllAccounts as $a): ?>
              <option value="<?= (int)$a->mt5_login ?>" <?= (int)$a->is_primary ? 'selected' : '' ?>>
                #<?= (int)$a->mt5_login ?><?= $a->label ? ' — '.e($a->label) : '' ?><?= (int)$a->is_primary ? ' ⭐' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
<?php endif; ?>
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;padding:8px 12px;border:1px solid var(--bor);border-radius:7px">
          <input type="radio" name="mt5_target" value="other" onchange="toggleMT5Target(this.value)">
          <div style="font-weight:600">Another User's MT5 Account (find by email)</div>
        </label>
      </div>
    </div>
    <div id="target-email-row" class="form-group" style="display:none">
      <label class="form-label">Recipient's Email</label>
      <div style="display:flex;gap:8px">
        <input type="email" name="target_email" id="targetEmailInput" class="form-control" placeholder="user@example.com" oninput="clearLookup()">
        <button type="button" class="btn btn-outline" onclick="lookupEmail()" style="white-space:nowrap"><i class="fa-solid fa-magnifying-glass"></i> Find</button>
      </div>
      <div id="lookup-result" style="margin-top:8px;font-size:13px"></div>
    </div>
    <button type="submit" class="btn btn-success" style="width:100%"><i class="fa-solid fa-bolt"></i> Transfer to MT5</button>
  </form>
</div>

<!-- History -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>Withdrawal History</h2></div>
  <?php if(!$history): ?><div class="empty"><i class="fa-solid fa-inbox"></i><p>No withdrawal requests yet.</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Details</th><th>Status</th></tr></thead><tbody>
  <?php foreach($history as $h): ?><tr>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y',strtotime($h->created_at)) ?></td>
    <td class="text-orange" style="font-weight:700"><?= money($h->amount) ?></td>
    <td style="font-size:12px"><?= e($h->method ?? '—') ?></td>
    <td style="font-size:12px;color:var(--fg2)"><?= e($h->account_number ?? '—') ?></td>
    <td><?= badge($h->status) ?></td>
  </tr><?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</div>

</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function switchTab(tab) {
    document.getElementById('form-bank').style.display = tab === 'bank' ? '' : 'none';
    document.getElementById('form-mt5').style.display  = tab === 'mt5'  ? '' : 'none';
    document.getElementById('tab-bank').className = 'btn btn-xs ' + (tab === 'bank' ? 'btn-primary' : 'btn-outline') + ' ' + (tab === 'bank' ? '' : '');
    document.getElementById('tab-mt5').className  = 'btn btn-xs ' + (tab === 'mt5'  ? 'btn-primary' : 'btn-outline');
    document.getElementById('tab-bank').style.cssText = 'border-radius:6px 0 0 6px;border-right:none';
    document.getElementById('tab-mt5').style.cssText  = 'border-radius:0 6px 6px 0';
}
function toggleMT5Target(val) {
    document.getElementById('target-email-row').style.display = val === 'other' ? '' : 'none';
}
function clearLookup() {
    document.getElementById('lookup-result').innerHTML = '';
}
function lookupEmail() {
    const email = document.getElementById('targetEmailInput').value.trim();
    if (!email) return;
    const res = document.getElementById('lookup-result');
    res.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Searching…';
    fetch('withdrawal.php?action=lookup_email&email=' + encodeURIComponent(email), { credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => {
        if (d.found) {
            let html = '<span style="color:#22c55e"><i class="fa-solid fa-check-circle"></i> Found: <strong>' + d.name + '</strong> (MT5 #' + d.mt5_login + ')</span>';
            // If client has multiple accounts, show selector
            if (d.accounts && d.accounts.length > 1) {
                html += '<div style="margin-top:6px"><select name="target_mt5_login" class="form-control" style="max-width:260px;font-size:13px">';
                d.accounts.forEach(function(a) {
                    html += '<option value="' + a.mt5_login + '"' + (a.is_primary ? ' selected' : '') + '>#' + a.mt5_login + (a.label ? ' — ' + a.label : '') + (a.is_primary ? ' ⭐' : '') + '</option>';
                });
                html += '</select></div>';
            }
            res.innerHTML = html;
        } else {
            res.innerHTML = '<span style="color:#ef4444"><i class="fa-solid fa-xmark-circle"></i> No user found with that email or no MT5 account linked.</span>';
        }
    })
    .catch(() => { res.innerHTML = '<span style="color:#ef4444">Lookup failed.</span>'; });
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
