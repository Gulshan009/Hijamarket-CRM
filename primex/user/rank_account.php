<?php
/**
 * PrimeX — My Trading Accounts
 * Fixed: was referencing non-existent `rank_mt5_accounts` — now uses `px_mt5_accounts`.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$msg = $err = '';

// ── All user MT5 accounts with wallet balances ────────────────────────────────
$accounts = pxRows(
    "SELECT a.*,
            w.regular_wallet, w.compounding_wallet, w.compounding_unlocked,
            w.company_profit_wallet, w.total_profit_credited, w.total_withdrawn,
            m.display_name AS master_name
     FROM px_mt5_accounts a
     LEFT JOIN px_wallets  w ON w.account_id = a.id
     LEFT JOIN px_masters  m ON m.id = a.master_id
     WHERE a.user_id = ?
     ORDER BY a.created_at ASC",
    [$user->id]
);

// ── Recent profit deductions ──────────────────────────────────────────────────
$recentDeductions = pxRows(
    "SELECT d.*, a.label AS acct_label
     FROM px_profit_deductions d
     JOIN px_mt5_accounts a ON a.id = d.account_id
     WHERE d.user_id = ?
       AND d.status = 'applied'
     ORDER BY d.created_at DESC
     LIMIT 10",
    [$user->id]
);

// ── Totals ────────────────────────────────────────────────────────────────────
$totalProfitCredited = (float)pxVal(
    "SELECT COALESCE(SUM(w.total_profit_credited),0)
     FROM px_wallets w
     JOIN px_mt5_accounts a ON a.id = w.account_id
     WHERE a.user_id = ?",
    [$user->id]
);
$totalDeductionCount = (int)pxVal(
    "SELECT COUNT(*) FROM px_profit_deductions WHERE user_id=? AND status='applied'",
    [$user->id]
);

// ── Settings for display ──────────────────────────────────────────────────────
$companySharePct       = (float)pxSetting('company_share_pct', 30);
$regularSharePct       = 100 - $companySharePct;
$compoundingSplit      = (float)pxSetting('compounding_user_split_pct', 50);
$compoundingMultiplier = (float)pxSetting('compounding_unlock_multiplier', 2);

$pageTitle   = 'My Accounts';
$pageSection = 'account';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-chart-line" style="color:var(--acc);margin-right:8px"></i>My Trading Accounts</h1>
    <p>Your MT5 accounts for copy trading — profits are periodically fetched and distributed by admin</p>
  </div>
  <a href="<?=PX_USER_URL?>/accounts.php" class="btn btn-primary">
    <i class="fa fa-plus"></i> Manage Accounts
  </a>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Summary stats -->
<div class="stat-grid" style="margin-bottom:20px">
  <div class="stat-card">
    <div class="label"><i class="fa fa-layer-group"></i> Total Accounts</div>
    <div class="value"><?=count($accounts)?></div>
    <div class="sub">MT5 accounts</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-circle-arrow-down"></i> Profit Deductions</div>
    <div class="value"><?=$totalDeductionCount?></div>
    <div class="sub">Completed cycles</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-wallet"></i> Total Credited to Wallets</div>
    <div class="value" style="color:var(--green)"><?=money($totalProfitCredited)?></div>
    <div class="sub">Your share of profits</div>
  </div>
</div>

<!-- How "Fetch Profits from MT5" Works -->
<div class="card" style="margin-bottom:20px;border-left:3px solid var(--acc)">
  <h3 style="font-size:14px;font-weight:700;margin-bottom:12px;display:flex;align-items:center;gap:8px">
    <i class="fa fa-down-to-bracket" style="color:var(--acc)"></i> How "Fetch Profits from MT5" Works
  </h3>
  <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:14px">
    <div style="background:var(--bg);border-radius:8px;padding:14px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:6px"><i class="fa fa-magnifying-glass-chart"></i> Step 1 — Admin Fetches</div>
      <p style="font-size:13px;color:var(--fg2);line-height:1.6;margin:0">Admin checks your MT5 balance. The gross profit since the last deduction is calculated.</p>
    </div>
    <div style="background:var(--bg);border-radius:8px;padding:14px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:6px"><i class="fa fa-scissors"></i> Step 2 — Split</div>
      <p style="font-size:13px;color:var(--fg2);line-height:1.6;margin:0">
        Your share: <strong><?=number_format($regularSharePct,0)?>%</strong> &nbsp;·&nbsp; Company fee: <?=number_format($companySharePct,0)?>%.<br>
        Compounding: of your share, <?=number_format($compoundingSplit,0)?>% goes to your compounding wallet and <?=number_format(100-$compoundingSplit,0)?>% stays to reinvest.
      </p>
    </div>
    <div style="background:var(--bg);border-radius:8px;padding:14px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:6px"><i class="fa fa-wallet"></i> Step 3 — Credited to Your Wallet</div>
      <p style="font-size:13px;color:var(--fg2);line-height:1.6;margin:0">
        <strong>Regular:</strong> credited to your Regular Wallet — withdraw any time.<br>
        <strong>Compounding:</strong> credited to your Compounding Wallet — unlocks when you reach <?=number_format($compoundingMultiplier,0)?>× your principal.
      </p>
    </div>
    <div style="background:var(--bg);border-radius:8px;padding:14px">
      <div style="font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);margin-bottom:6px"><i class="fa fa-sitemap"></i> Step 4 — Upline Commissions</div>
      <p style="font-size:13px;color:var(--fg2);line-height:1.6;margin:0">The company's fee automatically triggers rank commissions paid to your upline sponsors based on their rank level percentage.</p>
    </div>
  </div>
</div>

<!-- Account cards -->
<?php if($accounts): ?>
<?php foreach($accounts as $a):
  $regularBal      = (float)($a->regular_wallet ?? 0);
  $compoundingBal  = (float)($a->compounding_wallet ?? 0);
  $walletBal       = $a->mode === 'compounding' ? $compoundingBal : $regularBal;
  $walletLabel     = $a->mode === 'compounding' ? 'Compounding Wallet' : 'Regular Wallet';
  $isCompounding   = $a->mode === 'compounding';
  $isUnlocked      = (bool)($a->compounding_unlocked ?? false);
?>
<div class="card" style="margin-bottom:16px">
  <div style="display:flex;align-items:flex-start;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:10px">
    <div style="display:flex;align-items:center;gap:12px">
      <div style="width:42px;height:42px;background:rgba(108,140,255,.1);border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:18px;color:var(--acc)">
        <i class="fa fa-<?=$isCompounding?'rotate':'money-bill-trend-up'?>"></i>
      </div>
      <div>
        <div style="font-size:15px;font-weight:700">MT5 <?=e($a->mt5_login)?></div>
        <div style="font-size:12px;color:var(--fg3)">
          <?=e($a->label)?>
          <?php if($a->master_name):?> &nbsp;·&nbsp; Copying <strong><?=e($a->master_name)?></strong><?php endif;?>
        </div>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <span class="badge <?=$isCompounding?'badge-info':'badge-primary'?>"><?=ucfirst($a->mode ?? 'regular')?> Mode</span>
      <span class="badge <?=$a->status==='active'?'badge-green':($a->status==='pending_master'?'badge-warning':'')?>">
        <?=ucfirst(str_replace('_',' ',$a->status))?>
      </span>
      <?php if($isCompounding): ?>
        <span class="badge <?=$isUnlocked?'badge-green':'badge-warning'?>"><?=$isUnlocked?'Unlocked':'Compounding Locked'?></span>
      <?php endif;?>
    </div>
  </div>

  <div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(140px,1fr));margin-bottom:0">
    <div class="stat-card" style="padding:14px 16px">
      <div class="label">Principal</div>
      <div class="value" style="font-size:18px"><?=money((float)$a->principal)?></div>
    </div>
    <div class="stat-card" style="padding:14px 16px">
      <div class="label"><?=$walletLabel?></div>
      <div class="value" style="font-size:18px;color:var(--green)"><?=money($walletBal)?></div>
    </div>
    <div class="stat-card" style="padding:14px 16px">
      <div class="label">Total Profit Credited</div>
      <div class="value" style="font-size:18px"><?=money((float)($a->total_profit_credited??0))?></div>
    </div>
    <div class="stat-card" style="padding:14px 16px">
      <div class="label">Total Withdrawn</div>
      <div class="value" style="font-size:18px;color:var(--fg2)"><?=money((float)($a->total_withdrawn??0))?></div>
    </div>
    <?php if($isCompounding && (float)$a->principal > 0): ?>
    <?php
      $unlockTarget = (float)$a->principal * $compoundingMultiplier;
      $pct = min(100, $unlockTarget > 0 ? round($compoundingBal / $unlockTarget * 100) : 0);
    ?>
    <div class="stat-card" style="padding:14px 16px;grid-column:1/-1">
      <div class="label">Compounding Progress to Unlock (<?=number_format($compoundingMultiplier,0)?>× principal = <?=money($unlockTarget)?>)</div>
      <div style="background:var(--bor);border-radius:8px;height:8px;overflow:hidden;margin-top:8px">
        <div style="width:<?=$pct?>%;background:<?=$pct>=100?'var(--green)':'var(--acc)'?>;height:8px;border-radius:8px;transition:width .3s"></div>
      </div>
      <div style="font-size:11px;color:var(--fg3);margin-top:4px"><?=money($compoundingBal)?> / <?=money($unlockTarget)?> — <?=$pct?>% complete</div>
    </div>
    <?php endif;?>
  </div>

  <?php if($a->investor_password): ?>
  <div style="margin-top:12px;font-size:12px;color:var(--fg3);display:flex;gap:16px;flex-wrap:wrap">
    <span>Investor Password: <code style="background:var(--bg);padding:2px 7px;border-radius:4px"><?=e($a->investor_password)?></code></span>
    <span>Group: <code style="background:var(--bg);padding:2px 7px;border-radius:4px"><?=e($a->mt5_group)?></code></span>
  </div>
  <?php endif;?>
</div>
<?php endforeach;?>

<?php else: ?>
<div class="card" style="text-align:center;padding:48px">
  <div style="font-size:48px;margin-bottom:16px;opacity:.4"><i class="fa fa-chart-line"></i></div>
  <h3 style="font-size:18px;font-weight:700;margin-bottom:8px">No MT5 Accounts Yet</h3>
  <p style="color:var(--fg2);font-size:14px;margin-bottom:20px">Open a trading account to start copy trading and earning profits.</p>
  <a href="<?=PX_USER_URL?>/accounts.php" class="btn btn-primary"><i class="fa fa-plus"></i> Open Account</a>
</div>
<?php endif;?>

<!-- Recent profit deductions -->
<?php if($recentDeductions): ?>
<div class="tbl-wrap" style="margin-top:20px">
  <div class="tbl-head"><h3><i class="fa fa-clock-rotate-left" style="color:var(--acc);margin-right:6px"></i> Recent Profit Deductions</h3></div>
  <table>
    <thead>
      <tr>
        <th>Date</th><th>Account</th><th>Gross Profit</th><th>Your Share</th><th>Company Fee</th><th>Period</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($recentDeductions as $d):
      $userShare = (float)$d->regular_share + (float)$d->compounding_share;
    ?>
    <tr>
      <td style="color:var(--fg3);white-space:nowrap"><?=ago($d->created_at)?></td>
      <td><strong style="font-size:13px"><?=e($d->mt5_login)?></strong><?php if($d->acct_label):?><br><small style="color:var(--fg3)"><?=e($d->acct_label)?></small><?php endif;?></td>
      <td><strong><?=money((float)$d->gross_profit)?></strong></td>
      <td style="color:var(--green)"><strong><?=money($userShare)?></strong></td>
      <td style="color:var(--fg3)"><?=money((float)$d->company_share)?></td>
      <td style="font-size:12px;color:var(--fg3)"><?=$d->period_from&&$d->period_to?date('d M',strtotime($d->period_from)).' – '.date('d M Y',strtotime($d->period_to)):'—'?></td>
    </tr>
    <?php endforeach;?>
    </tbody>
  </table>
</div>
<?php endif;?>

<?php include __DIR__.'/_layout_end.php';?>

