﻿<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

$search      = trim($_GET['q']??'');
$levelFilter = (int)($_GET['lvl']??0);  // 0 = all
$page        = max(1,(int)($_GET['p']??1));
$perPage     = 50;

// â"€â"€ Recursive IB-tree: walk downline IBs up to 20 levels deep â"€â"€
// Level 1 = current IB's own clients
// Level 2 = clients of direct sub-IBs, etc.
$treeStmt = $crm_db->prepare("
    WITH RECURSIVE ib_tree AS (
        SELECT id, 0 AS lvl FROM crm_ibs WHERE id = :ibid
        UNION ALL
        SELECT i.id, t.lvl + 1
        FROM   crm_ibs i JOIN ib_tree t ON i.parent_ib_id = t.id
        WHERE  t.lvl < 19
    )
    SELECT id, lvl+1 AS level FROM ib_tree
");
$treeStmt->execute([':ibid' => $ib->id]);
$treeRows = $treeStmt->fetchAll(PDO::FETCH_ASSOC);

$ibLevelMap = [];  // ib_id => level
$levelIbMap = [];  // level => [ib_id, ...]
$maxLevel   = 0;
foreach ($treeRows as $row) {
    $ibLevelMap[(int)$row['id']] = (int)$row['level'];
    $levelIbMap[(int)$row['level']][] = (int)$row['id'];
    if ((int)$row['level'] > $maxLevel) $maxLevel = (int)$row['level'];
}

// â"€â"€ Level summary stats â"€â"€
$levelStats = [];
if ($ibLevelMap) {
    $ph = implode(',', array_keys($ibLevelMap));
    $statRows = $crm_db->query("
        SELECT c.ib_id,
               COUNT(DISTINCT c.id) AS cnt,
               COALESCE(SUM(CASE WHEN d.status='approved' THEN d.amount ELSE 0 END),0) AS dep_total
        FROM crm_clients c
        LEFT JOIN crm_deposits d ON d.client_id = c.id
        WHERE c.ib_id IN($ph)
        GROUP BY c.ib_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($statRows as $r) {
        $lvl = $ibLevelMap[(int)$r['ib_id']] ?? 0;
        if (!isset($levelStats[$lvl])) $levelStats[$lvl] = ['cnt'=>0,'dep'=>0];
        $levelStats[$lvl]['cnt'] += (int)$r['cnt'];
        $levelStats[$lvl]['dep'] += (float)$r['dep_total'];
    }
    ksort($levelStats);
}
$totalClients = array_sum(array_column($levelStats, 'cnt'));

// â"€â"€ Build filtered WHERE + fetch rows â"€â"€
$allIbIds = array_keys($ibLevelMap) ?: [0];
$activeIds = ($levelFilter > 0 && isset($levelIbMap[$levelFilter]))
    ? $levelIbMap[$levelFilter]
    : $allIbIds;
$ph2    = implode(',', $activeIds);
$_ibcldc = isDemoMode() ? ' AND c.is_demo=1' : '';
$where  = "WHERE c.ib_id IN($ph2)$_ibcldc";
$params = [];
if ($search) {
    $where .= ' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)';
    $s = "%$search%";
    $params = [$s, $s, $s];
}

$total = $ibLevelMap ? (int)dbVal("SELECT COUNT(*) FROM crm_clients c $where", $params) : 0;
$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);
$offset = ($page - 1) * $perPage;

// Build CASE expression to inject level into each client row
$lvlCase = 'CASE';
foreach ($ibLevelMap as $ibId => $lvl) $lvlCase .= " WHEN c.ib_id=$ibId THEN $lvl";
$lvlCase .= ' ELSE 0 END';

$clients = $ibLevelMap ? dbRows(
    "SELECT c.id, c.first_name, c.last_name, c.email, c.country, c.status, c.kyc_status,
            c.mt5_login, c.created_at, c.ib_id,
            $lvlCase AS client_level,
            COALESCE((SELECT SUM(d.amount) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved'),0) AS total_dep,
            COALESCE((SELECT SUM(w.amount) FROM crm_withdrawals w WHERE w.client_id=c.id AND w.status='approved'),0) AS total_wd,
            COALESCE((SELECT SUM(ic.amount) FROM crm_ib_commissions ic WHERE ic.client_id=c.id AND ic.ib_id=?),0) AS my_commission,
            COALESCE((SELECT SUM(ic.lots) FROM crm_ib_commissions ic WHERE ic.client_id=c.id AND ic.commission_type='trade'),0) AS total_lots
     FROM crm_clients c $where
     ORDER BY client_level ASC, c.created_at DESC
     LIMIT $perPage OFFSET $offset",
    array_merge([$ib->id], $params)
) : [];
$pages = max(1,ceil($total/$perPage));

// â"€â"€ MT5 accounts for this page â"€â"€
$clientIds = array_map(fn($c) => (int)$c->id, $clients);
$mt5Map = [];
if ($clientIds) {
    $ph3 = implode(',', $clientIds);
    $accts = dbRows("SELECT client_id, mt5_login FROM crm_client_accounts WHERE client_id IN($ph3) AND mt5_login>0 AND status='active' ORDER BY is_primary DESC", []);
    foreach ($accts as $a) $mt5Map[(int)$a->client_id][] = (int)$a->mt5_login;
    foreach ($clients as $c) {
        if ($c->mt5_login && !in_array((int)$c->mt5_login, $mt5Map[(int)$c->id] ?? []))
            $mt5Map[(int)$c->id][] = (int)$c->mt5_login;
    }
}
$allLogins = array_unique(array_merge(...array_values($mt5Map ?: [[]])));

// Level badge colours (cycles)
$lvlColors = ['var(--acc)','var(--green)','var(--ora)','#a78bfa','#22d3ee','#fb7185','#34d399','#fbbf24','#60a5fa','#f472b6'];

$pageTitle = 'My Clients'; $pageSection = 'clients';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-users"></i> My Network Clients</h1>
    <div class="breadcrumb">All clients across your IB downline &mdash; <?= $maxLevel ?> level<?= $maxLevel!=1?'s':'' ?> deep</div>
  </div>
  <div style="font-size:.85rem;color:var(--fg2)"><?= number_format($totalClients) ?> total clients</div>
</div>

<!-- â"€â"€ Level summary cards â"€â"€ -->
<?php if($levelStats): ?>
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:18px">
  <a href="?q=<?= urlencode($search) ?>&lvl=0" style="text-decoration:none">
    <div class="stat-card <?= $levelFilter===0?'blue':'' ?>" style="min-width:120px;cursor:pointer">
      <div class="val"><?= number_format($totalClients) ?></div>
      <div class="lbl">All Levels</div>
    </div>
  </a>
  <?php foreach($levelStats as $lvl => $st):
    $lc = $lvlColors[($lvl-1) % count($lvlColors)];
    $active = $levelFilter === $lvl;
  ?>
  <a href="?q=<?= urlencode($search) ?>&lvl=<?= $lvl ?>" style="text-decoration:none">
    <div style="min-width:110px;cursor:pointer;background:var(--bg2);border:2px solid <?= $active ? $lc : 'var(--bor)' ?>;border-radius:12px;padding:12px 14px;text-align:center;transition:border-color .15s">
      <div style="font-size:1.35rem;font-weight:700;color:<?= $lc ?>"><?= number_format($st['cnt']) ?></div>
      <div style="font-size:.73rem;font-weight:700;color:var(--fg2);margin:2px 0 1px">Level <?= $lvl ?></div>
      <div style="font-size:.7rem;color:var(--fg3)"><?= money($st['dep']) ?></div>
    </div>
  </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- â"€â"€ Filter bar â"€â"€ -->
<div class="card" style="margin-bottom:14px">
  <div style="padding:12px 16px">
    <form method="get" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <input type="text" name="q" class="form-control" placeholder="Search name / emailâ€¦" value="<?= e($search) ?>" style="max-width:260px">
      <?php if($levelStats): ?>
      <select name="lvl" class="form-control" style="max-width:170px" onchange="this.form.submit()">
        <option value="0" <?= $levelFilter===0?'selected':'' ?>>All Levels</option>
        <?php foreach(array_keys($levelStats) as $lvl): ?>
        <option value="<?= $lvl ?>" <?= $levelFilter===$lvl?'selected':'' ?>>
          Level <?= $lvl ?> (<?= number_format($levelStats[$lvl]['cnt']) ?>)
        </option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
      <button type="submit" class="btn btn-outline"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
      <?php if($search || $levelFilter): ?><a href="clients.php" class="btn btn-outline">Clear</a><?php endif; ?>
      <span style="margin-left:auto;color:var(--fg2);font-size:.85rem"><?= number_format($total) ?> client(s)</span>
    </form>
  </div>
</div>

<!-- â"€â"€ Client Table â"€â"€ -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i>
      <?php if($levelFilter): ?>Level <?= $levelFilter ?> Clients
      <?php else: ?>All Network Clients<?php endif; ?>
    </h2>
    <?php if($allLogins): ?>
    <span style="font-size:.78rem;color:var(--fg3)" id="mt5-load-status"><i class="fa-solid fa-circle-notch fa-spin"></i> Loading MT5â€¦</span>
    <?php endif; ?>
  </div>

  <?php if(!$clients): ?>
  <div class="empty"><i class="fa-solid fa-user-group"></i><p>No clients found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr>
        <th style="width:56px">Level</th>
        <th>Name</th><th>Email</th><th>Country</th>
        <th>MT5 Login</th>
        <th style="color:var(--green)">Balance</th>
        <th style="color:#38bdf8">Equity</th>
        <th>Open P&amp;L</th>
        <th>Status</th><th>KYC</th>
        <th>Deposits</th>
        <th>Withdrawals</th>
        <th style="color:#a78bfa">Lots Traded</th>
        <th>My Comm.</th><th>Joined</th>
      </tr></thead>
      <tbody>
      <?php foreach($clients as $c):
        $lvl    = (int)$c->client_level;
        $logins = $mt5Map[(int)$c->id] ?? [];
        $lc     = $lvlColors[($lvl-1) % count($lvlColors)];
      ?>
      <tr data-client="<?= $c->id ?>">
        <td style="text-align:center">
          <span title="Level <?= $lvl ?>" style="display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:50%;background:<?= $lc ?>22;color:<?= $lc ?>;font-size:.73rem;font-weight:700;border:1px solid <?= $lc ?>55">L<?= $lvl ?></span>
        </td>
        <td style="font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></td>
        <td style="font-size:.83rem;color:var(--fg2)"><?= e($c->email) ?></td>
        <td style="font-size:.83rem;color:var(--fg2)"><?= e($c->country??' - ') ?></td>
        <td>
          <?php if($logins): foreach($logins as $ml): ?>
            <code class="mt5-login-tag" style="display:block;font-size:.81rem"><?= $ml ?></code>
          <?php endforeach; else: ?><span style="color:var(--fg3)"> - </span><?php endif; ?>
        </td>
        <td style="font-weight:600;color:var(--green)">
          <?php if($logins): foreach($logins as $ml): ?>
            <span class="mt5-val mt5-balance-<?= $ml ?>" style="display:block;font-size:.83rem"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.7rem;color:var(--fg3)"></i></span>
          <?php endforeach; else: ?> - <?php endif; ?>
        </td>
        <td style="font-weight:600;color:#38bdf8">
          <?php if($logins): foreach($logins as $ml): ?>
            <span class="mt5-val mt5-equity-<?= $ml ?>" style="display:block;font-size:.83rem"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.7rem;color:var(--fg3)"></i></span>
          <?php endforeach; else: ?> - <?php endif; ?>
        </td>
        <td>
          <?php if($logins): foreach($logins as $ml): ?>
            <span class="mt5-val mt5-profit-<?= $ml ?>" style="display:block;font-size:.83rem"><i class="fa-solid fa-circle-notch fa-spin" style="font-size:.7rem;color:var(--fg3)"></i></span>
          <?php endforeach; else: ?> - <?php endif; ?>
        </td>
        <td><?= badge($c->status) ?></td>
        <td><?= badge($c->kyc_status) ?></td>
        <td style="font-weight:600;color:var(--green)"><?= money($c->total_dep) ?></td>
        <td style="font-size:.83rem;color:#ef4444;font-weight:600"><?= $c->total_wd > 0 ? money($c->total_wd) : '—' ?></td>
        <td style="font-weight:700;color:#a78bfa;font-size:.85rem"><?= $c->total_lots > 0 ? number_format((float)$c->total_lots, 2) : '—' ?></td>
        <td style="font-weight:600;color:var(--ora)"><?= money($c->my_commission) ?></td>
        <td style="font-size:.8rem;color:var(--fg2)"><?= date('d M Y', strtotime($c->created_at)) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if($pages>1): ?>
  <div class="pg">
    <div class="pg-info">Page <?= $page ?> of <?= $pages ?></div>
    <div class="pg-btns">
      <?php for($i=1;$i<=$pages;$i++): ?>
      <a href="?q=<?= urlencode($search) ?>&lvl=<?= $levelFilter ?>&p=<?= $i ?>" class="pg-btn<?= $i==$page?' active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php if($allLogins): ?>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  var logins = <?= json_encode(array_values($allLogins)) ?>;
  if(!logins.length) return;
  function fmtMoney(n){ return (n>=0?'$':'-$')+Math.abs(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}); }
  function fmtProfit(n){
    var s=fmtMoney(n), col=n>0?'var(--green)':n<0?'#f87171':'var(--fg2)', arrow=n>0?'â–²':n<0?'â–¼':'';
    return '<span style="color:'+col+'">'+arrow+s+'</span>';
  }
  fetch('<?= IB_BASE ?>/ajax_mt5_bulk.php?logins='+logins.join(','))
    .then(r=>r.json())
    .then(function(data){
      logins.forEach(function(login){
        var d=data[login], na='<span style="color:var(--fg3);font-size:.75rem">N/A</span>';
        document.querySelectorAll('.mt5-balance-'+login).forEach(el=>el.innerHTML=d?fmtMoney(d.balance):na);
        document.querySelectorAll('.mt5-equity-'+login).forEach(el=>el.innerHTML=d?fmtMoney(d.equity):na);
        document.querySelectorAll('.mt5-profit-'+login).forEach(el=>el.innerHTML=d?fmtProfit(d.profit):na);
      });
      var st=document.getElementById('mt5-load-status'); if(st) st.remove();
    })
    .catch(function(){
      document.querySelectorAll('.mt5-val').forEach(el=>el.innerHTML='<span style="color:var(--fg3);font-size:.75rem"> - </span>');
      var st=document.getElementById('mt5-load-status');
      if(st) st.innerHTML='<span style="color:#f87171">MT5 offline</span>';
    });
})();
</script>
<?php endif; ?>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
