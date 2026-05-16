<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Dashboard';
$pageSection = 'index';

// Fetch stats
$progress     = LevelAdvancementService::getProgress((int)$user->id);
$totalIncome  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND status IN ('pending','paid')", [(int)$user->id]);
$directIncome = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND type='direct' AND status IN ('pending','paid')", [(int)$user->id]);
$levelIncome  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND type='level' AND status IN ('pending','paid')", [(int)$user->id]);
$boostIncome  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND type='booster' AND status IN ('pending','paid')", [(int)$user->id]);
$matchIncome  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND type='matching' AND status IN ('pending','paid')", [(int)$user->id]);
$fdRefIncome  = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND type='fd_referral' AND status IN ('pending','paid')", [(int)$user->id]);
$cashbackEarned=(float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE user_id=? AND type='cashback' AND status IN ('pending','paid')", [(int)$user->id]);
$ctProfitCredited = (float)mlmVal("SELECT COALESCE(SUM(profit_amount),0) FROM mlm_ct_profits WHERE user_id=? AND status='credited'", [(int)$user->id]);
$ctIncomeCashback = $ctProfitCredited + $cashbackEarned;
$directRefs   = ReferralChainService::countDirectReferrals((int)$user->id);
$downlineIds  = ReferralChainService::getDownlineIds((int)$user->id);
$totalNetwork = count($downlineIds);
$networkInvested = empty($downlineIds)
    ? 0.0
    : (float)mlmVal(
        'SELECT COALESCE(SUM(total_invested),0) FROM mlm_users WHERE id IN ('.
        implode(',', array_map('intval', $downlineIds)).')'
      );
$activeInvest = mlmRows("SELECT t.*, p.name as pkg_name FROM mlm_transactions t
                          LEFT JOIN mlm_service_packages p ON p.id=t.package_id
                          WHERE t.user_id=? AND t.status IN ('completed','locked')
                          ORDER BY t.created_at DESC LIMIT 10", [(int)$user->id]);
$recentComm   = mlmRows("SELECT c.*, u.first_name, u.last_name FROM mlm_commissions c
                          LEFT JOIN mlm_users u ON u.id=c.source_user_id
                          WHERE c.user_id=? ORDER BY c.created_at DESC LIMIT 8", [(int)$user->id]);

$isNewUser = ((float)$user->total_invested == 0 && $totalIncome == 0);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1>Welcome back, <?=e($user->first_name)?>! 👋</h1>
    <p>Your MLM dashboard — Level <?=(int)$user->current_level?> Member</p>
  </div>
  <a href="<?=MLM_USER_URL?>/invest.php" class="btn btn-primary">
    <i class="fa fa-plus"></i> New Investment
  </a>
</div>

<?php if ($isNewUser): ?>
<!-- Onboarding card for new users -->
<div class="card" style="margin-bottom:20px;border-color:rgba(108,140,255,.35);background:linear-gradient(135deg,rgba(108,140,255,.07),rgba(52,211,153,.05))">
  <div style="display:flex;align-items:flex-start;gap:14px;flex-wrap:wrap">
    <div style="width:44px;height:44px;background:rgba(108,140,255,.15);border-radius:12px;display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="fa fa-rocket" style="color:var(--acc);font-size:20px"></i>
    </div>
    <div style="flex:1;min-width:220px">
      <h3 style="font-size:15px;font-weight:700;margin-bottom:4px">Welcome to Auro Network! Get started in 3 steps.</h3>
      <p style="font-size:13px;color:var(--fg2);margin-bottom:14px">Complete these steps to start earning commissions and growing your network.</p>
      <div style="display:flex;flex-direction:column;gap:10px">
        <div style="display:flex;align-items:center;gap:10px">
          <div style="width:24px;height:24px;background:rgba(52,211,153,.15);border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0">
            <span style="font-size:11px;font-weight:700;color:var(--green)">1</span>
          </div>
          <span style="font-size:13px;color:var(--fg2)">Make your first investment — <a href="<?=MLM_USER_URL?>/services.php" style="color:var(--acc)">Browse Services →</a></span>
        </div>
        <div style="display:flex;align-items:center;gap:10px">
          <div style="width:24px;height:24px;background:rgba(108,140,255,.12);border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0">
            <span style="font-size:11px;font-weight:700;color:var(--acc)">2</span>
          </div>
          <span style="font-size:13px;color:var(--fg2)">Share your referral link and invite friends to earn Direct Income</span>
        </div>
        <div style="display:flex;align-items:center;gap:10px">
          <div style="width:24px;height:24px;background:rgba(245,158,11,.12);border-radius:50%;display:flex;align-items:center;justify-content:center;flex-shrink:0">
            <span style="font-size:11px;font-weight:700;color:#f59e0b">3</span>
          </div>
          <span style="font-size:13px;color:var(--fg2)">Build your team to Level 1 — need <?=(int)(LevelAdvancementService::getProgress((int)$user->id)['refs_needed']??1)?> direct referral(s) + business volume</span>
        </div>
      </div>
    </div>
    <a href="<?=MLM_USER_URL?>/services.php" class="btn btn-primary" style="align-self:flex-start;white-space:nowrap">
      <i class="fa fa-plus"></i> Make First Investment
    </a>
  </div>
</div>
<?php endif; ?>

<!-- Key Stats -->
<div class="stat-grid">
  <div class="stat-card accent">
    <div class="label"><i class="fa fa-trophy"></i> Ongoing Level</div>
    <div class="value">Level <?=(int)$user->current_level?></div>
    <div class="sub">of <?=MLM_MAX_LEVELS?> max</div>
  </div>
  <div class="stat-card green">
    <div class="label"><i class="fa fa-coins"></i> My Total Investment</div>
    <div class="value"><?=money((float)$user->total_invested)?></div>
    <div class="sub">Across all services</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-globe"></i> Total Network Investment</div>
    <div class="value"><?=money($networkInvested)?></div>
    <div class="sub"><?=$totalNetwork?> member<?=$totalNetwork!=1?'s':''?> total team</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-users"></i> My Direct Referral</div>
    <div class="value"><?=$directRefs?></div>
    <div class="sub">Direct members</div>
  </div>
  <div class="stat-card" style="border-color:rgba(108,140,255,.3)">
    <div class="label"><i class="fa fa-handshake"></i> Direct Business Income</div>
    <div class="value" style="color:#6c8cff"><?=money($directIncome)?></div>
    <div class="sub">Direct referral commissions</div>
  </div>
  <div class="stat-card" style="border-color:rgba(52,211,153,.3)">
    <div class="label"><i class="fa fa-layer-group"></i> Total Level Income</div>
    <div class="value" style="color:#34d399"><?=money($levelIncome)?></div>
    <div class="sub">Multi-level commissions</div>
  </div>
  <div class="stat-card" style="border-color:rgba(245,158,11,.3)">
    <div class="label"><i class="fa fa-rocket"></i> Booster Income</div>
    <div class="value" style="color:#f59e0b"><?=money($boostIncome)?></div>
    <div class="sub">Current booster earnings</div>
  </div>
  <div class="stat-card" style="border-color:rgba(168,85,247,.3)">
    <div class="label"><i class="fa fa-compress-arrows-alt"></i> Matching Income</div>
    <div class="value" style="color:#a855f7"><?=money($matchIncome)?></div>
    <div class="sub">Binary matching bonus</div>
  </div>
  <div class="stat-card" style="border-color:rgba(251,191,36,.3)">
    <div class="label"><i class="fa fa-piggy-bank"></i> FD Referral Income</div>
    <div class="value" style="color:#fbbf24"><?=money($fdRefIncome)?></div>
    <div class="sub">Fixed deposit referral bonus</div>
  </div>
  <div class="stat-card" style="border-color:rgba(56,189,248,.3)">
    <div class="label"><i class="fa fa-undo"></i> Cashback Income</div>
    <div class="value" style="color:#38bdf8"><?=money($cashbackEarned)?></div>
    <div class="sub">Monthly cashback earnings</div>
  </div>
  <div class="stat-card" style="border-color:rgba(59,130,246,.3)">
    <div class="label"><i class="fa fa-chart-line"></i> Copy Trading Income + Cashback</div>
    <div class="value" style="color:#3b82f6"><?=money($ctIncomeCashback)?></div>
    <div class="sub">CT profit credited + cashback</div>
  </div>
  <div class="stat-card green">
    <div class="label"><i class="fa fa-chart-bar"></i> Total Generated Income</div>
    <div class="value"><?=money($totalIncome)?></div>
    <div class="sub">All income types combined</div>
  </div>
  <div class="stat-card" style="border-color:rgba(245,158,11,.3);background:rgba(245,158,11,.04)">
    <div class="label"><i class="fa fa-wallet"></i> Level Income Withdrawal</div>
    <div class="value" style="color:var(--ora)"><?=money((float)$user->withdrawal_wallet)?></div>
    <div class="sub"><a href="<?=MLM_USER_URL?>/withdrawals.php" style="color:var(--ora);font-size:11px">Withdraw →</a></div>
  </div>
  <div class="stat-card accent" style="grid-column:span 2">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <div class="label"><i class="fa fa-wallet"></i> Commission Balance</div>
        <div class="value"><?=money((float)$user->wallet_balance)?></div>
        <div class="sub">Direct · Level · Booster · Matching · FD · Cashback</div>
      </div>
      <a href="<?=MLM_USER_URL?>/withdrawals.php?type=commission" class="btn btn-sm" style="background:var(--acc);color:#fff;margin-top:6px;white-space:nowrap">
        <i class="fa fa-upload"></i> Withdraw
      </a>
    </div>
    <?php if($totalIncome > 0): ?>
    <div style="margin-top:12px;display:flex;flex-wrap:wrap;gap:8px 16px;font-size:11px">
      <?php if($directIncome>0):?><span style="color:var(--fg2)">Direct: <b style="color:var(--fg)"><?=money($directIncome)?></b></span><?php endif;?>
      <?php if($levelIncome>0):?><span style="color:var(--fg2)">Level: <b style="color:var(--fg)"><?=money($levelIncome)?></b></span><?php endif;?>
      <?php if($boostIncome>0):?><span style="color:var(--fg2)">Booster: <b style="color:var(--fg)"><?=money($boostIncome)?></b></span><?php endif;?>
      <?php if($matchIncome>0):?><span style="color:var(--fg2)">Matching: <b style="color:var(--fg)"><?=money($matchIncome)?></b></span><?php endif;?>
      <?php if($fdRefIncome>0):?><span style="color:var(--fg2)">FD Ref: <b style="color:var(--fg)"><?=money($fdRefIncome)?></b></span><?php endif;?>
      <?php if($cashbackEarned>0):?><span style="color:var(--fg2)">Cashback: <b style="color:var(--fg)"><?=money($cashbackEarned)?></b></span><?php endif;?>
    </div>
    <?php endif;?>
  </div>
</div>

<!-- Level Progress -->
<?php if(!($progress['at_max']??false)): ?>
<div class="card" style="margin-bottom:20px">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px">
    <div>
      <h3 style="font-size:15px;font-weight:600">Level Progress</h3>
      <p style="font-size:13px;color:var(--fg2)">Progress toward Level <?=(int)($progress['next_level']??0)?></p>
    </div>
    <span class="badge badge-<?=($progress['eligible']??false)?'green':'orange'?>">
      <?=($progress['eligible']??false)?'Eligible for Promotion':'In Progress'?>
    </span>
  </div>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,200px),1fr));gap:16px">
    <div>
      <div style="display:flex;justify-content:space-between;margin-bottom:5px;font-size:12px">
        <span style="color:var(--fg2)">Direct Referrals</span>
        <span style="color:<?=($progress['refs_done']??false)?'var(--green)':'var(--fg)?>'?>">
          <?=(int)($progress['direct_refs']??0)?> / <?=(int)($progress['refs_needed']??0)?>
          <?=($progress['refs_done']??false)?'✓':''?>
        </span>
      </div>
      <div style="height:8px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden">
        <div style="height:100%;width:<?=(float)($progress['refs_pct']??0)?>%;background:<?=($progress['refs_done']??false)?'var(--green)':'var(--acc)'?>;border-radius:10px;transition:.4s"></div>
      </div>
    </div>
    <div>
      <div style="display:flex;justify-content:space-between;margin-bottom:5px;font-size:12px">
        <span style="color:var(--fg2)">Business Volume</span>
        <span style="color:<?=($progress['vol_done']??false)?'var(--green)':'var(--fg)?>'?>">
          <?=money((float)($progress['biz_volume']??0))?> / <?=money((float)($progress['vol_needed']??0))?>
          <?=($progress['vol_done']??false)?'✓':''?>
        </span>
      </div>
      <div style="height:8px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden">
        <div style="height:100%;width:<?=(float)($progress['vol_pct']??0)?>%;background:<?=($progress['vol_done']??false)?'var(--green)':'var(--acc)'?>;border-radius:10px;transition:.4s"></div>
      </div>
    </div>
  </div>
  <?php if($progress['eligible']??false): ?>
  <p style="margin-top:12px;font-size:13px;color:var(--green)"><i class="fa fa-check-circle"></i> You meet the criteria! Promotion will be applied automatically by the system.</p>
  <?php endif; ?>
</div>
<?php else: ?>
<div class="card" style="margin-bottom:20px;border-color:var(--bor-acc)">
  <p style="color:var(--acc);font-weight:600"><i class="fa fa-trophy"></i> Congratulations! You have reached the maximum Level <?=MLM_MAX_LEVELS?>!</p>
</div>
<?php endif; ?>

<!-- Income Breakdown & Active Investments -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:20px;margin-bottom:20px">

  <!-- Income Breakdown -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:16px"><i class="fa fa-chart-pie" style="color:var(--acc)"></i> Income Breakdown</h3>
    <?php
    $types = [
      ['direct',     'Direct Business Income',  $directIncome,   '#6c8cff'],
      ['level',      'Total Level Income',       $levelIncome,    '#34d399'],
      ['booster',    'Booster Income',           $boostIncome,    '#f59e0b'],
      ['matching',   'Matching Income',          $matchIncome,    '#a855f7'],
      ['fd_referral','FD Referral Income',       $fdRefIncome,    '#fbbf24'],
      ['cashback',   'Cashback',                 $cashbackEarned, '#38bdf8'],
    ];
    $grandTotal = max(0.01, $totalIncome);
    foreach($types as [$type,$label,$val,$color]):
      $pct = round($val / $grandTotal * 100, 1);
    ?>
    <div style="margin-bottom:12px">
      <div style="display:flex;justify-content:space-between;font-size:13px;margin-bottom:4px">
        <span style="color:var(--fg2)"><?=e($label)?></span>
        <span style="font-weight:600"><?=money($val)?> <span style="color:var(--fg3);font-size:11px">(<?=$pct?>%)</span></span>
      </div>
      <div style="height:5px;background:rgba(255,255,255,.06);border-radius:10px;overflow:hidden">
        <div style="height:100%;width:<?=$pct?>%;background:<?=$color?>;border-radius:10px"></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Referral box -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:12px"><i class="fa fa-link" style="color:var(--acc)"></i> Your Referral Link</h3>
    <div style="background:rgba(255,255,255,.04);border:1px solid var(--bor);border-radius:10px;padding:10px 14px;font-size:13px;word-break:break-all;color:var(--acc);margin-bottom:10px">
      <?php $refLink = (isset($_SERVER['HTTP_HOST'])?('http'.((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'s':'').'://'.$_SERVER['HTTP_HOST']):'').MLM_USER_URL.'/register.php?ref='.e($user->referral_code); ?>
      <?=e($refLink)?>
    </div>
    <button onclick="navigator.clipboard.writeText('<?=addslashes($refLink)?>').then(()=>alert('Copied!'))" class="btn btn-primary btn-sm">
      <i class="fa fa-copy"></i> Copy Link
    </button>
    <div style="margin-top:16px;display:grid;grid-template-columns:1fr 1fr;gap:10px">
      <div style="text-align:center;background:rgba(255,255,255,.04);border-radius:10px;padding:12px">
        <div style="font-size:20px;font-weight:700;color:var(--acc)"><?=$directRefs?></div>
        <div style="font-size:11px;color:var(--fg2)">Direct Refs</div>
      </div>
      <div style="text-align:center;background:rgba(255,255,255,.04);border-radius:10px;padding:12px">
        <div style="font-size:20px;font-weight:700;color:var(--green)"><?=$totalNetwork?></div>
        <div style="font-size:11px;color:var(--fg2)">Total Network</div>
      </div>
    </div>
  </div>
</div>

<!-- Active Investments -->
<?php if($activeInvest): ?>
<div class="tbl-wrap" style="margin-bottom:20px">
  <div class="tbl-head">
    <h3><i class="fa fa-coins"></i> Active Investments</h3>
    <a href="<?=MLM_USER_URL?>/my_investments.php" class="btn btn-sm btn-primary"><i class="fa fa-eye"></i> View All</a>
  </div>
  <table>
    <thead><tr><th>Service</th><th>Amount</th><th>Cashback Paid</th><th>Remaining Cap</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($activeInvest as $inv): ?>
    <tr>
      <td><span class="badge badge-info"><?=e(ucwords(str_replace('_',' ',$inv->service_type)))?></span>
          <?=e($inv->pkg_name??'')?></td>
      <td><?=money((float)$inv->amount)?></td>
      <td><?=money((float)$inv->total_cashback_paid)?></td>
      <td><?=money(max(0,(float)$inv->amount-(float)$inv->total_cashback_paid))?></td>
      <td><?=badge($inv->status)?></td>
      <td style="color:var(--fg2)"><?=date('d M Y',strtotime($inv->created_at))?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- Recent Commissions -->
<?php if($recentComm): ?>
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3><i class="fa fa-chart-bar"></i> Recent Commissions</h3>
    <a href="<?=MLM_USER_URL?>/commissions.php" class="btn btn-sm btn-primary"><i class="fa fa-eye"></i> View All</a>
  </div>
  <table>
    <thead><tr><th>Type</th><th>Amount</th><th>From</th><th>Status</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($recentComm as $c): ?>
    <tr>
      <td>
        <?php $colors=['direct'=>'badge-info','level'=>'badge-green','booster'=>'badge-orange','matching'=>'badge-secondary','cashback'=>'badge-info']; ?>
        <span class="badge <?=($colors[$c->type]??'badge-secondary')?>"><?=e(ucfirst($c->type))?></span>
      </td>
      <td style="color:var(--green);font-weight:600"><?=money((float)$c->amount)?></td>
      <td style="color:var(--fg2)"><?=$c->first_name?e($c->first_name.' '.($c->last_name??'')):'—'?></td>
      <td><?=badge($c->status)?></td>
      <td style="color:var(--fg2)"><?=ago($c->created_at)?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
