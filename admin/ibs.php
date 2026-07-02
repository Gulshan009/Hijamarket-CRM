<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $ibId  = (int)($_POST['ib_id']??0);
    $act   = $_POST['action']??'';
    if ($ibId && $act==='status') {
        $allowedStatuses = ['active','pending','suspended'];
        $newStatus = $_POST['status'] ?? 'pending';
        if (!in_array($newStatus, $allowedStatuses)) $newStatus = 'pending';
        $prevIbStatus = dbVal("SELECT status FROM crm_ibs WHERE id=?", [$ibId]);
        dbAffect("UPDATE crm_ibs SET status=? WHERE id=?",[$newStatus,$ibId]);
        // Flag the IB to see their commission structure popup on next login
        if ($newStatus === 'active' && $prevIbStatus !== 'active') {
            try { dbAffect("UPDATE crm_ibs SET show_commission_popup=1 WHERE id=?", [$ibId]); } catch(\Throwable $_e){}
        }
        $msg='IB status updated.'; $msgType='success';
    }
}

$status  = $_GET['status']??'';
$search  = trim($_GET['q']??'');
$page    = max(1,(int)($_GET['p']??1));
$perPage = 25;

$where = 'WHERE 1=1'; $params=[];
if (isDemoMode()) { $where.=' AND ib.is_demo=1'; }
if ($status && $status!=='all') { $where.=' AND ib.status=?'; $params[]=$status; }
if ($search) { $where.=' AND (ib.name LIKE ? OR ib.email LIKE ? OR ib.referral_code LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s]); }

$sort    = $_GET['sort'] ?? 'joined';
$dir     = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$ibSorts = ['name'=>'ib.name','email'=>'ib.email','country'=>'ib.country','clients'=>'total_clients','earned'=>'total_earned','pending'=>'pending_commission','status'=>'ib.status','joined'=>'ib.created_at'];
$ibSort  = $ibSorts[$sort] ?? 'ib.created_at';
$total   = dbCount("SELECT COUNT(*) FROM crm_ibs ib $where",$params);
$ibs     = dbRows("SELECT ib.*,
    (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=ib.id) AS total_clients,
    (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=ib.id) AS total_earned,
    (SELECT COALESCE(SUM(amount),0) FROM crm_ib_commissions ic WHERE ic.ib_id=ib.id AND ic.status='pending') AS pending_commission
  FROM crm_ibs ib $where ORDER BY $ibSort $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));

$_ibd = isDemoMode() ? ' AND is_demo=1' : '';
$cnt = ['active'=>0,'pending'=>0,'suspended'=>0];
foreach($cnt as $s=>$_)
    $cnt[$s] = dbCount("SELECT COUNT(*) FROM crm_ibs WHERE status=?$_ibd",[$s]);

$pageTitle='IB Partners'; $pageSection='ibs';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-handshake"></i>IB Partners</h1></div>
  <div class="flex-row">
    <a href="ib_commission_regen.php" class="btn btn-outline" style="border-color:var(--ora);color:var(--ora)"><i class="fa-solid fa-arrows-rotate"></i> Regen Commissions</a>
    <a href="ib_group_commissions.php" class="btn btn-outline"><i class="fa-solid fa-table-cells"></i> Lot Rates</a>
  </div>
</div>

<div class="summary-strip">
  <a href="?status=" class="<?= !$status?'active':'' ?>">All</a>
  <a href="?status=pending"   class="<?= $status=='pending'?'active':'' ?>">Pending <span class="badge badge-orange"><?= $cnt['pending'] ?></span></a>
  <a href="?status=active"    class="<?= $status=='active'?'active':'' ?>">Active <span class="badge badge-green"><?= $cnt['active'] ?></span></a>
  <a href="?status=suspended" class="<?= $status=='suspended'?'active':'' ?>">Suspended <span class="badge badge-red"><?= $cnt['suspended'] ?></span></a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="card">
  <div class="card-header" style="gap:10px">
    <h2><i class="fa-solid fa-list"></i><?= $total ?> partners</h2>
    <form method="get" style="display:flex;gap:8px;flex:1;max-width:320px">
      <input type="hidden" name="status" value="<?= e($status) ?>">
      <input type="text" name="q" id="liveSearch" class="form-control" placeholder="Search name / email / code…" value="<?= e($search) ?>">
      <button type="submit" class="btn btn-primary">Go</button>
    </form>
  </div>

  <?php if(!$ibs): ?><div class="empty"><i class="fa-solid fa-handshake"></i><p>No IB partners found.</p></div><?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <?php
      function thIb($lbl,$key,$sort,$dir,$get,$extra=''){
        $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
        $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'p'=>1]));
        echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
      }
      ?>
      <th style="width:40px">#</th>
      <?php thIb('Name','name',$sort,$dir,$_GET) ?>
      <?php thIb('Email','email',$sort,$dir,$_GET) ?>
      <?php thIb('Country','country',$sort,$dir,$_GET) ?>
      <th>Ref Code</th>
      <?php thIb('Clients','clients',$sort,$dir,$_GET,'style="text-align:center"') ?>
      <?php thIb('Earned','earned',$sort,$dir,$_GET) ?>
      <?php thIb('Pending','pending',$sort,$dir,$_GET) ?>
      <?php thIb('Status','status',$sort,$dir,$_GET) ?>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($ibs as $ib): ?>
    <tr>
      <td><?= $ib->id ?></td>
      <td><a href="ib_view.php?id=<?= $ib->id ?>" style="color:var(--acc);font-weight:600"><?= e($ib->name) ?></a></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e($ib->email) ?></td>
      <td style="font-size:12px"><?= e($ib->country??'—') ?></td>
      <td><code><?= e($ib->referral_code) ?></code></td>
      <td style="text-align:center"><?= $ib->total_clients ?></td>
      <td class="text-green"><?= money($ib->total_earned??0) ?></td>
      <td class="text-orange"><?= money($ib->pending_commission??0) ?></td>
      <td><?= badge($ib->status) ?></td>
      <td>
        <form method="post" style="display:inline-flex;gap:4px">
          <?= csrf_field() ?><input type="hidden" name="ib_id" value="<?= $ib->id ?>"><input type="hidden" name="action" value="status">
          <?php if($ib->status!=='active'): ?><button name="status" value="active" class="btn btn-xs btn-success">Activate</button><?php endif; ?>
          <?php if($ib->status!=='suspended'): ?><button name="status" value="suspended" class="btn btn-xs btn-danger">Suspend</button><?php endif; ?>
        </form>
        <a href="ib_view.php?id=<?= $ib->id ?>" class="btn btn-xs btn-outline" style="margin-left:4px"><i class="fa-solid fa-eye"></i></a>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if($pages>1): ?><div class="pg"><?php for($i=max(1,$page-3);$i<=min($pages,$page+3);$i++): ?><a href="?status=<?= e($status) ?>&q=<?= urlencode($search) ?>&sort=<?= e($sort) ?>&dir=<?= strtolower($dir) ?>&p=<?= $i ?>" class="pg-btn <?= $i==$page?'active':'' ?>"><?= $i ?></a><?php endfor; ?></div><?php endif; ?>
  <?php endif; ?>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// ── Live search ──────────────────────────────────────────────────────────
(function(){
  var inp = document.getElementById('liveSearch');
  var form = inp ? inp.closest('form') : null;
  if(!inp||!form) return;
  var debounce;
  inp.addEventListener('input', function(){
    var q = this.value.toLowerCase().trim();
    document.querySelectorAll('table tbody tr').forEach(function(tr){
      tr.style.display = !q || tr.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
    clearTimeout(debounce);
    debounce = setTimeout(function(){ form.submit(); }, 700);
  });
})();
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
