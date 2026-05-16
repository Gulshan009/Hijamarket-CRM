<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act=$_POST['action']??'';

    if ($act==='grant') {
        $cid=(int)$_POST['client_id']; $amt=(float)$_POST['amount'];
        $type=$_POST['bonus_type']??'credit'; $desc=trim($_POST['description']??'');
        $client = dbRow("SELECT * FROM crm_clients WHERE id=?",[$cid]);
        if (!$client) { $msg='Client not found.'; $msgType='danger'; }
        elseif ($amt<=0) { $msg='Amount must be positive.'; $msgType='danger'; }
        else {
            // If client has MT5 login and type is credit, credit MT5 account
            $dealId=0;
            if ($client->mt5_login && in_array($type,['credit','cash'])) {
                $op = $type==='credit' ? 'credit' : 'deposit';
                $res = apiPost('/api/balance/'.$op,['login'=>(int)$client->mt5_login,'amount'=>$amt,'comment'=>'Bonus: '.substr($desc,0,50)]);
                $dealId = $res['dealId']??0;
            }
            $bonusId=dbExec("INSERT INTO crm_bonuses (client_id,mt5_login,amount,bonus_type,description,admin_id) VALUES (?,?,?,?,?,?)",
                [$cid,$client->mt5_login,$amt,$type,$desc,$admin->id]);
            notify('client',$cid,'Bonus Granted',"You have received a $".number_format($amt,2)." ".ucfirst($type)." bonus!".($desc?" — $desc":''));
            audit($admin->id,$admin->name,'bonus_granted','client',$cid,"$amt $type to client #$cid".($dealId?" deal:$dealId":''));
            $msg="Bonus of $".number_format($amt,2)." granted."; $msgType='success';
        }
    } elseif ($act==='cancel') {
        $bid=(int)$_POST['bonus_id'];
        $bonus = dbRow("SELECT * FROM crm_bonuses WHERE id=? AND status='active'",[$bid]);
        if ($bonus && $bonus->mt5_login) {
            // Reverse the MT5 balance operation that was applied when the bonus was granted
            $apiOk = false;
            if ($bonus->bonus_type === 'credit') {
                $res = apiPost('/api/balance/credit/remove',['login'=>(int)$bonus->mt5_login,'amount'=>(float)$bonus->amount,'comment'=>'Bonus #'.$bid.' cancelled']);
                $apiOk = !empty($res['success']);
            } elseif (in_array($bonus->bonus_type,['cash','deposit_match','no_deposit','loyalty'])) {
                $res = apiPost('/api/balance/withdraw',['login'=>(int)$bonus->mt5_login,'amount'=>(float)$bonus->amount,'comment'=>'Bonus #'.$bid.' cancelled']);
                $apiOk = !empty($res['success']);
            } else {
                $apiOk = true; // non-MT5 bonus types
            }
            if (!$apiOk) {
                $msg='Failed to reverse MT5 balance. Bonus NOT cancelled. Error: '.e($res['error']??'Unknown'); $msgType='danger';
            } else {
                dbAffect("UPDATE crm_bonuses SET status='cancelled' WHERE id=?",[$bid]);
                audit($admin->id,$admin->name,'bonus_cancelled','bonus',$bid,
                    "Reversed {$bonus->bonus_type} bonus of \${$bonus->amount} from MT5 #{$bonus->mt5_login}");
                $msg='Bonus cancelled and MT5 balance reversed.'; $msgType='warning';
            }
        } elseif ($bonus) {
            // Bonus without MT5 link — just cancel
            dbAffect("UPDATE crm_bonuses SET status='cancelled' WHERE id=?",[$bid]);
            audit($admin->id,$admin->name,'bonus_cancelled','bonus',$bid, 'No MT5 reversal needed');
            $msg='Bonus cancelled.'; $msgType='warning';
        }
    }
}

// Filters
$search=trim($_GET['q']??'');
$page=max(1,(int)($_GET['page']??1));$perPage=25;
$where='WHERE 1=1';$params=[];
if ($search){$where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)';$s="%$search%";$params=[$s,$s,$s];}
$sort    = $_GET['sort'] ?? 'date';
$dir     = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$bSorts  = ['client'=>'c.first_name','amount'=>'b.amount','type'=>'b.bonus_type','status'=>'b.status','date'=>'b.created_at'];
$bSort   = $bSorts[$sort] ?? 'b.created_at';
$total   =(int)dbVal("SELECT COUNT(*) FROM crm_bonuses b LEFT JOIN crm_clients c ON c.id=b.client_id $where",$params);
$bonuses =dbRows("SELECT b.*,c.first_name,c.last_name,c.email,a.name AS admin_name FROM crm_bonuses b LEFT JOIN crm_clients c ON c.id=b.client_id LEFT JOIN crm_admins a ON a.id=b.admin_id $where ORDER BY $bSort $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   =max(1,ceil($total/$perPage));

// For client search in grant form
$clients=dbRows("SELECT id,first_name,last_name,email,mt5_login FROM crm_clients WHERE status='active' ORDER BY first_name LIMIT 300");

$pageTitle='Bonuses'; $pageSection='bonuses';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-gift"></i>Bonus Management</h1>
    <div class="breadcrumb">Grant and manage client trading bonuses</div></div>
  <button class="btn btn-primary" onclick="document.getElementById('grantModal').classList.add('open')"><i class="fa-solid fa-plus"></i> Grant Bonus</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- Stats -->
<div class="stats-grid">
  <div class="stat-card green"><div class="val"><?= money(dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_bonuses WHERE status='active'")) ?></div><div class="lbl">Active Bonuses</div></div>
  <div class="stat-card"><div class="val"><?= (int)dbVal("SELECT COUNT(*) FROM crm_bonuses WHERE status='active'") ?></div><div class="lbl">Active Count</div></div>
  <div class="stat-card"><div class="val"><?= money(dbVal("SELECT IFNULL(SUM(amount),0) FROM crm_bonuses")) ?></div><div class="lbl">Total Granted</div></div>
  <div class="stat-card red"><div class="val"><?= (int)dbVal("SELECT COUNT(*) FROM crm_bonuses WHERE status='cancelled'") ?></div><div class="lbl">Cancelled</div></div>
</div>

<!-- Search -->
<div class="card" style="margin-bottom:14px">
  <form method="GET" style="display:flex;gap:10px">
    <input name="q" value="<?= e($search) ?>" placeholder="Search client name/email…" class="form-control" style="flex:1">
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-search"></i> Search</button>
    <a href="bonuses.php" class="btn btn-outline">Reset</a>
  </form>
</div>

<div class="card">
  <div class="card-header"><h2>Bonus History (<?= $total ?>)</h2></div>
  <?php if(!$bonuses): ?>
    <div class="empty"><i class="fa-solid fa-gift"></i><p>No bonuses granted yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <?php
      function thBon($lbl,$key,$sort,$dir,$get,$extra=''){
        $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
        $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'page'=>1]));
        echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
      }
      ?>
      <?php thBon('Client','client',$sort,$dir,$_GET) ?>
      <th>MT5 Login</th>
      <?php thBon('Amount','amount',$sort,$dir,$_GET) ?>
      <?php thBon('Type','type',$sort,$dir,$_GET) ?>
      <th>Description</th>
      <?php thBon('Status','status',$sort,$dir,$_GET) ?>
      <th>Granted By</th>
      <?php thBon('Date','date',$sort,$dir,$_GET) ?>
      <th>Action</th>
    </tr></thead>
    <tbody>
    <?php foreach($bonuses as $b): ?>
    <tr>
      <td><a href="client_view.php?id=<?= $b->client_id ?>" style="color:var(--acc)"><?= e($b->first_name.' '.$b->last_name) ?></a>
          <div style="font-size:11px;color:var(--muted)"><?= e($b->email) ?></div></td>
      <td style="font-family:monospace"><?= $b->mt5_login?:'-' ?></td>
      <td class="text-green" style="font-weight:600"><?= money($b->amount) ?></td>
      <td><?= badge($b->bonus_type) ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($b->description?:'-') ?></td>
      <td><?= badge($b->status) ?></td>
      <td style="font-size:12px"><?= e($b->admin_name??'-') ?></td>
      <td style="font-size:12px;color:var(--muted)"><?= ago($b->created_at) ?></td>
      <td>
        <?php if($b->status==='active'): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Cancel bonus?')">
          <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="bonus_id" value="<?= $b->id ?>">
          <button class="btn btn-xs btn-danger">Cancel</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if($pages>1): ?>
  <div style="display:flex;justify-content:center;gap:6px;padding:16px">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['page'=>$p])) ?>" class="btn btn-sm <?= $page===$p?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Grant Modal -->
<div class="modal-overlay" id="grantModal">
  <div class="modal" style="max-width:460px">
    <div class="modal-header"><h3><i class="fa-solid fa-gift"></i> Grant Bonus</h3><button class="modal-close">✕</button></div>
    <div class="modal-body">
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="grant">
        <div class="form-group"><label>Client *</label>
          <select name="client_id" class="form-control" required>
            <option value="">— Select Active Client —</option>
            <?php foreach($clients as $c): ?>
            <option value="<?= $c->id ?>"><?= e($c->first_name.' '.$c->last_name) ?> (<?= e($c->email) ?>, MT5: <?= $c->mt5_login?:'-' ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group"><label>Bonus Type</label>
          <select name="bonus_type" class="form-control">
            <option value="credit">MT5 Credit (adds to MT5 account)</option>
            <option value="cash">Cash Deposit (adds real balance)</option>
            <option value="deposit_match">Deposit Match (record only)</option>
            <option value="no_deposit">No-Deposit Bonus (record only)</option>
            <option value="loyalty">Loyalty Bonus (record only)</option>
          </select>
        </div>
        <div class="form-group"><label>Amount (USD) *</label><input type="number" step="0.01" min="1" name="amount" class="form-control" required></div>
        <div class="form-group"><label>Description</label><input name="description" class="form-control" placeholder="e.g. Welcome bonus, 50% deposit match…"></div>
        <div class="alert alert-info" style="font-size:12px">ℹ MT5 Credit and Cash bonus types will automatically credit the client's MT5 account. Other types are recorded only.</div>
        <div class="modal-footer"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-gift"></i> Grant Bonus</button></div>
      </form>
    </div>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
