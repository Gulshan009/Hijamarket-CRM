<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// Build downline tree for this IB
function buildDownline(int $ibId, int $depth=0, int $maxDepth=IB_MAX_LEVELS): array {
    if ($depth >= $maxDepth) return [];
    $children = dbRows(
        "SELECT i.id,i.name,i.email,i.referral_code,i.status,i.created_at,
            (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS direct_clients,
            (SELECT COALESCE(SUM(ic.amount),0) FROM crm_ib_commissions ic
             INNER JOIN crm_clients cl ON cl.id=ic.client_id
             WHERE ic.ib_id=? AND cl.ib_id=i.id) AS my_comm_from
         FROM crm_ibs i WHERE i.parent_ib_id=? ORDER BY i.created_at DESC",
        [$ibId, $ibId]
    );
    foreach ($children as $c) {
        $c->depth    = $depth;
        $c->children = buildDownline($c->id, $depth+1, $maxDepth);
    }
    return $children;
}

function renderDownline(array $nodes): void {
    if (!$nodes) return;
    echo '<ul class="dl-list">';
    foreach ($nodes as $n) {
        $hasKids = !empty($n->children);
        $tid = 'dn'.$n->id;
        $kycVal = $n->kyc_status ?? ($n->status === 'active' ? 'approved' : 'pending');
        $kycLabel = match($kycVal) { 'approved'=>'✅ KYC', 'pending'=>'⏳ Pending', 'rejected'=>'🚫 Rejected', default=>'❓ None' };
        $kycColor = match($kycVal) { 'approved'=>'#10b981', 'pending'=>'#f59e0b', 'rejected'=>'#ef4444', default=>'#6b7280' };
        echo '<li>';
        echo '<div class="dl-node" onclick="toggle(\''.$tid.'\')" data-name="'.htmlspecialchars(strtolower($n->name),ENT_QUOTES).'" data-email="'.htmlspecialchars(strtolower($n->email??''),ENT_QUOTES).'">';
        echo '<span class="dl-arrow '.($hasKids?'has-kids':'').'" id="arr-'.$tid.'">'.($hasKids?'▶':'•').'</span>';
        echo '<div class="dl-info">';
        echo '<span class="dl-name">'.e($n->name).'</span>';
        echo ' <code style="font-size:11px;color:var(--fg2)">'.e($n->referral_code).'</code>';
        echo '<div class="dl-meta">';
        echo '<span class="badge badge-'.($n->status==='active'?'green':'red').'">'.e($n->status).'</span>';
        echo '<span data-kyc="'.htmlspecialchars($kycVal,ENT_QUOTES).'" style="font-size:11px;font-weight:600;color:'.$kycColor.'">'.$kycLabel.'</span>';
        echo '<span style="font-size:11px;color:var(--fg2)">Joined '.date('d M Y',strtotime($n->created_at)).'</span>';
        echo '<span style="font-size:11px;color:var(--fg2)">'.$n->direct_clients.' clients</span>';
        if ((float)$n->my_comm_from > 0) echo '<span class="badge badge-green">Your comm: $'.number_format((float)$n->my_comm_from,2).'</span>';
        echo '</div>';
        echo '</div></div>';
        if ($hasKids) {
            echo '<div id="'.$tid.'" style="display:none">';
            renderDownline($n->children);
            echo '</div>';
        }
        echo '</li>';
    }
    echo '</ul>';
}

$tree = buildDownline($ib->id);

// Count total downline
function countNodes(array $nodes): int {
    $c=0; foreach($nodes as $n){$c++;$c+=countNodes($n->children);} return $c;
}
$totalDownline = countNodes($tree);

// Direct sub-IBs
$directIbs = dbCount("SELECT COUNT(*) FROM crm_ibs WHERE parent_ib_id=? AND status='active'",[$ib->id]);
$totalClients = dbCount("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?",[$ib->id]);
$totalEarned  = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions WHERE ib_id=?",[$ib->id]);

$pageTitle='My Network'; $pageSection='network';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-sitemap"></i>My IB Network</h1></div></div>

<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card blue"><div class="val"><?= $directIbs ?></div><div class="lbl">Direct Sub-IBs</div></div>
  <div class="stat-card"><div class="val"><?= $totalDownline ?></div><div class="lbl">Total Downline IBs</div></div>
  <div class="stat-card green"><div class="val"><?= $totalClients ?></div><div class="lbl">My Direct Clients</div></div>
  <div class="stat-card"><div class="val">$<?= number_format($totalEarned,2) ?></div><div class="lbl">Total Earned</div></div>
</div>

<!-- Share link -->
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><i class="fa-solid fa-link"></i>Your Referral Link</h2></div>
  <div class="card-padded flex-row" style="align-items:center;flex-wrap:wrap">
    <?php
      $refLink = USER_URL.'/register?ref='.urlencode($ib->referral_code);
    ?>
    <input type="text" id="reflink" value="<?= e($refLink) ?>" readonly class="form-control" style="flex:1;min-width:0;font-size:12px;font-family:monospace">
    <button class="btn btn-primary" onclick="copyLink()"><i class="fa-solid fa-copy"></i> Copy</button>
  </div>
</div>

<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-network-wired"></i>Network Tree</h2>
    <div class="flex-row" style="gap:8px;flex-wrap:wrap">
      <div style="position:relative;min-width:180px">
        <input type="text" id="tree-search" placeholder="Search name, email, code…" class="form-control" style="padding-left:32px;height:32px;font-size:12px"
               oninput="filterTree(this.value)">
        <i class="fa-solid fa-magnifying-glass" style="position:absolute;left:10px;top:50%;transform:translateY(-50%);color:var(--fg2);font-size:12px"></i>
      </div>
      <select id="kyc-filter" class="form-control" style="height:32px;font-size:12px;width:140px" onchange="filterTree(document.getElementById('tree-search').value)">
        <option value="">All KYC Status</option>
        <option value="approved">✅ KYC Approved</option>
        <option value="pending">⏳ KYC Pending</option>
        <option value="none">❌ No KYC</option>
        <option value="rejected">🚫 KYC Rejected</option>
      </select>
      <button class="btn btn-sm btn-outline" onclick="expandAll()"><i class="fa-solid fa-plus"></i> Expand All</button>
      <button class="btn btn-sm btn-outline" onclick="collapseAll()"><i class="fa-solid fa-minus"></i> Collapse All</button>
      <span id="tree-count" style="font-size:12px;color:var(--fg2);align-self:center"></span>
    </div>
  </div>

  <?php if(!$tree): ?>
  <div class="empty"><i class="fa-solid fa-users"></i><p>No sub-IBs in your network yet. Share your referral link to grow your team.</p></div>
  <?php else: ?>
  <div class="card-padded" id="tree-container">
    <?php renderDownline($tree); ?>
  </div>
  <div id="tree-empty" style="display:none;padding:30px;text-align:center;color:var(--fg2)">
    <i class="fa-solid fa-magnifying-glass" style="font-size:24px;margin-bottom:10px"></i>
    <div>No network members match your search.</div>
  </div>
  <?php endif; ?>
</div>

<style>
.dl-list{list-style:none;margin:0;padding:0}
.dl-list + .dl-list,.dl-list .dl-list{padding-left:22px;border-left:2px solid rgba(108,140,255,.2);margin-left:14px;margin-top:4px}
.dl-node{display:flex;align-items:flex-start;gap:10px;padding:9px 8px;border-radius:8px;cursor:pointer;transition:.15s}
.dl-node:hover{background:rgba(255,255,255,.03)}
.dl-arrow{width:14px;font-size:10px;color:var(--fg2);flex-shrink:0;margin-top:3px;transition:.2s;user-select:none}
.dl-arrow.has-kids{color:var(--acc)}
.dl-arrow.open{transform:rotate(90deg)}
.dl-info{flex:1}
.dl-name{font-weight:600;font-size:13px}
.dl-meta{display:flex;gap:6px;flex-wrap:wrap;margin-top:4px;align-items:center}
/* Mobile responsiveness */
@media(max-width:768px){
  .dl-list .dl-list{padding-left:14px;margin-left:6px}
  .dl-node{gap:8px;padding:8px 6px}
  .dl-info{font-size:12.5px}
  .dl-meta{gap:4px}
}
@media(max-width:420px){
  .dl-list .dl-list{padding-left:10px;margin-left:4px}
  .dl-node{padding:7px 4px;gap:6px}
  .dl-info code{font-size:10px}
  .dl-meta .badge{font-size:10px;padding:2px 6px}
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
function expandAll(){document.querySelectorAll('[id^="dn"]').forEach(el=>{if(el.tagName==='DIV'){el.style.display='block';const a=document.getElementById('arr-'+el.id);if(a)a.classList.add('open')}})}
function collapseAll(){document.querySelectorAll('[id^="dn"]').forEach(el=>{if(el.tagName==='DIV'){el.style.display='none';const a=document.getElementById('arr-'+el.id);if(a)a.classList.remove('open')}})}
function copyLink(){
  const inp=document.getElementById('reflink');
  inp.select();document.execCommand('copy');
  const btn=inp.nextElementSibling;
  const orig=btn.innerHTML;btn.innerHTML='<i class="fa-solid fa-check"></i> Copied!';
  setTimeout(()=>btn.innerHTML=orig,2000);
}

// ── Tree search + KYC filter ───────────────────────────────────────────────
function filterTree(query) {
  const q = (query||'').toLowerCase().trim();
  const kycFilter = (document.getElementById('kyc-filter')||{}).value || '';
  const allNodes = document.querySelectorAll('#tree-container .dl-node');
  let visibleCount = 0;

  allNodes.forEach(function(node) {
    const name  = (node.dataset.name  || '').toLowerCase();
    const email = (node.dataset.email || '').toLowerCase();
    const code  = (node.querySelector('code')||{}).textContent || '';
    const text  = name + ' ' + email + ' ' + code;
    const kycBadge = node.querySelector('[data-kyc]');
    const nodeKyc  = kycBadge ? kycBadge.dataset.kyc : '';

    const textMatch = !q || text.includes(q);
    const kycMatch  = !kycFilter || nodeKyc === kycFilter;

    const li = node.closest('li');
    if (li) {
      li.style.display = textMatch && kycMatch ? '' : 'none';
      if (textMatch && kycMatch) {
        visibleCount++;
        // Expand parents
        let parent = li.parentElement;
        while (parent) {
          if (parent.tagName === 'DIV' && parent.id && parent.id.startsWith('dn')) {
            parent.style.display = 'block';
            const arr = document.getElementById('arr-'+parent.id);
            if (arr) arr.classList.add('open');
          }
          if (parent.id === 'tree-container') break;
          parent = parent.parentElement;
        }
      }
    }
  });

  const cnt = document.getElementById('tree-count');
  if (cnt) cnt.textContent = (q||kycFilter) ? visibleCount+' result(s)' : '';

  const empty = document.getElementById('tree-empty');
  const cont  = document.getElementById('tree-container');
  if (empty && cont) {
    empty.style.display = (q||kycFilter) && visibleCount===0 ? 'block' : 'none';
  }

  // If no filter, restore all
  if (!q && !kycFilter) {
    allNodes.forEach(function(node) {
      const li = node.closest('li');
      if (li) li.style.display = '';
    });
  }
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
