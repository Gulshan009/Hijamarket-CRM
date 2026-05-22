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
            $acTypeId = (int)($_POST['account_type_id'] ?? 0);
            $lev      = max(1, min(3000, (int)($_POST['leverage'] ?? 100)));
            $label    = trim($_POST['account_label'] ?? '');
            $acType   = $acTypeId ? dbRow("SELECT * FROM crm_account_types WHERE id=? AND enabled=1", [$acTypeId]) : null;

            if (!$acType) {
                $msg = 'Please select a valid account type.';
                $msgType = 'danger';
            } elseif (isDemoMode()) {
                $msg = 'Demo: Trading account creation is simulated. In the live system, a new MT5 account would be opened instantly.';
                $msgType = 'success';
            } else {
                $group  = $acType->mt5_group;
                $masterPw   = 'Tr@de' . mt_rand(1000, 9999);
                $investorPw = 'Inv@' . mt_rand(1000, 9999);
                $res = apiPost('/api/User/create', [
                    'login'            => 0,
                    'name'             => trim($client->first_name . ' ' . $client->last_name),
                    'email'            => $client->email,
                    'phone'            => $client->phone ?? '',
                    'group'            => $group,
                    'leverage'         => $lev,
                    'masterPassword'   => $masterPw,
                    'investorPassword' => $investorPw,
                ]);

                if ($res['success'] ?? false) {
                    $newLogin = (int)($res['user']['login'] ?? $res['login'] ?? $res['Login'] ?? 0);
                    if ($newLogin) {
                        $existingAccounts = getClientAccounts($client->id);
                        $isPrimary = empty($existingAccounts);
                        addClientAccount($client->id, $newLogin, $group, $label, $isPrimary);
                        // Store MT5 passwords
                        dbAffect("UPDATE crm_client_accounts SET master_password=?,investor_password=? WHERE client_id=? AND mt5_login=?",
                            [$masterPw,$investorPw,$client->id,$newLogin]);
                        notify('client', $client->id, 'Trading Account Created',
                            "Your MT5 trading account #$newLogin has been created. Log in to MT5 and change your password.",
                            'trading_accounts.php');
                        notify('admin', 0, 'New MT5 Account Opened',
                            "Client {$client->first_name} {$client->last_name} (#{$client->id}) opened MT5 account #$newLogin.",
                            ADMIN_URL.'/trading_accounts');
                        $msg = "Trading account <strong>#$newLogin</strong> created successfully! Log in to MT5 and change your password.";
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

// Account types for the create form
$accountTypes = dbRows("SELECT * FROM crm_account_types WHERE enabled=1 ORDER BY sort_order, id");

$pageTitle  = 'Trading Accounts';
$pageSection = 'trading_accounts';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-chart-column"></i>Trading Accounts</h1>
    <div class="breadcrumb">All your MT5 live trading accounts</div>
  </div>
  <button class="btn btn-primary" onclick="document.getElementById('open-account-section').scrollIntoView({behavior:'smooth'})">
    <i class="fa-solid fa-plus"></i> Open New Account
  </button>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>" style="margin-bottom:18px">
  <i class="fa-solid fa-circle-info"></i> <?= $msg ?>
</div>
<?php endif; ?>

<?php if ($clientAccounts): ?>
<!-- ════ ACCOUNTS GRID ════════════════════════════════════════════════════ -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px;margin-bottom:24px">
  <?php foreach ($clientAccounts as $acc):
    $login = (int)$acc->mt5_login;
    $m     = $mt5Data[$login] ?? [];
    $bal   = (float)($m['balance'] ?? 0);
    $eq    = (float)($m['equity']  ?? $bal);
    $lev   = $m['leverage'] ?? $m['Leverage'] ?? null;
    $grp   = $m['group'] ?? $m['Group'] ?? $acc->mt5_group ?? '';
    $isPri = (bool)($acc->is_primary ?? false);
  ?>
  <div class="card" style="margin-bottom:0;position:relative;<?= $isPri?'border-color:var(--acc)':'' ?>">
    <?php if ($isPri): ?>
    <span style="position:absolute;top:14px;right:14px;background:var(--acc);color:#fff;font-size:10px;font-weight:700;padding:2px 8px;border-radius:20px;text-transform:uppercase;letter-spacing:.5px"><i class="fa-solid fa-star" style="font-size:9px"></i> Primary</span>
    <?php endif; ?>
    <div class="card-header" style="margin-bottom:14px">
      <div>
        <div style="font-weight:700;font-size:16px;color:var(--acc)"><i class="fa-solid fa-chart-line"></i> #<?= $login ?></div>
        <?php if ($acc->label): ?><div style="font-size:12px;color:var(--fg2);margin-top:2px"><?= e($acc->label) ?></div><?php endif; ?>
      </div>
    </div>
    <!-- Mini stats -->
    <div class="grid-form-2" style="grid-template-columns:1fr 1fr 1fr;gap:8px;margin-bottom:14px">
      <div style="text-align:center;padding:10px;background:var(--bg2);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:11px;color:var(--muted);margin-bottom:3px">Balance</div>
        <div style="font-weight:700;font-size:14px;color:var(--green)"><?= $m ? money($bal) : '—' ?></div>
      </div>
      <div style="text-align:center;padding:10px;background:var(--bg2);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:11px;color:var(--muted);margin-bottom:3px">Equity</div>
        <div style="font-weight:700;font-size:14px;color:<?= $eq>=$bal?'var(--green)':'var(--red)' ?>"><?= $m ? money($eq) : '—' ?></div>
      </div>
      <div style="text-align:center;padding:10px;background:var(--bg2);border-radius:8px;border:1px solid var(--bor)">
        <div style="font-size:11px;color:var(--muted);margin-bottom:3px">Leverage</div>
        <div style="font-weight:700;font-size:14px"><?= $lev ? '1:'.$lev : '—' ?></div>
      </div>
    </div>
    <?php if ($grp): ?>
    <div style="font-size:12px;color:var(--fg2);margin-bottom:12px"><i class="fa-solid fa-layer-group" style="width:16px"></i> Group: <code><?= e($grp) ?></code></div>
    <?php endif; ?>
    <!-- Actions -->
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <a href="deposit.php?mt5=<?= $login ?>" class="btn btn-sm btn-primary"><i class="fa-solid fa-download"></i> Deposit</a>
      <a href="withdrawal.php?mt5=<?= $login ?>" class="btn btn-sm btn-warning"><i class="fa-solid fa-upload"></i> Withdraw</a>
      <a href="mt5_password.php?mt5=<?= $login ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-key"></i> Password</a>
      <?php if (!$isPri && count($clientAccounts) > 1): ?>
      <form method="post" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set_primary">
        <input type="hidden" name="mt5_login" value="<?= $login ?>">
        <button type="submit" class="btn btn-sm btn-outline" title="Set as primary account"><i class="fa-solid fa-star"></i> Set Primary</button>
      </form>
      <?php endif; ?>
      <a href="trading_history.php?mt5=<?= $login ?>" class="btn btn-sm btn-outline" style="margin-left:auto"><i class="fa-solid fa-history"></i> History</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ════ OPEN NEW ACCOUNT ═════════════════════════════════════════════════ -->
<div id="open-account-section" class="card" style="max-width:720px;margin:0 auto">
  <div class="card-header">
    <h2><i class="fa-solid fa-rocket"></i><?= $clientAccounts ? 'Open Additional Account' : 'Open Your First Trading Account' ?></h2>
  </div>
  <div style="padding:4px 0 16px">

    <div class="alert alert-info" style="margin-bottom:20px;font-size:13px">
      <i class="fa-solid fa-circle-info"></i>
      Choose your preferred account type and leverage. Your MT5 account will be created instantly.
    </div>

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
        <label class="form-label">Account Label (optional)</label>
        <input type="text" name="account_label" class="form-control" placeholder="e.g. Scalping Account, Long-term, etc.">
        <div class="form-hint">A friendly name to distinguish this account from your others</div>
      </div>
      <?php endif; ?>

      <!-- Account Types -->
      <?php if ($accountTypes): ?>
      <div class="form-group">
        <label style="font-size:14px;font-weight:600;margin-bottom:12px;display:block">
          <i class="fa-solid fa-layer-group"></i> Account Type
        </label>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:8px">
          <?php foreach ($accountTypes as $i => $at): ?>
          <label style="cursor:pointer;display:block">
            <input type="radio" name="account_type_id" value="<?= (int)$at->id ?>"
              <?= $i === 0 ? 'checked' : '' ?> class="at-radio" style="display:none">
            <div class="at-card" style="border:2px solid rgba(255,255,255,0.08);border-radius:12px;padding:16px;transition:all 0.2s;text-align:center;height:100%;box-sizing:border-box">
              <i class="fa-solid <?= e($at->icon ?? 'fa-chart-line') ?>"
                style="font-size:28px;color:<?= e($at->color ?? '#6366f1') ?>;margin-bottom:8px;display:block"></i>
              <div style="font-weight:700;font-size:15px;margin-bottom:4px"><?= e($at->name) ?></div>
              <?php if (!empty($at->description)): ?>
              <div style="font-size:11px;color:var(--fg2);margin-bottom:10px;line-height:1.5"><?= e($at->description) ?></div>
              <?php endif; ?>
              <div style="font-size:11px;color:var(--fg3);line-height:1.8;border-top:1px solid var(--bor);padding-top:8px;margin-top:auto">
                Min deposit: <strong><?= money((float)($at->min_deposit ?? 0), 0) ?></strong><br>
                Max leverage: <strong>1:<?= (int)($at->max_leverage ?? 500) ?></strong>
              </div>
            </div>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <?php else: ?>
      <input type="hidden" name="account_type_id" value="0">
      <?php endif; ?>

      <!-- Leverage -->
      <div class="form-group" style="max-width:220px">
        <label><i class="fa-solid fa-sliders"></i> Leverage</label>
        <select name="leverage" class="form-control">
          <?php foreach ([10, 25, 50, 100, 200, 500, 1000] as $lv): ?>
          <option value="<?= $lv ?>" <?= $lv === 100 ? 'selected' : '' ?>>1:<?= $lv ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <!-- Security note -->
      <div style="background:rgba(34,197,94,0.06);border:1px solid rgba(34,197,94,0.15);border-radius:8px;padding:12px 14px;font-size:12px;color:var(--fg2);margin-bottom:20px">
        <i class="fa-solid fa-shield-halved" style="color:#22c55e;margin-right:6px"></i>
        A secure temporary password will be generated. Log in to MT5 and change it immediately.
      </div>

      <button type="submit" class="btn btn-primary" style="min-width:220px;padding:14px;font-size:15px">
        <i class="fa-solid fa-rocket"></i> Open Trading Account
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>

<style>
.at-radio:checked + .at-card {
  border-color: #6c8cff !important;
  background: rgba(108,140,255,0.1);
  box-shadow: 0 0 0 3px rgba(108,140,255,0.15);
}
.at-card:hover { border-color: rgba(108,140,255,0.35) !important; }
</style>

<?php
$content = ob_get_clean();
include __DIR__ . '/_layout.php';
            $msg = 'Your CRM account must be active before opening a trading account. Please wait for admin approval.';
