<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// ── Handle account creation ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create_account') {
        if ($client->status !== 'active') {
            $msg = 'Your CRM account must be active before opening a trading account. Please wait for admin approval.';
            $msgType = 'danger';
        } else {
            $selectedGroup = trim($_POST['mt5_group'] ?? '');
            $lev      = max(1, min(3000, (int)($_POST['leverage'] ?? 100)));
            $label    = trim($_POST['account_label'] ?? '');
            // Validate against CRM account groups first, fall back to MT5 API list
            $_cagRows = dbRows("SELECT mt5_group FROM crm_account_groups WHERE is_active=1");
            $allowedGroups = !empty($_cagRows) ? array_column($_cagRows, 'mt5_group') : fetchMT5Groups();

            $masterPw   = trim($_POST['master_password'] ?? '');
            $masterPwC  = trim($_POST['master_password_confirm'] ?? '');
            $investorPw = trim($_POST['investor_password'] ?? '');

            $pwErrors = [];
            if (strlen($masterPw) < 8)  $pwErrors[] = 'Master password must be at least 8 characters.';
            elseif ($masterPw !== $masterPwC) $pwErrors[] = 'Master passwords do not match.';
            // MT5 password rules: must contain uppercase, lowercase, digit
            elseif (!preg_match('/[A-Z]/', $masterPw) || !preg_match('/[a-z]/', $masterPw) || !preg_match('/[0-9]/', $masterPw))
                $pwErrors[] = 'Master password must contain uppercase, lowercase, and a number.';
            if ($investorPw && strlen($investorPw) < 8) {
                $pwErrors[] = 'Investor password must be at least 8 characters.';
            } elseif ($investorPw && (!preg_match('/[A-Z]/', $investorPw) || !preg_match('/[a-z]/', $investorPw) || !preg_match('/[0-9]/', $investorPw))) {
                $pwErrors[] = 'Investor password must contain uppercase, lowercase, and a number.';
            } elseif ($investorPw && $investorPw === $masterPw) {
                $pwErrors[] = 'Investor password must differ from the master password.';
            }
            if (!$investorPw) $investorPw = 'Inv@' . mt_rand(10000, 99999); // auto-generate if left blank

            if (!$selectedGroup || !in_array($selectedGroup, $allowedGroups, true)) {
                $msg = 'Please select a valid account group.';
                $msgType = 'danger';
            } elseif ($pwErrors) {
                $msg = implode(' ', $pwErrors);
                $msgType = 'danger';
            } elseif (isDemoMode()) {
                $msg = 'Demo: Trading account creation is simulated. In the live system, a new MT5 account would be opened instantly.';
                $msgType = 'success';
            } else {
                $group  = $selectedGroup;
                $mt5Payload = [
                    'login'            => 0,
                    'name'             => trim($client->first_name . ' ' . $client->last_name),
                    'email'            => $client->email,
                    'group'            => $group,
                    'leverage'         => $lev,
                    'masterPassword'   => $masterPw,
                    'investorPassword' => $investorPw,
                ];
                if (setting('mt5_send_phone', '1') === '1') {
                    $mt5Payload['phone'] = $client->phone ?? '';
                }
                $res = apiPost('/api/User/create', $mt5Payload);

                if ($res['success'] ?? false) {
                    $newLogin = (int)($res['user']['login'] ?? $res['login'] ?? $res['Login'] ?? 0);
                    if ($newLogin) {
                        $existingAccounts = getClientAccounts($client->id);
                        $isPrimary = empty($existingAccounts);
                        addClientAccount($client->id, $newLogin, $group, $label, $isPrimary);
                        // Store MT5 passwords encrypted at rest
                        dbAffect("UPDATE crm_client_accounts SET master_password=?,investor_password=? WHERE client_id=? AND mt5_login=?",
                            [crmEncrypt($masterPw), crmEncrypt($investorPw), $client->id, $newLogin]);
                        notify('client', $client->id, 'Trading Account Created',
                            "Your MT5 trading account #$newLogin has been created. You can now log in to MT5 with your chosen password.",
                            'trading_accounts.php');
                        notify('admin', 0, 'New MT5 Account Opened',
                            "Client {$client->first_name} {$client->last_name} (#{$client->id}) opened MT5 account #$newLogin.",
                            ADMIN_URL.'/trading_accounts');
                        $msg = "Trading account <strong>#$newLogin</strong> created successfully! Log in to MT5 using your chosen password.";
                        $msgType = 'success';
                        $client = dbRow("SELECT * FROM crm_clients WHERE id=?", [$client->id]);
                    } else {
                        $msg = 'Account created but login number was not returned. Please contact support.';
                        $msgType = 'warning';
                    }
                } else {
                    $errDetail = e($res['message'] ?? $res['error'] ?? 'Unknown error');
                    $msg = "Failed to create trading account: $errDetail. Please try again or contact support.";
                    $msgType = 'danger';
                }
            }
        }
    } elseif ($act === 'set_primary') {
        $login = (int)($_POST['mt5_login'] ?? 0);
        if ($login) {
            $acc = dbRow("SELECT * FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$client->id, $login]);
            if ($acc) {
                addClientAccount($client->id, $login, $acc->mt5_group ?? '', $acc->label ?? '', true);
                $msg = "Account #$login is now set as your primary account.";
                $msgType = 'success';
                $client = dbRow("SELECT * FROM crm_clients WHERE id=?", [$client->id]);
            }
        }
    }
}

// ── Load all client accounts ────────────────────────────────────────────────
$clientAccounts = getClientAccounts($client->id);

// ── Hide MLM copy-trading MT5 accounts from CRM portal ──────────────────────
// These accounts are managed exclusively via the MLM user portal.
try {
    $mlmLogins = array_map('intval', array_column(
        dbRows(
            "SELECT mt5_login FROM mlm_system.mlm_mt5_accounts
             WHERE user_id = (SELECT id FROM mlm_system.mlm_users WHERE crm_client_id = ? LIMIT 1)",
            [$client->id]
        ),
        'mt5_login'
    ));
    if ($mlmLogins) {
        $clientAccounts = array_values(array_filter(
            $clientAccounts,
            fn($a) => !in_array((int)$a->mt5_login, $mlmLogins, true)
        ));
    }
} catch (\Throwable $e) {
    // MLM DB not reachable — show all accounts rather than break the page
    error_log('[CRM] MLM cross-db filter failed: '.$e->getMessage());
}

// Load live MT5 data for each account (non-fatal)
$mt5Data = [];
foreach ($clientAccounts as $acc) {
    $login = (int)$acc->mt5_login;
    try {
        $mt5Data[$login] = apiGet("/api/account/$login") ?: [];
    } catch (\Throwable $e) {
        $mt5Data[$login] = [];
    }
}

// Load account groups from crm_account_groups (preferred) or fall back to MT5 API groups
$crmAccountGroups = dbRows("SELECT * FROM crm_account_groups WHERE is_active=1 ORDER BY sort_order,id");
$useCrmGroups = !empty($crmAccountGroups);

$pageTitle  = 'Trading Accounts';
$pageSection = 'trading_accounts';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-column"></i>Trading Accounts</h1>
    <div class="breadcrumb">Manage your MT5 live trading accounts</div>
  </div>
  <button class="btn btn-primary" onclick="document.getElementById('open-account-section').scrollIntoView({behavior:'smooth'})">
    <i class="fa-solid fa-plus"></i> Open New Account
  </button>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>" style="margin-bottom:18px">
  <i class="fa-solid fa-<?= $msgType==='success'?'circle-check':($msgType==='danger'?'circle-xmark':'circle-info') ?>"></i> <?= $msg ?>
</div>
<?php endif; ?>

<?php if ($clientAccounts): ?>
<!-- ════ ACCOUNTS GRID ════════════════════════════════════════════════════ -->
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px;margin-bottom:26px">
  <?php foreach ($clientAccounts as $acc):
    $login   = (int)$acc->mt5_login;
    $m       = $mt5Data[$login] ?? [];
    $bal     = (float)($m['balance'] ?? 0);
    $eq      = (float)($m['equity']  ?? $bal);
    $lev     = $m['leverage'] ?? $m['Leverage'] ?? null;
    $grp     = $m['group'] ?? $m['Group'] ?? $acc->mt5_group ?? '';
    $open    = (int)($m['positions'] ?? 0);
    $isPri   = (bool)($acc->is_primary ?? false);
    $pnl     = $eq - $bal;
    $hasData = !empty($m);
    $grpLabel = '';
    foreach ($crmAccountGroups as $_cg) { if ($_cg->mt5_group === $grp) { $grpLabel = $_cg->label ?: $_cg->name; break; } }
    if (!$grpLabel && $grp) { $parts = preg_split('/[\\\\\/]/', $grp); $grpLabel = end($parts); }
  ?>
  <div class="acct-card<?= $isPri?' acct-card--primary':'' ?>">

    <!-- Header -->
    <div class="acct-card__head">
      <div style="display:flex;align-items:center;gap:8px">
        <div class="acct-card__icon"><i class="fa-solid fa-chart-line"></i></div>
        <div>
          <div class="acct-card__login">#<?= $login ?></div>
          <?php if ($acc->label): ?>
          <div class="acct-card__sublabel"><?= e($acc->label) ?></div>
          <?php endif; ?>
        </div>
      </div>
      <div style="display:flex;flex-direction:column;align-items:flex-end;gap:4px">
        <?php if ($isPri): ?>
        <span class="acct-badge acct-badge--primary"><i class="fa-solid fa-star" style="font-size:8px"></i> Primary</span>
        <?php endif; ?>
        <?php if ($grpLabel): ?>
        <span class="acct-badge acct-badge--group"><?= e($grpLabel) ?></span>
        <?php endif; ?>
        <?php if ($lev): ?>
        <span class="acct-badge acct-badge--lev">1:<?= $lev ?></span>
        <?php endif; ?>
      </div>
    </div>

    <!-- Stats row -->
    <div class="acct-card__stats">
      <div class="acct-stat">
        <div class="acct-stat__label">Balance</div>
        <div class="acct-stat__val"><?= $hasData ? money($bal) : '—' ?></div>
      </div>
      <div class="acct-stat">
        <div class="acct-stat__label">Equity</div>
        <div class="acct-stat__val" style="color:<?= $eq>=$bal?'#10b981':'#ef4444' ?>"><?= $hasData ? money($eq) : '—' ?></div>
      </div>
      <div class="acct-stat">
        <div class="acct-stat__label">P&amp;L</div>
        <div class="acct-stat__val" style="color:<?= $pnl>=0?'#10b981':'#ef4444' ?>"><?= $hasData ? ($pnl>=0?'+':'').money($pnl) : '—' ?></div>
      </div>
      <div class="acct-stat">
        <div class="acct-stat__label">Positions</div>
        <div class="acct-stat__val" style="display:flex;align-items:center;gap:4px">
          <i class="fa-solid fa-circle" style="font-size:7px;color:<?= $open>0?'#10b981':'var(--muted)' ?>"></i>
          <?= $hasData ? $open : '—' ?>
        </div>
      </div>
    </div>

    <!-- Actions -->
    <div class="acct-card__actions">
      <a href="deposit.php?mt5=<?= $login ?>" class="btn btn-sm btn-primary" style="flex:1;justify-content:center"><i class="fa-solid fa-download"></i> Deposit</a>
      <a href="withdrawal.php?mt5=<?= $login ?>" class="btn btn-sm btn-outline" style="flex:1;justify-content:center;color:#f59e0b;border-color:rgba(245,158,11,.3)"><i class="fa-solid fa-upload"></i> Withdraw</a>
      <a href="mt5_password.php?mt5=<?= $login ?>" class="btn btn-sm btn-outline" title="Password"><i class="fa-solid fa-key"></i></a>
      <a href="trading_history.php?mt5=<?= $login ?>" class="btn btn-sm btn-outline" title="History"><i class="fa-solid fa-clock-rotate-left"></i></a>
      <?php if (!$isPri && count($clientAccounts) > 1): ?>
      <form method="post" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set_primary">
        <input type="hidden" name="mt5_login" value="<?= $login ?>">
        <button type="submit" class="btn btn-sm btn-outline" title="Set as primary" style="color:var(--acc)"><i class="fa-regular fa-star"></i></button>
      </form>
      <?php endif; ?>
    </div>

  </div>
  <?php endforeach; ?>
</div>

<style>
.acct-card {
  background: var(--bg);
  border: 1px solid var(--bor);
  border-radius: 12px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
}
.acct-card--primary {
  border-color: var(--acc);
  box-shadow: 0 0 0 1px rgba(108,140,255,.2);
}
.acct-card__head {
  padding: 12px 14px;
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  border-bottom: 1px solid var(--bor);
  background: var(--bg2);
}
.acct-card__icon {
  width: 34px; height: 34px; border-radius: 8px;
  background: rgba(108,140,255,.12);
  display: flex; align-items: center; justify-content: center;
  flex-shrink: 0; color: var(--acc); font-size: 14px;
}
.acct-card--primary .acct-card__icon { background: var(--acc); color: #fff; }
.acct-card__login { font-weight: 800; font-size: 15px; color: var(--fg); }
.acct-card__sublabel { font-size: 11px; color: var(--fg2); margin-top: 1px; }
.acct-badge { font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 10px; white-space: nowrap; }
.acct-badge--primary { background: var(--acc); color: #fff; }
.acct-badge--group { background: var(--bg); border: 1px solid var(--bor); color: var(--fg2); }
.acct-badge--lev { background: rgba(245,158,11,.12); color: #f59e0b; }
.acct-card__stats {
  display: grid;
  grid-template-columns: 1fr 1fr 1fr 1fr;
  border-bottom: 1px solid var(--bor);
}
.acct-stat {
  padding: 10px 12px;
  border-right: 1px solid var(--bor);
}
.acct-stat:last-child { border-right: none; }
.acct-stat__label { font-size: 9px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .4px; margin-bottom: 3px; }
.acct-stat__val { font-size: 13px; font-weight: 700; color: var(--fg); }
.acct-card__actions {
  padding: 10px 12px;
  display: flex;
  gap: 6px;
  align-items: center;
}
</style>
<?php endif; ?>

<!-- ════ OPEN NEW ACCOUNT ═════════════════════════════════════════════════ -->
<div id="open-account-section" class="card" style="max-width:760px;margin:0 auto">
  <div class="card-header">
    <h2><i class="fa-solid fa-rocket"></i><?= $clientAccounts ? 'Open Additional Account' : 'Open Your First Trading Account' ?></h2>
  </div>
  <div style="padding:4px 0 20px">

    <?php if ($client->status !== 'active'): ?>
    <div class="alert alert-warning">
      <i class="fa-solid fa-triangle-exclamation"></i>
      Your CRM account must be <strong>active</strong> before opening a trading account.
    </div>
    <?php else: ?>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_account">

      <?php if (count($clientAccounts) > 0): ?>
      <div class="form-group">
        <label class="form-label">Account Label <span style="color:var(--muted);font-weight:400">(optional)</span></label>
        <input type="text" name="account_label" class="form-control" placeholder="e.g. Scalping, Long-term, Hedging…">
      </div>
      <?php endif; ?>

      <!-- Account Groups from CRM -->
      <?php if ($useCrmGroups): ?>
      <div class="form-group">
        <label style="font-size:14px;font-weight:700;margin-bottom:14px;display:block"><i class="fa-solid fa-layer-group" style="color:var(--acc)"></i> Choose Account Type</label>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px;margin-bottom:8px">
          <?php foreach ($crmAccountGroups as $ci => $cg): ?>
          <label style="cursor:pointer;display:block">
            <input type="radio" name="mt5_group" value="<?= e($cg->mt5_group) ?>"
              <?= ($ci===0||!empty($cg->is_default))?'checked':'' ?> class="at-radio" style="display:none">
            <div class="at-card" style="border:2px solid var(--bor);border-radius:14px;padding:18px;transition:all .2s;position:relative">
              <?php if (!empty($cg->is_default)): ?>
              <span style="position:absolute;top:10px;right:10px;background:rgba(16,185,129,.15);color:#10b981;font-size:9px;font-weight:700;padding:2px 7px;border-radius:10px;text-transform:uppercase">Default</span>
              <?php endif; ?>
              <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
                <div style="width:38px;height:38px;border-radius:10px;background:rgba(108,140,255,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0">
                  <i class="fa-solid fa-<?= $cg->account_type==='demo'?'flask':($cg->account_type==='contest'?'trophy':'chart-line') ?>" style="font-size:16px;color:var(--acc)"></i>
                </div>
                <div>
                  <div style="font-weight:800;font-size:15px"><?= e($cg->label ?: $cg->name) ?></div>
                  <span style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:<?= $cg->account_type==='demo'?'#60a5fa':($cg->account_type==='contest'?'#f59e0b':'#10b981') ?>"><?= ucfirst($cg->account_type) ?></span>
                </div>
              </div>
              <?php if ($cg->description): ?>
              <div style="font-size:12px;color:var(--fg2);margin-bottom:10px;line-height:1.5"><?= e($cg->description) ?></div>
              <?php endif; ?>
              <div style="display:flex;gap:12px;flex-wrap:wrap">
                <div style="font-size:11px;color:var(--fg2)"><i class="fa-solid fa-sliders" style="width:12px;color:var(--acc)"></i> Max 1:<?= number_format($cg->leverage_max) ?></div>
                <div style="font-size:11px;color:var(--fg2)"><i class="fa-solid fa-arrow-down-to-line" style="width:12px;color:var(--acc)"></i> Min <?= $cg->currency ?><?= number_format($cg->min_deposit,0) ?></div>
              </div>
            </div>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <?php else:
        // Fallback: raw MT5 groups
        $rawGroups = fetchMT5Groups();
        if ($rawGroups): ?>
      <div class="form-group">
        <label style="font-size:14px;font-weight:600;margin-bottom:10px;display:block"><i class="fa-solid fa-layer-group"></i> Account Group</label>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px">
          <?php foreach ($rawGroups as $ri => $rg):
            $parts = preg_split('/[\\\\\/]/', $rg); $rgl = end($parts); ?>
          <label style="cursor:pointer;display:block">
            <input type="radio" name="mt5_group" value="<?= e($rg) ?>" <?= $ri===0?'checked':'' ?> class="at-radio" style="display:none">
            <div class="at-card" style="border:2px solid var(--bor);border-radius:10px;padding:14px;transition:all .2s">
              <i class="fa-solid fa-chart-line" style="font-size:18px;color:var(--acc);margin-bottom:6px;display:block"></i>
              <div style="font-weight:700;font-size:13px"><?= e($rgl) ?></div>
            </div>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <?php else: ?>
      <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i> No trading groups configured. Please contact support.</div>
      <?php endif; endif; ?>

      <!-- Leverage -->
      <div class="form-group" style="max-width:200px">
        <label class="form-label"><i class="fa-solid fa-sliders"></i> Leverage</label>
        <select name="leverage" class="form-control">
          <?php foreach ([10,25,50,100,200,500,1000] as $lv): ?>
          <option value="<?= $lv ?>" <?= $lv===100?'selected':'' ?>>1:<?= $lv ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Passwords -->
      <div style="background:var(--bg2);border:1px solid var(--bor);border-radius:10px;padding:16px;margin-bottom:20px">
        <div style="font-size:13px;font-weight:700;margin-bottom:14px;display:flex;align-items:center;gap:8px">
          <i class="fa-solid fa-lock" style="color:var(--acc)"></i> Set Your MT5 Password
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Master Password <span style="color:#ef4444">*</span></label>
            <div style="position:relative">
              <input type="password" name="master_password" id="pw-master" class="form-control" required
                placeholder="Min 8 chars, A-Z, a-z, 0-9" autocomplete="new-password">
              <button type="button" onclick="togglePw('pw-master',this)" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--muted);padding:2px">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>
          <div class="form-group" style="margin-bottom:0">
            <label class="form-label">Confirm Master Password <span style="color:#ef4444">*</span></label>
            <div style="position:relative">
              <input type="password" name="master_password_confirm" id="pw-master-c" class="form-control" required
                placeholder="Re-enter master password" autocomplete="new-password">
              <button type="button" onclick="togglePw('pw-master-c',this)" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--muted);padding:2px">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>
          <div class="form-group" style="margin-bottom:0;grid-column:1/-1">
            <label class="form-label">Investor (Read-Only) Password <span style="color:var(--muted);font-weight:400">(optional)</span></label>
            <div style="position:relative">
              <input type="password" name="investor_password" id="pw-investor" class="form-control"
                placeholder="Leave blank to auto-generate" autocomplete="new-password">
              <button type="button" onclick="togglePw('pw-investor',this)" style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--muted);padding:2px">
                <i class="fa-regular fa-eye"></i>
              </button>
            </div>
          </div>
        </div>
        <div style="font-size:11px;color:var(--muted);margin-top:10px;display:flex;align-items:center;gap:6px">
          <i class="fa-solid fa-circle-info"></i>
          Password must be at least 8 characters and include uppercase, lowercase, and a number.
        </div>
      </div>

      <button type="submit" class="btn btn-primary" style="min-width:240px;padding:14px;font-size:15px">
        <i class="fa-solid fa-rocket"></i> Open Trading Account
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>

<style>
.at-radio:checked + .at-card {
  border-color: var(--acc) !important;
  background: rgba(108,140,255,.08);
  box-shadow: 0 0 0 3px rgba(108,140,255,.15);
}
.at-card:hover { border-color: rgba(108,140,255,.4) !important; }
</style>
<script>
function togglePw(id, btn) {
  const inp = document.getElementById(id);
  const icon = btn.querySelector('i');
  if (inp.type === 'password') {
    inp.type = 'text';
    icon.className = 'fa-regular fa-eye-slash';
  } else {
    inp.type = 'password';
    icon.className = 'fa-regular fa-eye';
  }
}
</script>

<?php
$content = ob_get_clean();
include __DIR__ . '/_layout.php';
