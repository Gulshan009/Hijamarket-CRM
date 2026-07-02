<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// Ensure wallet row exists
dbExec("INSERT IGNORE INTO crm_client_wallets (client_id) VALUES (?)", [$client->id]);
$wallet  = dbRow("SELECT * FROM crm_client_wallets WHERE client_id=?", [$client->id]);
$balance = (float)($wallet->balance ?? 0);

$clientAccounts = getClientAccounts($client->id);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act      = trim($_POST['action'] ?? '');
    $mt5Login = (int)($_POST['mt5_login'] ?? 0);
    $txAmount = round((float)($_POST['amount'] ?? 0), 2);

    $validLogin = false;
    foreach ($clientAccounts as $acc) {
        if ((int)$acc->mt5_login === $mt5Login) { $validLogin = true; break; }
    }

    // ── Wallet → MT5 ──────────────────────────────────────────────────────────
    if ($act === 'transfer_to_mt5') {
        if (!$mt5Login || !$validLogin) {
            $msg = 'Please select a valid MT5 account.'; $msgType = 'danger';
        } elseif ($txAmount < 1) {
            $msg = 'Minimum transfer is $1.00.'; $msgType = 'danger';
        } elseif ($txAmount > $balance) {
            $msg = 'Insufficient wallet balance. Available: ' . money($balance) . '.'; $msgType = 'danger';
        } elseif (isDemoMode()) {
            $msg = 'Demo: Transfer simulated — MT5 #' . $mt5Login . ' would be credited.'; $msgType = 'success';
        } else {
            $res = apiPost('/api/balance/deposit', [
                'login'   => $mt5Login,
                'amount'  => $txAmount,
                'comment' => 'Wallet → MT5 #' . $mt5Login,
            ]);
            if ($res['success'] ?? false) {
                dbAffect("UPDATE crm_client_wallets SET balance=GREATEST(0,balance-?),total_withdrawn=total_withdrawn+? WHERE client_id=?",
                    [$txAmount, $txAmount, $client->id]);
                $balAfter = (float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?", [$client->id]) ?? 0);
                dbExec("INSERT INTO crm_wallet_transactions (client_id,type,amount,balance_after,note) VALUES (?,?,?,?,?)",
                    [$client->id, 'transfer_to_mt5', $txAmount, $balAfter,
                     "Transfer to MT5 #$mt5Login (deal: " . ($res['dealId'] ?? 'N/A') . ")"]);
                notify('client', $client->id, 'Wallet → MT5 Transfer',
                    money($txAmount) . ' transferred from Wallet to MT5 #' . $mt5Login . '.');
                notify('admin', 0, 'Wallet→MT5 Transfer',
                    $client->first_name . ' ' . $client->last_name . ' transferred ' . money($txAmount) . ' from Wallet to MT5 #' . $mt5Login . '.',
                    'client_view.php?id=' . $client->id);
                $msg = money($txAmount) . ' transferred to MT5 <strong>#' . $mt5Login . '</strong>.';
                $msgType = 'success';
            } else {
                $msg = 'MT5 credit failed: ' . e($res['error'] ?? $res['message'] ?? 'Unknown error') . '. No funds moved.';
                $msgType = 'danger';
            }
        }
    }

    // ── MT5 → Wallet ──────────────────────────────────────────────────────────
    elseif ($act === 'transfer_from_mt5') {
        if (!$mt5Login || !$validLogin) {
            $msg = 'Please select a valid MT5 account.'; $msgType = 'danger';
        } elseif ($txAmount < 1) {
            $msg = 'Minimum transfer is $1.00.'; $msgType = 'danger';
        } elseif (isDemoMode()) {
            $msg = 'Demo: Transfer simulated — MT5 #' . $mt5Login . ' would be debited.'; $msgType = 'success';
        } else {
            $res = apiPost('/api/balance/withdraw', [
                'login'   => $mt5Login,
                'amount'  => $txAmount,
                'comment' => 'MT5 #' . $mt5Login . ' → Wallet',
            ]);
            if ($res['success'] ?? false) {
                dbAffect("UPDATE crm_client_wallets SET balance=balance+?,total_deposited=total_deposited+? WHERE client_id=?",
                    [$txAmount, $txAmount, $client->id]);
                $balAfter = (float)(dbVal("SELECT balance FROM crm_client_wallets WHERE client_id=?", [$client->id]) ?? 0);
                dbExec("INSERT INTO crm_wallet_transactions (client_id,type,amount,balance_after,note) VALUES (?,?,?,?,?)",
                    [$client->id, 'transfer_from_mt5', $txAmount, $balAfter,
                     "Transfer from MT5 #$mt5Login (deal: " . ($res['dealId'] ?? 'N/A') . ")"]);
                notify('client', $client->id, 'MT5 → Wallet Transfer',
                    money($txAmount) . ' transferred from MT5 #' . $mt5Login . ' to your Wallet.');
                notify('admin', 0, 'MT5→Wallet Transfer',
                    $client->first_name . ' ' . $client->last_name . ' transferred ' . money($txAmount) . ' from MT5 #' . $mt5Login . ' to Wallet.',
                    'client_view.php?id=' . $client->id);
                $msg = money($txAmount) . ' transferred from MT5 <strong>#' . $mt5Login . '</strong> to your Wallet.';
                $msgType = 'success';
            } else {
                $msg = 'MT5 debit failed: ' . e($res['error'] ?? $res['message'] ?? 'Unknown error') . '. No funds moved.';
                $msgType = 'danger';
            }
        }
    }

    if ($msgType === 'success') {
        $wallet  = dbRow("SELECT * FROM crm_client_wallets WHERE client_id=?", [$client->id]);
        $balance = (float)($wallet->balance ?? 0);
    }
}

// Fetch MT5 balances for display
$mt5Balances = [];
$mt5TotalBalance = 0.0;
foreach ($clientAccounts as $_acc) {
    $_data = apiGet('/api/account/' . (int)$_acc->mt5_login) ?: [];
    $_bal  = (float)($_data['balance'] ?? 0);
    $mt5Balances[(int)$_acc->mt5_login] = $_bal;
    $mt5TotalBalance += $_bal;
}

$txns = dbRows("SELECT * FROM crm_wallet_transactions WHERE client_id=? ORDER BY created_at DESC LIMIT 50", [$client->id]);

$pageTitle = 'My Wallet'; $pageSection = 'wallet';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-wallet"></i>My Wallet</h1>
    <div style="font-size:13px;color:var(--fg2)">Transfer funds between your Wallet and MT5 accounts</div>
  </div>
  <a href="deposit.php?dest=wallet" class="btn btn-primary"><i class="fa-solid fa-download"></i> Deposit to Wallet</a>
</div>

<?php if ($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= nl2br($msg) ?></div><?php endif; ?>

<!-- Balance summary -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:20px">
  <div class="card" style="margin-bottom:0;border-left:4px solid #10b981">
    <div style="padding:18px">
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;letter-spacing:.05em;margin-bottom:5px">Wallet Balance</div>
      <div style="font-size:28px;font-weight:800;color:#10b981;font-family:monospace"><?= money($balance) ?></div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0;border-left:4px solid var(--acc)">
    <div style="padding:18px">
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;letter-spacing:.05em;margin-bottom:5px">MT5 Balance<?= count($clientAccounts) > 1 ? ' ('.count($clientAccounts).' accts)' : '' ?></div>
      <div style="font-size:28px;font-weight:800;color:var(--acc);font-family:monospace"><?= money($mt5TotalBalance) ?></div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div style="padding:18px">
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;letter-spacing:.05em;margin-bottom:5px">Total Deposited</div>
      <div style="font-size:20px;font-weight:700;font-family:monospace"><?= money((float)($wallet->total_deposited ?? 0)) ?></div>
    </div>
  </div>
  <div class="card" style="margin-bottom:0">
    <div style="padding:18px">
      <div style="font-size:11px;color:var(--fg2);font-weight:700;text-transform:uppercase;letter-spacing:.05em;margin-bottom:5px">Total Transferred Out</div>
      <div style="font-size:20px;font-weight:700;font-family:monospace"><?= money((float)($wallet->total_withdrawn ?? 0)) ?></div>
    </div>
  </div>
</div>

<!-- Transfer forms: side by side -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">

<!-- Wallet → MT5 -->
<div class="card" style="margin-bottom:0">
  <div class="card-header" style="border-bottom:2px solid rgba(108,140,255,.2)">
    <h2 style="color:var(--acc)"><i class="fa-solid fa-right-long"></i> Wallet → MT5</h2>
  </div>
  <?php if ($balance <= 0): ?>
  <div style="padding:16px">
    <div class="alert alert-warning" style="margin:0;font-size:13px">
      <i class="fa-solid fa-triangle-exclamation"></i>
      Wallet is empty. <a href="deposit.php?dest=wallet" style="color:inherit;font-weight:700">Deposit first</a>.
    </div>
  </div>
  <?php elseif (empty($clientAccounts)): ?>
  <div style="padding:16px">
    <div class="alert alert-warning" style="margin:0;font-size:13px">
      <i class="fa-solid fa-triangle-exclamation"></i>
      No MT5 account found. <a href="trading_accounts.php" style="color:inherit;font-weight:700">Open one first</a>.
    </div>
  </div>
  <?php else: ?>
  <form method="post" style="padding:16px;display:flex;flex-direction:column;gap:14px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="transfer_to_mt5">
    <div class="form-group" style="margin:0">
      <label class="form-label">MT5 Account</label>
      <?php if (count($clientAccounts) === 1): ?>
        <input type="hidden" name="mt5_login" value="<?= (int)$clientAccounts[0]->mt5_login ?>">
        <input type="text" class="form-control" value="#<?= (int)$clientAccounts[0]->mt5_login ?><?= $clientAccounts[0]->label ? ' — '.e($clientAccounts[0]->label) : '' ?>" readonly style="opacity:.7">
      <?php else: ?>
        <select name="mt5_login" class="form-control" required>
          <option value="">— Select Account —</option>
          <?php foreach ($clientAccounts as $acc): ?>
          <option value="<?= (int)$acc->mt5_login ?>"<?= $acc->is_primary ? ' selected' : '' ?>>
            #<?= (int)$acc->mt5_login ?><?= $acc->label ? ' — '.e($acc->label) : '' ?><?= $acc->is_primary ? ' ★' : '' ?>
          </option>
          <?php endforeach; ?>
        </select>
      <?php endif; ?>
    </div>
    <div class="form-group" style="margin:0">
      <label class="form-label">Amount (USD)</label>
      <div style="position:relative">
        <input type="number" name="amount" class="form-control" min="1" max="<?= $balance ?>" step="0.01" required placeholder="0.00" style="padding-right:56px">
        <button type="button"
          onclick="this.closest('form').querySelector('[name=amount]').value='<?= number_format($balance, 2, '.', '') ?>'"
          style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:var(--acc-g);border:none;color:var(--acc);font-size:11px;font-weight:700;padding:3px 7px;border-radius:4px;cursor:pointer">MAX</button>
      </div>
      <div style="font-size:12px;color:var(--fg2);margin-top:4px">Available: <strong style="color:#10b981"><?= money($balance) ?></strong></div>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%;margin-top:4px">
      <i class="fa-solid fa-right-long"></i> Transfer to MT5
    </button>
  </form>
  <?php endif; ?>
</div>

<!-- MT5 → Wallet -->
<div class="card" style="margin-bottom:0">
  <div class="card-header" style="border-bottom:2px solid rgba(16,185,129,.2)">
    <h2 style="color:#10b981"><i class="fa-solid fa-left-long"></i> MT5 → Wallet</h2>
  </div>
  <?php if (empty($clientAccounts)): ?>
  <div style="padding:16px">
    <div class="alert alert-warning" style="margin:0;font-size:13px">
      <i class="fa-solid fa-triangle-exclamation"></i>
      No MT5 account found. <a href="trading_accounts.php" style="color:inherit;font-weight:700">Open one first</a>.
    </div>
  </div>
  <?php else:
    $firstLogin  = (int)$clientAccounts[0]->mt5_login;
    $firstBal    = $mt5Balances[$firstLogin] ?? 0;
  ?>
  <form method="post" style="padding:16px;display:flex;flex-direction:column;gap:14px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="transfer_from_mt5">
    <div class="form-group" style="margin:0">
      <label class="form-label">MT5 Account</label>
      <?php if (count($clientAccounts) === 1): ?>
        <input type="hidden" name="mt5_login" value="<?= $firstLogin ?>">
        <input type="text" class="form-control" value="#<?= $firstLogin ?><?= $clientAccounts[0]->label ? ' — '.e($clientAccounts[0]->label) : '' ?>" readonly style="opacity:.7">
      <?php else: ?>
        <select name="mt5_login" id="from-mt5-select" class="form-control" required onchange="updateFromMt5Balance(this.value)">
          <option value="">— Select Account —</option>
          <?php foreach ($clientAccounts as $acc): ?>
          <option value="<?= (int)$acc->mt5_login ?>"<?= $acc->is_primary ? ' selected' : '' ?>>
            #<?= (int)$acc->mt5_login ?><?= $acc->label ? ' — '.e($acc->label) : '' ?><?= $acc->is_primary ? ' ★' : '' ?>
          </option>
          <?php endforeach; ?>
        </select>
      <?php endif; ?>
    </div>
    <div class="form-group" style="margin:0">
      <label class="form-label">Amount (USD)</label>
      <div style="position:relative">
        <input type="number" name="amount" id="from-mt5-amount" class="form-control" min="1" step="0.01" required placeholder="0.00" style="padding-right:56px">
        <button type="button" id="from-mt5-max"
          onclick="document.getElementById('from-mt5-amount').value=document.getElementById('from-mt5-max').dataset.bal"
          data-bal="<?= number_format($firstBal, 2, '.', '') ?>"
          style="position:absolute;right:8px;top:50%;transform:translateY(-50%);background:rgba(16,185,129,.15);border:none;color:#10b981;font-size:11px;font-weight:700;padding:3px 7px;border-radius:4px;cursor:pointer">MAX</button>
      </div>
      <div style="font-size:12px;margin-top:5px">
        MT5 Available: <strong id="from-mt5-bal-display" style="color:var(--acc)"><?= money($firstBal) ?></strong>
      </div>
    </div>
    <button type="submit" class="btn" style="width:100%;background:#10b981;color:#fff;border:none;border-radius:var(--rs);padding:10px;font-weight:700;cursor:pointer;margin-top:4px">
      <i class="fa-solid fa-left-long"></i> Transfer to Wallet
    </button>
  </form>
  <script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
  var _mt5Bals = <?= json_encode($mt5Balances) ?>;
  function updateFromMt5Balance(login) {
    var bal = _mt5Bals[login] || 0;
    document.getElementById('from-mt5-bal-display').textContent = '$' + bal.toLocaleString('en', {minimumFractionDigits:2, maximumFractionDigits:2});
    var maxBtn = document.getElementById('from-mt5-max');
    maxBtn.dataset.bal = bal.toFixed(2);
  }
  // Init for pre-selected account (multi-account case)
  (function(){ var sel = document.getElementById('from-mt5-select'); if (sel && sel.value) updateFromMt5Balance(sel.value); })();
  </script>
  <?php endif; ?>
</div>

</div><!-- /transfer forms grid -->

<!-- Transaction history -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Wallet Transactions</h2></div>
  <?php if (!$txns): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No wallet transactions yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>Date</th><th>Type</th><th>Amount</th><th>Balance After</th><th>Note</th></tr></thead>
    <tbody>
    <?php foreach ($txns as $t):
      $typeMap = [
          'deposit'           => ['Deposit',         '#10b981', 'fa-download'],
          'withdrawal'        => ['Withdrawal',       '#ef4444', 'fa-upload'],
          'transfer_to_mt5'   => ['Wallet → MT5',     '#6c8cff', 'fa-right-long'],
          'transfer_from_mt5' => ['MT5 → Wallet',     '#10b981', 'fa-left-long'],
          'admin_credit'      => ['Admin Credit',      '#10b981', 'fa-circle-plus'],
          'admin_debit'       => ['Admin Debit',       '#ef4444', 'fa-circle-minus'],
      ];
      [$label, $color, $icon] = $typeMap[$t->type] ?? [$t->type, 'var(--fg2)', 'fa-circle'];
      $isIn = in_array($t->type, ['deposit','transfer_from_mt5','admin_credit']);
    ?>
    <tr>
      <td style="font-size:12px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($t->created_at)) ?></td>
      <td><span style="color:<?= $color ?>;font-size:13px;font-weight:600"><i class="fa-solid <?= $icon ?>"></i> <?= $label ?></span></td>
      <td style="font-weight:700;color:<?= $isIn ? '#10b981' : '#ef4444' ?>;font-family:monospace">
        <?= $isIn ? '+' : '−' ?><?= money((float)$t->amount) ?>
      </td>
      <td style="font-family:monospace;font-size:13px"><?= money((float)$t->balance_after) ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($t->note) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
