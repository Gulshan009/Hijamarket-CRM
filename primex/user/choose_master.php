<?php
/**
 * PrimeX — Choose Mode & Master
 * After opening an MT5 account, user picks Compounding or Regular,
 * then selects a master account to subscribe to via copy-trading.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$accountId = (int)($_GET['account_id'] ?? $_POST['account_id'] ?? 0);
$account   = pxRow("SELECT * FROM px_mt5_accounts WHERE id=? AND user_id=?", [$accountId, $user->id]);

if (!$account) {
    header('Location: '.PX_USER_URL.'/accounts.php');
    exit;
}

// Already has a master assigned? Redirect
if ($account->status === 'active' && $account->master_id) {
    header('Location: '.PX_USER_URL.'/accounts.php');
    exit;
}

$msg = $err = '';
$step = ($_POST['step'] ?? $_GET['step'] ?? 'mode'); // 'mode' or 'master'
$selectedMode = $_POST['mode'] ?? $_GET['mode'] ?? '';

// ── Step 2: Subscribe to master ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && px_csrf_check()) {
    $action = $_POST['action'] ?? '';

    if ($action === 'choose_mode' && in_array($selectedMode, ['compounding','regular'])) {
        $step = 'master';
    }

    if ($action === 'choose_master') {
        $masterId    = (int)($_POST['master_id'] ?? 0);
        $selectedMode = $_POST['mode'] ?? '';
        $master      = pxRow("SELECT * FROM px_masters WHERE id=? AND is_active=1 AND mode=?", [$masterId, $selectedMode]);

        if (!$master) {
            $err = 'Invalid or inactive master selected.';
            $step = 'master';
        } else {
            // Subscribe via copy-trading API
            $subPayload = [
                'masterLogin'   => (int)$master->mt5_login,
                'followerLogin' => (int)$account->mt5_login,
                'lotMultiplier' => 1.0,
                'copyMode'      => 'Proportional',
                'copySLTP'      => true,
                'skipPending'   => true,
            ];
            $subRes = mt5Post('/api/copytrading/subscribe', $subPayload);

            if (!empty($subRes['success'])) {
                $subscriptionId = $subRes['id'] ?? $subRes['subscriptionId'] ?? null;

                pxAffect(
                    "UPDATE px_mt5_accounts SET mode=?, master_id=?, subscription_id=?, status='active' WHERE id=?",
                    [$selectedMode, $masterId, $subscriptionId, $account->id]
                );

                // Ensure wallet exists
                pxEnsureWallet($user->id, $account->id);

                $msg = "Successfully subscribed to master '{$master->display_name}' in " . ucfirst($selectedMode) . " mode!";
                pxNotify($user->id, 'Master Selected',
                    "Account {$account->mt5_login} is now following '{$master->display_name}' in " . ucfirst($selectedMode) . " mode.",
                    'success');
                pxAudit('user_choose_master', [
                    'account_id' => $account->id,
                    'mt5_login'  => $account->mt5_login,
                    'master_id'  => $masterId,
                    'mode'       => $selectedMode,
                    'sub_id'     => $subscriptionId,
                ], null, $user->id);

                // Redirect to accounts page
                header('Location: '.PX_USER_URL.'/accounts.php?msg='.urlencode($msg));
                exit;
            } else {
                $err = 'Copy-trading subscription failed: '.($subRes['error'] ?? $subRes['message'] ?? 'Unknown error');
                $step = 'master';
            }
        }
    }
}

// Fetch available masters for selected mode
$masters = [];
if ($step === 'master' && in_array($selectedMode, ['compounding','regular'])) {
    $masters = pxRows(
        "SELECT m.*, (SELECT COUNT(*) FROM px_mt5_accounts a WHERE a.master_id=m.id AND a.status='active') AS followers
         FROM px_masters m WHERE m.is_active=1 AND m.mode=? ORDER BY m.sort_order, m.id",
        [$selectedMode]
    );
}

$pageTitle   = 'Choose Mode & Master';
$pageSection = 'mt5_accounts';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-users-gear" style="color:var(--acc);margin-right:8px"></i>Choose Mode & Master</h1>
    <p>Account: <strong><?=e($account->mt5_login)?></strong> — <?=e($account->label)?></p>
  </div>
  <a href="<?=PX_USER_URL?>/accounts.php" class="btn btn-secondary btn-sm">
    <i class="fa fa-arrow-left"></i> Back to Accounts
  </a>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Progress indicator -->
<div style="display:flex;gap:0;margin-bottom:28px">
  <?php foreach([['mode','1. Choose Mode'],['master','2. Choose Master']] as [$s,$l]):
    $done = ($s==='mode' && $step==='master');
    $active = ($s===$step);
  ?>
  <div style="flex:1;padding:12px 16px;background:<?=$active?'var(--acc-g)':($done?'rgba(52,211,153,.08)':'var(--card)')?>;border:1px solid <?=$active?'var(--bor-acc)':($done?'rgba(52,211,153,.2)':'var(--bor)')?>;<?=$s==='mode'?'border-radius:10px 0 0 10px':'border-radius:0 10px 10px 0'?>;text-align:center;font-size:13px;font-weight:<?=$active?'700':'500'?>;color:<?=$active?'var(--acc)':($done?'#34d399':'var(--fg3)')?>">
    <?php if($done):?><i class="fa fa-check-circle"></i> <?php endif;?>
    <?=e($l)?>
  </div>
  <?php endforeach;?>
</div>

<?php if($step === 'mode'): ?>
<!-- ── Step 1: Choose Mode ── -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px" class="mode-grid">

  <!-- Compounding -->
  <form method="POST" class="card" style="cursor:pointer;transition:var(--tr);border:2px solid transparent;text-align:center;padding:32px" onmouseover="this.style.borderColor='var(--acc)'" onmouseout="this.style.borderColor='transparent'">
    <?=px_csrf_field()?>
    <input type="hidden" name="action" value="choose_mode">
    <input type="hidden" name="account_id" value="<?=$account->id?>">
    <input type="hidden" name="mode" value="compounding">
    <div style="font-size:48px;margin-bottom:14px;color:var(--acc)"><i class="fa fa-chart-bar"></i></div>
    <h3 style="font-size:18px;font-weight:700;margin-bottom:8px">Compounding</h3>
    <p style="color:var(--fg2);font-size:13px;line-height:1.7;margin-bottom:18px">
      Profits stay in the account and compound over time. Your <strong>compounding withdrawal wallet</strong> 
      becomes available once your total profit reaches <strong>2× your principal</strong>.
    </p>
    <ul style="text-align:left;font-size:12px;color:var(--fg2);line-height:2;list-style:none;padding:0">
      <li><i class="fa fa-check" style="color:#34d399;margin-right:6px"></i> Profits compound automatically</li>
      <li><i class="fa fa-check" style="color:#34d399;margin-right:6px"></i> Withdrawal unlocks at 2× principal</li>
      <li><i class="fa fa-check" style="color:#34d399;margin-right:6px"></i> Higher long-term potential</li>
    </ul>
    <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;margin-top:16px">
      <i class="fa fa-chart-bar"></i> Select Compounding
    </button>
  </form>

  <!-- Regular -->
  <form method="POST" class="card" style="cursor:pointer;transition:var(--tr);border:2px solid transparent;text-align:center;padding:32px" onmouseover="this.style.borderColor='var(--acc)'" onmouseout="this.style.borderColor='transparent'">
    <?=px_csrf_field()?>
    <input type="hidden" name="action" value="choose_mode">
    <input type="hidden" name="account_id" value="<?=$account->id?>">
    <input type="hidden" name="mode" value="regular">
    <div style="font-size:48px;margin-bottom:14px;color:#34d399"><i class="fa fa-money-bill-wave"></i></div>
    <h3 style="font-size:18px;font-weight:700;margin-bottom:8px">Regular</h3>
    <p style="color:var(--fg2);font-size:13px;line-height:1.7;margin-bottom:18px">
      Profits are extracted from the MT5 account and split <strong>50/50</strong> into your 
      <strong>regular wallet</strong> and the <strong>company profit wallet</strong>.
    </p>
    <ul style="text-align:left;font-size:12px;color:var(--fg2);line-height:2;list-style:none;padding:0">
      <li><i class="fa fa-check" style="color:#34d399;margin-right:6px"></i> 50% to your withdrawal wallet</li>
      <li><i class="fa fa-check" style="color:#34d399;margin-right:6px"></i> Profits deducted periodically</li>
      <li><i class="fa fa-check" style="color:#34d399;margin-right:6px"></i> Withdraw anytime (up to 2× principal)</li>
    </ul>
    <button type="submit" class="btn btn-success" style="width:100%;justify-content:center;margin-top:16px">
      <i class="fa fa-money-bill-wave"></i> Select Regular
    </button>
  </form>

</div>
<style>@media(max-width:768px){.mode-grid{grid-template-columns:1fr!important}}</style>

<?php elseif($step === 'master'): ?>
<!-- ── Step 2: Choose Master ── -->
<div style="margin-bottom:16px">
  <span class="badge <?=$selectedMode==='compounding'?'badge-info':'badge-primary'?>" style="font-size:13px;padding:6px 14px">
    <i class="fa fa-<?=$selectedMode==='compounding'?'chart-bar':'money-bill-wave'?>"></i>
    <?=ucfirst($selectedMode)?> Mode Selected
  </span>
  <a href="<?=PX_USER_URL?>/choose_master.php?account_id=<?=$account->id?>&step=mode" style="margin-left:10px;font-size:12px;color:var(--acc)">
    <i class="fa fa-arrow-left"></i> Change mode
  </a>
</div>

<?php if(empty($masters)): ?>
<div class="card" style="text-align:center;padding:40px">
  <div style="font-size:40px;margin-bottom:12px;opacity:.5"><i class="fa fa-user-tie"></i></div>
  <h3 style="font-size:16px;font-weight:700;margin-bottom:6px">No Masters Available</h3>
  <p style="color:var(--fg2);font-size:13px">No active <?=e($selectedMode)?> masters are configured yet. Please contact admin.</p>
</div>
<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px">
  <?php foreach($masters as $m): ?>
  <div class="card" style="display:flex;flex-direction:column">
    <div style="display:flex;align-items:center;gap:12px;margin-bottom:12px">
      <div style="width:44px;height:44px;background:linear-gradient(135deg,#6c8cff,#a78bfa);border-radius:12px;display:flex;align-items:center;justify-content:center;color:#fff;font-size:18px;flex-shrink:0">
        <i class="fa fa-user-tie"></i>
      </div>
      <div>
        <div style="font-size:15px;font-weight:700"><?=e($m->display_name)?></div>
        <div style="font-size:12px;color:var(--fg3)">MT5: <?=e($m->mt5_login)?></div>
      </div>
    </div>
    <?php if($m->description): ?>
    <p style="color:var(--fg2);font-size:12px;line-height:1.6;margin-bottom:12px;flex:1"><?=e($m->description)?></p>
    <?php else: ?>
    <div style="flex:1"></div>
    <?php endif; ?>
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
      <span style="font-size:12px;color:var(--fg3)"><i class="fa fa-users"></i> <?=$m->followers?> follower<?=$m->followers!=1?'s':''?></span>
      <span class="badge <?=$m->mode==='compounding'?'badge-info':'badge-primary'?>"><?=ucfirst($m->mode)?></span>
    </div>
    <form method="POST">
      <?=px_csrf_field()?>
      <input type="hidden" name="action" value="choose_master">
      <input type="hidden" name="account_id" value="<?=$account->id?>">
      <input type="hidden" name="master_id" value="<?=$m->id?>">
      <input type="hidden" name="mode" value="<?=e($selectedMode)?>">
      <button type="submit" class="btn btn-primary btn-sm" style="width:100%;justify-content:center"
              onclick="return confirm('Subscribe to <?=e($m->display_name)?>? This will start copy-trading.')">
        <i class="fa fa-users-gear"></i> Select This Master
      </button>
    </form>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
