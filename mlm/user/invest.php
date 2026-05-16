<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user    = require_mlm_user();
$service = trim($_GET['service'] ?? '');
$pkgId   = (int)($_GET['pkg'] ?? 0);
$period  = (int)($_GET['period'] ?? 0);

$allowed = ['solar','fixed_deposit','property','copy_trading','robofund'];
if (!in_array($service, $allowed)) {
    header('Location: '.MLM_USER_URL.'/services.php'); exit;
}

$svc = mlmRow("SELECT * FROM mlm_services WHERE service_type=?", [$service]);
$pkg = $pkgId ? mlmRow("SELECT * FROM mlm_service_packages WHERE id=? AND is_active=1", [$pkgId]) : null;
$fp  = $period ? mlmRow("SELECT * FROM mlm_fixed_periods WHERE months=? AND is_active=1", [$period]) : null;

// Load active masters for copy_trading / robofund selection (filtered by service type)
$ctMasters = [];
if (in_array($service, ['copy_trading','robofund'])) {
    $ctMasters = mlmRows(
        "SELECT m.*, (SELECT COUNT(*) FROM mlm_mt5_accounts a WHERE a.master_id=m.id AND a.status='active') AS active_slots
         FROM mlm_ct_masters m WHERE m.status='active' AND m.service_type=? ORDER BY m.label",
        [$service]
    );
}

$err = $ok = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $err = 'Security check failed.'; }
    else {
        $amount     = (float)($_POST['amount'] ?? 0);
        $payRef     = trim($_POST['payment_ref'] ?? '');
        $payMethod  = trim($_POST['payment_method'] ?? '');
        $investorPw = trim($_POST['investor_password'] ?? '');
        $selectedMaster = (int)($_POST['master_id'] ?? 0);

        // Handle payment proof upload
        $proofPath = null;
        if (!empty($_FILES['payment_proof']['name'])) {
            $allowed_ext = ['jpg','jpeg','png','pdf','webp'];
            $ext = strtolower(pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, $allowed_ext)) {
                $err = 'Invalid file type. Allowed: JPG, PNG, PDF.';
            } elseif ($_FILES['payment_proof']['size'] > 5*1024*1024) {
                $err = 'File too large. Maximum 5 MB.';
            } else {
                $proofDir = MLM_ROOT.'/uploads/proofs';
                if (!is_dir($proofDir)) mkdir($proofDir, 0775, true);
                $fname = 'proof_'.(int)$user->id.'_'.time().'.'.$ext;
                if (!move_uploaded_file($_FILES['payment_proof']['tmp_name'], $proofDir.'/'.$fname)) {
                    $err = 'Failed to upload file. Please try again.';
                } else {
                    $proofPath = $fname;
                }
            }
        } else {
            $err = 'Payment proof (screenshot/receipt) is required.';
        }

        if (!$err && $amount < 1)  { $err = 'Invalid amount.'; }
        if (!$err && !$payRef)     { $err = 'Payment reference / transaction ID is required.'; }
        if (!$err && in_array($service, ['copy_trading','robofund']) && !$investorPw) {
            $err = 'Investor password is required for '.($service === 'robofund' ? 'RoboTrade' : 'copy trading').'.';
        }

        if (!$err) {
            global $mlm_db;
            try {
                $mlm_db->beginTransaction();

                // FD: record period & ROI but DON'T set maturity_date yet — set on admin approval
                $periodMonths  = null;
                $roiPct        = null;
                if ($service === 'fixed_deposit' && $fp) {
                    $periodMonths = (int)$fp->months;
                    $roiPct       = (float)$fp->roi_pct;
                }

                // Notes: store investor password for copy trading temporarily (cleared on approval)
                $notesData = [];
                if ($payMethod)  $notesData[] = 'method:'.$payMethod;
                if ($payRef)     $notesData[] = 'ref:'.$payRef;
                if ($investorPw) $notesData[] = 'inv_pw:'.base64_encode($investorPw);
                if ($selectedMaster) $notesData[] = 'master_id:'.$selectedMaster;
                $notes = implode('|', $notesData);

                $txnId = mlmExec(
                    "INSERT INTO mlm_transactions
                     (user_id, service_type, package_id, period_months, roi_pct, amount,
                      status, payment_proof, payment_ref, notes)
                     VALUES (?,?,?,?,?,?,'pending',?,?,?)",
                    [(int)$user->id, $service, $pkgId ?: null,
                     $periodMonths, $roiPct, $amount,
                     $proofPath, $payRef, $notes]
                );

                $mlm_db->commit();

                // Notify user (investment received)
                mlmNotify((int)$user->id, 'Investment Submitted', 'Your '.ucwords(str_replace('_',' ',$service)).' investment of '.money($amount).' is pending admin review.', 'info', MLM_USER_URL.'/my_investments.php');

                $_SESSION['mlm_flash'][] = ['type'=>'success',
                    'msg'=>'Investment of '.money($amount).' submitted. Admin will review your payment proof and activate it shortly.'];
                header('Location: '.MLM_USER_URL.'/my_investments.php'); exit;

            } catch (Exception $e) {
                $mlm_db->rollBack();
                // Remove uploaded proof on failure
                if ($proofPath && file_exists(MLM_ROOT.'/uploads/proofs/'.$proofPath))
                    unlink(MLM_ROOT.'/uploads/proofs/'.$proofPath);
                $err = $e->getMessage();
            }
        }
    }
}

// Load payment methods from admin settings
$pmRaw  = mlmSetting('payment_methods');
$pmList = $pmRaw ? array_filter(array_map('trim', explode(',', $pmRaw))) : [];
if (empty($pmList)) $pmList = ['Bank Transfer','USDT (TRC20)','USDT (ERC20)'];

$pageTitle   = 'New Investment — '.ucwords(str_replace('_',' ',$service));
$pageSection = 'invest';
include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>New Investment</h1><p><?=e(ucwords(str_replace('_',' ',$service)))?></p></div>
  <a href="services.php" class="btn btn-sm" style="background:rgba(255,255,255,.06);color:var(--fg)"><i class="fa fa-arrow-left"></i> Back</a>
</div>

<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>

<div style="max-width:560px">

<!-- How it works -->
<div style="padding:14px 16px;background:rgba(99,102,241,.08);border:1px solid rgba(99,102,241,.2);border-radius:12px;margin-bottom:16px;font-size:13px">
  <div style="font-weight:600;margin-bottom:6px;color:var(--acc)"><i class="fa fa-circle-info"></i> How to Invest</div>
  <ol style="margin:0;padding-left:18px;color:var(--fg2);line-height:1.9">
    <li>Send your deposit to one of the payment accounts below</li>
    <li>Fill in the amount, payment reference / TxID, and upload your receipt</li>
    <li>Admin will verify your payment and activate your investment</li>
    <li>You will receive a notification once activated</li>
  </ol>
</div>

<?php $payInstr = mlmSetting('payment_instructions'); if($payInstr): ?>
<!-- Payment Details (from admin settings) -->
<div style="padding:16px 18px;background:rgba(16,185,129,.06);border:1px solid rgba(16,185,129,.2);border-radius:12px;margin-bottom:20px">
  <div style="font-weight:600;margin-bottom:10px;color:var(--green);font-size:13px">
    <i class="fa fa-wallet"></i> Payment Accounts — Send Your Deposit Here
  </div>
  <pre style="margin:0;font-size:12px;color:var(--fg2);white-space:pre-wrap;font-family:inherit;line-height:1.8"><?=htmlspecialchars($payInstr)?></pre>
</div>
<?php else: ?>
<div style="padding:12px 16px;background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.2);border-radius:10px;margin-bottom:20px;font-size:12px;color:#f59e0b">
  <i class="fa fa-triangle-exclamation"></i> Payment account details not configured yet. Please contact admin for payment instructions before investing.
</div>
<?php endif; ?>

<div class="card">
  <form method="POST" enctype="multipart/form-data">
    <?=csrf_field()?>

    <!-- Service summary -->
    <?php if($svc):?>
    <div style="background:rgba(255,255,255,.04);border-radius:10px;padding:14px;margin-bottom:20px">
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px">Service Details</div>
      <div style="font-weight:700;font-size:15px"><?=e($svc->name)?></div>
      <?php if($fp): ?>
        <div style="font-size:13px;color:var(--green);margin-top:4px">
          <i class="fa fa-calendar"></i> <?=(int)$fp->months?> months &nbsp;·&nbsp;
          <i class="fa fa-percent"></i> <?=number_format((float)$fp->roi_pct,0)?>% total ROI
        </div>
        <?php
          $exampleAmt = 1000;
          $profit = $exampleAmt * $fp->roi_pct / 100;
        ?>
        <div style="font-size:12px;color:var(--fg2);margin-top:4px">Example: invest <?=money($exampleAmt)?> → receive <?=money($profit)?> after <?=(int)$fp->months?> months</div>
      <?php elseif($service==='solar'||$service==='property'): ?>
        <div style="font-size:13px;color:var(--acc);margin-top:4px"><i class="fa fa-percent"></i> 4% monthly cashback, capped at 100% of deposit</div>
      <?php elseif($service==='copy_trading'): ?>
        <div style="font-size:13px;color:var(--acc);margin-top:4px"><i class="fa fa-chart-line"></i> Copy trading — max withdrawal 2× your deposit</div>
      <?php elseif($service==='robofund'): ?>
        <div style="font-size:13px;color:var(--acc);margin-top:4px"><i class="fa fa-robot"></i> RoboTrade — algorithmic trading, no withdrawal cap</div>
      <?php endif; ?>
      <?php if($pkg): ?>
        <div style="font-size:12px;color:var(--fg2);margin-top:3px"><?=e($pkg->name)?> — min <?=money((float)$pkg->min_amount)?><?=$pkg->max_amount?' / max '.money((float)$pkg->max_amount):''?></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Amount -->
    <div style="margin-bottom:16px">
      <label style="display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500">
        Investment Amount (USD) <span style="color:#ef4444">*</span>
      </label>
      <input type="number" name="amount" class="form-control"
             min="<?=($pkg?(float)$pkg->min_amount:50)?>" max="<?=($pkg&&$pkg->max_amount?(float)$pkg->max_amount:'')?>" step="0.01" required
             placeholder="Enter amount in USD">
    </div>

    <!-- Payment Method -->
    <div style="margin-bottom:16px">
      <label style="display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500">
        Payment Method <span style="color:#ef4444">*</span>
      </label>
      <select name="payment_method" class="form-control" required>
        <option value="">— Select Method —</option>
        <?php foreach($pmList as $pm): ?>
        <option value="<?=e($pm)?>"><?=e($pm)?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <!-- Payment Reference -->
    <div style="margin-bottom:16px">
      <label style="display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500">
        Payment Reference / Transaction ID <span style="color:#ef4444">*</span>
      </label>
      <input type="text" name="payment_ref" class="form-control" required
             placeholder="e.g. TXN123456789 or bank reference number">
    </div>

    <?php if(in_array($service, ['copy_trading','robofund'])): ?>
    <!-- Investor Password -->
    <div style="margin-bottom:16px">
      <label style="display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500">
        MT5 Investor Password <span style="color:#ef4444">*</span>
      </label>
      <input type="password" name="investor_password" class="form-control" required
             placeholder="Set a read-only password for your MT5 account" minlength="6">
      <p style="font-size:12px;color:var(--fg3);margin-top:5px">MT5 account will be created once admin confirms your payment.</p>
    </div>

    <!-- Master Account Selection -->
    <?php if($ctMasters): ?>
    <div style="margin-bottom:16px">
      <label style="display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500">
        Select Master Account <span style="color:#ef4444">*</span>
      </label>
      <select name="master_id" class="form-control" required>
        <option value="">— Choose a Master —</option>
        <?php foreach($ctMasters as $mx):
          $slotsInfo = (int)$mx->active_slots . '/' . ((int)$mx->max_slots ?: '∞') . ' slots';
        ?>
        <option value="<?=(int)$mx->id?>"><?=e($mx->label)?> (MT5 #<?=(int)$mx->mt5_login?>) — <?=$slotsInfo?></option>
        <?php endforeach; ?>
      </select>
      <p style="font-size:12px;color:var(--fg3);margin-top:5px">
        <?=$service==='robofund'?'Your RoboTrade account will follow this master\'s algorithmic trades.':'Your account will copy trades from the selected master.'?>
      </p>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <!-- Payment Proof Upload -->
    <div style="margin-bottom:20px">
      <label style="display:block;font-size:13px;color:var(--fg2);margin-bottom:6px;font-weight:500">
        Payment Proof (screenshot or receipt) <span style="color:#ef4444">*</span>
      </label>
      <input type="file" name="payment_proof" class="form-control" required accept=".jpg,.jpeg,.png,.pdf,.webp"
             style="padding:10px">
      <p style="font-size:11px;color:var(--fg3);margin-top:5px">Accepted: JPG, PNG, PDF, WEBP — max 5 MB</p>
    </div>

    <div style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.2);border-radius:8px;padding:10px 14px;margin-bottom:16px;font-size:12px;color:var(--fg2)">
      <i class="fa fa-clock" style="color:#f59e0b"></i>
      Your investment will remain <strong>Pending</strong> until admin verifies your payment. You will receive a notification once activated.
    </div>

    <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center">
      <i class="fa fa-paper-plane"></i> Submit Investment Request
    </button>
  </form>
</div>
</div>
<?php include __DIR__.'/_layout_end.php'; ?>
