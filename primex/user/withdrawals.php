<?php
/**
 * PrimeX — Withdrawals (supports regular, compounding, and rank wallets)
 * Withdrawal limit: 2× total principal across all accounts.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$msg = $err = '';

// Gather all withdrawable wallets
$walletOptions = [];

// MT5 account wallets
$mtAccounts = pxRows(
    "SELECT a.id, a.mt5_login, a.label, a.mode, a.principal,
            w.regular_wallet, w.compounding_wallet, w.compounding_unlocked, w.total_withdrawn
     FROM px_mt5_accounts a
     LEFT JOIN px_wallets w ON w.account_id = a.id
     WHERE a.user_id = ? AND a.status = 'active'",
    [$user->id]
);
foreach ($mtAccounts as $a) {
    if ($a->mode === 'regular' && (float)$a->regular_wallet > 0) {
        $walletOptions[] = [
            'account_id'  => $a->id,
            'wallet_type' => 'regular',
            'label'       => "MT5 {$a->mt5_login} — Regular Wallet",
            'balance'     => (float)$a->regular_wallet,
        ];
    }
    if ($a->mode === 'compounding' && $a->compounding_unlocked && (float)$a->compounding_wallet > 0) {
        $walletOptions[] = [
            'account_id'  => $a->id,
            'wallet_type' => 'compounding',
            'label'       => "MT5 {$a->mt5_login} — Compounding Wallet",
            'balance'     => (float)$a->compounding_wallet,
        ];
    }
}
// Rank wallet
$rankBalance = (float)($user->withdrawal_wallet ?? 0);
if ($rankBalance > 0) {
    $walletOptions[] = [
        'account_id'  => null,
        'wallet_type' => 'rank',
        'label'       => 'Rank Commission Wallet',
        'balance'     => $rankBalance,
    ];
}

$limits = pxTotalWithdrawalLimit($user->id);
// Include rank initial_deposit in the limit calculation
$rankInitial = (float)($user->initial_deposit ?? 0);
$rankLimit   = $rankInitial * PX_WITHDRAWAL_MULTIPLIER;
$rankWithdrawn = (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM rank_withdrawals WHERE user_id=? AND wallet_type='rank' AND status IN ('pending','approved')", [$user->id]);
$rankRemaining = max(0, $rankLimit - $rankWithdrawn);

$combinedLimit     = $limits['total_limit'] + $rankLimit;
$combinedWithdrawn = $limits['total_withdrawn'] + $rankWithdrawn;
$combinedRemaining = max(0, $combinedLimit - $combinedWithdrawn);

// ── Process withdrawal request ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && px_csrf_check()) {
    $amount     = round((float)($_POST['amount'] ?? 0), 2);
    $walletKey  = $_POST['wallet_key'] ?? '';
    $parts      = explode('|', $walletKey);
    $wAccountId = ($parts[0] ?? '') !== '' ? (int)$parts[0] : null;
    $wType      = $parts[1] ?? 'rank';

    // Find the selected wallet option
    $selectedWallet = null;
    foreach ($walletOptions as $wo) {
        if ($wo['account_id'] === $wAccountId && $wo['wallet_type'] === $wType) {
            $selectedWallet = $wo;
            break;
        }
    }

    if (!$selectedWallet) {
        $err = 'Invalid wallet selected.';
    } elseif ($amount < 1) {
        $err = 'Minimum withdrawal is $1.00';
    } elseif ($amount > $selectedWallet['balance']) {
        $err = 'Amount exceeds wallet balance ('.money($selectedWallet['balance']).')';
    } elseif ($amount > $combinedRemaining) {
        $err = 'Amount exceeds remaining withdrawal limit ('.money($combinedRemaining).')';
    } else {
        // Validate payout destination
        $payoutMethod  = trim($_POST['payout_method'] ?? '');
        $payoutDetails = [];
        if ($payoutMethod === 'bank') {
            $payoutDetails = [
                'bank_name'      => trim($_POST['wd_bank_name']      ?? ''),
                'account_name'   => trim($_POST['wd_account_name']   ?? ''),
                'account_number' => trim($_POST['wd_account_number'] ?? ''),
                'iban'           => trim($_POST['wd_iban']           ?? ''),
                'swift'          => trim($_POST['wd_swift']          ?? ''),
            ];
            if (!$payoutDetails['bank_name'] || !$payoutDetails['account_number']) {
                $err = 'Please provide bank name and account number for withdrawal.';
            }
        } elseif ($payoutMethod === 'crypto') {
            $payoutDetails = [
                'currency' => strtoupper(trim($_POST['wd_currency'] ?? '')),
                'network'  => trim($_POST['wd_network']  ?? ''),
                'address'  => trim($_POST['wd_address']  ?? ''),
                'memo'     => trim($_POST['wd_memo']     ?? ''),
            ];
            if (!$payoutDetails['address']) {
                $err = 'Please provide a crypto wallet address.';
            }
        } elseif ($payoutMethod === 'ewallet') {
            $payoutDetails = [
                'provider' => trim($_POST['wd_ewallet_provider'] ?? ''),
                'email'    => trim($_POST['wd_ewallet_email']    ?? ''),
            ];
            if (!$payoutDetails['email']) {
                $err = 'Please provide your e-wallet email or ID.';
            }
        } else {
            $err = 'Please select a withdrawal payout method.';
        }
    }
    if (!$err) {
        global $px_db;
        $px_db->beginTransaction();
        try {
            // Deduct from wallet
            if ($wType === 'regular') {
                pxAffect("UPDATE px_wallets SET regular_wallet = regular_wallet - ?, total_withdrawn = total_withdrawn + ? WHERE account_id=?",
                    [$amount, $amount, $wAccountId]);
            } elseif ($wType === 'compounding') {
                pxAffect("UPDATE px_wallets SET compounding_wallet = compounding_wallet - ?, total_withdrawn = total_withdrawn + ? WHERE account_id=?",
                    [$amount, $amount, $wAccountId]);
            } elseif ($wType === 'rank') {
                pxAffect("UPDATE rank_user_profiles SET withdrawal_wallet = withdrawal_wallet - ?, total_withdrawn = total_withdrawn + ? WHERE id=?",
                    [$amount, $amount, $user->id]);
            }

            // Insert withdrawal record
            pxExec("INSERT INTO rank_withdrawals (user_id, account_id, wallet_type, amount, payout_method, payout_details, status) VALUES (?,?,?,?,?,?,'pending')",
                [$user->id, $wAccountId, $wType, $amount, $payoutMethod, json_encode($payoutDetails, JSON_UNESCAPED_UNICODE)]);

            $px_db->commit();
            $msg = "Withdrawal request of ".money($amount)." from {$selectedWallet['label']} submitted. Pending admin approval.";
            pxNotify($user->id, 'Withdrawal Submitted', "Your withdrawal of ".money($amount)." is pending admin approval.", 'info');
            pxAudit('user_withdrawal', ['amount'=>$amount, 'wallet_type'=>$wType, 'account_id'=>$wAccountId], null, $user->id);

            // Reload user data
            $user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$user->id]);
            $limits = pxTotalWithdrawalLimit($user->id);
            $rankWithdrawn = (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM rank_withdrawals WHERE user_id=? AND wallet_type='rank' AND status IN ('pending','approved')", [$user->id]);
            $combinedWithdrawn = $limits['total_withdrawn'] + $rankWithdrawn;
            $combinedRemaining = max(0, $combinedLimit - $combinedWithdrawn);

            // Refresh wallet options
            $walletOptions = [];
            $mtAccounts = pxRows(
                "SELECT a.id, a.mt5_login, a.label, a.mode, a.principal,
                        w.regular_wallet, w.compounding_wallet, w.compounding_unlocked, w.total_withdrawn
                 FROM px_mt5_accounts a
                 LEFT JOIN px_wallets w ON w.account_id = a.id
                 WHERE a.user_id = ? AND a.status = 'active'",
                [$user->id]
            );
            foreach ($mtAccounts as $a) {
                if ($a->mode === 'regular' && (float)$a->regular_wallet > 0)
                    $walletOptions[] = ['account_id'=>$a->id,'wallet_type'=>'regular','label'=>"MT5 {$a->mt5_login} — Regular Wallet",'balance'=>(float)$a->regular_wallet];
                if ($a->mode === 'compounding' && $a->compounding_unlocked && (float)$a->compounding_wallet > 0)
                    $walletOptions[] = ['account_id'=>$a->id,'wallet_type'=>'compounding','label'=>"MT5 {$a->mt5_login} — Compounding Wallet",'balance'=>(float)$a->compounding_wallet];
            }
            $rankBalance = (float)($user->withdrawal_wallet ?? 0);
            if ($rankBalance > 0)
                $walletOptions[] = ['account_id'=>null,'wallet_type'=>'rank','label'=>'Rank Commission Wallet','balance'=>$rankBalance];

        } catch (\Exception $ex) {
            $px_db->rollBack();
            $err = 'Withdrawal failed: '.$ex->getMessage();
        }
    }
}

// History
$page    = max(1,(int)($_GET['page']??1));
$perPage = 20;
$offset  = ($page-1)*$perPage;
$total   = (int)pxVal("SELECT COUNT(*) FROM rank_withdrawals WHERE user_id=?", [$user->id]);
$wds     = pxRows("SELECT w.*, a.mt5_login, a.label AS acct_label FROM rank_withdrawals w LEFT JOIN px_mt5_accounts a ON a.id=w.account_id WHERE w.user_id=? ORDER BY w.created_at DESC LIMIT $perPage OFFSET $offset", [$user->id]);
$pages   = max(1,(int)ceil($total/$perPage));

$pageTitle   = 'Withdrawals';
$pageSection = 'withdrawals';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-money-bill-transfer" style="color:var(--acc);margin-right:8px"></i>Withdrawals</h1>
    <p>Withdraw from your regular, compounding, or rank wallets</p>
  </div>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Wallet summary -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(170px,1fr));margin-bottom:20px">
  <div class="stat-card">
    <div class="label"><i class="fa fa-shield-check"></i> Combined Limit</div>
    <div class="value"><?=money($combinedLimit)?></div>
    <div class="sub">2× principal</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-arrow-down"></i> Total Withdrawn</div>
    <div class="value"><?=money($combinedWithdrawn)?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-check-circle"></i> Can Withdraw</div>
    <div class="value" style="color:var(--green)"><?=money($combinedRemaining)?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-wallet"></i> Wallets Available</div>
    <div class="value"><?=count($walletOptions)?></div>
  </div>
</div>

<!-- Limit progress -->
<?php if($combinedLimit > 0): ?>
<div class="card" style="margin-bottom:20px">
  <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:8px">
    <span style="font-weight:600">Withdrawal Limit Usage</span>
    <span style="color:var(--fg3)"><?=money($combinedWithdrawn)?> / <?=money($combinedLimit)?></span>
  </div>
  <?php $pctUsed = min(100, round($combinedWithdrawn / $combinedLimit * 100)); ?>
  <div style="background:var(--bor);border-radius:8px;height:10px;overflow:hidden">
    <div style="width:<?=$pctUsed?>%;background:<?=$pctUsed>=90?'var(--red)':($pctUsed>=60?'var(--ora)':'var(--acc)')?>;height:10px;border-radius:8px"></div>
  </div>
  <div style="font-size:12px;color:var(--fg3);margin-top:6px"><?=$pctUsed?>% used</div>
</div>
<?php endif;?>

<!-- Withdraw form -->
<?php if($walletOptions && $combinedRemaining > 0 && $user->is_active): ?>
<div class="card" style="margin-bottom:20px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-money-bill-transfer" style="color:var(--acc)"></i> Request Withdrawal</h3>
  <form method="POST">
    <?=px_csrf_field()?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px" class="wd-grid">
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label">Select Wallet *</label>
        <select name="wallet_key" class="form-control" required id="walletSelect" onchange="updateMaxAmount()">
          <option value="">— Choose Wallet —</option>
          <?php foreach($walletOptions as $wo): ?>
          <option value="<?=($wo['account_id']??'').'|'.$wo['wallet_type']?>" data-balance="<?=number_format($wo['balance'],2,'.','')?>">
            <?=e($wo['label'])?> — <?=money($wo['balance'])?>
          </option>
          <?php endforeach;?>
        </select>
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label">Amount ($) * <small id="maxLabel" style="color:var(--fg3)"></small></label>
        <input type="number" name="amount" id="withdrawAmount" step="0.01" min="1" class="form-control" required placeholder="e.g. 100.00">
      </div>
    </div>

    <!-- Payout Destination -->
    <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--bor)">
      <div style="font-size:13px;font-weight:600;margin-bottom:12px"><i class="fa fa-paper-plane" style="color:var(--acc)"></i> Where should we send your funds?</div>
      <div style="display:flex;gap:12px;margin-bottom:14px;flex-wrap:wrap">
        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:14px">
          <input type="radio" name="payout_method" value="bank" onchange="switchPayoutFields('bank')" required> Bank Transfer
        </label>
        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:14px">
          <input type="radio" name="payout_method" value="crypto" onchange="switchPayoutFields('crypto')"> Cryptocurrency
        </label>
        <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-size:14px">
          <input type="radio" name="payout_method" value="ewallet" onchange="switchPayoutFields('ewallet')"> E-Wallet
        </label>
      </div>

      <!-- Bank fields -->
      <div class="wd-payout-fields" id="payout-bank" style="display:none">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px" class="wd-payout-grid">
          <div class="form-group" style="margin:0">
            <label class="form-label">Bank Name *</label>
            <input type="text" name="wd_bank_name" class="form-control" placeholder="e.g. ABC Bank">
          </div>
          <div class="form-group" style="margin:0">
            <label class="form-label">Account Holder Name *</label>
            <input type="text" name="wd_account_name" class="form-control" placeholder="Full name as on account">
          </div>
          <div class="form-group" style="margin:0">
            <label class="form-label">Account Number *</label>
            <input type="text" name="wd_account_number" class="form-control" placeholder="Bank account number">
          </div>
          <div class="form-group" style="margin:0">
            <label class="form-label">IBAN <small style="color:var(--fg3)">(optional)</small></label>
            <input type="text" name="wd_iban" class="form-control" placeholder="International bank account number">
          </div>
          <div class="form-group" style="margin:0;grid-column:1/-1">
            <label class="form-label">SWIFT / BIC <small style="color:var(--fg3)">(optional)</small></label>
            <input type="text" name="wd_swift" class="form-control" placeholder="e.g. ABCDGB2L">
          </div>
        </div>
      </div>

      <!-- Crypto fields -->
      <div class="wd-payout-fields" id="payout-crypto" style="display:none">
        <div style="display:grid;grid-template-columns:1fr 1fr 2fr;gap:12px" class="wd-payout-grid">
          <div class="form-group" style="margin:0">
            <label class="form-label">Currency *</label>
            <input type="text" name="wd_currency" class="form-control" placeholder="e.g. USDT, BTC">
          </div>
          <div class="form-group" style="margin:0">
            <label class="form-label">Network *</label>
            <input type="text" name="wd_network" class="form-control" placeholder="e.g. TRC20, ERC20">
          </div>
          <div class="form-group" style="margin:0">
            <label class="form-label">Wallet Address *</label>
            <input type="text" name="wd_address" class="form-control" placeholder="Your receiving wallet address">
          </div>
          <div class="form-group" style="margin:0;grid-column:1/-1">
            <label class="form-label">Memo / Tag <small style="color:var(--fg3)">(optional)</small></label>
            <input type="text" name="wd_memo" class="form-control" placeholder="Leave blank if not required">
          </div>
        </div>
      </div>

      <!-- E-Wallet fields -->
      <div class="wd-payout-fields" id="payout-ewallet" style="display:none">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px" class="wd-payout-grid">
          <div class="form-group" style="margin:0">
            <label class="form-label">Provider *</label>
            <input type="text" name="wd_ewallet_provider" class="form-control" placeholder="e.g. PayPal, Skrill, Neteller">
          </div>
          <div class="form-group" style="margin:0">
            <label class="form-label">Email / Account ID *</label>
            <input type="email" name="wd_ewallet_email" class="form-control" placeholder="e.g. you@email.com">
          </div>
        </div>
      </div>
    </div>

    <div style="margin-top:16px">
    <button type="submit" class="btn btn-success" onclick="return confirm('Submit withdrawal request?')">
      <i class="fa fa-money-bill-transfer"></i> Request Withdrawal
    </button>
    </div>
  </form>
  <script>
  function updateMaxAmount(){
    var sel=document.getElementById('walletSelect');
    var opt=sel.options[sel.selectedIndex];
    var bal=parseFloat(opt.getAttribute('data-balance')||0);
    var maxWd=Math.min(bal,<?=number_format($combinedRemaining,2,'.','')?>);
    document.getElementById('withdrawAmount').max=maxWd.toFixed(2);
    document.getElementById('maxLabel').textContent='max: $'+maxWd.toFixed(2);
  }
  function switchPayoutFields(type) {
    document.querySelectorAll('.wd-payout-fields').forEach(function(el){ el.style.display='none'; });
    var el = document.getElementById('payout-'+type);
    if (el) el.style.display='';
  }
  </script>
</div>
<?php elseif(!$user->is_active):?>
<div class="alert alert-warning"><i class="fa fa-triangle-exclamation"></i> Account inactive. Withdrawals not available.</div>
<?php elseif($combinedRemaining <= 0):?>
<div class="alert alert-warning"><i class="fa fa-triangle-exclamation"></i> Withdrawal limit reached (<?=money($combinedLimit)?>).</div>
<?php elseif(empty($walletOptions)):?>
<div class="alert alert-info"><i class="fa fa-circle-info"></i> No wallet balance available to withdraw. Earn profits or commissions first.</div>
<?php endif;?>

<!-- History -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Withdrawal History</h3></div>
  <table>
    <thead><tr><th>#</th><th>Wallet</th><th>Amount</th><th>Payout To</th><th>Status</th><th>Requested</th><th>Processed</th></tr></thead>
    <tbody>
    <?php foreach($wds as $w):
      $pd = json_decode($w->payout_details ?? '{}', true) ?: [];
    ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$w->id?></td>
      <td>
        <?php if($w->wallet_type === 'rank'): ?>
          <span class="badge badge-primary">Rank</span>
        <?php elseif($w->wallet_type === 'regular'): ?>
          <span class="badge badge-green">Regular</span>
          <?php if($w->mt5_login):?><br><small style="color:var(--fg3)">MT5 <?=e($w->mt5_login)?></small><?php endif;?>
        <?php elseif($w->wallet_type === 'compounding'): ?>
          <span class="badge badge-info">Compounding</span>
          <?php if($w->mt5_login):?><br><small style="color:var(--fg3)">MT5 <?=e($w->mt5_login)?></small><?php endif;?>
        <?php endif;?>
      </td>
      <td><strong><?=money((float)$w->amount)?></strong></td>
      <td style="font-size:12px">
        <?php if($w->payout_method === 'bank'): ?>
          <span style="color:var(--fg3)">Bank</span><br>
          <?=e($pd['bank_name']??'—')?> · <code style="font-size:11px"><?=e($pd['account_number']??'')?></code>
        <?php elseif($w->payout_method === 'crypto'): ?>
          <span style="color:var(--fg3)"><?=e($pd['currency']??'Crypto')?> <?=e($pd['network']??'')?></span><br>
          <code style="font-size:11px"><?=e(mb_strimwidth($pd['address']??'—',0,20,'…'))?></code>
        <?php elseif($w->payout_method === 'ewallet'): ?>
          <span style="color:var(--fg3)"><?=e($pd['provider']??'E-Wallet')?></span><br>
          <?=e($pd['email']??'—')?>
        <?php else: ?>
          <span style="color:var(--fg3)">—</span>
        <?php endif;?>
      </td>
      <td><?=badge($w->status)?></td>
      <td style="color:var(--fg3)"><?=ago($w->created_at)?></td>
      <td style="color:var(--fg3)"><?=$w->processed_at?ago($w->processed_at):'Pending'?></td>
    </tr>
    <?php endforeach;?>
    <?php if(!$wds):?><tr><td colspan="7" style="text-align:center;color:var(--fg3);padding:24px">No withdrawals yet.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>
<?php if($pages>1):?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor;?>
</div>
<?php endif;?>

<style>@media(max-width:768px){.wd-grid,.wd-payout-grid{grid-template-columns:1fr!important}}</style>
<?php include __DIR__.'/_layout_end.php';?>
