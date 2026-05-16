<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Copy Trading Accounts';
$pageSection = 'copy_trading';
$err = $ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action   = $_POST['action'] ?? '';
    $acctId   = (int)($_POST['mt5_account_id'] ?? 0);
    $newInvPw = trim($_POST['investor_password'] ?? '');

    if ($action === 'change_investor_pw') {
        if (strlen($newInvPw) < 6) {
            $err = 'Investor password must be at least 6 characters.';
        } else {
            $acct = mlmRow("SELECT * FROM mlm_mt5_accounts WHERE id=? AND user_id=?",
                           [$acctId, (int)$user->id]);
            if (!$acct) {
                $err = 'MT5 account not found.';
            } else {
                $res = mt5Post("/api/User/{$acct->mt5_login}/password/investor",
                               ['password' => $newInvPw]);
                if (!empty($res['success']) || (isset($res['retCode']) && (int)$res['retCode'] === 0)) {
                    $ok = 'Investor password updated for MT5 account #'.(int)$acct->mt5_login.'.';
                    AuditLogger::log('mt5_investor_pw_change', 'mlm_mt5_accounts', $acctId, [],
                        ['user_id' => (int)$user->id, 'mt5_login' => (int)$acct->mt5_login]);
                } else {
                    $err = 'Could not change password: '.e($res['error'] ?? $res['message'] ?? 'MT5 API error');
                }
            }
        }
    }
}

// Load MT5 accounts - Copy Trading only
$ctAccounts = mlmRows(
    "SELECT m.*,
            t.amount AS txn_amount, t.created_at AS invested_at,
            cm.label      AS master_name,
            cm.mt5_login  AS master_login_num
     FROM mlm_mt5_accounts m
     LEFT JOIN mlm_transactions t  ON t.id  = m.transaction_id
     LEFT JOIN mlm_ct_masters   cm ON cm.id = m.master_id
     WHERE m.user_id = ? AND m.service_type = 'copy_trading'
     ORDER BY m.created_at DESC",
    [(int)$user->id]
);

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-chart-line" style="color:#3b82f6"></i> Copy Trading Accounts</h1>
    <p>Manage your MT5 copy trading accounts and investor passwords</p>
  </div>
  <a href="withdrawals.php" class="btn btn-primary btn-sm"><i class="fa fa-upload"></i> Request Withdrawal</a>
</div>

<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-xmark"></i><?=e($err)?></div><?php endif; ?>
<?php if($ok):?><div class="alert alert-success"><i class="fa fa-circle-check"></i><?=e($ok)?></div><?php endif; ?>

<?php if(empty($ctAccounts)): ?>
<div class="card" style="text-align:center;padding:48px 24px;color:var(--fg2)">
  <i class="fa fa-chart-line" style="font-size:40px;opacity:.3;display:block;margin-bottom:16px"></i>
  <h3 style="font-size:16px;font-weight:600;margin-bottom:8px">No Copy Trading Accounts</h3>
  <p style="font-size:13px">You don't have any active copy trading accounts yet.</p>
  <a href="services.php" class="btn btn-primary" style="margin-top:16px;display:inline-flex">
    <i class="fa fa-plus"></i> Explore Services
  </a>
</div>
<?php else: ?>

<!-- Info box -->
<div style="background:rgba(59,130,246,.06);border:1px solid rgba(59,130,246,.2);border-radius:var(--r);padding:14px 18px;margin-bottom:20px;font-size:13px;color:var(--fg2);display:flex;align-items:flex-start;gap:12px">
  <i class="fa fa-circle-info" style="color:#3b82f6;font-size:16px;margin-top:1px;flex-shrink:0"></i>
  <div>
    <strong style="color:var(--fg)">Investor Password</strong> — This is a <em>read-only</em> password you can share with anyone to let them view your account in MT5 without being able to trade or withdraw.
    The master (trading) password is managed by the system and cannot be changed here.
  </div>
</div>

<?php foreach ($ctAccounts as $acct):
  $profit      = (float)$acct->current_equity - (float)$acct->initial_deposit;
  $maxWd       = (float)$acct->initial_deposit * 2;
  $available   = max(0, min((float)$acct->current_equity, $maxWd - (float)$acct->total_withdrawn));
  $wdPct       = $maxWd > 0 ? min(100, round((float)$acct->total_withdrawn / $maxWd * 100)) : 0;
  $accentClr   = '#3b82f6';
  $accentBg    = 'rgba(59,130,246,.05)';
  $accentBdr   = 'rgba(59,130,246,.25)';
  $statusColors = ['active'=>['#34d399','rgba(52,211,153,.1)'],'closed'=>['#f87171','rgba(248,113,113,.1)'],'suspended'=>['#f59e0b','rgba(245,158,11,.1)']];
  [$sc,$sb]    = $statusColors[$acct->status] ?? ['var(--fg2)','rgba(255,255,255,.05)'];
?>
<div class="card" style="margin-bottom:20px;padding:0;overflow:hidden;border-color:<?=$accentBdr?>">

  <!-- Header -->
  <div style="display:flex;align-items:center;gap:14px;padding:16px 20px;background:<?=$accentBg?>;border-bottom:1px solid <?=$accentBdr?>">
    <div style="width:44px;height:44px;border-radius:12px;background:<?=$accentBg?>;border:1.5px solid <?=$accentBdr?>;display:flex;align-items:center;justify-content:center;flex-shrink:0">
      <i class="fa fa-chart-line" style="color:<?=$accentClr?>;font-size:18px"></i>
    </div>
    <div style="flex:1">
      <div style="font-weight:700;font-size:16px;color:<?=$accentClr?>">MT5 Account #<?=(int)$acct->mt5_login?></div>
      <div style="font-size:12px;color:var(--fg2)">
        <?php if($acct->master_name): ?><?=e($acct->master_name.' (Master #'.(int)$acct->master_login_num.')')?><?php else: ?>Copy Trading<?php endif; ?>
      </div>
    </div>
    <span style="display:inline-flex;align-items:center;gap:5px;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;background:<?=$sb?>;color:<?=$sc?>;border:1px solid <?=$sc?>40">
      <span style="width:7px;height:7px;border-radius:50%;background:<?=$sc?>;flex-shrink:0"></span>
      <?=strtoupper($acct->status)?>
    </span>
  </div>

  <!-- Stats grid -->
  <div style="padding:18px 20px;display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:16px">
    <div>
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Initial Deposit</div>
      <div style="font-weight:700;font-size:16px"><?=money((float)$acct->initial_deposit)?></div>
      <?php if($acct->invested_at): ?>
      <div style="font-size:11px;color:var(--fg3)">on <?=date('d M Y',strtotime($acct->invested_at))?></div>
      <?php endif; ?>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Current Equity</div>
      <div style="font-weight:700;font-size:16px"><?=money((float)$acct->current_equity)?></div>
      <?php if($acct->last_synced_at): ?>
      <div style="font-size:11px;color:var(--fg3)">synced <?=ago($acct->last_synced_at)?></div>
      <?php endif; ?>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Profit / Loss</div>
      <div style="font-weight:700;font-size:16px;color:<?=$profit>=0?'var(--green)':'var(--red)'?>">
        <?=$profit>=0?'+':''?><?=money($profit)?>
      </div>
      <div style="font-size:11px;color:var(--fg3)"><?=$profit>=0?'Gain':'Loss'?> vs deposit</div>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Available to Withdraw</div>
      <div style="font-weight:700;font-size:16px;color:<?=$available>0?'var(--green)':'var(--fg3)'?>"><?=money($available)?></div>
      <div style="font-size:11px;color:var(--fg3)"><?=$isRF?'No cap':('Limit: '.money($maxWd))?></div>
    </div>
    <div>
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px">Total Withdrawn</div>
      <div style="font-weight:700;font-size:16px;color:<?=$wdPct>=100?'var(--red)':'var(--fg)'?>"><?=money((float)$acct->total_withdrawn)?></div>
      <div style="font-size:11px;color:var(--fg3)"><?=$wdPct?>% of limit used</div>
    </div>
  </div>

  <!-- Withdrawal progress bar -->
  <div style="padding:0 20px 14px">
    <div style="display:flex;justify-content:space-between;margin-bottom:5px">
      <span style="font-size:11px;color:var(--fg2)">Withdrawal Limit Progress</span>
      <span style="font-size:11px;color:<?=$wdPct>=100?'var(--red)':($wdPct>=75?'var(--ora)':'var(--fg2)')?>;font-weight:600"><?=$wdPct?>%</span>
    </div>
    <div style="height:7px;background:rgba(255,255,255,.08);border-radius:4px;overflow:hidden">
      <div style="height:100%;width:<?=$wdPct?>%;border-radius:4px;background:<?=$wdPct>=100?'#f87171':($wdPct>=75?'#f59e0b':$accentClr)?>;transition:.3s"></div>
    </div>
    <div style="display:flex;justify-content:space-between;margin-top:4px">
      <span style="font-size:10px;color:var(--fg3)"><?=money((float)$acct->total_withdrawn)?> withdrawn</span>
      <span style="font-size:10px;color:var(--fg3)"><?=money($maxWd)?> limit</span>
    </div>
  </div>

  <!-- Investor Password Change -->
  <div style="padding:14px 20px;border-top:1px solid <?=$accentBdr?>;background:<?=$accentBg?>">
    <div style="font-size:13px;font-weight:600;color:var(--fg2);margin-bottom:10px">
      <i class="fa fa-key" style="color:<?=$accentClr?>"></i> Change Investor Password
      <span style="font-size:11px;font-weight:400;color:var(--fg3);margin-left:6px">Read-only view access to your account</span>
    </div>
    <form method="POST" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="change_investor_pw">
      <input type="hidden" name="mt5_account_id" value="<?=(int)$acct->id?>">
      <div style="flex:1;min-width:180px">
        <label style="font-size:11px;color:var(--fg3);display:block;margin-bottom:4px">New Investor Password (min 6 chars)</label>
        <input type="password" name="investor_password" class="form-control"
               placeholder="Enter new investor password" minlength="6" autocomplete="new-password" required>
      </div>
      <button type="submit" class="btn btn-sm"
              style="background:rgba(<?=$isRF?'244,63,94':'59,130,246'?>,.15);color:<?=$accentClr?>;border:1px solid <?=$accentBdr?>">
        <i class="fa fa-key"></i> Update Password
      </button>
    </form>
  </div>

</div>
<?php endforeach; ?>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
