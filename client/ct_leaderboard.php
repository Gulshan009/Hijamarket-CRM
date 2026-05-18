<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$client = require_client();

$sort   = in_array($_GET['sort']??'',['return_total_pct','return_7d_pct','score','followers_count','aum_usd'])?$_GET['sort']:'return_total_pct';
$dir    = ($_GET['dir']??'desc')==='asc'?'asc':'desc';
$typeF  = in_array($_GET['type']??'',['copy_trading','mam','pamm'])?$_GET['type']:'';
$riskF  = isset($_GET['risk']) ? array_intersect(explode(',', $_GET['risk']), ['low','medium','high']) : [];
$search = trim($_GET['q']??'');
$page   = max(1,(int)($_GET['page']??1));
$perPage= 20;

// Build query
$where = ["m.is_public=1","m.is_verified=1","m.is_on_leaderboard=1","m.is_blocked=0"];
$params = [];
if ($typeF) { $where[] = "m.account_type=?"; $params[] = $typeF; }
if ($riskF) { $where[] = "m.risk_level IN ('".implode("','",array_map('addslashes',$riskF))."')"; }
if ($search) { $where[] = "(m.display_name LIKE ? OR m.nickname LIKE ? OR m.mt5_login LIKE ?)"; $s="%$search%"; $params=array_merge($params,[$s,$s,$s]); }
$whereStr = implode(' AND ',$where);

$total   = (int)dbVal("SELECT COUNT(*) FROM ct_master_profiles m WHERE $whereStr",$params);
$masters = dbRows("SELECT m.*,
    (SELECT COUNT(*) FROM ct_user_subscriptions s WHERE s.master_profile_id=m.id AND s.status='active') AS active_subs
    FROM ct_master_profiles m
    WHERE $whereStr
    ORDER BY m.$sort $dir, m.id ASC
    LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages = max(1,ceil($total/$perPage));

$plans = dbRows("SELECT master_profile_id, monthly_fee, perf_fee_pct, management_fee_pct, joining_fee FROM ct_service_plans WHERE is_default=1 AND is_active=1");
$plansByMaster = [];
foreach($plans as $p) $plansByMaster[$p->master_profile_id] = $p;

$pageTitle = 'Copy Trading Leaderboard'; $pageSection = 'ct_leaderboard';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-trophy"></i>Copy Trading Leaderboard</h1>
    <div class="breadcrumb">Discover top-performing master accounts and start copying</div>
  </div>
  <a href="copy_trading.php" class="btn btn-outline"><i class="fa-solid fa-list"></i> My Subscriptions</a>
</div>

<!-- Account Type Tabs -->
<div style="display:flex;gap:6px;margin-bottom:16px;flex-wrap:wrap">
  <?php foreach(['' => 'All','copy_trading'=>'Copy Trading','mam'=>'MAM','pamm'=>'PAMM'] as $k=>$l): ?>
  <a href="?type=<?= urlencode($k) ?>&sort=<?= e($sort) ?>&dir=<?= e($dir) ?>" class="btn btn-sm <?= $typeF===$k?'btn-primary':'btn-outline' ?>"><?= $l ?></a>
  <?php endforeach; ?>
  <div style="flex:1"></div>
  <!-- Search -->
  <form method="get" style="display:flex;gap:6px">
    <input type="hidden" name="type" value="<?= e($typeF) ?>">
    <input type="hidden" name="sort" value="<?= e($sort) ?>">
    <input type="hidden" name="dir" value="<?= e($dir) ?>">
    <input type="text" name="q" class="form-control" style="width:200px;height:36px;font-size:13px" placeholder="Search master…" value="<?= e($search) ?>">
    <button class="btn btn-sm btn-outline"><i class="fa-solid fa-search"></i></button>
    <?php if($search||$typeF||$riskF): ?><a href="ct_leaderboard.php" class="btn btn-sm btn-outline">Clear</a><?php endif; ?>
  </form>
</div>

<!-- Sort Controls -->
<div style="display:flex;gap:6px;margin-bottom:12px;align-items:center;flex-wrap:wrap">
  <span style="font-size:12px;color:var(--fg2);font-weight:600">Sort by:</span>
  <?php foreach(['return_total_pct'=>'Return (All)','return_7d_pct'=>'Return (7d)','score'=>'Score','followers_count'=>'Followers','aum_usd'=>'AUM'] as $sk=>$sl):
    $newDir = ($sort===$sk && $dir==='desc') ? 'asc' : 'desc';
    $icon = $sort===$sk ? ($dir==='desc'?'↓':'↑') : '';
  ?>
  <a href="?type=<?= e($typeF) ?>&sort=<?= $sk ?>&dir=<?= $newDir ?>&q=<?= urlencode($search) ?>" class="btn btn-sm <?= $sort===$sk?'btn-primary':'btn-outline' ?>"><?= $sl ?> <?= $icon ?></a>
  <?php endforeach; ?>
  <!-- Risk Filter -->
  <div style="margin-left:auto;display:flex;gap:6px;align-items:center">
    <span style="font-size:12px;color:var(--fg2)">Risk:</span>
    <?php foreach(['low'=>'Low','medium'=>'Med','high'=>'High'] as $rk=>$rl):
      $hasRisk = in_array($rk,$riskF);
      $newRisk = $hasRisk ? array_diff($riskF,[$rk]) : array_merge($riskF,[$rk]);
    ?>
    <a href="?type=<?= e($typeF) ?>&sort=<?= e($sort) ?>&dir=<?= e($dir) ?>&q=<?= urlencode($search) ?>&risk=<?= implode(',',$newRisk) ?>" class="btn btn-xs <?= $hasRisk?'btn-primary':'btn-outline' ?>"><?= $rl ?></a>
    <?php endforeach; ?>
  </div>
</div>

<?php if(!$masters): ?>
<div class="empty"><i class="fa-solid fa-trophy"></i><p>No master accounts match your filters.</p></div>
<?php else: ?>

<!-- Leaderboard Cards -->
<div style="display:flex;flex-direction:column;gap:10px">
<?php foreach($masters as $rank => $m):
  $plan = $plansByMaster[$m->id] ?? null;
  $returnPct = (float)$m->return_total_pct;
  $returnColor = $returnPct >= 0 ? 'var(--green)' : 'var(--red)';
  $return7d = (float)$m->return_7d_pct;
  $score = (int)$m->score;
  $riskColors = ['low'=>'badge-green','medium'=>'badge-orange','high'=>'badge-red'];
  $typeLabel = ['copy_trading'=>'Copy','mam'=>'MAM','pamm'=>'PAMM'][$m->account_type] ?? 'CT';
  $accountAge = (int)((time() - strtotime($m->created_at)) / 86400);
  // Activity: based on score freshness
  $activityColor = $m->stats_updated_at && strtotime($m->stats_updated_at) > time()-86400 ? '#22c55e' : ($m->stats_updated_at && strtotime($m->stats_updated_at) > time()-604800 ? '#f59e0b' : '#ef4444');
?>
<div style="background:var(--card-bg);border:1px solid var(--glass-bor);border-radius:12px;padding:16px 20px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;transition:.15s;cursor:pointer" onclick="location.href='ct_master_stats.php?id=<?= $m->id ?>'" onmouseenter="this.style.borderColor='var(--bor-acc)'" onmouseleave="this.style.borderColor='var(--glass-bor)'">

  <!-- Rank + Avatar -->
  <div style="display:flex;align-items:center;gap:12px;min-width:180px">
    <div style="font-size:20px;font-weight:800;color:var(--fg2);width:30px;text-align:right"><?= ($page-1)*$perPage + $rank + 1 ?></div>
    <div style="position:relative">
      <?php if($m->avatar_url||$m->profile_picture): ?>
      <img src="<?= e($m->avatar_url??$m->profile_picture) ?>" style="width:44px;height:44px;border-radius:50%;object-fit:cover;border:2px solid var(--bor-acc)">
      <?php else: ?>
      <div style="width:44px;height:44px;border-radius:50%;background:var(--acc-g);border:2px solid var(--bor-acc);display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;color:var(--acc)"><?= mb_strtoupper(mb_substr($m->display_name,0,1)) ?></div>
      <?php endif; ?>
      <div style="position:absolute;bottom:-2px;right:-2px;width:12px;height:12px;background:<?= $activityColor ?>;border-radius:50%;border:2px solid var(--card-bg)"></div>
    </div>
    <div>
      <div style="font-weight:700;font-size:14px"><?= e($m->nickname ?: $m->display_name) ?></div>
      <div style="font-size:11px;color:var(--fg2)"><?= e($m->display_name) ?> · #<?= $m->mt5_login ?></div>
    </div>
  </div>

  <!-- Type + Risk + Age -->
  <div style="display:flex;gap:6px;align-items:center;flex-shrink:0">
    <span class="badge badge-info" style="font-size:10px"><?= $typeLabel ?></span>
    <span class="badge <?= $riskColors[$m->risk_level??'low'] ?>" style="font-size:10px"><?= ucfirst($m->risk_level??'low') ?></span>
    <span style="font-size:11px;color:var(--fg2)"><?= $accountAge ?>d</span>
  </div>

  <!-- Return Total -->
  <div style="text-align:center;min-width:90px">
    <div style="font-size:20px;font-weight:800;color:<?= $returnColor ?>"><?= $returnPct>=0?'+':'' ?><?= number_format($returnPct,1) ?>%</div>
    <div style="font-size:11px;color:var(--fg2)">Return (All)</div>
  </div>

  <!-- Return 7d -->
  <div style="text-align:center;min-width:75px">
    <div style="font-size:15px;font-weight:600;color:<?= $return7d>=0?'var(--green)':'var(--red)' ?>"><?= $return7d>=0?'+':'' ?><?= number_format($return7d,1) ?>%</div>
    <div style="font-size:11px;color:var(--fg2)">7 days</div>
  </div>

  <!-- Score -->
  <div style="text-align:center;min-width:80px">
    <div style="font-size:15px;font-weight:700;color:<?= $score>=70?'var(--green)':($score>=40?'var(--ora)':'var(--red)') ?>"><?= $score ?>/100</div>
    <div style="height:4px;background:var(--bg2);border-radius:2px;margin-top:4px"><div style="width:<?= $score ?>%;height:100%;background:<?= $score>=70?'var(--green)':($score>=40?'var(--ora)':'var(--red)') ?>;border-radius:2px"></div></div>
    <div style="font-size:11px;color:var(--fg2);margin-top:2px">Score</div>
  </div>

  <!-- Max DD -->
  <div style="text-align:center;min-width:70px">
    <div style="font-size:14px;font-weight:600;color:var(--red)"><?= number_format($m->max_drawdown_pct,1) ?>%</div>
    <div style="font-size:11px;color:var(--fg2)">Max DD</div>
  </div>

  <!-- Followers + AUM -->
  <div style="text-align:center;min-width:70px">
    <div style="font-size:14px;font-weight:600"><?= number_format($m->followers_count) ?></div>
    <div style="font-size:11px;color:var(--fg2)">Followers</div>
  </div>
  <div style="text-align:center;min-width:90px">
    <div style="font-size:14px;font-weight:600"><?= money($m->aum_usd) ?></div>
    <div style="font-size:11px;color:var(--fg2)">AUM</div>
  </div>

  <!-- Fees + Min Deposit -->
  <div style="text-align:center;min-width:100px">
    <?php if($plan): ?>
    <div style="font-size:12px;color:var(--fg2)">
      <?php if($plan->perf_fee_pct > 0): ?><span><?= $plan->perf_fee_pct ?>% perf</span><br><?php endif; ?>
      <?php if($plan->monthly_fee > 0): ?><span><?= money($plan->monthly_fee) ?>/mo</span><br><?php endif; ?>
      <?php if(!$plan->perf_fee_pct && !$plan->monthly_fee): ?><span style="color:var(--green)">Free</span><?php endif; ?>
    </div>
    <?php else: ?><span style="font-size:12px;color:var(--green)">Free</span><?php endif; ?>
    <?php if($m->min_balance > 0): ?><div style="font-size:11px;color:var(--fg2)">Min <?= money($m->min_balance) ?></div><?php endif; ?>
  </div>

  <!-- Follow Button -->
  <div style="margin-left:auto">
    <?php if($m->subscription_code): ?>
    <a href="ct_master_stats.php?id=<?= $m->id ?>" class="btn btn-sm btn-outline" onclick="event.stopPropagation()"><i class="fa-solid fa-lock"></i> Private</a>
    <?php else: ?>
    <a href="ct_master_stats.php?id=<?= $m->id ?>" class="btn btn-sm btn-primary" onclick="event.stopPropagation()"><i class="fa-solid fa-eye"></i> View</a>
    <?php endif; ?>
  </div>

</div>
<?php endforeach; ?>
</div>

<!-- Pagination -->
<?php if($pages > 1): ?>
<div style="display:flex;justify-content:center;gap:5px;padding:20px 0">
  <?php for($p=1;$p<=$pages;$p++): ?>
  <a href="?type=<?= e($typeF) ?>&sort=<?= e($sort) ?>&dir=<?= e($dir) ?>&q=<?= urlencode($search) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p===$page?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
  <?php endfor; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
