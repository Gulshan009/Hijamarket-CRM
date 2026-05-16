<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Investment Services';
$pageSection = 'services';

$services    = mlmRows("SELECT * FROM mlm_services WHERE is_active=1 ORDER BY id");
$packages    = mlmRows("SELECT p.*, s.service_type FROM mlm_service_packages p JOIN mlm_services s ON s.id=p.service_id WHERE p.is_active=1 ORDER BY s.id, p.sort_order");
$fixedPeriods= mlmRows("SELECT * FROM mlm_fixed_periods WHERE is_active=1 ORDER BY months");

$pkgsByService = [];
foreach ($packages as $p) $pkgsByService[$p->service_type][] = $p;

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Investment Services</h1><p>Choose your investment and start earning</p></div>
</div>

<div class="svc-grid">
<?php foreach($services as $svc):
  $icon   = ['solar'=>'fa-sun','fixed_deposit'=>'fa-lock','property'=>'fa-building','copy_trading'=>'fa-chart-line','robofund'=>'fa-robot'][$svc->service_type]??'fa-circle';
  $color  = ['solar'=>'#f59e0b','fixed_deposit'=>'#34d399','property'=>'#a78bfa','copy_trading'=>'#6c8cff','robofund'=>'#f43f5e'][$svc->service_type]??'#6c8cff';
?>
<div class="card" style="border-color:<?=$color?>33;position:relative;overflow:hidden">
  <div style="position:absolute;top:-20px;right:-20px;width:80px;height:80px;background:<?=$color?>15;border-radius:50%"></div>
  <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px">
    <div style="width:44px;height:44px;background:<?=$color?>20;border-radius:12px;display:flex;align-items:center;justify-content:center">
      <i class="fa <?=$icon?>" style="color:<?=$color?>;font-size:20px"></i>
    </div>
    <div>
      <h3 style="font-size:16px;font-weight:700"><?=e($svc->name)?></h3>
      <?php if($svc->service_type==='copy_trading'): ?>
        <div style="font-size:12px;color:var(--fg2)">Max 2X withdrawal cap</div>
      <?php elseif($svc->service_type==='robofund'): ?>
        <div style="font-size:12px;color:#f43f5e">No withdrawal cap</div>
      <?php elseif($svc->service_type==='fixed_deposit'): ?>
        <div style="font-size:12px;color:var(--fg2)">Up to 400% ROI</div>
      <?php else: ?>
        <div style="font-size:12px;color:var(--fg2)"><?=pct((float)$svc->cashback_rate*100,0)?> monthly cashback</div>
      <?php endif; ?>
    </div>
  </div>
  <p style="font-size:13px;color:var(--fg2);margin-bottom:16px"><?=e($svc->description??'')?></p>

  <?php if($svc->service_type==='solar' || $svc->service_type==='property'): ?>
    <?php foreach($pkgsByService[$svc->service_type]??[] as $pkg): ?>
    <div style="display:flex;justify-content:space-between;align-items:center;background:rgba(255,255,255,.04);border:1px solid var(--bor);border-radius:10px;padding:10px 14px;margin-bottom:8px">
      <div>
        <div style="font-weight:600;font-size:13px"><?=e($pkg->name)?></div>
        <div style="font-size:12px;color:var(--fg2)"><?=money((float)$pkg->min_amount)?><?php if($pkg->max_amount): ?> – <?=money((float)$pkg->max_amount)?><?php else: ?>+<?php endif; ?></div>
      </div>
      <a href="invest.php?service=<?=e($svc->service_type)?>&pkg=<?=(int)$pkg->id?>" class="btn btn-primary btn-sm">Invest</a>
    </div>
    <?php endforeach; ?>
    <?php if(empty($pkgsByService[$svc->service_type])): ?>
    <a href="invest.php?service=<?=e($svc->service_type)?>" class="btn btn-primary" style="width:100%;justify-content:center"><i class="fa fa-plus"></i> Invest Now</a>
    <?php endif; ?>

  <?php elseif($svc->service_type==='fixed_deposit'): ?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px">
    <?php foreach($fixedPeriods as $fp): ?>
    <a href="invest.php?service=fixed_deposit&period=<?=(int)$fp->months?>" style="text-decoration:none">
      <div style="background:rgba(52,211,153,.07);border:1px solid rgba(52,211,153,.15);border-radius:10px;padding:10px;text-align:center">
        <div style="font-weight:700;color:var(--green)"><?=(int)$fp->months?> mo</div>
        <div style="font-size:12px;color:var(--fg2)"><?=number_format((float)$fp->roi_pct,0)?>% ROI</div>
      </div>
    </a>
    <?php endforeach; ?>
    </div>

  <?php elseif($svc->service_type==='copy_trading'): ?>
    <?php
      $mt5Accts   = mlmRows("SELECT a.*, m.label AS master_label FROM mlm_mt5_accounts a LEFT JOIN mlm_ct_masters m ON m.id=a.master_id WHERE a.user_id=? AND a.service_type='copy_trading' ORDER BY a.status ASC, a.id DESC", [(int)$user->id]);
      $pendingCT  = mlmRows("SELECT * FROM mlm_transactions WHERE user_id=? AND service_type='copy_trading' AND status='pending' ORDER BY created_at DESC LIMIT 3", [(int)$user->id]);
      $mt5Pending = mlmRows("SELECT * FROM mlm_transactions WHERE user_id=? AND service_type='copy_trading' AND status='completed' AND notes LIKE 'mt5_pending:%' LIMIT 3", [(int)$user->id]);
      $ctProfits  = mlmRows("SELECT p.*, a.mt5_login FROM mlm_ct_profits p JOIN mlm_mt5_accounts a ON a.id=p.mt5_account_id WHERE p.user_id=? ORDER BY p.profit_year DESC, p.profit_month DESC LIMIT 6", [(int)$user->id]);
      $activeAccts = array_filter($mt5Accts, fn($a) => $a->status === 'active');
      $closedAccts = array_filter($mt5Accts, fn($a) => $a->status === 'closed');
      $suspendedAccts = array_filter($mt5Accts, fn($a) => $a->status === 'suspended');
    ?>
    <?php if((float)$user->withdrawal_wallet > 0): ?>
    <div style="background:rgba(245,158,11,.07);border:1px solid rgba(245,158,11,.2);border-radius:10px;padding:12px;margin-bottom:10px;display:flex;justify-content:space-between;align-items:center">
      <div>
        <div style="font-size:12px;color:var(--fg2)">CT Profit Wallet</div>
        <div style="font-size:18px;font-weight:700;color:var(--ora)"><?=money((float)$user->withdrawal_wallet)?></div>
      </div>
      <a href="withdrawals.php" class="btn btn-sm" style="background:rgba(245,158,11,.15);color:#f59e0b;border:1px solid rgba(245,158,11,.2)">
        <i class="fa fa-upload"></i> Withdraw
      </a>
    </div>
    <?php endif; ?>
    <?php foreach($activeAccts as $acct):
      $dep = (float)($acct->mt5_total_deposits ?: $acct->initial_deposit);
      $wd  = (float)($acct->mt5_total_withdrawals ?: $acct->total_withdrawn);
      $cap = $dep * 2;
      $capLeft = max(0, $cap - $wd);
    ?>
    <div style="background:rgba(108,140,255,.07);border:1px solid rgba(108,140,255,.2);border-radius:10px;padding:12px;margin-bottom:8px">
      <div style="display:flex;justify-content:space-between;align-items:center">
        <span style="font-size:13px;font-weight:600;color:var(--fg)">Login #<?=(int)$acct->mt5_login?></span>
        <span style="font-size:11px;background:rgba(52,211,153,.15);color:#34d399;padding:2px 8px;border-radius:6px">Active</span>
      </div>
      <div style="margin-top:8px;display:grid;grid-template-columns:1fr 1fr;gap:6px 14px;font-size:12px">
        <div><span style="color:var(--fg3)">MT5 Deposit:</span> <b style="color:var(--acc)"><?=money($dep)?></b></div>
        <div><span style="color:var(--fg3)">Equity:</span> <b style="color:var(--fg)"><?=(float)$acct->current_equity > 0 ? money((float)$acct->current_equity) : '<span style="color:var(--fg3)">N/A</span>'?></b></div>
        <div><span style="color:var(--fg3)">First Deposit:</span> <span style="color:var(--fg2)"><?=$acct->first_deposit_at ? date('d M Y', strtotime($acct->first_deposit_at)) : '—'?></span></div>
        <div><span style="color:var(--fg3)">Profit:</span> <b><?php if($acct->profit !== null && (float)$acct->current_equity > 0): ?><span style="color:<?=(float)$acct->profit>=0?'var(--green)':'var(--red)'?>"><?=(float)$acct->profit>=0?'+':''?><?=money((float)$acct->profit)?></span><?php else: ?><span style="color:var(--fg3)">N/A</span><?php endif; ?></b></div>
        <div><span style="color:var(--fg3)">Withdrawn:</span> <span style="color:var(--ora)"><?=money($wd)?></span></div>
        <div><span style="color:var(--fg3)">2× Cap Left:</span> <b style="color:<?=$capLeft>0?'var(--green)':'var(--red)'?>"><?=money($capLeft)?></b></div>
      </div>
      <?php if($acct->master_label): ?>
      <div style="margin-top:6px;font-size:11px;color:var(--fg3)"><i class="fa fa-link" style="margin-right:4px"></i> Master: <?=e($acct->master_label)?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <?php foreach($closedAccts as $acct):
      $cDep  = (float)($acct->mt5_total_deposits ?: $acct->initial_deposit);
      $cWd   = (float)($acct->mt5_total_withdrawals ?: $acct->total_withdrawn);
      $cCap  = $cDep * 2;
    ?>
    <div style="background:rgba(239,68,68,.06);border:1px solid rgba(239,68,68,.2);border-radius:10px;padding:12px;margin-bottom:8px;opacity:.9">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
        <span style="font-size:13px;font-weight:600;color:var(--fg)">Login #<?=(int)$acct->mt5_login?></span>
        <span style="font-size:11px;background:rgba(239,68,68,.15);color:#ef4444;padding:2px 8px;border-radius:6px"><i class="fa fa-lock"></i> Deactivated</span>
      </div>
      <div style="font-size:11px;color:var(--fg3);margin-bottom:4px">2× limit reached — withdrawn <?=money($cWd)?> of <?=money($cCap)?></div>
      <div style="font-size:11px;color:var(--fg3);margin-bottom:8px">MT5 Deposit: <?=money($cDep)?><?=$acct->first_deposit_at ? ' · Since '.date('d M Y', strtotime($acct->first_deposit_at)) : ''?></div>
      <a href="invest.php?service=copy_trading&mt5_login=<?=(int)$acct->mt5_login?>" class="btn btn-sm btn-primary" style="width:100%;justify-content:center">
        <i class="fa fa-rotate-right"></i> Reinvest to Reactivate
      </a>
    </div>
    <?php endforeach; ?>
    <?php foreach($suspendedAccts as $acct):
      $sDep  = (float)($acct->mt5_total_deposits ?: $acct->initial_deposit);
      $sWd   = (float)($acct->mt5_total_withdrawals ?: $acct->total_withdrawn);
    ?>
    <div style="background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.2);border-radius:10px;padding:12px;margin-bottom:8px;opacity:.95">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
        <span style="font-size:13px;font-weight:600;color:var(--fg)">Login #<?=(int)$acct->mt5_login?></span>
        <span style="font-size:11px;background:rgba(245,158,11,.15);color:#f59e0b;padding:2px 8px;border-radius:6px"><i class="fa fa-pause"></i> Suspended</span>
      </div>
      <div style="font-size:11px;color:var(--fg3);margin-bottom:4px">Account is temporarily suspended</div>
      <div style="font-size:11px;color:var(--fg3)">MT5 Deposit: <?=money($sDep)?> · Withdrawn: <?=money($sWd)?></div>
    </div>
    <?php endforeach; ?>
    <?php if($ctProfits): ?>
    <div style="margin-bottom:10px">
      <div style="font-size:12px;font-weight:600;color:var(--fg2);margin-bottom:6px">Recent Profits</div>
      <?php foreach($ctProfits as $cp): ?>
      <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;padding:5px 0;border-bottom:1px solid rgba(255,255,255,.04)">
        <span style="color:var(--fg2)"><?=date('M Y',mktime(0,0,0,(int)$cp->profit_month,1,(int)$cp->profit_year))?> · #<?=(int)$cp->mt5_login?></span>
        <span>
          <span style="font-weight:600;color:var(--green)"><?=money((float)$cp->profit_amount)?></span>
          <?php if($cp->status==='credited'): ?>
            <span style="font-size:10px;color:#34d399;margin-left:4px">✓ credited</span>
          <?php else: ?>
            <span style="font-size:10px;color:var(--ora);margin-left:4px">pending</span>
          <?php endif; ?>
        </span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php foreach($pendingCT as $pt): ?>
    <div style="background:rgba(245,158,11,.06);border:1px solid rgba(245,158,11,.2);border-radius:10px;padding:12px;margin-bottom:8px">
      <div style="display:flex;justify-content:space-between;align-items:center">
        <span style="font-size:13px;font-weight:600;color:var(--fg)"><?=money((float)$pt->amount)?> Deposit</span>
        <span style="font-size:11px;background:rgba(245,158,11,.15);color:#f59e0b;padding:2px 8px;border-radius:6px">Awaiting Approval</span>
      </div>
      <div style="font-size:12px;color:var(--fg3);margin-top:4px">Submitted <?=date('d M Y', strtotime($pt->created_at))?></div>
    </div>
    <?php endforeach; ?>
    <?php foreach($mt5Pending as $pt): ?>
    <div style="background:rgba(99,102,241,.06);border:1px solid rgba(99,102,241,.2);border-radius:10px;padding:12px;margin-bottom:8px">
      <div style="display:flex;justify-content:space-between;align-items:center">
        <span style="font-size:13px;font-weight:600;color:var(--fg)">MT5 Account Setup Pending</span>
        <span style="font-size:11px;background:rgba(99,102,241,.15);color:#818cf8;padding:2px 8px;border-radius:6px">In Progress</span>
      </div>
      <div style="font-size:12px;color:var(--fg3);margin-top:4px">Your account is approved — MT5 login being assigned by admin.</div>
    </div>
    <?php endforeach; ?>
    <a href="invest.php?service=copy_trading" class="btn btn-primary" style="width:100%;justify-content:center;margin-top:4px"><i class="fa fa-plus"></i> Open New MT5 Account</a>

  <?php elseif($svc->service_type==='robofund'): ?>
    <?php
      $rfAccts   = mlmRows(
          "SELECT a.*, m.label AS master_label
           FROM mlm_mt5_accounts a
           LEFT JOIN mlm_ct_masters m ON m.id=a.master_id
           WHERE a.user_id=? AND a.service_type='robofund' AND a.status='active'",
          [(int)$user->id]
      );
      $rfProfits = mlmRows(
          "SELECT p.*, a.mt5_login
           FROM mlm_ct_profits p
           JOIN mlm_mt5_accounts a ON a.id=p.mt5_account_id
           WHERE p.user_id=? AND a.service_type='robofund'
           ORDER BY p.profit_year DESC, p.profit_month DESC LIMIT 6",
          [(int)$user->id]
      );
      $pendingRF = mlmRows(
          "SELECT * FROM mlm_transactions WHERE user_id=? AND service_type='robofund' AND status='pending'
           ORDER BY created_at DESC LIMIT 3",
          [(int)$user->id]
      );
    ?>
    <!-- Active RoboTrade accounts -->
    <?php foreach($rfAccts as $acct):
      $wInfo = MT5SyncService::getWithdrawalInfo((int)$acct->id);
      $rfDep = (float)($acct->mt5_total_deposits ?: $acct->initial_deposit);
      $rfWd  = (float)($acct->mt5_total_withdrawals ?: $acct->total_withdrawn);
    ?>
    <div style="background:rgba(244,63,94,.07);border:1px solid rgba(244,63,94,.2);border-radius:10px;padding:12px;margin-bottom:8px">
      <div style="display:flex;justify-content:space-between;align-items:center">
        <span style="font-size:13px;font-weight:600;color:var(--fg)"><i class="fa fa-robot" style="color:#f43f5e;margin-right:5px"></i>Login #<?=(int)$acct->mt5_login?></span>
        <span style="font-size:11px;background:rgba(52,211,153,.15);color:#34d399;padding:2px 8px;border-radius:6px">Active</span>
      </div>
      <div style="margin-top:8px;display:grid;grid-template-columns:1fr 1fr;gap:6px 14px;font-size:12px">
        <div><span style="color:var(--fg3)">MT5 Deposit:</span> <b style="color:#f43f5e"><?=money($rfDep)?></b></div>
        <div><span style="color:var(--fg3)">Equity:</span> <b style="color:var(--fg)"><?=(float)$acct->current_equity > 0 ? money((float)$acct->current_equity) : '<span style="color:var(--fg3)">N/A</span>'?></b></div>
        <div><span style="color:var(--fg3)">First Deposit:</span> <span style="color:var(--fg2)"><?=$acct->first_deposit_at ? date('d M Y', strtotime($acct->first_deposit_at)) : '—'?></span></div>
        <div><span style="color:var(--fg3)">Profit:</span> <b><?php if($acct->profit !== null && (float)$acct->current_equity > 0): ?><span style="color:<?=(float)$acct->profit>=0?'var(--green)':'var(--red)'?>"><?=(float)$acct->profit>=0?'+':''?><?=money((float)$acct->profit)?></span><?php else: ?><span style="color:var(--fg3)">N/A</span><?php endif; ?></b></div>
        <div><span style="color:var(--fg3)">Withdrawn:</span> <span style="color:var(--ora)"><?=money($rfWd)?></span></div>
        <div><span style="color:var(--fg3)">Available:</span> <b style="color:var(--green)"><?=money($wInfo['available']??0)?></b> <small style="color:#f43f5e">(no cap)</small></div>
      </div>
      <div style="margin-top:8px;text-align:right">
        <a href="withdrawals.php" class="btn btn-sm" style="background:rgba(244,63,94,.15);color:#f43f5e;border:1px solid rgba(244,63,94,.25)">
          <i class="fa fa-upload"></i> Withdraw
        </a>
      </div>
      <?php if($acct->master_label): ?>
      <div style="margin-top:5px;font-size:11px;color:var(--fg3)"><i class="fa fa-link" style="margin-right:4px"></i> Master: <?=e($acct->master_label)?></div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <!-- Recent profits -->
    <?php if($rfProfits): ?>
    <div style="margin-bottom:10px">
      <div style="font-size:12px;font-weight:600;color:var(--fg2);margin-bottom:6px">Recent Profits</div>
      <?php foreach($rfProfits as $cp): ?>
      <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;padding:5px 0;border-bottom:1px solid rgba(255,255,255,.04)">
        <span style="color:var(--fg2)"><?=date('M Y',mktime(0,0,0,(int)$cp->profit_month,1,(int)$cp->profit_year))?> · #<?=(int)$cp->mt5_login?></span>
        <span>
          <span style="font-weight:600;color:var(--green)"><?=money((float)$cp->profit_amount)?></span>
          <?php if($cp->status==='credited'): ?>
            <span style="font-size:10px;color:#34d399;margin-left:4px">✓ credited</span>
          <?php else: ?>
            <span style="font-size:10px;color:var(--ora);margin-left:4px">pending</span>
          <?php endif; ?>
        </span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <!-- Pending RoboTrade investment requests -->
    <?php foreach($pendingRF as $pt): ?>
    <div style="background:rgba(244,63,94,.06);border:1px solid rgba(244,63,94,.2);border-radius:10px;padding:12px;margin-bottom:8px">
      <div style="display:flex;justify-content:space-between;align-items:center">
        <span style="font-size:13px;font-weight:600;color:var(--fg)"><?=money((float)$pt->amount)?> Deposit</span>
        <span style="font-size:11px;background:rgba(244,63,94,.15);color:#f43f5e;padding:2px 8px;border-radius:6px">Awaiting Approval</span>
      </div>
      <div style="font-size:12px;color:var(--fg3);margin-top:4px">Submitted <?=date('d M Y', strtotime($pt->created_at))?></div>
    </div>
    <?php endforeach; ?>
    <a href="invest.php?service=robofund" class="btn btn-primary" style="width:100%;justify-content:center;margin-top:4px;background:#f43f5e;border-color:#f43f5e"><i class="fa fa-robot"></i> Open RoboTrade Account</a>

  <?php endif; ?>
</div>
<?php endforeach; ?>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
