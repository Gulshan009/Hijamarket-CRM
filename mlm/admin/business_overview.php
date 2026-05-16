<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Business Overview';
$pageSection = 'business_overview';

// ── Global KPIs ───────────────────────────────────────────────────────────────
$totalUsers       = (int)mlmVal("SELECT COUNT(*) FROM mlm_users");
$activeUsers      = (int)mlmVal("SELECT COUNT(*) FROM mlm_users WHERE status='active'");
$totalInvested    = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE status IN ('completed','locked','matured')");
$totalCommissions = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions");
$totalWithdrawals = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_withdrawals WHERE status='approved'");
$pendingWithdrawals=(float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_withdrawals WHERE status='pending'");
$totalWalletBal   = (float)mlmVal("SELECT COALESCE(SUM(wallet_balance),0) FROM mlm_users");
$totalCTWallet    = (float)mlmVal("SELECT COALESCE(SUM(withdrawal_wallet),0) FROM mlm_users WHERE withdrawal_wallet>0");

// ── Per-Service breakdown ─────────────────────────────────────────────────────
$serviceTypes = ['solar','fixed_deposit','property','copy_trading','robofund'];
$svcData = [];
foreach ($serviceTypes as $st) {
    $invested  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE service_type=? AND status IN ('completed','locked','matured')", [$st]);
    $users     = (int)mlmVal("SELECT COUNT(DISTINCT user_id) FROM mlm_transactions WHERE service_type=? AND status IN ('completed','locked','matured')", [$st]);
    $pending   = (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE service_type=? AND status='pending'", [$st]);
    $active    = (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE service_type=? AND status='completed'", [$st]);
    $svcData[$st] = [
        'invested' => $invested,
        'users'    => $users,
        'pending'  => $pending,
        'active'   => $active,
    ];
}

// ── Copy Trading specific ─────────────────────────────────────────────────────
$ctStats = CTMasterService::getStats();
$ctTotalAccts   = (int)mlmVal("SELECT COUNT(*) FROM mlm_mt5_accounts WHERE status='active'");
$ctTotalEquity  = (float)mlmVal("SELECT COALESCE(SUM(current_equity),0) FROM mlm_mt5_accounts WHERE status='active'");
$ctTotalProfit  = (float)mlmVal("SELECT COALESCE(SUM(profit),0) FROM mlm_mt5_accounts WHERE status='active'");

// ── Withdrawal breakdown by type ──────────────────────────────────────────────
$wdTypes = ['commission','mt5_profit','fixed_deposit','ct_profit','robofund'];
$wdData = [];
foreach ($wdTypes as $wt) {
    $wdData[$wt] = [
        'total'    => (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_withdrawals WHERE type=? AND status='approved'", [$wt]),
        'pending'  => (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_withdrawals WHERE type=? AND status='pending'", [$wt]),
        'count'    => (int)mlmVal("SELECT COUNT(*) FROM mlm_withdrawals WHERE type=? AND status='approved'", [$wt]),
    ];
}

// ── Withdrawal limits per service (2x cap for CT, cashback remaining for others) ──
// For copy trading: max withdrawal = 2x initial deposit – already withdrawn
$ctWithdrawCap = (float)mlmVal(
    "SELECT COALESCE(SUM(a.initial_deposit * 2),0) FROM mlm_mt5_accounts a WHERE a.status='active'"
);
$ctAlreadyWithdrawn = (float)mlmVal(
    "SELECT COALESCE(SUM(w.amount),0) FROM mlm_withdrawals w WHERE w.type IN ('mt5_profit','ct_profit') AND w.status='approved'"
);
$ctWithdrawLeft = max(0, $ctWithdrawCap - $ctAlreadyWithdrawn);

// For standard services: cashback cap = investment amount (100%), paid so far
$totalCashbackPaid = (float)mlmVal("SELECT COALESCE(SUM(total_cashback_paid),0) FROM mlm_transactions WHERE status IN ('completed','locked')");
$totalCashbackCap  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE service_type IN ('solar','property') AND status IN ('completed','locked')");
$cashbackRemaining = max(0, $totalCashbackCap - $totalCashbackPaid);

// ── Recent activity ───────────────────────────────────────────────────────────
$recentWithdrawals = mlmRows(
    "SELECT w.*, CONCAT(u.first_name,' ',u.last_name) AS user_name
     FROM mlm_withdrawals w JOIN mlm_users u ON u.id=w.user_id
     ORDER BY w.created_at DESC LIMIT 10"
);

// ── Top investors ─────────────────────────────────────────────────────────────
$topInvestors = mlmRows(
    "SELECT u.id, CONCAT(u.first_name,' ',u.last_name) AS name, u.email, u.current_level,
            u.total_invested, u.wallet_balance, u.withdrawal_wallet,
            (SELECT COUNT(*) FROM mlm_mt5_accounts a WHERE a.user_id=u.id AND a.status='active') AS ct_accounts
     FROM mlm_users u WHERE u.total_invested > 0
     ORDER BY u.total_invested DESC LIMIT 10"
);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Business Overview</h1><p>Complete view of all services, users, withdrawals & limits</p></div>
  <div style="display:flex;gap:8px">
    <a href="ct_masters.php" class="btn btn-primary btn-sm"><i class="fa fa-chart-line"></i> CT Masters</a>
    <a href="transactions.php?status=pending" class="btn btn-sm" style="background:rgba(245,158,11,.1);color:#f59e0b;border:1px solid rgba(245,158,11,.2)"><i class="fa fa-clock"></i> Pending</a>
  </div>
</div>

<!-- Global KPIs -->
<div class="stat-grid" style="margin-bottom:24px">
  <div class="stat-card accent"><div class="label">Total Users</div><div class="value"><?=$totalUsers?></div><div class="sub"><?=$activeUsers?> active</div></div>
  <div class="stat-card green"><div class="label">Total Invested</div><div class="value"><?=money($totalInvested)?></div><div class="sub">All services</div></div>
  <div class="stat-card"><div class="label">Total Commissions</div><div class="value"><?=money($totalCommissions)?></div><div class="sub">Generated across network</div></div>
  <div class="stat-card" style="border-color:rgba(248,113,113,.25)"><div class="label">Total Withdrawals</div><div class="value" style="color:var(--red)"><?=money($totalWithdrawals)?></div><div class="sub"><?=money($pendingWithdrawals)?> pending</div></div>
  <div class="stat-card"><div class="label">Commission Wallets</div><div class="value"><?=money($totalWalletBal)?></div><div class="sub">All users combined</div></div>
  <div class="stat-card" style="border-color:rgba(52,211,153,.25)"><div class="label">CT Withdrawal Wallets</div><div class="value" style="color:var(--green)"><?=money($totalCTWallet)?></div><div class="sub">CT profit balances</div></div>
</div>

<!-- Per-Service Business Cards -->
<h2 style="font-size:17px;font-weight:700;margin-bottom:14px"><i class="fa fa-boxes-stacked" style="color:var(--acc)"></i> Business Per Service</h2>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,280px),1fr));gap:16px;margin-bottom:24px">
  <?php
  $svcMeta = [
    'solar'         => ['Solar Investment',  'fa-sun',        '#f59e0b'],
    'fixed_deposit' => ['Fixed Deposit',     'fa-lock',       '#34d399'],
    'property'      => ['Property Investment','fa-building',   '#a78bfa'],
    'copy_trading'  => ['Copy Trading',      'fa-chart-line', '#6c8cff'],
    'robofund'      => ['RoboTrade Fund',    'fa-robot',      '#f472b6'],
  ];
  foreach ($serviceTypes as $st):
    [$svcName, $svcIcon, $svcColor] = $svcMeta[$st];
    $d = $svcData[$st];
  ?>
  <div class="card" style="border-color:<?=$svcColor?>33;position:relative;overflow:hidden">
    <div style="position:absolute;top:-20px;right:-20px;width:70px;height:70px;background:<?=$svcColor?>15;border-radius:50%"></div>
    <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px">
      <div style="width:40px;height:40px;background:<?=$svcColor?>20;border-radius:10px;display:flex;align-items:center;justify-content:center">
        <i class="fa <?=$svcIcon?>" style="color:<?=$svcColor?>;font-size:18px"></i>
      </div>
      <h3 style="font-size:15px;font-weight:700"><?=$svcName?></h3>
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:13px">
      <div>
        <div style="color:var(--fg2)">Total Invested</div>
        <div style="font-weight:700;font-size:18px;margin-top:2px"><?=money($d['invested'])?></div>
      </div>
      <div>
        <div style="color:var(--fg2)">Active Users</div>
        <div style="font-weight:700;font-size:18px;margin-top:2px"><?=$d['users']?></div>
      </div>
      <div>
        <div style="color:var(--fg2)">Active Investments</div>
        <div style="font-weight:600;margin-top:2px"><?=$d['active']?></div>
      </div>
      <div>
        <div style="color:var(--fg2)">Pending</div>
        <div style="font-weight:600;margin-top:2px;color:<?=$d['pending']?'var(--ora)':'var(--fg2)'?>"><?=$d['pending']?></div>
      </div>
    </div>
    <?php if($st === 'copy_trading'): ?>
    <div style="margin-top:12px;padding:10px;background:rgba(108,140,255,.06);border-radius:8px;font-size:12px">
      <div style="display:flex;justify-content:space-between;margin-bottom:4px"><span>MT5 Accounts</span><strong><?=$ctTotalAccts?></strong></div>
      <div style="display:flex;justify-content:space-between;margin-bottom:4px"><span>Total Equity</span><strong style="color:var(--acc)"><?=money($ctTotalEquity)?></strong></div>
      <div style="display:flex;justify-content:space-between;margin-bottom:4px"><span>Masters</span><strong><?=$ctStats['total_masters']?></strong></div>
      <div style="display:flex;justify-content:space-between"><span>Profit Credited</span><strong style="color:var(--green)"><?=money($ctStats['profit_credited'])?></strong></div>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<!-- Withdrawals Breakdown & Limits -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:20px;margin-bottom:24px">
  <!-- Withdrawal by type -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:16px"><i class="fa fa-upload" style="color:var(--red)"></i> Withdrawals by Type</h3>
    <?php
    $wdLabels = [
      'commission'    => ['Commission',   '#6c8cff'],
      'mt5_profit'    => ['MT5 Profit',   '#34d399'],
      'fixed_deposit' => ['FD Principal',  '#a78bfa'],
      'ct_profit'     => ['CT Profit',     '#f59e0b'],
    ];
    $wTotal = max(0.01, array_sum(array_column($wdData, 'total')));
    foreach ($wdTypes as $wt):
      [$wLabel, $wColor] = $wdLabels[$wt];
      $wd = $wdData[$wt];
      $pct = round($wd['total'] / $wTotal * 100, 1);
    ?>
    <div style="margin-bottom:12px">
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:var(--fg2)"><?=$wLabel?></span>
        <span style="font-weight:600"><?=money($wd['total'])?> <span style="color:var(--fg3);font-size:11px">(<?=$wd['count']?>)</span></span>
      </div>
      <div style="height:6px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden">
        <div style="height:100%;width:<?=$pct?>%;background:<?=$wColor?>;border-radius:10px"></div>
      </div>
      <?php if($wd['pending'] > 0): ?>
      <div style="font-size:11px;color:var(--ora);margin-top:2px">Pending: <?=money($wd['pending'])?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <div style="padding:10px 0;border-top:1px solid var(--bor);margin-top:8px;display:flex;justify-content:space-between;font-size:14px;font-weight:700">
      <span>Total Approved</span>
      <span style="color:var(--red)"><?=money($totalWithdrawals)?></span>
    </div>
  </div>

  <!-- Withdrawal Limits -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:16px"><i class="fa fa-shield-halved" style="color:var(--ora)"></i> Withdrawal Limits</h3>

    <!-- CT Withdrawal cap -->
    <div style="margin-bottom:16px">
      <div style="font-size:14px;font-weight:600;margin-bottom:8px;color:var(--acc)">Copy Trading (2x Cap)</div>
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:var(--fg2)">Total Cap (2x deposits)</span>
        <span style="font-weight:600"><?=money($ctWithdrawCap)?></span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:var(--fg2)">Already Withdrawn</span>
        <span style="font-weight:600;color:var(--red)"><?=money($ctAlreadyWithdrawn)?></span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
        <span style="color:var(--fg2)">Remaining Limit</span>
        <span style="font-weight:700;color:var(--green)"><?=money($ctWithdrawLeft)?></span>
      </div>
      <?php $ctPct = $ctWithdrawCap > 0 ? min(100, round($ctAlreadyWithdrawn / $ctWithdrawCap * 100, 1)) : 0; ?>
      <div style="height:8px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden">
        <div style="height:100%;width:<?=$ctPct?>%;background:<?=$ctPct>80?'var(--red)':($ctPct>50?'var(--ora)':'var(--green)')?>;border-radius:10px"></div>
      </div>
      <div style="font-size:11px;color:var(--fg3);margin-top:3px"><?=$ctPct?>% utilized</div>
    </div>

    <!-- Cashback cap -->
    <div>
      <div style="font-size:14px;font-weight:600;margin-bottom:8px;color:var(--green)">Cashback (Solar & Property)</div>
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:var(--fg2)">Total Cashback Cap</span>
        <span style="font-weight:600"><?=money($totalCashbackCap)?></span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:var(--fg2)">Already Paid</span>
        <span style="font-weight:600;color:var(--ora)"><?=money($totalCashbackPaid)?></span>
      </div>
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:6px">
        <span style="color:var(--fg2)">Remaining</span>
        <span style="font-weight:700;color:var(--green)"><?=money($cashbackRemaining)?></span>
      </div>
      <?php $cbPct = $totalCashbackCap > 0 ? min(100, round($totalCashbackPaid / $totalCashbackCap * 100, 1)) : 0; ?>
      <div style="height:8px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden">
        <div style="height:100%;width:<?=$cbPct?>%;background:<?=$cbPct>80?'var(--red)':($cbPct>50?'var(--ora)':'var(--green)')?>;border-radius:10px"></div>
      </div>
      <div style="font-size:11px;color:var(--fg3);margin-top:3px"><?=$cbPct?>% utilized</div>
    </div>
  </div>
</div>

<!-- Top Investors -->
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head"><h3><i class="fa fa-trophy" style="color:var(--ora)"></i> Top Investors</h3></div>
  <div class="tbl-wrap-inner">
  <table>
    <thead><tr><th>User</th><th>Level</th><th>Total Invested</th><th>Commission Wallet</th><th>CT Wallet</th><th>CT Accounts</th></tr></thead>
    <tbody>
    <?php foreach($topInvestors as $inv): ?>
    <tr>
      <td>
        <div style="font-weight:500;font-size:13px"><?=e($inv->name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($inv->email)?></div>
      </td>
      <td><span class="badge badge-info">L<?=(int)$inv->current_level?></span></td>
      <td style="font-weight:700"><?=money((float)$inv->total_invested)?></td>
      <td><?=money((float)$inv->wallet_balance)?></td>
      <td style="color:var(--green)"><?=money((float)$inv->withdrawal_wallet)?></td>
      <td><?=(int)$inv->ct_accounts?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<!-- Recent Withdrawals -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3><i class="fa fa-upload" style="color:var(--red)"></i> Recent Withdrawals</h3><a href="withdrawals.php" class="btn btn-sm" style="background:rgba(255,255,255,.06)">View All</a></div>
  <div class="tbl-wrap-inner">
  <table>
    <thead><tr><th>User</th><th>Amount</th><th>Type</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($recentWithdrawals as $w): ?>
    <tr>
      <td style="font-weight:500"><?=e($w->user_name)?></td>
      <td style="font-weight:600"><?=money((float)$w->amount)?></td>
      <td>
        <?php
        $typeBadge = ['commission'=>'badge-info','mt5_profit'=>'badge-green','fixed_deposit'=>'badge-secondary','ct_profit'=>'badge-orange'];
        $typeLabel = ['commission'=>'Commission','mt5_profit'=>'MT5 Profit','fixed_deposit'=>'FD Principal','ct_profit'=>'CT Profit'];
        ?>
        <span class="badge <?=$typeBadge[$w->type]??'badge-secondary'?>"><?=$typeLabel[$w->type]??$w->type?></span>
      </td>
      <td><?=badge($w->status)?></td>
      <td style="color:var(--fg2)"><?=ago($w->created_at)?></td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$recentWithdrawals): ?>
    <tr><td colspan="5" style="text-align:center;padding:24px;color:var(--fg2)">No withdrawals yet.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
