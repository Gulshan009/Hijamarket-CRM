<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

// Recursive tree builder
function buildIbTree(int $parentId, int $depth=0, int $maxDepth=IB_MAX_LEVELS): array {
    if ($depth >= $maxDepth) return [];
    $children = dbRows(
        "SELECT i.*,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS client_count,
            (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id) AS total_comm
         FROM crm_ibs i WHERE i.parent_ib_id=? ORDER BY i.name",
        [$parentId]
    );
    $nodes = [];
    foreach ($children as $node) {
        $node->depth    = $depth;
        $node->children = buildIbTree($node->id, $depth+1, $maxDepth);
        $nodes[] = $node;
    }
    return $nodes;
}

function renderTree(array $nodes, bool $isRoot=false): void {
    if (!$nodes) return;
    echo '<ul class="ib-tree-list'.($isRoot?' root':'').'">';
    foreach ($nodes as $node) {
        $hasKids = !empty($node->children);
        $toggleId = 'ibt'.$node->id;
        echo '<li>';
        echo '<div class="ib-tree-node" onclick="toggle(\''.$toggleId.'\')">';
        echo '<span class="ib-tree-arrow '.($hasKids?'has-kids':'').'" id="arr-'.$toggleId.'">'.($hasKids?'▶':'•').'</span>';
        echo '<div class="ib-tree-info">';
        echo '<span class="ib-name">'.e($node->name).'</span>';
        echo ' <code style="font-size:11px;color:var(--fg2)">'.e($node->referral_code).'</code>';
        echo '<span class="ib-badges">';
        echo '<span class="badge badge-info">'.$node->client_count.' clients</span>';
        echo '<span class="badge badge-green">$'.number_format((float)$node->total_comm,2).' comm</span>';
        echo '<span class="badge badge-'.($node->status==='active'?'green':'red').'">'.e($node->status).'</span>';
        echo '</span>';
        echo '<a href="ib_view.php?id='.$node->id.'" class="btn btn-xs btn-outline" onclick="event.stopPropagation()"><i class="fa-solid fa-eye"></i> View</a>';
        echo '</div>';
        echo '</div>';
        if ($hasKids) {
            echo '<div id="'.$toggleId.'" style="display:none">';
            renderTree($node->children);
            echo '</div>';
        }
        echo '</li>';
    }
    echo '</ul>';
}

$_ibtDemo = isDemoMode() ? ' AND i.is_demo=1' : '';
$_ibtDemoIb = isDemoMode() ? ' AND ib.is_demo=1' : '';

// Build tree starting from top-level IBs (parent_ib_id=0 or NULL)
$topLevel = dbRows(
    "SELECT i.*,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS client_count,
        (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=i.id) AS total_comm
     FROM crm_ibs i WHERE (i.parent_ib_id IS NULL OR i.parent_ib_id=0)$_ibtDemo ORDER BY i.name"
);
foreach ($topLevel as $ib) {
    $ib->depth    = 0;
    $ib->children = buildIbTree($ib->id, 1);
}

// Stats
$totalIbs       = dbCount("SELECT COUNT(*) FROM crm_ibs WHERE 1=1".str_replace(' AND i.', ' AND ', $_ibtDemo));
$activeIbs      = dbCount("SELECT COUNT(*) FROM crm_ibs WHERE status='active'".str_replace(' AND i.', ' AND ', $_ibtDemo));
$totalIbComm    = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions".(isDemoMode()?' WHERE ib_id IN (SELECT id FROM crm_ibs WHERE is_demo=1)':''));
$pendingIbWd    = dbCount("SELECT COUNT(*) FROM crm_ib_withdrawals WHERE status='pending'".(isDemoMode()?' AND ib_id IN (SELECT id FROM crm_ibs WHERE is_demo=1)':''));

// ── Table view variables ──────────────────────────────────────────────────
$view    = $_GET['view'] ?? 'tree';
$search  = trim($_GET['q'] ?? '');
$sort    = $_GET['sort'] ?? 'name';
$dir     = ($_GET['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 25;
$vSorts  = ['name'=>'ib.name','email'=>'ib.email','clients'=>'client_count','earned'=>'total_earned','status'=>'ib.status','joined'=>'ib.created_at'];
$sortCol = $vSorts[$sort] ?? 'ib.name';
$ftWhere = 'WHERE 1=1'.$_ibtDemoIb; $ftParams = [];
if ($search) { $ftWhere .= ' AND (ib.name LIKE ? OR ib.email LIKE ? OR ib.referral_code LIKE ?)'; $s = "%$search%"; $ftParams = [$s,$s,$s]; }
$flatTotal = (int)dbVal("SELECT COUNT(*) FROM crm_ibs ib $ftWhere", $ftParams);
$flatIbs   = ($view === 'table') ? dbRows("
    SELECT ib.*, ib2.name AS parent_name,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=ib.id) AS client_count,
        (SELECT COUNT(*) FROM crm_ibs sub WHERE sub.parent_ib_id=ib.id) AS sub_ib_count,
        (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=ib.id) AS total_earned,
        (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=ib.id AND ic.status='pending') AS pending_comm
    FROM crm_ibs ib LEFT JOIN crm_ibs ib2 ON ib2.id=ib.parent_ib_id
    $ftWhere ORDER BY $sortCol $dir
    LIMIT $perPage OFFSET ".(($page-1)*$perPage), $ftParams) : [];
$flatPages = max(1, ceil($flatTotal / $perPage));

$pageTitle='IB Network Tree'; $pageSection='ib_tree';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-sitemap"></i>IB Network Tree</h1></div>
  <div class="flex-row">
    <a href="?view=tree<?= $search?'&q='.urlencode($search):'' ?>" class="btn btn-outline<?= $view==='tree'?' btn-primary':'' ?>"><i class="fa-solid fa-sitemap"></i> Tree</a>
    <a href="?view=table<?= $search?'&q='.urlencode($search):'' ?>" class="btn btn-outline<?= $view==='table'?' btn-primary':'' ?>"><i class="fa-solid fa-table-list"></i> Table</a>
    <a href="ib_commission_regen.php" class="btn btn-outline" style="border-color:var(--ora);color:var(--ora)"><i class="fa-solid fa-arrows-rotate"></i> Regen Commissions</a>
    <a href="ib_group_commissions.php" class="btn btn-outline"><i class="fa-solid fa-table-cells"></i> Lot Rates</a>
  </div>
</div>

<!-- Stats row -->
<div class="stats-grid">
  <div class="stat-card blue"><div class="val"><?= $totalIbs ?></div><div class="lbl">Total IBs</div></div>
  <div class="stat-card green"><div class="val"><?= $activeIbs ?></div><div class="lbl">Active IBs</div></div>
  <div class="stat-card"><div class="val">$<?= number_format($totalIbComm,2) ?></div><div class="lbl">Total Commissions Paid</div></div>
  <div class="stat-card orange"><div class="val"><?= $pendingIbWd ?></div><div class="lbl">Pending IB Withdrawals</div></div>
</div>

<!-- Search bar (both views) -->
<div class="card" style="margin-bottom:14px">
  <div style="padding:12px 16px">
    <form method="get" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <input type="hidden" name="view" value="<?= e($view) ?>">
      <input type="text" name="q" class="form-control" placeholder="Search name / email / referral code…" value="<?= e($search) ?>" style="flex:1;max-width:320px">
      <button type="submit" class="btn btn-outline"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
      <?php if($search): ?><a href="?view=<?= e($view) ?>" class="btn btn-outline">Clear</a><?php endif; ?>
      <span style="margin-left:auto;color:var(--fg2);font-size:.85rem"><?= number_format($flatTotal) ?> IB partner<?= $flatTotal!=1?'s':'' ?></span>
    </form>
  </div>
</div>

<?php if($view === 'table'): ?>
<!-- ── Flat Table View ─────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-table-list"></i>All IB Partners</h2></div>
  <?php if(!$flatIbs): ?>
  <div class="empty"><i class="fa-solid fa-handshake"></i><p>No IB partners found.</p></div>
  <?php else: ?>
  <?php
  function thSortIbTree($label, $key, $cur, $curDir, $search, $extra='') {
      $nd  = ($cur===$key && $curDir==='DESC') ? 'asc' : 'desc';
      $ico = $cur===$key ? ($curDir==='DESC'?'▼':'▲') : '';
      $q   = $search ? '&q='.urlencode($search) : '';
      echo '<th'.($extra?' '.$extra:'').'><a href="?view=table&sort='.$key.'&dir='.$nd.$q.'" style="color:inherit;text-decoration:none;white-space:nowrap">'
           .htmlspecialchars($label).' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
  }
  ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th style="width:46px">#</th>
      <?php thSortIbTree('Name','name',$sort,$dir,$search) ?>
      <?php thSortIbTree('Email','email',$sort,$dir,$search) ?>
      <th>Country</th>
      <th>Ref Code</th>
      <th>Parent IB</th>
      <?php thSortIbTree('Clients','clients',$sort,$dir,$search,'style="text-align:right"') ?>
      <th style="text-align:center">Sub-IBs</th>
      <?php thSortIbTree('Earned','earned',$sort,$dir,$search,'style="text-align:right"') ?>
      <th style="text-align:right">Pending</th>
      <?php thSortIbTree('Status','status',$sort,$dir,$search) ?>
      <?php thSortIbTree('Joined','joined',$sort,$dir,$search) ?>
      <th></th>
    </tr></thead>
    <tbody>
    <?php foreach($flatIbs as $ib): ?>
    <tr>
      <td style="color:var(--fg3);font-size:.8rem"><?= $ib->id ?></td>
      <td style="font-weight:600"><?= e($ib->name) ?></td>
      <td style="font-size:.83rem;color:var(--fg2)"><?= e($ib->email) ?></td>
      <td style="font-size:.82rem"><?= e($ib->country??'—') ?></td>
      <td><code style="font-size:.8rem"><?= e($ib->referral_code??'—') ?></code></td>
      <td style="font-size:.82rem;color:var(--fg2)"><?= $ib->parent_name ? e($ib->parent_name) : '<span style="color:var(--fg3)">—</span>' ?></td>
      <td style="text-align:right;font-weight:600"><?= number_format((int)$ib->client_count) ?></td>
      <td style="text-align:center"><?= (int)$ib->sub_ib_count ?></td>
      <td style="text-align:right;font-weight:600;color:var(--green)"><?= money($ib->total_earned) ?></td>
      <td style="text-align:right;color:var(--ora)"><?= money($ib->pending_comm) ?></td>
      <td><?= badge($ib->status) ?></td>
      <td style="font-size:.8rem;color:var(--fg2)"><?= date('d M Y',strtotime($ib->created_at)) ?></td>
      <td><a href="ib_view.php?id=<?= $ib->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-eye"></i> View</a></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if($flatPages > 1): ?>
  <div class="pg">
    <div class="pg-info">Page <?= $page ?> of <?= $flatPages ?></div>
    <div class="pg-btns">
      <?php for($i=max(1,$page-3);$i<=min($flatPages,$page+3);$i++): ?>
      <a href="?view=table&sort=<?= urlencode($sort) ?>&dir=<?= strtolower($dir) ?>&q=<?= urlencode($search) ?>&p=<?= $i ?>"
         class="pg-btn<?= $i===$page?' active':'' ?>"><?= $i ?></a>
      <?php endfor; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<?php else: ?>
<!-- ── Tree View ──────────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-network-wired"></i>IB Hierarchy</h2>
    <div class="flex-row">
      <button class="btn btn-sm btn-outline" onclick="expandAll()"><i class="fa-solid fa-plus"></i> Expand All</button>
      <button class="btn btn-sm btn-outline" onclick="collapseAll()"><i class="fa-solid fa-minus"></i> Collapse All</button>
    </div>
  </div>

  <?php if(!$topLevel): ?>
  <div class="empty"><i class="fa-solid fa-sitemap"></i><p>No IB partners registered yet.</p></div>
  <?php else: ?>
  <div class="card-padded">
    <?php renderTree($topLevel, true); ?>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<style>
.ib-tree-list{list-style:none;margin:0;padding:0}
.ib-tree-list.root>li{border-bottom:1px solid var(--bor)}
.ib-tree-list:not(.root){padding-left:24px;border-left:2px solid rgba(108,140,255,.2);margin-left:14px}
.ib-tree-node{display:flex;align-items:center;gap:10px;padding:10px 8px;border-radius:8px;cursor:pointer;transition:.15s}
.ib-tree-node:hover{background:rgba(255,255,255,.03)}
.ib-tree-arrow{width:16px;font-size:10px;color:var(--fg2);flex-shrink:0;transition:.2s;user-select:none}
.ib-tree-arrow.has-kids{color:var(--acc)}
.ib-tree-arrow.open{transform:rotate(90deg)}
.ib-tree-info{display:flex;align-items:center;gap:8px;flex:1;flex-wrap:wrap}
.ib-name{font-weight:600;font-size:13px}
.ib-badges{display:flex;gap:4px;flex-wrap:wrap}
.btn-xs{padding:3px 8px;font-size:11px;border-radius:5px}
/* Mobile responsiveness */
@media(max-width:768px){
  .ib-tree-list:not(.root){padding-left:14px;margin-left:6px}
  .ib-tree-node{gap:8px;padding:10px 6px}
  .ib-tree-info{flex-direction:column;align-items:flex-start;gap:4px}
  .ib-badges{gap:3px}
  .ib-name{font-size:12.5px}
}
@media(max-width:420px){
  .ib-tree-list:not(.root){padding-left:10px;margin-left:4px}
  .ib-tree-node{padding:8px 4px;gap:6px}
  .ib-tree-info code{font-size:10px}
  .ib-badges .badge{font-size:10px;padding:2px 6px}
  .btn-xs{padding:3px 6px;font-size:10px}
}
</style>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function toggle(id){
  const el=document.getElementById(id);
  const arr=document.getElementById('arr-'+id);
  if(!el)return;
  const open=el.style.display==='none';
  el.style.display=open?'block':'none';
  if(arr)arr.classList.toggle('open',open);
}
function expandAll(){
  document.querySelectorAll('[id^="ibt"]').forEach(el=>{
    if(el.tagName==='DIV'){el.style.display='block';const a=document.getElementById('arr-'+el.id);if(a)a.classList.add('open')}
  });
}
function collapseAll(){
  document.querySelectorAll('[id^="ibt"]').forEach(el=>{
    if(el.tagName==='DIV'){el.style.display='none';const a=document.getElementById('arr-'+el.id);if(a)a.classList.remove('open')}
  });
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
