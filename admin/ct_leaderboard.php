<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('ct_leaderboard');

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';
    $id  = (int)($_POST['id'] ?? 0);

    if ($act === 'toggle_leaderboard') {
        $current = (int)dbVal("SELECT is_on_leaderboard FROM ct_master_profiles WHERE id=?", [$id]);
        $new = $current ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_on_leaderboard=? WHERE id=?", [$new, $id]);
        audit($admin->id, $admin->name, 'ct_leaderboard_toggle', 'ct_master', $id, "Set is_on_leaderboard=$new");
        echo json_encode(['ok'=>true,'is_on_leaderboard'=>$new]);
        exit;
    }

    if ($act === 'block_master') {
        $m = dbRow("SELECT id, mt5_login, display_name, is_blocked FROM ct_master_profiles WHERE id=?", [$id]);
        if (!$m) { echo json_encode(['ok'=>false,'msg'=>'Not found']); exit; }
        $new = $m->is_blocked ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_blocked=? WHERE id=?", [$new, $id]);
        audit($admin->id, $admin->name, $new ? 'ct_master_block' : 'ct_master_unblock', 'ct_master', $id, ($new?'Blocked':'Unblocked')." master MT5 #{$m->mt5_login}");
        echo json_encode(['ok'=>true,'is_blocked'=>$new]);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── CSV Export ────────────────────────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    // Build query same as main listing but no LIMIT
    $exportWhere = ['1=1'];
    $exportParams = [];
    if (!empty($_GET['type']) && in_array($_GET['type'], ['copy_trading','mam','pamm'])) {
        $exportWhere[] = 'account_type=?'; $exportParams[] = $_GET['type'];
    }
    if (!empty($_GET['risk'])) {
        $risks = array_intersect(explode(',', $_GET['risk']), ['low','medium','high']);
        if ($risks) { $ph = implode(',', array_fill(0, count($risks), '?')); $exportWhere[] = "risk_level IN ($ph)"; $exportParams = array_merge($exportParams, $risks); }
    }
    if (!empty($_GET['q'])) {
        $exportWhere[] = '(display_name LIKE ? OR nickname LIKE ? OR mt5_login LIKE ?)';
        $qLike = '%'.trim($_GET['q']).'%'; $exportParams = array_merge($exportParams, [$qLike,$qLike,$qLike]);
    }
    $validSorts = ['return_total_pct','return_7d_pct','score','followers_count','aum_usd'];
    $sortCol = in_array($_GET['sort']??'', $validSorts) ? $_GET['sort'] : 'return_total_pct';
    $sortDir = ($_GET['dir']??'') === 'asc' ? 'ASC' : 'DESC';
    $wSql = implode(' AND ', $exportWhere);
    $rows = dbRows("SELECT * FROM ct_master_profiles WHERE $wSql ORDER BY $sortCol $sortDir", $exportParams);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="ct_leaderboard_'.date('Y-m-d').'.csv"');
    $f = fopen('php://output', 'w');
    fputcsv($f, ['Rank','Display Name','Nickname','MT5 Login','Account Type','Risk','Return Total %','Return 7d %','Score','Followers','AUM USD','Min Balance','Is Blocked','On Leaderboard','Created At']);
    foreach ($rows as $i => $m) {
        fputcsv($f, [
            $i+1, $m->display_name, $m->nickname??'', $m->mt5_login, $m->account_type??'copy_trading',
            $m->risk_level, $m->return_total_pct??0, $m->return_7d_pct??0, $m->score??0,
            $m->followers_count??0, $m->aum_usd??0, $m->min_balance??0,
            $m->is_blocked?'Yes':'No', $m->is_on_leaderboard?'Yes':'No', $m->created_at
        ]);
    }
    fclose($f);
    exit;
}

// ── Filters & Sort ────────────────────────────────────────────────────────────
$filterType   = $_GET['type']  ?? '';
$filterQ      = trim($_GET['q'] ?? '');
$filterRisks  = !empty($_GET['risk']) ? array_intersect(explode(',', $_GET['risk']), ['low','medium','high']) : [];
$filterMinScore   = (int)($_GET['min_score'] ?? 0);
$filterMinFoll    = (int)($_GET['min_followers'] ?? 0);
$filterMinReturn  = (float)($_GET['min_return'] ?? '');
$filterAge        = $_GET['age'] ?? '';

$validSorts = ['return_total_pct','return_7d_pct','score','followers_count','aum_usd'];
$sortCol = in_array($_GET['sort']??'', $validSorts) ? $_GET['sort'] : 'return_total_pct';
$sortDir = ($_GET['dir']??'') === 'asc' ? 'ASC' : 'DESC';

$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 25;
$offset  = ($page - 1) * $perPage;

// Build WHERE
$where  = ['1=1'];
$params = [];

if ($filterType && in_array($filterType, ['copy_trading','mam','pamm'])) {
    $where[] = 'account_type=?'; $params[] = $filterType;
}
if ($filterRisks) {
    $ph = implode(',', array_fill(0, count($filterRisks), '?'));
    $where[] = "risk_level IN ($ph)";
    $params  = array_merge($params, array_values($filterRisks));
}
if ($filterQ !== '') {
    $where[] = '(display_name LIKE ? OR nickname LIKE ? OR mt5_login LIKE ?)';
    $qLike = '%'.$filterQ.'%';
    $params  = array_merge($params, [$qLike, $qLike, $qLike]);
}
if ($filterMinScore > 0) {
    $where[] = 'score >= ?'; $params[] = $filterMinScore;
}
if ($filterMinFoll > 0) {
    $where[] = 'followers_count >= ?'; $params[] = $filterMinFoll;
}
if ($filterMinReturn !== '') {
    $where[] = 'return_total_pct >= ?'; $params[] = $filterMinReturn;
}
if ($filterAge) {
    $ageMap = ['7'=>7,'30'=>30,'90'=>90,'180'=>180,'365'=>365];
    if (isset($ageMap[$filterAge])) {
        $where[] = 'created_at <= DATE_SUB(NOW(), INTERVAL ? DAY)';
        $params[] = $ageMap[$filterAge];
    }
}

$wSql  = implode(' AND ', $where);
$total = (int)dbVal("SELECT COUNT(*) FROM ct_master_profiles WHERE $wSql", $params);
$masters = dbRows("SELECT * FROM ct_master_profiles WHERE $wSql ORDER BY $sortCol $sortDir LIMIT $perPage OFFSET $offset", $params);

$totalPages = (int)ceil($total / $perPage);

// ── Summary stats (for header) ────────────────────────────────────────────────
$statsRow = dbRow("SELECT COUNT(*) AS total_masters, AVG(score) AS avg_score, SUM(aum_usd) AS total_aum FROM ct_master_profiles");

// ── Helper: build sort URL ────────────────────────────────────────────────────
function lbSortUrl(string $col): string {
    global $sortCol, $sortDir, $filterType, $filterRisks, $filterQ, $filterMinScore, $filterMinFoll, $filterMinReturn, $filterAge;
    $newDir = ($sortCol === $col && $sortDir === 'DESC') ? 'asc' : 'desc';
    $q = http_build_query(array_filter([
        'type'         => $filterType,
        'sort'         => $col,
        'dir'          => $newDir,
        'risk'         => $filterRisks ? implode(',', $filterRisks) : '',
        'q'            => $filterQ,
        'min_score'    => $filterMinScore ?: '',
        'min_followers'=> $filterMinFoll ?: '',
        'min_return'   => $filterMinReturn !== '' ? $filterMinReturn : '',
        'age'          => $filterAge,
    ], fn($v) => $v !== '' && $v !== null && $v !== false));
    return '?'.$q;
}

function lbPageUrl(int $p): string {
    $carry = $_GET; $carry['p'] = $p;
    return '?'.http_build_query($carry);
}

$pageTitle   = 'CT Leaderboard';
$pageSection = 'ct_leaderboard';
ob_start();
?>

<!-- ── Page Header ──────────────────────────────────────────────────────────── -->
<div class="page-hdr" style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:14px;margin-bottom:20px">
  <div>
    <h1 style="font-size:22px;font-weight:800;display:flex;align-items:center;gap:10px;margin:0">
      <i class="fa-solid fa-trophy" style="color:var(--gold,#f59e0b)"></i> Master Leaderboard
    </h1>
    <p style="font-size:13px;color:var(--muted);margin:4px 0 0">Performance ranking across all CT/MAM/PAMM master accounts</p>
  </div>
  <div style="display:flex;gap:8px;align-items:center">
    <a href="?<?= http_build_query(array_merge($_GET, ['export'=>'csv'])) ?>" class="btn btn-outline btn-sm">
      <i class="fa-solid fa-file-csv"></i> Export CSV
    </a>
  </div>
</div>

<!-- ── Summary Stats ──────────────────────────────────────────────────────── -->
<div class="stats-grid" style="margin-bottom:18px">
  <div class="stat-card">
    <div class="stat-icon" style="color:var(--acc)"><i class="fa-solid fa-crown"></i></div>
    <div class="stat-body">
      <div class="stat-val"><?= number_format($statsRow->total_masters??0) ?></div>
      <div class="stat-lbl">Total Masters</div>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="color:var(--gold,#f59e0b)"><i class="fa-solid fa-star"></i></div>
    <div class="stat-body">
      <div class="stat-val"><?= number_format((float)($statsRow->avg_score??0), 1) ?></div>
      <div class="stat-lbl">Avg Score</div>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="color:var(--gre)"><i class="fa-solid fa-sack-dollar"></i></div>
    <div class="stat-body">
      <div class="stat-val">$<?= number_format((float)($statsRow->total_aum??0), 0) ?></div>
      <div class="stat-lbl">Total AUM</div>
    </div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="color:var(--acc)"><i class="fa-solid fa-users"></i></div>
    <div class="stat-body">
      <div class="stat-val"><?= number_format($total) ?></div>
      <div class="stat-lbl">Showing (filtered)</div>
    </div>
  </div>
</div>

<!-- ── Account Type Tabs ───────────────────────────────────────────────────── -->
<div style="display:flex;gap:6px;margin-bottom:16px;flex-wrap:wrap">
  <?php
  $types = [['','All'],['copy_trading','Copy Trading'],['mam','MAM'],['pamm','PAMM']];
  foreach ($types as [$tv,$tl]):
    $isActive = ($filterType === $tv);
    $tabUrl   = '?'.http_build_query(array_merge(array_filter($_GET,fn($k)=>$k!=='type'&&$k!=='p',ARRAY_FILTER_USE_KEY), $tv?['type'=>$tv]:[]));
  ?>
  <a href="<?= $tabUrl ?>" class="btn btn-sm <?= $isActive ? 'btn-primary' : 'btn-outline' ?>">
    <?= $tl ?>
  </a>
  <?php endforeach; ?>
</div>

<div style="display:flex;gap:16px;align-items:flex-start">

<!-- ── Filter Sidebar ─────────────────────────────────────────────────────── -->
<div id="lb-sidebar" style="width:220px;flex-shrink:0">
  <div class="card" style="padding:16px">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
      <strong style="font-size:13px"><i class="fa-solid fa-filter"></i> Filters</strong>
      <button onclick="resetFilters()" class="btn btn-sm btn-outline" style="padding:2px 8px;font-size:11px">Reset</button>
    </div>
    <form id="filterForm" method="GET">
      <?php if ($filterType): ?><input type="hidden" name="type" value="<?= e($filterType) ?>"><?php endif; ?>
      <input type="hidden" name="sort" value="<?= e($sortCol) ?>">
      <input type="hidden" name="dir" value="<?= $sortDir === 'ASC' ? 'asc' : 'desc' ?>">

      <div style="margin-bottom:12px">
        <label style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px">Risk Level</label>
        <?php foreach (['low'=>['#22c55e','Low'],'medium'=>['#f59e0b','Medium'],'high'=>['#ef4444','High']] as $rv=>[$rc,$rl]): ?>
        <label style="display:flex;align-items:center;gap:7px;font-size:13px;color:var(--fg2);margin-bottom:5px;cursor:pointer">
          <input type="checkbox" name="risk[]" value="<?= $rv ?>" <?= in_array($rv,$filterRisks)?'checked':'' ?> style="accent-color:<?= $rc ?>">
          <span style="color:<?= $rc ?>"><?= $rl ?></span>
        </label>
        <?php endforeach; ?>
      </div>

      <div style="margin-bottom:12px">
        <label style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:6px">Account Age</label>
        <select name="age" class="form-control" style="font-size:12px">
          <option value="">Any age</option>
          <option value="7" <?= $filterAge==='7'?'selected':'' ?>>7+ days</option>
          <option value="30" <?= $filterAge==='30'?'selected':'' ?>>30+ days</option>
          <option value="90" <?= $filterAge==='90'?'selected':'' ?>>90+ days</option>
          <option value="180" <?= $filterAge==='180'?'selected':'' ?>>180+ days</option>
          <option value="365" <?= $filterAge==='365'?'selected':'' ?>>1+ year</option>
        </select>
      </div>

      <div style="margin-bottom:12px">
        <label style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px">Min Score</label>
        <input type="number" name="min_score" class="form-control" style="font-size:12px" value="<?= $filterMinScore ?: '' ?>" min="0" max="100" placeholder="0–100">
      </div>

      <div style="margin-bottom:12px">
        <label style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px">Min Followers</label>
        <input type="number" name="min_followers" class="form-control" style="font-size:12px" value="<?= $filterMinFoll ?: '' ?>" min="0" placeholder="e.g. 5">
      </div>

      <div style="margin-bottom:14px">
        <label style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:5px">Min Return %</label>
        <input type="number" name="min_return" class="form-control" style="font-size:12px" value="<?= $filterMinReturn !== '' ? $filterMinReturn : '' ?>" step="0.1" placeholder="e.g. 10">
      </div>

      <button type="submit" class="btn btn-primary btn-sm" style="width:100%">Apply Filters</button>
    </form>
  </div>
</div>

<!-- ── Main Content ────────────────────────────────────────────────────────── -->
<div style="flex:1;min-width:0">

  <!-- Search + Sort controls -->
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:14px">
    <form method="GET" style="display:flex;gap:8px;flex:1;min-width:200px">
      <?php foreach ($_GET as $k=>$v): if ($k!=='q'&&$k!=='p'): ?>
      <?php if (is_array($v)): foreach($v as $vi): ?><input type="hidden" name="<?= e($k) ?>[]" value="<?= e($vi) ?>"><?php endforeach; else: ?>
      <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
      <?php endif; endif; endforeach; ?>
      <input type="text" name="q" class="form-control" placeholder="Search name, nickname, MT5 login…"
             value="<?= e($filterQ) ?>" style="max-width:280px">
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-search"></i> Search</button>
      <?php if ($filterQ): ?><a href="?<?= http_build_query(array_filter(array_merge($_GET,['q'=>'','p'=>1]),fn($v)=>$v!=='')) ?>" class="btn btn-sm btn-outline">Clear</a><?php endif; ?>
    </form>
    <!-- Sort buttons -->
    <div style="display:flex;gap:5px;flex-wrap:wrap">
      <?php
      $sortDefs = [
        'return_total_pct' => 'Return Total',
        'return_7d_pct'    => 'Return 7d',
        'score'            => 'Score',
        'followers_count'  => 'Followers',
        'aum_usd'          => 'AUM',
      ];
      foreach ($sortDefs as $sc=>$sl):
        $isActive = ($sortCol === $sc);
        $icon = $isActive ? ($sortDir==='ASC' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort';
      ?>
      <a href="<?= lbSortUrl($sc) ?>" class="btn btn-sm <?= $isActive ? 'btn-primary' : 'btn-outline' ?>">
        <?= $sl ?> <i class="fa-solid <?= $icon ?>"></i>
      </a>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Table -->
  <?php if (empty($masters)): ?>
  <div class="empty" style="text-align:center;padding:60px 20px;background:var(--bg2);border:1px solid var(--bor);border-radius:14px">
    <i class="fa-solid fa-trophy fa-2x" style="opacity:.25;margin-bottom:14px;display:block"></i>
    <h3 style="color:var(--fg1)">No masters found</h3>
    <p style="color:var(--muted);font-size:13px">Try adjusting your filters or search query.</p>
  </div>
  <?php else: ?>

  <div class="table-wrap" style="overflow-x:auto">
    <table class="data-table" style="width:100%;min-width:1100px">
      <thead>
        <tr>
          <th style="width:46px">#</th>
          <th>Master</th>
          <th>Strategy</th>
          <th>Age</th>
          <th style="width:50px">Activity</th>
          <th>Risk</th>
          <th>Return Total</th>
          <th>Return 7d</th>
          <th style="width:110px">Score</th>
          <th>Followers</th>
          <th>AUM</th>
          <th>Min Dep</th>
          <th style="width:60px">Leaderboard</th>
          <th style="width:70px">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($masters as $i => $m):
          $rank         = $offset + $i + 1;
          $accountType  = $m->account_type ?? 'copy_trading';
          $typeBadgeMap = ['copy_trading'=>['#6c8cff','CT'],'mam'=>['#f59e0b','MAM'],'pamm'=>['#22c55e','PAMM']];
          [$typeColor,$typeLabel] = $typeBadgeMap[$accountType] ?? ['#888','—'];
          $riskColors   = ['low'=>'#22c55e','medium'=>'#f59e0b','high'=>'#ef4444'];
          $riskColor    = $riskColors[$m->risk_level] ?? '#888';
          $ageDays      = (int)round((time() - strtotime($m->created_at)) / 86400);

          // Activity indicator
          $updatedAt    = $m->stats_updated_at ?? $m->created_at;
          $diffHours    = (time() - strtotime($updatedAt)) / 3600;
          if ($diffHours <= 24)       { $actDot = '🔥'; $actTitle = 'Active today'; }
          elseif ($diffHours <= 168)  { $actDot = '<span style="width:10px;height:10px;border-radius:50%;background:#f59e0b;display:inline-block" title="Active within 7 days"></span>'; $actTitle = 'Active 7d'; }
          else                        { $actDot = '<span style="width:10px;height:10px;border-radius:50%;background:#ef4444;display:inline-block" title="Inactive 7d+"></span>'; $actTitle = 'Inactive'; }

          $returnTotal  = (float)($m->return_total_pct ?? 0);
          $return7d     = (float)($m->return_7d_pct ?? 0);
          $score        = min(100, max(0, (int)($m->score ?? 0)));
          $scoreColor   = $score >= 70 ? '#22c55e' : ($score >= 40 ? '#f59e0b' : '#ef4444');

          $displayName  = $m->display_name ?? 'Unknown';
          $nickname     = $m->nickname ?? '';
          $avatar       = $m->profile_picture ?? $m->avatar_url ?? '';
        ?>
        <tr id="lb-row-<?= $m->id ?>">
          <!-- Rank -->
          <td style="font-weight:700;color:var(--muted);text-align:center">
            <?php if ($rank === 1): ?><span style="color:#f59e0b;font-size:16px">🥇</span>
            <?php elseif ($rank === 2): ?><span style="color:#aaa;font-size:16px">🥈</span>
            <?php elseif ($rank === 3): ?><span style="color:#cd7f32;font-size:16px">🥉</span>
            <?php else: ?><?= $rank ?><?php endif; ?>
          </td>

          <!-- Avatar + Name -->
          <td>
            <div style="display:flex;align-items:center;gap:10px">
              <div style="width:38px;height:38px;border-radius:10px;background:<?= $riskColor ?>22;display:flex;align-items:center;justify-content:center;flex-shrink:0;overflow:hidden">
                <?php if ($avatar): ?>
                  <img src="<?= e($avatar) ?>" alt="" style="width:100%;height:100%;object-fit:cover">
                <?php else: ?>
                  <i class="fa-solid fa-crown" style="color:<?= $riskColor ?>;font-size:16px"></i>
                <?php endif; ?>
              </div>
              <div>
                <div style="font-weight:700;font-size:13px;color:var(--fg1)"><?= e($displayName) ?></div>
                <?php if ($nickname): ?><div style="font-size:11px;color:var(--muted)">@<?= e($nickname) ?></div><?php endif; ?>
                <div style="font-size:11px;color:var(--muted)">MT5 #<?= $m->mt5_login ?></div>
              </div>
              <span style="font-size:10px;font-weight:700;padding:2px 6px;border-radius:4px;background:<?= $typeColor ?>22;color:<?= $typeColor ?>;white-space:nowrap"><?= $typeLabel ?></span>
            </div>
          </td>

          <!-- Strategy -->
          <td style="font-size:12px;color:var(--fg2)">
            <?= e(ucwords(str_replace('_',' ', $m->strategy_type ?? 'mixed'))) ?>
          </td>

          <!-- Age -->
          <td style="font-size:12px;color:var(--muted);white-space:nowrap">
            <?= $ageDays ?>d
          </td>

          <!-- Activity -->
          <td style="text-align:center" title="<?= $actTitle ?>">
            <?= $actDot ?>
          </td>

          <!-- Risk Badge -->
          <td>
            <span class="badge" style="background:<?= $riskColor ?>22;color:<?= $riskColor ?>;border:1px solid <?= $riskColor ?>44">
              <?= ucfirst($m->risk_level ?? 'medium') ?>
            </span>
          </td>

          <!-- Return Total -->
          <td style="font-weight:700;font-size:13px;color:<?= $returnTotal >= 0 ? '#22c55e' : '#ef4444' ?>">
            <?= ($returnTotal >= 0 ? '+' : '') ?><?= number_format($returnTotal, 2) ?>%
          </td>

          <!-- Return 7d -->
          <td style="font-size:13px;color:<?= $return7d >= 0 ? '#22c55e' : '#ef4444' ?>">
            <?= ($return7d >= 0 ? '+' : '') ?><?= number_format($return7d, 2) ?>%
          </td>

          <!-- Score progress bar -->
          <td>
            <div style="display:flex;align-items:center;gap:6px">
              <div style="flex:1;height:6px;background:var(--bor);border-radius:3px;overflow:hidden">
                <div style="width:<?= $score ?>%;height:100%;background:<?= $scoreColor ?>;border-radius:3px"></div>
              </div>
              <span style="font-size:12px;font-weight:700;color:<?= $scoreColor ?>;min-width:28px;text-align:right"><?= $score ?></span>
            </div>
          </td>

          <!-- Followers -->
          <td style="font-size:13px;color:var(--fg1);text-align:center">
            <?= number_format($m->followers_count ?? 0) ?>
          </td>

          <!-- AUM -->
          <td style="font-size:13px;font-weight:600;color:var(--fg1)">
            $<?= number_format((float)($m->aum_usd ?? 0), 0) ?>
          </td>

          <!-- Min Deposit -->
          <td style="font-size:12px;color:var(--fg2)">
            $<?= number_format((float)($m->min_balance ?? 0), 0) ?>
          </td>

          <!-- Leaderboard toggle -->
          <td style="text-align:center">
            <button class="btn btn-sm <?= $m->is_on_leaderboard ? 'btn-primary' : 'btn-outline' ?>"
                    onclick="toggleLeaderboard(<?= $m->id ?>, this)"
                    title="<?= $m->is_on_leaderboard ? 'Remove from leaderboard' : 'Add to leaderboard' ?>"
                    style="padding:3px 8px;font-size:11px">
              <i class="fa-solid <?= $m->is_on_leaderboard ? 'fa-eye' : 'fa-eye-slash' ?>"></i>
            </button>
          </td>

          <!-- Actions -->
          <td>
            <div style="display:flex;gap:4px;align-items:center">
              <a href="ct_master_view?id=<?= $m->id ?>" class="btn btn-sm btn-outline" title="View Details" style="padding:3px 8px">
                <i class="fa-solid fa-chart-line"></i>
              </a>
              <button class="btn btn-sm <?= $m->is_blocked ? 'btn-danger' : 'btn-outline' ?>"
                      onclick="toggleBlock(<?= $m->id ?>, this)"
                      title="<?= $m->is_blocked ? 'Unblock' : 'Block' ?>"
                      style="padding:3px 8px">
                <i class="fa-solid <?= $m->is_blocked ? 'fa-lock-open' : 'fa-ban' ?>"></i>
              </button>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination -->
  <?php if ($totalPages > 1): ?>
  <div style="display:flex;justify-content:space-between;align-items:center;margin-top:16px;flex-wrap:wrap;gap:8px">
    <div style="font-size:13px;color:var(--muted)">
      Showing <?= $offset+1 ?>–<?= min($offset+$perPage,$total) ?> of <?= number_format($total) ?> masters
    </div>
    <div style="display:flex;gap:5px;flex-wrap:wrap">
      <?php if ($page > 1): ?>
      <a href="<?= lbPageUrl($page-1) ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-chevron-left"></i> Prev</a>
      <?php endif; ?>
      <?php
      $startP = max(1, $page-2); $endP = min($totalPages, $page+2);
      if ($startP > 1) echo '<a href="'.lbPageUrl(1).'" class="btn btn-sm btn-outline">1</a>';
      if ($startP > 2) echo '<span style="padding:4px 6px;color:var(--muted)">…</span>';
      for ($pp=$startP; $pp<=$endP; $pp++):
      ?>
      <a href="<?= lbPageUrl($pp) ?>" class="btn btn-sm <?= $pp===$page ? 'btn-primary' : 'btn-outline' ?>"><?= $pp ?></a>
      <?php endfor; ?>
      <?php if ($endP < $totalPages-1) echo '<span style="padding:4px 6px;color:var(--muted)">…</span>'; ?>
      <?php if ($endP < $totalPages) echo '<a href="'.lbPageUrl($totalPages).'" class="btn btn-sm btn-outline">'.$totalPages.'</a>'; ?>
      <?php if ($page < $totalPages): ?>
      <a href="<?= lbPageUrl($page+1) ?>" class="btn btn-sm btn-outline">Next <i class="fa-solid fa-chevron-right"></i></a>
      <?php endif; ?>
    </div>
  </div>
  <?php else: ?>
  <div style="font-size:13px;color:var(--muted);margin-top:12px">
    Showing all <?= number_format($total) ?> masters
  </div>
  <?php endif; ?>

  <?php endif; // end if masters empty ?>
</div><!-- /main content -->
</div><!-- /flex row -->

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF = '<?= csrf_token() ?>';

function post(data) {
    data._ajax = 1; data._csrf = CSRF;
    return fetch('', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams(data)
    }).then(r => r.json());
}

function toggleLeaderboard(id, btn) {
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    post({action:'toggle_leaderboard', id}).then(d => {
        if (d.ok) {
            const on = d.is_on_leaderboard;
            btn.className = 'btn btn-sm ' + (on ? 'btn-primary' : 'btn-outline');
            btn.innerHTML = '<i class="fa-solid ' + (on ? 'fa-eye' : 'fa-eye-slash') + '"></i>';
            btn.title     = on ? 'Remove from leaderboard' : 'Add to leaderboard';
            btn.disabled  = false;
            showToast(on ? 'Added to leaderboard' : 'Removed from leaderboard', 'success');
        } else {
            showToast(d.msg || 'Failed', 'error');
            btn.disabled = false; btn.innerHTML = orig;
        }
    }).catch(() => { showToast('Network error','error'); btn.disabled=false; btn.innerHTML=orig; });
}

function toggleBlock(id, btn) {
    const orig     = btn.innerHTML;
    const isBlocked = btn.classList.contains('btn-danger');
    if (!confirm(isBlocked ? 'Unblock this master?' : 'Block this master? They will not appear publicly.')) return;
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
    post({action:'block_master', id}).then(d => {
        if (d.ok) {
            const blocked = d.is_blocked;
            btn.className = 'btn btn-sm ' + (blocked ? 'btn-danger' : 'btn-outline');
            btn.innerHTML = '<i class="fa-solid ' + (blocked ? 'fa-lock-open' : 'fa-ban') + '"></i>';
            btn.title     = blocked ? 'Unblock' : 'Block';
            btn.disabled  = false;
            showToast(blocked ? 'Master blocked' : 'Master unblocked', blocked ? 'warning' : 'success');
        } else {
            showToast(d.msg || 'Failed', 'error');
            btn.disabled = false; btn.innerHTML = orig;
        }
    }).catch(() => { showToast('Network error','error'); btn.disabled=false; btn.innerHTML=orig; });
}

function resetFilters() {
    const type = document.querySelector('input[name="type"]');
    const url  = '?' + (type ? 'type=' + encodeURIComponent(type.value) : '');
    window.location.href = url;
}

// Convert risk[] checkboxes → comma-separated param on submit
document.getElementById('filterForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const form   = this;
    const data   = new FormData(form);
    const params = new URLSearchParams();
    const risks  = [];
    for (const [k, v] of data.entries()) {
        if (k === 'risk[]') { risks.push(v); continue; }
        if (v !== '') params.append(k, v);
    }
    if (risks.length) params.append('risk', risks.join(','));
    params.delete('p');
    window.location.href = '?' + params.toString();
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
