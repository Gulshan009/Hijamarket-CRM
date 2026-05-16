<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Transactions';
$pageSection = 'transactions';
$ok = $err = '';

// ── Approve / Reject handlers ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action2 = $_POST['action'] ?? '';

    if ($action2 === 'approve_investment') {
        $txnId = (int)($_POST['txn_id'] ?? 0);
        $txn   = mlmRow("SELECT * FROM mlm_transactions WHERE id=? AND status='pending'", [$txnId]);
        if ($txn) {
            global $mlm_db;
            try {
                $mlm_db->beginTransaction();
                $maturityDate = null;
                if ($txn->service_type === 'fixed_deposit' && $txn->period_months) {
                    $maturityDate = date('Y-m-d', strtotime("+{$txn->period_months} months"));
                }
                mlmAffect(
                    "UPDATE mlm_transactions SET status='completed', activated_at=NOW(), maturity_date=COALESCE(?,maturity_date) WHERE id=?",
                    [$maturityDate, $txnId]
                );
                // Only count genuine investment service types toward total_invested
                $investmentTypes = ['solar','fixed_deposit','property','copy_trading','robofund'];
                if (in_array($txn->service_type, $investmentTypes)) {
                    mlmAffect("UPDATE mlm_users SET total_invested=total_invested+? WHERE id=?",
                        [(float)$txn->amount, (int)$txn->user_id]);
                }

                if ($txn->service_type === 'copy_trading' || $txn->service_type === 'robofund') {
                    $manualLogin = (int)($_POST['manual_mt5_login'] ?? 0);
                    $svcType = $txn->service_type; // 'copy_trading' or 'robofund'
                    $invPw = null;
                    $userSelectedMaster = null; // master_id chosen by user at investment time
                    foreach (explode('|', $txn->notes ?? '') as $part) {
                        if (str_starts_with($part, 'inv_pw:')) $invPw = base64_decode(substr($part, 7));
                        if (str_starts_with($part, 'master_id:')) $userSelectedMaster = (int)substr($part, 10) ?: null;
                    }
                    // Admin can override with dropdown; fall back to user's choice
                    $adminMasterOverride = (int)($_POST['assign_master_id'] ?? 0) ?: null;
                    $targetMasterId = $adminMasterOverride ?: $userSelectedMaster;

                    if ($manualLogin) {
                        // Check if a closed account with this login exists (reactivation flow)
                        $existingClosedAcct = mlmRow(
                            "SELECT * FROM mlm_mt5_accounts WHERE mt5_login=? AND user_id=? AND status='closed' ORDER BY id DESC LIMIT 1",
                            [$manualLogin, (int)$txn->user_id]
                        );
                        if ($existingClosedAcct) {
                            // Reactivate: top up deposit so the 2x cap increases, restore active status
                            $acctId = (int)$existingClosedAcct->id;
                            mlmAffect(
                                "UPDATE mlm_mt5_accounts SET status='active', initial_deposit=initial_deposit+?, current_equity=current_equity+? WHERE id=?",
                                [(float)$txn->amount, (float)$txn->amount, $acctId]
                            );
                            mlmAffect("UPDATE mlm_transactions SET mt5_account_id=?, notes=NULL WHERE id=?",
                                [$acctId, $txnId]);
                            CTMasterService::assignToMaster($acctId, $targetMasterId);
                            AuditLogger::log('ct_account_reactivated','mlm_mt5_accounts',$acctId,
                                ['status'=>'closed'],['status'=>'active','reason'=>'new investment','by'=>$admin->name]);
                        } else {
                        // Admin manually assigned an MT5 login — use it directly (independent of CRM)
                        $acctId = mlmExec(
                            "INSERT INTO mlm_mt5_accounts (user_id, service_type, mt5_login, initial_deposit, current_equity, status)
                             VALUES (?,?,?,?,?,'active')",
                            [(int)$txn->user_id, $svcType, $manualLogin, (float)$txn->amount, (float)$txn->amount]
                        );
                        mlmAffect("UPDATE mlm_transactions SET mt5_account_id=?, notes=NULL WHERE id=?",
                            [$acctId, $txnId]);
                        CTMasterService::assignToMaster($acctId, $targetMasterId);
                        }
                    } elseif ($invPw) {
                        // Auto-create new MT5 account via API (fully independent, no CRM link)
                        $mt5Result = MT5SyncService::createAccount((int)$txn->user_id, $invPw, (float)$txn->amount, $svcType);
                        if ($mt5Result['success'] ?? false) {
                            mlmAffect("UPDATE mlm_transactions SET mt5_account_id=?, notes=NULL WHERE id=?",
                                [$mt5Result['account_id'], $txnId]);
                            CTMasterService::assignToMaster($mt5Result['account_id'], $targetMasterId);
                        } else {
                            // API failed — investment approved but MT5 account pending; admin must assign manually
                            $apiErr = $mt5Result['error'] ?? 'MT5 API unavailable';
                            // Preserve master_id so it can be honored on manual assign
                            $pendingNote = 'mt5_pending:'.base64_encode($apiErr);
                            if ($targetMasterId) $pendingNote .= '|master_id:'.$targetMasterId;
                            mlmAffect("UPDATE mlm_transactions SET notes=? WHERE id=?",
                                [$pendingNote, $txnId]);
                        }
                    }
                }

                $mlm_db->commit();
                CommissionProcessor::process($txnId, (float)$txn->amount);
                ReferralChainService::clearCache();

                mlmNotify((int)$txn->user_id, 'Investment Activated ✅',
                    'Your '.ucwords(str_replace('_',' ',$txn->service_type)).' investment of '.money((float)$txn->amount).' has been approved and is now active.',
                    'success', MLM_USER_URL.'/my_investments.php');
                AuditLogger::log('approve_investment','mlm_transactions',$txnId,
                    ['status'=>'pending'],['status'=>'completed','by'=>$admin->name]);
                $ok = 'Investment #'.$txnId.' approved and activated.';
            } catch (Exception $e) { $mlm_db->rollBack(); $err = $e->getMessage(); }
        } else { $err = 'Transaction not found or already processed.'; }

    } elseif ($action2 === 'reject_investment') {
        $txnId  = (int)($_POST['txn_id'] ?? 0);
        $reason = trim($_POST['reject_reason'] ?? 'Payment could not be verified.');
        $txn    = mlmRow("SELECT * FROM mlm_transactions WHERE id=? AND status='pending'", [$txnId]);
        if ($txn) {
            mlmAffect("UPDATE mlm_transactions SET status='cancelled', reject_reason=? WHERE id=?",
                [$reason, $txnId]);
            if (!empty($txn->payment_proof))
                @unlink(MLM_ROOT.'/uploads/proofs/'.$txn->payment_proof);
            mlmNotify((int)$txn->user_id, 'Investment Rejected',
                'Your '.ucwords(str_replace('_',' ',$txn->service_type)).' investment of '.money((float)$txn->amount).' was rejected. Reason: '.$reason,
                'danger', MLM_USER_URL.'/my_investments.php');
            AuditLogger::log('reject_investment','mlm_transactions',$txnId,
                ['status'=>'pending'],['status'=>'cancelled','reason'=>$reason,'by'=>$admin->name]);
            $ok = 'Investment #'.$txnId.' rejected.';
        } else { $err = 'Transaction not found or already processed.'; }

    } elseif ($action2 === 'assign_mt5') {
        // Manually assign an MT5 login to an already-approved copy trading transaction
        $txnId      = (int)($_POST['txn_id'] ?? 0);
        $mt5Login   = (int)($_POST['manual_mt5_login'] ?? 0);
        $txn        = mlmRow("SELECT * FROM mlm_transactions WHERE id=? AND status='completed' AND service_type IN ('copy_trading','robofund')", [$txnId]);
        if ($txn && $mt5Login) {
            // Prevent duplicate: check no active account already linked
            if (!$txn->mt5_account_id) {
                $svcType = $txn->service_type;
                // Parse master_id from notes (user's original choice)
                $savedMasterId = null;
                foreach (explode('|', $txn->notes ?? '') as $_np) {
                    if (str_starts_with($_np, 'master_id:')) $savedMasterId = (int)substr($_np, 10) ?: null;
                }
                // Check if a closed account with this login exists (reactivation flow)
                $existingClosedAcct = mlmRow(
                    "SELECT * FROM mlm_mt5_accounts WHERE mt5_login=? AND user_id=? AND status='closed' ORDER BY id DESC LIMIT 1",
                    [$mt5Login, (int)$txn->user_id]
                );
                $svcLabel = $svcType === 'robofund' ? 'RoboTrade' : 'copy trading';
                if ($existingClosedAcct) {
                    // Reactivation: top up deposit so 2x cap increases, restore active status
                    $acctId = (int)$existingClosedAcct->id;
                    mlmAffect(
                        "UPDATE mlm_mt5_accounts SET status='active', initial_deposit=initial_deposit+?, current_equity=current_equity+? WHERE id=?",
                        [(float)$txn->amount, (float)$txn->amount, $acctId]
                    );
                    mlmAffect("UPDATE mlm_transactions SET mt5_account_id=?, notes=NULL WHERE id=?",
                        [$acctId, $txnId]);
                    $masterResult = CTMasterService::assignToMaster($acctId, $savedMasterId);
                    $masterNote = ($masterResult['success'] ?? false)
                        ? ' Re-assigned to Master #'.$masterResult['master_login'].'.'
                        : ' (No master available — assign manually.)';
                    mlmNotify((int)$txn->user_id, 'Copy Trading Account Reactivated ✅',
                        'Your '.$svcLabel.' MT5 account (Login #'.$mt5Login.') has been reactivated with a new deposit of '.money((float)$txn->amount).'.',
                        'success', MLM_USER_URL.'/services.php');
                    $ok = 'MT5 Login #'.$mt5Login.' reactivated for transaction #'.$txnId.'.'.$masterNote;
                    AuditLogger::log('ct_account_reactivated','mlm_mt5_accounts',$acctId,
                        ['status'=>'closed'],['status'=>'active','reason'=>'new investment (assign_mt5)','by'=>$admin->name]);
                } else {
                    // New account
                    $acctId = mlmExec(
                        "INSERT INTO mlm_mt5_accounts (user_id, service_type, mt5_login, initial_deposit, current_equity, status)
                         VALUES (?,?,?,?,?,'active')",
                        [(int)$txn->user_id, $svcType, $mt5Login, (float)$txn->amount, (float)$txn->amount]
                    );
                    mlmAffect("UPDATE mlm_transactions SET mt5_account_id=?, notes=NULL WHERE id=?",
                        [$acctId, $txnId]);
                    $masterResult = CTMasterService::assignToMaster($acctId, $savedMasterId);
                    $masterNote = ($masterResult['success'] ?? false)
                        ? ' Assigned to Master #'.$masterResult['master_login'].'.'
                        : ' (No master available — assign manually.)';
                    mlmNotify((int)$txn->user_id, 'MT5 Account Ready ✅',
                        'Your '.$svcLabel.' MT5 account (Login #'.$mt5Login.') has been set up and is ready to use.',
                        'success', MLM_USER_URL.'/services.php');
                    $ok = 'MT5 Login #'.$mt5Login.' assigned to transaction #'.$txnId.'.'.$masterNote;
                }
            } else {
                $err = 'This transaction already has an MT5 account linked.';
            }
        } else { $err = 'Transaction not found or invalid MT5 login.'; }
    }
}

// ── Filters ───────────────────────────────────────────────────────────────────
$statusFilter = $_GET['status'] ?? 'pending';
$service      = $_GET['service'] ?? '';
$q            = trim($_GET['q'] ?? '');
$page         = max(1,(int)($_GET['p'] ?? 1));
$limit        = 30;
$offset       = ($page-1)*$limit;
$validStatuses = ['pending','completed','locked','matured','cancelled','all'];
if (!in_array($statusFilter, $validStatuses)) $statusFilter = 'pending';

$conds  = ['1=1'];
$params = [];
if ($statusFilter !== 'all') { $conds[] = "t.status=?"; $params[] = $statusFilter; }
if ($service) { $conds[] = "t.service_type=?"; $params[] = $service; }
if ($q) {
    $conds[] = "(CONCAT(u.first_name,' ',u.last_name) LIKE ? OR u.email LIKE ? OR t.payment_ref LIKE ?)";
    $qp="%$q%"; array_push($params,$qp,$qp,$qp);
}
$where = implode(' AND ',$conds);
$total = (int)mlmVal(
    "SELECT COUNT(*) FROM mlm_transactions t LEFT JOIN mlm_users u ON u.id=t.user_id WHERE $where",
    $params
);
$pages = max(1,ceil($total/$limit));

$txns = mlmRows("
    SELECT t.*, CONCAT(u.first_name,' ',u.last_name) AS full_name, u.email
    FROM mlm_transactions t
    LEFT JOIN mlm_users u ON u.id=t.user_id
    WHERE $where ORDER BY t.created_at DESC
    LIMIT $limit OFFSET $offset
", $params);

// Status tab counts (overall, unfiltered by current service/q)
$statusCounts = [];
foreach (['pending','completed','locked','matured','cancelled'] as $s) {
    $statusCounts[$s] = (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE status=?", [$s]);
}
$statusCounts['all'] = array_sum($statusCounts);

// Active CT masters for admin override dropdown in approve modal
$_ctMasters = mlmRows(
    "SELECT m.*, (SELECT COUNT(*) FROM mlm_mt5_accounts a WHERE a.master_id=m.id AND a.status='active') AS active_slots
     FROM mlm_ct_masters m WHERE m.status='active' ORDER BY m.label"
);

// Approval preview: FD referral rate
$_fdRefPct = round((float)(mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='fd_referral_pct'") ?? 0.05)*100, 2);
// Per-service pending breakdown for approve modal
$_pendingBreakdown = [];
foreach (mlmRows("SELECT service_type, COUNT(*) cnt, SUM(amount) total FROM mlm_transactions WHERE status='pending' GROUP BY service_type") as $_pb) {
    $_pendingBreakdown[$_pb->service_type] = ['cnt'=>(int)$_pb->cnt,'total'=>(float)$_pb->total];
}

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Transactions</h1><p>Review, approve, and manage all investment submissions</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

<?php if($statusCounts['pending'] > 0 && $statusFilter !== 'pending'): ?>
<div style="padding:12px 16px;background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.3);border-radius:10px;margin-bottom:16px;font-size:13px;color:#f59e0b">
  <i class="fa fa-triangle-exclamation"></i>
  <strong><?=$statusCounts['pending']?> pending investment<?=$statusCounts['pending']>1?'s':''?></strong> awaiting your verification.
  <a href="?status=pending" style="color:#f59e0b;font-weight:600;margin-left:8px">Review now &rarr;</a>
</div>
<?php endif; ?>

<!-- Status tabs -->
<div style="display:flex;gap:4px;margin-bottom:16px;flex-wrap:wrap">
  <?php foreach([
    'pending'   => ['Pending',   'warning', $statusCounts['pending']],
    'completed' => ['Completed', 'success', $statusCounts['completed']],
    'locked'    => ['Locked',    'info',    $statusCounts['locked']],
    'matured'   => ['Matured',   'primary', $statusCounts['matured']],
    'cancelled' => ['Cancelled', 'danger',  $statusCounts['cancelled']],
    'all'       => ['All',       'secondary',$statusCounts['all']],
  ] as $sv => [$sl,$scl,$sct]): ?>
  <a href="?status=<?=$sv?>&service=<?=urlencode($service)?>&q=<?=urlencode($q)?>"
     style="padding:7px 14px;border-radius:8px;font-size:13px;text-decoration:none;font-weight:500;display:flex;align-items:center;gap:6px;<?=$statusFilter===$sv?'background:var(--acc-g);color:var(--acc);border:1px solid rgba(99,102,241,.3)':'background:var(--card);border:1px solid var(--bor);color:var(--fg2)'?>">
    <?=$sl?>
    <span style="font-size:11px;padding:1px 6px;border-radius:10px;background:rgba(255,255,255,.08)"><?=$sct?></span>
  </a>
  <?php endforeach; ?>
</div>

<!-- Service filter + search -->
<form method="GET" style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap;align-items:center">
  <input type="hidden" name="status" value="<?=e($statusFilter)?>">
  <select name="service" class="form-control" style="width:180px" onchange="this.form.submit()">
    <option value="">All Services</option>
    <?php foreach(['solar','fixed_deposit','property','copy_trading','robofund'] as $sv): ?>
    <option value="<?=$sv?>" <?=$service===$sv?'selected':''?>><?=ucwords(str_replace('_',' ',$sv))?></option>
    <?php endforeach; ?>
  </select>
  <input type="text" name="q" class="form-control" style="width:240px" placeholder="Name, email, TxID..." value="<?=e($q)?>">
  <button type="submit" class="btn btn-primary"><i class="fa fa-search"></i> Search</button>
  <?php if($q||$service):?>
  <a href="?status=<?=e($statusFilter)?>" class="btn btn-secondary">Clear</a>
  <?php endif; ?>
  <span style="margin-left:auto;align-self:center;color:var(--fg2);font-size:13px"><?=number_format($total)?> result<?=$total==1?'':'s'?></span>
</form>

<!-- Transactions table -->
<div class="tbl-wrap">
  <table>
    <thead>
      <tr>
        <th>#</th>
        <th>User</th>
        <th>Service</th>
        <th>Amount</th>
        <th>Payment Details</th>
        <th>CRM Deposit</th>
        <th>Proof</th>
        <th>Status</th>
        <th>Submitted</th>
        <?php if($statusFilter === 'pending' || $statusFilter === 'all'):?><th>Action</th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php if(empty($txns)): ?>
    <tr><td colspan="9" style="text-align:center;color:var(--fg2);padding:32px">
      <?=$statusFilter==='pending'?'<i class="fa fa-check-circle" style="color:var(--green);font-size:20px;display:block;margin-bottom:8px"></i> No pending investments — all clear!':'No transactions found.'?>
    </td></tr>
    <?php else: foreach ($txns as $t):
        // Parse notes for payment method and master selection
        $_method = '';
        $_mt5Pending = false;
        $_userMasterId = 0;
        $_userMasterLabel = '';
        foreach(explode('|', $t->notes ?? '') as $_np) {
            if(str_starts_with($_np,'method:')) $_method = substr($_np,7);
            if(str_starts_with($_np,'mt5_pending:')) $_mt5Pending = true;
            if(str_starts_with($_np,'master_id:')) $_userMasterId = (int)substr($_np,10);
        }
        if ($_userMasterId) {
            foreach ($_ctMasters as $_mx) {
                if ((int)$_mx->id === $_userMasterId) { $_userMasterLabel = $_mx->label.' (MT5 #'.(int)$_mx->mt5_login.')'; break; }
            }
        }
        $hasProof = !empty($t->payment_proof);
        $isImg    = $hasProof && preg_match('/\.(jpg|jpeg|png|webp)$/i', $t->payment_proof);
        $scMap    = ['completed'=>'success','pending'=>'warning','locked'=>'info','matured'=>'primary','cancelled'=>'danger'];
    ?>
    <tr id="txn-<?=$t->id?>" style="<?=$t->status==='pending'?'background:rgba(245,158,11,.04)':''?>">
      <td style="color:var(--fg2);white-space:nowrap">#<?=$t->id?></td>
      <td>
        <a href="user_view.php?id=<?=$t->user_id?>" style="color:var(--acc);font-weight:600"><?=e($t->full_name)?></a>
        <br><small style="color:var(--fg2)"><?=e($t->email)?></small>
      </td>
      <td>
        <?=badge(ucwords(str_replace('_',' ',$t->service_type)),'info')?>
        <?php if($t->period_months): ?>
        <br><small style="color:var(--fg2)"><?=(int)$t->period_months?>mo / <?=number_format((float)$t->roi_pct,0)?>% ROI</small>
        <?php endif; ?>
      </td>
      <td style="font-weight:700;color:var(--acc);white-space:nowrap">$<?=number_format((float)$t->amount,2)?></td>
      <td style="font-size:12px;max-width:180px">
        <?php if($_method): ?>
        <span style="color:var(--fg2)"><?=e($_method)?></span><br>
        <?php endif; ?>
        <?php if(!empty($t->payment_ref)): ?>
        <code style="word-break:break-all;font-size:11px"><?=e($t->payment_ref)?></code>
        <?php else: ?><span style="color:var(--fg3)">—</span><?php endif; ?>
        <?php if(!empty($t->reject_reason)): ?>
        <br><small style="color:#ef4444"><i class="fa fa-circle-xmark"></i> <?=e($t->reject_reason)?></small>
        <?php endif; ?>
        <?php if($_mt5Pending && in_array($t->service_type, ['copy_trading','robofund'])): ?>
        <br><small style="color:#f59e0b"><i class="fa fa-triangle-exclamation"></i> MT5 pending assignment</small>
        <?php endif; ?>
        <?php if($_userMasterLabel && $t->status==='pending'): ?>
        <br><small style="color:var(--acc)"><i class="fa fa-link"></i> Master: <?=e($_userMasterLabel)?></small>
        <?php endif; ?>
      </td>
      <td style="text-align:center">
        <?php if(!empty($t->crm_deposit_id)): ?>
        <a href="<?=CRM_ADMIN_URL?>/deposits.php" target="_blank"
           style="font-size:12px;color:var(--acc);text-decoration:none"
           title="CRM Deposit #<?=(int)$t->crm_deposit_id?>">
          <i class="fa fa-link"></i> #<?=(int)$t->crm_deposit_id?>
        </a>
        <?php else: ?><span style="color:var(--fg3);font-size:12px">—</span><?php endif; ?>
      </td>
      <td style="text-align:center">
        <?php if($hasProof): ?>
        <a href="ajax_proof.php?f=<?=urlencode($t->payment_proof)?>" target="_blank"
           title="View proof" style="display:inline-block">
          <?php if($isImg): ?>
          <img src="ajax_proof.php?f=<?=urlencode($t->payment_proof)?>"
               style="width:52px;height:40px;object-fit:cover;border-radius:6px;border:1px solid var(--bor)">
          <?php else: ?>
          <i class="fa fa-file-pdf" style="font-size:24px;color:var(--acc)"></i>
          <?php endif; ?>
        </a>
        <?php else: ?><span style="color:var(--fg3);font-size:12px">—</span><?php endif; ?>
      </td>
      <td><?=badge(ucfirst($t->status), $scMap[$t->status]??'secondary')?></td>
      <td style="white-space:nowrap;font-size:12px"><?=ago($t->created_at)?></td>
      <?php if($statusFilter === 'pending' || $statusFilter === 'all'): ?>
      <td style="white-space:nowrap">
        <?php if($t->status === 'pending'): ?>
        <!-- Approve -->
        <form method="POST" style="display:inline"
              data-user="<?=e($t->full_name)?>" data-email="<?=e($t->email)?>"
              data-service="<?=e($t->service_type)?>" data-amount="<?=(float)$t->amount?>"
              data-is-fd="<?=$t->service_type==='fixed_deposit'?1:0?>"
              data-is-ct="<?=in_array($t->service_type,['copy_trading','robofund'])?1:0?>"
              data-user-master="<?=$_userMasterId?>"
              onsubmit="return openApproveModal(event,this)">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="approve_investment">
          <input type="hidden" name="txn_id" value="<?=$t->id?>">
          <input type="hidden" name="status" value="<?=e($statusFilter)?>">
          <input type="hidden" name="service" value="<?=e($service)?>">
          <input type="hidden" name="q" value="<?=e($q)?>">
          <?php if(in_array($t->service_type, ['copy_trading','robofund'])):?>
          <input type="number" name="manual_mt5_login" placeholder="MT5 login (optional)" style="width:120px;padding:4px 8px;font-size:11px;border-radius:6px;border:1px solid var(--bor);background:var(--card);color:var(--fg);font-family:inherit" title="Leave blank to auto-create via API, or enter a login to assign manually">
          <input type="hidden" name="assign_master_id" value="">
          <?php endif;?>
          <button type="submit" class="btn btn-success btn-sm"><i class="fa fa-check"></i> Approve</button>
        </form>
        <!-- Reject -->
        <button class="btn btn-danger btn-sm" onclick="toggleReject(<?=$t->id?>)"><i class="fa fa-xmark"></i> Reject</button>
        <div id="rej-<?=$t->id?>" style="display:none;margin-top:8px;max-width:280px">
          <form method="POST">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="reject_investment">
            <input type="hidden" name="txn_id" value="<?=$t->id?>">
            <input type="hidden" name="status" value="<?=e($statusFilter)?>">
            <input type="hidden" name="service" value="<?=e($service)?>">
            <input type="hidden" name="q" value="<?=e($q)?>">
            <div style="display:flex;gap:6px">
              <input type="text" name="reject_reason" class="form-control form-control-sm"
                     placeholder="Rejection reason..." value="Payment proof could not be verified." required
                     style="flex:1;min-width:0">
              <button type="submit" class="btn btn-danger btn-sm">Send</button>
            </div>
          </form>
        </div>
        <?php else: ?>
        <?php if($_mt5Pending && in_array($t->service_type,['copy_trading','robofund']) && !$t->mt5_account_id): ?>
        <div style="margin-top:6px">
          <form method="POST" style="display:flex;gap:6px;align-items:center" onsubmit="return confirm('Assign MT5 login to transaction #<?=$t->id?>?')">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="assign_mt5">
            <input type="hidden" name="txn_id" value="<?=$t->id?>">
            <input type="hidden" name="status" value="<?=e($statusFilter)?>">
            <input type="hidden" name="service" value="<?=e($service)?>">
            <input type="number" name="manual_mt5_login" placeholder="MT5 login #" required style="width:110px;padding:4px 8px;font-size:11px;border-radius:6px;border:1px solid rgba(245,158,11,.4);background:rgba(245,158,11,.06);color:var(--fg);font-family:inherit">
            <button type="submit" class="btn btn-sm" style="background:rgba(245,158,11,.15);color:#f59e0b;border:1px solid rgba(245,158,11,.25)"><i class="fa fa-link"></i> Assign</button>
          </form>
        </div>
        <?php else: ?>
        <a href="user_view.php?id=<?=$t->user_id?>" class="btn btn-secondary btn-sm"><i class="fa fa-eye"></i></a>
        <?php endif; ?>
        <?php endif; ?>
      </td>
      <?php endif; ?>
    </tr>
    <?php endforeach; endif; ?>
    </tbody>
  </table>
  <?php if($pages>1): ?>
  <div style="display:flex;gap:6px;padding:16px;justify-content:center;flex-wrap:wrap">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?status=<?=e($statusFilter)?>&service=<?=urlencode($service)?>&q=<?=urlencode($q)?>&p=<?=$i?>"
       class="badge <?=$i===$page?'badge-primary':'badge-secondary'?>" style="text-decoration:none;padding:6px 10px"><?=$i?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>
<!-- Approve Confirmation Modal -->
<div id="approveModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);z-index:9999;align-items:center;justify-content:center">
  <div class="card" style="width:500px;max-width:94vw;position:relative;max-height:90vh;overflow-y:auto">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:4px"><i class="fa fa-circle-check" style="color:var(--green)"></i> Confirm Investment Approval</h3>
    <p id="apprEmail" style="font-size:13px;color:var(--fg2);margin-bottom:16px"></p>

    <!-- Info grid -->
    <div style="background:var(--bg2);border-radius:10px;padding:14px;margin-bottom:16px;display:grid;grid-template-columns:1fr 1fr;gap:12px;font-size:13px">
      <div><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">Investor</div><strong id="apprUser"></strong></div>
      <div><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">Service</div><strong id="apprService"></strong></div>
      <div><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">Investment Amount</div><strong id="apprAmount" style="color:var(--acc);font-size:18px"></strong></div>
      <div><div style="color:var(--fg2);font-size:11px;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">Status After</div><span class="badge badge-success">Active</span></div>
    </div>

    <!-- Commission Preview -->
    <div style="margin-bottom:16px">
      <div style="font-size:12px;font-weight:600;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:10px"><i class="fa fa-sitemap"></i> Commissions Auto-Distributed on Approval</div>
      <div id="apprCommissions" style="display:flex;flex-direction:column;gap:5px;font-size:13px"></div>
    </div>

    <!-- CT/Robofund: MT5 login field -->
    <div id="apprMt5Wrap" style="display:none;margin-bottom:16px">
      <label class="form-label">MT5 Login (optional)</label>
      <input type="number" id="apprMt5Input" placeholder="Leave blank to auto-create via MT5 API" class="form-control" style="width:240px">
      <div style="font-size:11px;color:var(--fg2);margin-top:5px"><i class="fa fa-circle-info"></i> Leave blank to auto-create. Enter a login to assign an existing account.</div>
    </div>

    <!-- CT/Robofund: Master selection -->
    <div id="apprMasterWrap" style="display:none;margin-bottom:16px">
      <label class="form-label">Assign to Master</label>
      <select id="apprMasterSelect" class="form-control" style="width:320px">
        <option value="">— Auto (least loaded active master) —</option>
      </select>
      <div id="apprMasterNote" style="font-size:11px;color:var(--fg2);margin-top:5px"></div>
    </div>

    <div style="display:flex;gap:8px">
      <button type="button" class="btn btn-success" style="flex:1" onclick="submitApprove()">
        <i class="fa fa-check"></i> Approve &amp; Activate
      </button>
      <button type="button" class="btn btn-secondary" onclick="closeApproveModal()">Cancel</button>
    </div>
  </div>
</div>

<script>
var _apprForm = null;
var _ctMasters = <?=json_encode(array_map(function($m){return ['id'=>$m->id,'label'=>$m->label,'mt5'=>$m->mt5_login,'slots'=>((int)$m->max_slots ?: 9999) - (int)$m->active_slots,'svc'=>$m->service_type??'copy_trading'];}, $_ctMasters))?>;
function openApproveModal(e, form) {
    e.preventDefault();
    _apprForm = form;
    var user    = form.dataset.user;
    var email   = form.dataset.email;
    var svc     = form.dataset.service;
    var amt     = parseFloat(form.dataset.amount);
    var isFd    = form.dataset.isFd === '1';
    var isCt    = form.dataset.isCt === '1';
    var fdPct   = <?=number_format($_fdRefPct,2)?>;

    document.getElementById('apprEmail').textContent   = email;
    document.getElementById('apprUser').textContent    = user;
    document.getElementById('apprService').textContent = svc.replace(/_/g,' ').replace(/\b\w/g,function(c){return c.toUpperCase();});
    document.getElementById('apprAmount').textContent  = '$'+amt.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});

    var lines = [];
    if (isFd) {
        var fdAmt = (amt * fdPct / 100).toFixed(2);
        lines.push({label:'FD Referral Income → Direct Referrer (L1)', pct:'~'+fdPct+'%', amt:'$'+fdAmt, color:'#f59e0b', note:''});
    } else {
        var dist = [[2,'L1 Direct Referrer'],[1,'L2 Upline'],[0.5,'L3 Upline'],[0.5,'L4 Upline']];
        dist.forEach(function(d){
            lines.push({label:'Direct Income — '+d[1], pct:d[0]+'%', amt:'$'+(amt*d[0]/100).toFixed(2), color:'var(--acc)', note:''});
        });
    }
    lines.push({label:'Booster Income', pct:'~10% of earned commissions', amt:'if referrer qualifies (≥ refs + active investment)', color:'#f97316', italic:true});
    lines.push({label:'Matching Income', pct:'per level rates', amt:'if upline meets monthly volume threshold', color:'#a78bfa', italic:true});

    document.getElementById('apprCommissions').innerHTML = lines.map(function(l){
        return '<div style="display:flex;justify-content:space-between;align-items:center;padding:8px 12px;background:var(--bg2);border-radius:8px;gap:12px;'+(l.italic?'opacity:.7':'')+'">'
            +'<span style="color:var(--fg2);font-size:12px;'+(l.italic?'font-style:italic':'')+'">'+l.label+'</span>'
            +'<span style="font-weight:600;color:'+l.color+';font-size:12px;white-space:nowrap;text-align:right;">'+l.amt+'</span>'
            +'</div>';
    }).join('');

    var mt5Wrap = document.getElementById('apprMt5Wrap');
    var masterWrap = document.getElementById('apprMasterWrap');
    var masterSelect = document.getElementById('apprMasterSelect');
    var masterNote = document.getElementById('apprMasterNote');
    if (isCt) {
        mt5Wrap.style.display = 'block';
        masterWrap.style.display = 'block';
        var existing = form.querySelector('input[name=manual_mt5_login]');
        document.getElementById('apprMt5Input').value = existing ? existing.value : '';

        // populate master dropdown — filter by matching service_type
        var userMaster = parseInt(form.dataset.userMaster) || 0;
        masterSelect.innerHTML = '<option value="">— Auto (least loaded active master) —</option>';
        _ctMasters.forEach(function(m){
            if (m.svc !== svc) return; // only show masters matching this service type
            var opt = document.createElement('option');
            opt.value = m.id;
            opt.textContent = m.label + ' (MT5: ' + m.mt5 + ', ' + m.slots + ' slots free)';
            if (m.id === userMaster) opt.selected = true;
            masterSelect.appendChild(opt);
        });
        if (userMaster) {
            masterNote.innerHTML = '<i class="fa fa-user"></i> User requested master #' + userMaster + '. You can override above.';
        } else {
            masterNote.innerHTML = '<i class="fa fa-circle-info"></i> User did not select a master. Auto will pick the least loaded.';
        }
    } else {
        mt5Wrap.style.display = 'none';
        masterWrap.style.display = 'none';
    }

    document.getElementById('approveModal').style.display = 'flex';
    return false;
}
function closeApproveModal() {
    document.getElementById('approveModal').style.display = 'none';
    _apprForm = null;
}
function submitApprove() {
    if (!_apprForm) return;
    if (_apprForm.dataset.isCt === '1') {
        var existing = _apprForm.querySelector('input[name=manual_mt5_login]');
        var mt5Input = document.getElementById('apprMt5Input');
        if (existing && mt5Input) existing.value = mt5Input.value;

        var masterHidden = _apprForm.querySelector('input[name=assign_master_id]');
        var masterSelect = document.getElementById('apprMasterSelect');
        if (masterHidden && masterSelect) masterHidden.value = masterSelect.value;
    }
    _apprForm.submit();
}
document.getElementById('approveModal').addEventListener('click',function(e){if(e.target===this)closeApproveModal();});
function toggleReject(id) {
    var el = document.getElementById('rej-'+id);
    el.style.display = el.style.display === 'none' ? 'block' : 'none';
    if (el.style.display === 'block') el.querySelector('input[name=reject_reason]').focus();
}
</script>
<?php include __DIR__.'/_layout_end.php'; ?>
