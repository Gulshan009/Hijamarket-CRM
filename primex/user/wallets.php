<?php
/**
 * PrimeX — Wallets Overview
 * Shows per-account wallets: regular_wallet, compounding_wallet, company_profit_wallet.
 * Compounding wallets are locked until principal doubles.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

// Optionally filter to a single account
$filterAcct = (int)($_GET['account_id'] ?? 0);

$wallets = pxUserWalletSummary($user->id);
if ($filterAcct) {
    $wallets = array_filter($wallets, fn($w) => (int)$w->account_id === $filterAcct);
    $wallets = array_values($wallets);
}

$limits = pxTotalWithdrawalLimit($user->id);

$pageTitle   = 'My Wallets';
$pageSection = 'wallets';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-wallet" style="color:var(--acc);margin-right:8px"></i>My Wallets</h1>
    <p>Track your profit wallets and withdrawal limits</p>
  </div>
  <a href="<?=PX_USER_URL?>/withdrawals.php" class="btn btn-success btn-sm">
    <i class="fa fa-money-bill-transfer"></i> Withdraw Funds
  </a>
</div>

<!-- Aggregate stats -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(170px,1fr));margin-bottom:24px">
  <div class="stat-card">
    <div class="label"><i class="fa fa-coins"></i> Total Principal</div>
    <div class="value"><?=money($limits['total_principal'])?></div>
    <div class="sub">Across all accounts</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-shield-check"></i> Withdrawal Limit</div>
    <div class="value"><?=money($limits['total_limit'])?></div>
    <div class="sub">2× total principal</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-arrow-down"></i> Total Withdrawn</div>
    <div class="value"><?=money($limits['total_withdrawn'])?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-check-circle"></i> Remaining Limit</div>
    <div class="value" style="color:var(--green)"><?=money($limits['remaining'])?></div>
    <div class="sub">Available to withdraw</div>
  </div>
</div>

<!-- Withdrawal limit progress -->
<?php if($limits['total_limit'] > 0): ?>
<div class="card" style="margin-bottom:24px">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;font-size:13px">
    <span style="font-weight:600"><i class="fa fa-chart-pie" style="color:var(--acc)"></i> Withdrawal Limit Usage</span>
    <span style="color:var(--fg3)"><?=money($limits['total_withdrawn'])?> / <?=money($limits['total_limit'])?></span>
  </div>
  <?php $pctUsed = min(100, round($limits['total_withdrawn'] / $limits['total_limit'] * 100)); ?>
  <div style="background:var(--bor);border-radius:8px;height:10px;overflow:hidden">
    <div style="width:<?=$pctUsed?>%;background:<?=$pctUsed>=90?'var(--red)':($pctUsed>=60?'var(--ora)':'var(--acc)')?>;height:10px;border-radius:8px;transition:.5s"></div>
  </div>
  <div style="font-size:12px;color:var(--fg3);margin-top:6px">
    <?=$pctUsed?>% used
    <?php if($pctUsed >= 90):?><span style="color:var(--red)"> — approaching limit!</span><?php endif;?>
  </div>
</div>
<?php endif; ?>

<!-- Per-account wallet cards -->
<?php if(empty($wallets)): ?>
<div class="card" style="text-align:center;padding:40px">
  <div style="font-size:40px;margin-bottom:12px;opacity:.5"><i class="fa fa-wallet"></i></div>
  <h3 style="font-size:16px;font-weight:700;margin-bottom:6px">No Wallets Yet</h3>
  <p style="color:var(--fg2);font-size:13px">Open an MT5 account and start trading to generate profit wallets.</p>
  <a href="<?=PX_USER_URL?>/accounts.php" class="btn btn-primary btn-sm" style="margin-top:12px">
    <i class="fa fa-chart-line"></i> My Accounts
  </a>
</div>
<?php endif; ?>

<?php foreach($wallets as $w):
  $multiplier = (float)pxSetting('compounding_unlock_multiplier', '2');
  $compUnlockTarget = (float)$w->principal * $multiplier;
?>
<div class="card" style="margin-bottom:16px;border-left:3px solid <?=$w->mode==='compounding'?'#818cf8':'#34d399'?>">
  <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap">
    <div style="width:40px;height:40px;background:<?=$w->mode==='compounding'?'rgba(129,140,248,.12)':'rgba(52,211,153,.12)'?>;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;color:<?=$w->mode==='compounding'?'#818cf8':'#34d399'?>">
      <i class="fa fa-<?=$w->mode==='compounding'?'chart-bar':'money-bill-wave'?>"></i>
    </div>
    <div style="flex:1;min-width:100px">
      <div style="font-size:15px;font-weight:700">MT5 <?=e($w->mt5_login)?></div>
      <div style="font-size:12px;color:var(--fg3)">
        <?=e($w->master_name ?? 'No master')?> &bull; 
        <span class="badge <?=$w->mode==='compounding'?'badge-info':'badge-primary'?>" style="font-size:10px"><?=ucfirst($w->mode)?></span>
      </div>
    </div>
    <div style="text-align:right">
      <div style="font-size:11px;color:var(--fg3)">Principal</div>
      <div style="font-size:16px;font-weight:700"><?=money((float)$w->principal)?></div>
    </div>
  </div>

  <?php if($w->mode === 'regular'): ?>
  <div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;margin-bottom:0">
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-wallet"></i> Regular Wallet</div>
      <div class="value" style="font-size:20px;color:var(--green)"><?=money((float)$w->regular_wallet)?></div>
      <div class="sub">Your 50% share</div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-building"></i> Company Profit</div>
      <div class="value" style="font-size:20px;color:var(--fg2)"><?=money((float)$w->company_profit_wallet)?></div>
      <div class="sub">Company 50% share</div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-arrow-trend-up"></i> Total Profit</div>
      <div class="value" style="font-size:20px"><?=money((float)$w->total_profit_credited)?></div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-arrow-down"></i> Total Withdrawn</div>
      <div class="value" style="font-size:20px"><?=money((float)$w->total_withdrawn)?></div>
    </div>
  </div>

  <?php elseif($w->mode === 'compounding'): ?>
  <div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;margin-bottom:12px">
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-chart-bar"></i> Compounding Wallet</div>
      <div class="value" style="font-size:20px;color:<?=$w->compounding_unlocked?'var(--green)':'var(--fg3)'?>"><?=money((float)$w->compounding_wallet)?></div>
      <div class="sub"><?=$w->compounding_unlocked ? '✅ Unlocked — withdrawal available' : '🔒 Locked'?></div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-arrow-trend-up"></i> Total Profit</div>
      <div class="value" style="font-size:20px"><?=money((float)$w->total_profit_credited)?></div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-arrow-down"></i> Total Withdrawn</div>
      <div class="value" style="font-size:20px"><?=money((float)$w->total_withdrawn)?></div>
    </div>
  </div>

  <?php if(!$w->compounding_unlocked): ?>
  <!-- Compounding unlock progress -->
  <div style="padding:12px 14px;background:rgba(129,140,248,.06);border:1px solid rgba(129,140,248,.15);border-radius:8px">
    <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:6px">
      <span style="font-weight:600;color:var(--fg2)"><i class="fa fa-lock"></i> Unlock Progress</span>
      <span style="color:var(--fg3)"><?=money((float)$w->total_profit_credited)?> / <?=money($compUnlockTarget)?></span>
    </div>
    <?php $unlockPct = $compUnlockTarget > 0 ? min(100, round((float)$w->total_profit_credited / $compUnlockTarget * 100)) : 0; ?>
    <div style="background:var(--bor);border-radius:6px;height:8px;overflow:hidden">
      <div style="width:<?=$unlockPct?>%;background:linear-gradient(90deg,#818cf8,#a78bfa);height:8px;border-radius:6px;transition:.5s"></div>
    </div>
    <div style="font-size:11px;color:var(--fg3);margin-top:5px">
      <?=$unlockPct?>% — Wallet unlocks when total profit reaches <?=money($compUnlockTarget)?> (<?=(int)$multiplier?>× principal)
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
<?php endforeach; ?>

<!-- Also show rank wallet -->
<?php $rankWallet = (float)($user->withdrawal_wallet ?? 0); ?>
<?php if($rankWallet > 0 || (float)$user->total_profit_earned > 0): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid var(--acc)">
  <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px">
    <div style="width:40px;height:40px;background:var(--acc-g);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:18px;color:var(--acc)">
      <i class="fa fa-crown"></i>
    </div>
    <div>
      <div style="font-size:15px;font-weight:700">Rank Commission Wallet</div>
      <div style="font-size:12px;color:var(--fg3)">Earnings from rank commission system</div>
    </div>
  </div>
  <div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;margin-bottom:0">
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-crown"></i> Rank Wallet</div>
      <div class="value" style="font-size:20px;color:var(--green)"><?=money($rankWallet)?></div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px"><i class="fa fa-arrow-trend-up"></i> Total Earned</div>
      <div class="value" style="font-size:20px"><?=money((float)($user->total_profit_earned ?? 0))?></div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
