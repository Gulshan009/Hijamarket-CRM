<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'My Investments';
$pageSection = 'my_investments';

// Active/completed investments
$investments = mlmRows(
    "SELECT t.*,
            p.name         AS pkg_name,
            p.cashback_rate,
            fp.roi_pct     AS fp_roi_pct
     FROM mlm_transactions t
     LEFT JOIN mlm_service_packages p  ON p.id = t.package_id
     LEFT JOIN mlm_fixed_periods fp    ON fp.months = t.period_months AND t.service_type = 'fixed_deposit'
     WHERE t.user_id = ?
     ORDER BY t.created_at DESC",
    [(int)$user->id]
);

// Separate pending from rest
$pendingInvests = array_filter($investments, fn($t) => $t->status === 'pending');
$activeInvests  = array_filter($investments, fn($t) => $t->status !== 'pending');

// Totals summary
$totalInvested = (float)mlmVal(
    "SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE user_id=? AND status IN ('completed','locked','matured')",
    [(int)$user->id]
);
$totalCashback = (float)mlmVal(
    "SELECT COALESCE(SUM(amount),0) FROM mlm_cashback_releases WHERE user_id=?",
    [(int)$user->id]
);
$activeCount = (int)mlmVal(
    "SELECT COUNT(*) FROM mlm_transactions WHERE user_id=? AND status='completed'",
    [(int)$user->id]
);
$maturedFdCount = (int)mlmVal(
    "SELECT COUNT(*) FROM mlm_transactions WHERE user_id=? AND status='matured' AND service_type='fixed_deposit'",
    [(int)$user->id]
);
$deactivatedCount = (int)mlmVal(
    "SELECT COUNT(*) FROM mlm_transactions WHERE user_id=? AND status='matured' AND service_type IN ('solar','property','copy_trading')",
    [(int)$user->id]
);

// Service labels
$svcLabel = [
    'solar'        => ['Solar Energy',   'fa-solar-panel', '#f59e0b'],
    'fixed_deposit'=> ['Fixed Deposit',  'fa-piggy-bank',  '#6366f1'],
    'property'     => ['Property',       'fa-building',    '#10b981'],
    'copy_trading' => ['Copy Trading',   'fa-chart-line',  '#3b82f6'],
];

// Pre-load MT5 accounts for copy trading cards (avoid N+1)
$mt5AccountMap = [];
$ctMt5Ids = array_filter(array_map(fn($t) => (int)($t->mt5_account_id ?? 0), $investments));
if ($ctMt5Ids) {
    $mt5Rows = mlmRows(
        'SELECT * FROM mlm_mt5_accounts WHERE id IN ('.implode(',', array_unique($ctMt5Ids)).')',
        []
    );
    foreach ($mt5Rows as $a) $mt5AccountMap[(int)$a->id] = $a;
}

include __DIR__.'/_layout.php';
?>
<div class="page-header" style="display:flex;justify-content:space-between;align-items:flex-start">
  <div>
    <h1>My Investments</h1>
    <p>Track all your active and completed investments</p>
  </div>
  <a href="services.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> New Investment</a>
</div>

<!-- Summary Stats -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr));margin-bottom:24px">
  <div class="stat-card accent">
    <div class="label">Total Invested</div>
    <div class="value"><?=money($totalInvested)?></div>
  </div>
  <div class="stat-card">
    <div class="label">Active Investments</div>
    <div class="value"><?=$activeCount?></div>
    <div class="sub">Currently running</div>
  </div>
  <div class="stat-card green">
    <div class="label">Cashback Received</div>
    <div class="value"><?=money($totalCashback)?></div>
    <div class="sub">All time</div>
  </div>
  <?php if($maturedFdCount > 0): ?>
  <div class="stat-card" style="border-color:#a78bfa;background:rgba(167,139,250,.06)">
    <div class="label">Matured (FD)</div>
    <div class="value"><?=$maturedFdCount?></div>
    <div class="sub">Pending withdrawal</div>
  </div>
  <?php endif; ?>
  <?php if($deactivatedCount > 0): ?>
  <div class="stat-card" style="border-color:#ef4444;background:rgba(239,68,68,.06)">
    <div class="label">Deactivated</div>
    <div class="value"><?=$deactivatedCount?></div>
    <div class="sub">100% complete / 2× limit</div>
  </div>
  <?php endif; ?>
  <?php if(count($pendingInvests) > 0): ?>
  <div class="stat-card" style="border-color:#f59e0b;background:rgba(245,158,11,.06)">
    <div class="label">Awaiting Approval</div>
    <div class="value"><?=count($pendingInvests)?></div>
    <div class="sub">Payment under review</div>
  </div>
  <?php endif; ?>
</div>

<?php if(empty($investments)): ?>
<div class="card" style="text-align:center;padding:48px 24px">
  <i class="fa fa-coins" style="font-size:40px;color:var(--fg3);margin-bottom:14px;display:block"></i>
  <p style="color:var(--fg2);margin-bottom:20px">You have no investments yet.</p>
  <a href="services.php" class="btn btn-primary"><i class="fa fa-plus"></i> Start Investing</a>
</div>
<?php else: ?>

<!-- Pending Investments (awaiting admin approval) -->
<?php foreach($pendingInvests as $txn): ?>
<div class="card" style="margin-bottom:14px;border-color:rgba(245,158,11,.3);background:rgba(245,158,11,.04)">
  <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap">
    <div style="width:38px;height:38px;border-radius:10px;background:rgba(245,158,11,.15);display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="fa fa-clock" style="color:#f59e0b;font-size:16px"></i>
    </div>
    <div style="flex:1">
      <div style="font-weight:700"><?=e($svcLabel[$txn->service_type][0] ?? ucwords(str_replace('_',' ',$txn->service_type)))?></div>
      <?php if($txn->service_type==='fixed_deposit' && $txn->period_months): ?>
        <div style="font-size:12px;color:var(--fg2)"><?=(int)$txn->period_months?> months &nbsp;·&nbsp; <?=number_format((float)$txn->roi_pct,0)?>% ROI</div>
      <?php endif; ?>
      <div style="font-size:12px;color:var(--fg2)">Submitted <?=date('d M Y H:i', strtotime($txn->created_at))?></div>
      <?php if($txn->payment_ref): ?>
        <div style="font-size:12px;color:var(--fg2)">Ref: <code><?=e($txn->payment_ref)?></code></div>
      <?php endif; ?>
    </div>
    <div style="text-align:right;flex-shrink:0">
      <div style="font-size:20px;font-weight:700"><?=money((float)$txn->amount)?></div>
      <span style="display:inline-block;padding:2px 10px;border-radius:20px;font-size:11px;font-weight:600;background:rgba(245,158,11,.2);color:#f59e0b">AWAITING APPROVAL</span>
    </div>
  </div>
  <div style="margin-top:10px;padding-top:10px;border-top:1px solid rgba(245,158,11,.15);display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <div style="font-size:12px;color:#f59e0b;flex:1">
      <i class="fa fa-info-circle"></i> Your payment proof has been submitted. Admin will review and activate your investment shortly.
    </div>
    <?php if(!empty($txn->payment_proof)): ?>
    <?php $isProofImg = preg_match('/\.(jpg|jpeg|png|webp)$/i', $txn->payment_proof); ?>
    <a href="ajax_proof.php?f=<?=urlencode($txn->payment_proof)?>" target="_blank"
       style="display:flex;align-items:center;gap:6px;text-decoration:none;padding:5px 10px;background:rgba(245,158,11,.12);border:1px solid rgba(245,158,11,.3);border-radius:6px;color:#f59e0b;font-size:12px;flex-shrink:0"
       title="View your submitted proof">
      <?php if($isProofImg): ?>
        <img src="ajax_proof.php?f=<?=urlencode($txn->payment_proof)?>"
             style="width:32px;height:24px;object-fit:cover;border-radius:3px">
      <?php else: ?>
        <i class="fa fa-file-pdf" style="font-size:18px"></i>
      <?php endif; ?>
      <span>View Proof</span>
    </a>
    <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>

<!-- Active / Completed Investment Cards -->
<?php foreach($activeInvests as $txn): ?>
<?php
  $sl    = $svcLabel[$txn->service_type] ?? [$txn->service_type, 'fa-coins', '#888'];
  $today = date('Y-m-d');
  $isFD  = $txn->service_type === 'fixed_deposit';

  // FD maturity status
  $maturityPassed  = $isFD && $txn->maturity_date && $txn->maturity_date <= $today;
  $canWithdrawPrin = $maturityPassed && $txn->status === 'completed';

  // Progress for FD (days elapsed / total days)
  $progressPct = 0;
  $daysLeft    = null;
  if ($isFD && $txn->period_months && $txn->created_at && $txn->maturity_date) {
      $startTs  = strtotime($txn->created_at);
      $endTs    = strtotime($txn->maturity_date);
      $nowTs    = time();
      $total    = $endTs - $startTs;
      $elapsed  = min($nowTs - $startTs, $total);
      $progressPct = $total > 0 ? min(100, round($elapsed / $total * 100)) : 0;
      $daysLeft = max(0, (int)ceil(($endTs - $nowTs)/86400));
  }

  // ROI / cashback info
  $roi         = (float)($txn->roi_pct ?? 0);
  $cashbackPct = (float)($txn->cashback_rate ?? 0);
  $cbPaid      = (float)($txn->total_cashback_paid ?? 0);
  $maxCb       = (float)($txn->amount ?? 0); // 100% cap
  $cbPctDone   = $maxCb > 0 ? min(100, round($cbPaid / $maxCb * 100)) : 0;
  $isCT        = $txn->service_type === 'copy_trading';
  $mt5Acct     = $isCT && $txn->mt5_account_id ? ($mt5AccountMap[(int)$txn->mt5_account_id] ?? null) : null;

  // Status badge color + display label ('completed' in DB = running/active investment)
  $statusColors = [
    'completed'  => ['#10b981','rgba(16,185,129,.12)'],
    'pending'    => ['#f59e0b','rgba(245,158,11,.12)'],
    'locked'     => ['#6366f1','rgba(99,102,241,.12)'],
    'matured'    => ['#a78bfa','rgba(167,139,250,.12)'],
    'cancelled'  => ['#ef4444','rgba(239,68,68,.12)'],
  ];
  $statusLabels = [
    'completed' => 'ACTIVE',
    'pending'   => 'PENDING',
    'locked'    => 'LOCKED',
    'matured'   => 'MATURED',
    'cancelled' => 'CANCELLED',
  ];
  [$scol,$sbg] = $statusColors[$txn->status] ?? ['#888','rgba(128,128,128,.1)'];
  $statusLabel  = $statusLabels[$txn->status] ?? strtoupper($txn->status);
?>
<div class="card" style="margin-bottom:16px;padding:0;overflow:hidden">
  <!-- Card Header -->
  <div style="display:flex;align-items:center;gap:14px;padding:16px 20px;border-bottom:1px solid var(--bor)">
    <div style="width:42px;height:42px;border-radius:12px;background:<?=$sl[2]?>20;display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="fa <?=$sl[1]?>" style="color:<?=$sl[2]?>;font-size:18px"></i>
    </div>
    <div style="flex:1">
      <div style="font-weight:700;font-size:15px"><?=e($sl[0])?></div>
      <div style="font-size:12px;color:var(--fg2)">
        <?php if($txn->pkg_name): ?>
          <span><?=e($txn->pkg_name)?></span> &nbsp;·&nbsp;
        <?php endif; ?>
        <?php if($isFD && $txn->period_months): ?>
          <span><?=(int)$txn->period_months?> month period</span>
        <?php endif; ?>
        <span>Invested <?=date('d M Y', strtotime($txn->created_at))?></span>
      </div>
    </div>
    <div style="text-align:right;flex-shrink:0">
      <div style="font-size:20px;font-weight:700;color:var(--fg)"><?=money((float)$txn->amount)?></div>
      <span style="display:inline-block;padding:2px 10px;border-radius:20px;font-size:11px;font-weight:600;color:<?=$scol?>;background:<?=$sbg?>;margin-top:3px">
        <?=$statusLabel?>
      </span>
    </div>
  </div>

  <!-- Card Body -->
  <div style="padding:16px 20px;display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:14px">
    <?php if($isFD): ?>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:2px;text-transform:uppercase;letter-spacing:.5px">Total ROI</div>
        <div style="font-weight:600;color:var(--green)"><?=number_format($roi,0)?>%
          <span style="font-size:12px;color:var(--fg2);font-weight:400">(<?=money((float)$txn->amount * $roi / 100)?>)</span>
        </div>
      </div>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:2px;text-transform:uppercase;letter-spacing:.5px">Maturity Date</div>
        <div style="font-weight:600;<?=$maturityPassed?'color:var(--green)':''?>">
          <?=$txn->maturity_date ? date('d M Y', strtotime($txn->maturity_date)) : '—'?>
        </div>
        <?php if(!$maturityPassed && $daysLeft !== null): ?>
          <div style="font-size:11px;color:var(--fg2)"><?=$daysLeft?> days left</div>
        <?php elseif($maturityPassed): ?>
          <div style="font-size:11px;color:var(--green)"><i class="fa fa-check-circle"></i> Matured</div>
        <?php endif; ?>
      </div>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:4px;text-transform:uppercase;letter-spacing:.5px">Progress</div>
        <div style="background:rgba(255,255,255,.08);border-radius:4px;height:6px;overflow:hidden">
          <div style="width:<?=$progressPct?>%;background:<?=$progressPct>=100?'var(--green)':'var(--acc)'?>;height:100%;border-radius:4px;transition:.3s"></div>
        </div>
        <div style="font-size:11px;color:var(--fg2);margin-top:3px"><?=$progressPct?>% complete</div>
      </div>
    <?php elseif($isCT && $mt5Acct): ?>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:2px;text-transform:uppercase;letter-spacing:.5px">MT5 Login</div>
        <div style="font-weight:600;color:var(--acc)">#<?=(int)$mt5Acct->mt5_login?></div>
      </div>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:2px;text-transform:uppercase;letter-spacing:.5px">Equity</div>
        <div style="font-weight:600"><?=money((float)$mt5Acct->current_equity)?></div>
        <?php $ctProfit = (float)$mt5Acct->current_equity - (float)$mt5Acct->initial_deposit; ?>
        <div style="font-size:11px;color:<?=$ctProfit>=0?'var(--green)':'var(--red)'?>"><?=$ctProfit>=0?'+':''?><?=money($ctProfit)?></div>
      </div>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:4px;text-transform:uppercase;letter-spacing:.5px">Withdrawal (2× cap)</div>
        <?php
          $ctMaxWd = (float)$mt5Acct->initial_deposit * 2;
          $ctTaken = (float)$mt5Acct->total_withdrawn;
          $ctWdPct = $ctMaxWd > 0 ? min(100, round($ctTaken / $ctMaxWd * 100)) : 0;
        ?>
        <div style="background:rgba(255,255,255,.08);border-radius:4px;height:6px;overflow:hidden">
          <div style="width:<?=$ctWdPct?>%;background:<?=$ctWdPct>=100?'var(--red)':($ctWdPct>=75?'var(--ora)':'#3b82f6')?>;height:100%;border-radius:4px;transition:.3s"></div>
        </div>
        <div style="font-size:11px;color:var(--fg2);margin-top:3px"><?=money($ctTaken)?> / <?=money($ctMaxWd)?></div>
      </div>
    <?php else: ?>
      <div>
        <div style="font-size:11px;color:var(--fg2);margin-bottom:2px;text-transform:uppercase;letter-spacing:.5px">Monthly Cashback</div>
        <div style="font-weight:600;color:var(--acc)"><?=pct($cashbackPct*100)?></div>
      </div>
    <?php endif; ?>

    <?php if(!$isFD && !$isCT): ?>
    <div>
      <div style="font-size:11px;color:var(--fg2);margin-bottom:2px;text-transform:uppercase;letter-spacing:.5px">Cashback Paid</div>
      <div style="font-weight:600"><?=money($cbPaid)?></div>
      <div style="font-size:11px;color:var(--fg3)"><?=$cbPctDone?>% of <?=money($maxCb)?></div>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);margin-bottom:4px;text-transform:uppercase;letter-spacing:.5px">Cashback Progress</div>
      <div style="background:rgba(255,255,255,.08);border-radius:4px;height:6px;overflow:hidden">
        <div style="width:<?=$cbPctDone?>%;background:<?=$cbPctDone>=100?'var(--acc2)':'var(--acc)'?>;height:100%;border-radius:4px;transition:.3s"></div>
      </div>
      <div style="font-size:11px;color:var(--fg2);margin-top:3px"><?=$cbPctDone?>% paid</div>
    </div>
    <?php endif; ?>
  </div>

  <?php if($canWithdrawPrin): ?>
  <!-- Matured FD — Withdraw CTA -->
  <div style="padding:12px 20px;background:rgba(16,185,129,.06);border-top:1px solid rgba(16,185,129,.15);display:flex;align-items:center;gap:12px">
    <i class="fa fa-circle-check" style="color:var(--green);font-size:16px"></i>
    <span style="font-size:13px;color:var(--green);font-weight:600">Fixed deposit matured! Principal of <?=money((float)$txn->amount)?> is ready to withdraw.</span>
    <a href="withdrawals.php?action=fd_withdraw&txn=<?=(int)$txn->id?>" class="btn btn-sm" style="margin-left:auto;background:var(--green);color:#fff;flex-shrink:0">
      <i class="fa fa-upload"></i> Withdraw Principal
    </a>
  </div>
  <?php elseif($isFD && $txn->status === 'matured'): ?>
  <div style="padding:12px 20px;background:rgba(167,139,250,.06);border-top:1px solid rgba(167,139,250,.2);display:flex;align-items:center;gap:10px">
    <i class="fa fa-clock" style="color:#a78bfa;font-size:14px"></i>
    <span style="font-size:12px;color:#a78bfa">Principal withdrawal submitted — pending admin approval.</span>
  </div>
  <?php elseif($isFD && !$maturityPassed && $txn->status === 'completed'): ?>
  <div style="padding:10px 20px;border-top:1px solid var(--bor);font-size:12px;color:var(--fg3)">
    <i class="fa fa-lock"></i> Principal locked until maturity date. Cashback continues monthly.
  </div>

  <?php elseif(in_array($txn->service_type, ['solar','property']) && $txn->status === 'matured'): ?>
  <!-- Solar / Property permanently deactivated after 100% cashback -->
  <div style="padding:12px 20px;background:rgba(239,68,68,.06);border-top:1px solid rgba(239,68,68,.2);display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <i class="fa fa-ban" style="color:#ef4444;font-size:16px;flex-shrink:0"></i>
    <div style="flex:1">
      <div style="font-size:13px;font-weight:600;color:#ef4444">Service Permanently Deactivated</div>
      <div style="font-size:11px;color:var(--fg3);margin-top:2px">100% cashback of <?=money($maxCb)?> has been paid out. This slot is now permanently closed and cannot be reactivated.</div>
    </div>
    <a href="withdrawals.php" class="btn btn-sm" style="background:rgba(239,68,68,.12);color:#ef4444;border:1px solid rgba(239,68,68,.2);flex-shrink:0">
      <i class="fa fa-upload"></i> Withdraw Earnings
    </a>
  </div>

  <?php elseif($isCT && $txn->status === 'matured'): ?>
  <!-- Copy Trading deactivated after 2x withdrawal -->
  <div style="padding:12px 20px;background:rgba(239,68,68,.06);border-top:1px solid rgba(239,68,68,.2);display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <i class="fa fa-lock" style="color:#ef4444;font-size:16px;flex-shrink:0"></i>
    <div style="flex:1">
      <div style="font-size:13px;font-weight:600;color:#ef4444">Account Deactivated — 2× Withdrawal Limit Reached<?php if($mt5Acct): ?> (MT5 #<?=(int)$mt5Acct->mt5_login?>)<?php endif; ?></div>
      <div style="font-size:11px;color:var(--fg3);margin-top:2px">You have withdrawn the full 2× of your investment<?php if($mt5Acct): ?> (<?=money((float)$mt5Acct->total_withdrawn)?> / <?=money((float)$mt5Acct->initial_deposit * 2)?>)<?php endif; ?>. Invest more on the same MT5 account to reactivate it.</div>
    </div>
    <a href="invest.php?service=copy_trading<?=$mt5Acct?' &amp;mt5_login='.(int)$mt5Acct->mt5_login:''?>" class="btn btn-sm btn-primary" style="flex-shrink:0">
      <i class="fa fa-plus"></i> Reinvest
    </a>
  </div>

  <?php endif; ?>
</div>
<?php endforeach; ?>

<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
