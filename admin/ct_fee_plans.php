<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../services/ct_service.php';
$admin = require_admin('ct_fee_plans');
ct_ensureTables();

// Ensure fee-plan columns exist on ct_service_plans
$extraCols = [
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS master_profile_id INT UNSIGNED DEFAULT NULL COMMENT 'NULL = global plan'",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS profit_fee_pct DECIMAL(5,2) DEFAULT 0.00",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS management_fee_pct DECIMAL(5,2) DEFAULT 0.00",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS management_fee_basis ENUM('balance','equity') DEFAULT 'balance'",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS management_fee_period ENUM('annual','period') DEFAULT 'annual'",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS performance_fee_method ENUM('sum_pnl','realized_only','realized_plus_float_loss') DEFAULT 'sum_pnl'",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS trade_fee_per_lot DECIMAL(10,4) DEFAULT 0.0000",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS trade_fee_consider_loss TINYINT(1) DEFAULT 0",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS trade_fee_instruments VARCHAR(500) DEFAULT NULL",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS joining_fee DECIMAL(10,2) DEFAULT 0.00",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS fee_period ENUM('daily','weekly','monthly') DEFAULT 'monthly'",
    "ALTER TABLE ct_service_plans ADD COLUMN IF NOT EXISTS is_default TINYINT(1) DEFAULT 0",
];
foreach ($extraCols as $sql) { try { dbExec($sql); } catch (\Throwable $e) { /* column may exist */ } }

// Ensure ct_fee_records table exists
try {
    dbExec("CREATE TABLE IF NOT EXISTS ct_fee_records (
        id                 BIGINT UNSIGNED  PRIMARY KEY AUTO_INCREMENT,
        subscription_id    INT UNSIGNED     DEFAULT NULL,
        master_profile_id  INT UNSIGNED     NOT NULL,
        client_id          INT UNSIGNED     NOT NULL,
        fee_type           ENUM('performance','profit','management','trade','joining','subscription') NOT NULL,
        amount             DECIMAL(12,4)    NOT NULL DEFAULT 0.0000,
        period_start       DATE             DEFAULT NULL,
        period_end         DATE             DEFAULT NULL,
        hwm_before         DECIMAL(14,4)    DEFAULT NULL,
        hwm_after          DECIMAL(14,4)    DEFAULT NULL,
        investor_pnl       DECIMAL(14,4)    DEFAULT NULL,
        status             ENUM('pending','collected','failed') DEFAULT 'pending',
        collected_at       DATETIME         DEFAULT NULL,
        notes              VARCHAR(500)     DEFAULT NULL,
        created_at         DATETIME         DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_sub  (subscription_id),
        INDEX idx_cli  (client_id),
        INDEX idx_mst  (master_profile_id),
        INDEX idx_stat (status)
    )");
} catch (\Throwable $e) {}

$msg = $msgType = '';
$activeTab = $_GET['tab'] ?? 'plans';

// ── AJAX handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    $act = $_POST['action'] ?? '';

    if ($act === 'toggle_active') {
        $id  = (int)$_POST['id'];
        $cur = (int)dbVal("SELECT is_active FROM ct_service_plans WHERE id=?", [$id]);
        $new = $cur ? 0 : 1;
        dbAffect("UPDATE ct_service_plans SET is_active=? WHERE id=?", [$new, $id]);
        audit($admin->id, $admin->name, 'ct_fee_plan_toggle', 'ct_fee_plan', $id, "Set is_active=$new");
        echo json_encode(['ok'=>true, 'is_active'=>$new]);
        exit;
    }

    if ($act === 'toggle_default') {
        $id  = (int)$_POST['id'];
        $cur = (int)dbVal("SELECT is_default FROM ct_service_plans WHERE id=?", [$id]);
        $new = $cur ? 0 : 1;
        if ($new) {
            // only one global default at a time (per master or globally)
            $mpId = dbVal("SELECT master_profile_id FROM ct_service_plans WHERE id=?", [$id]);
            if ($mpId === null) {
                dbAffect("UPDATE ct_service_plans SET is_default=0 WHERE master_profile_id IS NULL");
            } else {
                dbAffect("UPDATE ct_service_plans SET is_default=0 WHERE master_profile_id=?", [(int)$mpId]);
            }
        }
        dbAffect("UPDATE ct_service_plans SET is_default=? WHERE id=?", [$new, $id]);
        echo json_encode(['ok'=>true, 'is_default'=>$new]);
        exit;
    }

    if ($act === 'delete') {
        $id  = (int)$_POST['id'];
        $cnt = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE plan_id=? OR fee_plan_id=?", [$id, $id]);
        if ($cnt > 0) { echo json_encode(['ok'=>false,'msg'=>"Cannot delete — $cnt subscriptions use this plan"]); exit; }
        dbAffect("DELETE FROM ct_service_plans WHERE id=?", [$id]);
        audit($admin->id, $admin->name, 'ct_fee_plan_delete', 'ct_fee_plan', $id, 'Deleted fee plan');
        echo json_encode(['ok'=>true]);
        exit;
    }

    if ($act === 'mark_fee_collected') {
        $fid = (int)$_POST['fee_id'];
        dbAffect("UPDATE ct_fee_records SET status='collected', collected_at=NOW() WHERE id=? AND status='pending'", [$fid]);
        audit($admin->id, $admin->name, 'ct_fee_collected', 'ct_fee_record', $fid, 'Marked fee collected');
        echo json_encode(['ok'=>true]);
        exit;
    }

    if ($act === 'mark_fee_failed') {
        $fid = (int)$_POST['fee_id'];
        dbAffect("UPDATE ct_fee_records SET status='failed' WHERE id=? AND status='pending'", [$fid]);
        echo json_encode(['ok'=>true]);
        exit;
    }

    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

// ── Form submissions ───────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax'])) {
    if (!csrf_check()) { $msg='CSRF error'; $msgType='danger'; goto RENDER; }
    $act = $_POST['form_action'] ?? '';

    if (in_array($act, ['create','edit'])) {
        $mpId = (int)($_POST['master_profile_id'] ?? 0);
        $d = [
            'master_profile_id'         => $mpId > 0 ? $mpId : null,
            'plan_name'                 => trim($_POST['plan_name'] ?? ''),
            'description'               => trim($_POST['description'] ?? ''),
            // Subscription Fee
            'monthly_fee'               => max(0, (float)($_POST['monthly_fee'] ?? 0)),
            'fee_period'                => in_array($_POST['fee_period']??'',['daily','weekly','monthly']) ? $_POST['fee_period'] : 'monthly',
            // Performance Fee
            'perf_fee_pct'              => max(0, min(100, (float)($_POST['perf_fee_pct'] ?? 0))),
            'performance_fee_method'    => in_array($_POST['performance_fee_method']??'',['sum_pnl','realized_only','realized_plus_float_loss']) ? $_POST['performance_fee_method'] : 'sum_pnl',
            // Profit Fee
            'profit_fee_pct'            => max(0, min(100, (float)($_POST['profit_fee_pct'] ?? 0))),
            // Management Fee
            'management_fee_pct'        => max(0, min(100, (float)($_POST['management_fee_pct'] ?? 0))),
            'management_fee_basis'      => in_array($_POST['management_fee_basis']??'',['balance','equity']) ? $_POST['management_fee_basis'] : 'balance',
            'management_fee_period'     => in_array($_POST['management_fee_period']??'',['annual','period']) ? $_POST['management_fee_period'] : 'annual',
            // Trade Fee
            'trade_fee_per_lot'         => max(0, (float)($_POST['trade_fee_per_lot'] ?? 0)),
            'trade_fee_consider_loss'   => !empty($_POST['trade_fee_consider_loss']) ? 1 : 0,
            'trade_fee_instruments'     => trim($_POST['trade_fee_instruments'] ?? '') ?: null,
            // Joining Fee
            'joining_fee'               => max(0, (float)($_POST['joining_fee'] ?? 0)),
            // Copy settings
            'copy_mode'                 => in_array($_POST['copy_mode']??'',['ratio','fixed','equity']) ? $_POST['copy_mode'] : 'ratio',
            'lot_multiplier'            => max(0.01, (float)($_POST['lot_multiplier'] ?? 1)),
            'min_lots'                  => max(0.01, (float)($_POST['min_lots'] ?? 0.01)),
            'max_lots'                  => max(0, (float)($_POST['max_lots'] ?? 0)),
            'copy_sltp'                 => !empty($_POST['copy_sltp']) ? 1 : 0,
            'copy_pending'              => !empty($_POST['copy_pending']) ? 1 : 0,
            'equity_stop_pct'           => max(0, min(100, (float)($_POST['equity_stop_pct'] ?? 0))),
            'is_default'                => !empty($_POST['is_default']) ? 1 : 0,
            'is_active'                 => !empty($_POST['is_active']) ? 1 : 0,
            'sort_order'                => (int)($_POST['sort_order'] ?? 0),
        ];
        if (!$d['plan_name']) { $msg='Plan name is required.'; $msgType='danger'; goto RENDER; }

        if ($act === 'create') {
            $cols = implode(',', array_keys($d));
            $phds = implode(',', array_fill(0, count($d), '?'));
            $newId = dbExec("INSERT INTO ct_service_plans ($cols) VALUES ($phds)", array_values($d));
            if ($d['is_default'] && $newId) {
                if ($d['master_profile_id']) {
                    dbAffect("UPDATE ct_service_plans SET is_default=0 WHERE id!=? AND master_profile_id=?", [$newId, $d['master_profile_id']]);
                } else {
                    dbAffect("UPDATE ct_service_plans SET is_default=0 WHERE id!=? AND master_profile_id IS NULL", [$newId]);
                }
            }
            audit($admin->id, $admin->name, 'ct_fee_plan_create', 'ct_fee_plan', $newId, "Created: {$d['plan_name']}");
            $msg = 'Fee plan created.'; $msgType = 'success';
        } elseif ($act === 'edit') {
            $editId = (int)($_POST['edit_id'] ?? 0);
            $sets = implode(',', array_map(fn($k) => "$k=?", array_keys($d)));
            dbAffect("UPDATE ct_service_plans SET $sets WHERE id=?", [...array_values($d), $editId]);
            if ($d['is_default']) {
                if ($d['master_profile_id']) {
                    dbAffect("UPDATE ct_service_plans SET is_default=0 WHERE id!=? AND master_profile_id=?", [$editId, $d['master_profile_id']]);
                } else {
                    dbAffect("UPDATE ct_service_plans SET is_default=0 WHERE id!=? AND master_profile_id IS NULL", [$editId]);
                }
            }
            audit($admin->id, $admin->name, 'ct_fee_plan_edit', 'ct_fee_plan', $editId, "Updated: {$d['plan_name']}");
            $msg = 'Fee plan updated.'; $msgType = 'success';
        }
    }
}

RENDER:
// ── Data for render ─────────────────────────────────────────────────────────
$filterType = $_GET['filter'] ?? 'all'; // all | global | per_master
$filterMpId = (int)($_GET['master'] ?? 0);

$planWhere = '';
if ($filterType === 'global')     $planWhere = 'WHERE p.master_profile_id IS NULL';
elseif ($filterType === 'per_master') $planWhere = 'WHERE p.master_profile_id IS NOT NULL';
if ($filterMpId) $planWhere = $planWhere ? "$planWhere AND p.master_profile_id=$filterMpId" : "WHERE p.master_profile_id=$filterMpId";

$plans = dbRows(
    "SELECT p.*, m.display_name AS master_name, m.mt5_login AS master_mt5
     FROM ct_service_plans p
     LEFT JOIN ct_master_profiles m ON m.id = p.master_profile_id
     $planWhere
     ORDER BY p.sort_order ASC, p.id DESC"
);

$masters = dbRows("SELECT id, display_name, mt5_login FROM ct_master_profiles ORDER BY display_name");

// Stats
$statTotalPlans   = (int)dbVal("SELECT COUNT(*) FROM ct_service_plans");
$statCustomMasters= (int)dbVal("SELECT COUNT(DISTINCT master_profile_id) FROM ct_service_plans WHERE master_profile_id IS NOT NULL");
$statFeesCollected= (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM ct_fee_records WHERE status='collected'");

// Fee records (for records tab)
$recPage   = max(1, (int)($_GET['rpage'] ?? 1));
$recLimit  = 50;
$recOffset = ($recPage - 1) * $recLimit;
$recStatus = $_GET['rstatus'] ?? '';
$recWhere  = $recStatus ? "WHERE fr.status='" . ($recStatus === 'collected' ? 'collected' : ($recStatus === 'failed' ? 'failed' : 'pending')) . "'" : '';
$_fpdemo = isDemoMode() ? (($recWhere ? ' AND ' : 'WHERE ') . 'c.is_demo=1') : '';
$recTotal  = (int)dbVal("SELECT COUNT(*) FROM ct_fee_records fr LEFT JOIN crm_clients c ON c.id=fr.client_id $recWhere$_fpdemo");
$feeRecords = dbRows(
    "SELECT fr.*, c.first_name, c.last_name, c.email,
            m.display_name AS master_name, m.mt5_login AS master_mt5
     FROM ct_fee_records fr
     LEFT JOIN crm_clients c ON c.id = fr.client_id
     LEFT JOIN ct_master_profiles m ON m.id = fr.master_profile_id
     $recWhere$_fpdemo
     ORDER BY fr.created_at DESC LIMIT $recLimit OFFSET $recOffset"
);

$pageTitle   = 'Fee Plans & Records';
$pageSection = 'ct_fee_plans';
ob_start();
?>
<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?> mb-4"><i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- ── Page Header ─────────────────────────────────────────────────────────── -->
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-file-invoice-dollar" style="color:var(--purple,#a78bfa)"></i> Fee Plans &amp; Records</h1>
    <p style="color:var(--fg2);margin:0">Configure global and per-master fee structures, view collected fee records</p>
  </div>
  <button class="btn btn-primary" onclick="openCreateModal()"><i class="fa-solid fa-plus"></i> New Fee Plan</button>
</div>

<!-- ── Stats ──────────────────────────────────────────────────────────────── -->
<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:24px">
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(167,139,250,.12);color:var(--purple,#a78bfa)"><i class="fa-solid fa-layer-group"></i></div>
    <div class="stat-body"><div class="stat-value"><?= $statTotalPlans ?></div><div class="stat-label">Total Plans</div></div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(59,130,246,.12);color:#60a5fa"><i class="fa-solid fa-crown"></i></div>
    <div class="stat-body"><div class="stat-value"><?= $statCustomMasters ?></div><div class="stat-label">Masters with Custom Plans</div></div>
  </div>
  <div class="stat-card">
    <div class="stat-icon" style="background:rgba(34,197,94,.12);color:#4ade80"><i class="fa-solid fa-circle-dollar-to-slot"></i></div>
    <div class="stat-body"><div class="stat-value">$<?= number_format($statFeesCollected, 2) ?></div><div class="stat-label">Total Fees Collected</div></div>
  </div>
</div>

<!-- ── Tabs ───────────────────────────────────────────────────────────────── -->
<div class="tab-bar" style="margin-bottom:20px">
  <a href="?tab=plans&filter=<?= e($filterType) ?>" class="tab-btn <?= $activeTab!=='records'?'active':'' ?>"><i class="fa-solid fa-layer-group"></i> Fee Plans</a>
  <a href="?tab=records&rstatus=<?= e($recStatus) ?>" class="tab-btn <?= $activeTab==='records'?'active':'' ?>"><i class="fa-solid fa-receipt"></i> Fee Records <span class="badge badge-info"><?= $recTotal ?></span></a>
</div>

<?php if ($activeTab !== 'records'): ?>
<!-- ═══════════════════════════════ FEE PLANS TAB ═══════════════════════════ -->

<!-- Filter Bar -->
<div class="card" style="padding:14px 20px;margin-bottom:16px">
  <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
    <span style="color:var(--fg2);font-size:13px">Show:</span>
    <a href="?tab=plans&filter=all" class="btn btn-sm <?= $filterType==='all'?'btn-primary':'btn-outline' ?>">All Plans</a>
    <a href="?tab=plans&filter=global" class="btn btn-sm <?= $filterType==='global'?'btn-primary':'btn-outline' ?>"><i class="fa-solid fa-globe"></i> Global</a>
    <a href="?tab=plans&filter=per_master" class="btn btn-sm <?= $filterType==='per_master'?'btn-primary':'btn-outline' ?>"><i class="fa-solid fa-crown"></i> Per-Master</a>
    <?php if ($masters): ?>
    <select class="form-control" style="max-width:220px;padding:6px 10px;font-size:13px" onchange="location.href='?tab=plans&filter=per_master&master='+this.value">
      <option value="0">All Masters</option>
      <?php foreach ($masters as $m): ?>
      <option value="<?= $m->id ?>" <?= $filterMpId===$m->id?'selected':'' ?>><?= e($m->display_name) ?> (#<?= $m->mt5_login ?>)</option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
  </div>
</div>

<?php if (empty($plans)): ?>
<div class="empty"><i class="fa-solid fa-layer-group fa-2x"></i><p>No fee plans found. <button class="btn btn-primary btn-sm" onclick="openCreateModal()">Create one</button></p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table">
  <thead>
    <tr>
      <th>ID</th>
      <th>Plan Name</th>
      <th>Master</th>
      <th>Subscription Fee</th>
      <th>Perf %</th>
      <th>Profit %</th>
      <th>Mgmt %</th>
      <th>Trade $/lot</th>
      <th>Joining $</th>
      <th>Default</th>
      <th>Active</th>
      <th style="text-align:right">Actions</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($plans as $p):
    $subCount = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE plan_id=? OR fee_plan_id=?", [$p->id, $p->id]);
  ?>
    <tr id="fpr-<?= $p->id ?>">
      <td><span style="color:var(--muted);font-size:12px">#<?= $p->id ?></span></td>
      <td>
        <div style="font-weight:600;color:var(--fg1)"><?= e($p->plan_name) ?></div>
        <?php if ($p->description): ?><div style="font-size:12px;color:var(--fg2)"><?= e(mb_substr($p->description,0,60)) ?><?= mb_strlen($p->description)>60?'…':'' ?></div><?php endif; ?>
      </td>
      <td>
        <?php if ($p->master_profile_id): ?>
          <a href="ct_masters.php" style="color:var(--acc);text-decoration:none">
            <i class="fa-solid fa-crown" style="color:var(--ora)"></i>
            <?= e($p->master_name ?? 'Unknown') ?>
            <small style="color:var(--muted)">#<?= $p->master_mt5 ?></small>
          </a>
        <?php else: ?>
          <span class="badge badge-info"><i class="fa-solid fa-globe"></i> Global</span>
        <?php endif; ?>
      </td>
      <td>
        <?php if ($p->monthly_fee > 0): ?>
          <strong>$<?= number_format($p->monthly_fee, 2) ?></strong>
          <span style="color:var(--muted);font-size:11px">/<?= e($p->fee_period) ?></span>
        <?php else: ?>
          <span style="color:var(--muted)">—</span>
        <?php endif; ?>
      </td>
      <td><?= $p->perf_fee_pct > 0 ? '<span class="badge badge-orange">'.e($p->perf_fee_pct).'%</span>' : '<span style="color:var(--muted)">—</span>' ?></td>
      <td><?= $p->profit_fee_pct > 0 ? '<span class="badge badge-orange">'.e($p->profit_fee_pct).'%</span>' : '<span style="color:var(--muted)">—</span>' ?></td>
      <td><?= $p->management_fee_pct > 0 ? '<span class="badge badge-info">'.e($p->management_fee_pct).'%</span>' : '<span style="color:var(--muted)">—</span>' ?></td>
      <td><?= $p->trade_fee_per_lot > 0 ? '$'.number_format($p->trade_fee_per_lot,4) : '<span style="color:var(--muted)">—</span>' ?></td>
      <td><?= $p->joining_fee > 0 ? '$'.number_format($p->joining_fee,2) : '<span style="color:var(--muted)">—</span>' ?></td>
      <td>
        <button class="toggle-btn <?= $p->is_default?'on':'' ?>" onclick="toggleDefault(<?= $p->id ?>,this)" title="Toggle default">
          <?= $p->is_default ? '<i class="fa-solid fa-star" style="color:#f59e0b"></i>' : '<i class="fa-regular fa-star" style="color:var(--muted)"></i>' ?>
        </button>
      </td>
      <td>
        <button class="toggle-btn <?= $p->is_active?'on':'' ?>" onclick="toggleActive(<?= $p->id ?>,this)" id="tgl-<?= $p->id ?>">
          <?= $p->is_active
              ? '<span class="badge badge-green">Active</span>'
              : '<span class="badge badge-red">Inactive</span>' ?>
        </button>
      </td>
      <td style="text-align:right;white-space:nowrap">
        <button class="btn btn-sm btn-outline" onclick="openEditModal(<?= $p->id ?>)"><i class="fa-solid fa-pen"></i></button>
        <?php if ($subCount === 0): ?>
        <button class="btn btn-sm btn-danger" onclick="deletePlan(<?= $p->id ?>,this)"><i class="fa-solid fa-trash"></i></button>
        <?php else: ?>
        <span title="<?= $subCount ?> subscription(s) — cannot delete" style="color:var(--muted);font-size:12px;padding:0 6px"><?= $subCount ?> subs</span>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php else: ?>
<!-- ═══════════════════════════════ FEE RECORDS TAB ══════════════════════════ -->

<!-- Status filter -->
<div class="card" style="padding:14px 20px;margin-bottom:16px">
  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
    <span style="color:var(--fg2);font-size:13px">Status:</span>
    <a href="?tab=records&rstatus=" class="btn btn-sm <?= $recStatus===''?'btn-primary':'btn-outline' ?>">All</a>
    <a href="?tab=records&rstatus=pending" class="btn btn-sm <?= $recStatus==='pending'?'btn-primary':'btn-outline' ?>">Pending</a>
    <a href="?tab=records&rstatus=collected" class="btn btn-sm <?= $recStatus==='collected'?'btn-primary':'btn-outline' ?>">Collected</a>
    <a href="?tab=records&rstatus=failed" class="btn btn-sm <?= $recStatus==='failed'?'btn-primary':'btn-outline' ?>">Failed</a>
  </div>
</div>

<?php if (empty($feeRecords)): ?>
<div class="empty"><i class="fa-solid fa-receipt fa-2x"></i><p>No fee records found.</p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table">
  <thead>
    <tr>
      <th>ID</th>
      <th>Client</th>
      <th>Master</th>
      <th>Fee Type</th>
      <th>Amount</th>
      <th>Period</th>
      <th>Investor PnL</th>
      <th>HWM</th>
      <th>Status</th>
      <th>Created</th>
      <th style="text-align:right">Action</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($feeRecords as $r):
    $typeColors = ['performance'=>'badge-orange','profit'=>'badge-info','management'=>'badge-info','trade'=>'badge-info','joining'=>'badge-green','subscription'=>'badge-info'];
    $tc = $typeColors[$r->fee_type] ?? 'badge-info';
  ?>
    <tr id="rec-<?= $r->id ?>">
      <td><span style="color:var(--muted);font-size:12px">#<?= $r->id ?></span></td>
      <td>
        <div style="font-weight:600"><?= e(($r->first_name ?? '').' '.($r->last_name ?? '')) ?></div>
        <div style="font-size:11px;color:var(--muted)"><?= e($r->email ?? '') ?></div>
      </td>
      <td>
        <div><?= e($r->master_name ?? 'N/A') ?></div>
        <div style="font-size:11px;color:var(--muted)">#<?= $r->master_mt5 ?></div>
      </td>
      <td><span class="badge <?= $tc ?>"><?= ucfirst(e($r->fee_type)) ?></span></td>
      <td><strong style="color:var(--gre)">$<?= number_format($r->amount, 4) ?></strong></td>
      <td>
        <?php if ($r->period_start && $r->period_end): ?>
          <span style="font-size:12px;color:var(--fg2)"><?= e($r->period_start) ?> → <?= e($r->period_end) ?></span>
        <?php else: ?>
          <span style="color:var(--muted)">—</span>
        <?php endif; ?>
      </td>
      <td><?= $r->investor_pnl !== null ? '$'.number_format($r->investor_pnl, 2) : '<span style="color:var(--muted)">—</span>' ?></td>
      <td>
        <?php if ($r->hwm_before !== null): ?>
          <span style="font-size:11px;color:var(--muted)" title="Before → After"><?= number_format($r->hwm_before,2) ?> → <?= number_format($r->hwm_after,2) ?></span>
        <?php else: ?>
          <span style="color:var(--muted)">—</span>
        <?php endif; ?>
      </td>
      <td>
        <?php
          $stBadge = match($r->status) {
              'collected' => 'badge-green',
              'failed'    => 'badge-red',
              default     => 'badge-orange',
          };
        ?>
        <span class="badge <?= $stBadge ?>" id="rstat-<?= $r->id ?>"><?= ucfirst(e($r->status)) ?></span>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?= ago($r->created_at) ?></td>
      <td style="text-align:right;white-space:nowrap">
        <?php if ($r->status === 'pending'): ?>
        <button class="btn btn-sm btn-success" onclick="markCollected(<?= $r->id ?>,this)"><i class="fa-solid fa-check"></i> Collect</button>
        <button class="btn btn-sm btn-danger" onclick="markFailed(<?= $r->id ?>,this)"><i class="fa-solid fa-xmark"></i></button>
        <?php else: ?>
        <span style="color:var(--muted);font-size:12px"><?= $r->collected_at ? e(date('d M y', strtotime($r->collected_at))) : '—' ?></span>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<!-- Pagination -->
<?php if ($recTotal > $recLimit):
  $totalPages = (int)ceil($recTotal / $recLimit); ?>
<div style="display:flex;align-items:center;justify-content:space-between;margin-top:16px;color:var(--fg2);font-size:13px">
  <span>Showing <?= $recOffset+1 ?>–<?= min($recOffset+$recLimit,$recTotal) ?> of <?= $recTotal ?></span>
  <div style="display:flex;gap:6px">
    <?php if ($recPage > 1): ?><a href="?tab=records&rstatus=<?= e($recStatus) ?>&rpage=<?= $recPage-1 ?>" class="btn btn-sm btn-outline">&laquo; Prev</a><?php endif; ?>
    <?php if ($recPage < $totalPages): ?><a href="?tab=records&rstatus=<?= e($recStatus) ?>&rpage=<?= $recPage+1 ?>" class="btn btn-sm btn-outline">Next &raquo;</a><?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<!-- ═══════════════════════════════ FEE PLAN MODAL ══════════════════════════ -->
<div class="modal-overlay" id="feePlanModal" onclick="closeModalOverlay(event)">
  <div class="modal" style="max-width:780px;width:95%;max-height:92vh;overflow-y:auto">
    <div class="modal-header" style="position:sticky;top:0;background:var(--bg2);z-index:10">
      <h2><i class="fa-solid fa-file-invoice-dollar" style="color:var(--purple,#a78bfa)"></i> <span id="modalTitle">New Fee Plan</span></h2>
      <button class="modal-close" onclick="closeModal()"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="POST" id="feePlanForm">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" id="fpAction" value="create">
      <input type="hidden" name="edit_id" id="fpEditId" value="0">

      <div class="modal-body" style="padding:24px">

        <!-- Basic Info -->
        <div style="font-size:11px;font-weight:700;color:var(--muted);letter-spacing:.08em;text-transform:uppercase;margin-bottom:12px;padding-bottom:6px;border-bottom:1px solid var(--bor)">Basic Info</div>
        <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px">
          <div class="form-group">
            <label class="form-label">Plan Name <span style="color:var(--red)">*</span></label>
            <input type="text" name="plan_name" id="fp_name" class="form-control" required maxlength="100" placeholder="e.g. Standard Performance Plan">
          </div>
          <div class="form-group">
            <label class="form-label">Linked Master <small style="font-weight:400;color:var(--muted)">(leave blank = global)</small></label>
            <select name="master_profile_id" id="fp_master" class="form-control">
              <option value="0">— Global Plan —</option>
              <?php foreach ($masters as $m): ?>
              <option value="<?= $m->id ?>"><?= e($m->display_name) ?> (#<?= $m->mt5_login ?>)</option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-group" style="margin-bottom:14px">
          <label class="form-label">Description</label>
          <textarea name="description" id="fp_desc" class="form-control" rows="2" placeholder="Brief description of this fee plan…"></textarea>
        </div>

        <!-- 1. Subscription Fee -->
        <div class="fee-section">
          <div class="fee-section-hdr"><i class="fa-solid fa-calendar-check" style="color:#60a5fa"></i> Subscription Fee (recurring charge)</div>
          <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
            <div class="form-group">
              <label class="form-label">Monthly Fee ($) <small style="color:var(--muted)">per period</small></label>
              <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
              <input type="number" name="monthly_fee" id="fp_monthly" class="form-control" value="0" min="0" step="0.01" placeholder="0.00"></div>
            </div>
            <div class="form-group">
              <label class="form-label">Fee Period</label>
              <select name="fee_period" id="fp_fee_period" class="form-control">
                <option value="daily">Daily</option>
                <option value="weekly">Weekly</option>
                <option value="monthly" selected>Monthly</option>
              </select>
            </div>
          </div>
        </div>

        <!-- 2. Performance Fee -->
        <div class="fee-section">
          <div class="fee-section-hdr"><i class="fa-solid fa-chart-line" style="color:#f59e0b"></i> Performance Fee (High-Water Mark)</div>
          <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px">
            <div class="form-group">
              <label class="form-label">Performance Fee %</label>
              <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
              <input type="number" name="perf_fee_pct" id="fp_perf" class="form-control" value="0" min="0" max="100" step="0.5"></div>
            </div>
            <div class="form-group" style="grid-column:span 2">
              <label class="form-label">Calculation Method</label>
              <select name="performance_fee_method" id="fp_perf_method" class="form-control">
                <option value="sum_pnl">Sum PnL (total period profit)</option>
                <option value="realized_only">Realized Only (closed trades)</option>
                <option value="realized_plus_float_loss">Realized + Float Loss (conservative)</option>
              </select>
            </div>
          </div>
        </div>

        <!-- 3. Profit Fee -->
        <div class="fee-section">
          <div class="fee-section-hdr"><i class="fa-solid fa-coins" style="color:#4ade80"></i> Profit Share Fee</div>
          <div class="form-group" style="max-width:240px">
            <label class="form-label">Profit Fee %</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
            <input type="number" name="profit_fee_pct" id="fp_profit" class="form-control" value="0" min="0" max="100" step="0.5"></div>
          </div>
        </div>

        <!-- 4. Management Fee -->
        <div class="fee-section">
          <div class="fee-section-hdr"><i class="fa-solid fa-briefcase" style="color:#a78bfa"></i> Management Fee (AUM-based)</div>
          <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px">
            <div class="form-group">
              <label class="form-label">Management Fee %</label>
              <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-percent"></i>
              <input type="number" name="management_fee_pct" id="fp_mgmt" class="form-control" value="0" min="0" max="100" step="0.01"></div>
            </div>
            <div class="form-group">
              <label class="form-label">Basis</label>
              <select name="management_fee_basis" id="fp_mgmt_basis" class="form-control">
                <option value="balance">Balance</option>
                <option value="equity">Equity</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">Calculation Period</label>
              <select name="management_fee_period" id="fp_mgmt_period" class="form-control">
                <option value="annual">Annual rate (pro-rated daily)</option>
                <option value="period">Per fee period</option>
              </select>
            </div>
          </div>
        </div>

        <!-- 5. Trade / Volume Fee -->
        <div class="fee-section">
          <div class="fee-section-hdr"><i class="fa-solid fa-arrow-right-arrow-left" style="color:#f97316"></i> Trade / Volume Fee</div>
          <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
            <div class="form-group">
              <label class="form-label">Fee per Lot ($/lot)</label>
              <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
              <input type="number" name="trade_fee_per_lot" id="fp_trade" class="form-control" value="0" min="0" step="0.0001" placeholder="0.0000"></div>
            </div>
            <div class="form-group">
              <label class="form-label">Instruments <small style="color:var(--muted)">(comma-separated, blank=all)</small></label>
              <input type="text" name="trade_fee_instruments" id="fp_instruments" class="form-control" placeholder="EURUSD,XAUUSD,…">
            </div>
          </div>
          <label class="toggle-label" style="margin-top:6px">
            <input type="checkbox" name="trade_fee_consider_loss" id="fp_trade_loss" value="1">
            <span class="toggle-switch"></span>
            <span>Charge fee even on losing trades</span>
          </label>
        </div>

        <!-- 6. Joining Fee -->
        <div class="fee-section">
          <div class="fee-section-hdr"><i class="fa-solid fa-door-open" style="color:#22d3ee"></i> Joining Fee (one-time)</div>
          <div class="form-group" style="max-width:240px">
            <label class="form-label">Joining Fee ($)</label>
            <div class="input-icon-wrap"><i class="inp-icon fa-solid fa-dollar-sign"></i>
            <input type="number" name="joining_fee" id="fp_joining" class="form-control" value="0" min="0" step="0.01" placeholder="0.00"></div>
          </div>
        </div>

        <!-- Copy Settings -->
        <div style="font-size:11px;font-weight:700;color:var(--muted);letter-spacing:.08em;text-transform:uppercase;margin:20px 0 12px;padding-bottom:6px;border-bottom:1px solid var(--bor)">Copy Trading Settings</div>
        <div class="form-row" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;margin-bottom:14px">
          <div class="form-group">
            <label class="form-label">Copy Mode</label>
            <select name="copy_mode" id="fp_mode" class="form-control">
              <option value="ratio">Proportional (Ratio)</option>
              <option value="fixed">Fixed Lots</option>
              <option value="equity">Equity-Based</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Lot Multiplier</label>
            <input type="number" name="lot_multiplier" id="fp_mult" class="form-control" value="1" min="0.01" step="0.01">
          </div>
          <div class="form-group">
            <label class="form-label">Sort Order</label>
            <input type="number" name="sort_order" id="fp_sort" class="form-control" value="0" min="0">
          </div>
          <div class="form-group">
            <label class="form-label">Min Lots</label>
            <input type="number" name="min_lots" id="fp_min" class="form-control" value="0.01" min="0.01" step="0.01">
          </div>
          <div class="form-group">
            <label class="form-label">Max Lots <small style="color:var(--muted)">(0=∞)</small></label>
            <input type="number" name="max_lots" id="fp_max" class="form-control" value="0" min="0" step="0.01">
          </div>
          <div class="form-group">
            <label class="form-label">Equity Stop % <small style="color:var(--muted)">(0=off)</small></label>
            <input type="number" name="equity_stop_pct" id="fp_estop" class="form-control" value="0" min="0" max="100" step="1">
          </div>
        </div>
        <div style="display:flex;gap:20px;flex-wrap:wrap;margin-bottom:14px">
          <label class="toggle-label">
            <input type="checkbox" name="copy_sltp" id="fp_sltp" value="1" checked>
            <span class="toggle-switch"></span>
            <span>Copy SL/TP</span>
          </label>
          <label class="toggle-label">
            <input type="checkbox" name="copy_pending" id="fp_pending" value="1">
            <span class="toggle-switch"></span>
            <span>Copy Pending Orders</span>
          </label>
          <label class="toggle-label">
            <input type="checkbox" name="is_default" id="fp_default" value="1">
            <span class="toggle-switch"></span>
            <span>Set as Default Plan</span>
          </label>
          <label class="toggle-label">
            <input type="checkbox" name="is_active" id="fp_active" value="1" checked>
            <span class="toggle-switch"></span>
            <span>Active</span>
          </label>
        </div>
      </div>

      <div class="modal-footer" style="position:sticky;bottom:0;background:var(--bg2);border-top:1px solid var(--bor);padding:16px 24px;display:flex;justify-content:flex-end;gap:10px">
        <button type="button" class="btn btn-outline" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> <span id="fpSaveText">Create Plan</span></button>
      </div>
    </form>
  </div>
</div>

<style nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
.tab-bar{display:flex;gap:4px;border-bottom:2px solid var(--bor);padding-bottom:0}
.tab-btn{padding:8px 18px;border-radius:8px 8px 0 0;font-size:13px;font-weight:600;color:var(--fg2);text-decoration:none;border:1px solid transparent;border-bottom:none;transition:.15s;margin-bottom:-2px}
.tab-btn.active{background:var(--bg2);color:var(--fg1);border-color:var(--bor)}
.tab-btn:hover:not(.active){color:var(--fg1);background:rgba(255,255,255,.04)}
.fee-section{background:rgba(255,255,255,.02);border:1px solid var(--bor);border-radius:10px;padding:16px;margin-bottom:14px}
.fee-section-hdr{font-size:13px;font-weight:700;color:var(--fg1);margin-bottom:14px;display:flex;align-items:center;gap:8px}
.toggle-label{display:flex;align-items:center;gap:10px;cursor:pointer;font-size:13px;color:var(--fg2)}
.toggle-switch{position:relative;width:36px;height:20px;flex-shrink:0}
.toggle-label input[type=checkbox]{position:absolute;opacity:0;width:0;height:0}
.toggle-switch::before{content:'';position:absolute;inset:0;background:var(--bor);border-radius:20px;transition:.2s}
.toggle-switch::after{content:'';position:absolute;top:3px;left:3px;width:14px;height:14px;background:#fff;border-radius:50%;transition:.2s}
.toggle-label input:checked + .toggle-switch::before{background:var(--acc,#6366f1)}
.toggle-label input:checked + .toggle-switch::after{left:19px}
.toggle-btn{background:none;border:none;cursor:pointer;padding:2px 6px;border-radius:4px}
.toggle-btn:hover{background:rgba(255,255,255,.06)}
.input-icon-wrap{position:relative}
.inp-icon{position:absolute;left:10px;top:50%;transform:translateY(-50%);color:var(--muted);font-size:12px;pointer-events:none}
.input-icon-wrap .form-control{padding-left:28px}
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
const CSRF  = '<?= csrf_token() ?>';
const PLANS = <?= json_encode(array_column(
    dbRows("SELECT * FROM ct_service_plans ORDER BY id DESC"),
    null, 'id'
)) ?>;

function openCreateModal() {
    document.getElementById('modalTitle').textContent = 'New Fee Plan';
    document.getElementById('fpAction').value = 'create';
    document.getElementById('fpSaveText').textContent = 'Create Plan';
    document.getElementById('feePlanForm').reset();
    document.getElementById('fpEditId').value = '0';
    document.getElementById('fp_active').checked = true;
    document.getElementById('fp_sltp').checked = true;
    document.getElementById('feePlanModal').classList.add('open');
}

function openEditModal(id) {
    const p = PLANS[id]; if (!p) { alert('Plan data not loaded'); return; }
    document.getElementById('modalTitle').textContent = 'Edit Fee Plan';
    document.getElementById('fpAction').value = 'edit';
    document.getElementById('fpEditId').value = id;
    document.getElementById('fpSaveText').textContent = 'Save Changes';
    // Basic
    document.getElementById('fp_name').value        = p.plan_name || '';
    document.getElementById('fp_master').value       = p.master_profile_id || 0;
    document.getElementById('fp_desc').value         = p.description || '';
    // Subscription fee
    document.getElementById('fp_monthly').value      = p.monthly_fee || 0;
    document.getElementById('fp_fee_period').value   = p.fee_period || 'monthly';
    // Perf fee
    document.getElementById('fp_perf').value         = p.perf_fee_pct || 0;
    document.getElementById('fp_perf_method').value  = p.performance_fee_method || 'sum_pnl';
    // Profit fee
    document.getElementById('fp_profit').value       = p.profit_fee_pct || 0;
    // Mgmt fee
    document.getElementById('fp_mgmt').value         = p.management_fee_pct || 0;
    document.getElementById('fp_mgmt_basis').value   = p.management_fee_basis || 'balance';
    document.getElementById('fp_mgmt_period').value  = p.management_fee_period || 'annual';
    // Trade fee
    document.getElementById('fp_trade').value        = p.trade_fee_per_lot || 0;
    document.getElementById('fp_instruments').value  = p.trade_fee_instruments || '';
    document.getElementById('fp_trade_loss').checked = p.trade_fee_consider_loss == 1;
    // Joining
    document.getElementById('fp_joining').value      = p.joining_fee || 0;
    // Copy settings
    document.getElementById('fp_mode').value         = p.copy_mode || 'ratio';
    document.getElementById('fp_mult').value         = p.lot_multiplier || 1;
    document.getElementById('fp_min').value          = p.min_lots || 0.01;
    document.getElementById('fp_max').value          = p.max_lots || 0;
    document.getElementById('fp_estop').value        = p.equity_stop_pct || 0;
    document.getElementById('fp_sltp').checked       = p.copy_sltp == 1;
    document.getElementById('fp_pending').checked    = p.copy_pending == 1;
    document.getElementById('fp_default').checked    = p.is_default == 1;
    document.getElementById('fp_active').checked     = p.is_active == 1;
    document.getElementById('fp_sort').value         = p.sort_order || 0;
    document.getElementById('feePlanModal').classList.add('open');
}

function closeModal() { document.getElementById('feePlanModal').classList.remove('open'); }
function closeModalOverlay(e) { if (e.target === document.getElementById('feePlanModal')) closeModal(); }

function ajaxPost(data, onOk, btn) {
    const orig = btn ? btn.innerHTML : null;
    if (btn) { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>'; }
    fetch('', {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams({_ajax:1, _csrf:CSRF, ...data})
    })
    .then(r => r.json())
    .then(d => {
        if (d.ok) { onOk(d); }
        else { showToast(d.msg || 'Action failed', 'error'); if (btn) { btn.disabled=false; btn.innerHTML=orig; } }
    })
    .catch(() => { showToast('Network error','error'); if (btn) { btn.disabled=false; btn.innerHTML=orig; } });
}

function toggleActive(id, btn) {
    ajaxPost({action:'toggle_active',id}, d => {
        const el = document.getElementById('tgl-'+id);
        el.innerHTML = d.is_active
            ? '<span class="badge badge-green">Active</span>'
            : '<span class="badge badge-red">Inactive</span>';
        el.className = 'toggle-btn '+(d.is_active?'on':'');
        showToast(d.is_active ? 'Plan activated' : 'Plan deactivated', 'success');
    }, btn);
}

function toggleDefault(id, btn) {
    ajaxPost({action:'toggle_default',id}, d => {
        btn.innerHTML = d.is_default
            ? '<i class="fa-solid fa-star" style="color:#f59e0b"></i>'
            : '<i class="fa-regular fa-star" style="color:var(--muted)"></i>';
        btn.className = 'toggle-btn '+(d.is_default?'on':'');
        showToast(d.is_default ? 'Set as default' : 'Removed default', 'success');
    }, btn);
}

function deletePlan(id, btn) {
    if (!confirm('Permanently delete this fee plan?')) return;
    ajaxPost({action:'delete',id}, () => {
        document.getElementById('fpr-'+id)?.remove();
        showToast('Plan deleted','success');
    }, btn);
}

function markCollected(id, btn) {
    ajaxPost({action:'mark_fee_collected',fee_id:id}, () => {
        const s = document.getElementById('rstat-'+id);
        if (s) { s.className='badge badge-green'; s.textContent='Collected'; }
        btn.closest('td').innerHTML = '<span style="color:var(--muted);font-size:12px">Collected</span>';
        showToast('Fee marked collected','success');
    }, btn);
}

function markFailed(id, btn) {
    if (!confirm('Mark this fee as failed?')) return;
    ajaxPost({action:'mark_fee_failed',fee_id:id}, () => {
        const s = document.getElementById('rstat-'+id);
        if (s) { s.className='badge badge-red'; s.textContent='Failed'; }
        btn.closest('td').innerHTML = '<span style="color:var(--muted);font-size:12px">Failed</span>';
        showToast('Fee marked failed','success');
    }, btn);
}
</script>
<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
