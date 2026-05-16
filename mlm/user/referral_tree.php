<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'My Network';
$pageSection = 'referral_tree';

// ── CSV export of my direct referrals ─────────────────────────────────────────
if (isset($_GET['export_csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="my_network_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, ['Network Level','Name','Email','Level','Joined','Invested','Their Refs','You Earned']);
    $maxLevels = defined('MLM_MAX_LEVELS') ? (int)MLM_MAX_LEVELS : 20;
    // BFS up to max levels deep
    $frontier = [(int)$user->id];
    $depth = 0;
    while (!empty($frontier) && $depth < $maxLevels) {
        $depth++;
        $placeholders = implode(',', array_fill(0, count($frontier), '?'));
        $children = mlmRows(
            "SELECT u.id, CONCAT(u.first_name,' ',u.last_name) AS name, u.email, u.current_level, u.created_at,
             (SELECT COUNT(*) FROM mlm_users WHERE referrer_id=u.id) AS their_refs,
             (SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE user_id=u.id AND status IN ('completed','locked','matured')) AS invested
             FROM mlm_users u WHERE u.referrer_id IN ($placeholders) ORDER BY u.created_at",
            $frontier
        );
        $nextFrontier = [];
        foreach ($children as $c) {
            $earned = (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE source_user_id=? AND user_id=? AND status='paid'", [(int)$c->id, (int)$user->id]);
            fputcsv($out, ['Level '.$depth, $c->name, $c->email, 'L'.(int)$c->current_level, date('d M Y', strtotime($c->created_at)), (float)$c->invested, (int)$c->their_refs, $earned]);
            $nextFrontier[] = (int)$c->id;
        }
        $frontier = $nextFrontier;
    }
    fclose($out);
    exit;
}

// ── Active network-depth tab ───────────────────────────────────────────────────
$maxLevels   = defined('MLM_MAX_LEVELS') ? (int)MLM_MAX_LEVELS : 20;
$activeDepth = max(1, min($maxLevels, (int)($_GET['depth'] ?? 1)));
$uid = (int)$user->id;

// ── BFS: build level counts + per-level user list (up to max levels) ─────────
$levelStats   = [];  // depth => ['cnt', 'invested', 'ids']
$frontier     = [$uid];
$visited      = [$uid => true];
$depthMap     = [];  // depth => array of user IDs
for ($d = 1; $d <= $maxLevels; $d++) {
    if (empty($frontier)) break;
    $placeholders = implode(',', array_fill(0, count($frontier), '?'));
    $children     = mlmRows(
        "SELECT u.id, COALESCE(SUM(t.amount),0) AS invested
         FROM mlm_users u
         LEFT JOIN mlm_transactions t ON t.user_id=u.id AND t.status IN ('completed','locked','matured')
         WHERE u.referrer_id IN ($placeholders)
         GROUP BY u.id", $frontier
    );
    if (empty($children)) break;
    $nextFrontier = [];
    $ids          = [];
    $invTotal     = 0.0;
    foreach ($children as $c) {
        $cid = (int)$c->id;
        if (isset($visited[$cid])) continue;
        $visited[$cid] = true;
        $ids[]         = $cid;
        $invTotal     += (float)$c->invested;
        $nextFrontier[]= $cid;
    }
    if ($ids) {
        $levelStats[$d] = ['cnt' => count($ids), 'invested' => $invTotal, 'ids' => $ids];
        $depthMap[$d]   = $ids;
    }
    $frontier = $nextFrontier;
}

  // Fill missing levels so UI shows all levels even if empty
  for ($d = 1; $d <= $maxLevels; $d++) {
    if (!isset($levelStats[$d])) {
      $levelStats[$d] = ['cnt' => 0, 'invested' => 0.0, 'ids' => []];
    }
  }
  ksort($levelStats);

// ── Users at the active depth tab ─────────────────────────────────────────────
$tabUsers = [];
if (isset($depthMap[$activeDepth])) {
    $ids2  = $depthMap[$activeDepth];
    $ph2   = implode(',', array_fill(0, count($ids2), '?'));
    $tabUsers = mlmRows(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.current_level, u.status, u.kyc_status, u.created_at,
                u.referrer_id,
                CONCAT(r.first_name,' ',r.last_name) AS referrer_name,
                r.email AS referrer_email,
                (SELECT COUNT(*) FROM mlm_users WHERE referrer_id=u.id) AS their_refs,
                (SELECT COALESCE(SUM(t.amount),0) FROM mlm_transactions t WHERE t.user_id=u.id AND t.status IN ('completed','locked','matured')) AS invested
         FROM mlm_users u
         LEFT JOIN mlm_users r ON r.id=u.referrer_id
         WHERE u.id IN ($ph2)
         ORDER BY invested DESC, u.created_at DESC",
        $ids2
    );
}

// ── Direct referrals (for tab 1 with commission column) ───────────────────────
$directRefs = [];
if ($activeDepth === 1) {
    $directRefs = mlmRows(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.current_level, u.status, u.kyc_status, u.created_at,
                (SELECT COUNT(*) FROM mlm_users WHERE referrer_id=u.id) AS their_refs,
                (SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE user_id=u.id AND status IN ('completed','locked','matured')) AS invested,
                (SELECT COALESCE(SUM(amount),0) FROM mlm_commissions WHERE source_user_id=u.id AND user_id=? AND status='paid') AS you_earned
         FROM mlm_users u WHERE u.referrer_id=? ORDER BY invested DESC, u.created_at DESC",
        [(int)$user->id, (int)$user->id]
    );
}

$totalNetworkCount = array_sum(array_column($levelStats, 'cnt'));
$totalNetworkVol   = array_sum(array_column($levelStats, 'invested'));
$bizVol            = ReferralChainService::getBusinessVolume($uid);

include __DIR__.'/_layout.php';
?>
<style>
.net-tab-bar{display:flex;gap:5px;flex-wrap:wrap;margin-bottom:0;background:var(--card);border:1px solid var(--bor);border-radius:12px 12px 0 0;padding:8px 10px;border-bottom:none}
.net-tab{display:inline-flex;flex-direction:column;align-items:center;padding:8px 14px;border-radius:9px;text-decoration:none;border:1px solid transparent;transition:var(--tr);cursor:pointer;min-width:62px}
.net-tab .nt-num{font-size:13px;font-weight:800;color:var(--fg2)}
.net-tab .nt-cnt{font-size:10px;color:var(--fg3)}
.net-tab:hover{background:var(--glass-hover)}
.net-tab.active{background:var(--acc-g);border-color:var(--bor-acc)}
.net-tab.active .nt-num{color:var(--acc)}
.net-tab.active .nt-cnt{color:var(--acc)}
.net-tab-body{background:var(--card);border:1px solid var(--bor);border-radius:0 0 12px 12px;margin-bottom:16px}
.net-tbl th{font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg3);padding:10px 14px;border-bottom:1px solid var(--bor);text-align:left;white-space:nowrap}
.net-tbl td{padding:10px 14px;border-bottom:1px solid rgba(255,255,255,.04);font-size:13px;vertical-align:middle}
.net-tbl tr:last-child td{border-bottom:none}
.net-tbl tr:hover td{background:rgba(255,255,255,.02)}
.hbar{height:5px;background:rgba(255,255,255,.07);border-radius:3px;min-width:50px;margin-top:4px}
.hbar-fill{height:5px;border-radius:3px}
</style>

<div class="page-header">
  <div><h1><i class="fa fa-sitemap" style="color:var(--acc)"></i> My Network</h1><p>Your referral network level-by-level</p></div>
  <a href="?export_csv=1" class="btn btn-sm" style="background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.25)">
    <i class="fa fa-file-csv"></i> Download Network CSV
  </a>
</div>

<!-- KPI strip -->
<div class="stat-grid" style="margin-bottom:20px">
  <div class="stat-card accent">
    <div class="label">Direct Referrals</div>
    <div class="value"><?=number_format($levelStats[1]['cnt']??0)?></div>
    <div class="sub">Level 1</div>
  </div>
  <div class="stat-card">
    <div class="label">Total Network</div>
    <div class="value"><?=number_format($totalNetworkCount)?></div>
    <div class="sub"><?=$maxLevels?> levels max • <?=count(array_filter($levelStats, fn($s) => $s['cnt'] > 0))?> levels deep</div>
  </div>
  <div class="stat-card green">
    <div class="label">Network Volume</div>
    <div class="value"><?=money($totalNetworkVol)?></div>
    <div class="sub">All levels</div>
  </div>
  <div class="stat-card">
    <div class="label">Business Volume</div>
    <div class="value"><?=money($bizVol)?></div>
    <div class="sub">Direct leg total</div>
  </div>
  <div class="stat-card" style="border-color:rgba(245,158,11,.25)">
    <div class="label">Your Referral Code</div>
    <div class="value" style="font-size:16px;color:#f59e0b"><?=e($user->referral_code)?></div>
  </div>
</div>

<!-- Referral Link -->
<div class="card" style="margin-bottom:20px;padding:14px 18px">
  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
    <i class="fa fa-link" style="color:var(--acc)"></i>
    <span style="font-size:13px;font-weight:600;color:var(--fg)">Your Referral Link</span>
    <?php $refLink=(isset($_SERVER['HTTP_HOST'])?('http'.((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'s':'').'://'.$_SERVER['HTTP_HOST']):'').MLM_USER_URL.'/register.php?ref='.urlencode($user->referral_code); ?>
    <input type="text" class="form-control" value="<?=e($refLink)?>" readonly style="flex:1;min-width:200px">
    <button onclick="navigator.clipboard.writeText('<?=addslashes($refLink)?>').then(()=>{this.innerHTML='<i class=\'fa fa-check\'></i> Copied!';setTimeout(()=>this.innerHTML='<i class=\'fa fa-copy\'></i> Copy',2000)})" class="btn btn-primary btn-sm">
      <i class="fa fa-copy"></i> Copy
    </button>
  </div>
</div>

<?php if ($totalNetworkCount === 0): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa fa-sitemap" style="font-size:40px;color:var(--fg3);opacity:.3;margin-bottom:12px;display:block"></i>
  <h3 style="color:var(--fg2)">No referrals yet</h3>
  <p style="color:var(--fg3);margin-top:8px">Share your referral link to start building your network and earning commissions.</p>
</div>
<?php else: ?>

<!-- Network level summary table (overview) -->
<div class="card" style="padding:0;overflow:hidden;margin-bottom:20px">
  <div style="padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
    <h3 style="font-size:15px;font-weight:700"><i class="fa fa-layer-group" style="color:var(--acc)"></i> Level Summary</h3>
    <span style="font-size:12px;color:var(--fg3)"><?=number_format($totalNetworkCount)?> total members • <?=money($totalNetworkVol)?> volume</span>
  </div>
  <div style="overflow-x:auto">
  <table class="net-tbl" style="width:100%;min-width:500px">
    <thead><tr><th>Network Depth</th><th>Members</th><th>% of Network</th><th>Volume</th><th>Distribution</th><th>Action</th></tr></thead>
    <tbody>
    <?php
    $maxCnt = max(1, max(array_column($levelStats, 'cnt')));
    $maxVol = max(1, max(array_column($levelStats, 'invested')));
    $hues   = [1=>'#6c8cff',2=>'#34d399',3=>'#f59e0b',4=>'#a78bfa',5=>'#f472b6',6=>'#38bdf8',7=>'#fb923c',8=>'#a3e635',9=>'#e879f9',10=>'#fbbf24'];
    foreach ($levelStats as $depth => $ls):
      $col = $hues[$depth] ?? '#6c8cff';
      $pct = round($ls['cnt']/$maxCnt*100);
      $netPct = $totalNetworkCount ? round($ls['cnt']/$totalNetworkCount*100,1) : 0;
    ?>
    <tr>
      <td>
        <a href="?depth=<?=$depth?>" style="display:inline-flex;align-items:center;gap:8px;text-decoration:none">
          <span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:50%;background:<?=$col?>18;color:<?=$col?>;font-weight:800;font-size:13px;border:1.5px solid <?=$col?>40;flex-shrink:0">L<?=$depth?></span>
          <?php if($depth===1): ?><span style="font-size:12px;color:var(--fg3)">Direct</span><?php endif; ?>
        </a>
      </td>
      <td style="font-weight:700;font-size:15px"><?=number_format($ls['cnt'])?></td>
      <td style="color:var(--fg3)"><?=$netPct?>%</td>
      <td style="color:<?=$col?>;font-weight:600"><?=money($ls['invested'])?></td>
      <td style="min-width:100px">
        <div class="hbar"><div class="hbar-fill" style="background:<?=$col?>;width:<?=$pct?>%"></div></div>
      </td>
      <td>
        <a href="?depth=<?=$depth?>" class="btn btn-sm <?=$depth===$activeDepth?'btn-primary':'btn-secondary'?>" style="font-size:11px">
          <?=$depth===$activeDepth?'Viewing':'View'?>
        </a>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>

<!-- Level Tab Bar -->
<div class="net-tab-bar">
  <?php foreach ($levelStats as $depth => $ls):
    $col2 = $hues[$depth] ?? '#6c8cff';
    $isAct = ($depth === $activeDepth);
  ?>
  <a href="?depth=<?=$depth?>" class="net-tab <?=$isAct?'active':''?>">
    <span class="nt-num" style="<?=$isAct?'color:'.$col2:''?>">L<?=$depth?></span>
    <span class="nt-cnt" style="<?=$isAct?'color:'.$col2:''?>"><?=number_format($ls['cnt'])?></span>
  </a>
  <?php endforeach; ?>
</div>

<!-- Tab body -->
<div class="net-tab-body">
  <?php
  $activeCol  = $hues[$activeDepth] ?? '#6c8cff';
  $activeStat = $levelStats[$activeDepth] ?? null;
  ?>
  <div style="padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px">
    <div style="display:flex;align-items:center;gap:10px">
      <span style="display:inline-flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:50%;background:<?=$activeCol?>18;color:<?=$activeCol?>;font-weight:800;font-size:16px;border:2px solid <?=$activeCol?>40">L<?=$activeDepth?></span>
      <div>
        <h3 style="font-size:15px;margin:0">Level <?=$activeDepth?> <?=$activeDepth===1?'(Direct Referrals)':'Members'?>
          <span style="font-weight:400;color:var(--fg3);font-size:13px"> — <?=number_format($activeStat['cnt']??0)?> members · <?=money($activeStat['invested']??0)?> volume</span>
        </h3>
        <?php if($activeDepth===1): ?><div style="font-size:11px;color:var(--fg3);margin-top:2px">People you directly referred. You earn direct business income from these members.</div><?php endif; ?>
      </div>
    </div>
    <a href="?depth=<?=$activeDepth?>&export_csv=1" class="btn btn-sm" style="background:rgba(52,211,153,.1);color:#34d399;border:1px solid rgba(52,211,153,.2)">
      <i class="fa fa-file-csv"></i> Export Level
    </a>
  </div>
  <div style="overflow-x:auto">
  <table class="net-tbl" style="width:100%;min-width:<?=$activeDepth===1?'780':'660'?>px">
    <thead>
      <tr>
        <th>#</th>
        <th>Name / Email</th>
        <th>MLM Level</th>
        <th>Account</th>
        <th>KYC</th>
        <?php if($activeDepth > 1): ?><th>Their Referrer</th><?php endif; ?>
        <th>Invested</th>
        <th>Their Refs</th>
        <?php if($activeDepth===1): ?><th>You Earned</th><?php endif; ?>
        <th>Joined</th>
      </tr>
    </thead>
    <tbody>
    <?php
    $rows2 = $activeDepth === 1 ? $directRefs : $tabUsers;
    if ($rows2):
      foreach ($rows2 as $i => $ref):
        $statusColors=['active'=>'#34d399','pending'=>'#fbbf24','suspended'=>'#f87171'];
        $kycColors=['approved'=>'#34d399','pending'=>'#fbbf24','none'=>'var(--fg3)','rejected'=>'#f87171'];
    ?>
    <tr>
      <td style="color:var(--fg3)"><?=($i+1)?></td>
      <td>
        <div style="font-weight:600"><?=e($ref->first_name.' '.$ref->last_name)?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=e($ref->email)?></div>
      </td>
      <td><span class="badge badge-info">L<?=(int)$ref->current_level?></span></td>
      <td>
        <span style="font-size:12px;color:<?=$statusColors[$ref->status??'pending']??'var(--fg2)'?>;font-weight:600">
          <?=ucfirst($ref->status??'—')?>
        </span>
      </td>
      <td>
        <span style="font-size:12px;color:<?=$kycColors[$ref->kyc_status??'none']??'var(--fg3)'?>">
          <?=ucfirst($ref->kyc_status??'none')?>
        </span>
      </td>
      <?php if($activeDepth > 1): ?>
      <td style="font-size:12px;color:var(--fg2)">
        <?=e(trim($ref->referrer_name??''))?:e($ref->referrer_email??'—')?>
      </td>
      <?php endif; ?>
      <td style="font-weight:600;color:var(--green)"><?=money((float)($ref->invested??0))?></td>
      <td style="color:var(--fg2)"><?=(int)($ref->their_refs??0)?></td>
      <?php if($activeDepth===1): ?>
      <td style="color:var(--green);font-weight:600"><?=money((float)($ref->you_earned??0))?></td>
      <?php endif; ?>
      <td style="color:var(--fg3);font-size:12px"><?=date('d M Y', strtotime($ref->created_at))?></td>
    </tr>
    <?php endforeach; else: ?>
    <tr>
      <td colspan="<?=($activeDepth===1?8:7)+(int)($activeDepth>1)+(int)($activeDepth===1)?>" style="text-align:center;padding:32px;color:var(--fg2)">
        <i class="fa fa-users" style="font-size:28px;display:block;margin-bottom:10px;opacity:.3"></i>
        No members at network Level <?=$activeDepth?> yet.
      </td>
    </tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php endif; ?>
<?php include __DIR__.'/_layout_end.php'; ?>
