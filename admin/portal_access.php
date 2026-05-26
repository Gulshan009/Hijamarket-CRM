<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Portal Access';
$pageSection = 'portal_access';
$msg = $msgType = '';

$_paMlmEnabled = (dbVal("SELECT `value` FROM crm_settings WHERE `key`='mlm_enabled' LIMIT 1") !== '0');

// Connect to MLM DB (mlm_system is on the same MySQL server, different database)
$mlm_db = null;
if ($_paMlmEnabled) {
    try {
        $mlm_db = new PDO('mysql:host=localhost;dbname=mlm_system;charset=utf8mb4', 'root', '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        ]);
    } catch (PDOException $e) {
        // MLM DB unavailable — portal still works for Client+IB, MLM column shows N/A
    }
}

// ── POST Actions ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action  = $_POST['action'] ?? '';
    $cid     = (int)($_POST['client_id'] ?? 0);

    // Toggle client portal status
    if ($action === 'toggle_client') {
        $new = $_POST['new_status'];
        if (in_array($new, ['active','suspended','pending'])) {
            dbAffect("UPDATE crm_clients SET status=? WHERE id=?", [$new, $cid]);
            audit($admin->id,$admin->name,'portal_toggle_client','client',$cid,"Status set to $new");
            $msg = "Client #$cid status set to $new."; $msgType = 'success';
        }

    // Toggle IB portal status (or create IB account for client)
    } elseif ($action === 'toggle_ib') {
        $new = $_POST['new_status'];
        $ibId = (int)($_POST['ib_id'] ?? 0);
        if ($ibId && in_array($new, ['active','suspended','pending'])) {
            dbAffect("UPDATE crm_ibs SET status=? WHERE id=?", [$new, $ibId]);
            audit($admin->id,$admin->name,'portal_toggle_ib','ib',$ibId,"Status set to $new via portal access");
            $msg = "IB #$ibId status set to $new."; $msgType = 'success';
        }

    // Create IB account for a client who doesn't have one
    } elseif ($action === 'create_ib') {
        $client = dbRow("SELECT * FROM crm_clients WHERE id=?", [$cid]);
        if ($client) {
            $existing = dbRow("SELECT id FROM crm_ibs WHERE client_id=? OR email=?", [$cid, $client->email]);
            if ($existing) {
                $msg = 'IB account already exists.'; $msgType = 'warning';
            } else {
                $initials = strtoupper(
                    substr(preg_replace('/[^A-Za-z]/','', $client->first_name ?? 'X'), 0, 2).
                    substr(preg_replace('/[^A-Za-z]/','', $client->last_name  ?? 'X'), 0, 2)
                );
                do { $code = ($initials ?: 'IB').mt_rand(1000,9999); }
                while (dbVal("SELECT id FROM crm_ibs WHERE referral_code=?", [$code]));
                $name = trim(($client->first_name ?? '').' '.($client->last_name ?? ''));
                $parentId = (int)($client->ib_id ?? 0);
                $ibId = dbExec(
                    "INSERT INTO crm_ibs (email,password,name,phone,country,referral_code,commission_type,parent_ib_id,status,client_id,notes)
                     VALUES (?,?,?,?,?,?,'lot',?,'active',?,'Created by admin via Portal Access')",
                    [$client->email, $client->password, $name ?: $client->email, $client->phone,
                     $client->country, $code, $parentId, $cid]
                );
                audit($admin->id,$admin->name,'create_ib_portal','ib',$ibId,"Created IB for client #$cid");
                $msg = "IB account created and activated for {$name}."; $msgType = 'success';
            }
        }

    // Toggle MLM status
    } elseif ($action === 'toggle_mlm') {
        $new  = $_POST['new_status'];
        $mlmId = (int)($_POST['mlm_id'] ?? 0);
        if ($mlmId && in_array($new, ['active','suspended'])) {
            global $mlm_db;
            if (!$mlm_db) { $msg = 'MLM DB unavailable.'; $msgType = 'danger'; }
            else {
                $mlm_db->prepare("UPDATE mlm_users SET status=? WHERE id=?")->execute([$new, $mlmId]);
                $msg = "MLM user #$mlmId set to $new."; $msgType = 'success';
            }
        }

    // Bulk: activate all pending IBs that have at least 1 client
    } elseif ($action === 'bulk_activate_ibs') {
        $n = dbAffect("UPDATE crm_ibs SET status='active' WHERE status='pending'");
        audit($admin->id,$admin->name,'bulk_activate_ibs','crm_ibs',0,"Activated $n pending IBs");
        $msg = "Activated $n IB accounts."; $msgType = 'success';

    // Bulk: open all portals for selected clients (create IB if missing, activate MLM if exists)
    } elseif ($action === 'bulk_open_portals') {
        $ids  = array_filter(array_map('intval', (array)($_POST['sel'] ?? [])));
        $done = 0;
        foreach ($ids as $id) {
            $cl = dbRow("SELECT * FROM crm_clients WHERE id=?", [$id]);
            if (!$cl) continue;
            // Activate client
            dbAffect("UPDATE crm_clients SET status='active' WHERE id=?", [$id]);
            // Create/activate IB
            $ib = dbRow("SELECT id FROM crm_ibs WHERE client_id=? OR email=?", [$id, $cl->email]);
            if ($ib) {
                dbAffect("UPDATE crm_ibs SET status='active' WHERE id=?", [$ib->id]);
            } else {
                $ini = strtoupper(substr(preg_replace('/[^A-Za-z]/','', $cl->first_name ?? 'X'),0,2).
                                  substr(preg_replace('/[^A-Za-z]/','', $cl->last_name  ?? 'X'),0,2));
                do { $code = ($ini ?: 'IB').mt_rand(1000,9999); }
                while (dbVal("SELECT id FROM crm_ibs WHERE referral_code=?", [$code]));
                $nm = trim(($cl->first_name ?? '').' '.($cl->last_name ?? ''));
                dbExec(
                    "INSERT INTO crm_ibs (email,password,name,phone,country,referral_code,commission_type,parent_ib_id,status,client_id,notes)
                     VALUES (?,?,?,?,?,?,'lot',?,'active',?,'Bulk portal open by admin')",
                    [$cl->email,$cl->password,$nm ?: $cl->email,$cl->phone,$cl->country,$code,(int)($cl->ib_id??0),$id]
                );
            }
            $done++;
        }
        audit($admin->id,$admin->name,'bulk_open_portals','client',0,"Opened portals for $done clients");
        $msg = "All portals opened for $done user(s)."; $msgType = 'success';
    }
}

// ── Stats ─────────────────────────────────────────────────────────────────────
$_padc2 = isDemoMode() ? ' AND is_demo=1' : '';
$statTotal   = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE 1=1$_padc2");
$statActCl   = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE status='active'$_padc2");
$statIbAct   = (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE status='active'");
$statIbPend  = (int)dbVal("SELECT COUNT(*) FROM crm_ibs WHERE status='pending'");
$statNoIb    = (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE 1=1$_padc2 AND NOT EXISTS (SELECT 1 FROM crm_ibs i WHERE i.client_id=c.id OR i.email=c.email)");

$mlmActive = 0;
global $mlm_db;
if ($mlm_db) {
    $s = $mlm_db->query("SELECT COUNT(*) FROM mlm_users WHERE status='active'");
    $mlmActive = (int)$s->fetchColumn();
}

// ── Filters ───────────────────────────────────────────────────────────────────
$search      = trim($_GET['q'] ?? '');
$filterPortal= $_GET['portal'] ?? 'all'; // all | has_ib | no_ib | mlm | no_mlm
$filterStatus= $_GET['status'] ?? 'all'; // all | active | pending | suspended
$page        = max(1, (int)($_GET['p'] ?? 1));
$perPage     = 50;

// ── Query ─────────────────────────────────────────────────────────────────────
$_padc = isDemoMode() ? ' AND c.is_demo=1' : '';
$where  = 'WHERE 1=1'.$_padc;
$params = [];

if ($search) {
    $s = "%{$search}%";
    $where  .= ' AND (c.email LIKE ? OR c.first_name LIKE ? OR c.last_name LIKE ?)';
    $params  = array_merge($params, [$s,$s,$s]);
}
if ($filterStatus !== 'all') {
    $where  .= ' AND c.status=?'; $params[] = $filterStatus;
}
if ($filterPortal === 'has_ib') {
    $where .= ' AND EXISTS (SELECT 1 FROM crm_ibs i WHERE i.client_id=c.id OR i.email=c.email)';
} elseif ($filterPortal === 'no_ib') {
    $where .= ' AND NOT EXISTS (SELECT 1 FROM crm_ibs i WHERE i.client_id=c.id OR i.email=c.email)';
}

$total  = (int)dbVal("SELECT COUNT(*) FROM crm_clients c $where", $params);
$pages  = max(1, ceil($total / $perPage));
$offset = ($page - 1) * $perPage;

$clients = dbRows(
    "SELECT c.id, c.email, c.first_name, c.last_name, c.status AS cl_status, c.last_login,
            i.id AS ib_id, i.status AS ib_status, i.referral_code, i.total_commission
     FROM crm_clients c
     LEFT JOIN crm_ibs i ON (i.client_id = c.id OR (i.client_id=0 AND i.email=c.email))
     $where
     ORDER BY c.id DESC
     LIMIT $perPage OFFSET $offset",
    $params
);

// Bulk-load MLM user data for this page's clients
$mlmByEmail = [];
if ($mlm_db && $clients) {
    $emails = array_unique(array_column($clients, 'email'));
    $ph = implode(',', array_fill(0, count($emails), '?'));
    $st = $mlm_db->prepare("SELECT id, email, status AS mlm_status, current_level, total_invested, wallet_balance FROM mlm_users WHERE email IN ($ph)");
    $st->execute($emails);
    foreach ($st->fetchAll(PDO::FETCH_OBJ) as $mu) {
        $mlmByEmail[strtolower($mu->email)] = $mu;
    }
}

ob_start();
?>
<style>
.portal-badge{display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:20px;font-size:11px;font-weight:600}
.portal-badge.active{background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.2)}
.portal-badge.pending{background:rgba(251,191,36,.1);color:#fbbf24;border:1px solid rgba(251,191,36,.2)}
.portal-badge.suspended{background:rgba(248,113,113,.1);color:#f87171;border:1px solid rgba(248,113,113,.2)}
.portal-badge.none{background:rgba(255,255,255,.04);color:var(--fg3);border:1px solid var(--bor)}
.portal-row td{vertical-align:middle}
.action-cell{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
</style>

<div class="page-header">
  <div>
    <h1><i class="fa fa-key" style="margin-right:8px;color:var(--acc)"></i>Portal Access Manager</h1>
    <p>Unified control for Client Portal, IB Portal, and MLM Portal access for all users</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <form method="POST">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="bulk_activate_ibs">
      <button class="btn btn-success btn-sm" onclick="return confirm('Activate all pending IB accounts?')">
        <i class="fa fa-unlock"></i> Activate All Pending IBs (<?=$statIbPend?>)
      </button>
    </form>
    <?php if ($_paMlmEnabled): ?>
    <a href="<?=ADMIN_URL?>/mlm/admin/users.php" class="btn btn-info btn-sm">
      <i class="fa fa-diagram-project"></i> MLM Admin
    </a>
    <?php endif; ?>
  </div>
</div>

<?php if($msg):?><div class="alert alert-<?=$msgType?>"><?=e($msg)?></div><?php endif;?>

<!-- Stats Row -->
<div class="stat-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="label">Total Users</div>
    <div class="value"><?=number_format($statTotal)?></div>
    <div class="sub"><?=number_format($statActCl)?> active clients</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-user" style="color:#6c8cff"></i> Client Portal</div>
    <div class="value" style="color:#6c8cff"><?=number_format($statActCl)?></div>
    <div class="sub">active accounts</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-handshake" style="color:#34d399"></i> IB Portal</div>
    <div class="value" style="color:#34d399"><?=number_format($statIbAct)?></div>
    <div class="sub"><?=number_format($statIbPend)?> pending · <?=number_format($statNoIb)?> no account</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-diagram-project" style="color:#f59e0b"></i> MLM Portal</div>
    <div class="value" style="color:#f59e0b"><?=number_format($mlmActive)?></div>
    <div class="sub">active MLM accounts</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-circle-check" style="color:#a78bfa"></i> All 3 Portals</div>
    <div class="value" style="color:#a78bfa"><?=number_format(min($statActCl,$statIbAct,$mlmActive))?></div>
    <div class="sub">est. fully-opened users</div>
  </div>
</div>

<!-- Filters -->
<form method="GET" style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
  <div>
    <label class="form-label" style="margin-bottom:4px">Search</label>
    <input type="text" name="q" class="form-control" style="width:220px" placeholder="Email or name…" value="<?=e($search)?>">
  </div>
  <div>
    <label class="form-label" style="margin-bottom:4px">Portal</label>
    <select name="portal" class="form-control" style="width:150px">
      <option value="all" <?=$filterPortal==='all'?'selected':''?>>All Users</option>
      <option value="has_ib" <?=$filterPortal==='has_ib'?'selected':''?>>Has IB Account</option>
      <option value="no_ib" <?=$filterPortal==='no_ib'?'selected':''?>>No IB Account</option>
    </select>
  </div>
  <div>
    <label class="form-label" style="margin-bottom:4px">Client Status</label>
    <select name="status" class="form-control" style="width:140px">
      <option value="all" <?=$filterStatus==='all'?'selected':''?>>All Statuses</option>
      <option value="active" <?=$filterStatus==='active'?'selected':''?>>Active</option>
      <option value="pending" <?=$filterStatus==='pending'?'selected':''?>>Pending</option>
      <option value="suspended" <?=$filterStatus==='suspended'?'selected':''?>>Suspended</option>
    </select>
  </div>
  <button class="btn btn-secondary btn-sm">Filter</button>
  <a href="portal_access.php" class="btn btn-secondary btn-sm">Reset</a>
  <div style="margin-left:auto;font-size:12px;color:var(--fg2);align-self:flex-end">
    Showing <?=number_format(($page-1)*$perPage+1)?>–<?=number_format(min($page*$perPage,$total))?> of <?=number_format($total)?>
  </div>
</form>

<!-- Bulk form wrapping the table -->
<form method="POST" id="bulk-form">
  <?=csrf_field()?>
  <input type="hidden" name="action" value="bulk_open_portals">

  <div class="tbl-wrap">
    <div class="tbl-head" style="gap:8px">
      <h3>Users &amp; Portal Access</h3>
      <div style="display:flex;gap:8px;margin-left:auto">
        <button type="button" class="btn btn-secondary btn-sm" onclick="selAll(true)">Select All</button>
        <button type="button" class="btn btn-secondary btn-sm" onclick="selAll(false)">Deselect</button>
        <button type="submit" class="btn btn-primary btn-sm"
                onclick="return confirm('Open all 3 portals for selected users?')">
          <i class="fa fa-unlock"></i> Open Portals for Selected
        </button>
      </div>
    </div>
    <table>
      <thead>
        <tr>
          <th style="width:36px"><input type="checkbox" id="sel-all" onchange="selAll(this.checked)"></th>
          <th>User</th>
          <th>Client Portal</th>
          <th>IB Portal</th>
          <?php if ($_paMlmEnabled): ?><th>MLM Portal</th><?php endif; ?>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach($clients as $c):
        $mlmUser = $mlmByEmail[strtolower($c->email)] ?? null;
        $name    = trim(($c->first_name ?? '').' '.($c->last_name ?? '')) ?: $c->email;
        $clSt    = $c->cl_status ?? 'pending';
        $ibSt    = $c->ib_id ? ($c->ib_status ?? 'pending') : null;
        $mlmSt   = $mlmUser ? ($mlmUser->mlm_status ?? 'active') : null;
      ?>
      <tr class="portal-row">
        <td><input type="checkbox" name="sel[]" value="<?=$c->id?>"></td>
        <td>
          <div style="font-weight:600;font-size:13px"><?=e($name)?></div>
          <div style="font-size:11px;color:var(--fg2)"><?=e($c->email)?></div>
          <?php if($c->last_login):?>
          <div style="font-size:10px;color:var(--muted)">Last: <?=date('d M y', strtotime($c->last_login))?></div>
          <?php endif;?>
        </td>

        <!-- Client Portal -->
        <td>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <span class="portal-badge <?=$clSt?>"><?=ucfirst($clSt)?></span>
            <div style="display:flex;gap:4px">
              <?php if($clSt !== 'active'):?>
              <form method="POST" style="margin:0">
                <?=csrf_field()?><input type="hidden" name="action" value="toggle_client">
                <input type="hidden" name="client_id" value="<?=$c->id?>">
                <input type="hidden" name="new_status" value="active">
                <button class="btn btn-success" style="padding:3px 8px;font-size:11px" title="Activate client">✓</button>
              </form>
              <?php else:?>
              <form method="POST" style="margin:0">
                <?=csrf_field()?><input type="hidden" name="action" value="toggle_client">
                <input type="hidden" name="client_id" value="<?=$c->id?>">
                <input type="hidden" name="new_status" value="suspended">
                <button class="btn btn-danger" style="padding:3px 8px;font-size:11px" title="Suspend client" onclick="return confirm('Suspend client?')">⊗</button>
              </form>
              <?php endif;?>
            </div>
          </div>
        </td>

        <!-- IB Portal -->
        <td>
          <?php if($ibSt !== null):?>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <span class="portal-badge <?=$ibSt?>"><?=ucfirst($ibSt)?></span>
            <?php if($c->referral_code):?>
            <span style="font-size:10px;color:var(--fg3);font-family:monospace"><?=e($c->referral_code)?></span>
            <?php endif;?>
            <div style="display:flex;gap:4px">
              <?php if($ibSt !== 'active'):?>
              <form method="POST" style="margin:0">
                <?=csrf_field()?><input type="hidden" name="action" value="toggle_ib">
                <input type="hidden" name="client_id" value="<?=$c->id?>">
                <input type="hidden" name="ib_id" value="<?=$c->ib_id?>">
                <input type="hidden" name="new_status" value="active">
                <button class="btn btn-success" style="padding:3px 8px;font-size:11px" title="Activate IB">✓</button>
              </form>
              <?php else:?>
              <form method="POST" style="margin:0">
                <?=csrf_field()?><input type="hidden" name="action" value="toggle_ib">
                <input type="hidden" name="client_id" value="<?=$c->id?>">
                <input type="hidden" name="ib_id" value="<?=$c->ib_id?>">
                <input type="hidden" name="new_status" value="suspended">
                <button class="btn btn-danger" style="padding:3px 8px;font-size:11px" title="Suspend IB" onclick="return confirm('Suspend IB?')">⊗</button>
              </form>
              <?php endif;?>
            </div>
            <?php if($c->total_commission > 0):?>
            <div style="font-size:10px;color:#34d399">$<?=number_format((float)$c->total_commission,2)?> earned</div>
            <?php endif;?>
          </div>
          <?php else:?>
          <form method="POST" style="margin:0">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="create_ib">
            <input type="hidden" name="client_id" value="<?=$c->id?>">
            <button class="btn btn-secondary" style="padding:4px 10px;font-size:11px" title="Create IB account for this client">
              <i class="fa fa-plus"></i> Create IB
            </button>
          </form>
          <?php endif;?>
        </td>

        <!-- MLM Portal -->
        <?php if ($_paMlmEnabled): ?>
        <td>
          <?php if($mlmUser):?>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap">
            <span class="portal-badge <?=$mlmSt?>"><?=ucfirst($mlmSt)?></span>
            <div style="font-size:11px">
              <?php if($mlmUser->current_level > 0):?>
              <span class="badge badge-info" style="font-size:10px">L<?=$mlmUser->current_level?></span>
              <?php endif;?>
              <?php if($mlmUser->total_invested > 0):?>
              <span style="color:var(--fg2)">$<?=number_format($mlmUser->total_invested,0)?></span>
              <?php endif;?>
            </div>
            <?php if($mlmSt !== 'active'):?>
            <form method="POST" style="margin:0">
              <?=csrf_field()?><input type="hidden" name="action" value="toggle_mlm">
              <input type="hidden" name="client_id" value="<?=$c->id?>">
              <input type="hidden" name="mlm_id" value="<?=$mlmUser->id?>">
              <input type="hidden" name="new_status" value="active">
              <button class="btn btn-success" style="padding:3px 8px;font-size:11px">✓</button>
            </form>
            <?php else:?>
            <form method="POST" style="margin:0">
              <?=csrf_field()?><input type="hidden" name="action" value="toggle_mlm">
              <input type="hidden" name="client_id" value="<?=$c->id?>">
              <input type="hidden" name="mlm_id" value="<?=$mlmUser->id?>">
              <input type="hidden" name="new_status" value="suspended">
              <button class="btn btn-danger" style="padding:3px 8px;font-size:11px" onclick="return confirm('Suspend MLM user?')">⊗</button>
            </form>
            <?php endif;?>
          </div>
          <?php else:?>
          <span class="portal-badge none"><i class="fa fa-minus"></i> Not in MLM</span>
          <?php endif;?>
        </td>
        <?php endif; ?>

        <!-- Actions -->
        <td>
          <div class="action-cell">
            <a href="client_view.php?id=<?=$c->id?>" class="btn btn-secondary btn-sm" title="View client">
              <i class="fa fa-eye"></i>
            </a>
            <?php if($c->ib_id):?>
            <a href="ib_view.php?id=<?=$c->ib_id?>" class="btn btn-secondary btn-sm" title="View IB">
              <i class="fa fa-handshake"></i>
            </a>
            <?php endif;?>
            <a href="login_as.php?tab=clients&q=<?=urlencode($c->email)?>" class="btn btn-info btn-sm" title="Login as client">
              <i class="fa fa-user-lock"></i>
            </a>
            <?php if($mlmUser):?>
            <a href="/mlm/admin/user_view.php?id=<?=$mlmUser->id?>" class="btn btn-warning btn-sm"
               style="padding:5px 8px;font-size:11px;background:rgba(245,158,11,.12);color:#f59e0b;border:1px solid rgba(245,158,11,.25)" title="View MLM profile">
              <i class="fa fa-diagram-project"></i>
            </a>
            <?php endif;?>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$clients):?>
      <tr><td colspan="<?= $_paMlmEnabled ? 6 : 5 ?>" style="text-align:center;padding:40px;color:var(--fg2)">No users found matching filters.</td></tr>
      <?php endif;?>
      </tbody>
    </table>
  </div>
</form>

<!-- Pagination -->
<?php if($pages > 1):?>
<div style="display:flex;gap:6px;justify-content:center;margin-top:18px;flex-wrap:wrap">
  <?php
  $base = '?q='.urlencode($search).'&portal='.urlencode($filterPortal).'&status='.urlencode($filterStatus);
  for($i=1;$i<=$pages;$i++):
    $active = $i === $page;
  ?>
  <a href="<?=$base?>&p=<?=$i?>"
     style="padding:6px 12px;border-radius:8px;font-size:13px;text-decoration:none;
            <?=$active ? 'background:var(--acc);color:#fff' : 'background:var(--card);color:var(--fg2);border:1px solid var(--bor)'?>">
    <?=$i?>
  </a>
  <?php endfor; ?>
</div>
<?php endif;?>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function selAll(v){
  document.querySelectorAll('input[name="sel[]"]').forEach(function(cb){cb.checked=v});
  var sa = document.getElementById('sel-all'); if(sa) sa.checked=v;
}
document.getElementById('sel-all')?.addEventListener('change', function(){selAll(this.checked);});
</script>

<!-- Team Improvement Notes (admin-only) -->
<div class="card" style="margin-top:28px;border-color:rgba(245,158,11,.2)">
  <h3 style="font-size:14px;font-weight:700;margin-bottom:14px;color:#f59e0b">
    <i class="fa fa-lightbulb"></i> Recommended Improvements
  </h3>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
    <?php foreach([
      ['fa-envelope','Email Verification','No email verification on registration — any email can be used. Add OTP or Mailgun verification.'],
      ['fa-mobile','2FA / OTP Login','No two-factor auth on any portal. Add TOTP or SMS OTP for IB and MLM logins.'],
      ['fa-clock','Auto-IB Activation Rule','Consider auto-activating IB only after KYC approval, not immediately on registration.'],
      ['fa-chart-line','Live CT Profit Sync','CT profits are entered manually. Integrate MT5 API to auto-record monthly equity change.'],
      ['fa-rotate','Cron Automation','daily_sync.php runs manually. Set up a Windows Task Scheduler or cron job to run it twice daily.'],
      ['fa-coins','Commission Withdrawal Flow','No MLM withdrawal approval flow yet — set up a review queue before crediting bank/wallet.'],
      ['fa-id-card','KYC Gate on IB','IBs with pending KYC can trade commissions. Consider blocking IB withdrawals until KYC approved.'],
      ['fa-bell','Automated Notifications','IB approval/suspension should notify the IB by email. Wire into SendGrid/Mailgun.'],
      ['fa-shield','Referral Fraud Detection','Same IP or device registering multiple MLM accounts — add device fingerprint or IP rate limiting.'],
      ['fa-file-export','Bulk Export','No CSV/Excel export on any portal table — add export to deposits, commissions, and this page.'],
    ] as [$icon,$title,$desc]):?>
    <div style="background:rgba(245,158,11,.04);border:1px solid rgba(245,158,11,.12);border-radius:10px;padding:12px 14px;display:flex;gap:10px">
      <i class="fa <?=$icon?>" style="color:#f59e0b;margin-top:2px;flex-shrink:0"></i>
      <div>
        <div style="font-size:13px;font-weight:600;color:var(--fg);margin-bottom:3px"><?=$title?></div>
        <div style="font-size:12px;color:var(--fg2);line-height:1.5"><?=$desc?></div>
      </div>
    </div>
    <?php endforeach;?>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
