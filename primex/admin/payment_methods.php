<?php
/**
 * PrimeX Admin — Payment Methods
 * Manage bank accounts, crypto addresses, and e-wallet details
 * shown to users on the deposit page.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_px_admin();
$pageTitle   = 'Payment Methods';
$pageSection = 'payment_methods';

$msg = $err = '';

// ── Handle POST actions ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!px_csrf_check()) {
        $err = 'Security check failed.';
    } else {
        $action = $_POST['action'] ?? '';

        // ── Add or Edit ──
        if (in_array($action, ['add', 'edit'])) {
            $pmId        = (int)($_POST['pm_id'] ?? 0);
            $type        = $_POST['type'] ?? 'bank';
            $name        = trim($_POST['name'] ?? '');
            $instructions= trim($_POST['instructions'] ?? '');
            $minAmt      = round((float)($_POST['min_amount'] ?? 0), 2);
            $maxAmt      = round((float)($_POST['max_amount'] ?? 0), 2);
            $sortOrder   = (int)($_POST['sort_order'] ?? 0);
            $isActive    = isset($_POST['is_active']) ? 1 : 0;

            if (!$name) { $err = 'Name is required.'; }
            elseif (!in_array($type, ['bank','crypto','ewallet','other'])) { $err = 'Invalid type.'; }
            else {
                // Build details_json based on type
                $details = [];
                if ($type === 'bank') {
                    $details = [
                        'bank_name'      => trim($_POST['bank_name']      ?? ''),
                        'account_name'   => trim($_POST['account_name']   ?? ''),
                        'account_number' => trim($_POST['account_number'] ?? ''),
                        'iban'           => trim($_POST['iban']           ?? ''),
                        'swift'          => trim($_POST['swift']          ?? ''),
                        'branch'         => trim($_POST['branch']         ?? ''),
                        'reference_note' => trim($_POST['reference_note'] ?? ''),
                    ];
                } elseif ($type === 'crypto') {
                    $details = [
                        'currency' => strtoupper(trim($_POST['currency'] ?? '')),
                        'network'  => trim($_POST['network']  ?? ''),
                        'address'  => trim($_POST['address']  ?? ''),
                        'memo'     => trim($_POST['memo']     ?? ''),
                    ];
                } elseif ($type === 'ewallet') {
                    $details = [
                        'provider' => trim($_POST['provider'] ?? ''),
                        'email'    => trim($_POST['ewallet_email'] ?? ''),
                        'phone'    => trim($_POST['ewallet_phone'] ?? ''),
                        'info'     => trim($_POST['ewallet_info']  ?? ''),
                    ];
                } else {
                    $details = ['info' => trim($_POST['other_info'] ?? '')];
                }

                $detailsJson = json_encode($details, JSON_UNESCAPED_UNICODE);

                if ($action === 'add') {
                    pxExec("INSERT INTO px_payment_methods (type,name,instructions,details_json,min_amount,max_amount,sort_order,is_active)
                            VALUES (?,?,?,?,?,?,?,?)",
                        [$type,$name,$instructions,$detailsJson,$minAmt,$maxAmt,$sortOrder,$isActive]);
                    AuditLogger::log('payment_method_add', ['name'=>$name,'type'=>$type], $admin->id);
                    $msg = "Payment method \"$name\" added.";
                } else {
                    pxAffect("UPDATE px_payment_methods SET type=?,name=?,instructions=?,details_json=?,min_amount=?,max_amount=?,sort_order=?,is_active=? WHERE id=?",
                        [$type,$name,$instructions,$detailsJson,$minAmt,$maxAmt,$sortOrder,$isActive,$pmId]);
                    AuditLogger::log('payment_method_edit', ['id'=>$pmId,'name'=>$name], $admin->id);
                    $msg = "Payment method updated.";
                }
            }
        }

        // ── Toggle active ──
        elseif ($action === 'toggle') {
            $pmId = (int)($_POST['pm_id'] ?? 0);
            $pm   = pxRow("SELECT id,is_active,name FROM px_payment_methods WHERE id=?", [$pmId]);
            if ($pm) {
                $newState = $pm->is_active ? 0 : 1;
                pxAffect("UPDATE px_payment_methods SET is_active=? WHERE id=?", [$newState, $pmId]);
                AuditLogger::log('payment_method_toggle', ['id'=>$pmId,'active'=>$newState], $admin->id);
                $msg = "Method \"".e($pm->name)."\" ".($newState ? 'activated' : 'deactivated').".";
            }
        }

        // ── Delete ──
        elseif ($action === 'delete') {
            $pmId = (int)($_POST['pm_id'] ?? 0);
            $pm   = pxRow("SELECT id,name FROM px_payment_methods WHERE id=?", [$pmId]);
            if ($pm) {
                pxAffect("DELETE FROM px_payment_methods WHERE id=?", [$pmId]);
                AuditLogger::log('payment_method_delete', ['id'=>$pmId,'name'=>$pm->name], $admin->id);
                $msg = "Method deleted.";
            }
        }
    }
}

// ── Fetch all methods ────────────────────────────────────────
$methods = pxRows("SELECT * FROM px_payment_methods ORDER BY sort_order, name");

// ── Edit mode? ──────────────────────────────────────────────
$editPm = null;
if (isset($_GET['edit'])) {
    $editPm = pxRow("SELECT * FROM px_payment_methods WHERE id=?", [(int)$_GET['edit']]);
    if ($editPm) {
        $editPm->details_arr = json_decode($editPm->details_json ?? '{}', true) ?: [];
    }
}

include __DIR__.'/_layout.php';
?>
<style>
/* ── Payment Methods form — responsive grid overrides ── */
@media(max-width:768px){
  .pm-row1{grid-template-columns:1fr!important}        /* Type / Name / Sort → stack */
  .pm-row2{grid-template-columns:1fr 1fr!important}    /* Min / Max / Active → 2-col (active checkbox inline) */
  .pm-bank-grid{grid-template-columns:1fr!important}
  .pm-crypto-grid{grid-template-columns:1fr!important}
  .pm-ew-grid{grid-template-columns:1fr!important}
}
@media(max-width:480px){
  .pm-row2{grid-template-columns:1fr!important}        /* Min + Max + Active all stack on tiny screens */
}
</style>
<div class="page-header">
  <div>
    <h1><i class="fa fa-credit-card" style="color:var(--acc);margin-right:8px"></i>Payment Methods</h1>
    <p>Configure bank accounts, crypto addresses, and e-wallets shown to users on the deposit page</p>
  </div>
  <div>
    <a href="?add=1" class="btn btn-primary">
      <i class="fa fa-plus"></i> Add Method
    </a>
  </div>
</div>

<?php if($msg):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<?php
// ── Add / Edit Form ──────────────────────────────────────────
$showForm = isset($_GET['add']) || $editPm;
if ($showForm):
    $f = $editPm; // null when adding
    $d = $f ? ($f->details_arr ?? []) : [];
    $isEdit = (bool)$f;
?>
<div class="card" style="margin-bottom:24px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">
    <i class="fa fa-<?=$isEdit?'pen':'plus'?>" style="color:var(--acc)"></i>
    <?=$isEdit?'Edit Payment Method':'Add Payment Method'?>
  </h3>
  <form method="POST" id="pmForm">
    <?=px_csrf_field()?>
    <input type="hidden" name="action" value="<?=$isEdit?'edit':'add'?>">
    <?php if($isEdit):?><input type="hidden" name="pm_id" value="<?=$f->id?>"> <?php endif;?>

    <!-- Row 1: Type, Name, Sort -->
    <div style="display:grid;grid-template-columns:160px 1fr 120px;gap:14px;margin-bottom:14px" class="pm-row1">
      <div class="form-group" style="margin:0">
        <label class="form-label">Type *</label>
        <select name="type" class="form-control" id="pmType" onchange="switchFields(this.value)" required>
          <option value="bank"    <?=($f&&$f->type==='bank'   )||(!$f)?'selected':''?>>Bank Transfer</option>
          <option value="crypto"  <?=$f&&$f->type==='crypto'  ?'selected':''?>>Crypto</option>
          <option value="ewallet" <?=$f&&$f->type==='ewallet' ?'selected':''?>>E-Wallet</option>
          <option value="other"   <?=$f&&$f->type==='other'   ?'selected':''?>>Other</option>
        </select>
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label">Display Name *</label>
        <input type="text" name="name" class="form-control" value="<?=e($f->name??'')?>" required placeholder="e.g. Bank Transfer — ABC Bank, USDT TRC20">
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label">Sort Order</label>
        <input type="number" name="sort_order" class="form-control" value="<?=e($f->sort_order??0)?>" min="0">
      </div>
    </div>

    <!-- Min / Max / Active -->
    <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:14px;margin-bottom:14px;align-items:end" class="pm-row2">
      <div class="form-group" style="margin:0">
        <label class="form-label">Min Amount ($) <small style="color:var(--fg3)">0 = no limit</small></label>
        <input type="number" name="min_amount" step="0.01" min="0" class="form-control" value="<?=e($f->min_amount??0)?>">
      </div>
      <div class="form-group" style="margin:0">
        <label class="form-label">Max Amount ($) <small style="color:var(--fg3)">0 = no limit</small></label>
        <input type="number" name="max_amount" step="0.01" min="0" class="form-control" value="<?=e($f->max_amount??0)?>">
      </div>
      <div style="padding-bottom:4px">
        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:14px">
          <input type="checkbox" name="is_active" value="1" <?=(!$f||$f->is_active)?'checked':''?>>
          Active (show to users)
        </label>
      </div>
    </div>

    <!-- Instructions -->
    <div class="form-group">
      <label class="form-label">Instructions for User</label>
      <textarea name="instructions" class="form-control" rows="2" placeholder="e.g. Transfer to the account below and upload your payment receipt."><?=e($f->instructions??'')?></textarea>
    </div>

    <!-- ── Bank fields ── -->
    <div id="fields-bank" class="pm-fields">
      <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);margin:12px 0 10px;border-top:1px solid var(--bor);padding-top:12px">Bank Details</div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px" class="pm-bank-grid">
        <div class="form-group" style="margin:0">
          <label class="form-label">Bank Name</label>
          <input type="text" name="bank_name" class="form-control" value="<?=e($d['bank_name']??'')?>" placeholder="e.g. ABC Bank">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Account Name</label>
          <input type="text" name="account_name" class="form-control" value="<?=e($d['account_name']??'')?>" placeholder="Registered account holder name">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Account Number</label>
          <input type="text" name="account_number" class="form-control" value="<?=e($d['account_number']??'')?>" placeholder="e.g. 1234567890">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">IBAN <small style="color:var(--fg3)">(optional)</small></label>
          <input type="text" name="iban" class="form-control" value="<?=e($d['iban']??'')?>" placeholder="e.g. GB00ABCD12345678901234">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">SWIFT / BIC <small style="color:var(--fg3)">(optional)</small></label>
          <input type="text" name="swift" class="form-control" value="<?=e($d['swift']??'')?>" placeholder="e.g. ABCDGB2L">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Branch <small style="color:var(--fg3)">(optional)</small></label>
          <input type="text" name="branch" class="form-control" value="<?=e($d['branch']??'')?>" placeholder="e.g. London HQ">
        </div>
        <div class="form-group" style="margin:0;grid-column:1/-1">
          <label class="form-label">Reference Note <small style="color:var(--fg3)">(shown to user — e.g. "Use your User ID as reference")</small></label>
          <input type="text" name="reference_note" class="form-control" value="<?=e($d['reference_note']??'')?>" placeholder="e.g. Use your PrimeX User ID as payment reference">
        </div>
      </div>
    </div>

    <!-- ── Crypto fields ── -->
    <div id="fields-crypto" class="pm-fields" style="display:none">
      <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);margin:12px 0 10px;border-top:1px solid var(--bor);padding-top:12px">Crypto Details</div>
      <div style="display:grid;grid-template-columns:1fr 1fr 2fr;gap:14px" class="pm-crypto-grid">
        <div class="form-group" style="margin:0">
          <label class="form-label">Currency</label>
          <input type="text" name="currency" class="form-control" value="<?=e($d['currency']??'')?>" placeholder="e.g. USDT, BTC, ETH">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Network</label>
          <input type="text" name="network" class="form-control" value="<?=e($d['network']??'')?>" placeholder="e.g. TRC20, ERC20, BEP20">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Wallet Address</label>
          <input type="text" name="address" class="form-control" value="<?=e($d['address']??'')?>" placeholder="Full wallet address">
        </div>
        <div class="form-group" style="margin:0;grid-column:1/-1">
          <label class="form-label">Memo / Tag <small style="color:var(--fg3)">(optional — for XRP, XLM, etc.)</small></label>
          <input type="text" name="memo" class="form-control" value="<?=e($d['memo']??'')?>" placeholder="Leave blank if not required">
        </div>
      </div>
    </div>

    <!-- ── E-Wallet fields ── -->
    <div id="fields-ewallet" class="pm-fields" style="display:none">
      <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);margin:12px 0 10px;border-top:1px solid var(--bor);padding-top:12px">E-Wallet Details</div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px" class="pm-ew-grid">
        <div class="form-group" style="margin:0">
          <label class="form-label">Provider</label>
          <input type="text" name="provider" class="form-control" value="<?=e($d['provider']??'')?>" placeholder="e.g. PayPal, Skrill, Neteller">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Email / Account ID</label>
          <input type="email" name="ewallet_email" class="form-control" value="<?=e($d['email']??'')?>" placeholder="e.g. payments@company.com">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Phone <small style="color:var(--fg3)">(optional)</small></label>
          <input type="text" name="ewallet_phone" class="form-control" value="<?=e($d['phone']??'')?>" placeholder="+44...">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label">Additional Info</label>
          <input type="text" name="ewallet_info" class="form-control" value="<?=e($d['info']??'')?>" placeholder="Any extra details...">
        </div>
      </div>
    </div>

    <!-- ── Other fields ── -->
    <div id="fields-other" class="pm-fields" style="display:none">
      <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;color:var(--fg3);margin:12px 0 10px;border-top:1px solid var(--bor);padding-top:12px">Details</div>
      <div class="form-group">
        <label class="form-label">Information</label>
        <textarea name="other_info" class="form-control" rows="3" placeholder="Describe the payment details..."><?=e($d['info']??'')?></textarea>
      </div>
    </div>

    <div style="display:flex;gap:10px;margin-top:16px">
      <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> <?=$isEdit?'Save Changes':'Add Method'?></button>
      <a href="<?=PX_ADMIN_URL?>/payment_methods.php" class="btn btn-secondary">Cancel</a>
    </div>
  </form>
</div>

<script>
function switchFields(type) {
  document.querySelectorAll('.pm-fields').forEach(el => el.style.display = 'none');
  var el = document.getElementById('fields-' + type);
  if (el) el.style.display = '';
}
// Init on page load
switchFields(document.getElementById('pmType').value);
</script>

<?php endif; // showForm ?>

<!-- ── Methods list ── -->
<?php if($methods): ?>
<div class="tbl-wrap">
  <div class="tbl-head" style="display:flex;align-items:center;justify-content:space-between">
    <h3>Configured Methods (<?=count($methods)?>)</h3>
  </div>
  <table>
    <thead>
      <tr>
        <th style="width:40px">#</th>
        <th>Name</th>
        <th>Type</th>
        <th>Details Preview</th>
        <th>Limits</th>
        <th style="width:60px">Sort</th>
        <th>Status</th>
        <th>Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($methods as $pm):
      $d = json_decode($pm->details_json ?? '{}', true) ?: [];
    ?>
    <tr>
      <td style="color:var(--fg3)"><?=$pm->id?></td>
      <td>
        <strong><?=e($pm->name)?></strong>
        <?php if($pm->instructions):?>
        <div style="font-size:11px;color:var(--fg3);margin-top:3px"><?=e(mb_strimwidth($pm->instructions,0,80,'…'))?></div>
        <?php endif;?>
      </td>
      <td>
        <?php if($pm->type==='bank'):?><span class="badge badge-info">Bank</span>
        <?php elseif($pm->type==='crypto'):?><span class="badge badge-primary">Crypto</span>
        <?php elseif($pm->type==='ewallet'):?><span class="badge badge-green">E-Wallet</span>
        <?php else:?><span class="badge">Other</span><?php endif;?>
      </td>
      <td style="font-size:12px;color:var(--fg2)">
        <?php if($pm->type==='bank'): ?>
          <?=e($d['bank_name']??'—')?> · <?=e($d['account_number']??'—')?>
          <?php if(!empty($d['account_name'])):?><br><span style="color:var(--fg3)"><?=e($d['account_name'])?></span><?php endif;?>
        <?php elseif($pm->type==='crypto'): ?>
          <?=e($d['currency']??'—')?> (<?=e($d['network']??'—')?>)<br>
          <span style="font-family:monospace;font-size:11px;color:var(--fg3)"><?=e(mb_strimwidth($d['address']??'—',0,28,'…'))?></span>
        <?php elseif($pm->type==='ewallet'): ?>
          <?=e($d['provider']??'—')?> — <?=e($d['email']??$d['phone']??'—')?>
        <?php else: ?>
          <?=e(mb_strimwidth($d['info']??'—',0,60,'…'))?>
        <?php endif;?>
      </td>
      <td style="font-size:12px;color:var(--fg3)">
        <?php $mn=(float)$pm->min_amount; $mx=(float)$pm->max_amount; ?>
        <?=$mn>0?money($mn):'Any'?> — <?=$mx>0?money($mx):'Any'?>
      </td>
      <td style="text-align:center;color:var(--fg3)"><?=$pm->sort_order?></td>
      <td>
        <?php if($pm->is_active):?>
          <span class="badge badge-green">Active</span>
        <?php else:?>
          <span class="badge" style="color:var(--fg3)">Inactive</span>
        <?php endif;?>
      </td>
      <td>
        <div style="display:flex;gap:6px;flex-wrap:wrap">
          <a href="?edit=<?=$pm->id?>" class="btn btn-sm btn-secondary"><i class="fa fa-pen"></i></a>
          <form method="POST" style="display:inline">
            <?=px_csrf_field()?>
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="pm_id" value="<?=$pm->id?>">
            <button class="btn btn-sm <?=$pm->is_active?'btn-warning':'btn-success'?>" title="<?=$pm->is_active?'Deactivate':'Activate'?>">
              <i class="fa fa-<?=$pm->is_active?'eye-slash':'eye'?>"></i>
            </button>
          </form>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete method \'<?=e(addslashes($pm->name))?>\'? This cannot be undone.')">
            <?=px_csrf_field()?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="pm_id" value="<?=$pm->id?>">
            <button class="btn btn-sm btn-danger"><i class="fa fa-trash"></i></button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach;?>
    </tbody>
  </table>
</div>
<?php else: ?>
<div class="card" style="text-align:center;padding:40px;color:var(--fg3)">
  <i class="fa fa-credit-card" style="font-size:32px;margin-bottom:12px;opacity:.4"></i>
  <p>No payment methods configured yet.</p>
  <a href="?add=1" class="btn btn-primary" style="margin-top:8px"><i class="fa fa-plus"></i> Add First Method</a>
</div>
<?php endif; ?>

<style>
@media(max-width:900px){.pm-row1,.pm-row2{grid-template-columns:1fr!important}.pm-bank-grid,.pm-crypto-grid,.pm-ew-grid{grid-template-columns:1fr!important}}
</style>
<?php include __DIR__.'/_layout_end.php'; ?>
