<?php
require __DIR__.'/../config.php';
require __DIR__.'/_auth.php';
$admin = require_admin();

$msg = ''; $msgType = 'success';

// Handle bulk/individual assign
if($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()){
    $action = $_POST['action']??'';

    if($action==='assign_single'){
        $cid  = (int)($_POST['client_id']??0);
        $ibid = (int)($_POST['ib_id']??0);
        if($cid && $ibid){
            dbExec("UPDATE crm_clients SET ib_id=? WHERE id=? AND (ib_id=0 OR ib_id IS NULL)",[$ibid,$cid]);
            audit($admin->id, $admin->name, 'ib_assign_client', 'client', $cid, "Assigned to IB #$ibid");
            $msg = "Client #$cid assigned to IB successfully.";
        }
    }

    if($action==='assign_bulk'){
        $cids = array_filter(array_map('intval', (array)($_POST['client_ids']??[])));
        $ibid = (int)($_POST['bulk_ib_id']??0);
        if($cids && $ibid){
            $placeholders = implode(',', array_fill(0, count($cids), '?'));
            $params = array_merge([$ibid], $cids);
            dbExec("UPDATE crm_clients SET ib_id=? WHERE id IN($placeholders) AND (ib_id=0 OR ib_id IS NULL)", $params);
            audit($admin->id, $admin->name, 'ib_assign_bulk', 'ib', $ibid, "Bulk assigned ".count($cids)." clients");
            $msg = count($cids)." client(s) assigned to IB #$ibid.";
        }
    }

    if($action==='auto_suggest_assign'){
        // Auto-assign based on email domain matching: if a client's email domain
        // matches an active IB's email domain (excluding common providers)
        $common = ['gmail.com','yahoo.com','hotmail.com','outlook.com','icloud.com','live.com','me.com','protonmail.com'];
        $ibs = dbRows("SELECT id, email FROM crm_ibs WHERE status='active'");
        $ibDomains = [];
        foreach($ibs as $ib){
            $domain = strtolower(substr($ib->email, strpos($ib->email,'@')+1));
            if(!in_array($domain,$common)) $ibDomains[$domain] = (int)$ib->id;
        }
        $assigned = 0;
        if($ibDomains){
            $unlinked = dbRows("SELECT id, email FROM crm_clients WHERE ib_id=0 OR ib_id IS NULL");
            foreach($unlinked as $c){
                $domain = strtolower(substr($c->email, strpos($c->email,'@')+1));
                if(isset($ibDomains[$domain])){
                    dbExec("UPDATE crm_clients SET ib_id=? WHERE id=? AND (ib_id=0 OR ib_id IS NULL)",
                        [$ibDomains[$domain], (int)$c->id]);
                    $assigned++;
                }
            }
        }
        audit($admin->id, $admin->name, 'ib_auto_assign', '', 0, "Auto-assigned $assigned clients by email domain");
        $msg = "Auto-assign complete. $assigned client(s) matched and assigned by email domain.";
        $msgType = $assigned ? 'success' : 'info';
    }
}

// Filters
$search   = trim($_GET['q']??'');
$ibFilter = (int)($_GET['ib_filter']??0);
$page     = max(1,(int)($_GET['page']??1));
$perPage  = 50;
$offset   = ($page-1)*$perPage;

$_iaudc = isDemoMode() ? ' AND c.is_demo=1' : '';
$_iaudc2 = isDemoMode() ? ' AND is_demo=1' : '';

// All active IBs for dropdowns (demo IBs in demo mode)
$_iauib = isDemoMode() ? ' AND is_demo=1' : '';
$allIbs = dbRows("SELECT id, name, email, referral_code FROM crm_ibs WHERE status='active'$_iauib ORDER BY name");

// Count + fetch unlinked clients
$where  = "(c.ib_id=0 OR c.ib_id IS NULL)";
$params = [];
if (isDemoMode()) { $where .= " AND c.is_demo=1"; }
if($search){
    $where .= " AND (c.email LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ?)";
    $params = array_merge($params, ["%$search%","%$search%","%$search%"]);
}

$total = (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE $where", $params);
$pages = max(1,(int)ceil($total/$perPage));

$unlinked = dbRows(
    "SELECT c.id, c.email, c.first_name, c.last_name, c.phone, c.country, c.status, c.created_at,
            c.kyc_status,
            COALESCE(SUM(CASE WHEN d.status='approved' THEN d.amount ELSE 0 END),0) AS total_dep
     FROM crm_clients c
     LEFT JOIN crm_deposits d ON d.client_id=c.id
     WHERE $where
     GROUP BY c.id
     ORDER BY c.created_at DESC
     LIMIT $perPage OFFSET $offset",
    $params
);

// Email-domain suggestion map
$common = ['gmail.com','yahoo.com','hotmail.com','outlook.com','icloud.com','live.com','me.com','protonmail.com'];
$ibDomainMap = [];
foreach($allIbs as $ib){
    $domain = strtolower(substr($ib->email, strpos($ib->email,'@')+1));
    if(!in_array($domain,$common)) $ibDomainMap[$domain] = $ib;
}

// Summary stats
$totalUnlinked = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE (ib_id=0 OR ib_id IS NULL)$_iaudc2");
$totalLinked   = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id > 0$_iaudc2");
$totalAll      = $totalUnlinked + $totalLinked;
$unlinkedDeps  = (float)dbVal("SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id WHERE (c.ib_id=0 OR c.ib_id IS NULL)$_iaudc AND d.status='approved'");

$autoSuggestCount = 0;
$unlinkedAll = dbRows("SELECT email FROM crm_clients WHERE (ib_id=0 OR ib_id IS NULL)$_iaudc2");
foreach($unlinkedAll as $c){
    $domain = strtolower(substr($c->email, strpos($c->email,'@')+1));
    if(isset($ibDomainMap[$domain])) $autoSuggestCount++;
}

$pageTitle='Unlinked Clients — Assign to IB'; $pageSection='ib_assign_unlinked';
ob_start();
?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-user-plus"></i> Unlinked Clients</h1>
    <div class="breadcrumb"><a href="ibs.php">IB Partners</a> / Assign Unlinked Clients</div>
  </div>
</div>

<?php if($msg): ?>
<div class="alert alert-<?= $msgType ?>" style="margin-bottom:16px"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- Summary Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:20px">
  <div class="stat-card"><div class="val"><?= number_format($totalAll) ?></div><div class="lbl">Total Clients</div></div>
  <div class="stat-card green"><div class="val"><?= number_format($totalLinked) ?></div><div class="lbl">Linked to IB</div></div>
  <div class="stat-card orange"><div class="val"><?= number_format($totalUnlinked) ?></div><div class="lbl">Unlinked</div></div>
  <div class="stat-card purple"><div class="val"><?= money($unlinkedDeps) ?></div><div class="lbl">Unlinked Clients' Deposits</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($autoSuggestCount) ?></div><div class="lbl">Domain-Match Suggestions</div></div>
</div>

<!-- Auto-Assign Panel -->
<?php if($autoSuggestCount > 0): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid var(--blue)">
  <div class="card-header"><h2><i class="fa-solid fa-wand-magic-sparkles"></i> Auto-Assign by Email Domain</h2></div>
  <div style="padding:14px 18px">
    <p style="margin:0 0 12px;color:var(--fg2)"><?= $autoSuggestCount ?> unlinked client(s) share an email domain with an active IB (e.g., company domain). Click below to auto-assign them.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="auto_suggest_assign">
      <button type="submit" class="btn btn-primary" onclick="return confirm('Auto-assign <?= $autoSuggestCount ?> client(s) by matching email domain to IB? This cannot be undone automatically.')">
        <i class="fa-solid fa-wand-magic-sparkles"></i> Run Auto-Assign (<?= $autoSuggestCount ?> matches)
      </button>
    </form>
  </div>
</div>
<?php endif; ?>

<!-- Tom Select CSS -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/css/tom-select.min.css">
<style>
.ts-wrapper.form-control { padding:0; border:none; background:none; height:auto; }
.ts-control { background:var(--bg2) !important; border:1px solid var(--bor) !important; color:var(--fg) !important;
  border-radius:8px !important; font-size:.85rem !important; min-height:36px !important; padding:4px 32px 4px 10px !important; }
.ts-control input { color:var(--fg) !important; }
.ts-dropdown { background:var(--bg2) !important; border:1px solid var(--bor) !important; color:var(--fg) !important; border-radius:8px !important; z-index:9999 !important; }
.ts-dropdown .option { padding:8px 12px !important; font-size:.84rem !important; }
.ts-dropdown .option:hover, .ts-dropdown .option.active { background:rgba(108,140,255,.18) !important; color:var(--fg) !important; }
.ts-dropdown .no-results { color:var(--fg2) !important; padding:10px 12px !important; }
.ts-wrapper .clear-button { color:var(--fg2) !important; }
/* row-level selects — compact */
.row-ts .ts-control { min-height:30px !important; padding:3px 28px 3px 8px !important; font-size:.78rem !important; width:220px !important; }
.row-ts .ts-dropdown { font-size:.78rem !important; }
</style>

<!-- Bulk Assign Panel -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-layer-group"></i> Bulk Assign Selected</h2></div>
  <form method="post" id="bulk-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="assign_bulk">
    <div style="padding:14px 18px;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
      <span style="color:var(--fg2);font-size:.88rem"><span id="selected-count">0</span> client(s) selected</span>
      <select name="bulk_ib_id" id="bulk-ib-select" class="form-control" style="min-width:320px" required>
        <option value="">— Select IB to assign —</option>
        <?php foreach($allIbs as $ib): ?>
        <option value="<?= $ib->id ?>" data-email="<?= e($ib->email) ?>"><?= e($ib->name) ?> — <?= e($ib->email) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="btn btn-primary" onclick="return validateBulk()">
        <i class="fa-solid fa-link"></i> Assign Selected
      </button>
    </div>
  </form>
</div>

<!-- Filter Bar -->
<div class="card" style="margin-bottom:14px">
  <div style="padding:12px 16px">
    <form method="get" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <input type="text" name="q" class="form-control" placeholder="Search name / email..." value="<?= e($search) ?>" style="max-width:260px">
      <button type="submit" class="btn btn-outline"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
      <?php if($search): ?><a href="ib_assign_unlinked.php" class="btn btn-outline">Clear</a><?php endif; ?>
      <span style="margin-left:auto;color:var(--fg2);font-size:.85rem"><?= number_format($total) ?> unlinked client(s)</span>
    </form>
  </div>
</div>

<!-- Client Table -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-users-slash"></i> Unlinked Clients</h2>
    <label style="display:flex;align-items:center;gap:6px;font-size:.85rem;cursor:pointer;font-weight:400">
      <input type="checkbox" id="select-all" onchange="toggleAll(this)"> Select All on Page
    </label>
  </div>
  <?php if(!$unlinked): ?>
  <div style="padding:40px;text-align:center;color:var(--fg3)"><i class="fa-solid fa-circle-check" style="font-size:2rem;color:var(--green);display:block;margin-bottom:10px"></i>All clients are linked to an IB!</div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="data-table">
      <thead>
        <tr>
          <th style="width:36px"><input type="checkbox" id="hdr-chk" onchange="toggleAll(this)"></th>
          <th>Client</th>
          <th>Email</th>
          <th>Country</th>
          <th>Status</th>
          <th>Deposits</th>
          <th>Joined</th>
          <th>Suggested IB</th>
          <th>Assign</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($unlinked as $c):
            $domain    = strtolower(substr($c->email, strpos($c->email,'@')+1));
            $suggested = $ibDomainMap[$domain] ?? null;
        ?>
        <tr>
          <td><input type="checkbox" class="row-chk" name="client_ids[]" value="<?= $c->id ?>" form="bulk-form" onchange="updateCount()"></td>
          <td>
            <a href="client_view.php?id=<?= $c->id ?>" style="font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></a>
            <div style="font-size:.75rem;color:var(--fg3)">#<?= $c->id ?></div>
          </td>
          <td style="font-size:.85rem"><?= e($c->email) ?></td>
          <td style="font-size:.85rem"><?= e($c->country??'—') ?></td>
          <td><span class="badge badge-<?= $c->status==='active'?'green':($c->status==='suspended'?'red':'orange') ?>"><?= $c->status ?></span></td>
          <td style="font-weight:600;color:var(--green)"><?= money($c->total_dep) ?></td>
          <td style="font-size:.8rem;color:var(--fg2)"><?= date('d M Y', strtotime($c->created_at)) ?></td>
          <td>
            <?php if($suggested): ?>
            <span class="badge badge-info" title="Email domain match: @<?= e($domain) ?>"><?= e($suggested->name) ?></span>
            <?php else: ?>
            <span style="color:var(--fg3);font-size:.8rem">—</span>
            <?php endif; ?>
          </td>
          <td>
            <form method="post" style="display:flex;gap:6px;align-items:center">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="assign_single">
              <input type="hidden" name="client_id" value="<?= $c->id ?>">
              <select name="ib_id" class="row-ts" required>
                <option value="">Search IB…</option>
                <?php foreach($allIbs as $ib): ?>
                <option value="<?= $ib->id ?>" <?= ($suggested && $suggested->id==$ib->id)?'selected':'' ?>><?= e($ib->name) ?> — <?= e($ib->email) ?></option>
                <?php endforeach; ?>
              </select>
              <button type="submit" class="btn btn-sm btn-primary" style="white-space:nowrap"><i class="fa-solid fa-check"></i> Assign</button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Pagination -->
  <?php if($pages > 1): ?>
  <div style="padding:12px 16px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?q=<?= urlencode($search) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p==$page?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
    <?php endfor; ?>
    <span style="margin-left:auto;color:var(--fg2);font-size:.82rem">Page <?= $page ?> of <?= $pages ?></span>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/js/tom-select.complete.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// ── Bulk IB select ──
new TomSelect('#bulk-ib-select', {
  placeholder: '— Search IB by name or email —',
  searchField: ['text'],
  render: {
    option: function(data, escape) {
      const parts = escape(data.text).split(' — ');
      const name  = parts[0] || '';
      const email = parts.slice(1).join(' — ') || '';
      return '<div><span style="font-weight:600">' + name + '</span>' +
             (email ? '<span style="color:var(--fg2);font-size:.8rem;margin-left:6px">' + email + '</span>' : '') + '</div>';
    }
  },
  plugins: ['clear_button'],
  maxOptions: 300,
});

// ── Row-level IB selects — init lazily on first interaction ──
document.querySelectorAll('select.row-ts').forEach(function(el) {
  var ts = null;
  var init = function() {
    if (ts) return;
    ts = new TomSelect(el, {
      placeholder: 'Search IB…',
      searchField: ['text'],
      render: {
        option: function(data, escape) {
          var parts = escape(data.text).split(' — ');
          var name  = parts[0] || '';
          var email = parts.slice(1).join(' — ') || '';
          return '<div><span style="font-weight:600">' + name + '</span>' +
                 (email ? '<span style="color:var(--fg2);font-size:.78rem;margin-left:5px">' + email + '</span>' : '') + '</div>';
        }
      },
      plugins: ['clear_button'],
      maxOptions: 300,
      onInitialize: function() { this.open(); }
    });
  };
  el.closest('form').querySelector('button').addEventListener('mouseenter', init, {once: true});
  el.addEventListener('mousedown', init, {once: true});
  el.addEventListener('focus', init, {once: true});
});

function toggleAll(src){
  document.querySelectorAll('.row-chk').forEach(c=>c.checked=src.checked);
  document.querySelectorAll('#select-all,#hdr-chk').forEach(c=>c.checked=src.checked);
  updateCount();
}
function updateCount(){
  const n = document.querySelectorAll('.row-chk:checked').length;
  document.getElementById('selected-count').textContent = n;
}
function validateBulk(){
  const n = document.querySelectorAll('.row-chk:checked').length;
  if(!n){ alert('Please select at least one client.'); return false; }
  const ib = document.querySelector('[name=bulk_ib_id]').value;
  if(!ib){ alert('Please select an IB to assign to.'); return false; }
  return confirm('Assign '+n+' client(s) to the selected IB?');
}
</script>

<?php
$content = ob_get_clean();
require __DIR__.'/_layout.php';
