<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$clientAccounts = getClientAccounts($client->id);

if (empty($clientAccounts)) {
    header('Location: index.php?err=no_mt5');
    exit;
}

// Determine which account to operate on
$selectedLogin = (int)($_REQUEST['mt5'] ?? 0);
if (!$selectedLogin || !array_filter($clientAccounts, fn($a) => (int)$a->mt5_login === $selectedLogin)) {
    $selectedLogin = (int)$clientAccounts[0]->mt5_login;
}

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $pwType  = ($_POST['pw_type']??'main')==='investor' ? 'investor' : 'main';
    $newPw   = $_POST['new_password']??'';
    $confirm = $_POST['confirm_password']??'';
    $current = $_POST['current_password']??'';

    if (strlen($newPw) < 8) {
        $msg='Password must be at least 8 characters.'; $msgType='danger';
    } elseif ($newPw !== $confirm) {
        $msg='Passwords do not match.'; $msgType='danger';
    } elseif (!preg_match('/[A-Z]/', $newPw) || !preg_match('/[a-z]/', $newPw) || !preg_match('/[0-9]/', $newPw)) {
        $msg='Password must contain at least one uppercase letter, one lowercase letter, and one number.'; $msgType='danger';
    } else {
        $pwEndpoint = ($pwType === 'investor') ? 'investor' : 'master';
        $res = apiPost("/api/User/{$selectedLogin}/password/{$pwEndpoint}", [
            'password' => $newPw,
        ]);
        if (!empty($res['success']) || (isset($res['retCode']) && $res['retCode']==0)) {
            $pwCol = ($pwType === 'investor') ? 'investor_password' : 'master_password';
            dbAffect("UPDATE crm_client_accounts SET $pwCol=? WHERE client_id=? AND mt5_login=?", [crmEncrypt($newPw), $client->id, $selectedLogin]);
            logClientEvent($client->id, 'MT5_PASSWORD_CHANGED', "Client changed MT5 #$selectedLogin $pwType password");
            notify('admin', 0, 'MT5 Password Changed',
                "Client #{$client->id} ({$client->first_name} {$client->last_name}) changed MT5 #$selectedLogin $pwType password.");
            $msg = ucfirst($pwType).' password changed successfully!';
            $msgType = 'success';
        } else {
            $errMsg = $res['message'] ?? $res['error'] ?? 'MT5 API error';
            $msg = 'Failed to change password: '.e($errMsg);
            $msgType = 'danger';
        }
    }
}

$pageTitle='Change MT5 Password'; $pageSection='mt5_password';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-key"></i>Change MT5 Password</h1></div>
</div>

<?php if(count($clientAccounts)>1): ?>
<div class="card" style="margin-bottom:14px;padding:12px 16px">
  <form method="GET" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <label style="font-size:13px;font-weight:600;color:var(--fg2)"><i class="fa-solid fa-server"></i> Account:</label>
    <select name="mt5" class="form-control" style="width:200px" onchange="this.form.submit()">
      <?php foreach($clientAccounts as $_a): ?>
      <option value="<?= $_a->mt5_login ?>" <?= (int)$_a->mt5_login===$selectedLogin?'selected':'' ?>>
        #<?= $_a->mt5_login ?><?= $_a->label?' - '.e($_a->label):'' ?><?= $_a->is_primary?' \u2b50':'' ?>
      </option>
      <?php endforeach; ?>
    </select>
  </form>
</div>
<?php endif; ?>

<div class="grid-2col" style="align-items:start">

<div class="card">
  <?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= $msg ?></div><?php endif; ?>
  <div class="card-header"><h2><i class="fa-solid fa-lock"></i>Change MT5 Password</h2></div>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="mt5" value="<?= $selectedLogin ?>">
    <div class="form-group">
      <label class="form-label">Password Type</label>
      <select name="pw_type" class="form-control" id="pwTypeSelect">
        <option value="main">Main Password (for trading platforms)</option>
        <option value="investor">Investor Password (read-only access)</option>
      </select>
    </div>
    <div class="form-group">
      <label class="form-label">New Password</label>
      <div style="position:relative">
        <input type="password" name="new_password" id="newPw" class="form-control" required minlength="8"
               placeholder="Min 8 chars, 1 uppercase, 1 digit"
               style="padding-right:42px">
        <button type="button" onclick="toggleVis('newPw',this)"
                style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--fg2);cursor:pointer;padding:4px">
          <i class="fa-solid fa-eye" style="font-size:14px"></i>
        </button>
      </div>
    </div>
    <div class="form-group">
      <label class="form-label">Confirm New Password</label>
      <div style="position:relative">
        <input type="password" name="confirm_password" id="confirmPw" class="form-control" required minlength="8"
               style="padding-right:42px">
        <button type="button" onclick="toggleVis('confirmPw',this)"
                style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--fg2);cursor:pointer;padding:4px">
          <i class="fa-solid fa-eye" style="font-size:14px"></i>
        </button>
      </div>
    </div>

    <!-- Strength indicator -->
    <div style="margin-bottom:16px">
      <div style="height:4px;border-radius:2px;background:var(--bor);overflow:hidden">
        <div id="strength-bar" style="height:100%;width:0;border-radius:2px;transition:.3s"></div>
      </div>
      <div id="strength-label" style="font-size:11px;color:var(--fg2);margin-top:4px"></div>
    </div>

    <button type="submit" class="btn btn-primary" style="width:100%">
      <i class="fa-solid fa-shield-check"></i> Change Password
    </button>
  </form>
</div>

<div>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>Password Guidelines</h2></div>
  <div style="padding:4px">
    <div style="padding:10px 0;border-bottom:1px solid var(--bor);display:flex;gap:10px;align-items:flex-start">
      <i class="fa-solid fa-shield-halved" style="color:var(--acc);margin-top:2px"></i>
      <div>
        <div style="font-weight:600;font-size:13px">Main Password</div>
        <div style="font-size:12px;color:var(--fg2);margin-top:3px">Used to log into MetaTrader 5 and place trades. Keep this strictly private.</div>
      </div>
    </div>
    <div style="padding:10px 0;border-bottom:1px solid var(--bor);display:flex;gap:10px;align-items:flex-start">
      <i class="fa-solid fa-eye" style="color:var(--pur);margin-top:2px"></i>
      <div>
        <div style="font-weight:600;font-size:13px">Investor Password</div>
        <div style="font-size:12px;color:var(--fg2);margin-top:3px">Read-only access to view positions without trading ability. Safe to share with investors.</div>
      </div>
    </div>
    <div style="padding:10px 0">
      <div style="font-weight:600;font-size:13px;margin-bottom:8px">Strong Password Rules</div>
      <ul style="font-size:12px;color:var(--fg2);line-height:2;padding-left:18px;margin:0">
        <li>At least 8 characters long</li>
        <li>At least one uppercase letter (A–Z)</li>
        <li>At least one lowercase letter (a–z)</li>
        <li>At least one number (0–9)</li>
        <li>Optionally include symbols like !@#$%^</li>
        <li>Do not reuse an old password</li>
      </ul>
    </div>
  </div>
</div>

<div class="card" style="margin-top:14px">
  <div class="card-header"><h2><i class="fa-solid fa-server"></i>MT5 Account</h2></div>
  <div class="info-table">
    <div class="info-row"><div class="info-key">Login</div><div class="info-val"><code><?= $selectedLogin ?></code></div></div>
    <div class="info-row"><div class="info-key">Status</div><div class="info-val"><?= badge($client->status) ?></div></div>
  </div>
</div>
</div>

</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function toggleVis(id,btn){
  const el=document.getElementById(id);
  const ic=btn.querySelector('i');
  if(el.type==='password'){el.type='text';ic.className='fa-solid fa-eye-slash'}
  else{el.type='password';ic.className='fa-solid fa-eye'}
}
document.getElementById('newPw').addEventListener('input',function(){
  const v=this.value;
  let score=0;
  if(v.length>=8)score++;
  if(/[A-Z]/.test(v))score++;
  if(/[0-9]/.test(v))score++;
  if(/[^A-Za-z0-9]/.test(v))score++;
  const bar=document.getElementById('strength-bar');
  const lbl=document.getElementById('strength-label');
  const colors=['','#ef4444','#f97316','#eab308','#22c55e'];
  const labels=['','Weak','Fair','Good','Strong'];
  bar.style.width=(score*25)+'%';
  bar.style.background=colors[score]||colors[1];
  lbl.textContent=score>0?('Strength: '+labels[score]):'';
  lbl.style.color=colors[score]||'';
});
</script>
<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
