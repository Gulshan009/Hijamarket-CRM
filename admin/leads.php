<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// Handle actions
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='add') {
        $fn=trim($_POST['first_name']??''); $ln=trim($_POST['last_name']??'');
        $em=trim($_POST['email']??''); $ph=trim($_POST['phone']??'');
        $co=trim($_POST['country']??''); $src=$_POST['source']??'website';
        $notes=trim($_POST['notes']??'');
        if (!$fn) { $msg='First name required'; $msgType='danger'; }
        else {
            $id = dbExec("INSERT INTO crm_leads (first_name,last_name,email,phone,country,source,notes,assigned_to) VALUES (?,?,?,?,?,?,?,?)",
                [$fn,$ln,$em,$ph,$co,$src,$notes,$admin->id]);
            audit($admin->id,$admin->name,'lead_created','lead',$id,"$fn $ln");
            $msg="Lead added successfully."; $msgType='success';
        }
    } elseif ($act==='status') {
        $lid=(int)$_POST['lead_id']; $st=$_POST['status']??'new';
        dbAffect("UPDATE crm_leads SET status=?,last_contact=NOW() WHERE id=?",[$st,$lid]);
        audit($admin->id,$admin->name,'lead_status_changed','lead',$lid,"→ $st");
        $msg="Status updated."; $msgType='success';
    } elseif ($act==='delete') {
        $lid=(int)$_POST['lead_id'];
        dbAffect("DELETE FROM crm_leads WHERE id=?",[$lid]);
        dbAffect("DELETE FROM crm_lead_notes WHERE lead_id=?",[$lid]);
        audit($admin->id,$admin->name,'lead_deleted','lead',$lid);
        $msg="Lead deleted."; $msgType='warning';
    } elseif ($act==='convert') {
        $lid  = (int)($_POST['lead_id'] ?? 0);
        $lead = dbRow("SELECT * FROM crm_leads WHERE id=?", [$lid]);
        if ($lead && $lead->status !== 'converted') {
            // Check if email already a client
            $existing = dbRow("SELECT id FROM crm_clients WHERE email=?", [$lead->email]);
            if ($existing) {
                // Link lead to existing client
                dbAffect("UPDATE crm_leads SET status='converted',converted_client_id=? WHERE id=?", [$existing->id, $lid]);
                audit($admin->id,$admin->name,'lead_linked_existing','lead',$lid,"Linked to existing client #{$existing->id}");
                $msg = "Lead linked to existing client #{$existing->id}."; $msgType = 'success';
                header("Location: client_view.php?id={$existing->id}&from_lead=$lid"); exit;
            }

            $mode = $_POST['convert_mode'] ?? 'auto';
            if ($mode === 'manual') {
                // Redirect to client_view with pre-filled query params for manual review
                $qs = http_build_query([
                    'new'        => 1,
                    'from_lead'  => $lid,
                    'first_name' => $lead->first_name ?? '',
                    'last_name'  => $lead->last_name  ?? '',
                    'email'      => $lead->email       ?? '',
                    'phone'      => $lead->phone       ?? '',
                    'country'    => $lead->country     ?? '',
                ]);
                header("Location: client_view.php?$qs"); exit;
            }

            // Auto-convert: create client + send password-set email
            $cid = dbExec("INSERT IGNORE INTO crm_clients (email,password,first_name,last_name,phone,country,status,email_verified,lead_source) VALUES (?,?,?,?,?,?,'pending',1,?)",
                [$lead->email,'*LOCKED*',$lead->first_name,$lead->last_name,$lead->phone,$lead->country,$lead->source??'lead_converted']);
            if ($cid) {
                dbAffect("UPDATE crm_leads SET status='converted',converted_client_id=?,converted_at=NOW() WHERE id=?", [$cid,$lid]);
                audit($admin->id,$admin->name,'lead_converted','lead',$lid,"Auto-converted to client #$cid");
                $token     = generatePasswordResetToken($lead->email);
                $resetUrl  = USER_URL.'/reset_password.php?token='.urlencode($token);
                $emailSent = sendPasswordResetEmail($lead->email, $lead->first_name, $resetUrl);
                $msg = "Lead converted to client #{$cid}. ".($emailSent?"Password-setup email sent.":'Check email config — send reset link manually.'); $msgType='success';
                header("Location: client_view.php?id=$cid&from_lead=$lid"); exit;
            } else {
                $msg = 'Email already registered as a client.'; $msgType = 'danger';
            }
        }
    }
}

// Filters
$status = $_GET['status']??'all';
$source = $_GET['source']??'';
$search = trim($_GET['q']??'');
$page   = max(1,(int)($_GET['page']??1));
$perPage= 25;

// Demo: hide all real leads (leads contain prospect PII)
if (isDemoMode()) { header('Location: index.php'); exit; }
$where='WHERE 1=1'; $params=[];
if ($status!=='all') { $where.=' AND status=?'; $params[]=$status; }
if ($source) { $where.=' AND source=?'; $params[]=$source; }
if ($search) { $where.=' AND (first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR phone LIKE ?)'; $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s]); }

$sort    = $_GET['sort'] ?? 'created';
$dir     = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
$lSorts  = ['name'=>'l.first_name','email'=>'l.email','source'=>'l.source','status'=>'l.status','created'=>'l.created_at','contact'=>'l.last_contact'];
$lSort   = $lSorts[$sort] ?? 'l.created_at';
$total   = (int)dbVal("SELECT COUNT(*) FROM crm_leads $where",$params);
$leads   = dbRows("SELECT l.*, a.name AS admin_name FROM crm_leads l LEFT JOIN crm_admins a ON a.id=l.assigned_to $where ORDER BY $lSort $dir LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));

$statCounts=[];
foreach(['new','contacted','qualified','converted','lost'] as $s)
    $statCounts[$s]=(int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE status=?",[$s]);

$admins = dbRows("SELECT id,name FROM crm_admins ORDER BY name");

$pageTitle='Leads'; $pageSection='leads';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-user-plus"></i>Lead Management</h1>
    <div class="breadcrumb">Track and convert potential clients</div></div>
  <button class="btn btn-primary" onclick="document.getElementById('addModal').classList.add('open')"><i class="fa-solid fa-plus"></i> Add Lead</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<!-- Pipeline Stats -->
<div class="stats-grid">
<?php
$pipe=[['new','#4f8cff','New'],['contacted','#f59e0b','Contacted'],['qualified','#8b5cf6','Qualified'],['converted','#22c55e','Converted'],['lost','#ef4444','Lost']];
foreach($pipe as [$s,$c,$l]): ?>
  <a href="?status=<?= $s ?>" style="text-decoration:none">
    <div class="stat-card <?= $status===$s?'active-stat':'' ?>" style="border-top:3px solid <?= $c ?>;cursor:pointer">
      <div class="val" style="color:<?= $c ?>"><?= $statCounts[$s] ?></div>
      <div class="lbl"><?= $l ?></div>
    </div>
  </a>
<?php endforeach; ?>
</div>

<!-- Filters -->
<div class="filter-bar" style="margin-bottom:14px">
  <form method="GET">
    <input name="q" value="<?= e($search) ?>" placeholder="Search name/email/phone…" class="form-control" style="flex:1;min-width:140px">
    <select name="status" class="form-control">
      <option value="all" <?= $status==='all'?'selected':'' ?>>All Statuses</option>
      <?php foreach(['new','contacted','qualified','converted','lost'] as $s): ?>
      <option value="<?= $s ?>" <?= $status===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
      <?php endforeach; ?>
    </select>
    <select name="source" class="form-control">
      <option value="">All Sources</option>
      <?php foreach(['website','referral','social','phone','email','other'] as $s): ?>
      <option value="<?= $s ?>" <?= $source===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Search</button>
    <a href="leads.php" class="btn btn-outline"><i class="fa-solid fa-xmark"></i> Reset</a>
  </form>
</div>

<!-- Table -->
<div class="card">
  <div class="card-header"><h2>Leads (<?= $total ?>)</h2></div>
  <?php if(!$leads): ?>
    <div class="empty"><i class="fa-solid fa-user-plus"></i><p>No leads found. Add your first lead!</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr>
      <?php
      function thLead($lbl,$key,$sort,$dir,$get,$extra=''){
        $nd=($sort===$key&&$dir==='DESC')?'asc':'desc';
        $ico=$sort===$key?($dir==='DESC'?'▼':'▲'):'';
        $qp=http_build_query(array_merge($get,['sort'=>$key,'dir'=>$nd,'page'=>1]));
        echo '<th'.($extra?' '.$extra:'').'><a href="?'.$qp.'" style="color:inherit;text-decoration:none;white-space:nowrap">'.$lbl.' <span style="opacity:.5;font-size:10px">'.$ico.'</span></a></th>';
      }
      ?>
      <?php thLead('Name','name',$sort,$dir,$_GET) ?>
      <th>Contact</th>
      <?php thLead('Source','source',$sort,$dir,$_GET) ?>
      <?php thLead('Status','status',$sort,$dir,$_GET) ?>
      <th>Assigned</th>
      <?php thLead('Last Contact','contact',$sort,$dir,$_GET) ?>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($leads as $l): ?>
    <tr>
      <td class="tbl-client"><a href="lead_view.php?id=<?= $l->id ?>"><?= e($l->first_name.' '.$l->last_name) ?></a>
          <?php if($l->country): ?><div class="tbl-sub"><?= e($l->country) ?></div><?php endif; ?>
      </td>
      <td>
        <?php if($l->email): ?><div class="text-sm"><?= e($l->email) ?></div><?php endif; ?>
        <?php if($l->phone): ?><div class="text-sm text-muted"><?= e($l->phone) ?></div><?php endif; ?>
      </td>
      <td><span class="badge badge-info"><?= ucfirst(e($l->source)) ?></span></td>
      <td>
        <form method="POST" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="status">
          <input type="hidden" name="lead_id" value="<?= $l->id ?>">
          <select name="status" onchange="this.form.submit()" class="form-control" style="padding:3px 8px;font-size:12px;width:120px">
            <?php foreach(['new','contacted','qualified','converted','lost'] as $s): ?>
            <option value="<?= $s ?>" <?= $l->status===$s?'selected':'' ?>><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      </td>
      <td class="text-sm text-muted"><?= e($l->admin_name??'Unassigned') ?></td>
      <td class="text-sm text-muted"><?= $l->last_contact ? ago($l->last_contact) : 'Never' ?></td>
      <td class="tbl-actions">
          <a href="lead_view.php?id=<?= $l->id ?>" class="btn btn-xs btn-outline" title="View"><i class="fa-solid fa-eye"></i></a>
          <?php if($l->status!=='converted'): ?>
          <!-- Convert dropdown: Auto or Manual (review form) -->
          <div style="position:relative;display:inline-block" class="convert-wrap" id="cw-<?= $l->id ?>">
            <button class="btn btn-xs btn-success" onclick="toggleConvert(<?= $l->id ?>)" title="Convert to Client">
              <i class="fa-solid fa-user-check"></i> Convert
            </button>
            <div id="cd-<?= $l->id ?>" style="display:none;position:absolute;bottom:100%;left:0;z-index:999;background:var(--card);border:1px solid var(--bor);border-radius:8px;box-shadow:0 4px 20px rgba(0,0,0,.18);min-width:180px;overflow:hidden;margin-bottom:4px">
              <form method="POST">
                <?= csrf_field() ?><input type="hidden" name="action" value="convert"><input type="hidden" name="lead_id" value="<?= $l->id ?>">
                <input type="hidden" name="convert_mode" value="auto">
                <button type="submit" style="display:block;width:100%;padding:10px 14px;border:none;background:none;text-align:left;cursor:pointer;font-size:12.5px;color:var(--fg)" onmouseover="this.style.background='var(--inp)'" onmouseout="this.style.background='none'">
                  <i class="fa-solid fa-bolt" style="color:#10b981;width:16px"></i> Auto-Convert &amp; Email
                </button>
              </form>
              <form method="POST">
                <?= csrf_field() ?><input type="hidden" name="action" value="convert"><input type="hidden" name="lead_id" value="<?= $l->id ?>">
                <input type="hidden" name="convert_mode" value="manual">
                <button type="submit" style="display:block;width:100%;padding:10px 14px;border:none;background:none;text-align:left;cursor:pointer;font-size:12.5px;color:var(--fg);border-top:1px solid var(--bor)" onmouseover="this.style.background='var(--inp)'" onmouseout="this.style.background='none'">
                  <i class="fa-solid fa-pen-to-square" style="color:#3b82f6;width:16px"></i> Review &amp; Fill Form
                </button>
              </form>
            </div>
          </div>
          <?php else: ?>
          <a href="client_view.php?id=<?= $l->converted_client_id ?>" class="btn btn-xs btn-success" title="View Converted Client"><i class="fa-solid fa-user"></i> Client</a>
          <?php endif; ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this lead?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="lead_id" value="<?= $l->id ?>">
            <button class="btn btn-xs btn-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <!-- Pagination -->
  <?php if($pages>1): ?>
  <div style="display:flex;justify-content:center;gap:6px;padding:16px">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['page'=>$p])) ?>" class="btn btn-sm <?= $page===$p?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Add Lead Modal -->
<div class="modal-overlay" id="addModal">
  <div class="modal" style="max-width:540px">
    <div class="modal-header"><h3><i class="fa-solid fa-user-plus"></i> Add New Lead</h3><button class="modal-close">✕</button></div>
    <div class="modal-body">
      <form method="POST">
        <?= csrf_field() ?><input type="hidden" name="action" value="add">
        <div class="grid-form-2">
          <div class="form-group"><label>First Name *</label><input name="first_name" class="form-control" required></div>
          <div class="form-group"><label>Last Name</label><input name="last_name" class="form-control"></div>
          <div class="form-group"><label>Email</label><input name="email" type="email" class="form-control"></div>
          <div class="form-group"><label>Phone</label><input name="phone" class="form-control"></div>
          <div class="form-group"><label>Country</label><input name="country" class="form-control"></div>
          <div class="form-group"><label>Source</label>
            <select name="source" class="form-control">
              <?php foreach(['website','referral','social','phone','email','other'] as $s): ?>
              <option value="<?= $s ?>"><?= ucfirst($s) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-group"><label>Notes</label><textarea name="notes" class="form-control" rows="3"></textarea></div>
        <div class="modal-footer"><button class="btn btn-primary" type="submit">Add Lead</button></div>
      </form>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function toggleConvert(id) {
  var d = document.getElementById('cd-'+id);
  if (!d) return;
  var open = d.style.display !== 'none';
  // Close all others
  document.querySelectorAll('[id^="cd-"]').forEach(function(el){ el.style.display='none'; });
  d.style.display = open ? 'none' : 'block';
}
document.addEventListener('click', function(e) {
  if (!e.target.closest('.convert-wrap')) {
    document.querySelectorAll('[id^="cd-"]').forEach(function(el){ el.style.display='none'; });
  }
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
