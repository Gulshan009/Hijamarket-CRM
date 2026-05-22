<?php
/**
 * Admin — MT5 Account Creation Wizard
 * Creates a new MT5 account via the Manager API and links it to a CRM client.
 * Supports: new account for existing client, or standalone account.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';
$result = null; // Created account result

// Load account groups
$groups = [];
try { $groups = dbRows("SELECT * FROM crm_account_groups WHERE is_active=1 ORDER BY sort_order, name"); } catch(\Throwable $e){}

// MT5 groups from API
$mt5Groups = [];
try { $r = apiGet('/api/groups'); $mt5Groups = $r['groups'] ?? $r['data'] ?? []; } catch(\Throwable $e){}

// Client search AJAX
if (isset($_GET['action']) && $_GET['action'] === 'search_client' && csrf_check_ajax()) {
    header('Content-Type: application/json');
    $q = trim($_GET['q'] ?? '');
    if (strlen($q) < 2) { echo json_encode(['results'=>[]]); exit; }
    $s = "%$q%";
    $rows = dbRows(
        "SELECT id, first_name, last_name, email, mt5_login FROM crm_clients
         WHERE (first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR id LIKE ?)
         AND status != 'deleted' ORDER BY created_at DESC LIMIT 10",
        [$s,$s,$s,$s]
    );
    $results = array_map(fn($c) => [
        'id'    => $c->id,
        'name'  => $c->first_name.' '.$c->last_name,
        'email' => $c->email,
        'mt5'   => $c->mt5_login,
    ], $rows);
    echo json_encode(['results'=>$results]); exit;
}

// ── Process creation ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $clientId   = (int)($_POST['client_id'] ?? 0);
    $groupPath  = trim($_POST['mt5_group'] ?? '');
    $leverage   = max(1, (int)($_POST['leverage'] ?? 100));
    $firstName  = trim($_POST['first_name'] ?? '');
    $lastName   = trim($_POST['last_name'] ?? '');
    $email      = strtolower(trim($_POST['email'] ?? ''));
    $phone      = trim($_POST['phone'] ?? '');
    $country    = trim($_POST['country'] ?? '');
    $label      = trim($_POST['label'] ?? '');
    $isPrimary  = !empty($_POST['is_primary']);
    $sendCreds  = !empty($_POST['send_credentials']);

    // If client_id provided, pre-fill from client
    $client = $clientId ? dbRow("SELECT * FROM crm_clients WHERE id=?", [$clientId]) : null;
    if ($client) {
        if (!$firstName)  $firstName = $client->first_name;
        if (!$lastName)   $lastName  = $client->last_name;
        if (!$email)      $email     = $client->email;
        if (!$phone)      $phone     = $client->phone ?? '';
        if (!$country)    $country   = $client->country ?? '';
    }

    $errors = [];
    if (!$firstName || !$lastName) $errors[] = 'First and last name are required.';
    if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Valid email is required.';
    if (!$groupPath && !$mt5Groups) $errors[] = 'MT5 group is required.';

    if (!$errors) {
        // Generate a random password
        $mt5Pass = strtoupper(substr(md5(uniqid()), 0, 4))
                 . strtolower(substr(md5(uniqid()), 4, 4))
                 . rand(10,99)
                 . '!';

        $payload = [
            'firstName' => $firstName,
            'lastName'  => $lastName,
            'email'     => $email,
            'phone'     => $phone,
            'group'     => $groupPath,
            'leverage'  => $leverage,
            'password'  => $mt5Pass,
            'country'   => $country,
        ];

        $apiRes = apiPost('/api/account/create', $payload);

        if (empty($apiRes['success']) && empty($apiRes['login'])) {
            $errors[] = 'MT5 API error: '.($apiRes['message'] ?? $apiRes['error'] ?? json_encode($apiRes));
        } else {
            $newLogin = (int)($apiRes['login'] ?? $apiRes['Login'] ?? 0);

            if ($newLogin && $clientId) {
                // Link to client
                $existingAccounts = dbRows("SELECT id FROM crm_client_accounts WHERE client_id=?", [$clientId]);
                if ($isPrimary || empty($existingAccounts)) {
                    dbAffect("UPDATE crm_client_accounts SET is_primary=0 WHERE client_id=?", [$clientId]);
                    dbAffect("UPDATE crm_clients SET mt5_login=? WHERE id=?", [$newLogin, $clientId]);
                }
                addClientAccount($clientId, $newLogin, $groupPath, $label ?: 'Account', $isPrimary || empty($existingAccounts));
                // Store password
                try {
                    dbAffect("UPDATE crm_client_accounts SET master_password=? WHERE client_id=? AND mt5_login=?",
                        [$mt5Pass, $clientId, $newLogin]);
                } catch(\Throwable $e){}
                audit($admin->id, $admin->name, 'create_mt5_account', 'client', $clientId,
                    "Created MT5 #{$newLogin} for client #{$clientId} in group {$groupPath}");
                notify('client', $clientId, 'New MT5 Account Created',
                    "Your new MT5 trading account #{$newLogin} has been created.".($isPrimary?" It's set as your primary account.":''));

                if ($sendCreds && $client) {
                    $brand = defined('CRM_BRAND') ? CRM_BRAND : 'Platform';
                    $body  = "<p>Hi {$client->first_name},</p><p>Your new MT5 trading account has been created.</p>"
                           . "<table style='border-collapse:collapse;margin:16px 0'>"
                           . "<tr><td style='padding:6px 12px 6px 0;color:#666'>MT5 Login:</td><td style='padding:6px 0;font-weight:700;font-family:monospace'>{$newLogin}</td></tr>"
                           . "<tr><td style='padding:6px 12px 6px 0;color:#666'>Password:</td><td style='padding:6px 0;font-weight:700;font-family:monospace'>{$mt5Pass}</td></tr>"
                           . "<tr><td style='padding:6px 12px 6px 0;color:#666'>Group:</td><td style='padding:6px 0'>{$groupPath}</td></tr>"
                           . "<tr><td style='padding:6px 12px 6px 0;color:#666'>Leverage:</td><td style='padding:6px 0'>1:{$leverage}</td></tr>"
                           . "</table>"
                           . "<p>Please log in to your client portal to access your account.</p>";
                    sendEmail($client->email, "New MT5 Account Created — {$brand}", emailTemplate("New MT5 Account", $body, $brand), $client->first_name.' '.$client->last_name);
                }
            } elseif ($newLogin) {
                audit($admin->id, $admin->name, 'create_mt5_account', 'system', 0, "Created standalone MT5 #{$newLogin}");
            }

            $result = [
                'login'     => $newLogin ?: '(login not returned)',
                'password'  => $mt5Pass,
                'group'     => $groupPath,
                'leverage'  => $leverage,
                'client_id' => $clientId,
                'name'      => $firstName.' '.$lastName,
                'email'     => $email,
            ];
            $msg = "MT5 account #{$newLogin} created successfully!"; $msgType = 'success';
        }
    }

    if ($errors) { $msg = implode('<br>', $errors); $msgType = 'danger'; }
}

// Recent creations from audit log
$recentCreations = dbRows(
    "SELECT * FROM crm_audit_log WHERE action='create_mt5_account' ORDER BY created_at DESC LIMIT 20"
) ?? [];

$pageTitle = 'Create MT5 Account'; $pageSection = 'create_mt5_account';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-circle-plus"></i>Create MT5 Account</h1>
    <div style="font-size:13px;color:var(--fg2)">Open a new MT5 trading account via Manager API</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<?php if($result): ?>
<!-- Success Result -->
<div class="card" style="margin-bottom:18px;border-left:4px solid #10b981">
  <div class="card-header"><h2 style="color:#10b981"><i class="fa-solid fa-circle-check"></i> Account Created</h2></div>
  <div style="padding:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px">
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:3px">MT5 LOGIN</div>
         <div style="font-size:22px;font-weight:800;color:#10b981;font-family:monospace"><?= e((string)$result['login']) ?></div></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:3px">PASSWORD</div>
         <div style="font-family:monospace;font-size:15px;font-weight:700;background:var(--inp);padding:6px 10px;border-radius:6px;user-select:all"><?= e($result['password']) ?></div></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:3px">GROUP</div>
         <div style="font-weight:700"><?= e($result['group']) ?></div></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:3px">LEVERAGE</div>
         <div style="font-weight:700">1:<?= $result['leverage'] ?></div></div>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:3px">NAME</div>
         <div style="font-weight:700"><?= e($result['name']) ?></div></div>
    <?php if($result['client_id']): ?>
    <div><div style="font-size:11px;color:var(--fg2);font-weight:700;margin-bottom:3px">LINKED CLIENT</div>
         <a href="client_view.php?id=<?= $result['client_id'] ?>" class="btn btn-xs btn-outline">View Client #<?= $result['client_id'] ?></a></div>
    <?php endif; ?>
  </div>
  <div style="padding:0 16px 14px">
    <button onclick="navigator.clipboard.writeText('Login: <?= $result['login'] ?>\nPassword: <?= $result['password'] ?>')" class="btn btn-sm btn-outline">
      <i class="fa-solid fa-copy"></i> Copy Credentials
    </button>
  </div>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;align-items:start">

<!-- Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-wand-magic-sparkles"></i>Account Details</h2></div>
  <form method="post" style="padding:16px" autocomplete="off">
    <?= csrf_field() ?>

    <!-- Client Link -->
    <div class="form-group">
      <label class="form-label">Link to CRM Client <small style="color:var(--fg2)">(optional)</small></label>
      <input type="hidden" name="client_id" id="inp-client-id" value="">
      <div style="position:relative">
        <input type="text" id="client-search" class="form-control" autocomplete="off"
               placeholder="Type to search client by name or email…" oninput="searchClients(this.value)">
        <div id="client-dropdown" style="display:none;position:absolute;top:100%;left:0;right:0;background:var(--card);border:1px solid var(--bor);border-radius:8px;box-shadow:0 8px 24px rgba(0,0,0,.4);z-index:100;max-height:200px;overflow-y:auto"></div>
      </div>
      <div id="client-badge" style="display:none;margin-top:6px;font-size:12px;background:var(--inp);padding:6px 10px;border-radius:6px">
        <span id="client-badge-text"></span>
        <button type="button" onclick="clearClient()" style="background:none;border:none;color:#ef4444;cursor:pointer;margin-left:8px;font-size:12px">✕</button>
      </div>
    </div>

    <div class="form-row">
      <div class="form-group">
        <label class="form-label">First Name *</label>
        <input type="text" name="first_name" class="form-control" required id="inp-fname">
      </div>
      <div class="form-group">
        <label class="form-label">Last Name *</label>
        <input type="text" name="last_name" class="form-control" required id="inp-lname">
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Email *</label>
      <input type="email" name="email" class="form-control" required id="inp-email">
    </div>

    <div class="form-row">
      <div class="form-group">
        <label class="form-label">Phone</label>
        <input type="tel" name="phone" class="form-control" id="inp-phone">
      </div>
      <div class="form-group">
        <label class="form-label">Country</label>
        <input type="text" name="country" class="form-control" id="inp-country" placeholder="United Arab Emirates">
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">MT5 Group *
        <?php if($groups): ?><small style="color:var(--fg2)">(from account groups)</small><?php endif; ?>
      </label>
      <?php if($mt5Groups): ?>
      <select name="mt5_group" class="form-control" required>
        <option value="">— Select group —</option>
        <?php foreach($mt5Groups as $g): $gn=is_array($g)?($g['name']??$g['group']??''):(string)$g; ?>
        <option value="<?= e($gn) ?>"><?= e($gn) ?></option>
        <?php endforeach; ?>
      </select>
      <?php elseif($groups): ?>
      <select name="mt5_group" class="form-control" required>
        <option value="">— Select account group —</option>
        <?php foreach($groups as $g): ?>
        <option value="<?= e($g->mt5_group ?: $g->name) ?>"><?= e($g->label ?: $g->name) ?><?= $g->mt5_group?' — '.$g->mt5_group:'' ?></option>
        <?php endforeach; ?>
      </select>
      <?php else: ?>
      <input type="text" name="mt5_group" class="form-control" required placeholder="real\standard">
      <?php endif; ?>
    </div>

    <div class="form-row">
      <div class="form-group">
        <label class="form-label">Leverage</label>
        <select name="leverage" class="form-control">
          <?php foreach([50,100,200,300,400,500,1000] as $l): ?>
          <option value="<?= $l ?>" <?= $l===100?'selected':'' ?>>1:<?= $l ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Account Label <small style="color:var(--fg2)">(internal)</small></label>
        <input type="text" name="label" class="form-control" placeholder="e.g. Main, Scalping, VIP">
      </div>
    </div>

    <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px">
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px">
        <input type="checkbox" name="is_primary" checked> Set as primary account for this client
      </label>
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px">
        <input type="checkbox" name="send_credentials" checked> Email credentials to client
      </label>
    </div>

    <button type="submit" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-circle-plus"></i> Create MT5 Account
    </button>
  </form>
</div>

<!-- Recent Creations -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-list-check"></i>Recent Accounts Created</h2></div>
  <?php if(!$recentCreations): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No accounts created via this wizard yet.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Description</th><th>Admin</th><th>Date</th></tr></thead>
  <tbody>
  <?php foreach($recentCreations as $r): ?>
  <tr>
    <td style="font-size:12px"><?= e($r->description ?? '') ?></td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= e($r->performed_by ?? $r->admin_name ?? '—') ?></td>
    <td style="font-size:11.5px;color:var(--fg2);white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
var _searchTimer = null;

function searchClients(q) {
  clearTimeout(_searchTimer);
  if (q.length < 2) { document.getElementById('client-dropdown').style.display='none'; return; }
  _searchTimer = setTimeout(function() {
    fetch('create_mt5_account.php?action=search_client&q='+encodeURIComponent(q)+'&_csrf='+encodeURIComponent(document.querySelector('[name=_csrf]')?.value||''), {
      credentials:'same-origin',
      headers:{'X-CSRF-TOKEN': document.querySelector('[name=_csrf]')?.value||''}
    })
    .then(r=>r.json())
    .then(function(d) {
      var dd = document.getElementById('client-dropdown');
      if (!d.results || !d.results.length) { dd.style.display='none'; return; }
      var html = '';
      d.results.forEach(function(c) {
        html += '<div onclick="selectClient('+JSON.stringify(c)+')" style="padding:10px 14px;cursor:pointer;border-bottom:1px solid var(--bor);font-size:13px" onmouseover="this.style.background=\'var(--inp)\'" onmouseout="this.style.background=\'\'">'
          + '<div style="font-weight:600">'+c.name+'</div>'
          + '<div style="font-size:11.5px;color:var(--fg2)">'+c.email+' — ID #'+c.id+(c.mt5?' | MT5 #'+c.mt5:'')+'</div>'
          + '</div>';
      });
      dd.innerHTML = html;
      dd.style.display = '';
    });
  }, 300);
}

function selectClient(c) {
  document.getElementById('inp-client-id').value = c.id;
  document.getElementById('client-search').value  = '';
  document.getElementById('client-dropdown').style.display = 'none';
  document.getElementById('client-badge').style.display = '';
  document.getElementById('client-badge-text').textContent = c.name + ' <' + c.email + '> #' + c.id;
  // Pre-fill form fields if empty
  var fn = document.getElementById('inp-fname'), ln = document.getElementById('inp-lname'), em = document.getElementById('inp-email');
  if (!fn.value) { var parts = c.name.split(' '); fn.value=parts[0]||''; ln.value=parts.slice(1).join(' ')||''; }
  if (!em.value) em.value = c.email;
}

function clearClient() {
  document.getElementById('inp-client-id').value = '';
  document.getElementById('client-badge').style.display = 'none';
  document.getElementById('client-search').value = '';
}

// Close dropdown on outside click
document.addEventListener('click', function(e) {
  if (!e.target.closest('#client-search') && !e.target.closest('#client-dropdown')) {
    document.getElementById('client-dropdown').style.display = 'none';
  }
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
