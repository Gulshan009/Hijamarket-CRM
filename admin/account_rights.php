<?php
/**
 * Admin — Account Rights
 * Search an MT5 account by login and toggle account-level permission flags
 * (trading, account enabled, expert advisors, reports, read-only, password reset).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';
$login = (int)($_GET['login'] ?? $_POST['login'] ?? 0);

// ── AJAX: check password / send notification ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['_ajax_tool'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['error'=>'CSRF']); exit; }
    $tool = $_POST['_ajax_tool'];
    $tLogin = (int)($_POST['login'] ?? 0);
    if (!$tLogin) { echo json_encode(['error'=>'Login required']); exit; }

    if ($tool === 'check_password') {
        $password = (string)($_POST['password'] ?? '');
        $type = in_array($_POST['type'] ?? 'main', ['main','investor','api'], true) ? $_POST['type'] : 'main';
        $res = apiPost("/api/user/{$tLogin}/check-password", ['password' => $password, 'type' => $type]);
        if (!isset($res['error'])) {
            audit($admin->id, $admin->name, 'check_password', 'mt5_account', $tLogin, "Type: $type, Result: ".(($res['valid'] ?? false) ? 'valid' : 'invalid'));
        }
        echo json_encode($res);
        exit;
    }

    if ($tool === 'notify') {
        $subject = trim($_POST['subject'] ?? 'Notification');
        $message = trim($_POST['message'] ?? '');
        if ($message === '') { echo json_encode(['error'=>'Message required']); exit; }
        $res = apiPost("/api/user/{$tLogin}/notify", ['subject' => $subject, 'message' => $message]);
        if (!isset($res['error'])) {
            audit($admin->id, $admin->name, 'send_notification', 'mt5_account', $tLogin, "Subject: $subject");
        }
        echo json_encode($res);
        exit;
    }

    echo json_encode(['error'=>'Unknown tool']); exit;
}

// ── Toggle action ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';
    $flagMap = [
        'toggle_trading' => ['ep' => 'trading',          'label' => 'Trading'],
        'toggle_account' => ['ep' => 'account',          'label' => 'Account Enabled'],
        'toggle_ea'      => ['ep' => 'expert-advisors',  'label' => 'Expert Advisors'],
        'toggle_reports' => ['ep' => 'reports',          'label' => 'Reports'],
        'toggle_readonly'=> ['ep' => 'readonly',         'label' => 'Read-Only'],
        'toggle_pwreset' => ['ep' => 'password-reset',   'label' => 'Password Reset Required'],
    ];
    if ($login && isset($flagMap[$act])) {
        $enabled = isset($_POST['enabled']) && $_POST['enabled'] === '1';
        $info = $flagMap[$act];
        $res = apiPut("/api/rights/{$login}/{$info['ep']}", ['enabled' => $enabled]);
        if (isset($res['error'])) {
            $msg = "Failed to update {$info['label']}: ".$res['error']; $msgType = 'danger';
        } else {
            audit($admin->id, $admin->name, 'set_account_right', 'mt5_account', $login,
                "{$info['label']} set to ".($enabled ? 'enabled' : 'disabled'));
            $msg = "{$info['label']} updated."; $msgType = 'success';
        }
    } else {
        $msg = 'Invalid request.'; $msgType = 'danger';
    }
}

$rights = null;
$userInfo = null;
if ($login) {
    $rights = apiGet("/api/rights/{$login}");
    if (isset($rights['error'])) {
        $msg = $msg ?: 'Could not load rights: '.$rights['error'];
        $msgType = $msgType ?: 'danger';
        $rights = null;
    }
    $userInfo = apiGet("/api/user/{$login}");
    if (isset($userInfo['error'])) $userInfo = null;
}

$pageTitle = 'Account Rights'; $pageSection = 'account_rights';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-shield"></i> Account Rights</h1>
    <div class="breadcrumb">View and toggle MT5 account permission flags</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-magnifying-glass"></i>Find Account</h2></div>
  <form method="GET" style="padding:16px;display:flex;gap:10px;align-items:flex-end">
    <div class="form-group" style="margin-bottom:0;flex:1;max-width:260px">
      <label class="form-label">MT5 Login</label>
      <input type="number" name="login" class="form-control" value="<?= $login ?: '' ?>" placeholder="e.g. 1200123" required>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-search"></i> Search</button>
  </form>
</div>

<?php if ($login && $rights): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-id-card"></i>Account #<?= $login ?><?= $userInfo ? ' — '.e($userInfo['name'] ?? $userInfo['Name'] ?? '') : '' ?></h2></div>
  <div style="padding:16px">
    <?php if ($userInfo): ?>
    <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px;font-size:13px">
      <div><span style="color:var(--fg2)">Group:</span> <strong><?= e($userInfo['group'] ?? $userInfo['Group'] ?? '—') ?></strong></div>
      <div><span style="color:var(--fg2)">Leverage:</span> <strong>1:<?= e($userInfo['leverage'] ?? $userInfo['Leverage'] ?? '—') ?></strong></div>
      <div><span style="color:var(--fg2)">Balance:</span> <strong><?= money($userInfo['balance'] ?? $userInfo['Balance'] ?? 0) ?></strong></div>
      <div><span style="color:var(--fg2)">Currency:</span> <strong><?= e($userInfo['currency'] ?? $userInfo['Currency'] ?? '—') ?></strong></div>
    </div>
    <?php endif; ?>

    <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:14px">
      <?php
      $toggles = [
        ['toggle_trading',  'Trading Enabled',          $rights['tradingEnabled'] ?? false,        'fa-arrow-trend-up'],
        ['toggle_account',  'Account Enabled',          $rights['accountEnabled'] ?? true,         'fa-power-off'],
        ['toggle_ea',       'Expert Advisors Allowed',  $rights['expertAdvisorsAllowed'] ?? false, 'fa-robot'],
        ['toggle_reports',  'Reports Allowed',          $rights['reportsAllowed'] ?? false,        'fa-file-lines'],
        ['toggle_readonly', 'Read-Only / Investor',     $rights['readOnly'] ?? false,              'fa-eye'],
        ['toggle_pwreset',  'Password Reset Required',  $rights['passwordResetRequired'] ?? false, 'fa-key'],
      ];
      foreach ($toggles as [$action, $label, $current, $icon]):
      ?>
      <div class="card" style="margin:0;padding:14px;display:flex;align-items:center;justify-content:space-between;gap:10px">
        <div style="display:flex;align-items:center;gap:10px">
          <i class="fa-solid <?= $icon ?>" style="width:20px;text-align:center;color:var(--acc)"></i>
          <span style="font-size:13px;font-weight:600"><?= e($label) ?></span>
        </div>
        <form method="post" onsubmit="return confirm('Change &quot;<?= e($label) ?>&quot; for account #<?= $login ?>?')">
          <?= csrf_field() ?>
          <input type="hidden" name="login" value="<?= $login ?>">
          <input type="hidden" name="action" value="<?= $action ?>">
          <input type="hidden" name="enabled" value="<?= $current ? '0' : '1' ?>">
          <button type="submit" class="btn btn-xs <?= $current ? 'btn-success' : 'btn-outline' ?>" style="min-width:70px">
            <?= $current ? 'ON' : 'OFF' ?>
          </button>
        </form>
      </div>
      <?php endforeach; ?>
    </div>

    <details style="margin-top:18px">
      <summary style="cursor:pointer;font-size:12px;color:var(--fg2)">Raw rights data</summary>
      <pre style="font-size:11px;background:var(--bg2);padding:10px;border-radius:6px;overflow:auto;margin-top:8px"><?= e(json_encode($rights, JSON_PRETTY_PRINT)) ?></pre>
    </details>
  </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px">
  <!-- Check Password -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-key"></i>Check Password</h2></div>
    <div style="padding:16px">
      <div class="form-row">
        <div class="form-group" style="margin-bottom:0">
          <label class="form-label">Password</label>
          <input type="password" id="cp_password" class="form-control" placeholder="Password to verify">
        </div>
        <div class="form-group" style="margin-bottom:0">
          <label class="form-label">Type</label>
          <select id="cp_type" class="form-control">
            <option value="main">Main (trading)</option>
            <option value="investor">Investor (read-only)</option>
            <option value="api">API</option>
          </select>
        </div>
      </div>
      <button type="button" class="btn btn-primary" style="margin-top:12px" onclick="checkPassword()"><i class="fa-solid fa-check"></i> Verify</button>
      <div id="cp_result" style="margin-top:12px"></div>
    </div>
  </div>

  <!-- Send Notification -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-bell"></i>Send Notification</h2></div>
    <div style="padding:16px">
      <div class="form-group">
        <label class="form-label">Subject</label>
        <input type="text" id="nf_subject" class="form-control" placeholder="Notification" maxlength="200">
      </div>
      <div class="form-group" style="margin-bottom:0">
        <label class="form-label">Message</label>
        <textarea id="nf_message" class="form-control" rows="3" placeholder="Message to send to this account…"></textarea>
      </div>
      <button type="button" class="btn btn-primary" style="margin-top:12px" onclick="sendNotify()"><i class="fa-solid fa-paper-plane"></i> Send</button>
      <div id="nf_result" style="margin-top:12px"></div>
    </div>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
const AR_CSRF='<?= csrf_token() ?>';
const AR_LOGIN=<?= (int)$login ?>;
function esc(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

function checkPassword(){
  var el=document.getElementById('cp_result');
  el.innerHTML='<div style="color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin"></i> Checking…</div>';
  fetch('account_rights',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({_ajax_tool:'check_password',login:AR_LOGIN,password:document.getElementById('cp_password').value,type:document.getElementById('cp_type').value,_csrf:AR_CSRF})})
  .then(r=>r.json())
  .then(d=>{
    if(d.error){el.innerHTML='<div class="alert alert-danger">'+esc(d.error)+'</div>';return;}
    el.innerHTML='<div class="alert '+(d.valid?'alert-success':'alert-warning')+'"><i class="fa-solid fa-'+(d.valid?'circle-check':'circle-xmark')+'"></i> Password is '+(d.valid?'<strong>valid</strong>':'<strong>invalid</strong>')+' for '+esc(d.type||'')+'</div>';
  })
  .catch(()=>{el.innerHTML='<div class="alert alert-danger">Network error</div>';});
}

function sendNotify(){
  var msg=document.getElementById('nf_message').value.trim();
  if(!msg){toast('Message is required');return;}
  var el=document.getElementById('nf_result');
  el.innerHTML='<div style="color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin"></i> Sending…</div>';
  fetch('account_rights',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({_ajax_tool:'notify',login:AR_LOGIN,subject:document.getElementById('nf_subject').value,message:msg,_csrf:AR_CSRF})})
  .then(r=>r.json())
  .then(d=>{
    if(d.error){el.innerHTML='<div class="alert alert-danger">'+esc(d.error)+'</div>';return;}
    el.innerHTML='<div class="alert alert-success"><i class="fa-solid fa-circle-check"></i> Notification sent via '+esc(d.method||'unknown')+(d.note?' <span class="text-sm text-muted">— '+esc(d.note)+'</span>':'')+'</div>';
  })
  .catch(()=>{el.innerHTML='<div class="alert alert-danger">Network error</div>';});
}
function toast(msg){alert(msg);}
</script>

<?php elseif ($login && !$rights): ?>
<div class="empty"><i class="fa-solid fa-user-shield"></i><p>Could not load rights for account #<?= $login ?>.</p></div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
