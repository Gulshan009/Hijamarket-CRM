<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Withdrawals';
$pageSection = 'withdrawals';

$msg = $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) { $err = 'Security check failed.'; }
    else {
        $action = $_POST['action'] ?? '';
        $wdId   = (int)($_POST['withdrawal_id'] ?? 0);
        if ($action === 'approve' && $wdId) {
            pxAffect("UPDATE rank_withdrawals SET status='approved', processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'",
                [$admin->id, $wdId]);
            AuditLogger::log('approve_withdrawal', ['wd_id'=>$wdId], $admin->id);
            $msg = 'Withdrawal approved.';
        } elseif ($action === 'reject' && $wdId) {
            $reason = trim($_POST['reason'] ?? '');
            // Return funds to the correct wallet
            $wd = pxRow("SELECT user_id, amount, wallet_type, account_id FROM rank_withdrawals WHERE id=? AND status='pending'", [$wdId]);
            if ($wd) {
                if ($wd->wallet_type === 'regular') {
                    pxAffect("UPDATE px_wallets SET regular_wallet=regular_wallet+?, total_withdrawn=total_withdrawn-? WHERE account_id=?",
                        [$wd->amount, $wd->amount, $wd->account_id]);
                } elseif ($wd->wallet_type === 'compounding') {
                    pxAffect("UPDATE px_wallets SET compounding_wallet=compounding_wallet+?, total_withdrawn=total_withdrawn-? WHERE account_id=?",
                        [$wd->amount, $wd->amount, $wd->account_id]);
                } else {
                    pxAffect("UPDATE rank_user_profiles SET withdrawal_wallet=withdrawal_wallet+?, total_withdrawn=total_withdrawn-? WHERE id=?",
                        [$wd->amount, $wd->amount, $wd->user_id]);
                }
                pxAffect("UPDATE rank_withdrawals SET status='rejected', notes=?, processed_by=?, processed_at=NOW() WHERE id=?",
                    [$reason, $admin->id, $wdId]);
                AuditLogger::log('reject_withdrawal', ['wd_id'=>$wdId, 'reason'=>$reason, 'wallet_type'=>$wd->wallet_type], $admin->id);
                $msg = 'Withdrawal rejected and funds returned.';
            }
        }
    }
}

$statusF = $_GET['status'] ?? 'pending';
$page    = max(1,(int)($_GET['page']??1));
$perPage = 25;
$offset  = ($page-1)*$perPage;

$where = '1=1'; $params = [];
if ($statusF !== 'all') { $where .= " AND w.status=?"; $params[] = $statusF; }
$total = (int)pxVal("SELECT COUNT(*) FROM rank_withdrawals w WHERE $where", $params);
$wds   = pxRows("SELECT w.*, u.first_name, u.last_name, u.email
                  FROM rank_withdrawals w JOIN rank_user_profiles u ON u.id=w.user_id
                  WHERE $where ORDER BY w.created_at DESC LIMIT $perPage OFFSET $offset", $params);
$pages = max(1,(int)ceil($total/$perPage));

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div>
    <h1><i class="fa fa-money-bill-transfer" style="color:var(--acc);margin-right:8px"></i>Withdrawals</h1>
    <p><?=$total?> withdrawal requests</p>
  </div>
</div>

<?php if($msg):?><div class="alert alert-success"><?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif;?>

<!-- Status filter -->
<div style="display:flex;gap:8px;margin-bottom:16px;flex-wrap:wrap">
  <?php foreach(['pending','approved','rejected','all'] as $s): ?>
  <a href="?status=<?=$s?>" class="btn btn-sm <?=$statusF===$s?'btn-primary':'btn-secondary'?>"><?=ucfirst($s)?></a>
  <?php endforeach;?>
</div>

<div class="tbl-wrap">
  <table>
    <thead><tr><th>#</th><th>User</th><th>Wallet</th><th>Amount</th><th>Payout To</th><th>Status</th><th>Requested</th><th>Processed</th><th></th></tr></thead>
    <tbody>
    <?php foreach($wds as $w):
      $payoutDet = json_decode($w->payout_details ?? '{}', true) ?: [];
    ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$w->id?></td>
      <td>
        <a href="<?=PX_ADMIN_URL?>/user_view.php?id=<?=$w->user_id?>"><?=e($w->first_name.' '.$w->last_name)?></a>
        <div style="font-size:11px;color:var(--fg3)"><?=e($w->email)?></div>
      </td>
      <td>
        <?php if(($w->wallet_type ?? 'rank') === 'rank'):?><span class="badge badge-primary">Rank</span>
        <?php elseif($w->wallet_type === 'regular'):?><span class="badge badge-green">Regular</span>
        <?php elseif($w->wallet_type === 'compounding'):?><span class="badge badge-info">Compounding</span>
        <?php endif;?>
      </td>
      <td><strong><?=money((float)$w->amount)?></strong></td>
      <td style="font-size:12px;max-width:180px">
        <?php if($w->payout_method === 'bank'): ?>
          <span class="badge badge-info" style="font-size:10px">Bank</span><br>
          <span title="<?=e($payoutDet['bank_name']??'')?>"><?=e(mb_strimwidth($payoutDet['bank_name']??'—',0,22,'…'))?></span><br>
          <code style="font-size:11px"><?=e($payoutDet['account_number']??'—')?></code>
          <?php if(!empty($payoutDet['account_name'])):?><br><span style="color:var(--fg3)"><?=e($payoutDet['account_name'])?></span><?php endif;?>
        <?php elseif($w->payout_method === 'crypto'): ?>
          <span class="badge badge-primary" style="font-size:10px"><?=e($payoutDet['currency']??'Crypto')?> <?=e($payoutDet['network']??'')?></span><br>
          <code style="font-size:11px;word-break:break-all"><?=e(mb_strimwidth($payoutDet['address']??'—',0,26,'…'))?></code>
          <?php if(!empty($payoutDet['memo'])):?><br><span style="color:var(--fg3);font-size:11px">Memo: <?=e($payoutDet['memo'])?></span><?php endif;?>
        <?php elseif($w->payout_method === 'ewallet'): ?>
          <span class="badge badge-green" style="font-size:10px">E-Wallet</span><br>
          <?=e($payoutDet['provider']??'—')?><br>
          <span style="color:var(--fg3)"><?=e($payoutDet['email']??'')?></span>
        <?php else: ?>
          <span style="color:var(--fg3)">—</span>
        <?php endif;?>
      </td>
      <td><?=badge($w->status)?></td>
      <td style="color:var(--fg3)"><?=ago($w->created_at)?></td>
      <td style="color:var(--fg3)"><?=$w->processed_at?ago($w->processed_at):'—'?></td>
      <td>
        <?php if($w->status==='pending'): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Approve this withdrawal?')">
          <?=px_csrf_field()?>
          <input type="hidden" name="action" value="approve">
          <input type="hidden" name="withdrawal_id" value="<?=$w->id?>">
          <button class="btn btn-success btn-sm"><i class="fa fa-check"></i> Approve</button>
        </form>
        <form method="POST" style="display:inline" onsubmit="return confirm('Reject and return funds?')">
          <?=px_csrf_field()?>
          <input type="hidden" name="action" value="reject">
          <input type="hidden" name="withdrawal_id" value="<?=$w->id?>">
          <input type="hidden" name="reason" value="Admin rejected">
          <button class="btn btn-danger btn-sm"><i class="fa fa-xmark"></i> Reject</button>
        </form>
        <?php endif;?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if(!$wds):?><tr><td colspan="9" style="text-align:center;color:var(--fg3);padding:24px">No withdrawals found.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php if($pages>1): ?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>&status=<?=urlencode($statusF)?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor;?>
</div>
<?php endif;?>
<?php include __DIR__.'/_layout_end.php'; ?>
