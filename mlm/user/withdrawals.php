<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Withdrawals';
$pageSection = 'withdrawals';

$err = $ok = '';

// Pre-fill for Fixed Deposit principal withdrawal
$fdTxn       = null;
$fdPrefill   = false;
if (!empty($_GET['action']) && $_GET['action'] === 'fd_withdraw' && !empty($_GET['txn'])) {
    $fdTxnId = (int)$_GET['txn'];
    $fdTxn   = mlmRow(
        "SELECT * FROM mlm_transactions WHERE id=? AND user_id=? AND service_type='fixed_deposit' AND status='completed'",
        [$fdTxnId, (int)$user->id]
    );
    if ($fdTxn && $fdTxn->maturity_date && $fdTxn->maturity_date <= date('Y-m-d')) {
        $fdPrefill = true;
    } else {
        $fdTxn = null;
        $err   = 'This fixed deposit is not yet matured or is unavailable.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $err = 'Security check failed.'; }
    else {
        $amount        = (float)($_POST['amount'] ?? 0);
        $type          = $_POST['type'] ?? 'commission';
        $paymentMethod = trim($_POST['payment_method'] ?? '');
        $rawDetails    = trim($_POST['payment_details'] ?? '');
        $details       = $paymentMethod ? $paymentMethod.': '.$rawDetails : $rawDetails;
        $mt5AcctId = (int)($_POST['mt5_account_id'] ?? 0);
        $fdTxnIdP  = (int)($_POST['fd_txn_id'] ?? 0);

        if ($amount <= 0) {
            $err = 'Invalid amount.';
        } elseif ($type === 'commission') {
            if ($amount > (float)$user->wallet_balance)
                $err = 'Insufficient balance. Available: '.money((float)$user->wallet_balance);
        } elseif ($type === 'mt5_profit') {
          $err = 'Direct MT5 profit withdrawals are not allowed. Please withdraw from your CT Profit Wallet.';
        } elseif ($type === 'ct_profit') {
          if ($amount > (float)$user->withdrawal_wallet) {
            $err = 'Insufficient CT wallet balance. Available: '.money((float)$user->withdrawal_wallet);
          } else {
            if (!$mt5AcctId) {
              $err = 'Select a copy trading MT5 account for 2x cap verification.';
            } else {
              $ctAcct = mlmRow(
                "SELECT * FROM mlm_mt5_accounts
                 WHERE id=? AND user_id=? AND status='active'
                   AND service_type='copy_trading' AND master_id IS NOT NULL",
                [$mt5AcctId, (int)$user->id]
              );
              if (!$ctAcct) {
                $err = 'Selected MT5 account is not eligible for CT profit withdrawals.';
              } else {
                $info = MT5SyncService::getWithdrawalInfo((int)$ctAcct->id);
                $capRemaining = max(0, (float)($info['max_allowed'] ?? 0) - (float)($info['already_withdrawn'] ?? 0));
                if ($amount > $capRemaining) {
                  $err = 'Exceeds 2x cap remaining for this account: '.money($capRemaining);
                }
              }
            }
          }
        } elseif ($type === 'fixed_deposit') {
            if (!$fdTxnIdP) { $err = 'Invalid fixed deposit reference.'; }
            else {
                $fdCheck = mlmRow(
                    "SELECT * FROM mlm_transactions WHERE id=? AND user_id=? AND service_type='fixed_deposit' AND status='completed'",
                    [$fdTxnIdP, (int)$user->id]
                );
                if (!$fdCheck)
                    $err = 'Fixed deposit not found or already withdrawn.';
                elseif (!$fdCheck->maturity_date || $fdCheck->maturity_date > date('Y-m-d'))
                    $err = 'This fixed deposit has not matured yet. Maturity: '.date('d M Y', strtotime($fdCheck->maturity_date ?? 'now'));
                elseif (abs($amount - (float)$fdCheck->amount) > 0.01)
                    $err = 'Amount must equal the original principal: '.money((float)$fdCheck->amount).'.';
            }
        }

        if (!$err) {
            if ($type === 'fixed_deposit') {
                // Mark the transaction as matured to prevent duplicate requests
                mlmAffect(
                    "UPDATE mlm_transactions SET status='matured' WHERE id=? AND user_id=?",
                    [$fdTxnIdP, (int)$user->id]
                );
                mlmExec(
                    "INSERT INTO mlm_withdrawals (user_id, amount, type, status, payment_details) VALUES (?,?,'fixed_deposit','pending',?)",
                    [(int)$user->id, $amount, $details]
                );
                $ok = 'Principal withdrawal of '.money($amount).' submitted. Admin will process it shortly.';
                $fdPrefill = false; $fdTxn = null;
            } else {
                mlmExec(
                    "INSERT INTO mlm_withdrawals (user_id, amount, type, mt5_account_id, status, payment_details) VALUES (?,?,?,?,'pending',?)",
                    [(int)$user->id, $amount, $type, $mt5AcctId ?: null, $details]
                );
                if ($type === 'commission') {
                    mlmAffect("UPDATE mlm_users SET wallet_balance=wallet_balance-? WHERE id=?", [$amount, (int)$user->id]);
                } elseif ($type === 'ct_profit') {
                    mlmAffect("UPDATE mlm_users SET withdrawal_wallet=withdrawal_wallet-? WHERE id=?", [$amount, (int)$user->id]);
                }
                $ok = 'Withdrawal request of '.money($amount).' submitted. Admin will process it shortly.';
            }
        }
    }
}

// Pre-fill commission withdrawal from dashboard button
$commPrefill = !$fdPrefill && isset($_GET['type']) && $_GET['type'] === 'commission';

$history  = mlmRows("SELECT * FROM mlm_withdrawals WHERE user_id=? ORDER BY created_at DESC LIMIT 20", [(int)$user->id]);
$mt5Accts = mlmRows("SELECT * FROM mlm_mt5_accounts WHERE user_id=? AND status='active'", [(int)$user->id]);
$ctEligibleCount = 0;
foreach ($mt5Accts as $a) {
  $isCtEligible = (($a->service_type ?? 'copy_trading') === 'copy_trading') && !empty($a->master_id);
  if ($isCtEligible) $ctEligibleCount++;
}

// Matured FDs available for withdrawal (status=completed AND maturity_date <= today)
$maturedFDs = mlmRows(
    "SELECT * FROM mlm_transactions WHERE user_id=? AND service_type='fixed_deposit'
      AND status='completed' AND maturity_date IS NOT NULL AND maturity_date <= CURDATE()
     ORDER BY maturity_date DESC",
    [(int)$user->id]
);

include __DIR__.'/_layout.php';
?>
<div class="page-header"><div><h1>Withdrawals</h1><p>Request a withdrawal of your earnings or matured fixed deposits</p></div></div>

<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>

<!-- Balance Summary -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr));margin-bottom:24px">
  <div class="stat-card accent">
    <div class="label">Commission Balance</div>
    <div class="value"><?=money((float)$user->wallet_balance)?></div>
    <div class="sub">Commission earnings</div>
  </div>
  <?php if((float)$user->withdrawal_wallet > 0): ?>
  <div class="stat-card" style="border-color:rgba(245,158,11,.3);background:rgba(245,158,11,.05)">
    <div class="label">Level Income Wallet</div>
    <div class="value" style="color:var(--ora)"><?=money((float)$user->withdrawal_wallet)?></div>
    <div class="sub">Level income &amp; CT profits</div>
  </div>
  <?php endif; ?>
  <?php if($mt5Accts): ?>
  <?php foreach($mt5Accts as $mt5): $wInfo = MT5SyncService::getWithdrawalInfo((int)$mt5->id);
    $isRF = ($mt5->service_type??'copy_trading')==='robofund';
    $mtDep = (float)($wInfo['mt5_total_deposits'] ?? $mt5->initial_deposit);
    $mtWd  = (float)($wInfo['mt5_total_withdrawals'] ?? $mt5->total_withdrawn);
  ?>
  <div class="stat-card <?=$isRF?'':'green'?>" style="<?=$isRF?'border-color:rgba(244,63,94,.3);background:rgba(244,63,94,.05)':''?>">
    <div class="label"><?=$isRF?'RoboTrade':'MT5'?> #<?=(int)$mt5->mt5_login?></div>
    <div class="value" style="<?=$isRF?'color:#f43f5e':''?>"><?=money($wInfo['available']??0)?></div>
    <div class="sub">
      Dep: <?=money($mtDep)?> · Wd: <?=money($mtWd)?>
      <?php if(!$isRF):?> · Cap: <?=money($wInfo['max_allowed']??0)?><?php else:?> · No cap<?php endif;?>
    </div>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>
  <?php if($maturedFDs): ?>
  <div class="stat-card" style="border-color:#10b981;background:rgba(16,185,129,.06)">
    <div class="label">FD Matured</div>
    <div class="value"><?=count($maturedFDs)?></div>
    <div class="sub">Ready to withdraw</div>
  </div>
  <?php endif; ?>
</div>

<!-- Matured Fixed Deposits Alert -->
<?php if($maturedFDs): ?>
<div class="card" style="margin-bottom:24px;border-color:rgba(16,185,129,.3);background:rgba(16,185,129,.05)">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px">
    <i class="fa fa-circle-check" style="color:var(--green);font-size:18px"></i>
    <h3 style="font-size:15px;font-weight:600;color:var(--green)">Fixed Deposits Ready for Withdrawal</h3>
  </div>
  <?php foreach($maturedFDs as $fd): ?>
  <div style="display:flex;align-items:center;gap:14px;padding:12px;background:rgba(255,255,255,.04);border-radius:10px;margin-bottom:8px;flex-wrap:wrap">
    <div style="flex:1;min-width:160px">
      <div style="font-weight:600"><?=(int)$fd->period_months?>-Month Fixed Deposit</div>
      <div style="font-size:12px;color:var(--fg2)">Matured: <?=date('d M Y', strtotime($fd->maturity_date))?> &nbsp;·&nbsp; ROI: <?=number_format((float)$fd->roi_pct,0)?>%</div>
    </div>
    <div style="font-size:18px;font-weight:700;color:var(--green)"><?=money((float)$fd->amount)?></div>
    <a href="withdrawals.php?action=fd_withdraw&txn=<?=(int)$fd->id?>" class="btn btn-sm" style="background:var(--green);color:#fff">
      <i class="fa fa-upload"></i> Withdraw Principal
    </a>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Commission Withdrawal Quick Form -->
<?php if($commPrefill): ?>
<div class="card" style="max-width:520px;margin-bottom:24px;border-color:rgba(108,92,231,.35);background:rgba(108,92,231,.04)">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
    <i class="fa fa-wallet" style="color:var(--acc);font-size:18px"></i>
    <div>
      <h3 style="font-size:15px;font-weight:600">Withdraw Commission Income</h3>
      <p style="font-size:12px;color:var(--fg2);margin-top:2px">From your commission balance (direct · level · booster · matching · FD referral · cashback)</p>
    </div>
  </div>
  <div style="display:flex;align-items:center;justify-content:space-between;padding:12px 16px;background:rgba(108,92,231,.1);border-radius:10px;margin-bottom:16px">
    <span style="font-size:13px;color:var(--fg2)">Available Commission Balance</span>
    <span style="font-size:20px;font-weight:700;color:var(--acc)"><?=money((float)$user->wallet_balance)?></span>
  </div>
  <?php if((float)$user->wallet_balance <= 0): ?>
  <div class="alert alert-danger" style="margin-bottom:0">No commission balance available to withdraw.</div>
  <?php else: ?>
  <form method="POST">
    <?=csrf_field()?>
    <input type="hidden" name="type" value="commission">
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Amount</label>
      <input type="number" name="amount" class="form-control" min="1" step="0.01"
             max="<?=number_format((float)$user->wallet_balance,2,'.','')?>"
             placeholder="Max: <?=money((float)$user->wallet_balance)?>" required>
    </div>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Payment Method</label>
      <select name="payment_method" class="form-control" required>
        <option value="">— Select Method —</option>
        <option value="Bank Transfer">Bank Transfer</option>
        <option value="USDT (TRC20)">USDT (TRC20)</option>
        <option value="USDT (ERC20)">USDT (ERC20)</option>
        <option value="Bitcoin (BTC)">Bitcoin (BTC)</option>
        <option value="Other">Other</option>
      </select>
    </div>
    <div style="margin-bottom:16px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Account / Wallet Address</label>
      <textarea name="payment_details" class="form-control" rows="3" required placeholder="Bank: account number, IFSC, holder name&#10;Crypto: your wallet address"></textarea>
    </div>
    <div style="display:flex;gap:10px">
      <a href="withdrawals.php" class="btn btn-sm" style="flex:1;justify-content:center;background:rgba(255,255,255,.06);color:var(--fg)">Cancel</a>
      <button type="submit" class="btn btn-primary" style="flex:2;justify-content:center"><i class="fa fa-upload"></i> Submit Withdrawal</button>
    </div>
  </form>
  <?php endif;?>
</div>

<?php elseif($fdPrefill && $fdTxn): ?>
<!-- Fixed Deposit Principal Withdrawal Form -->
<div class="card" style="max-width:520px;margin-bottom:24px;border-color:rgba(16,185,129,.3)">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
    <i class="fa fa-piggy-bank" style="color:var(--green);font-size:18px"></i>
    <h3 style="font-size:15px;font-weight:600">Withdraw Fixed Deposit Principal</h3>
  </div>
  <div style="padding:12px;background:rgba(255,255,255,.04);border-radius:8px;margin-bottom:16px;font-size:13px">
    <div style="display:flex;justify-content:space-between;margin-bottom:6px">
      <span style="color:var(--fg2)">Period</span>
      <span style="font-weight:600"><?=(int)$fdTxn->period_months?> Months</span>
    </div>
    <div style="display:flex;justify-content:space-between;margin-bottom:6px">
      <span style="color:var(--fg2)">Invested On</span>
      <span><?=date('d M Y', strtotime($fdTxn->created_at))?></span>
    </div>
    <div style="display:flex;justify-content:space-between;margin-bottom:6px">
      <span style="color:var(--fg2)">Matured On</span>
      <span style="color:var(--green);font-weight:600"><?=date('d M Y', strtotime($fdTxn->maturity_date))?></span>
    </div>
    <div style="display:flex;justify-content:space-between">
      <span style="color:var(--fg2)">Principal to Withdraw</span>
      <span style="font-size:18px;font-weight:700;color:var(--green)"><?=money((float)$fdTxn->amount)?></span>
    </div>
  </div>
  <form method="POST">
    <?=csrf_field()?>
    <input type="hidden" name="type" value="fixed_deposit">
    <input type="hidden" name="fd_txn_id" value="<?=(int)$fdTxn->id?>">
    <input type="hidden" name="amount" value="<?=number_format((float)$fdTxn->amount, 2, '.', '')?>">
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Amount</label>
      <div class="form-control" style="background:rgba(255,255,255,.04);color:var(--green);font-weight:700;font-size:16px"><?=money((float)$fdTxn->amount)?></div>
    </div>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Payment Method</label>
      <select name="payment_method" class="form-control" required>
        <option value="">— Select Method —</option>
        <option value="Bank Transfer">Bank Transfer</option>
        <option value="USDT (TRC20)">USDT (TRC20)</option>
        <option value="USDT (ERC20)">USDT (ERC20)</option>
        <option value="Bitcoin (BTC)">Bitcoin (BTC)</option>
        <option value="Other">Other</option>
      </select>
    </div>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Account / Wallet Address</label>
      <textarea name="payment_details" class="form-control" rows="3" required placeholder="Bank: account number, IFSC, holder name&#10;Crypto: your wallet address"></textarea>
    </div>
    <div style="display:flex;gap:10px">
      <a href="withdrawals.php" class="btn btn-sm" style="flex:1;justify-content:center;background:rgba(255,255,255,.06);color:var(--fg)">Cancel</a>
      <button type="submit" class="btn btn-primary" style="flex:2;justify-content:center"><i class="fa fa-upload"></i> Submit Withdrawal</button>
    </div>
  </form>
</div>

<?php elseif (!$commPrefill): ?>
<!-- Standard Withdrawal Form -->
<div class="card" style="max-width:480px;margin-bottom:24px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">New Withdrawal Request</h3>
  <form method="POST">
    <?=csrf_field()?>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Withdrawal Type</label>
      <select name="type" class="form-control" id="wtype" onchange="toggleType(this.value)">
        <option value="commission" <?=(!$commPrefill && isset($_GET['type']) && $_GET['type']==='commission')?'selected':''?>>Commission Balance (<?=money((float)$user->wallet_balance)?>)</option>
        <?php if((float)$user->withdrawal_wallet > 0 && $ctEligibleCount > 0): ?><option value="ct_profit">CT Profit Wallet (<?=money((float)$user->withdrawal_wallet)?>)</option><?php endif; ?>
      </select>
    </div>
    <?php if($mt5Accts): ?>
    <div style="margin-bottom:14px;display:none" id="mt5_select_wrap">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">MT5 Account</label>
      <select name="mt5_account_id" class="form-control" id="mt5_account_select">
        <?php foreach($mt5Accts as $a): $wi=MT5SyncService::getWithdrawalInfo((int)$a->id);
          $isRF = ($a->service_type??'copy_trading')==='robofund';
          $isCtEligible = !$isRF && !empty($a->master_id);
          $aDep = (float)($wi['mt5_total_deposits'] ?? $a->initial_deposit); ?>
        <option value="<?=(int)$a->id?>" data-ct-eligible="<?=$isCtEligible?1:0?>"><?=$isRF?'[RoboTrade] ':''?>Login #<?=(int)$a->mt5_login?> — Dep: <?=money($aDep)?> · Available: <?=money($wi['available']??0)?><?=$isRF?' (no cap)':' / Cap: '.money($wi['max_allowed']??0)?></option>
        <?php endforeach; ?>
      </select>
      <div id="ct_cap_help" style="margin-top:6px;font-size:11px;color:var(--fg3);display:none">
        CT Profit withdrawals require a Copy Trading account under a master (2x cap applies).
      </div>
    </div>
    <?php endif; ?>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Amount</label>
      <input type="number" name="amount" class="form-control" min="1" step="0.01" required>
    </div>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Payment Method</label>
      <select name="payment_method" class="form-control" required>
        <option value="">— Select Method —</option>
        <option value="Bank Transfer">Bank Transfer</option>
        <option value="USDT (TRC20)">USDT (TRC20)</option>
        <option value="USDT (ERC20)">USDT (ERC20)</option>
        <option value="Bitcoin (BTC)">Bitcoin (BTC)</option>
        <option value="Other">Other</option>
      </select>
    </div>
    <div style="margin-bottom:14px">
      <label style="font-size:13px;color:var(--fg2);margin-bottom:6px;display:block">Account / Wallet Address</label>
      <textarea name="payment_details" class="form-control" rows="3" required placeholder="Bank: account number, IFSC, holder name&#10;Crypto: your wallet address"></textarea>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center"><i class="fa fa-upload"></i> Submit Request</button>
  </form>
</div>
<?php endif; ?>

<!-- Withdrawal History -->
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3>Withdrawal History</h3>
    <a href="my_investments.php" class="btn btn-sm" style="background:rgba(255,255,255,.06);color:var(--fg)"><i class="fa fa-coins"></i> View Investments</a>
  </div>
  <table>
    <thead><tr><th>Amount</th><th>Type</th><th>Status</th><th>Date</th><th>Processed</th></tr></thead>
    <tbody>
    <?php foreach($history as $w): ?>
    <tr>
      <td style="font-weight:600"><?=money((float)$w->amount)?></td>
      <td>
        <?php if($w->type === 'fixed_deposit'): ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(16,185,129,.15);color:#10b981">FD Principal</span>
        <?php elseif($w->type === 'ct_profit'): ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(245,158,11,.15);color:#f59e0b">CT Profit</span>
        <?php elseif($w->type === 'robofund_profit'): ?>
          <span style="padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(244,63,94,.15);color:#f43f5e">RoboTrade</span>
        <?php else: ?><?=badge($w->type)?><?php endif; ?>
      </td>
      <td><?=badge($w->status)?></td>
      <td style="color:var(--fg2)"><?=date('d M Y',strtotime($w->created_at))?></td>
      <td style="color:var(--fg2)"><?=$w->processed_at?date('d M Y',strtotime($w->processed_at)):'—'?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$history): ?>
    <tr><td colspan="5" style="text-align:center;padding:24px;color:var(--fg2)">No withdrawals yet.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<script>
function toggleType(v) {
  var wrap = document.getElementById('mt5_select_wrap');
  var sel = document.getElementById('mt5_account_select');
  var help = document.getElementById('ct_cap_help');
  if (wrap) wrap.style.display = (v === 'ct_profit') ? 'block' : 'none';
  if (help) help.style.display = v === 'ct_profit' ? 'block' : 'none';

  if (!sel) return;
  var selectedEligible = true;
  for (var i = 0; i < sel.options.length; i++) {
    var opt = sel.options[i];
    var eligible = opt.getAttribute('data-ct-eligible') === '1';
    if (v === 'ct_profit') {
      opt.disabled = !eligible;
      if (opt.selected) selectedEligible = eligible;
    } else {
      opt.disabled = false;
    }
  }
  if (v === 'ct_profit' && !selectedEligible) {
    for (var j = 0; j < sel.options.length; j++) {
      if (sel.options[j].getAttribute('data-ct-eligible') === '1') {
        sel.selectedIndex = j;
        break;
      }
    }
  }
}
toggleType(document.getElementById('wtype') ? document.getElementById('wtype').value : 'commission');
</script>
<?php include __DIR__.'/_layout_end.php'; ?>
