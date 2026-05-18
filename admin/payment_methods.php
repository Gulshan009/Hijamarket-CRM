<?php
/**
 * Admin — Payment Methods
 * Manages deposit/withdrawal payment methods with full configuration:
 * name, type, instructions, min/max amounts, enabled/disabled, logo upload.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='add' || $act==='edit') {
        $id   = (int)($_POST['pm_id']??0);
        $name = trim($_POST['name']??'');
        $type = $_POST['type']??'both';  // deposit | withdrawal | both
        $currency = trim($_POST['currency']??'USD');
        $min  = max(0,(float)($_POST['min_amount']??0));
        $max  = max(0,(float)($_POST['max_amount']??0));
        $fee_pct   = max(0,min(100,(float)($_POST['fee_pct']??0)));
        $fee_fixed = max(0,(float)($_POST['fee_fixed']??0));
        $instructions = trim($_POST['instructions']??'');
        $wallet_address = trim($_POST['wallet_address']??'');
        $bank_details   = trim($_POST['bank_details']??'');
        $enabled = isset($_POST['enabled'])?1:0;
        $sort_order = max(0,(int)($_POST['sort_order']??0));

        // Logo upload
        $logoFile = trim($_POST['existing_logo']??'');
        if (!empty($_FILES['logo']['name'])) {
            $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext,['png','jpg','jpeg','svg','webp'])) {
                $dir = __DIR__.'/../uploads/payment_logos/';
                if (!is_dir($dir)) @mkdir($dir,0755,true);
                $logoFile = 'pm_'.uniqid().'.'.$ext;
                move_uploaded_file($_FILES['logo']['tmp_name'], $dir.$logoFile);
            }
        }

        if (!$name) { $msg='Method name required.'; $msgType='danger'; }
        else {
            if ($act==='add' || $id===0) {
                $id = dbExec("INSERT INTO crm_payment_methods (name,type,currency,min_amount,max_amount,fee_pct,fee_fixed,instructions,wallet_address,bank_details,logo,enabled,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)",
                    [$name,$type,$currency,$min,$max,$fee_pct,$fee_fixed,$instructions,$wallet_address,$bank_details,$logoFile,$enabled,$sort_order]);
                audit($admin->id,$admin->name,'add_payment_method','payment_method',$id,"Added: $name");
                $msg="Payment method '$name' added."; $msgType='success';
            } else {
                dbAffect("UPDATE crm_payment_methods SET name=?,type=?,currency=?,min_amount=?,max_amount=?,fee_pct=?,fee_fixed=?,instructions=?,wallet_address=?,bank_details=?,logo=?,enabled=?,sort_order=? WHERE id=?",
                    [$name,$type,$currency,$min,$max,$fee_pct,$fee_fixed,$instructions,$wallet_address,$bank_details,$logoFile,$enabled,$sort_order,$id]);
                audit($admin->id,$admin->name,'edit_payment_method','payment_method',$id,"Edited: $name");
                $msg="Payment method '$name' updated."; $msgType='success';
            }
        }
    } elseif ($act==='toggle') {
        $id = (int)($_POST['pm_id']??0);
        dbAffect("UPDATE crm_payment_methods SET enabled=1-enabled WHERE id=?",[$id]);
        $msg='Method status toggled.'; $msgType='success';
    } elseif ($act==='delete') {
        $id = (int)($_POST['pm_id']??0);
        $pm = dbRow("SELECT name FROM crm_payment_methods WHERE id=?",[$id]);
        dbAffect("DELETE FROM crm_payment_methods WHERE id=?",[$id]);
        audit($admin->id,$admin->name,'delete_payment_method','payment_method',$id,"Deleted: ".($pm->name??''));
        $msg='Payment method deleted.'; $msgType='success';
    }
}

// Load edit target
$editPm = null;
if (isset($_GET['edit'])) {
    $editPm = dbRow("SELECT * FROM crm_payment_methods WHERE id=?",[(int)$_GET['edit']]);
}

$methods = dbRows("SELECT * FROM crm_payment_methods ORDER BY sort_order ASC, id ASC");

// Stats
$totalDep = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='approved'");
$methodStats    = dbRows("SELECT method, COUNT(*) AS cnt, SUM(amount) AS total FROM crm_deposits WHERE status='approved' GROUP BY method ORDER BY cnt DESC");
$methodStatsWit = dbRows("SELECT method, COUNT(*) AS cnt, SUM(amount) AS total FROM crm_withdrawals WHERE status='approved' GROUP BY method ORDER BY cnt DESC");

$pageTitle='Payment Methods'; $pageSection='payment_methods';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-credit-card"></i>Payment Methods</h1>
    <div class="breadcrumb">Configure deposit & withdrawal payment channels</div></div>
  <button class="btn btn-primary" onclick="openModal('addModal')"><i class="fa-solid fa-plus"></i> Add Method</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Usage Stats -->
<?php if($methodStats || $methodStatsWit): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i>Volume by Method</h2></div>
  <div style="padding:12px 16px" class="grid-form-2" >
    <?php if($methodStats): ?>
    <div>
      <div style="font-size:11px;font-weight:700;color:var(--green);text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px"><i class="fa-solid fa-download"></i> Deposits (Approved)</div>
      <div style="display:flex;flex-wrap:wrap;gap:10px">
        <?php foreach($methodStats as $ms): ?>
        <div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:10px 16px;min-width:130px">
          <div style="font-weight:600;margin-bottom:4px;font-size:13px"><?= e($ms->method) ?></div>
          <div style="font-size:18px;color:var(--green)"><?= money($ms->total??0) ?></div>
          <div style="font-size:11px;color:var(--muted)"><?= $ms->cnt ?> deposits</div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php if($methodStatsWit): ?>
    <div>
      <div style="font-size:11px;font-weight:700;color:var(--orange,#f59e0b);text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px"><i class="fa-solid fa-upload"></i> Withdrawals (Approved)</div>
      <div style="display:flex;flex-wrap:wrap;gap:10px">
        <?php foreach($methodStatsWit as $ms): ?>
        <div style="background:var(--glass);border:1px solid var(--bor);border-radius:8px;padding:10px 16px;min-width:130px">
          <div style="font-weight:600;margin-bottom:4px;font-size:13px"><?= e($ms->method) ?></div>
          <div style="font-size:18px;color:#f59e0b"><?= money($ms->total??0) ?></div>
          <div style="font-size:11px;color:var(--muted)"><?= $ms->cnt ?> withdrawals</div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<!-- Methods Table -->
<div class="card">
  <div class="card-header"><h2>All Payment Methods (<?= count($methods) ?>)</h2></div>
  <?php if(!$methods): ?>
    <div class="empty"><i class="fa-solid fa-credit-card"></i><p>No payment methods configured yet. Add one above.</p></div>
  <?php else: ?>
  <table class="data-table">
    <thead><tr><th>Order</th><th>Logo</th><th>Name</th><th>Type</th><th>Currency</th><th>Min / Max</th><th>Fee</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($methods as $pm): ?>
    <tr>
      <td style="color:var(--muted)"><?= $pm->sort_order ?></td>
      <td>
        <?php if($pm->logo): ?>
          <img src="/uploads/payment_logos/<?= e($pm->logo) ?>" style="height:28px;max-width:60px;object-fit:contain" alt="">
        <?php else: ?>
          <i class="fa-solid fa-credit-card" style="color:var(--muted)"></i>
        <?php endif; ?>
      </td>
      <td><strong><?= e($pm->name) ?></strong>
        <?php if($pm->wallet_address): ?><div style="font-size:11px;color:var(--muted);font-family:monospace;max-width:160px;overflow:hidden;text-overflow:ellipsis"><?= e($pm->wallet_address) ?></div><?php endif; ?>
      </td>
      <td><span class="badge <?= $pm->type==='deposit'?'badge-green':($pm->type==='withdrawal'?'badge-orange':'badge-info') ?>">
        <?= ucfirst($pm->type) ?></span></td>
      <td><?= e($pm->currency) ?></td>
      <td style="font-size:12px"><?= money($pm->min_amount,0) ?> – <?= $pm->max_amount>0?money($pm->max_amount,0):'∞' ?></td>
      <td style="font-size:12px">
        <?php if($pm->fee_pct>0&&$pm->fee_fixed>0): ?><?= $pm->fee_pct ?>% + $<?= $pm->fee_fixed ?>
        <?php elseif($pm->fee_pct>0): ?><?= $pm->fee_pct ?>%
        <?php elseif($pm->fee_fixed>0): ?>$<?= $pm->fee_fixed ?>
        <?php else: ?>Free<?php endif; ?>
      </td>
      <td>
        <form method="post" style="display:inline">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="toggle">
          <input type="hidden" name="pm_id" value="<?= $pm->id ?>">
          <button type="submit" class="badge <?= $pm->enabled?'badge-green':'badge-red' ?>" style="border:none;cursor:pointer">
            <?= $pm->enabled?'Enabled':'Disabled' ?>
          </button>
        </form>
      </td>
      <td style="display:flex;gap:6px">
        <a href="?edit=<?= $pm->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></a>
        <form method="post" onsubmit="return confirm('Delete this payment method?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="pm_id" value="<?= $pm->id ?>">
          <button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>

<!-- Add/Edit Modal -->
<?php $edit = $editPm; ?>
<div class="modal-overlay <?= $edit?'open':'' ?>" id="addModal">
  <div class="modal" style="max-width:680px">
    <div class="modal-header">
      <h3><?= $edit?'Edit Payment Method':'Add Payment Method' ?></h3>
      <button class="modal-close">×</button>
    </div>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $edit?'edit':'add' ?>">
      <?php if($edit): ?><input type="hidden" name="pm_id" value="<?= $edit->id ?>"><input type="hidden" name="existing_logo" value="<?= e($edit->logo??'') ?>"><?php endif; ?>

      <div class="modal-body">
        <div class="grid-form-2">
          <div class="form-group">
            <label>Method Name *</label>
            <input type="text" name="name" class="form-control" required value="<?= e($edit->name??'') ?>" placeholder="e.g. Wire Transfer, USDT TRC20…">
          </div>
          <div class="form-group">
            <label>Type *</label>
            <select name="type" class="form-control">
              <?php foreach(['deposit'=>'Deposit Only','withdrawal'=>'Withdrawal Only','both'=>'Both Deposit & Withdrawal'] as $v=>$l): ?>
                <option value="<?= $v ?>" <?= ($edit->type??'both')===$v?'selected':'' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Currency</label>
            <input type="text" name="currency" class="form-control" value="<?= e($edit->currency??'USD') ?>" placeholder="USD, USDT, BTC…">
          </div>
          <div class="form-group">
            <label>Sort Order</label>
            <input type="number" name="sort_order" class="form-control" min="0" value="<?= (int)($edit->sort_order??0) ?>">
          </div>
          <div class="form-group">
            <label>Min Amount</label>
            <input type="number" name="min_amount" class="form-control" min="0" step="0.01" value="<?= $edit->min_amount??0 ?>">
          </div>
          <div class="form-group">
            <label>Max Amount (0 = unlimited)</label>
            <input type="number" name="max_amount" class="form-control" min="0" step="0.01" value="<?= $edit->max_amount??0 ?>">
          </div>
          <div class="form-group">
            <label>Fee % (e.g. 2 for 2%)</label>
            <input type="number" name="fee_pct" class="form-control" min="0" max="100" step="0.01" value="<?= $edit->fee_pct??0 ?>">
          </div>
          <div class="form-group">
            <label>Fixed Fee ($)</label>
            <input type="number" name="fee_fixed" class="form-control" min="0" step="0.01" value="<?= $edit->fee_fixed??0 ?>">
          </div>
        </div>

        <div class="form-group">
          <label>Wallet / Account Address</label>
          <input type="text" name="wallet_address" class="form-control" value="<?= e($edit->wallet_address??'') ?>" placeholder="Crypto address, bank account, etc.">
        </div>
        <div class="form-group">
          <label>Bank / Payment Details</label>
          <textarea name="bank_details" class="form-control" rows="3" placeholder="Bank name, SWIFT, routing number, etc."><?= e($edit->bank_details??'') ?></textarea>
        </div>
        <div class="form-group">
          <label>Instructions shown to client</label>
          <textarea name="instructions" class="form-control" rows="4" placeholder="Step-by-step instructions for the client..."><?= e($edit->instructions??'') ?></textarea>
        </div>
        <div style="display:flex;gap:20px;align-items:center">
          <div class="form-group" style="flex:1;margin-bottom:0">
            <label>Logo / Icon Image</label>
            <input type="file" name="logo" class="form-control" accept="image/*">
            <?php if(!empty($edit->logo)): ?>
              <div style="margin-top:6px"><img src="/uploads/payment_logos/<?= e($edit->logo) ?>" style="height:36px;object-fit:contain"> <small style="color:var(--muted)">Current logo</small></div>
            <?php endif; ?>
          </div>
          <div class="form-group" style="margin-bottom:0">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
              <input type="checkbox" name="enabled" value="1" <?= ($edit->enabled??1)?'checked':'' ?>> Enabled
            </label>
          </div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> <?= $edit?'Save Changes':'Add Method' ?></button>
      </div>
    </form>
  </div>
</div>

<?php if(!$edit): ?>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
document.addEventListener('DOMContentLoaded',function(){
  <?php if($msg && $msgType==='success'): ?>
  // auto-close modal on success
  <?php endif; ?>
});
</script>
<?php else: ?>
<script>document.addEventListener('DOMContentLoaded',function(){document.getElementById('addModal').classList.add('open');});</script>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
