<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$uid  = (int)($_GET['id'] ?? 0);
// Also allow lookup by CRM client ID (from CRM admin client_view)
if (!$uid && !empty($_GET['crm_client'])) {
    $crmId = (int)$_GET['crm_client'];
    $row   = mlmRow("SELECT id FROM mlm_users WHERE crm_client_id=?", [$crmId]);
    if ($row) {
        $uid = (int)$row->id;
    } else {
        // No MLM account for this CRM client yet — show info and back button
        include __DIR__.'/_layout.php'; ?>
        <div class="page-header">
          <div>
            <a href="<?=CRM_ADMIN_URL?>/client_view?id=<?=$crmId?>" style="color:var(--fg2);font-size:13px;text-decoration:none"><i class="fa fa-arrow-left"></i> Back to CRM Client</a>
            <h1 style="margin-top:4px">MLM Profile</h1>
          </div>
        </div>
        <div class="card" style="max-width:480px;text-align:center;padding:36px">
          <i class="fa fa-diagram-project" style="font-size:40px;color:var(--fg3);margin-bottom:12px"></i>
          <h3>No MLM Account</h3>
          <p style="color:var(--fg2);margin:10px 0 20px">This CRM client has not registered for the Auro Network yet.</p>
          <a href="<?=CRM_ADMIN_URL?>/client_view?id=<?=$crmId?>" class="btn btn-secondary"><i class="fa fa-arrow-left"></i> Back to Client</a>
        </div>
        <?php include __DIR__.'/_layout_end.php'; exit;
    }
}
$user = mlmRow("SELECT *, CONCAT(first_name,' ',last_name) AS full_name FROM mlm_users WHERE id=?",[$uid]);
if (!$user) { header('Location: users.php'); exit; }

$pageTitle   = 'User: '.e($user->full_name);
$pageSection = 'users';
$ok = $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'toggle_active') {
        $newStatus = $user->status === 'active' ? 'suspended' : 'active';
        mlmAffect("UPDATE mlm_users SET status=? WHERE id=?", [$newStatus, $uid]);
        AuditLogger::log($newStatus==='active'?'activate_user':'deactivate_user','mlm_users',$uid,['status'=>$user->status],['status'=>$newStatus]);
        $ok = $newStatus === 'active' ? 'User activated.' : 'User deactivated.';
        $user = mlmRow("SELECT *, CONCAT(first_name,' ',last_name) AS full_name FROM mlm_users WHERE id=?",[$uid]);
    } elseif ($action === 'approve_kyc') {
        mlmAffect("UPDATE mlm_users SET kyc_status='approved' WHERE id=?",[$uid]);
        AuditLogger::log('approve_kyc','mlm_users',$uid,['kyc_status'=>$user->kyc_status],['kyc_status'=>'approved']);
        mlmNotify($uid,'KYC Approved','Your identity verification has been approved. You now have full access.');
        $user = mlmRow("SELECT *, CONCAT(first_name,' ',last_name) AS full_name FROM mlm_users WHERE id=?",[$uid]);
        $ok = 'KYC approved.';
    } elseif ($action === 'adjust_wallet') {
        $amount = (float)($_POST['amount'] ?? 0);
        $note   = trim($_POST['note'] ?? '');
        if ($amount != 0) {
            mlmAffect("UPDATE mlm_users SET wallet_balance = wallet_balance + ? WHERE id=?",[$amount,$uid]);
            AuditLogger::log('adjust_wallet','mlm_users',$uid,['wallet'=>$user->wallet_balance],['amount'=>$amount,'note'=>$note]);
            mlmNotify($uid,'Wallet Adjusted','Admin adjusted your wallet by $'.number_format(abs($amount),2).'. Note: '.$note);
            $ok = 'Wallet adjusted by $'.number_format($amount,2).'.';
            $user = mlmRow("SELECT *, CONCAT(first_name,' ',last_name) AS full_name FROM mlm_users WHERE id=?",[$uid]);
        }
    }
}

// Handle investment approval / rejection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action2 = $_POST['action'] ?? '';
    if ($action2 === 'approve_investment') {
        $txnId = (int)($_POST['txn_id'] ?? 0);
        $txn   = mlmRow("SELECT * FROM mlm_transactions WHERE id=? AND user_id=? AND status='pending'", [$txnId, $uid]);
        if ($txn) {
            global $mlm_db;
            try {
                $mlm_db->beginTransaction();

                // Set maturity_date for FD on approval (time starts from approval)
                $maturityDate = null;
                if ($txn->service_type === 'fixed_deposit' && $txn->period_months) {
                    $maturityDate = date('Y-m-d', strtotime("+{$txn->period_months} months"));
                }
                mlmAffect(
                    "UPDATE mlm_transactions SET status='completed', maturity_date=COALESCE(?,maturity_date) WHERE id=?",
                    [$maturityDate, $txnId]
                );

                // Increment total_invested (only for investment services, not withdrawals)
                $investmentTypes = ['solar','fixed_deposit','property','copy_trading','robofund'];
                if (in_array($txn->service_type, $investmentTypes)) {
                    mlmAffect("UPDATE mlm_users SET total_invested=total_invested+? WHERE id=?", [(float)$txn->amount, $uid]);
                }

                // Copy trading: create MT5 account
                if ($txn->service_type === 'copy_trading') {
                    $invPw = null;
                    foreach (explode('|', $txn->notes ?? '') as $part) {
                        if (str_starts_with($part, 'inv_pw:')) {
                            $invPw = base64_decode(substr($part, 7));
                        }
                    }
                    if ($invPw) {
                        $mt5Result = MT5SyncService::createAccount($uid, $invPw, (float)$txn->amount);
                        if ($mt5Result['success'] ?? false) {
                            mlmAffect("UPDATE mlm_transactions SET mt5_account_id=?, notes=NULL WHERE id=?",
                                [$mt5Result['account_id'], $txnId]);
                        }
                    }
                }

                $mlm_db->commit();

                // Fire commissions + level check after commit
                CommissionProcessor::process($txnId, (float)$txn->amount);
                ReferralChainService::clearCache();

                mlmNotify($uid, 'Investment Activated ✅',
                    'Your '.ucwords(str_replace('_',' ',$txn->service_type)).' investment of '.money((float)$txn->amount).' has been approved and is now active.',
                    'success');
                AuditLogger::log('approve_investment','mlm_transactions',$txnId,['status'=>'pending'],['status'=>'completed','by'=>$admin->name]);
                $ok = 'Investment #'.$txnId.' approved and activated.';

            } catch (Exception $e) { $mlm_db->rollBack(); $err = $e->getMessage(); }
        } else { $err = 'Investment not found or already processed.'; }
        $user = mlmRow("SELECT *, CONCAT(first_name,' ',last_name) AS full_name FROM mlm_users WHERE id=?",[$uid]);
    } elseif ($action2 === 'reject_investment') {
        $txnId  = (int)($_POST['txn_id'] ?? 0);
        $reason = trim($_POST['reject_reason'] ?? 'Payment could not be verified.');
        $txn    = mlmRow("SELECT * FROM mlm_transactions WHERE id=? AND user_id=? AND status='pending'", [$txnId, $uid]);
        if ($txn) {
            mlmAffect("UPDATE mlm_transactions SET status='cancelled', reject_reason=? WHERE id=?", [$reason, $txnId]);
            // Delete uploaded proof
            if ($txn->payment_proof) {
                @unlink(MLM_ROOT.'/uploads/proofs/'.$txn->payment_proof);
            }
            mlmNotify($uid, 'Investment Rejected',
                'Your '.ucwords(str_replace('_',' ',$txn->service_type)).' investment of '.money((float)$txn->amount).' was rejected. Reason: '.$reason,
                'danger');
            AuditLogger::log('reject_investment','mlm_transactions',$txnId,['status'=>'pending'],['status'=>'cancelled','reason'=>$reason,'by'=>$admin->name]);
            $ok = 'Investment #'.$txnId.' rejected.';
        } else { $err = 'Investment not found or already processed.'; }
    }
}

$transactions  = mlmRows("SELECT * FROM mlm_transactions WHERE user_id=? ORDER BY created_at DESC LIMIT 30",[$uid]);
$pendingTxns   = mlmRows("SELECT * FROM mlm_transactions WHERE user_id=? AND status='pending' ORDER BY created_at DESC",[$uid]);
$commissions   = mlmRows("SELECT type AS commission_type, SUM(amount) total, COUNT(*) cnt FROM mlm_commissions WHERE user_id=? GROUP BY type",[$uid]);
$directRefs    = mlmRows("
    SELECT u.id, CONCAT(u.first_name,' ',u.last_name) AS full_name, u.email, u.current_level, u.created_at,
           COALESCE(SUM(t.amount),0) bv
    FROM mlm_referrals r
    JOIN mlm_users u ON u.id=r.user_id
    LEFT JOIN mlm_transactions t ON t.user_id=u.id AND t.status IN ('completed','locked')
    WHERE r.referrer_id=?
    GROUP BY u.id ORDER BY r.created_at DESC LIMIT 50
", [$uid]);
$levelHistory  = mlmRows("SELECT * FROM mlm_level_history WHERE user_id=? ORDER BY promoted_at DESC LIMIT 20",[$uid]);
$withdrawals   = mlmRows("SELECT * FROM mlm_withdrawals WHERE user_id=? ORDER BY created_at DESC LIMIT 20",[$uid]);

$progress = LevelAdvancementService::getProgress($uid);

include __DIR__.'/_layout.php';
?>
<div class="page-header" style="flex-wrap:wrap;gap:12px">
  <div>
    <a href="users.php" style="color:var(--fg2);font-size:13px;text-decoration:none"><i class="fa fa-arrow-left"></i> Back to Users</a>
    <h1 style="margin-top:4px"><?=e($user->full_name)?></h1>
    <p><?=e($user->email)?> &nbsp;·&nbsp; <code><?=e($user->referral_code)?></code>
    &nbsp;·&nbsp;
    <?=$user->status === 'active' ? badge('Active','success') : badge(ucfirst($user->status),'danger')?>
    &nbsp;·&nbsp;
    <?php $ks=['approved'=>'success','pending'=>'warning','rejected'=>'danger','not_submitted'=>'secondary'];
          echo badge('KYC '.ucfirst(str_replace('_',' ',$user->kyc_status??'not_submitted')),$ks[$user->kyc_status??'not_submitted']??'secondary'); ?>
    </p>
  </div>
  <div style="display:flex;gap:8px;margin-left:auto;flex-wrap:wrap">    <a href="login_as_user.php?id=<?=$uid?>" class="btn btn-info btn-sm" onclick="return confirm('Login as this user in the MLM portal?')"><i class="fa fa-sign-in"></i> Login As User</a>    <form method="POST" style="display:inline">
      <?=csrf_field()?><input type="hidden" name="action" value="toggle_active">
      <button type="submit" class="btn <?=$user->status==='active'?'btn-danger':'btn-success'?> btn-sm">
        <i class="fa fa-<?=$user->status==='active'?'ban':'check'?>"></i> <?=$user->status==='active'?'Deactivate':'Activate'?>
      </button>
    </form>
    <?php if(($user->kyc_status??'not_submitted')==='pending'): ?>
    <form method="POST" style="display:inline">
      <?=csrf_field()?><input type="hidden" name="action" value="approve_kyc">
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-id-card"></i> Approve KYC</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err??''):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

<?php if($pendingTxns): ?>
<!-- ── Pending Investments — Require Admin Action ────────────────────────── -->
<div class="card" style="margin-bottom:24px;border-color:rgba(245,158,11,.4);background:rgba(245,158,11,.04)">
  <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px">
    <span style="width:10px;height:10px;border-radius:50%;background:#f59e0b;display:inline-block;animation:pulse 1.5s infinite"></span>
    <h3 style="font-size:15px;font-weight:700;color:#f59e0b">Pending Investments — Payment Verification Required (<?=count($pendingTxns)?>)</h3>
  </div>
  <?php foreach($pendingTxns as $pt): ?>
  <?php
    // Parse payment ref from notes
    $ptNotes = $pt->notes ?? '';
    $ptRef = $ptMethod = '';
    foreach(explode('|', $ptNotes) as $np) {
      if(str_starts_with($np,'ref:'))    $ptRef    = substr($np,4);
      if(str_starts_with($np,'method:')) $ptMethod = substr($np,7);
    }
  ?>
  <div style="background:rgba(255,255,255,.04);border:1px solid rgba(245,158,11,.2);border-radius:12px;padding:16px;margin-bottom:12px">
    <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-start;margin-bottom:14px">
      <div style="flex:1;min-width:200px">
        <div style="font-weight:700;font-size:14px;margin-bottom:4px">
          <?=badge(ucwords(str_replace('_',' ',$pt->service_type)),'info')?>
          &nbsp;<span style="font-size:18px;font-weight:700;color:var(--green)"><?=money((float)$pt->amount)?></span>
        </div>
        <?php if($pt->service_type==='fixed_deposit' && $pt->period_months): ?>
          <div style="font-size:12px;color:var(--fg2)"><?=(int)$pt->period_months?> months &nbsp;·&nbsp; <?=number_format((float)$pt->roi_pct,0)?>% ROI</div>
        <?php endif; ?>
        <div style="font-size:12px;color:var(--fg2);margin-top:3px">Submitted: <?=ago($pt->created_at)?></div>
        <?php if($ptMethod): ?><div style="font-size:12px;color:var(--fg2)">Method: <strong><?=e($ptMethod)?></strong></div><?php endif; ?>
        <?php if($ptRef):   ?><div style="font-size:12px;color:var(--fg2)">Ref/TxID: <code><?=e($ptRef)?></code></div><?php endif; ?>
      </div>
      <?php if($pt->payment_proof): ?>
      <div style="flex-shrink:0">
        <a href="ajax_proof.php?f=<?=urlencode($pt->payment_proof)?>" target="_blank"
           style="display:flex;flex-direction:column;align-items:center;gap:4px;text-decoration:none;padding:8px 14px;background:rgba(99,102,241,.1);border:1px solid rgba(99,102,241,.2);border-radius:8px">
          <?php if(preg_match('/\.(jpg|jpeg|png|webp)$/i',$pt->payment_proof)): ?>
          <img src="ajax_proof.php?f=<?=urlencode($pt->payment_proof)?>" style="max-width:120px;max-height:80px;border-radius:6px;object-fit:cover">
          <?php else: ?>
          <i class="fa fa-file-pdf" style="font-size:32px;color:#6366f1"></i>
          <?php endif; ?>
          <span style="font-size:11px;color:var(--acc)">View Proof</span>
        </a>
      </div>
      <?php endif; ?>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <form method="POST" style="display:inline" onsubmit="return confirm('Approve this investment and activate it?')">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="approve_investment">
        <input type="hidden" name="txn_id" value="<?=(int)$pt->id?>">
        <button type="submit" class="btn btn-success btn-sm"><i class="fa fa-check"></i> Approve &amp; Activate</button>
      </form>
      <button type="button" class="btn btn-danger btn-sm" onclick="showRejectForm(<?=(int)$pt->id?>)">
        <i class="fa fa-times"></i> Reject
      </button>
      <div id="reject-form-<?=(int)$pt->id?>" style="display:none;width:100%;margin-top:8px">
        <form method="POST">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="reject_investment">
          <input type="hidden" name="txn_id" value="<?=(int)$pt->id?>">
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <input type="text" name="reject_reason" class="form-control form-control-sm" style="flex:1;min-width:220px" placeholder="Rejection reason..." value="Payment proof could not be verified." required>
            <button type="submit" class="btn btn-danger btn-sm" onclick="return confirm('Reject this investment?')">Confirm Reject</button>
            <button type="button" class="btn btn-sm" onclick="document.getElementById('reject-form-<?=(int)$pt->id?>').style.display='none'" style="background:rgba(255,255,255,.06);color:var(--fg)">Cancel</button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<style>@keyframes pulse{0%,100%{opacity:1}50%{opacity:.4}}</style>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:20px">

  <!-- Left column -->
  <div style="display:flex;flex-direction:column;gap:16px">

    <!-- Stats -->
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px">
      <div class="stat-card"><div class="label">Current Level</div><div class="value"><?=badge('L'.(int)$user->current_level,'primary','',true)?></div></div>
      <div class="stat-card"><div class="label">Wallet Balance</div><div class="value">$<?=number_format((float)$user->wallet_balance,2)?></div></div>
      <div class="stat-card"><div class="label">Total Invested</div><div class="value">$<?=number_format((float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE user_id=? AND status IN ('completed','locked','matured')",[$uid]),2)?></div></div>
      <div class="stat-card"><div class="label">Direct Referrals</div><div class="value"><?=count($directRefs)?></div></div>
    </div>

    <!-- Level Progress -->
    <?php if($progress): ?>
    <div class="card">
      <div style="font-size:13px;font-weight:600;margin-bottom:10px">Level Advancement Progress</div>
      <div style="font-size:12px;color:var(--fg2);margin-bottom:8px">Refs: <?=$progress['refs_done']?>/<?=$progress['refs_needed']?></div>
      <div style="background:var(--bor);border-radius:20px;height:6px;overflow:hidden;margin-bottom:12px">
        <div style="background:var(--acc);height:100%;width:<?=min(100,$progress['refs_pct'])?>%;border-radius:20px"></div>
      </div>
      <div style="font-size:12px;color:var(--fg2);margin-bottom:8px">Volume: $<?=number_format($progress['vol_done'],2)?>/$<?=number_format($progress['vol_needed'],2)?></div>
      <div style="background:var(--bor);border-radius:20px;height:6px;overflow:hidden;margin-bottom:12px">
        <div style="background:var(--green);height:100%;width:<?=min(100,$progress['vol_pct'])?>%;border-radius:20px"></div>
      </div>
      <?php if($progress['eligible']): ?>
      <div style="color:var(--green);font-size:12px"><i class="fa fa-check-circle"></i> Eligible for promotion to L<?=$progress['next_level']?></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Wallet Adjust -->
    <div class="card">
      <h3 style="font-size:14px;font-weight:600;margin-bottom:12px">Adjust Wallet</h3>
      <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="adjust_wallet">
        <input type="number" name="amount" class="form-control" style="width:130px" placeholder="Amount (- to deduct)" step="0.01" required>
        <input type="text" name="note" class="form-control" style="flex:1;min-width:160px" placeholder="Reason / note">
        <button type="submit" class="btn btn-warning btn-sm">Adjust</button>
      </form>
    </div>

    <!-- Commission Summary -->
    <div class="card">
      <h3 style="font-size:14px;font-weight:600;margin-bottom:12px">Commission Summary</h3>
      <?php foreach ($commissions as $c): ?>
      <div style="display:flex;justify-content:space-between;margin-bottom:8px;font-size:13px">
        <span><?=badge(ucfirst($c->commission_type),'')?></span>
        <span style="color:var(--green)">$<?=number_format((float)$c->total,2)?> (<?=(int)$c->cnt?>)</span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Right column -->
  <div style="display:flex;flex-direction:column;gap:16px">

    <!-- Transactions -->
    <div class="tbl-wrap">
      <div class="tbl-head"><h3>Investments History</h3></div>
      <table>
        <thead><tr><th>Service</th><th>Amount</th><th>Ref / Proof</th><th>Status</th><th>Maturity</th><th>Date</th></tr></thead>
        <tbody>
        <?php foreach ($transactions as $t):
          $_ref = '';
          foreach(explode('|',$t->notes??'') as $_np) {
            if(str_starts_with($_np,'ref:')) $_ref = substr($_np,4);
          }
        ?>
        <tr>
          <td><?=badge(ucwords(str_replace('_',' ',$t->service_type)),'info')?></td>
          <td style="font-weight:600"><?=money((float)$t->amount)?></td>
          <td style="font-size:11px">
            <?php if($t->payment_ref ?? $_ref): ?><code><?=e($t->payment_ref ?: $_ref)?></code><br><?php endif; ?>
            <?php if($t->payment_proof ?? ''): ?>
            <a href="ajax_proof.php?f=<?=urlencode($t->payment_proof)?>" target="_blank" style="color:var(--acc);font-size:11px"><i class="fa fa-image"></i> Proof</a>
            <?php endif; ?>
          </td>
          <td><?php $sc=['completed'=>'success','pending'=>'warning','locked'=>'info','matured'=>'primary','cancelled'=>'danger']; echo badge(ucfirst($t->status),$sc[$t->status]??'secondary'); ?></td>
          <td style="font-size:12px;color:var(--fg2)"><?=$t->maturity_date?date('d M Y',strtotime($t->maturity_date)):'—'?></td>
          <td><?=ago($t->created_at)?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- Direct Referrals -->
    <div class="tbl-wrap">
      <div class="tbl-head"><h3>Direct Referrals (<?=count($directRefs)?>)</h3></div>
      <table>
        <thead><tr><th>Name</th><th>Level</th><th>BV</th><th>Joined</th></tr></thead>
        <tbody>
        <?php foreach ($directRefs as $r): ?>
        <tr>
          <td><a href="user_view.php?id=<?=$r->id?>" style="color:var(--acc)"><?=e($r->full_name)?></a></td>
          <td><?=badge('L'.(int)$r->current_level,'secondary')?></td>
          <td>$<?=number_format((float)$r->bv,2)?></td>
          <td><?=ago($r->created_at)?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <!-- Level History -->
    <?php if($levelHistory): ?>
    <div class="tbl-wrap">
      <div class="tbl-head"><h3>Level History</h3></div>
      <table>
        <thead><tr><th>From</th><th>To</th><th>Source</th><th>Date</th></tr></thead>
        <tbody>
        <?php foreach ($levelHistory as $h): ?>
        <tr>
          <td><?=badge('L'.(int)$h->from_level,'secondary')?></td>
          <td><?=badge('L'.(int)$h->to_level,'primary')?></td>
          <td style="font-size:12px;color:var(--fg2)"><?=e(str_replace('_',' ',$h->reason ?? ''))?></td>
          <td><?=ago($h->promoted_at)?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

  </div>
</div>
<script>
function showRejectForm(id) {
  document.getElementById('reject-form-'+id).style.display = 'block';
}
</script>
<?php include __DIR__.'/_layout_end.php'; ?>
