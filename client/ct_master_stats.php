<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$client = require_client();

$masterId = (int)($_GET['id']??0);
if (!$masterId) { header('Location: ct_leaderboard.php'); exit; }

$master = dbRow("SELECT * FROM ct_master_profiles WHERE id=? AND is_public=1",[$masterId]);
if (!$master) { header('Location: ct_leaderboard.php'); exit; }

$msg = $msgType = '';

// Handle subscribe POST
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    if ($act==='subscribe') {
        $followerLogin = (int)($_POST['follower_login']??0);
        $followerPwd   = trim($_POST['follower_pwd']??'');
        $planId        = (int)($_POST['plan_id']??0) ?: null;
        $promoCode     = trim($_POST['promo_code']??'');
        $allocMethod   = $_POST['allocation_method']??'prop_equity_ratio';
        $riskRatio     = max(0.01, min(10, (float)($_POST['risk_ratio']??1.0)));

        if (!$followerLogin) { $msg='Please select your MT5 investment account.'; $msgType='danger'; }
        else {
            // Check subscription_code if master is private
            if ($master->subscription_code && trim($_POST['sub_code']??'') !== $master->subscription_code) {
                $msg='Invalid subscription code.'; $msgType='danger';
            } else {
                // Check promo code if provided
                $promoData = null;
                if ($promoCode) {
                    $promoData = dbRow("SELECT * FROM ct_promo_codes WHERE code=? AND master_profile_id=? AND is_active=1",[$promoCode,$masterId]);
                    if (!$promoData) { $msg='Invalid or expired promo code.'; $msgType='danger'; goto RENDER; }
                    if ($promoData->max_uses && $promoData->usage_count >= $promoData->max_uses) { $msg='Promo code usage limit reached.'; $msgType='danger'; goto RENDER; }
                    if ($promoData->expires_at && strtotime($promoData->expires_at) < time()) { $msg='Promo code has expired.'; $msgType='danger'; goto RENDER; }
                    $planId = $promoData->fee_plan_id ?: $planId;
                }

                // Check existing subscription
                $existingSub = dbRow("SELECT id FROM ct_user_subscriptions WHERE client_id=? AND master_profile_id=? AND status IN ('active','pending')",[$client->id,$masterId]);
                if ($existingSub) { $msg='You already have an active subscription to this master.'; $msgType='warning'; goto RENDER; }

                // Create subscription
                $subId = dbExec("INSERT INTO ct_user_subscriptions (client_id,master_profile_id,plan_id,fee_plan_id,follower_mt5_login,allocation_method,risk_ratio,status,requested_at)
                    VALUES (?,?,?,?,?,?,?,'pending',NOW())",
                    [$client->id,$masterId,$planId,$planId,$followerLogin,$allocMethod,$riskRatio]);

                // Increment promo usage
                if ($promoData) dbAffect("UPDATE ct_promo_codes SET usage_count=usage_count+1 WHERE id=?",[$promoData->id]);

                notify('client',$client->id,'Subscription Requested','Your copy trading subscription to '.($master->display_name).' has been submitted and is pending activation.');
                $msg='Subscription submitted! It will be activated shortly.'; $msgType='success';
            }
        }
    }
}

RENDER:
// Get fee plans for this master
$feePlans = dbRows("SELECT * FROM ct_service_plans WHERE (master_profile_id=? OR master_profile_id IS NULL) AND is_active=1 ORDER BY is_default DESC, plan_name ASC",[$masterId]);
$defaultPlan = null;
foreach($feePlans as $p) { if($p->is_default) { $defaultPlan=$p; break; } }
if(!$defaultPlan && $feePlans) $defaultPlan = $feePlans[0];

// Client accounts
$clientAccounts = getClientAccounts($client->id);

// Existing subscription
$mySub = dbRow("SELECT * FROM ct_user_subscriptions WHERE client_id=? AND master_profile_id=? AND status IN ('active','paused','pending') LIMIT 1",[$client->id,$masterId]);

// Recent subscribers count
$followersCt = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE master_profile_id=? AND status='active'",[$masterId]);

// Activity indicator
$accountAgeDays = (int)((time() - strtotime($master->created_at)) / 86400);
$riskColors = ['low'=>'#22c55e','medium'=>'#f59e0b','high'=>'#ef4444'];
$riskColor = $riskColors[$master->risk_level??'low'];

$pageTitle = e($master->display_name).' — Statistics'; $pageSection = 'ct_leaderboard';
ob_start(); ?>

<!-- Back link -->
<div style="margin-bottom:12px"><a href="ct_leaderboard.php" style="color:var(--fg2);font-size:13px"><i class="fa-solid fa-arrow-left"></i> Back to Leaderboard</a></div>

<!-- Master Header Card -->
<div class="card" style="margin-bottom:16px">
  <div style="padding:20px 24px;display:flex;gap:20px;align-items:flex-start;flex-wrap:wrap">
    <!-- Avatar -->
    <div style="position:relative">
      <?php if($master->avatar_url||$master->profile_picture): ?>
      <img src="<?= e($master->avatar_url??$master->profile_picture) ?>" style="width:72px;height:72px;border-radius:50%;object-fit:cover;border:3px solid var(--bor-acc)">
      <?php else: ?>
      <div style="width:72px;height:72px;border-radius:50%;background:var(--acc-g);border:3px solid var(--bor-acc);display:flex;align-items:center;justify-content:center;font-size:28px;font-weight:800;color:var(--acc)"><?= mb_strtoupper(mb_substr($master->display_name,0,1)) ?></div>
      <?php endif; ?>
    </div>
    <!-- Info -->
    <div style="flex:1;min-width:200px">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px">
        <h2 style="margin:0;font-size:20px"><?= e($master->nickname ?: $master->display_name) ?></h2>
        <?php if($master->is_verified): ?><span class="badge badge-green" style="font-size:11px"><i class="fa-solid fa-shield-check"></i> Verified</span><?php endif; ?>
        <span class="badge badge-info" style="font-size:11px"><?= ucwords(str_replace('_',' ',$master->account_type)) ?></span>
        <span style="background:<?= $riskColor ?>22;color:<?= $riskColor ?>;border:1px solid <?= $riskColor ?>44;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600"><?= ucfirst($master->risk_level??'low') ?> Risk</span>
      </div>
      <div style="font-size:13px;color:var(--fg2);margin-bottom:4px">MT5 #<?= $master->mt5_login ?> · Active <?= $accountAgeDays ?> days · <?= $followersCt ?> followers</div>
      <?php if($master->bio): ?><div style="font-size:13px;color:var(--fg2);line-height:1.5"><?= e(mb_strimwidth($master->bio,0,200,'…')) ?></div><?php endif; ?>
    </div>
    <!-- Score circle -->
    <div style="text-align:center;min-width:80px">
      <div style="width:70px;height:70px;border-radius:50%;border:4px solid <?= $master->score>=70?'var(--green)':($master->score>=40?'var(--ora)':'var(--red)') ?>;display:flex;align-items:center;justify-content:center;flex-direction:column;margin:0 auto">
        <div style="font-size:20px;font-weight:800;color:<?= $master->score>=70?'var(--green)':($master->score>=40?'var(--ora)':'var(--red)') ?>"><?= (int)$master->score ?></div>
      </div>
      <div style="font-size:11px;color:var(--fg2);margin-top:4px">Score</div>
    </div>
  </div>
</div>

<!-- Stats Grid -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr));margin-bottom:16px">
  <?php
  $rPct = (float)$master->return_total_pct;
  $r7 = (float)$master->return_7d_pct;
  ?>
  <div class="stat-card <?= $rPct>=0?'green':'red' ?>"><div class="val"><?= $rPct>=0?'+':'' ?><?= number_format($rPct,1) ?>%</div><div class="lbl">Return (All)</div></div>
  <div class="stat-card <?= $r7>=0?'green':'red' ?>"><div class="val"><?= $r7>=0?'+':'' ?><?= number_format($r7,1) ?>%</div><div class="lbl">Return (7d)</div></div>
  <div class="stat-card red"><div class="val"><?= number_format($master->max_drawdown_pct,1) ?>%</div><div class="lbl">Max Drawdown</div></div>
  <div class="stat-card"><div class="val"><?= number_format($master->profit_factor,2) ?>x</div><div class="lbl">Profit Factor</div></div>
  <div class="stat-card"><div class="val"><?= number_format($master->win_rate_pct,0) ?>%</div><div class="lbl">Win Rate</div></div>
  <div class="stat-card purple"><div class="val"><?= number_format($master->aum_usd,0,'.',',') ?></div><div class="lbl">AUM ($)</div></div>
  <div class="stat-card"><div class="val"><?= $master->total_trades_90d ?></div><div class="lbl">Trades (90d)</div></div>
  <div class="stat-card"><div class="val"><?= $master->active_weeks ?>w</div><div class="lbl">Active Weeks</div></div>
</div>

<div class="grid-2">

<!-- Return Chart -->
<div class="card">
  <div class="card-header"><h3><i class="fa-solid fa-chart-line"></i>Performance Chart</h3>
    <div style="display:flex;gap:6px">
      <?php foreach(['7d','30d','90d','all'] as $tp): ?>
      <button onclick="loadChart('<?= $tp ?>')" class="btn btn-xs btn-outline chart-period-btn" id="btn-<?= $tp ?>"><?= strtoupper($tp) ?></button>
      <?php endforeach; ?>
    </div>
  </div>
  <div style="padding:16px;position:relative;height:240px"><canvas id="returnChart"></canvas></div>
</div>

<!-- Fee Plan -->
<div class="card">
  <div class="card-header"><h3><i class="fa-solid fa-percent"></i>Fee Structure</h3></div>
  <div style="padding:16px 18px">
  <?php if($defaultPlan): ?>
    <?php $fees = [
      ['Performance Fee','perf_fee_pct','%'],
      ['Profit Fee','profit_fee_pct','%'],
      ['Management Fee','management_fee_pct','%/yr'],
      ['Monthly Fee','monthly_fee','$/mo'],
      ['Trade Fee','trade_fee_per_lot','$/lot'],
      ['Joining Fee','joining_fee','$ once'],
    ]; ?>
    <?php $hasFee=false; foreach($fees as $f): if(($defaultPlan->{$f[1]}??0)>0): $hasFee=true; ?>
    <div style="display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--bor)">
      <span style="font-size:13px;color:var(--fg2)"><?= $f[0] ?></span>
      <strong style="font-size:13px"><?= number_format($defaultPlan->{$f[1]},2) ?><?= $f[2] ?></strong>
    </div>
    <?php endif; endforeach; ?>
    <?php if(!$hasFee): ?><div style="text-align:center;padding:16px;color:var(--green);font-weight:600"><i class="fa-solid fa-circle-check"></i> No fees — Free to copy</div><?php endif; ?>
    <?php if($master->min_balance > 0): ?>
    <div style="display:flex;justify-content:space-between;padding:8px 0">
      <span style="font-size:13px;color:var(--fg2)">Min. Investment</span>
      <strong style="font-size:13px"><?= money($master->min_balance) ?></strong>
    </div>
    <?php endif; ?>
  <?php else: ?><div style="text-align:center;padding:20px;color:var(--fg2)">No fee plan configured</div><?php endif; ?>
  </div>
</div>

</div><!-- /grid-2 -->

<!-- Subscribe / Manage Section -->
<div class="card" style="margin-top:16px">
  <div class="card-header"><h3><i class="fa-solid fa-link"></i><?= $mySub ? 'Your Subscription' : 'Start Copying' ?></h3></div>
  <div style="padding:18px">

  <?php if($msg): ?><div class="alert alert-<?= $msgType ?>" style="margin-bottom:14px"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

  <?php if($mySub): ?>
    <!-- Already subscribed -->
    <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
      <div><?= badge($mySub->status) ?></div>
      <div style="font-size:13px;color:var(--fg2)">Subscribed since <?= date('d M Y',strtotime($mySub->created_at)) ?></div>
      <div style="font-size:13px;color:var(--fg2)">Allocation: <?= ucwords(str_replace('_',' ',$mySub->allocation_method??'prop_equity_ratio')) ?> · Ratio: <?= $mySub->risk_ratio ?></div>
      <div style="margin-left:auto;display:flex;gap:8px">
        <a href="copy_trading.php" class="btn btn-sm btn-primary">Manage Subscription</a>
      </div>
    </div>
  <?php elseif(!$clientAccounts): ?>
    <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i> You need a linked MT5 trading account to start copying. <a href="trading_accounts.php" style="color:var(--acc)">Set up an account →</a></div>
  <?php else: ?>

    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="subscribe">
      <div class="grid-2" style="gap:14px">
        <div class="form-group">
          <label class="form-label">Investment Account (MT5)</label>
          <select name="follower_login" class="form-control" required>
            <option value="">— Select account —</option>
            <?php foreach($clientAccounts as $acc): ?>
            <option value="<?= $acc->mt5_login ?>">#<?= $acc->mt5_login ?> <?= $acc->is_primary?'(Primary)':'' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Allocation Method</label>
          <select name="allocation_method" class="form-control">
            <option value="prop_equity_ratio">Proportional to Equity × Ratio (default)</option>
            <option value="prop_balance_ratio">Proportional to Balance × Ratio</option>
            <option value="prop_equity">Proportional to Equity</option>
            <option value="prop_balance">Proportional to Balance</option>
            <option value="fixed_lot">Fixed Lot</option>
            <option value="ratio_multiplier">Ratio Multiplier</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Risk Ratio <small style="color:var(--fg2)">(0.1–5.0, default 1.0)</small></label>
          <input type="number" name="risk_ratio" class="form-control" min="0.1" max="5" step="0.1" value="1.0">
        </div>
        <?php if(count($feePlans)>1): ?>
        <div class="form-group">
          <label class="form-label">Fee Plan</label>
          <select name="plan_id" class="form-control">
            <?php foreach($feePlans as $fp): ?>
            <option value="<?= $fp->id ?>" <?= $fp->is_default?'selected':'' ?>><?= e($fp->plan_name) ?> <?= $fp->is_default?'(Default)':'' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="form-group">
          <label class="form-label">Promo Code <small style="color:var(--fg2)">(optional)</small></label>
          <input type="text" name="promo_code" class="form-control" placeholder="Enter promo code if you have one">
        </div>
        <?php if($master->subscription_code): ?>
        <div class="form-group">
          <label class="form-label"><i class="fa-solid fa-lock" style="color:var(--ora)"></i> Subscription Code <small style="color:var(--red)">Required</small></label>
          <input type="text" name="sub_code" class="form-control" placeholder="Enter access code" required>
        </div>
        <?php endif; ?>
      </div>
      <div style="margin-top:4px">
        <?php if($defaultPlan && ($defaultPlan->joining_fee > 0)): ?>
        <div class="alert" style="margin-bottom:12px;font-size:13px"><i class="fa-solid fa-circle-info"></i> A one-time joining fee of <strong><?= money($defaultPlan->joining_fee) ?></strong> applies upon activation.</div>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary" style="min-width:200px"><i class="fa-solid fa-link"></i> Start Copying <?= e($master->display_name) ?></button>
      </div>
    </form>

  <?php endif; ?>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.0/chart.umd.min.js"></script>
<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
var masterLogin = <?= (int)$master->mt5_login ?>;
var chartInstance = null;

function loadChart(period) {
  document.querySelectorAll('.chart-period-btn').forEach(b=>b.classList.remove('btn-primary'));
  const btn = document.getElementById('btn-'+period);
  if(btn) btn.classList.add('btn-primary');

  fetch('ajax_ct_chart.php?mt5='+masterLogin+'&period='+period)
    .then(r=>r.json())
    .then(data=>{
      const ctx = document.getElementById('returnChart').getContext('2d');
      if(chartInstance) chartInstance.destroy();
      chartInstance = new Chart(ctx, {
        type: 'line',
        data: {
          labels: data.labels || [],
          datasets:[{
            label: 'Equity',
            data: data.values || [],
            borderColor: '#6c8cff',
            backgroundColor: 'rgba(108,140,255,.08)',
            borderWidth: 2,
            pointRadius: 0,
            tension: 0.3,
            fill: true
          }]
        },
        options: {
          responsive: true, maintainAspectRatio: false,
          plugins: { legend: { display: false } },
          scales: {
            x: { ticks: { color: '#9ca3af', maxTicksLimit: 6 }, grid: { color: 'rgba(255,255,255,.05)' } },
            y: { ticks: { color: '#9ca3af', callback: v=>'$'+Number(v).toLocaleString() }, grid: { color: 'rgba(255,255,255,.05)' } }
          }
        }
      });
    })
    .catch(()=>{
      const ctx = document.getElementById('returnChart').getContext('2d');
      if(chartInstance) chartInstance.destroy();
      // Placeholder chart with demo data
      const labels = Array.from({length:30},(_,i)=>{const d=new Date();d.setDate(d.getDate()-29+i);return d.toLocaleDateString('en',{month:'short',day:'numeric'});});
      const base = 10000;
      const values = labels.map((_,i)=>base*(1+<?= ($master->return_total_pct??0)/100 ?>*(i/29)));
      chartInstance = new Chart(ctx,{type:'line',data:{labels,datasets:[{label:'Equity (estimated)',data:values,borderColor:'#6c8cff',backgroundColor:'rgba(108,140,255,.08)',borderWidth:2,pointRadius:0,tension:0.3,fill:true}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{ticks:{color:'#9ca3af',maxTicksLimit:6},grid:{color:'rgba(255,255,255,.05)'}},y:{ticks:{color:'#9ca3af',callback:v=>'$'+Number(v).toLocaleString()},grid:{color:'rgba(255,255,255,.05)'}}}}});
    });
}
loadChart('all');
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
