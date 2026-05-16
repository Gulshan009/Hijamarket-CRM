<?php
/**
 * PrimeX — My MT5 Accounts
 * Users can open multiple MT5 accounts (investor-only password).
 * After opening, they choose mode (Compounding/Regular) and pick a master.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$msg = $err = '';

// ── Open new MT5 account ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && px_csrf_check()) {
    $action = $_POST['action'] ?? '';

    if ($action === 'open_account') {
        $label = trim($_POST['label'] ?? '') ?: ('Account '.date('d-M'));

        // Resolve CRM client
        $crmClient = $user->crm_client_id
            ? crmRow("SELECT * FROM crm_clients WHERE id=?", [$user->crm_client_id])
            : null;

        if (!$crmClient) {
            $err = 'CRM client profile not found. Cannot create MT5 account.';
        } else {
            // Determine the MT5 group for PrimeX accounts
            $pxGroup = pxSetting('mt5_primex_group', '');
            if (!$pxGroup) {
                $err = 'PrimeX MT5 group is not configured. Please contact admin.';
            } else {
                // Generate random investor password
                $investorPwd = 'Inv' . bin2hex(random_bytes(4)) . '!';

                // Create MT5 account via API
                $payload = [
                    'login'           => 0,
                    'name'            => trim($crmClient->first_name.' '.$crmClient->last_name),
                    'email'           => $crmClient->email ?? '',
                    'group'           => $pxGroup,
                    'leverage'        => 100,
                    'masterPassword'  => 'Disabled' . bin2hex(random_bytes(6)),
                    'investorPassword'=> $investorPwd,
                ];
                $res = mt5Post('/api/User/create', $payload);

                if (!empty($res['success']) && !empty($res['user']['login'])) {
                    $login = (string)$res['user']['login'];
                    $newId = pxExec(
                        "INSERT INTO px_mt5_accounts (user_id, mt5_login, investor_password, mt5_group, label, status)
                         VALUES (?,?,?,?,?,'pending_master')",
                        [$user->id, $login, $investorPwd, $pxGroup, $label]
                    );
                    // Create wallet record
                    pxEnsureWallet($user->id, $newId);
                    $msg = "MT5 Account $login created! Now choose a trading mode and master.";
                    pxNotify($user->id, 'MT5 Account Created', "Your new MT5 account $login has been created. Choose a mode & master to start trading.", 'success');
                    pxAudit('user_mt5_create', ['login'=>$login, 'label'=>$label], null, $user->id);
                } else {
                    $err = 'MT5 account creation failed: '.($res['error'] ?? $res['message'] ?? 'Unknown error');
                }
            }
        }
    }
}

// Fetch all accounts for this user
$accounts = pxRows(
    "SELECT a.*, m.display_name AS master_name, m.mode AS master_mode,
            w.regular_wallet, w.compounding_wallet, w.company_profit_wallet,
            w.total_profit_credited, w.total_withdrawn, w.compounding_unlocked
     FROM px_mt5_accounts a
     LEFT JOIN px_masters m ON m.id = a.master_id
     LEFT JOIN px_wallets w ON w.account_id = a.id
     WHERE a.user_id = ?
     ORDER BY a.created_at DESC",
    [$user->id]
);

$pageTitle   = 'My MT5 Accounts';
$pageSection = 'mt5_accounts';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-chart-line" style="color:var(--acc);margin-right:8px"></i>My MT5 Accounts</h1>
    <p>Open trading accounts and connect to masters</p>
  </div>
  <button type="button" class="btn btn-primary" onclick="document.getElementById('openModal').style.display='flex'">
    <i class="fa fa-plus"></i> Open New Account
  </button>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Stats -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(160px,1fr));margin-bottom:20px">
  <div class="stat-card">
    <div class="label"><i class="fa fa-chart-line"></i> Total Accounts</div>
    <div class="value"><?=count($accounts)?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-play-circle"></i> Active</div>
    <div class="value"><?=count(array_filter($accounts, fn($a)=>$a->status==='active'))?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-clock"></i> Pending Master</div>
    <div class="value"><?=count(array_filter($accounts, fn($a)=>$a->status==='pending_master'))?></div>
  </div>
  <?php $totalPrincipal = array_sum(array_map(fn($a)=>(float)$a->principal, $accounts)); ?>
  <div class="stat-card">
    <div class="label"><i class="fa fa-wallet"></i> Total Principal</div>
    <div class="value"><?=money($totalPrincipal)?></div>
  </div>
</div>

<?php if(empty($accounts)): ?>
<div class="card" style="text-align:center;padding:48px">
  <div style="font-size:48px;margin-bottom:16px;opacity:.5"><i class="fa fa-chart-line"></i></div>
  <h3 style="font-size:18px;font-weight:700;margin-bottom:8px">No MT5 Accounts Yet</h3>
  <p style="color:var(--fg2);font-size:14px;margin-bottom:24px;max-width:400px;margin-left:auto;margin-right:auto">
    Open your first MT5 trading account to start copy-trading with PrimeX masters.
  </p>
  <button type="button" class="btn btn-primary" onclick="document.getElementById('openModal').style.display='flex'">
    <i class="fa fa-plus"></i> Open New Account
  </button>
</div>
<?php endif; ?>

<!-- Account cards -->
<?php foreach($accounts as $a): ?>
<div class="card" style="margin-bottom:16px;border-left:3px solid <?=$a->status==='active'?'#34d399':($a->status==='pending_master'?'#fbbf24':'#6b7280')?>">
  <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap">
    <div style="width:44px;height:44px;background:rgba(108,140,255,.12);border-radius:12px;display:flex;align-items:center;justify-content:center;font-size:20px;color:var(--acc)">
      <i class="fa fa-chart-line"></i>
    </div>
    <div style="flex:1;min-width:120px">
      <div style="font-size:16px;font-weight:700"><?=e($a->label)?></div>
      <div style="font-size:12px;color:var(--fg3)">Login: <strong><?=e($a->mt5_login)?></strong></div>
    </div>
    <?php
      $statusBadge = match($a->status) {
          'active'         => '<span class="badge badge-green"><i class="fa fa-circle-check"></i> Active</span>',
          'pending_master' => '<span class="badge badge-orange"><i class="fa fa-clock"></i> Choose Master</span>',
          'closed'         => '<span class="badge badge-secondary"><i class="fa fa-ban"></i> Closed</span>',
          default          => badge($a->status),
      };
    ?>
    <?=$statusBadge?>
    <?php if($a->mode): ?>
    <span class="badge <?=$a->mode==='compounding'?'badge-info':'badge-primary'?>"><?=ucfirst($a->mode)?></span>
    <?php endif; ?>
  </div>

  <div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:12px;margin-bottom:12px">
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px">Investor Password</div>
      <div style="font-size:13px;font-weight:600;color:var(--fg);font-family:monospace;cursor:pointer" title="Click to copy" onclick="navigator.clipboard.writeText('<?=e($a->investor_password)?>');this.innerText='Copied!';setTimeout(()=>{this.innerText='<?=e($a->investor_password)?>'},1500)">
        <?=e($a->investor_password)?>
      </div>
    </div>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px">Principal</div>
      <div class="value" style="font-size:18px"><?=money((float)$a->principal)?></div>
    </div>
    <?php if($a->master_name): ?>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px">Master</div>
      <div style="font-size:13px;font-weight:600;color:var(--fg)"><?=e($a->master_name)?></div>
    </div>
    <?php endif; ?>
    <?php if($a->mode === 'regular' && $a->regular_wallet !== null): ?>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px">Regular Wallet</div>
      <div class="value" style="font-size:18px;color:var(--green)"><?=money((float)$a->regular_wallet)?></div>
    </div>
    <?php endif; ?>
    <?php if($a->mode === 'compounding' && $a->compounding_wallet !== null): ?>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px">Compounding Wallet</div>
      <div class="value" style="font-size:18px;color:<?=$a->compounding_unlocked?'var(--green)':'var(--fg3)'?>"><?=money((float)$a->compounding_wallet)?></div>
      <div class="sub"><?=$a->compounding_unlocked ? '✅ Unlocked' : '🔒 Locked (2× principal to unlock)'?></div>
    </div>
    <?php endif; ?>
    <?php if($a->total_profit_credited !== null && (float)$a->total_profit_credited > 0): ?>
    <div class="stat-card" style="padding:12px 14px">
      <div class="label" style="font-size:10px">Total Profit</div>
      <div class="value" style="font-size:18px"><?=money((float)$a->total_profit_credited)?></div>
    </div>
    <?php endif; ?>
  </div>

  <!-- Actions -->
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if($a->status === 'pending_master'): ?>
    <a href="<?=PX_USER_URL?>/choose_master.php?account_id=<?=$a->id?>" class="btn btn-primary btn-sm">
      <i class="fa fa-users-gear"></i> Choose Mode & Master
    </a>
    <?php endif; ?>
    <?php if($a->status === 'active'): ?>
    <a href="<?=PX_USER_URL?>/deposit.php?account_id=<?=$a->id?>" class="btn btn-success btn-sm">
      <i class="fa fa-plus-circle"></i> Deposit
    </a>
    <a href="<?=PX_USER_URL?>/wallets.php?account_id=<?=$a->id?>" class="btn btn-secondary btn-sm">
      <i class="fa fa-wallet"></i> Wallets
    </a>
    <?php endif; ?>
  </div>
</div>
<?php endforeach; ?>

<!-- Open Account Modal -->
<div id="openModal" style="display:none;position:fixed;inset:0;z-index:999;background:rgba(0,0,0,.6);backdrop-filter:blur(3px);align-items:center;justify-content:center">
  <div class="card" style="width:100%;max-width:440px;margin:20px">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:16px"><i class="fa fa-plus" style="color:var(--acc)"></i> Open New MT5 Account</h3>
    <form method="POST">
      <?=px_csrf_field()?>
      <input type="hidden" name="action" value="open_account">
      <div class="form-group">
        <label class="form-label">Account Label <small style="color:var(--fg3)">(optional)</small></label>
        <input type="text" name="label" class="form-control" placeholder="e.g. My Trading Account" maxlength="80">
      </div>
      <div class="alert alert-info" style="margin-bottom:16px">
        <i class="fa fa-circle-info"></i>
        <div>
          A new MT5 account will be created with an <strong>investor-only</strong> password.
          You will not have access to the main password — all trading is done via copy-trading from masters.
        </div>
      </div>
      <div style="display:flex;gap:8px;justify-content:flex-end">
        <button type="button" class="btn btn-secondary" onclick="document.getElementById('openModal').style.display='none'">Cancel</button>
        <button type="submit" class="btn btn-primary" onclick="return confirm('Open a new PrimeX MT5 account?')">
          <i class="fa fa-plus"></i> Open Account
        </button>
      </div>
    </form>
  </div>
</div>

<script>
document.getElementById('openModal').addEventListener('click',function(e){if(e.target===this)this.style.display='none'});
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
