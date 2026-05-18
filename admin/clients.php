<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();
$pageTitle = 'Clients'; $pageSection = 'clients';

// Actions
$msg = $msgType = '';
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    $cid = (int)($_POST['cid']??0);
    if ($act==='status' && $cid) {
        $st = in_array($_POST['status']??'',['active','pending','suspended']) ? $_POST['status'] : 'pending';
        dbAffect("UPDATE crm_clients SET status=? WHERE id=?",[$st,$cid]);
        notify('client',$cid,'Account Status Updated','Your account status has been updated to: '.ucfirst($st));
        $msg="Client status updated."; $msgType='success';
    } elseif ($act==='bulk_status') {
        $ids = array_map('intval', (array)($_POST['sel']??[]));
        $st  = in_array($_POST['bulk_status_val']??'',['active','pending','suspended']) ? $_POST['bulk_status_val'] : null;
        if ($st && $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            dbAffect("UPDATE crm_clients SET status=? WHERE id IN ($placeholders)", array_merge([$st], $ids));
            foreach ($ids as $cid2) notify('client',$cid2,'Account Status Updated','Your account status has been updated to: '.ucfirst($st));
            audit($admin->id,$admin->name,'bulk_status_change','client',0,count($ids)." clients → $st");
            $msg=count($ids)." client(s) set to '$st'."; $msgType='success';
        }
    } elseif ($act==='bulk_export') {
        $ids = array_map('intval', (array)($_POST['sel']??[]));
        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $rows = dbRows("SELECT id,first_name,last_name,email,phone,country,status,kyc_status,mt5_login,created_at FROM crm_clients WHERE id IN ($placeholders) ORDER BY id", $ids);
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="clients_export_'.date('Ymd_His').'.csv"');
            echo "ID,First Name,Last Name,Email,Phone,Country,Status,KYC,MT5 Login,Registered\n";
            foreach ($rows as $r) {
                echo implode(',', array_map(fn($v)=>'"'.str_replace('"','""',(string)$v).'"',
                    [$r->id,$r->first_name,$r->last_name,$r->email,$r->phone,$r->country,$r->status,$r->kyc_status,$r->mt5_login,$r->created_at]))."\n";
            }
            exit;
        }
    } elseif ($act==='bulk_assign_agent') {
        $ids     = array_map('intval', (array)($_POST['sel']??[]));
        $agentId = (int)($_POST['bulk_agent_id']??0);
        if ($agentId && $ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            dbAffect("UPDATE crm_clients SET assigned_agent=? WHERE id IN ($placeholders)", array_merge([$agentId], $ids));
            audit($admin->id,$admin->name,'bulk_agent_assign','client',0,count($ids)." clients → agent #$agentId");
            $msg=count($ids)." client(s) assigned."; $msgType='success';
        }
    } elseif ($act==='delete' && $cid) {
        // Cascade delete related records
        dbAffect("DELETE FROM crm_client_accounts WHERE client_id=?",[$cid]);
        dbAffect("DELETE FROM crm_documents WHERE client_id=?",[$cid]);
        dbAffect("DELETE FROM crm_notifications WHERE user_type='client' AND user_id=?",[$cid]);
        dbAffect("DELETE FROM crm_client_events WHERE client_id=?",[$cid]);
        dbAffect("DELETE FROM crm_client_tags WHERE client_id=?",[$cid]);
        dbAffect("DELETE FROM crm_clients WHERE id=?",[$cid]);
        $msg="Client and related data deleted."; $msgType='success';
    } elseif ($act==='link_mt5' && $cid) {
        $mt5 = (int)($_POST['mt5_login']??0);
        $restore = !empty($_POST['restore_history']);
        dbAffect("UPDATE crm_clients SET mt5_login=? WHERE id=?",[$mt5,$cid]);
        // Also ensure it's in crm_client_accounts as primary
        if ($mt5 > 0 && !dbVal("SELECT 1 FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$cid, $mt5])) {
            addClientAccount($cid, $mt5, '', 'Primary', true);
        }
        if ($restore && $mt5 > 0) {
            header("Location: trading_accounts.php?msg=linked&restore_client=$cid&restore_login=$mt5");
            exit;
        }
        $msg="MT5 login linked."; $msgType='success';
    }
}

$search = trim($_GET['q']??'');
$status = $_GET['status']??'';
$kyc    = $_GET['kyc']??'';

$where = ['1=1']; $params = [];
if ($search) { $where[]="(c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR c.mt5_login LIKE ? OR c.id IN (SELECT client_id FROM crm_client_accounts WHERE mt5_login LIKE ?))"; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s,$s]); }
if ($status) { $where[]="c.status=?"; $params[]=$status; }
if ($kyc)    { $where[]="c.kyc_status=?"; $params[]=$kyc; }

$page    = max(1,(int)($_GET['pg']??1)); $pp=20;
$sort    = $_GET['sort']??'joined';
$dir     = ($_GET['dir']??'desc')==='asc' ? 'ASC' : 'DESC';
$cSorts  = ['id'=>'c.id','name'=>'c.first_name','email'=>'c.email','country'=>'c.country','status'=>'c.status','kyc'=>'c.kyc_status','joined'=>'c.created_at'];
$sortCol = $cSorts[$sort] ?? 'c.created_at';
$total   = (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE ".implode(' AND ',$where),$params);
$clients = dbRows("SELECT c.*,ib.name AS ib_name, (SELECT COUNT(*) FROM crm_client_accounts ca WHERE ca.client_id=c.id) AS acct_count FROM crm_clients c LEFT JOIN crm_ibs ib ON ib.id=c.ib_id WHERE ".implode(' AND ',$where)." ORDER BY $sortCol $dir LIMIT $pp OFFSET ".(($page-1)*$pp),$params);
$pages   = max(1,ceil($total/$pp));

ob_start(); ?>
<div class="page-hdr">
  <div><h1><i class="fa-solid fa-address-book"></i>Clients</h1><div class="breadcrumb"><?= $total ?> total clients</div></div>
  <div class="page-hdr-right">
    <a href="client_view.php?new=1" class="btn btn-primary"><i class="fa-solid fa-user-plus"></i> Add Client</a>
    <a href="?export=1&q=<?= e($search) ?>&status=<?= e($status) ?>&kyc=<?= e($kyc) ?>" class="btn btn-outline"><i class="fa-solid fa-download"></i> Export</a>
  </div>
</div>
<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-check-circle"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Filters -->
<div class="filter-bar">
<form method="get">
  <div class="filter-g"><label>Search</label><input type="text" name="q" id="liveSearch" class="form-control" style="min-width:200px" placeholder="Name, email, MT5 login…" value="<?= e($search) ?>"></div>
  <div class="filter-g"><label>Status</label>
    <select name="status" class="form-control" style="min-width:130px">
      <option value="">All Status</option>
      <option value="pending" <?= $status==='pending'?'selected':'' ?>>Pending</option>
      <option value="active"  <?= $status==='active' ?'selected':'' ?>>Active</option>
      <option value="suspended"<?= $status==='suspended'?'selected':'' ?>>Suspended</option>
    </select>
  </div>
  <div class="filter-g"><label>KYC</label>
    <select name="kyc" class="form-control" style="min-width:130px">
      <option value="">All KYC</option>
      <option value="none"    <?= $kyc==='none'    ?'selected':'' ?>>None</option>
      <option value="pending" <?= $kyc==='pending' ?'selected':'' ?>>Pending</option>
      <option value="approved"<?= $kyc==='approved'?'selected':'' ?>>Approved</option>
      <option value="rejected"<?= $kyc==='rejected'?'selected':'' ?>>Rejected</option>
    </select>
  </div>
  <div class="filter-g"><label>&nbsp;</label><div class="flex-row">
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="clients.php" class="btn btn-outline"><i class="fa-solid fa-xmark"></i> Clear</a>
  </div></div>
</form>
</div>

<div class="card">
<?php if(!$clients): ?><div class="empty"><i class="fa-solid fa-users-slash"></i><p>No clients found</p></div><?php else: ?>

<!-- Bulk action bar -->
<form method="POST" id="bulkForm">
<?= csrf_field() ?>
<div id="bulkBar" style="display:none;padding:10px 16px;background:var(--acc-g);border-bottom:1px solid var(--bor-acc);display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <span id="selCount" style="font-size:12px;font-weight:600;color:var(--acc)">0 selected</span>
  <div style="flex:1"></div>
  <select name="bulk_status_val" class="form-control" style="height:32px;font-size:12px;width:130px">
    <option value="">Set status…</option>
    <option value="active">Active</option>
    <option value="suspended">Suspended</option>
    <option value="pending">Pending</option>
  </select>
  <button type="submit" name="action" value="bulk_status" class="btn btn-sm btn-outline" onclick="return confirmBulk('Change status for selected clients?')"><i class="fa-solid fa-circle-dot"></i> Apply</button>
  <button type="submit" name="action" value="bulk_export" class="btn btn-sm btn-outline"><i class="fa-solid fa-download"></i> Export CSV</button>
  <button type="button" onclick="clearSel()" class="btn btn-sm btn-outline" style="color:var(--fg2)">✕ Clear</button>
</div>

<div class="table-wrap">
<?php
function thC($lbl,$key,$sort,$dir,$get,$extra=''){
  $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
  $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
  $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'pg'=>1]));
  echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
}
?>
<table>
<thead><tr>
  <th style="width:36px"><input type="checkbox" id="selAll" title="Select all" style="accent-color:var(--acc);width:15px;height:15px"></th>
  <th>#</th>
  <?php thC('Client','name',$sort,$dir,$_GET) ?>
  <?php thC('Email','email',$sort,$dir,$_GET) ?>
  <th>MT5</th>
  <?php thC('Country','country',$sort,$dir,$_GET) ?>
  <th>IB</th>
  <?php thC('Status','status',$sort,$dir,$_GET) ?>
  <?php thC('KYC','kyc',$sort,$dir,$_GET) ?>
  <?php thC('Joined','joined',$sort,$dir,$_GET) ?>
  <th>Actions</th>
</tr></thead>
<tbody>
<?php foreach($clients as $c): ?>
<tr>
  <td><input type="checkbox" name="sel[]" value="<?= $c->id ?>" class="row-sel" style="accent-color:var(--acc);width:15px;height:15px"></td>
  <td class="text-muted tbl-mono"><?= $c->id ?></td>
  <td class="tbl-client"><a href="client_view.php?id=<?= $c->id ?>"><?= !empty($admin->mask_data) ? '████ ████' : e($c->first_name.' '.$c->last_name) ?></a></td>
  <td class="text-sm text-muted"><?= !empty($admin->mask_data) ? '****@****.***' : e($c->email) ?></td>
  <td class="mono"><?php
    $acctCount = (int)($c->acct_count ?? 0);
    if ($c->mt5_login) {
        echo '#'.$c->mt5_login;
        if ($acctCount > 1) echo ' <span style="font-size:11px;color:var(--acc)">+'.($acctCount-1).'</span>';
    } else echo '<span class="text-muted">—</span>';
  ?></td>
  <td class="text-sm"><?= e($c->country??'—') ?></td>
  <td class="text-sm"><?= $c->ib_name ? e($c->ib_name) : '<span class="text-muted">Direct</span>' ?></td>
  <td><?= badge($c->status) ?></td>
  <td><?= badge($c->kyc_status) ?></td>
  <td class="text-sm text-muted"><?= date('d M Y',strtotime($c->created_at)) ?></td>
  <td>
    <div class="tbl-actions">
      <a href="client_view.php?id=<?= $c->id ?>" class="btn btn-xs btn-primary" title="View"><i class="fa-solid fa-eye"></i></a>
      <button onclick="changeStatus(<?= $c->id ?>, '<?= e($c->status) ?>')" class="btn btn-xs btn-outline" title="Change Status"><i class="fa-solid fa-circle-dot"></i></button>
    </div>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table>
</div>
</form>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function(){
  var selAll=document.getElementById('selAll');
  var bar=document.getElementById('bulkBar');
  var cnt=document.getElementById('selCount');
  function updateBar(){
    var n=document.querySelectorAll('.row-sel:checked').length;
    cnt.textContent=n+' selected';
    bar.style.display=n>0?'flex':'none';
    selAll.indeterminate=n>0&&n<document.querySelectorAll('.row-sel').length;
    selAll.checked=n>0&&n===document.querySelectorAll('.row-sel').length;
  }
  selAll.addEventListener('change',function(){
    document.querySelectorAll('.row-sel').forEach(function(cb){cb.checked=selAll.checked;});
    updateBar();
  });
  document.querySelectorAll('.row-sel').forEach(function(cb){
    cb.addEventListener('change',updateBar);
  });
  window.clearSel=function(){
    document.querySelectorAll('.row-sel').forEach(function(cb){cb.checked=false;});
    selAll.checked=false; updateBar();
  };
  window.confirmBulk=function(msg){
    var n=document.querySelectorAll('.row-sel:checked').length;
    return n>0?confirm(msg+' ('+n+' clients)'):false;
  };
})();
</script>
<!-- Pagination -->
<div class="pg">
  <span>Showing <?= (($page-1)*$pp)+1 ?>–<?= min($page*$pp,$total) ?> of <?= $total ?></span>
  <div class="pg-btns">
    <?php for($i=max(1,$page-2);$i<=min($pages,$page+2);$i++): ?>
    <a href="?q=<?= e($search) ?>&status=<?= e($status) ?>&kyc=<?= e($kyc) ?>&sort=<?= e($sort) ?>&dir=<?= e(strtolower($dir)) ?>&pg=<?= $i ?>" class="pg-btn <?= $i===$page?'active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
</div>
<?php endif; ?>
</div>

<!-- Change Status Modal -->
<div class="modal-overlay" id="status-modal">
<div class="modal modal-sm">
  <div class="modal-header"><h3><i class="fa-solid fa-circle-dot"></i>Change Status</h3><button class="modal-close" onclick="closeModal('status-modal')">✕</button></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="cid" id="status-cid">
    <div class="form-group">
      <label class="form-label">New Status</label>
      <select name="status" class="form-control">
        <option value="pending">Pending</option><option value="active">Active</option><option value="suspended">Suspended</option>
      </select>
    </div>
    <div class="modal-footer"><button type="button" onclick="closeModal('status-modal')" class="btn btn-outline">Cancel</button>
    <button type="submit" class="btn btn-primary">Update</button></div>
  </form>
</div></div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function changeStatus(id, current) {
  document.getElementById('status-cid').value = id;
  document.querySelector('#status-modal select[name=status]').value = current;
  document.getElementById('status-modal').classList.add('open');
}
// ── Live search ──────────────────────────────────────────────────────────
(function(){
  var inp = document.getElementById('liveSearch');
  var form = inp ? inp.closest('form') : null;
  if(!inp||!form) return;
  var debounce;
  inp.addEventListener('input', function(){
    var q = this.value.toLowerCase().trim();
    document.querySelectorAll('tbody tr').forEach(function(tr){
      tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
    clearTimeout(debounce);
    debounce = setTimeout(function(){ form.submit(); }, 700);
  });
})();
</script>
<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
