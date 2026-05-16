<?php
/**
 * PrimeX — Deposit to MT5 Account
 * Deposits increase the principal for a specific MT5 account.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_px_user();

$msg = $err = '';

// Get user's active accounts
$myAccounts = pxRows(
    "SELECT * FROM px_mt5_accounts WHERE user_id=? AND status='active' ORDER BY created_at DESC",
    [$user->id]
);
$preselect = (int)($_GET['account_id'] ?? 0);

// Get active payment methods
$paymentMethods = pxRows("SELECT * FROM px_payment_methods WHERE is_active=1 ORDER BY sort_order, name");

// ── Submit deposit request ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && px_csrf_check()) {
    $accountId       = (int)($_POST['account_id'] ?? 0);
    $amount          = round((float)($_POST['amount'] ?? 0), 2);
    $pmId            = (int)($_POST['payment_method_id'] ?? 0);
    $reference       = trim($_POST['reference'] ?? '');
    $notes           = trim($_POST['notes'] ?? '');

    // Look up selected payment method
    $selPm = $pmId ? pxRow("SELECT * FROM px_payment_methods WHERE id=? AND is_active=1", [$pmId]) : null;
    $method    = $selPm ? $selPm->name : trim($_POST['method_fallback'] ?? 'Other');
    $pmName    = $selPm ? $selPm->name : $method;

    $account = pxRow("SELECT * FROM px_mt5_accounts WHERE id=? AND user_id=? AND status='active'", [$accountId, $user->id]);

    if (!$account) {
        $err = 'Invalid or inactive account selected.';
    } elseif (!$selPm && $paymentMethods) {
        $err = 'Please select a valid payment method.';
    } elseif ($amount < 1) {
        $err = 'Minimum deposit amount is $1.00';
    } elseif ($selPm && (float)$selPm->min_amount > 0 && $amount < (float)$selPm->min_amount) {
        $err = 'Minimum deposit for this method is '.money((float)$selPm->min_amount);
    } elseif ($selPm && (float)$selPm->max_amount > 0 && $amount > (float)$selPm->max_amount) {
        $err = 'Maximum deposit for this method is '.money((float)$selPm->max_amount);
    } else {
        // Handle file upload (receipt)
        $receiptFile = null;
        if (!empty($_FILES['receipt']['name']) && $_FILES['receipt']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['receipt']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg','jpeg','png','pdf','gif'])) {
                $err = 'Invalid receipt file type. Allowed: jpg, png, pdf, gif';
            } elseif ($_FILES['receipt']['size'] > 5 * 1024 * 1024) {
                $err = 'Receipt file too large (max 5 MB).';
            } else {
                $uploadDir = PX_ROOT.'/uploads/receipts';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
                $receiptFile = 'dep_'.time().'_'.random_int(1000,9999).'.'.$ext;
                if (!move_uploaded_file($_FILES['receipt']['tmp_name'], $uploadDir.'/'.$receiptFile)) {
                    $err = 'Failed to upload receipt file.';
                    $receiptFile = null;
                }
            }
        }

        if (!$err) {
            pxExec(
                "INSERT INTO px_deposits (user_id, account_id, mt5_login, amount, method, payment_method_id, payment_method_name, reference, receipt_file, notes, status)
                 VALUES (?,?,?,?,?,?,?,?,?,?,'pending')",
                [$user->id, $accountId, $account->mt5_login, $amount, $method, $selPm?$selPm->id:null, $pmName, $reference, $receiptFile, $notes]
            );
            $msg = "Deposit request of ".money($amount)." submitted for account {$account->mt5_login}. Pending admin approval.";
            pxNotify($user->id, 'Deposit Submitted', "Your deposit of ".money($amount)." for MT5 {$account->mt5_login} is pending approval.", 'info');
            pxAudit('user_deposit_request', ['account_id'=>$accountId, 'mt5_login'=>$account->mt5_login, 'amount'=>$amount], null, $user->id);
        }
    }
}

// Fetch deposit history
$page    = max(1,(int)($_GET['page']??1));
$perPage = 20;
$offset  = ($page-1)*$perPage;
$total   = (int)pxVal("SELECT COUNT(*) FROM px_deposits WHERE user_id=?", [$user->id]);
$deposits= pxRows(
    "SELECT d.*, a.label AS acct_label
     FROM px_deposits d
     LEFT JOIN px_mt5_accounts a ON a.id = d.account_id
     WHERE d.user_id = ?
     ORDER BY d.created_at DESC LIMIT $perPage OFFSET $offset",
    [$user->id]
);
$pages = max(1,(int)ceil($total/$perPage));

$pageTitle   = 'Deposits';
$pageSection = 'deposits';
include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-plus-circle" style="color:var(--acc);margin-right:8px"></i>Deposits</h1>
    <p>Deposit funds to your MT5 accounts — deposits increase your principal amount</p>
  </div>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Stats -->
<?php
$totalDeposited = (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM px_deposits WHERE user_id=? AND status='approved'", [$user->id]);
$pendingDeposits = (float)pxVal("SELECT COALESCE(SUM(amount),0) FROM px_deposits WHERE user_id=? AND status='pending'", [$user->id]);
?>
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(180px,1fr));margin-bottom:20px">
  <div class="stat-card">
    <div class="label"><i class="fa fa-check-circle"></i> Total Deposited</div>
    <div class="value"><?=money($totalDeposited)?></div>
    <div class="sub">Approved deposits</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-clock"></i> Pending</div>
    <div class="value" style="color:#fbbf24"><?=money($pendingDeposits)?></div>
    <div class="sub">Awaiting approval</div>
  </div>
  <div class="stat-card">
    <div class="label"><i class="fa fa-list"></i> Total Requests</div>
    <div class="value"><?=$total?></div>
  </div>
</div>

<!-- Deposit form -->
<?php if($myAccounts): ?>
<div class="card" style="margin-bottom:20px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:14px">
    <i class="fa fa-plus-circle" style="color:var(--acc)"></i> New Deposit Request
  </h3>
  <form method="POST" enctype="multipart/form-data">
    <?=px_csrf_field()?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px" class="dep-grid">
      <div class="form-group">
        <label class="form-label">MT5 Account *</label>
        <select name="account_id" class="form-control" required>
          <option value="">— Select Account —</option>
          <?php foreach($myAccounts as $a): ?>
          <option value="<?=$a->id?>" <?=$preselect==$a->id?'selected':''?>><?=e($a->mt5_login)?> — <?=e($a->label)?> (<?=ucfirst($a->mode)?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Amount ($) *</label>
        <input type="number" name="amount" step="0.01" min="1" class="form-control" required placeholder="e.g. 1000.00">
      </div>
      <div class="form-group" style="grid-column:1/-1">
        <label class="form-label">Payment Method *</label>
        <?php if($paymentMethods): ?>
        <select name="payment_method_id" class="form-control" id="pmSelect" required onchange="showPmDetails(this.value)">
          <option value="">— Select Payment Method —</option>
          <?php foreach($paymentMethods as $pm): ?>
          <option value="<?=$pm->id?>"
            data-type="<?=e($pm->type)?>"
            data-instructions="<?=e($pm->instructions)?>"
            data-details="<?=e($pm->details_json)?>"
            data-min="<?=e($pm->min_amount)?>"
            data-max="<?=e($pm->max_amount)?>">
            <?=e($pm->name)?>
          </option>
          <?php endforeach; ?>
        </select>
        <?php else: ?>
        <input type="hidden" name="payment_method_id" value="">
        <select name="method_fallback" class="form-control">
          <option value="Bank Transfer">Bank Transfer</option>
          <option value="Crypto">Crypto</option>
          <option value="E-Wallet">E-Wallet</option>
          <option value="Card">Credit/Debit Card</option>
        </select>
        <div class="alert alert-warning" style="margin-top:8px;padding:8px 12px;font-size:12px">
          <i class="fa fa-triangle-exclamation"></i> No payment methods configured yet. Contact support.
        </div>
        <?php endif; ?>
      </div>
      <!-- Payment details panel -->
      <div id="pmDetailsPanel" style="grid-column:1/-1;display:none" class="alert alert-info" >
        <div id="pmInstructions" style="font-weight:600;margin-bottom:10px"></div>
        <div id="pmDetailsTable"></div>
      </div>
      <div class="form-group">
        <label class="form-label">Transaction Reference</label>
        <input type="text" name="reference" class="form-control" placeholder="Transaction ID / Reference">
      </div>
      <div class="form-group">
        <label class="form-label">Receipt <small style="color:var(--fg3)">(jpg/png/pdf, max 5MB)</small></label>
        <input type="file" name="receipt" class="form-control" accept=".jpg,.jpeg,.png,.pdf,.gif">
      </div>
      <div class="form-group">
        <label class="form-label">Notes</label>
        <input type="text" name="notes" class="form-control" placeholder="Optional note...">
      </div>
    </div>
    <div class="alert alert-info" style="margin:14px 0">
      <i class="fa fa-circle-info"></i>
      <div>
        Deposits are added to your <strong>principal amount</strong>. 
        Your withdrawal limit is calculated as 2× your total principal across all accounts.
        After approval, funds will be credited to your MT5 account.
      </div>
    </div>
    <button type="submit" class="btn btn-primary" onclick="return confirm('Submit deposit request?')">
      <i class="fa fa-paper-plane"></i> Submit Deposit Request
    </button>
  </form>
</div>
<script>
function showPmDetails(pmId) {
  var panel = document.getElementById('pmDetailsPanel');
  var instrEl = document.getElementById('pmInstructions');
  var tableEl = document.getElementById('pmDetailsTable');
  if (!pmId) { panel.style.display = 'none'; return; }
  var sel = document.getElementById('pmSelect');
  var opt = sel.options[sel.selectedIndex];
  var type = opt.getAttribute('data-type');
  var instructions = opt.getAttribute('data-instructions');
  var details = {};
  try { details = JSON.parse(opt.getAttribute('data-details') || '{}'); } catch(e){}

  instrEl.innerHTML = '<i class="fa fa-circle-info"></i> ' + (instructions || 'Please use the following payment details:');

  var rows = '';
  function addRow(label, val) {
    if (val) rows += '<tr><td style="padding:5px 16px 5px 0;color:var(--fg3);white-space:nowrap;font-size:13px">'+label+'</td><td style="padding:5px 0;font-weight:600;font-size:13px;word-break:break-all">'+val+'</td></tr>';
  }

  if (type === 'bank') {
    addRow('Bank Name',        details.bank_name);
    addRow('Account Name',     details.account_name);
    addRow('Account Number',   details.account_number);
    addRow('IBAN',             details.iban);
    addRow('SWIFT / BIC',      details.swift);
    addRow('Branch',           details.branch);
    if (details.reference_note)
      rows += '<tr><td colspan="2" style="padding:8px 0 4px;font-size:12px;color:var(--fg2)"><i class="fa fa-triangle-exclamation"></i> '+details.reference_note+'</td></tr>';
  } else if (type === 'crypto') {
    addRow('Currency', details.currency);
    addRow('Network',  details.network);
    addRow('Address',  '<span style="font-family:monospace">'+details.address+'</span>');
    if (details.memo) addRow('Memo / Tag', details.memo);
  } else if (type === 'ewallet') {
    addRow('Provider',   details.provider);
    addRow('Email / ID', details.email);
    if (details.phone) addRow('Phone', details.phone);
    if (details.info)  addRow('Info',  details.info);
  } else {
    if (details.info) rows += '<tr><td colspan="2">'+details.info+'</td></tr>';
  }

  tableEl.innerHTML = rows ? '<table style="border-collapse:collapse;width:100%">'+rows+'</table>' : '<em style="font-size:13px;color:var(--fg3)">No details configured for this method.</em>';
  panel.style.display = '';
}
</script>
<?php else: ?>
<div class="alert alert-info" style="margin-bottom:20px">
  <i class="fa fa-circle-info"></i>
  <div>No active MT5 accounts. <a href="<?=PX_USER_URL?>/accounts.php">Open an account</a> first, then deposit.</div>
</div>
<?php endif; ?>

<!-- Deposit history -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3>Deposit History</h3></div>
  <table>
    <thead>
      <tr><th>#</th><th>Account</th><th>Amount</th><th>Method</th><th>Status</th><th>Submitted</th></tr>
    </thead>
    <tbody>
    <?php foreach($deposits as $d): ?>
    <tr>
      <td style="color:var(--fg3)">#<?=$d->id?></td>
      <td>
        <strong><?=e($d->mt5_login)?></strong>
        <?php if($d->acct_label):?><br><small style="color:var(--fg3)"><?=e($d->acct_label)?></small><?php endif;?>
      </td>
      <td><strong><?=money((float)$d->amount)?></strong></td>
      <td style="color:var(--fg2)"><?=e($d->method)?></td>
      <td><?=badge($d->status)?></td>
      <td style="color:var(--fg3)"><?=ago($d->created_at)?></td>
    </tr>
    <?php endforeach;?>
    <?php if(!$deposits):?><tr><td colspan="6" style="text-align:center;color:var(--fg3);padding:24px">No deposits yet.</td></tr><?php endif;?>
    </tbody>
  </table>
</div>
<?php if($pages>1):?>
<div style="display:flex;justify-content:center;gap:6px;margin-top:16px;flex-wrap:wrap">
  <?php for($i=1;$i<=$pages;$i++): ?>
  <a href="?page=<?=$i?>" class="btn btn-sm <?=$i===$page?'btn-primary':'btn-secondary'?>"><?=$i?></a>
  <?php endfor;?>
</div>
<?php endif;?>

<style>@media(max-width:768px){.dep-grid{grid-template-columns:1fr!important}}</style>
<?php include __DIR__.'/_layout_end.php'; ?>
