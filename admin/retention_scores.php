<?php
/**
 * Admin — Client Retention Score Dashboard
 * Computes a 0–100 engagement score per client based on:
 *   Deposits (30pts), Trading Activity (25pts), Login Frequency (15pts),
 *   KYC Completion (15pts), Support Engagement (10pts), Profile Completeness (5pts)
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Scoring weights (total = 100)
if (!defined('RS_DEPOSIT_MAX')) define('RS_DEPOSIT_MAX', 30);
if (!defined('RS_TRADE_MAX'))   define('RS_TRADE_MAX',   25);
if (!defined('RS_LOGIN_MAX'))   define('RS_LOGIN_MAX',   15);
if (!defined('RS_KYC_MAX'))     define('RS_KYC_MAX',     15);
if (!defined('RS_SUPPORT_MAX')) define('RS_SUPPORT_MAX', 10);
if (!defined('RS_PROFILE_MAX')) define('RS_PROFILE_MAX',  5);

/**
 * Compute retention score for a client row.
 * Returns array: ['score'=>int, 'breakdown'=>array]
 */
function _computeRetentionScore(object $c): array {
    $s = 0; $b = [];

    // 1. Deposits (30 pts)
    $totalDep = (float)($c->total_dep ?? 0);
    $depScore = min(RS_DEPOSIT_MAX, (int)round(
        $totalDep >= 10000 ? RS_DEPOSIT_MAX :
        ($totalDep >= 5000  ? 22 :
        ($totalDep >= 1000  ? 15 :
        ($totalDep >= 100   ? 8 :
        ($totalDep > 0      ? 4 : 0))))
    ));
    $b['deposits'] = $depScore; $s += $depScore;

    // 2. Trading (25 pts) — last_trade_at
    $daysSinceTrade = $c->last_trade_at
        ? max(0, (int)floor((time() - strtotime($c->last_trade_at)) / 86400))
        : 9999;
    $tradeScore = match(true) {
        $daysSinceTrade <= 7   => 25,
        $daysSinceTrade <= 14  => 20,
        $daysSinceTrade <= 30  => 15,
        $daysSinceTrade <= 60  => 10,
        $daysSinceTrade <= 90  => 5,
        default                => 0,
    };
    $b['trading'] = $tradeScore; $s += $tradeScore;

    // 3. Login Frequency (15 pts) — last_login_at
    $daysSinceLogin = $c->last_login_at
        ? max(0, (int)floor((time() - strtotime($c->last_login_at)) / 86400))
        : 9999;
    $loginScore = match(true) {
        $daysSinceLogin <= 3   => 15,
        $daysSinceLogin <= 7   => 12,
        $daysSinceLogin <= 14  => 8,
        $daysSinceLogin <= 30  => 4,
        $daysSinceLogin <= 60  => 2,
        default                => 0,
    };
    $b['logins'] = $loginScore; $s += $loginScore;

    // 4. KYC (15 pts)
    $kycScore = match($c->kyc_status ?? '') {
        'approved' => 15,
        'pending'  => 5,
        default    => 0,
    };
    $b['kyc'] = $kycScore; $s += $kycScore;

    // 5. Support engagement (10 pts) — has opened a ticket or used live chat
    $supportScore = (int)min(10, ($c->ticket_count ?? 0) * 3);
    $b['support'] = $supportScore; $s += $supportScore;

    // 6. Profile completeness (5 pts)
    $profileScore = 0;
    if (!empty($c->phone))   $profileScore += 2;
    if (!empty($c->country)) $profileScore += 2;
    if (!empty($c->city))    $profileScore += 1;
    $b['profile'] = $profileScore; $s += $profileScore;

    return ['score' => min(100, $s), 'breakdown' => $b];
}

// Filters
$minScore  = (int)($_GET['min_score']  ?? 0);
$maxScore  = (int)($_GET['max_score']  ?? 100);
$segment   = $_GET['segment'] ?? ''; // high / medium / low / at_risk
$page      = max(1, (int)($_GET['pg'] ?? 1));
$perPage   = 30;

if ($segment === 'high')    { $minScore=75; $maxScore=100; }
elseif ($segment === 'medium') { $minScore=45; $maxScore=74; }
elseif ($segment === 'low')    { $minScore=20; $maxScore=44; }
elseif ($segment === 'at_risk'){ $minScore=0;  $maxScore=19; }

// Fetch clients with all scoring inputs
$_dc   = isDemoMode() ? ' AND c.is_demo=1' : '';
$clients = dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.country, c.phone, c.city,
            c.kyc_status, c.status, c.last_login_at, c.last_trade_at, c.last_deposit_at,
            c.created_at,
            COALESCE((SELECT SUM(d.amount) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved'),0) AS total_dep,
            (SELECT COUNT(*) FROM crm_tickets t WHERE t.user_id=c.id AND t.user_type='client') AS ticket_count,
            ib.name AS ib_name
     FROM crm_clients c
     LEFT JOIN crm_ibs ib ON ib.id=c.ib_id
     WHERE c.status='active'{$_dc}
     ORDER BY c.id
     LIMIT 1000"
);

// Compute scores and filter
$scored = [];
foreach ($clients as $c) {
    $rs = _computeRetentionScore($c);
    $c->_score = $rs['score'];
    $c->_breakdown = $rs['breakdown'];
    if ($c->_score >= $minScore && $c->_score <= $maxScore) {
        $scored[] = $c;
    }
}

// Sort by score desc
usort($scored, fn($a,$b) => $b->_score <=> $a->_score);

$totalAll   = count($clients);
$high       = count(array_filter($clients, fn($c)=>$c->_score >= 75));
$medium     = count(array_filter($clients, fn($c)=>$c->_score >= 45 && $c->_score < 75));
$low        = count(array_filter($clients, fn($c)=>$c->_score >= 20 && $c->_score < 45));
$atRisk     = count(array_filter($clients, fn($c)=>$c->_score < 20));
$avgScore   = $clients ? round(array_sum(array_map(fn($c)=>$c->_score, $clients)) / count($clients)) : 0;

$pages       = max(1, (int)ceil(count($scored) / $perPage));
$paged       = array_slice($scored, ($page-1)*$perPage, $perPage);

function _scoreColor(int $s): string {
    if ($s >= 75) return '#10b981';
    if ($s >= 45) return '#6c8cff';
    if ($s >= 20) return '#f59e0b';
    return '#ef4444';
}
function _scoreLabel(int $s): string {
    if ($s >= 75) return 'High';
    if ($s >= 45) return 'Medium';
    if ($s >= 20) return 'Low';
    return 'At Risk';
}

$pageTitle = 'Retention Scores'; $pageSection = 'retention_scores';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-star-half-stroke"></i>Client Retention Scores</h1>
    <div style="font-size:13px;color:var(--fg2)">Engagement health score (0–100) based on deposits, trading, logins, KYC &amp; profile</div>
  </div>
</div>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));margin-bottom:18px">
  <div class="stat-card"><div class="val"><?= $avgScore ?>/100</div><div class="lbl">Average Score</div></div>
  <div class="stat-card green"><div class="val"><?= $high ?></div><div class="lbl">High (75–100)</div></div>
  <div class="stat-card blue"><div class="val"><?= $medium ?></div><div class="lbl">Medium (45–74)</div></div>
  <div class="stat-card orange"><div class="val"><?= $low ?></div><div class="lbl">Low (20–44)</div></div>
  <div class="stat-card red"><div class="val"><?= $atRisk ?></div><div class="lbl">At Risk (0–19)</div></div>
</div>

<!-- Segment Filter Buttons -->
<div style="display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap">
  <?php foreach([
    ''         => ['All Clients',  $totalAll, 'var(--bor)',    'var(--fg)'],
    'high'     => ['High',         $high,     '#10b981',       '#fff'],
    'medium'   => ['Medium',       $medium,   '#6c8cff',       '#fff'],
    'low'      => ['Low',          $low,      '#f59e0b',       '#fff'],
    'at_risk'  => ['At Risk',      $atRisk,   '#ef4444',       '#fff'],
  ] as $seg=>[$label,$cnt,$col,$tcol]): $active=$segment===$seg; ?>
  <a href="?segment=<?= $seg ?>"
     style="padding:6px 14px;border-radius:18px;border:1.5px solid <?= $active?$col:'var(--bor)' ?>;background:<?= $active?$col:'transparent' ?>;color:<?= $active?$tcol:'var(--fg)' ?>;text-decoration:none;font-size:12.5px;font-weight:600;transition:.15s">
    <?= $label ?> <span style="background:rgba(0,0,0,.18);border-radius:10px;padding:1px 7px;font-size:11px;margin-left:2px"><?= number_format($cnt) ?></span>
  </a>
  <?php endforeach; ?>
</div>

<!-- Scoring Breakdown Legend -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2 style="font-size:13px"><i class="fa-solid fa-circle-info"></i>Score Components</h2></div>
  <div style="padding:12px 16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;font-size:12px">
    <?php foreach([
      ['Deposits',  RS_DEPOSIT_MAX,  '#10b981','Amount deposited lifetime'],
      ['Trading',   RS_TRADE_MAX,    '#6c8cff','Days since last trade'],
      ['Logins',    RS_LOGIN_MAX,    '#f59e0b','Days since last login'],
      ['KYC',       RS_KYC_MAX,     '#8b5cf6','Verification status'],
      ['Support',   RS_SUPPORT_MAX, '#06b6d4','Ticket engagement'],
      ['Profile',   RS_PROFILE_MAX, '#64748b','Phone/country/city filled'],
    ] as [$n,$w,$c,$d]): ?>
    <div style="background:var(--inp);border-radius:8px;padding:8px 12px">
      <div style="display:flex;justify-content:space-between;margin-bottom:4px">
        <span style="font-weight:600;color:var(--fg)"><?= $n ?></span>
        <span style="color:<?= $c ?>;font-weight:700"><?= $w ?>pts</span>
      </div>
      <div style="font-size:11px;color:var(--fg2)"><?= $d ?></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- Client Table -->
<div class="card">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-list"></i>Clients (<?= count($scored) ?>)</h2>
    <span style="font-size:12px;color:var(--fg2)">Showing <?= (($page-1)*$perPage)+1 ?>–<?= min(count($scored),$page*$perPage) ?> of <?= count($scored) ?></span>
  </div>
  <?php if(!$paged): ?>
  <div class="empty"><p>No clients match the selected filter.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>Client</th>
    <th>Score</th>
    <th style="font-size:11px">Dep</th>
    <th style="font-size:11px">Trade</th>
    <th style="font-size:11px">Login</th>
    <th style="font-size:11px">KYC</th>
    <th style="font-size:11px">Supp</th>
    <th style="font-size:11px">Prof</th>
    <th>Total Dep</th>
    <th>Last Login</th>
    <th>Last Trade</th>
    <th></th>
  </tr></thead>
  <tbody>
  <?php foreach($paged as $c):
    $sc = $c->_score; $bk = $c->_breakdown;
    $col = _scoreColor($sc); $lbl = _scoreLabel($sc);
  ?>
  <tr>
    <td>
      <a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc);font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></a>
      <div style="font-size:11px;color:var(--fg2)"><?= e($c->email) ?></div>
    </td>
    <td>
      <div style="display:flex;align-items:center;gap:8px">
        <div style="width:32px;height:32px;border-radius:50%;background:<?= $col ?>18;border:2px solid <?= $col ?>;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:11px;color:<?= $col ?>;flex-shrink:0"><?= $sc ?></div>
        <div>
          <div style="font-size:11px;font-weight:700;color:<?= $col ?>"><?= $lbl ?></div>
          <div style="background:var(--inp);border-radius:3px;height:4px;width:60px;margin-top:2px;overflow:hidden">
            <div style="width:<?= $sc ?>%;height:100%;background:<?= $col ?>;border-radius:3px"></div>
          </div>
        </div>
      </div>
    </td>
    <?php foreach(['deposits','trading','logins','kyc','support','profile'] as $k):
      $max = ['deposits'=>RS_DEPOSIT_MAX,'trading'=>RS_TRADE_MAX,'logins'=>RS_LOGIN_MAX,'kyc'=>RS_KYC_MAX,'support'=>RS_SUPPORT_MAX,'profile'=>RS_PROFILE_MAX][$k];
      $v = $bk[$k] ?? 0;
    ?>
    <td style="font-size:11.5px;text-align:center">
      <span style="color:<?= $v>=$max*.7?'#10b981':($v>=$max*.3?'#f59e0b':'#ef4444') ?>;font-weight:700"><?= $v ?></span>
    </td>
    <?php endforeach; ?>
    <td style="font-weight:600"><?= money($c->total_dep) ?></td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= $c->last_login_at ? date('d M', strtotime($c->last_login_at)) : '<span style="color:#ef4444">Never</span>' ?></td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= $c->last_trade_at ? date('d M', strtotime($c->last_trade_at)) : '<span style="color:#ef4444">Never</span>' ?></td>
    <td>
      <?php if($sc < 45): ?>
      <a href="dormant_clients.php" class="btn btn-xs btn-outline" style="font-size:10.5px;border-color:#f59e0b;color:#f59e0b" title="Add to reactivation campaign">
        <i class="fa-solid fa-envelope"></i>
      </a>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php if($pages>1): ?>
  <div class="pg">
    <div class="pg-info">Page <?= $page ?> of <?= $pages ?></div>
    <div class="pg-btns">
      <?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?>
      <a href="?segment=<?= urlencode($segment) ?>&pg=<?= $i ?>" class="pg-btn<?= $i===$page?' active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
