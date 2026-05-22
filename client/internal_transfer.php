<?php
/**
 * Client Portal — Internal Transfer
 * Transfer balance between the client's own MT5 accounts.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// Permission gate
$_perms = getClientPermissions($client->id);
if (!(int)$_perms->can_transfer) {
    $pageTitle = 'Internal Transfer'; $pageSection = 'internal_transfer';
    ob_start(); ?>
    <div class="page-hdr"><div><h1><i class="fa-solid fa-arrows-left-right"></i>Internal Transfer</h1></div></div>
    <div class="alert alert-warning" style="margin-top:16px">
      <i class="fa-solid fa-lock"></i> <strong>Internal transfers are currently restricted on your account.</strong>
      Please contact support if you believe this is an error.
    </div>
    <?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; exit;
}

// Get client's MT5 accounts
$accounts = getClientAccounts($client->id);
// Also include legacy single login
if ($client->mt5_login && !array_filter($accounts, fn($a) => (int)$a->mt5_login === (int)$client->mt5_login)) {
    $legacy = new stdClass();
    $legacy->mt5_login  = $client->mt5_login;
    $legacy->label      = 'Primary';
    $legacy->is_primary = 1;
    $accounts = array_merge([$legacy], $accounts);
}

// Fetch live balances from MT5
$balances = [];
foreach ($accounts as $acc) {
    try {
        $r = apiGet('/api/account/'.(int)$acc->mt5_login);
        $balances[(int)$acc->mt5_login] = [
            'balance' => (float)($r['balance'] ?? $r['Balance'] ?? 0),
            'equity'  => (float)($r['equity']  ?? $r['Equity']  ?? 0),
            'group'   => $r['group'] ?? $r['Group'] ?? '',
        ];
    } catch(\Throwable $e) {
        $balances[(int)$acc->mt5_login] = ['balance'=>0,'equity'=>0,'group'=>''];
    }
}

// ── Process transfer ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $fromLogin = (int)($_POST['from_login'] ?? 0);
    $toLogin   = (int)($_POST['to_login']   ?? 0);
    $amount    = round((float)($_POST['amount'] ?? 0), 2);
    $comment   = trim($_POST['comment'] ?? '');

    $validLogins = array_map(fn($a) => (int)$a->mt5_login, $accounts);

    $errors = [];
    if (!in_array($fromLogin, $validLogins)) $errors[] = 'Invalid source account.';
    if (!in_array($toLogin,   $validLogins)) $errors[] = 'Invalid destination account.';
    if ($fromLogin === $toLogin)             $errors[] = 'Source and destination must be different accounts.';
    if ($amount <= 0)                        $errors[] = 'Please enter a valid amount greater than 0.';

    $fromBalance = $balances[$fromLogin]['balance'] ?? 0;
    if ($amount > $fromBalance)              $errors[] = 'Insufficient balance. Available: '.money($fromBalance);

    if (!$errors) {
        $commentText = $comment ?: "Internal transfer from MT5 #{$fromLogin} to #{$toLogin}";

        // Step 1: Withdraw from source
        $wRes = apiPost('/api/balance/withdraw', [
            'login'   => $fromLogin,
            'amount'  => $amount,
            'comment' => $commentText,
        ]);

        if (empty($wRes['success'])) {
            $errors[] = 'Withdrawal from MT5 #'.$fromLogin.' failed: '.($wRes['message'] ?? $wRes['error'] ?? 'API error');
        } else {
            $fromDeal = $wRes['dealId'] ?? 0;

            // Step 2: Deposit to destination
            $dRes = apiPost('/api/balance/deposit', [
                'login'   => $toLogin,
                'amount'  => $amount,
                'comment' => $commentText,
            ]);

            if (empty($dRes['success'])) {
                // Rollback — re-deposit to source
                apiPost('/api/balance/deposit', ['login'=>$fromLogin,'amount'=>$amount,'comment'=>'Rollback: failed transfer to #'.$toLogin]);
                $errors[] = 'Deposit to MT5 #'.$toLogin.' failed. Funds have been returned to source account.';
            } else {
                $toDeal = $dRes['dealId'] ?? 0;
                dbExec("INSERT INTO crm_internal_transfers (client_id,from_login,to_login,amount,comment,status,from_deal,to_deal) VALUES (?,?,?,?,?,'ok',?,?)",
                    [$client->id, $fromLogin, $toLogin, $amount, $commentText, $fromDeal, $toDeal]);
                notify('client', $client->id, 'Internal Transfer Complete',
                    money($amount).' transferred from MT5 #'.$fromLogin.' to MT5 #'.$toLogin.'.');

                // Refresh balances after transfer
                foreach ([$fromLogin, $toLogin] as $lg) {
                    try {
                        $r = apiGet("/api/account/{$lg}");
                        $balances[$lg] = ['balance'=>(float)($r['balance']??0),'equity'=>(float)($r['equity']??0),'group'=>$r['group']??''];
                    } catch(\Throwable $e) {}
                }

                $msg = money($amount).' successfully transferred from MT5 #'.$fromLogin.' to MT5 #'.$toLogin.'.';
                $msgType = 'success';
            }
        }
    }

    if ($errors) { $msg = implode('<br>', $errors); $msgType = 'danger'; }
}

// Transfer history
$history = dbRows(
    "SELECT * FROM crm_internal_transfers WHERE client_id=? ORDER BY created_at DESC LIMIT 20",
    [$client->id]
) ?: [];

$pageTitle = 'Internal Transfer'; $pageSection = 'internal_transfer';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-arrows-left-right"></i>Internal Transfer</h1>
    <div style="font-size:13px;color:var(--fg2)">Move funds between your own MT5 trading accounts instantly</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<?php if(count($accounts) < 2): ?>
<div class="card">
  <div style="padding:32px;text-align:center">
    <i class="fa-solid fa-arrows-left-right" style="font-size:40px;color:var(--fg2);margin-bottom:14px;display:block"></i>
    <div style="font-size:16px;font-weight:700;margin-bottom:8px">No Multiple Accounts Found</div>
    <div style="color:var(--fg2);font-size:13px">Internal transfers require at least two MT5 accounts. Contact support to open an additional account.</div>
  </div>
</div>
<?php else: ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;align-items:start">

<!-- Transfer Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>New Transfer</h2></div>
  <form method="post" style="padding:16px" onsubmit="return confirmTransfer()">
    <?= csrf_field() ?>

    <!-- Account Balances -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;margin-bottom:18px">
    <?php foreach($accounts as $acc):
      $bal = $balances[(int)$acc->mt5_login] ?? [];
    ?>
    <div style="background:var(--inp);border-radius:10px;padding:12px;text-align:center">
      <div style="font-size:11px;color:var(--fg2);font-weight:600;margin-bottom:4px">MT5 #<?= (int)$acc->mt5_login ?><?= $acc->is_primary?' ⭐':'' ?></div>
      <div style="font-size:16px;font-weight:800;color:var(--acc)"><?= money($bal['balance']??0) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Balance</div>
      <?php if($acc->label): ?><div style="font-size:10.5px;color:var(--fg2);margin-top:2px"><?= e($acc->label) ?></div><?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div>

    <div class="form-group">
      <label class="form-label">From Account</label>
      <select name="from_login" id="from-login" class="form-control" required onchange="updateMax()">
        <option value="">— Select source —</option>
        <?php foreach($accounts as $acc):
          $bal = $balances[(int)$acc->mt5_login]['balance'] ?? 0;
        ?>
        <option value="<?= (int)$acc->mt5_login ?>"
                data-balance="<?= $bal ?>"
                <?= isset($_POST['from_login'])&&(int)$_POST['from_login']===(int)$acc->mt5_login?'selected':'' ?>>
          MT5 #<?= (int)$acc->mt5_login ?><?= $acc->is_primary?' ⭐':'' ?> — <?= money($bal) ?>
          <?= $acc->label?' ('.$acc->label.')':'' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-group">
      <label class="form-label">To Account</label>
      <select name="to_login" id="to-login" class="form-control" required>
        <option value="">— Select destination —</option>
        <?php foreach($accounts as $acc): ?>
        <option value="<?= (int)$acc->mt5_login ?>"
                <?= isset($_POST['to_login'])&&(int)$_POST['to_login']===(int)$acc->mt5_login?'selected':'' ?>>
          MT5 #<?= (int)$acc->mt5_login ?><?= $acc->is_primary?' ⭐':'' ?>
          <?= $acc->label?' ('.$acc->label.')':'' ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="form-group">
      <label class="form-label">Amount (USD)</label>
      <div style="position:relative">
        <input type="number" name="amount" id="transfer-amount" class="form-control"
               min="1" step="0.01" required placeholder="0.00"
               value="<?= e($_POST['amount']??'') ?>"
               style="padding-right:70px">
        <button type="button" onclick="setMax()" style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:var(--acc-g);border:none;color:var(--acc);font-size:11px;font-weight:700;padding:3px 8px;border-radius:4px;cursor:pointer">MAX</button>
      </div>
      <div id="balance-hint" style="font-size:11.5px;color:var(--fg2);margin-top:4px"></div>
    </div>

    <div class="form-group">
      <label class="form-label">Note <span style="color:var(--fg2);font-size:12px">(optional)</span></label>
      <input type="text" name="comment" class="form-control" maxlength="200"
             placeholder="e.g. Moving funds to trading account" value="<?= e($_POST['comment']??'') ?>">
    </div>

    <div style="background:rgba(108,140,255,.07);border-radius:8px;padding:11px 14px;font-size:12.5px;color:var(--fg2);margin-bottom:16px">
      <i class="fa-solid fa-bolt" style="color:var(--acc)"></i>
      Transfers are processed <strong>instantly</strong> via the MT5 API. No fees apply.
    </div>

    <button type="submit" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-arrows-left-right"></i> Transfer Now
    </button>
  </form>
</div>

<!-- History -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i>Transfer History</h2></div>
  <?php if(!$history): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No transfers yet.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>From</th><th>To</th><th>Amount</th><th>Status</th><th>Date</th></tr></thead>
  <tbody>
  <?php foreach($history as $t): ?>
  <tr>
    <td><code style="font-size:11.5px">#<?= $t->from_login ?></code></td>
    <td><code style="font-size:11.5px">#<?= $t->to_login ?></code></td>
    <td style="font-weight:700;color:var(--acc)"><?= money($t->amount) ?></td>
    <td><?= badge($t->status) ?></td>
    <td style="font-size:11.5px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($t->created_at)) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

</div>
<?php endif; ?>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function updateMax() {
  var sel = document.getElementById('from-login');
  var opt = sel.options[sel.selectedIndex];
  var bal = parseFloat(opt?.dataset?.balance || 0);
  var hint = document.getElementById('balance-hint');
  if (hint) hint.textContent = bal > 0 ? 'Available balance: ' + bal.toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}) + ' USD' : '';
  document.getElementById('transfer-amount').max = bal;
}

function setMax() {
  var sel = document.getElementById('from-login');
  var opt = sel.options[sel.selectedIndex];
  var bal = parseFloat(opt?.dataset?.balance || 0);
  if (bal > 0) document.getElementById('transfer-amount').value = bal.toFixed(2);
}

function confirmTransfer() {
  var from   = document.getElementById('from-login').options[document.getElementById('from-login').selectedIndex]?.text || '?';
  var to     = document.getElementById('to-login').options[document.getElementById('to-login').selectedIndex]?.text || '?';
  var amount = parseFloat(document.getElementById('transfer-amount').value || 0);
  if (amount <= 0) return false;
  return confirm('Transfer $' + amount.toFixed(2) + '\nFrom: ' + from + '\nTo: ' + to + '\n\nProceed?');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
