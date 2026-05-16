<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

// Refresh rank on every dashboard load
RankService::computeAndSave((int)$user->id);
$user = pxRow("SELECT * FROM rank_user_profiles WHERE id=?", [$user->id]);

// Mark notifications read
pxAffect("UPDATE px_notifications SET is_read=1 WHERE user_id=? AND is_read=0", [$user->id]);

$dashboard = DistributionService::getUserDashboard((int)$user->id);
$rankDefs  = pxRows("SELECT * FROM rank_definitions ORDER BY rank_level ASC");

// MT5 account & wallet summary
$mt5Accounts = pxRows(
    "SELECT a.*, m.display_name AS master_name,
            w.regular_wallet, w.compounding_wallet, w.compounding_unlocked, w.total_profit_credited
     FROM px_mt5_accounts a
     LEFT JOIN px_masters m ON m.id = a.master_id
     LEFT JOIN px_wallets w ON w.account_id = a.id
     WHERE a.user_id = ?
     ORDER BY a.created_at DESC",
    [$user->id]
);
$walletLimits = pxTotalWithdrawalLimit($user->id);

// Recent income
$recentIncome = pxRows(
    "SELECT p.*, u.first_name, u.last_name FROM rank_income_payouts p
     JOIN rank_user_profiles u ON u.id=p.trader_id
     WHERE p.recipient_id=? ORDER BY p.created_at DESC LIMIT 5",
    [$user->id]
);

// Notifications
$notifs = pxRows("SELECT * FROM px_notifications WHERE user_id=? ORDER BY created_at DESC LIMIT 5", [$user->id]);

$pageTitle   = 'Dashboard';
$pageSection = 'dashboard';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1>Hello, <?=e($user->first_name)?> 👋</h1>
    <p>
      <?php if($user->current_rank > 0): ?>
        <span class="badge badge-primary" style="font-size:12px">
          <i class="fa fa-crown"></i> <?=RankService::rankLabel((int)$user->current_rank)?>
        </span>
      <?php else: ?>
        <span class="badge badge-secondary">Unranked — complete rank requirements to level up</span>
      <?php endif; ?>
      <?php if(!$user->is_active):?>
        <span class="badge badge-red" style="margin-left:6px">Account Inactive</span>
      <?php endif;?>
    </p>
  </div>
</div>

<?php if(!$user->is_active):?>
<div class="alert alert-warning">
  <i class="fa fa-triangle-exclamation"></i>
  Your rank account is <strong>inactive</strong>.
  <?=$user->deactivation_reason ? 'Reason: '.e($user->deactivation_reason) : ''?>
  You will not receive new commissions until reactivated by an admin.
</div>
<?php endif;?>

<!-- Stats -->
<div class="stat-grid">
  <div class="stat-card">
    <div class="label"><i class="fa fa-crown"></i> Current Rank</div>
    <div class="value"><?=$dashboard['current_rank'] > 0 ? 'Rank '.$dashboard['current_rank'] : '—'?></div>
    <div class="sub"><?=$dashboard['rank_label']?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-wallet"></i> Rank Wallet</div>
    <div class="value"><?=money($dashboard['withdrawal_wallet'])?></div>
    <div class="sub">Available to withdraw</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-arrow-trend-up"></i> Total Earned</div>
    <div class="value"><?=money($dashboard['total_profit_earned'])?></div>
    <div class="sub">Lifetime rank income</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-users"></i> Direct Referrals</div>
    <div class="value"><?=$dashboard['direct_refs']?></div>
    <div class="sub"><a href="<?=PX_USER_URL?>/referrals.php">View referrals</a></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-shield-check"></i> Withdrawal Limit</div>
    <div class="value"><?=money($dashboard['remaining_limit'])?></div>
    <div class="sub">remaining of <?=money($dashboard['withdrawal_limit'])?></div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-money-bill-trend-up"></i> Initial Deposit</div>
    <div class="value"><?=money($dashboard['initial_deposit'])?></div>
    <div class="sub">Rank qualification base</div>
  </div>
</div>

<!-- Withdrawal progress bar -->
<?php if($dashboard['withdrawal_limit'] > 0): ?>
<div class="card" style="margin-bottom:20px">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
    <span style="font-size:13px;font-weight:600"><i class="fa fa-chart-pie" style="color:var(--acc)"></i> Withdrawal Progress</span>
    <span style="font-size:12px;color:var(--fg3)"><?=money($dashboard['total_withdrawn'])?> / <?=money($dashboard['withdrawal_limit'])?> used</span>
  </div>
  <?php $pctUsed = min(100, round($dashboard['total_withdrawn'] / $dashboard['withdrawal_limit'] * 100)); ?>
  <div style="background:var(--bor);border-radius:8px;height:10px;overflow:hidden">
    <div style="width:<?=$pctUsed?>%;background:<?=$pctUsed>=90?'var(--red)':'var(--acc)'?>;height:10px;border-radius:8px;transition:.5s"></div>
  </div>
  <div style="font-size:12px;color:var(--fg3);margin-top:6px"><?=$pctUsed?>% of limit used
    <?php if($pctUsed >= 90):?><span style="color:var(--red)"> — approaching limit!</span><?php endif;?>
  </div>
</div>
<?php endif;?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px" class="two-col">

  <!-- MT5 Accounts & Wallets Summary -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-chart-line" style="color:var(--acc)"></i> MT5 Trading Accounts</h3>
    <?php if($mt5Accounts): ?>
      <?php foreach(array_slice($mt5Accounts,0,3) as $ma): ?>
      <div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-bottom:1px solid var(--bor)">
        <div style="width:28px;height:28px;border-radius:50%;background:<?=$ma->status==='active'?'rgba(52,211,153,.12)':'rgba(251,191,36,.12)'?>;display:flex;align-items:center;justify-content:center;font-size:11px;color:<?=$ma->status==='active'?'#34d399':'#fbbf24'?>;flex-shrink:0">
          <i class="fa fa-chart-line"></i>
        </div>
        <div style="flex:1;min-width:0">
          <div style="font-size:13px;font-weight:600"><?=e($ma->mt5_login)?> <small style="color:var(--fg3)"><?=e($ma->label)?></small></div>
          <div style="font-size:11px;color:var(--fg3)">
            <?php if($ma->mode):?>
              <span class="badge <?=$ma->mode==='compounding'?'badge-info':'badge-primary'?>" style="font-size:9px"><?=ucfirst($ma->mode)?></span>
              <?=e($ma->master_name ?? '')?>
            <?php else:?>
              <span class="badge badge-orange" style="font-size:9px">Choose Master</span>
            <?php endif;?>
          </div>
        </div>
        <div style="text-align:right">
          <?php if($ma->mode === 'regular' && $ma->regular_wallet !== null): ?>
            <div style="font-size:14px;font-weight:700;color:var(--green)"><?=money((float)$ma->regular_wallet)?></div>
            <div style="font-size:10px;color:var(--fg3)">Regular</div>
          <?php elseif($ma->mode === 'compounding' && $ma->compounding_wallet !== null): ?>
            <div style="font-size:14px;font-weight:700;color:<?=$ma->compounding_unlocked?'var(--green)':'var(--fg3)'?>"><?=money((float)$ma->compounding_wallet)?></div>
            <div style="font-size:10px;color:var(--fg3)"><?=$ma->compounding_unlocked?'Unlocked':'Locked'?></div>
          <?php else: ?>
            <div style="font-size:14px;font-weight:700;color:var(--fg3)">—</div>
          <?php endif;?>
        </div>
      </div>
      <?php endforeach;?>
      <div style="margin-top:10px;display:flex;gap:6px">
        <a href="<?=PX_USER_URL?>/accounts.php" class="btn btn-primary btn-sm"><i class="fa fa-chart-line"></i> All Accounts</a>
        <a href="<?=PX_USER_URL?>/wallets.php" class="btn btn-secondary btn-sm"><i class="fa fa-wallet"></i> Wallets</a>
      </div>
    <?php else: ?>
      <p style="color:var(--fg3);font-size:13px;margin-bottom:12px">No MT5 accounts yet.</p>
      <a href="<?=PX_USER_URL?>/accounts.php" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Open Account</a>
    <?php endif;?>
  </div>

  <!-- Rank Progression -->
  <div class="card">
    <h3 style="font-size:15px;font-weight:600;margin-bottom:14px"><i class="fa fa-crown" style="color:var(--acc)"></i> Rank Progression</h3>
    <?php foreach($rankDefs as $rd): ?>
    <?php $achieved = (int)$user->current_rank >= (int)$rd->rank_level; ?>
    <div style="display:flex;align-items:flex-start;gap:12px;padding:8px 0;border-bottom:1px solid var(--bor)">
      <div style="width:28px;height:28px;border-radius:50%;background:<?=$achieved?'var(--acc)':'var(--bor)'?>;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:700;color:<?=$achieved?'#fff':'var(--fg3)'?>;flex-shrink:0">
        <?=$achieved?'✓':$rd->rank_level?>
      </div>
      <div style="flex:1">
        <div style="font-size:13px;font-weight:600;color:<?=$achieved?'var(--fg)':'var(--fg2)'?>">
          Rank <?=$rd->rank_level?> — <?=e($rd->label)?>
          <span style="font-size:11px;color:var(--fg3);margin-left:8px"><?=pct((float)$rd->commission_pct)?> commission</span>
        </div>
        <div style="font-size:11px;color:var(--fg3)">
          <?php if($rd->required_ref_rank): ?>
            <?=$rd->direct_refs_required?> direct refs at Rank <?=$rd->required_ref_rank?>+
          <?php else: ?>
            <?=$rd->direct_refs_required?> direct refs with $<?=number_format((float)$rd->min_deposit,0)?> deposit
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    <div style="margin-top:12px;display:flex;gap:8px">
      <a href="<?=PX_USER_URL?>/referrals.php" class="btn btn-primary btn-sm">
        <i class="fa fa-users"></i> My Referrals
      </a>
      <a href="<?=PX_USER_URL?>/rank_tree.php" class="btn btn-secondary btn-sm">
        <i class="fa fa-sitemap"></i> Rank Tree
      </a>
    </div>
  </div>

  <!-- Quick withdraw + notifications -->
  <div>
    <!-- Quick Withdraw -->
    <div class="card" style="margin-bottom:16px">
      <h3 style="font-size:15px;font-weight:600;margin-bottom:12px"><i class="fa fa-money-bill-transfer" style="color:var(--acc)"></i> Quick Withdraw</h3>
      <p style="font-size:12px;color:var(--fg2);margin-bottom:12px">
        Available: <strong><?=money($dashboard['withdrawal_wallet'])?></strong>
        &nbsp;|&nbsp; Remaining limit: <strong><?=money($dashboard['remaining_limit'])?></strong>
      </p>
      <?php if($user->is_active && $dashboard['withdrawal_wallet'] > 0 && $dashboard['remaining_limit'] > 0): ?>
      <form method="POST" action="<?=PX_USER_URL?>/withdrawals.php">
        <?=px_csrf_field()?>
        <div style="display:flex;gap:8px">
          <input type="number" name="amount" step="0.01" min="1"
                 max="<?=min($dashboard['withdrawal_wallet'],$dashboard['remaining_limit'])?>"
                 class="form-control" placeholder="Amount ($)" style="flex:1">
          <button type="submit" class="btn btn-success btn-sm">Withdraw</button>
        </div>
      </form>
      <?php elseif(!$user->is_active): ?>
        <p style="color:var(--fg3);font-size:13px">Account inactive. Contact admin.</p>
      <?php elseif($dashboard['remaining_limit'] <= 0): ?>
        <p style="color:var(--red);font-size:13px">Withdrawal limit reached (<?=money($dashboard['withdrawal_limit'])?>).</p>
      <?php else: ?>
        <p style="color:var(--fg3);font-size:13px">No wallet balance to withdraw.</p>
      <?php endif; ?>
    </div>

    <!-- Notifications -->
    <?php if($notifs): ?>
    <div class="card">
      <h3 style="font-size:15px;font-weight:600;margin-bottom:12px"><i class="fa fa-bell" style="color:var(--acc)"></i> Notifications</h3>
      <?php foreach(array_slice($notifs,0,4) as $n): ?>
      <div style="padding:8px 0;border-bottom:1px solid var(--bor)">
        <div style="font-size:13px;font-weight:600"><?=e($n->title)?></div>
        <div style="font-size:12px;color:var(--fg3)"><?=e($n->message)?></div>
        <div style="font-size:11px;color:var(--fg3);margin-top:3px"><?=ago($n->created_at)?></div>
      </div>
      <?php endforeach;?>
    </div>
    <?php endif;?>
  </div>
</div>

<!-- Recent Income -->
<?php if($recentIncome): ?>
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Recent Income</h3><a href="<?=PX_USER_URL?>/income_history.php" class="btn btn-secondary btn-sm">All History</a></div>
  <table>
    <thead><tr><th>Trader</th><th>Level</th><th>Effective %</th><th>Amount</th><th>Date</th></tr></thead>
    <tbody>
    <?php foreach($recentIncome as $p): ?>
    <tr>
      <td><?=e($p->first_name.' '.$p->last_name)?></td>
      <td><span class="badge badge-secondary">L<?=$p->upline_level?></span></td>
      <td><?=pct((float)$p->effective_pct)?></td>
      <td><strong style="color:var(--green)"><?=money((float)$p->payout_amount)?></strong></td>
      <td style="color:var(--fg3)"><?=ago($p->created_at)?></td>
    </tr>
    <?php endforeach;?>
    </tbody>
  </table>
</div>
<?php endif;?>

<style>@media(max-width:768px){.two-col{grid-template-columns:1fr!important}}</style>
<?php include __DIR__.'/_layout_end.php';?>
