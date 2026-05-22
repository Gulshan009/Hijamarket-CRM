<?php
/**
 * IB Portal — Client Activity Feed
 * Real-time feed of deposit/withdrawal/registration/KYC events from IB's clients.
 * Filtered to only show IB's own direct clients and sub-IB clients.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// AJAX: return fresh events since timestamp
if (isset($_GET['action']) && $_GET['action'] === 'poll') {
    header('Content-Type: application/json');
    $since = (int)($_GET['since'] ?? 0);
    $sinceStr = $since ? date('Y-m-d H:i:s', $since) : date('Y-m-d H:i:s', strtotime('-24 hours'));

    // Get all client IDs under this IB (direct + through sub-IBs)
    $directIds = array_column((array)dbRows("SELECT id FROM crm_clients WHERE ib_id=?", [$ib->id]), 'id');
    $subIbIds  = array_column((array)dbRows("SELECT id FROM crm_ibs WHERE parent_ib_id=?", [$ib->id]), 'id');
    $subClientIds = $subIbIds ? array_column((array)dbRows("SELECT id FROM crm_clients WHERE ib_id IN (".implode(',', array_map('intval',$subIbIds)).")"), 'id') : [];
    $allClientIds = array_unique(array_merge($directIds, $subClientIds));

    if (!$allClientIds) { echo json_encode(['ok'=>true,'events'=>[],'ts'=>time()]); exit; }
    $inClause = implode(',', array_map('intval', $allClientIds));

    $events = [];

    // New registrations
    try {
        $rows = dbRows("SELECT id, first_name, last_name, email, country, created_at, kyc_status, ib_id FROM crm_clients WHERE id IN ($inClause) AND created_at > ? ORDER BY created_at DESC LIMIT 20", [$sinceStr]);
        foreach($rows as $r) {
            $isSubIb = !in_array((int)$r->id, $directIds);
            $events[] = ['ts'=>strtotime($r->created_at),'type'=>'registration','icon'=>'fa-user-plus','color'=>'#6c8cff',
                'title'=>'New Registration'.($isSubIb?' (Sub-IB)':''),
                'body'=>e($r->first_name.' '.$r->last_name).' • '.e($r->country??''),
                'sub'=>e($r->email),'time'=>$r->created_at,'link'=>'clients'];
        }
    } catch(\Throwable $e){}

    // Deposits
    try {
        $rows = dbRows("SELECT d.id, d.amount, d.status, d.created_at, c.first_name, c.last_name, c.ib_id FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE d.client_id IN ($inClause) AND d.created_at > ? ORDER BY d.created_at DESC LIMIT 20", [$sinceStr]);
        foreach($rows as $r) {
            $col = $r->status==='approved'?'#10b981':'#f59e0b';
            $events[] = ['ts'=>strtotime($r->created_at),'type'=>'deposit','icon'=>'fa-arrow-down-to-line','color'=>$col,
                'title'=>ucfirst($r->status).' Deposit — $'.number_format((float)$r->amount,2),
                'body'=>e($r->first_name.' '.$r->last_name),'sub'=>'','time'=>$r->created_at,'link'=>'commissions'];
        }
    } catch(\Throwable $e){}

    // KYC
    try {
        $rows = dbRows("SELECT d.id, d.status, d.doc_type, d.created_at, c.first_name, c.last_name FROM crm_documents d JOIN crm_clients c ON c.id=d.client_id WHERE d.client_id IN ($inClause) AND d.created_at > ? ORDER BY d.created_at DESC LIMIT 10", [$sinceStr]);
        foreach($rows as $r) {
            $col = $r->status==='approved'?'#10b981':($r->status==='rejected'?'#ef4444':'#8b5cf6');
            $events[] = ['ts'=>strtotime($r->created_at),'type'=>'kyc','icon'=>'fa-id-card','color'=>$col,
                'title'=>'KYC '.ucfirst($r->status).' — '.ucwords(str_replace('_',' ',$r->doc_type??'')),
                'body'=>e($r->first_name.' '.$r->last_name),'sub'=>'','time'=>$r->created_at,'link'=>'clients'];
        }
    } catch(\Throwable $e){}

    // Withdrawals
    try {
        $rows = dbRows("SELECT w.id, w.amount, w.status, w.created_at, c.first_name, c.last_name FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id WHERE w.client_id IN ($inClause) AND w.created_at > ? ORDER BY w.created_at DESC LIMIT 10", [$sinceStr]);
        foreach($rows as $r) {
            $events[] = ['ts'=>strtotime($r->created_at),'type'=>'withdrawal','icon'=>'fa-arrow-up-from-line','color'=>'#f97316',
                'title'=>ucfirst($r->status).' Withdrawal — $'.number_format((float)$r->amount,2),
                'body'=>e($r->first_name.' '.$r->last_name),'sub'=>'','time'=>$r->created_at,'link'=>'clients'];
        }
    } catch(\Throwable $e){}

    usort($events, fn($a,$b)=>$b['ts']<=>$a['ts']);
    $events = array_slice($events, 0, 30);
    echo json_encode(['ok'=>true,'events'=>$events,'ts'=>time(),'client_count'=>count($allClientIds)]);
    exit;
}

// Page render
$totalClients = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?", [$ib->id]);
$todayDep     = (float)dbVal(
    "SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id=? AND d.status='approved' AND DATE(d.created_at)=CURDATE()",
    [$ib->id]
);
$pendingKyc   = (int)dbVal(
    "SELECT COUNT(*) FROM crm_documents doc JOIN crm_clients c ON c.id=doc.client_id WHERE c.ib_id=? AND doc.status='pending'",
    [$ib->id]
);
$thisMonthDep = (float)dbVal(
    "SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE c.ib_id=? AND d.status='approved' AND MONTH(d.created_at)=MONTH(NOW()) AND YEAR(d.created_at)=YEAR(NOW())",
    [$ib->id]
);

$pageTitle = 'Client Activity'; $pageSection = 'client_activity';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-tower-broadcast"></i>Client Activity Feed</h1>
    <div style="font-size:13px;color:var(--fg2)">Real-time events from your clients — deposits, registrations, KYC</div>
  </div>
  <div style="display:flex;align-items:center;gap:8px">
    <div id="feed-status" style="display:flex;align-items:center;gap:6px;font-size:12px;padding:4px 12px;border-radius:20px;background:rgba(16,185,129,.1);border:1px solid rgba(16,185,129,.3);color:#10b981">
      <span id="feed-dot" style="width:7px;height:7px;border-radius:50%;background:#10b981;animation:ssePulse 2s infinite;display:inline-block"></span>
      <span id="feed-label">Connecting…</span>
    </div>
    <button onclick="loadFeed(true)" class="btn btn-sm btn-outline"><i class="fa-solid fa-arrows-rotate" id="feed-ico"></i> Refresh</button>
  </div>
</div>
<style>@keyframes ssePulse{0%,100%{opacity:1}50%{opacity:.3}}</style>

<!-- KPI Strip -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));margin-bottom:18px">
  <div class="stat-card blue"><div class="val"><?= number_format($totalClients) ?></div><div class="lbl">Your Clients</div></div>
  <div class="stat-card green"><div class="val"><?= money($todayDep) ?></div><div class="lbl">Deposits Today</div></div>
  <div class="stat-card"><div class="val"><?= money($thisMonthDep) ?></div><div class="lbl">Deposits This Month</div></div>
  <div class="stat-card orange"><div class="val"><?= number_format($pendingKyc) ?></div><div class="lbl">Pending KYC</div></div>
</div>

<div style="display:grid;grid-template-columns:1fr 320px;gap:18px;align-items:start">

<!-- Feed -->
<div class="card" style="margin-bottom:0">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-stream"></i>Live Activity</h2>
    <div style="display:flex;gap:8px">
      <?php foreach(['all'=>'All','deposit'=>'Deposits','registration'=>'New Clients','kyc'=>'KYC'] as $f=>$l): ?>
      <button onclick="setFilter('<?= $f ?>')" id="filter-<?= $f ?>"
              class="btn btn-xs <?= $f==='all'?'btn-primary':'btn-outline' ?>" style="font-size:11.5px"><?= $l ?></button>
      <?php endforeach; ?>
    </div>
  </div>
  <div id="activity-feed" style="min-height:200px">
    <div style="padding:30px;text-align:center;color:var(--fg2);font-size:13px">
      <i class="fa-solid fa-spinner fa-spin"></i> Loading activity…
    </div>
  </div>
</div>

<!-- Quick Stats Sidebar -->
<div style="display:flex;flex-direction:column;gap:16px">
  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Feed Info</h2></div>
    <div style="padding:12px 16px;font-size:12.5px;color:var(--fg2);line-height:1.7">
      <div><i class="fa-solid fa-clock" style="color:var(--acc);width:16px"></i> Auto-refreshes every 30 seconds</div>
      <div><i class="fa-solid fa-users" style="color:var(--acc);width:16px"></i> Shows direct clients + sub-IB clients</div>
      <div><i class="fa-solid fa-calendar" style="color:var(--acc);width:16px"></i> Events from the last 24 hours</div>
    </div>
  </div>

  <div class="card" style="margin-bottom:0">
    <div class="card-header"><h2 style="font-size:13px"><i class="fa-solid fa-link"></i>Quick Links</h2></div>
    <div style="padding:12px 16px;display:flex;flex-direction:column;gap:8px">
      <a href="<?= IB_BASE ?>/clients" class="btn btn-sm btn-outline" style="justify-content:flex-start"><i class="fa-solid fa-users"></i> All Clients</a>
      <a href="<?= IB_BASE ?>/commissions" class="btn btn-sm btn-outline" style="justify-content:flex-start"><i class="fa-solid fa-coins"></i> Commissions</a>
      <a href="<?= IB_BASE ?>/reports" class="btn btn-sm btn-outline" style="justify-content:flex-start"><i class="fa-solid fa-chart-bar"></i> Reports</a>
      <a href="<?= IB_BASE ?>/links" class="btn btn-sm btn-primary" style="justify-content:flex-start"><i class="fa-solid fa-link"></i> Share Referral Link</a>
    </div>
  </div>
</div>

</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _since = 0, _timer = null, _filter = 'all', _allEvents = [];

function timeSince(ts) {
  var s = Math.floor(Date.now()/1000 - ts);
  if (s < 60) return s+'s ago';
  if (s < 3600) return Math.floor(s/60)+'m ago';
  if (s < 86400) return Math.floor(s/3600)+'h ago';
  return Math.floor(s/86400)+'d ago';
}

function setFeedStatus(st) {
  var cfg = {
    live:         {bg:'rgba(16,185,129,.1)', bdr:'rgba(16,185,129,.3)', col:'#10b981', dot:'#10b981', txt:'Live'},
    reconnecting: {bg:'rgba(245,158,11,.1)', bdr:'rgba(245,158,11,.3)', col:'#f59e0b', dot:'#f59e0b', txt:'Updating…'},
    error:        {bg:'rgba(239,68,68,.1)',  bdr:'rgba(239,68,68,.3)',  col:'#ef4444', dot:'#ef4444', txt:'Error'},
  };
  var c = cfg[st]||cfg.reconnecting;
  var el = document.getElementById('feed-status');
  el.style.background='rgba(0,0,0,0)'; el.style.background=c.bg;
  el.style.border='1px solid '+c.bdr; el.style.color=c.col;
  document.getElementById('feed-dot').style.background=c.dot;
  document.getElementById('feed-label').textContent=c.txt;
}

function renderFeed() {
  var el = document.getElementById('activity-feed');
  var ev = _filter==='all' ? _allEvents : _allEvents.filter(function(e){return e.type===_filter;});
  if (!ev.length) { el.innerHTML='<div style="padding:30px;text-align:center;color:var(--fg2);font-size:13px"><i class="fa-solid fa-inbox"></i><p>No activity in the last 24 hours.</p></div>'; return; }
  var html='';
  ev.forEach(function(e) {
    html+='<a href="'+e.link+'" style="display:flex;align-items:flex-start;gap:12px;padding:11px 16px;border-bottom:1px solid var(--bor);text-decoration:none;color:var(--fg)" onmouseover="this.style.background=\'var(--inp)\'" onmouseout="this.style.background=\'\'">'
      +'<div style="width:34px;height:34px;border-radius:9px;background:'+e.color+'18;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:2px"><i class="fa-solid '+e.icon+'" style="font-size:13px;color:'+e.color+'"></i></div>'
      +'<div style="flex:1;min-width:0"><div style="font-size:12.5px;font-weight:600">'+e.title+'</div>'
      +'<div style="font-size:11.5px;color:var(--fg2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">'+e.body+'</div>'
      +(e.sub?'<div style="font-size:11px;color:var(--fg2)">'+e.sub+'</div>':'')
      +'</div><div style="font-size:11px;color:var(--fg2);white-space:nowrap;flex-shrink:0;margin-top:3px">'+timeSince(e.ts)+'</div></a>';
  });
  el.innerHTML=html;
}

function setFilter(f) {
  _filter=f;
  document.querySelectorAll('[id^="filter-"]').forEach(function(b){b.className='btn btn-xs '+(b.id==='filter-'+f?'btn-primary':'btn-outline');});
  renderFeed();
}

function loadFeed(force) {
  var ico = document.getElementById('feed-ico');
  if (ico) ico.classList.add('fa-spin');
  setFeedStatus('reconnecting');
  var url = 'client_activity.php?action=poll'+((!force&&_since)?'&since='+_since:'');
  fetch(url, {credentials:'same-origin'})
    .then(r=>r.json())
    .then(function(d) {
      if (d.ok) {
        _allEvents = d.events||[];
        if (d.ts > _since) _since = d.ts;
        renderFeed();
        setFeedStatus('live');
      }
    })
    .catch(function(){ setFeedStatus('error'); })
    .finally(function(){ if (ico) ico.classList.remove('fa-spin'); });
}

loadFeed(true);
_timer = setInterval(function(){ loadFeed(false); }, 30000);
document.addEventListener('visibilitychange', function() {
  if (document.visibilityState==='visible') { clearInterval(_timer); loadFeed(true); _timer=setInterval(function(){loadFeed(false);},30000); }
  else clearInterval(_timer);
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
