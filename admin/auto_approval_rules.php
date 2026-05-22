<?php
/**
 * Admin — Deposit Auto-Approval Rules
 * Define conditions under which deposits are automatically approved
 * without manual admin review.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if (in_array($act, ['save','save_new'])) {
        $rid = (int)($_POST['rid'] ?? 0);
        $d = [
            'label'        => trim($_POST['label'] ?? ''),
            'method'       => trim($_POST['method'] ?? ''),
            'min_amount'   => max(0, (float)($_POST['min_amount'] ?? 0)),
            'max_amount'   => max(0, (float)($_POST['max_amount'] ?? 99999)),
            'kyc_required' => isset($_POST['kyc_required']) ? 1 : 0,
            'min_deposits' => max(0, (int)($_POST['min_deposits'] ?? 0)),
            'is_active'    => isset($_POST['is_active']) ? 1 : 0,
            'sort_order'   => (int)($_POST['sort_order'] ?? 0),
        ];
        if (!$d['label']) { $msg = 'Label is required.'; $msgType = 'danger'; goto skip; }
        if ($rid) {
            $cols = implode('=?,', array_keys($d)).'=?';
            dbAffect("UPDATE crm_auto_approval_rules SET $cols WHERE id=?", array_merge(array_values($d),[$rid]));
            $msg = 'Rule updated.'; $msgType = 'success';
        } else {
            dbExec("INSERT INTO crm_auto_approval_rules (".implode(',',array_keys($d)).") VALUES (".implode(',',array_fill(0,count($d),'?')).")", array_values($d));
            $msg = 'Rule created.'; $msgType = 'success';
        }
        skip:;

    } elseif ($act === 'delete') {
        dbAffect("DELETE FROM crm_auto_approval_rules WHERE id=?", [(int)($_POST['rid']??0)]);
        $msg = 'Rule deleted.'; $msgType = 'warning';

    } elseif ($act === 'toggle') {
        dbAffect("UPDATE crm_auto_approval_rules SET is_active=1-is_active WHERE id=?", [(int)($_POST['rid']??0)]);
        header("Location: auto_approval_rules"); exit;

    } elseif ($act === 'run_pending') {
        // Apply rules to all currently pending deposits
        if (isDemoMode()) { $msg = 'Disabled in demo mode.'; $msgType = 'warning'; goto skip2; }
        $rules   = dbRows("SELECT * FROM crm_auto_approval_rules WHERE is_active=1 ORDER BY sort_order, id");
        $pending = dbRows("SELECT d.*, c.kyc_status, c.status AS client_status,
                                  (SELECT COUNT(*) FROM crm_deposits dp WHERE dp.client_id=d.client_id AND dp.status='approved') AS prev_deps
                           FROM crm_deposits d
                           JOIN crm_clients c ON c.id=d.client_id
                           WHERE d.status='pending'
                           ORDER BY d.created_at ASC
                           LIMIT 500");
        $approved = $skipped = 0;
        foreach ($pending as $dep) {
            $matched = _matchAutoApprovalRules($dep, $rules);
            if ($matched) {
                // Auto-approve via MT5 API
                $res = apiPost('/api/balance/deposit', [
                    'login'   => (int)$dep->mt5_login,
                    'amount'  => (float)$dep->amount,
                    'comment' => 'Auto-approved deposit #'.$dep->id.' via rule: '.$matched->label,
                ]);
                if (!empty($res['success'])) {
                    dbAffect("UPDATE crm_deposits SET status='approved', processed_by=0, processed_at=NOW(), auto_approved=1, deal_id=? WHERE id=?",
                        [$res['dealId'] ?? 0, $dep->id]);
                    notify('client', $dep->client_id, 'Deposit Approved',
                        'Your deposit of '.money($dep->amount).' has been automatically approved.');
                    fireEventNotification('deposit_approved', ['client_id'=>$dep->client_id,'amount'=>$dep->amount,'method'=>$dep->method]);
                    $approved++;
                } else { $skipped++; }
            }
        }
        $msg = "Auto-approval run complete: $approved approved, $skipped skipped/failed."; $msgType = 'success';
        skip2:;
    }
}

// _matchAutoApprovalRules() is defined in config.php and shared with client/deposit.php

$rules   = dbRows("SELECT * FROM crm_auto_approval_rules ORDER BY sort_order, id");
$editing = isset($_GET['edit']) ? dbRow("SELECT * FROM crm_auto_approval_rules WHERE id=?", [(int)$_GET['edit']]) : null;

// Stats
$pendingCount   = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE status='pending'");
$autoApproved   = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE auto_approved=1");
$todayApproved  = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE auto_approved=1 AND DATE(processed_at)=CURDATE()");

// Methods for dropdown
$methods = dbRows("SELECT DISTINCT method FROM crm_deposits WHERE method IS NOT NULL AND method!='' ORDER BY method");

$pageTitle = 'Auto-Approval Rules'; $pageSection = 'auto_approval_rules';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-circle-check"></i>Deposit Auto-Approval Rules</h1>
    <div style="font-size:13px;color:var(--fg2)">Automatically approve deposits that match defined conditions</div>
  </div>
  <div style="display:flex;gap:8px">
    <?php if(!isDemoMode()): ?>
    <form method="post" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="run_pending">
      <button type="submit" class="btn btn-outline"
              onclick="return confirm('Run auto-approval rules against all <?= $pendingCount ?> pending deposits?')">
        <i class="fa-solid fa-play"></i> Run Now (<?= $pendingCount ?> pending)
      </button>
    </form>
    <?php endif; ?>
    <button onclick="document.getElementById('rule-form').style.display=document.getElementById('rule-form').style.display==='none'?'':'none'"
            class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add Rule</button>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:18px">
  <div class="stat-card orange"><div class="val"><?= number_format($pendingCount) ?></div><div class="lbl">Pending Deposits</div></div>
  <div class="stat-card"><div class="val"><?= count($rules) ?></div><div class="lbl">Active Rules</div></div>
  <div class="stat-card green"><div class="val"><?= number_format($todayApproved) ?></div><div class="lbl">Auto-Approved Today</div></div>
  <div class="stat-card blue"><div class="val"><?= number_format($autoApproved) ?></div><div class="lbl">Total Auto-Approved</div></div>
</div>

<!-- Add/Edit Form -->
<div id="rule-form" style="<?= $editing ? '' : 'display:none' ?>">
<div class="card" style="margin-bottom:18px">
  <div class="card-header"><h2><?= $editing ? '<i class="fa-solid fa-pen"></i> Edit Rule: '.e($editing->label) : '<i class="fa-solid fa-plus"></i> New Auto-Approval Rule' ?></h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="rid" value="<?= $editing ? (int)$editing->id : 0 ?>">
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px">
      <div class="form-group">
        <label class="form-label">Rule Label *</label>
        <input type="text" name="label" class="form-control" required maxlength="100"
               value="<?= e($editing->label ?? '') ?>" placeholder="e.g. KYC-verified small deposits">
      </div>
      <div class="form-group">
        <label class="form-label">Payment Method <small style="color:var(--fg2)">(empty = any)</small></label>
        <select name="method" class="form-control">
          <option value="">Any method</option>
          <?php foreach($methods as $m): ?>
          <option value="<?= e($m->method) ?>" <?= ($editing->method??'')===$m->method?'selected':'' ?>><?= e($m->method) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Sort Order</label>
        <input type="number" name="sort_order" class="form-control" value="<?= $editing->sort_order ?? 0 ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Min Amount (USD)</label>
        <input type="number" name="min_amount" class="form-control" min="0" step="0.01"
               value="<?= $editing->min_amount ?? 0 ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Max Amount (USD)</label>
        <input type="number" name="max_amount" class="form-control" min="0" step="0.01"
               value="<?= $editing->max_amount ?? 99999 ?>">
        <small style="color:var(--fg2)">Set high (e.g. 99999) for no upper limit</small>
      </div>
      <div class="form-group">
        <label class="form-label">Min Previous Approved Deposits</label>
        <input type="number" name="min_deposits" class="form-control" min="0"
               value="<?= $editing->min_deposits ?? 0 ?>">
        <small style="color:var(--fg2)">0 = allow first-time deposits too</small>
      </div>
    </div>
    <div style="display:flex;gap:20px;margin-bottom:14px">
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px">
        <input type="checkbox" name="kyc_required" <?= ($editing ? (int)$editing->kyc_required : 1) ? 'checked' : '' ?>>
        KYC must be approved
      </label>
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-size:13px">
        <input type="checkbox" name="is_active" <?= ($editing ? (int)$editing->is_active : 1) ? 'checked' : '' ?>>
        Rule is active
      </label>
    </div>
    <div style="background:rgba(245,158,11,.08);border:1px solid rgba(245,158,11,.25);border-radius:8px;padding:10px 14px;font-size:12.5px;color:var(--fg2);margin-bottom:14px">
      <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b"></i>
      <strong>Security note:</strong> Auto-approved deposits bypass manual review. Only set up rules for trusted, verified payment methods with appropriate KYC requirements.
    </div>
    <div style="display:flex;gap:10px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> <?= $editing ? 'Save Changes' : 'Create Rule' ?></button>
      <a href="auto_approval_rules" class="btn btn-outline">Cancel</a>
    </div>
  </form>
</div>
</div>

<!-- Rules List -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list-check"></i>Rules (<?= count($rules) ?>)</h2></div>
  <?php if(!$rules): ?>
  <div class="empty"><i class="fa-solid fa-circle-check"></i><p>No auto-approval rules defined yet. All deposits require manual review.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr>
    <th>#</th>
    <th>Label</th>
    <th>Method</th>
    <th>Amount Range</th>
    <th>KYC Required</th>
    <th>Min Prev Deposits</th>
    <th>Status</th>
    <th>Actions</th>
  </tr></thead>
  <tbody>
  <?php foreach($rules as $r): ?>
  <tr style="<?= !$r->is_active?'opacity:.5':'' ?>">
    <td style="color:var(--fg2);font-size:11.5px"><?= $r->sort_order ?></td>
    <td style="font-weight:700"><?= e($r->label) ?></td>
    <td><?= $r->method ? '<span style="background:var(--inp);padding:2px 8px;border-radius:5px;font-size:11.5px">'.e($r->method).'</span>' : '<span style="color:var(--fg2);font-size:11.5px">Any</span>' ?></td>
    <td style="font-size:12px"><?= money($r->min_amount) ?> – <?= (float)$r->max_amount >= 99999 ? '∞' : money($r->max_amount) ?></td>
    <td><?= $r->kyc_required ? '<i class="fa-solid fa-check-circle" style="color:#10b981"></i> Required' : '<i class="fa-solid fa-xmark-circle" style="color:#f59e0b"></i> Not required' ?></td>
    <td style="text-align:center"><?= $r->min_deposits > 0 ? $r->min_deposits.'+' : '<span style="color:var(--fg2)">Any</span>' ?></td>
    <td>
      <form method="post" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="rid" value="<?= $r->id ?>">
        <button type="submit" class="btn btn-xs <?= $r->is_active?'btn-success':'btn-outline' ?>" style="font-size:11px">
          <?= $r->is_active ? '<i class="fa-solid fa-check"></i> Active' : 'Inactive' ?>
        </button>
      </form>
    </td>
    <td>
      <div style="display:flex;gap:6px">
        <a href="?edit=<?= $r->id ?>" onclick="document.getElementById('rule-form').style.display=''" class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></a>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete this rule?')">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="rid" value="<?= $r->id ?>">
          <button class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-trash"></i></button>
        </form>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<!-- Auto-approval history -->
<?php
$autoHistory = dbRows(
    "SELECT d.id, d.amount, d.method, d.processed_at, c.first_name, c.last_name, c.id AS client_id
     FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id
     WHERE d.auto_approved=1 ORDER BY d.processed_at DESC LIMIT 20"
);
?>
<?php if($autoHistory): ?>
<div class="card" style="margin-top:16px">
  <div class="card-header"><h2><i class="fa-solid fa-clock-rotate-left"></i>Recent Auto-Approved Deposits</h2></div>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Client</th><th>Amount</th><th>Method</th><th>Approved At</th></tr></thead>
  <tbody>
  <?php foreach($autoHistory as $d): ?>
  <tr>
    <td><a href="client_view.php?id=<?= $d->client_id ?>" style="color:var(--acc)"><?= e($d->first_name.' '.$d->last_name) ?></a></td>
    <td style="font-weight:700;color:#10b981"><?= money($d->amount) ?></td>
    <td style="font-size:12px"><?= e($d->method ?? '—') ?></td>
    <td style="font-size:11.5px;color:var(--fg2)"><?= $d->processed_at ? date('d M Y H:i', strtotime($d->processed_at)) : '—' ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
