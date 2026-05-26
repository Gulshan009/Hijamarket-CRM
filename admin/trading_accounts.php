<?php
/**
 * Admin — Trading Accounts
 * View all MT5 trading accounts, link/unlink to CRM clients,
 * add existing MT5 accounts to a client.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Link an MT5 account to a client ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='link_mt5') {
        $clientId = (int)($_POST['client_id']??0);
        $mt5Login = (int)($_POST['mt5_login']??0);
        $setPrimary = !empty($_POST['set_primary']);
        if ($clientId && $mt5Login) {
            $res = apiGet("/api/account/$mt5Login");
            if (!($res['success']??false)) {
                $msg="MT5 account #$mt5Login not found on the server."; $msgType='danger';
            } else {
                $existing = dbRow("SELECT ca.client_id, c.first_name, c.last_name FROM crm_client_accounts ca JOIN crm_clients c ON c.id=ca.client_id WHERE ca.mt5_login=? AND ca.client_id!=? LIMIT 1",[$mt5Login,$clientId]);
                if ($existing) {
                    $msg="Account #$mt5Login is already linked to {$existing->first_name} {$existing->last_name}."; $msgType='danger';
                } else {
                    $grp = $res['group']??$res['Group']??'';
                    $existingAccs = getClientAccounts($clientId);
                    addClientAccount($clientId, $mt5Login, $grp, '', empty($existingAccs)||$setPrimary);
                    audit($admin->id,$admin->name,'link_mt5','client',$clientId,"Linked MT5 #$mt5Login to client #$clientId");
                    notify('client',$clientId,'MT5 Account Linked',"Your MT5 trading account #$mt5Login has been linked to your account.");
                    $restoreHistory = !empty($_POST['restore_history']);
                    $msg="MT5 #$mt5Login linked to client successfully."; $msgType='success';
                    // Pass restore flag to JS via query param
                    if ($restoreHistory) {
                        $qf = $_GET['filter'] ?? 'all';
                        $qq = trim($_GET['q'] ?? '');
                        $qp = max(1, (int)($_GET['p'] ?? 1));
                        header("Location: trading_accounts.php?filter=$qf&q=".urlencode($qq)."&p=$qp&msg=linked&restore_client=$clientId&restore_login=$mt5Login");
                        exit;
                    }
                }
            }
        }
    } elseif ($act==='unlink_mt5') {
        $clientId = (int)($_POST['client_id']??0);
        $mt5Login = (int)($_POST['mt5_login']??0);
        if ($clientId && $mt5Login) {
            removeClientAccount($clientId, $mt5Login);
            audit($admin->id,$admin->name,'unlink_mt5','client',$clientId,"Unlinked MT5 #$mt5Login from client #$clientId");
            $msg="MT5 account #$mt5Login unlinked."; $msgType='success';
        }
    } elseif ($act==='create_mt5') {
        $clientId = (int)($_POST['client_id']??0);
        $client = dbRow("SELECT * FROM crm_clients WHERE id=?",[$clientId]);
        if ($client) {
            $grp   = trim($_POST['mt5_group']??'real\\USD');
            $lev   = max(1,(int)($_POST['leverage']??100));
            $label = trim($_POST['account_label']??'');
            $masterPw   = 'Tr@de'.mt_rand(1000,9999);
            $investorPw = 'Inv@'.mt_rand(1000,9999);
            $res = apiPost('/api/User/create',[
                'login'            => 0,
                'name'             => $client->first_name.' '.$client->last_name,
                'email'            => $client->email,
                'phone'            => $client->phone??'',
                'group'            => $grp,
                'leverage'         => $lev,
                'masterPassword'   => $masterPw,
                'investorPassword' => $investorPw,
            ]);
            if ($res['success']??false) {
                $newLogin = (int)($res['user']['login']??$res['login']??$res['Login']??0);
                if ($newLogin) {
                    $existingAccs = getClientAccounts($clientId);
                    addClientAccount($clientId, $newLogin, $grp, $label, empty($existingAccs));
                    // Store MT5 passwords encrypted at rest
                    dbAffect("UPDATE crm_client_accounts SET master_password=?,investor_password=? WHERE client_id=? AND mt5_login=?",
                        [crmEncrypt($masterPw), crmEncrypt($investorPw), $clientId, $newLogin]);
                    audit($admin->id,$admin->name,'create_mt5','client',$clientId,"Created MT5 #$newLogin for client #$clientId");
                    $msg="New MT5 account #$newLogin created and linked."; $msgType='success';
                } else {
                    $msg='Account created but login not returned. Check MT5 server.'; $msgType='warning';
                }
            } else {
                $msg="Failed to create MT5 account: ".($res['message']??$res['error']??'Unknown error'); $msgType='danger';
            }
        }
    }
}

// Handle post-link restore message
if (($_GET['msg']??'') === 'linked') {
    $msg = 'MT5 account linked successfully. Restoring transaction history…';
    $msgType = 'success';
}

// ── Filters ───────────────────────────────────────────────────────────────────
$search  = trim($_GET['q']??'');
$filter  = $_GET['filter']??'all'; // all | linked | unlinked
$page    = max(1,(int)($_GET['p']??1));
$perPage = 30;

$_dc = isDemoMode() ? ' AND c.is_demo=1' : '';
$where  = 'WHERE 1=1'.$_dc; $params=[];
if ($filter==='linked')   { $where.=' AND EXISTS (SELECT 1 FROM crm_client_accounts ca WHERE ca.client_id=c.id AND ca.status="active")'; }
if ($filter==='unlinked') { $where.=' AND NOT EXISTS (SELECT 1 FROM crm_client_accounts ca WHERE ca.client_id=c.id AND ca.status="active")'; }
if ($search) {
    $where.=' AND (c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ? OR EXISTS(SELECT 1 FROM crm_client_accounts ca WHERE ca.client_id=c.id AND CAST(ca.mt5_login AS CHAR) LIKE ?))';
    $s="%$search%"; $params=array_merge($params,[$s,$s,$s,$s]);
}

$_dcc = isDemoMode() ? ' WHERE client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$total   = (int)dbVal("SELECT COUNT(*) FROM crm_clients c $where",$params);
$clients = dbRows("SELECT c.*, CONCAT(c.first_name,' ',c.last_name) AS full_name
    FROM crm_clients c $where ORDER BY c.id DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages   = max(1,ceil($total/$perPage));

$_dcc2 = isDemoMode() ? ' AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$totalLinked   = (int)dbVal("SELECT COUNT(DISTINCT client_id) FROM crm_client_accounts WHERE status='active'$_dcc2");
$totalAccounts = (int)dbVal("SELECT COUNT(*) FROM crm_client_accounts WHERE status='active'$_dcc2");
$totalUnlinked = (int)dbVal("SELECT COUNT(*) FROM crm_clients c WHERE 1=1$_dc AND NOT EXISTS (SELECT 1 FROM crm_client_accounts ca WHERE ca.client_id=c.id AND ca.status='active')");

$ibs = dbRows("SELECT id,name,referral_code FROM crm_ibs WHERE status='active' ORDER BY name");

$pageTitle='Trading Accounts'; $pageSection='trading_accounts';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-chart-column"></i>Trading Accounts</h1>
    <div class="breadcrumb">View and manage MT5 trading accounts linked to clients</div></div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Stats -->
<div class="stats-grid">
  <div class="stat-card"><div class="val"><?= $total ?></div><div class="lbl">Total Clients</div></div>
  <div class="stat-card green"><div class="val"><?= $totalLinked ?></div><div class="lbl">Clients with MT5</div></div>
  <div class="stat-card blue"><div class="val"><?= $totalAccounts ?></div><div class="lbl">Total MT5 Accounts</div></div>
  <div class="stat-card orange"><div class="val"><?= $totalUnlinked ?></div><div class="lbl">No MT5 Account</div></div>
</div>

<!-- MT5 Account Lookup Tool -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header" style="gap:10px">
    <h2 style="margin:0"><i class="fa-solid fa-magnifying-glass-chart"></i> MT5 Account Lookup</h2>
    <span style="font-size:12px;color:var(--fg2)">Fetch live MT5 account details directly from the MT5 Manager</span>
  </div>
  <div style="padding:14px 16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <input type="number" id="lu-login" class="form-control" placeholder="MT5 Login e.g. 4690001" style="max-width:220px" onkeydown="if(event.key==='Enter')mt5Lookup()">
    <button class="btn btn-primary" onclick="mt5Lookup()"><i class="fa-solid fa-satellite-dish"></i> Fetch from MT5</button>
    <button class="btn btn-outline" id="lu-clear" onclick="document.getElementById('lu-result').style.display='none';document.getElementById('lu-login').value=''" style="display:none">✕ Clear</button>
  </div>
  <div id="lu-result" style="display:none;padding:0 16px 16px"></div>
</div>

<!-- Filters & Search -->
<div class="card">
  <div class="card-header" style="flex-wrap:wrap;gap:10px">
    <div style="display:flex;gap:6px">
      <a href="?filter=all<?= $search?"&q=".urlencode($search):'' ?>" class="btn <?= $filter==='all'?'btn-primary':'btn-outline' ?>">All (<?= $total ?>)</a>
      <a href="?filter=linked<?= $search?"&q=".urlencode($search):'' ?>" class="btn <?= $filter==='linked'?'btn-primary':'btn-outline' ?>">Linked (<?= $totalLinked ?>)</a>
      <a href="?filter=unlinked<?= $search?"&q=".urlencode($search):'' ?>" class="btn <?= $filter==='unlinked'?'btn-primary':'btn-outline' ?>">Unlinked (<?= $totalUnlinked ?>)</a>
    </div>
    <form method="get" style="display:flex;gap:8px;flex:1;max-width:340px">
      <input type="hidden" name="filter" value="<?= e($filter) ?>">
      <input type="text" name="q" class="form-control" placeholder="Search name, email, MT5 login…" value="<?= e($search) ?>">
      <button class="btn btn-primary">Go</button>
    </form>
  </div>

  <?php if(!$clients): ?>
    <div class="empty"><i class="fa-solid fa-chart-column"></i><p>No clients found.</p></div>
  <?php else: ?>
  <div style="overflow-x:auto">
  <table class="data-table">
    <thead>
      <tr><th>ID</th><th>Client</th><th>Email</th><th>MT5 Login</th><th>Status</th><th>KYC</th><th>Linked IB</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach($clients as $c):
      $cAccounts = getClientAccounts($c->id);
    ?>
    <tr>
      <td style="color:var(--muted)">#<?= $c->id ?></td>
      <td><a href="client_view.php?id=<?= $c->id ?>" style="color:var(--acc);font-weight:600"><?= e($c->full_name) ?></a></td>
      <td style="font-size:12px;color:var(--muted)"><?= e($c->email) ?></td>
      <td>
        <?php if($cAccounts): ?>
          <?php foreach($cAccounts as $ca): ?>
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:4px;position:relative">
            <code style="background:rgba(34,197,94,0.1);color:#22c55e;padding:2px 8px;border-radius:4px;font-size:12px"><?= (int)$ca->mt5_login ?></code>
            <?php if($ca->is_primary): ?><span style="font-size:10px;color:var(--acc);font-weight:700">PRIMARY</span><?php endif; ?>
            <?php if($ca->label): ?><span style="font-size:11px;color:var(--muted)"><?= e($ca->label) ?></span><?php endif; ?>
            <button class="btn btn-xs btn-outline" title="Show passwords" style="padding:1px 6px;font-size:10px;border-color:var(--green);color:var(--green)"
              onclick="event.stopPropagation();this.nextElementSibling.style.display=this.nextElementSibling.style.display==='none'?'block':'none'"><i class="fa-solid fa-key"></i></button>
            <?php $_dmpw = crmDecrypt($ca->master_password??''); $_dipw = crmDecrypt($ca->investor_password??''); ?>
            <div data-pw-pop style="display:none;position:absolute;z-index:10;background:var(--bg);border:1px solid var(--bor);border-radius:8px;padding:8px 12px;box-shadow:0 4px 16px rgba(0,0,0,.25);font-size:11px;white-space:nowrap;top:100%;left:0;margin-top:2px" onclick="event.stopPropagation()">
              <div style="margin-bottom:4px"><span style="color:var(--fg2)">Master:</span> <?php if($_dmpw): ?><code style="user-select:all"><?= e($_dmpw) ?></code>
              <button class="btn btn-xs btn-outline" style="padding:0 3px;font-size:9px;margin-left:4px" onclick="navigator.clipboard.writeText('<?= e($_dmpw) ?>')"><i class="fa-solid fa-copy"></i></button><?php else: ?><span style="color:var(--muted)">Not set</span><?php endif; ?></div>
              <div><span style="color:var(--fg2)">Investor:</span> <?php if($_dipw): ?><code style="user-select:all"><?= e($_dipw) ?></code>
              <button class="btn btn-xs btn-outline" style="padding:0 3px;font-size:9px;margin-left:4px" onclick="navigator.clipboard.writeText('<?= e($_dipw) ?>')"><i class="fa-solid fa-copy"></i></button><?php else: ?><span style="color:var(--muted)">Not set</span><?php endif; ?></div>
            </div>
            <button class="btn btn-xs btn-outline" title="Change MT5 Password" style="padding:1px 6px;font-size:10px"
              onclick="openMt5Pw(<?= (int)$ca->mt5_login ?>)"><i class="fa-solid fa-key"></i></button>
            <button class="btn btn-xs btn-outline" title="Restore MT5 History" style="padding:1px 6px;font-size:10px;border-color:var(--ora);color:var(--ora)"
              onclick="restoreHistory(<?= $c->id ?>,<?= (int)$ca->mt5_login ?>)"><i class="fa-solid fa-clock-rotate-left"></i></button>
            <form method="post" style="display:inline" onsubmit="return confirm('Unlink MT5 #<?= (int)$ca->mt5_login ?> from this client?')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="unlink_mt5">
              <input type="hidden" name="client_id" value="<?= $c->id ?>">
              <input type="hidden" name="mt5_login" value="<?= (int)$ca->mt5_login ?>">
              <button class="btn btn-xs btn-danger" title="Unlink this account" style="padding:1px 6px;font-size:10px"><i class="fa-solid fa-link-slash"></i></button>
            </form>
          </div>
          <?php endforeach; ?>
        <?php else: ?>
          <span style="color:var(--muted);font-size:12px">— none —</span>
        <?php endif; ?>
      </td>
      <td><?= badge($c->status) ?></td>
      <td><?= badge($c->kyc_status??'none') ?></td>
      <td style="font-size:12px;color:var(--muted)">
        <?php $cib = $c->ib_id ? dbRow("SELECT name FROM crm_ibs WHERE id=?",[$c->ib_id]) : null; ?>
        <?= $cib ? e($cib->name) : '—' ?>
      </td>
      <td style="white-space:nowrap">
        <button class="btn btn-xs btn-outline"
          onclick="openLink(<?= $c->id ?>,<?= e(json_encode($c->full_name)) ?>)"
          title="Link existing MT5"><i class="fa-solid fa-link"></i> Link</button>
        <button class="btn btn-xs btn-primary" onclick="openCreate(<?= $c->id ?>,<?= e(json_encode($c->full_name)) ?>)"
          title="Create new MT5 account"><i class="fa-solid fa-plus"></i> Create</button>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <!-- Pagination -->
  <?php if($pages>1): ?>
  <div style="padding:12px 16px;display:flex;gap:6px;justify-content:center">
    <?php for($i=1;$i<=$pages;$i++): ?>
      <a href="?filter=<?= $filter ?>&q=<?= urlencode($search) ?>&p=<?= $i ?>" class="btn btn-xs <?= $i===$page?'btn-primary':'btn-outline' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Link MT5 Modal -->
<div class="modal-overlay" id="linkModal">
  <div class="modal" style="max-width:460px">
    <div class="modal-header">
      <h3>Link MT5 Account — <span id="lmName"></span></h3>
      <button class="modal-close">×</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="link_mt5">
      <input type="hidden" name="client_id" id="lmClientId">
      <div class="modal-body">
        <p style="font-size:13px;color:var(--muted);margin-bottom:14px">Enter the existing MT5 login number to link it to this client. The account must already exist on the MT5 server.</p>
        <div class="form-group">
          <label>MT5 Login Number *</label>
          <input type="number" name="mt5_login" id="lmLogin" class="form-control" min="1" required placeholder="e.g. 10024">
        </div>
        <div class="form-group">
          <label>Account Label <span style="color:var(--muted);font-weight:400">(optional)</span></label>
          <input type="text" name="account_label" class="form-control" placeholder="e.g. Main, Scalping, EA Bot">
        </div>
        <div class="form-group">
          <label class="toggle-wrap" style="display:flex;align-items:center;gap:10px;cursor:pointer">
            <input type="checkbox" name="set_primary" value="1" style="width:auto">
            <span>Set as Primary Account</span>
          </label>
          <div style="font-size:11px;color:var(--muted);margin-top:4px">Primary account is shown by default on client dashboard. If client has no accounts yet, this is set automatically.</div>
        </div>
        <div class="form-group">
          <label class="toggle-wrap" style="display:flex;align-items:center;gap:10px;cursor:pointer">
            <input type="checkbox" name="restore_history" id="lmRestore" value="1" checked style="width:auto">
            <span>Restore Transaction History from MT5</span>
          </label>
          <div style="font-size:11px;color:var(--muted);margin-top:4px">Import past deposits & withdrawals from the MT5 account into CRM records. Safe to run — duplicates are skipped.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-link"></i> Link Account</button>
      </div>
    </form>
  </div>
</div>

<!-- Create MT5 Modal -->
<div class="modal-overlay" id="createModal">
  <div class="modal" style="max-width:460px">
    <div class="modal-header">
      <h3>Create MT5 Account — <span id="cmName"></span></h3>
      <button class="modal-close">×</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_mt5">
      <input type="hidden" name="client_id" id="cmClientId">
      <div class="modal-body">
        <p style="font-size:13px;color:var(--muted);margin-bottom:14px">Creates a new MT5 account on the server and links it to this client automatically.</p>
        <div class="form-group">
          <label>Account Label <span style="color:var(--muted);font-weight:400">(optional)</span></label>
          <input type="text" name="account_label" class="form-control" placeholder="e.g. Main, Scalping, EA Bot">
        </div>
        <div class="form-group">
          <label>Account Group</label>
          <select name="mt5_group" id="cmGroup" class="form-control" required>
            <option value="">Loading groups…</option>
          </select>
          <div id="cmGroupHint" style="font-size:11px;color:var(--muted);margin-top:4px"></div>
        </div>
        <div class="form-group">
          <label>Leverage</label>
          <select name="leverage" class="form-control">
            <?php foreach([10,25,50,100,200,500,1000] as $lv): ?>
              <option value="<?= $lv ?>" <?= $lv==100?'selected':'' ?>>1:<?= $lv ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div style="background:rgba(108,140,255,0.08);padding:10px;border-radius:6px;font-size:12px;color:var(--muted)">
          <i class="fa-solid fa-circle-info"></i> A temporary password will be generated. The client should change it from their MT5 terminal.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create Account</button>
      </div>
    </form>
  </div>
</div>

<!-- View Account Details Panel -->
<div class="modal-overlay" id="viewModal">
  <div class="modal" style="max-width:680px">
    <div class="modal-header">
      <h3>MT5 Account Details — <span id="vmName"></span></h3>
      <button class="modal-close">×</button>
    </div>
    <div class="modal-body" id="vmBody">
      <div style="text-align:center;padding:30px;color:var(--muted)"><i class="fa-solid fa-spinner fa-spin"></i> Loading…</div>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openLink(clientId, name) {
  document.getElementById('lmClientId').value = clientId;
  document.getElementById('lmLogin').value   = '';
  document.getElementById('lmName').textContent = name;
  document.getElementById('linkModal').classList.add('open');
}
function openCreate(clientId, name) {
  document.getElementById('cmClientId').value = clientId;
  document.getElementById('cmName').textContent = name;
  document.getElementById('createModal').classList.add('open');
  // Load groups from MT5 server
  const sel = document.getElementById('cmGroup');
  const hint = document.getElementById('cmGroupHint');
  sel.innerHTML = '<option value="">Loading…</option>';
  hint.textContent = '';
  fetch('/ajax_fetch_groups')
    .then(r => r.json())
    .then(d => {
      const groups = d.groups || [];
      if (!groups.length) {
        sel.innerHTML = '<option value="">No groups found — type manually</option>';
        // Fallback: allow manual entry
        const inp = document.createElement('input');
        inp.type = 'text'; inp.name = 'mt5_group'; inp.className = 'form-control';
        inp.value = 'real\\USD'; inp.placeholder = 'real\\USD';
        sel.replaceWith(inp);
        if (d.warning) hint.textContent = '⚠ ' + d.warning;
        return;
      }
      sel.innerHTML = groups.map(g =>
        `<option value="${g}">${g}</option>`
      ).join('');
      if (d.source === 'db_fallback' && d.warning) hint.textContent = '⚠ ' + d.warning;
    })
    .catch(() => {
      sel.innerHTML = '';
      const inp = document.createElement('input');
      inp.type = 'text'; inp.name = 'mt5_group'; inp.id = 'cmGroup'; inp.className = 'form-control';
      inp.value = 'real\\USD'; inp.placeholder = 'real\\USD';
      sel.replaceWith(inp);
      hint.textContent = '⚠ Could not reach API — enter group manually.';
    });
}
// ── Shared MT5 account detail renderer ────────────────────────
function renderMt5Detail(data) {
  if (data.error) return '<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> '+data.error+'</div>';
  const a  = data.account || data;  // backwards-compat
  const ps = data.openPositions || [];
  const dc = data.recentDealsCount ?? '—';
  const fmt = v => '$'+parseFloat(v||0).toFixed(2);
  const ml  = parseFloat(a.margin||a.Margin||0) > 0
    ? Math.round(parseFloat(a.equity||a.Equity||0)/parseFloat(a.margin||a.Margin||0)*100)+'%'
    : '—';
  const regDate = a.registration ? new Date(a.registration).toLocaleDateString() : null;
  let html = `
    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:10px;font-size:13px;margin-bottom:14px">
      <div style="background:rgba(0,0,0,.12);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Login</div>
        <strong style="font-size:15px">#${a.login||a.Login||'—'}</strong></div>
      <div style="background:rgba(34,197,94,.1);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Balance</div>
        <strong style="color:#22c55e;font-size:15px">${fmt(a.balance||a.Balance)}</strong></div>
      <div style="background:rgba(0,0,0,.12);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Equity</div>
        <strong style="font-size:15px">${fmt(a.equity||a.Equity)}</strong></div>
      <div style="background:rgba(0,0,0,.12);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Margin</div>
        <strong>${fmt(a.margin||a.Margin)}</strong></div>
      <div style="background:rgba(0,0,0,.12);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Free Margin</div>
        <strong>${fmt(a.marginFree||a.MarginFree)}</strong></div>
      <div style="background:rgba(0,0,0,.12);border-radius:8px;padding:10px">
        <div style="color:var(--fg2);font-size:10px;text-transform:uppercase;margin-bottom:2px">Margin Level</div>
        <strong>${ml}</strong></div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(2,1fr);gap:8px;font-size:12px;margin-bottom:14px">
      <div><span style="color:var(--fg2)">Name:</span> <strong>${a.name||a.Name||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Email:</span> <strong>${a.email||a.Email||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Group:</span> <strong>${a.group||a.Group||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Leverage:</span> <strong>1:${a.leverage||a.Leverage||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Currency:</span> <strong>${a.currency||a.Currency||'USD'}</strong></div>
      <div><span style="color:var(--fg2)">Credit:</span> <strong>${fmt(a.credit||a.Credit)}</strong></div>
      <div><span style="color:var(--fg2)">Country:</span> <strong>${a.country||a.Country||'—'}</strong></div>
      <div><span style="color:var(--fg2)">Phone:</span> <strong>${a.phone||a.Phone||'—'}</strong></div>
      ${regDate?`<div><span style="color:var(--fg2)">Registered:</span> <strong>${regDate}</strong></div>`:''}
      <div><span style="color:var(--fg2)">Recent Deals (7d):</span> <strong>${dc}</strong></div>
    </div>`;
  if (ps.length) {
    html += `<div style="font-size:12px;font-weight:600;margin-bottom:6px;color:var(--fg2)">
      OPEN POSITIONS (${ps.length})</div>
      <div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse;font-size:11px">
      <thead><tr style="background:rgba(0,0,0,.15)">
        <th style="padding:5px 7px;text-align:left">Ticket</th>
        <th style="padding:5px 7px;text-align:left">Symbol</th>
        <th style="padding:5px 7px;text-align:right">Volume</th>
        <th style="padding:5px 7px;text-align:right">P&amp;L</th>
        <th style="padding:5px 7px;text-align:right">Swap</th>
      </tr></thead><tbody>`;
    ps.forEach(p => {
      const pnl  = parseFloat(p.profit||p.Profit||0);
      const clr  = pnl >= 0 ? '#22c55e' : '#ef4444';
      html += `<tr style="border-bottom:1px solid rgba(255,255,255,.04)">
        <td style="padding:4px 7px;color:var(--fg2)">${p.ticket||p.Ticket}</td>
        <td style="padding:4px 7px;font-weight:600">${p.symbol||p.Symbol||'—'}</td>
        <td style="padding:4px 7px;text-align:right">${parseFloat(p.volume||p.Volume||0).toFixed(2)}</td>
        <td style="padding:4px 7px;text-align:right;color:${clr};font-weight:600">${pnl>=0?'+':''}${pnl.toFixed(2)}</td>
        <td style="padding:4px 7px;text-align:right;color:var(--fg2)">${parseFloat(p.swap||p.Swap||0).toFixed(2)}</td>
      </tr>`;
    });
    html += '</tbody></table></div>';
  } else {
    html += `<div style="color:var(--fg2);font-size:12px;padding:8px 0"><i class="fa-solid fa-inbox"></i> No open positions.</div>`;
  }
  return html;
}
function fetchMt5Account(login, onSuccess, onError) {
  return fetch('/ajax_mt5_account?login='+login)
    .then(r => r.json())
    .then(data => { onSuccess(data); })
    .catch(() => onError && onError());
}
function viewAccount(login, name) {
  document.getElementById('vmName').textContent = name + ' (#' + login + ')';
  document.getElementById('vmBody').innerHTML = '<div style="text-align:center;padding:30px;color:var(--muted)"><i class="fa-solid fa-spinner fa-spin"></i> Loading live data from MT5 Manager…</div>';
  document.getElementById('viewModal').classList.add('open');
  fetchMt5Account(login,
    data => { document.getElementById('vmBody').innerHTML = renderMt5Detail(data); },
    ()   => { document.getElementById('vmBody').innerHTML = '<div class="alert alert-danger">Failed to reach MT5 Manager.</div>'; }
  );
}
function mt5Lookup() {
  const login = parseInt(document.getElementById('lu-login').value);
  if (!login) return;
  const res = document.getElementById('lu-result');
  res.style.display = 'block';
  res.innerHTML = '<div style="padding:20px;text-align:center;color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin"></i> Fetching from MT5 Manager…</div>';
  document.getElementById('lu-clear').style.display = 'inline-flex';
  fetchMt5Account(login,
    data => { res.innerHTML = renderMt5Detail(data); },
    ()   => { res.innerHTML = '<div class="alert alert-danger">Failed to reach MT5 API. Is the service running?</div>'; }
  );
}

// Close password popovers on outside click
document.addEventListener('click', function() {
  document.querySelectorAll('[data-pw-pop]').forEach(el => el.style.display = 'none');
});

function openMt5Pw(login) {
  document.getElementById('pw-mt5-login').value  = login;
  document.getElementById('pw-mt5-label').textContent = '#' + login;
  document.getElementById('pw-type').value  = 'master';
  document.getElementById('pw-input').value = '';
  document.getElementById('pw-msg').style.display = 'none';
  document.getElementById('modal-mt5-pw').classList.add('open');
}
document.addEventListener('DOMContentLoaded', function() {
  document.getElementById('form-mt5-pw').addEventListener('submit', function(e) {
    e.preventDefault();
    const fd  = new FormData(this);
    const btn = this.querySelector('[type=submit]');
    const msg = document.getElementById('pw-msg');
    btn.disabled = true;
    fetch('ajax_mt5_ops', {method:'POST', body:fd})
      .then(r=>r.json())
      .then(r=>{
        msg.style.display='block';
        msg.className = r.ok ? 'alert alert-success' : 'alert alert-danger';
        msg.textContent = r.msg || (r.ok ? 'Password changed!' : 'Failed');
        btn.disabled = false;
        if (r.ok) setTimeout(()=>document.getElementById('modal-mt5-pw').classList.remove('open'), 1400);
      })
      .catch(e=>{ msg.style.display='block'; msg.className='alert alert-danger'; msg.textContent=e.message; btn.disabled=false; });
  });
});
</script>

<!-- Change MT5 Password Modal -->
<div id="modal-mt5-pw" class="modal-overlay">
  <div class="modal" style="max-width:420px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-key"></i> Change MT5 Password — <span id="pw-mt5-label"></span></h3>
      <button class="modal-close">×</button>
    </div>
    <form id="form-mt5-pw">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reset_mt5_password_direct">
      <input type="hidden" name="mt5_login" id="pw-mt5-login">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Password Type</label>
          <select name="pw_type" id="pw-type" class="form-control">
            <option value="master">Main (Trading) Password</option>
            <option value="investor">Investor (Read-only) Password</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">New Password <span style="color:var(--red)">*</span></label>
          <input type="text" name="password" id="pw-input" class="form-control" placeholder="Min 8 chars, 1 uppercase, 1 digit" required>
          <div style="font-size:11px;color:var(--muted);margin-top:4px">Main password requires uppercase + digit. e.g. <code>Trade1234</code></div>
        </div>
        <div id="pw-msg" style="display:none"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-key"></i> Set Password</button>
      </div>
    </form>
  </div>
</div>

<!-- Restore MT5 History Modal -->
<div class="modal-overlay" id="restoreModal">
  <div class="modal" style="max-width:520px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-clock-rotate-left"></i> Restore MT5 History — <span id="rmLogin"></span></h3>
      <button class="modal-close">×</button>
    </div>
    <div class="modal-body">
      <p style="font-size:13px;color:var(--muted);margin-bottom:14px">Import past deposits &amp; withdrawals from the MT5 account into CRM records. Existing records are safely skipped.</p>
      <div style="display:flex;gap:10px;margin-bottom:14px">
        <div class="form-group" style="flex:1;margin-bottom:0">
          <label class="form-label">From Date</label>
          <input type="date" id="rmFrom" class="form-control" value="2020-01-01">
        </div>
        <div class="form-group" style="flex:1;margin-bottom:0">
          <label class="form-label">To Date</label>
          <input type="date" id="rmTo" class="form-control" value="<?= date('Y-m-d') ?>">
        </div>
      </div>
      <div id="rmResult" style="display:none"></div>
    </div>
    <div class="modal-footer" id="rmFooter">
      <button type="button" class="btn btn-outline modal-close">Cancel</button>
      <button type="button" class="btn btn-primary" id="rmBtn" onclick="doRestore()"><i class="fa-solid fa-clock-rotate-left"></i> Restore History</button>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _rmClientId=0, _rmLogin=0;
function restoreHistory(clientId, mt5Login) {
  _rmClientId = clientId; _rmLogin = mt5Login;
  document.getElementById('rmLogin').textContent = '#' + mt5Login;
  document.getElementById('rmResult').style.display = 'none';
  document.getElementById('rmResult').innerHTML = '';
  document.getElementById('rmBtn').disabled = false;
  document.getElementById('rmBtn').innerHTML = '<i class="fa-solid fa-clock-rotate-left"></i> Restore History';
  document.getElementById('restoreModal').classList.add('open');
}
function doRestore() {
  const btn = document.getElementById('rmBtn');
  const res = document.getElementById('rmResult');
  btn.disabled = true;
  btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Restoring…';
  res.style.display = 'block';
  res.innerHTML = '<div style="text-align:center;padding:12px;color:var(--muted)"><i class="fa-solid fa-spinner fa-spin"></i> Fetching deals from MT5 and importing…</div>';
  const fd = new FormData();
  fd.append('client_id', _rmClientId);
  fd.append('mt5_login', _rmLogin);
  fd.append('date_from', document.getElementById('rmFrom').value);
  fd.append('date_to',   document.getElementById('rmTo').value);
  fd.append('_csrf', '<?= csrf_token() ?>');
  fetch('ajax_restore_mt5_history', {method:'POST', body:fd})
    .then(r=>r.json())
    .then(d=>{
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-clock-rotate-left"></i> Restore Again';
      if(!d.success) {
        res.innerHTML = '<div class="alert alert-danger"><i class="fa-solid fa-circle-xmark"></i> '+d.error+'</div>';
        return;
      }
      let html = '<div style="background:rgba(34,197,94,0.06);border:1px solid rgba(34,197,94,0.2);border-radius:8px;padding:14px">';
      html += '<div style="font-weight:700;color:#22c55e;margin-bottom:8px"><i class="fa-solid fa-circle-check"></i> Restore Complete</div>';
      html += '<div class="grid-form-2" style="font-size:13px;gap:4px">';
      html += '<span style="color:var(--fg2)">Total MT5 Deals:</span><strong>'+d.total_deals+'</strong>';
      html += '<span style="color:var(--fg2)">Deposits Imported:</span><strong style="color:#22c55e">'+d.imported_deposits+'</strong>';
      html += '<span style="color:var(--fg2)">Withdrawals Imported:</span><strong style="color:var(--ora)">'+d.imported_withdrawals+'</strong>';
      html += '<span style="color:var(--fg2)">Skipped (duplicates):</span><strong>'+d.skipped+'</strong>';
      html += '</div>';
      if(d.errors && d.errors.length) {
        html += '<div style="margin-top:10px;font-size:12px;color:var(--red)">';
        d.errors.forEach(e => html += '<div>⚠ '+e+'</div>');
        html += '</div>';
      }
      if(d.details && d.details.length) {
        html += '<details style="margin-top:10px"><summary style="cursor:pointer;font-size:12px;color:var(--acc)">Show imported transactions ('+d.details.length+')</summary>';
        html += '<div style="max-height:200px;overflow-y:auto;margin-top:6px;font-size:11px">';
        html += '<table style="width:100%"><thead><tr><th>Type</th><th>Deal</th><th>Amount</th><th>Date</th></tr></thead><tbody>';
        d.details.forEach(t => {
          const color = t.type==='deposit' ? '#22c55e' : 'var(--ora)';
          html += '<tr><td style="color:'+color+';font-weight:600">'+t.type+'</td><td>#'+t.deal_id+'</td><td>$'+parseFloat(t.amount).toFixed(2)+'</td><td style="color:var(--fg2)">'+t.date+'</td></tr>';
        });
        html += '</tbody></table></div></details>';
      }
      html += '</div>';
      res.innerHTML = html;
    })
    .catch(e=>{
      btn.disabled = false;
      btn.innerHTML = '<i class="fa-solid fa-clock-rotate-left"></i> Restore History';
      res.innerHTML = '<div class="alert alert-danger"><i class="fa-solid fa-circle-xmark"></i> Network error: '+e.message+'</div>';
    });
}

// Auto-trigger restore after linking if restore_client/restore_login params present
(function(){
  const params = new URLSearchParams(window.location.search);
  const rc = params.get('restore_client'), rl = params.get('restore_login');
  if (rc && rl) {
    params.delete('msg'); params.delete('restore_client'); params.delete('restore_login');
    history.replaceState(null, '', window.location.pathname + (params.toString() ? '?' + params.toString() : ''));
    setTimeout(()=>restoreHistory(parseInt(rc), parseInt(rl)), 500);
  }
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
