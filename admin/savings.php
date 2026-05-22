<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── POST actions ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    // ── Save preset (create or update) ───────────────────────────────────────
    if ($act === 'save_preset') {
        $pid      = (int)($_POST['preset_id'] ?? 0);
        $name     = trim($_POST['name'] ?? '');
        $strategy = $_POST['strategy'] ?? 'fixed';
        $currency = trim($_POST['currency'] ?? 'USD');
        $minAmt   = (float)($_POST['min_amount'] ?? 0);
        $rate     = (float)($_POST['interest_rate'] ?? 0);
        $period   = (int)($_POST['period_days'] ?? 30);
        $payPer   = $_POST['payment_period'] ?? 'on_maturity';
        $tiersRaw = $_POST['tiers'] ?? '[]';

        $allowedStrategy = ['fixed', 'flexible'];
        $allowedPayPer   = ['daily', 'weekly', 'monthly', 'on_maturity'];
        if (!$name) { $msg = 'Preset name is required.'; $msgType = 'danger'; }
        elseif (!in_array($strategy, $allowedStrategy)) { $msg = 'Invalid strategy.'; $msgType = 'danger'; }
        elseif (!in_array($payPer, $allowedPayPer)) { $msg = 'Invalid payment period.'; $msgType = 'danger'; }
        elseif ($minAmt <= 0) { $msg = 'Minimum amount must be positive.'; $msgType = 'danger'; }
        else {
            // Build tiers JSON for flexible
            $tiersJson = '[]';
            if ($strategy === 'flexible') {
                $tierMins  = $_POST['tier_min'] ?? [];
                $tierRates = $_POST['tier_rate'] ?? [];
                $tiers = [];
                foreach ($tierMins as $i => $tm) {
                    $tm = (float)$tm;
                    $tr = (float)($tierRates[$i] ?? 0);
                    if ($tm >= 0 && $tr > 0) $tiers[] = ['min_amount' => $tm, 'rate' => $tr];
                }
                usort($tiers, fn($a, $b) => $a['min_amount'] <=> $b['min_amount']);
                $tiersJson = json_encode($tiers);
                $rate = 0; // not used for flexible
            }

            if ($pid) {
                dbAffect("UPDATE crm_savings_presets SET name=?,strategy=?,currency=?,min_amount=?,interest_rate=?,period_days=?,payment_period=?,tiers=? WHERE id=?",
                    [$name, $strategy, $currency, $minAmt, $rate, $period, $payPer, $tiersJson, $pid]);
                audit($admin->id, $admin->name, 'savings_preset_updated', 'savings_preset', $pid, $name);
                $msg = 'Preset updated.'; $msgType = 'success';
            } else {
                $newId = dbExec("INSERT INTO crm_savings_presets (name,strategy,currency,min_amount,interest_rate,period_days,payment_period,tiers,is_active) VALUES (?,?,?,?,?,?,?,?,1)",
                    [$name, $strategy, $currency, $minAmt, $rate, $period, $payPer, $tiersJson]);
                audit($admin->id, $admin->name, 'savings_preset_created', 'savings_preset', $newId, $name);
                $msg = 'Preset created.'; $msgType = 'success';
            }
        }
    }

    // ── Toggle preset active ──────────────────────────────────────────────────
    elseif ($act === 'toggle_preset') {
        $pid = (int)($_POST['preset_id'] ?? 0);
        if ($pid) {
            $cur = (int)dbVal("SELECT is_active FROM crm_savings_presets WHERE id=?", [$pid]);
            $new = $cur ? 0 : 1;
            dbAffect("UPDATE crm_savings_presets SET is_active=? WHERE id=?", [$new, $pid]);
            audit($admin->id, $admin->name, 'savings_preset_toggled', 'savings_preset', $pid, $new ? 'activated' : 'deactivated');
            $msg = 'Preset '.($new ? 'activated' : 'deactivated').'.'; $msgType = 'success';
        }
    }

    // ── Delete preset ─────────────────────────────────────────────────────────
    elseif ($act === 'delete_preset') {
        $pid = (int)($_POST['preset_id'] ?? 0);
        if ($pid) {
            $inUse = (int)dbVal("SELECT COUNT(*) FROM crm_savings_plans WHERE preset_id=? AND status='active'", [$pid]);
            if ($inUse) { $msg = 'Cannot delete — preset has active plans.'; $msgType = 'danger'; }
            else {
                dbAffect("DELETE FROM crm_savings_presets WHERE id=?", [$pid]);
                audit($admin->id, $admin->name, 'savings_preset_deleted', 'savings_preset', $pid, '');
                $msg = 'Preset deleted.'; $msgType = 'success';
            }
        }
    }

    // ── Create plan ───────────────────────────────────────────────────────────
    elseif ($act === 'create_plan') {
        $clientId = (int)($_POST['client_id'] ?? 0);
        $presetId = (int)($_POST['preset_id_plan'] ?? 0);
        $amount   = (float)($_POST['amount'] ?? 0);
        $client   = $clientId ? dbRow("SELECT id,first_name,last_name,email FROM crm_clients WHERE id=?", [$clientId]) : null;
        $preset   = $presetId ? dbRow("SELECT * FROM crm_savings_presets WHERE id=? AND is_active=1", [$presetId]) : null;
        if (!$client) { $msg = 'Client not found.'; $msgType = 'danger'; }
        elseif (!$preset) { $msg = 'Preset not found or inactive.'; $msgType = 'danger'; }
        elseif ($amount < $preset->min_amount) { $msg = 'Amount below preset minimum of '.$preset->currency.' '.number_format($preset->min_amount, 2).'.'; $msgType = 'danger'; }
        else {
            // Determine rate
            $useRate = (float)$preset->interest_rate;
            if ($preset->strategy === 'flexible') {
                $tiers = json_decode($preset->tiers, true) ?: [];
                // Find the highest tier bracket the amount qualifies for
                $matchRate = 0;
                foreach ($tiers as $tier) {
                    if ($amount >= $tier['min_amount']) $matchRate = (float)$tier['rate'];
                }
                $useRate = $matchRate;
            }
            $matures = date('Y-m-d H:i:s', strtotime("+{$preset->period_days} days"));
            $newPlan = dbExec("INSERT INTO crm_savings_plans (client_id,preset_id,amount,currency,interest_rate,status,started_at,matures_at,last_paid_at,total_interest_paid) VALUES (?,?,?,?,?,'active',NOW(),?,NULL,0)",
                [$clientId, $presetId, $amount, $preset->currency, $useRate, $matures]);
            notify('client', $clientId, 'Savings Plan Started', "Your savings plan of {$preset->currency} ".number_format($amount, 2)." has been activated at {$useRate}% interest.");
            audit($admin->id, $admin->name, 'savings_plan_created', 'savings_plan', $newPlan, "Client #{$clientId} preset #{$presetId} {$preset->currency} {$amount}");
            $msg = 'Savings plan created.'; $msgType = 'success';
        }
    }

    // ── Cancel plan ───────────────────────────────────────────────────────────
    elseif ($act === 'cancel_plan') {
        $planId = (int)($_POST['plan_id'] ?? 0);
        if ($planId) {
            $plan = dbRow("SELECT * FROM crm_savings_plans WHERE id=? AND status='active'", [$planId]);
            if ($plan) {
                dbAffect("UPDATE crm_savings_plans SET status='cancelled' WHERE id=?", [$planId]);
                notify('client', (int)$plan->client_id, 'Savings Plan Cancelled', "Your savings plan has been cancelled by admin.");
                audit($admin->id, $admin->name, 'savings_plan_cancelled', 'savings_plan', $planId, "Client #{$plan->client_id}");
                $msg = 'Plan cancelled.'; $msgType = 'warning';
            }
        }
    }

    // ── Pay interest ──────────────────────────────────────────────────────────
    elseif ($act === 'pay_interest') {
        $planId = (int)($_POST['plan_id'] ?? 0);
        if ($planId) {
            $plan = dbRow("SELECT sp.*,p.strategy,p.payment_period FROM crm_savings_plans sp JOIN crm_savings_presets p ON p.id=sp.preset_id WHERE sp.id=? AND sp.status='active'", [$planId]);
            if ($plan) {
                // Calculate interest amount
                $intAmt = round($plan->amount * $plan->interest_rate / 100, 2);
                dbAffect("UPDATE crm_savings_plans SET total_interest_paid=total_interest_paid+?,last_paid_at=NOW() WHERE id=?", [$intAmt, $planId]);
                notify('client', (int)$plan->client_id, 'Savings Interest Paid', "Interest of {$plan->currency} ".number_format($intAmt, 2)." has been credited to your account.");
                audit($admin->id, $admin->name, 'savings_interest_paid', 'savings_plan', $planId, "Amount: {$plan->currency} {$intAmt}");
                // If on_maturity and matured, mark completed
                if ($plan->payment_period === 'on_maturity' && strtotime($plan->matures_at) <= time()) {
                    dbAffect("UPDATE crm_savings_plans SET status='completed' WHERE id=?", [$planId]);
                }
                $msg = 'Interest payment of '.money($intAmt).' recorded.'; $msgType = 'success';
            }
        }
    }
}

// ── Data ──────────────────────────────────────────────────────────────────────
$presets = dbRows("SELECT p.*,
    (SELECT COUNT(*) FROM crm_savings_plans sp WHERE sp.preset_id=p.id AND sp.status='active') AS active_clients
    FROM crm_savings_presets p ORDER BY p.is_active DESC, p.created_at DESC");

$_sdc = isDemoMode() ? ' AND c.is_demo=1' : '';
$_sdcp = isDemoMode() ? ' AND sp.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)' : '';
$plans = dbRows("SELECT sp.*,
    CONCAT(c.first_name,' ',c.last_name) AS client_name, c.email AS client_email,
    pr.name AS preset_name, pr.payment_period
    FROM crm_savings_plans sp
    JOIN crm_clients c ON c.id=sp.client_id
    JOIN crm_savings_presets pr ON pr.id=sp.preset_id
    WHERE sp.status='active'$_sdcp
    ORDER BY sp.started_at DESC");

// Stats
$totalActivePresets  = (int)dbVal("SELECT COUNT(*) FROM crm_savings_presets WHERE is_active=1");
$totalActivePlans    = (int)dbVal("SELECT COUNT(*) FROM crm_savings_plans WHERE status='active'$_sdcp");
$totalInterestPaid   = (float)dbVal("SELECT COALESCE(SUM(total_interest_paid),0) FROM crm_savings_plans WHERE 1=1$_sdcp");
$totalEnrolledAmount = (float)dbVal("SELECT COALESCE(SUM(amount),0) FROM crm_savings_plans WHERE status='active'$_sdcp");

// Clients for new plan modal
$_sdc2 = isDemoMode() ? ' AND is_demo=1' : '';
$clients = dbRows("SELECT id,first_name,last_name,email FROM crm_clients WHERE status='active'$_sdc2 ORDER BY first_name LIMIT 500");

$pageTitle = 'Savings Programs'; $pageSection = 'savings';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-piggy-bank"></i> Savings Programs</h1>
    <div class="breadcrumb">Manage savings presets and client plans</div>
  </div>
  <div class="page-hdr-right">
    <button class="btn btn-outline" onclick="openPlanModal()"><i class="fa-solid fa-user-plus"></i> Enroll Client</button>
    <button class="btn btn-primary" onclick="openPresetModal()"><i class="fa-solid fa-plus"></i> New Preset</button>
  </div>
</div>

<?php if ($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div><?php endif; ?>

<!-- Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card">
    <div class="val"><?= $totalActivePresets ?></div>
    <div class="lbl">Active Presets</div>
    <i class="fa-solid fa-layer-group stat-icon"></i>
  </div>
  <div class="stat-card green">
    <div class="val"><?= $totalActivePlans ?></div>
    <div class="lbl">Active Plans</div>
    <i class="fa-solid fa-piggy-bank stat-icon"></i>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= money($totalInterestPaid) ?></div>
    <div class="lbl">Total Interest Paid</div>
    <i class="fa-solid fa-coins stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val"><?= money($totalEnrolledAmount) ?></div>
    <div class="lbl">Total Enrolled</div>
    <i class="fa-solid fa-chart-line stat-icon"></i>
  </div>
</div>

<!-- ── Presets ─────────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-layer-group"></i> Savings Presets <span class="badge badge-secondary" style="font-size:11px"><?= count($presets) ?></span></h2>
    <button class="btn btn-sm btn-primary" onclick="openPresetModal()"><i class="fa-solid fa-plus"></i> New Preset</button>
  </div>
  <?php if (!$presets): ?>
  <div class="empty"><i class="fa-solid fa-piggy-bank"></i><p>No savings presets yet. Create your first preset!</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th>Name</th>
      <th>Strategy</th>
      <th>Currency</th>
      <th>Min Amount</th>
      <th>Rate</th>
      <th>Period</th>
      <th>Payment</th>
      <th>Active Clients</th>
      <th>Status</th>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($presets as $p): ?>
    <tr>
      <td style="font-weight:600"><?= e($p->name) ?></td>
      <td><?= $p->strategy === 'flexible'
            ? '<span class="badge badge-info">Flexible</span>'
            : '<span class="badge badge-secondary">Fixed</span>' ?></td>
      <td style="font-family:monospace"><?= e($p->currency) ?></td>
      <td style="font-weight:600"><?= e($p->currency) ?> <?= number_format($p->min_amount, 2) ?></td>
      <td>
        <?php if ($p->strategy === 'flexible'): ?>
          <?php $tiers = json_decode($p->tiers, true) ?: []; ?>
          <?php if ($tiers): ?>
            <span style="font-size:11px;color:var(--fg2)"><?= count($tiers) ?> tier<?= count($tiers) !== 1 ? 's' : '' ?></span>
          <?php else: ?><span class="text-muted">—</span><?php endif; ?>
        <?php else: ?>
          <span style="font-weight:600;color:var(--green)"><?= number_format($p->interest_rate, 2) ?>%</span>
        <?php endif; ?>
      </td>
      <td><?= $p->period_days ?> days</td>
      <td style="font-size:12px"><?= ucfirst(str_replace('_', ' ', $p->payment_period)) ?></td>
      <td style="text-align:center">
        <?php if ($p->active_clients > 0): ?>
          <span class="badge badge-green"><?= $p->active_clients ?></span>
        <?php else: ?>
          <span class="text-muted">0</span>
        <?php endif; ?>
      </td>
      <td><?= $p->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-secondary">Inactive</span>' ?></td>
      <td>
        <div style="display:flex;gap:4px">
          <button class="btn btn-xs btn-outline" onclick="editPreset(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)" title="Edit"><i class="fa-solid fa-pen"></i></button>
          <form method="POST" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_preset">
            <input type="hidden" name="preset_id" value="<?= $p->id ?>">
            <button class="btn btn-xs <?= $p->is_active ? 'btn-warning' : 'btn-success' ?>" title="<?= $p->is_active ? 'Deactivate' : 'Activate' ?>">
              <i class="fa-solid <?= $p->is_active ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i>
            </button>
          </form>
          <?php if (!$p->active_clients): ?>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete this preset?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_preset">
            <input type="hidden" name="preset_id" value="<?= $p->id ?>">
            <button class="btn btn-xs btn-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
          </form>
          <?php endif; ?>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- ── Active Plans ───────────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list-check"></i> Active Plans <span class="badge badge-green" style="font-size:11px"><?= count($plans) ?></span></h2>
    <button class="btn btn-sm btn-outline" onclick="openPlanModal()"><i class="fa-solid fa-user-plus"></i> Enroll Client</button>
  </div>
  <?php if (!$plans): ?>
  <div class="empty"><i class="fa-solid fa-folder-open"></i><p>No active savings plans.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr>
      <th>Client</th>
      <th>Preset</th>
      <th>Amount</th>
      <th>Rate</th>
      <th>Status</th>
      <th>Started</th>
      <th>Matures</th>
      <th>Interest Paid</th>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($plans as $pl): ?>
    <tr>
      <td>
        <a href="client_view.php?id=<?= $pl->client_id ?>" style="color:var(--acc);font-weight:500"><?= e($pl->client_name) ?></a>
        <div style="font-size:11px;color:var(--fg2)"><?= e($pl->client_email) ?></div>
      </td>
      <td style="font-size:13px"><?= e($pl->preset_name) ?></td>
      <td style="font-weight:700"><?= e($pl->currency) ?> <?= number_format($pl->amount, 2) ?></td>
      <td style="color:var(--green);font-weight:600"><?= number_format($pl->interest_rate, 2) ?>%</td>
      <td><?= badge($pl->status) ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= $pl->started_at ? date('d M Y', strtotime($pl->started_at)) : '—' ?></td>
      <td style="font-size:12px;<?= strtotime($pl->matures_at) < time() ? 'color:var(--red);font-weight:600' : 'color:var(--fg2)' ?>">
        <?= $pl->matures_at ? date('d M Y', strtotime($pl->matures_at)) : '—' ?>
        <?php if (strtotime($pl->matures_at) < time()): ?><span class="badge badge-orange" style="font-size:9px;margin-left:4px">Due</span><?php endif; ?>
      </td>
      <td style="font-weight:600;color:var(--green)"><?= money((float)$pl->total_interest_paid) ?></td>
      <td>
        <div style="display:flex;gap:4px">
          <form method="POST" style="display:inline" onsubmit="return confirm('Record interest payment for this plan?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="pay_interest">
            <input type="hidden" name="plan_id" value="<?= $pl->id ?>">
            <button class="btn btn-xs btn-success" title="Pay Interest"><i class="fa-solid fa-circle-dollar-to-slot"></i> Pay</button>
          </form>
          <form method="POST" style="display:inline" onsubmit="return confirm('Cancel this savings plan?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cancel_plan">
            <input type="hidden" name="plan_id" value="<?= $pl->id ?>">
            <button class="btn btn-xs btn-danger" title="Cancel Plan"><i class="fa-solid fa-ban"></i></button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- ── Preset Modal ────────────────────────────────────────────────────────── -->
<div class="modal-overlay" id="presetModal">
  <div class="modal" style="max-width:600px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-layer-group"></i> <span id="presetModalTitle">New Savings Preset</span></h3>
      <button class="modal-close" onclick="closePresetModal()">&#10005;</button>
    </div>
    <div class="modal-body">
      <form method="POST" id="presetForm">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_preset">
        <input type="hidden" name="preset_id" id="presetId" value="">

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px">
          <div class="form-group" style="grid-column:1/-1">
            <label class="form-label">Preset Name *</label>
            <input name="name" id="p_name" class="form-control" placeholder="e.g. 90-Day Fixed Saver" required>
          </div>
          <div class="form-group">
            <label class="form-label">Strategy</label>
            <select name="strategy" id="p_strategy" class="form-control" onchange="toggleStrategy(this.value)">
              <option value="fixed">Fixed Rate</option>
              <option value="flexible">Flexible (Tiered)</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Currency</label>
            <select name="currency" id="p_currency" class="form-control">
              <option value="USD">USD</option>
              <option value="EUR">EUR</option>
              <option value="GBP">GBP</option>
              <option value="BTC">BTC</option>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label">Minimum Amount *</label>
            <input type="number" step="0.01" min="0.01" name="min_amount" id="p_min_amount" class="form-control" placeholder="e.g. 500" required>
          </div>
          <div class="form-group">
            <label class="form-label">Payment Period</label>
            <select name="payment_period" id="p_payment_period" class="form-control">
              <option value="on_maturity">On Maturity</option>
              <option value="monthly">Monthly</option>
              <option value="weekly">Weekly</option>
              <option value="daily">Daily</option>
            </select>
          </div>

          <!-- Fixed rate fields -->
          <div class="form-group" id="fixedRateGroup">
            <label class="form-label">Interest Rate (%) *</label>
            <input type="number" step="0.01" min="0" name="interest_rate" id="p_interest_rate" class="form-control" placeholder="e.g. 8.5">
          </div>
          <div class="form-group" id="fixedPeriodGroup">
            <label class="form-label">Period (Days) *</label>
            <input type="number" min="1" name="period_days" id="p_period_days" class="form-control" placeholder="e.g. 90" value="30">
          </div>
        </div>

        <!-- Flexible tiers editor -->
        <div id="tiersGroup" style="display:none;margin-top:10px">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
            <label class="form-label" style="margin:0">Interest Tiers</label>
            <button type="button" class="btn btn-sm btn-outline" onclick="addTier()"><i class="fa-solid fa-plus"></i> Add Tier</button>
          </div>
          <div style="background:rgba(255,255,255,.03);border:1px solid var(--bor);border-radius:var(--rs);padding:12px;margin-bottom:8px">
            <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:8px;margin-bottom:6px">
              <span style="font-size:11px;font-weight:600;color:var(--fg2);text-transform:uppercase">Min Amount</span>
              <span style="font-size:11px;font-weight:600;color:var(--fg2);text-transform:uppercase">Rate (%)</span>
              <span></span>
            </div>
            <div id="tiersContainer"></div>
          </div>
          <div style="font-size:11px;color:var(--fg2)"><i class="fa-solid fa-circle-info"></i> Higher min amount bracket overrides the lower one. Sort order is automatic.</div>
        </div>

        <div class="modal-footer" style="margin-top:18px">
          <button type="button" class="btn btn-outline" onclick="closePresetModal()">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Save Preset</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ── New Plan Modal ─────────────────────────────────────────────────────── -->
<div class="modal-overlay" id="planModal">
  <div class="modal" style="max-width:460px">
    <div class="modal-header">
      <h3><i class="fa-solid fa-user-plus"></i> Enroll Client in Savings Plan</h3>
      <button class="modal-close" onclick="closePlanModal()">&#10005;</button>
    </div>
    <div class="modal-body">
      <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create_plan">
        <div class="form-group">
          <label class="form-label">Client *</label>
          <select name="client_id" class="form-control" required>
            <option value="">— Select Client —</option>
            <?php foreach ($clients as $c): ?>
            <option value="<?= $c->id ?>"><?= e($c->first_name.' '.$c->last_name) ?> &lt;<?= e($c->email) ?>&gt;</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Savings Preset *</label>
          <select name="preset_id_plan" class="form-control" required>
            <option value="">— Select Preset —</option>
            <?php foreach ($presets as $p): if (!$p->is_active) continue; ?>
            <option value="<?= $p->id ?>"><?= e($p->name) ?> (<?= ucfirst($p->strategy) ?>, <?= e($p->currency) ?> min <?= number_format($p->min_amount, 2) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Deposit Amount *</label>
          <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="e.g. 1000.00" required>
        </div>
        <div class="alert alert-warning" style="font-size:12px"><i class="fa-solid fa-triangle-exclamation"></i> Ensure the amount meets the preset minimum. Rate is determined by the preset tiers or fixed rate.</div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline" onclick="closePlanModal()">Cancel</button>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-piggy-bank"></i> Enroll</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE, ENT_QUOTES) ?>">
var tierCount = 0;

function openPresetModal() {
  document.getElementById('presetModalTitle').textContent = 'New Savings Preset';
  document.getElementById('presetId').value = '';
  document.getElementById('presetForm').reset();
  document.getElementById('tiersContainer').innerHTML = '';
  tierCount = 0;
  toggleStrategy('fixed');
  document.getElementById('presetModal').classList.add('open');
}
function closePresetModal() {
  document.getElementById('presetModal').classList.remove('open');
}
function openPlanModal() {
  document.getElementById('planModal').classList.add('open');
}
function closePlanModal() {
  document.getElementById('planModal').classList.remove('open');
}

function toggleStrategy(val) {
  var isFlexible = val === 'flexible';
  document.getElementById('fixedRateGroup').style.display  = isFlexible ? 'none' : '';
  document.getElementById('fixedPeriodGroup').style.display = isFlexible ? 'none' : '';
  document.getElementById('tiersGroup').style.display       = isFlexible ? '' : 'none';
  var rateInput = document.getElementById('p_interest_rate');
  var periodInput = document.getElementById('p_period_days');
  rateInput.required  = !isFlexible;
  periodInput.required = !isFlexible;
}

function addTier(minAmt, rate) {
  var c = document.getElementById('tiersContainer');
  var idx = tierCount++;
  var row = document.createElement('div');
  row.style.cssText = 'display:grid;grid-template-columns:1fr 1fr auto;gap:8px;margin-bottom:6px';
  row.id = 'tier_' + idx;
  row.innerHTML = '<input type="number" step="0.01" min="0" name="tier_min[]" class="form-control" placeholder="0.00" value="' + (minAmt || '') + '" style="font-size:13px">'
    + '<input type="number" step="0.01" min="0.01" name="tier_rate[]" class="form-control" placeholder="0.00" value="' + (rate || '') + '" style="font-size:13px">'
    + '<button type="button" class="btn btn-xs btn-danger" onclick="removeTier(' + idx + ')"><i class="fa-solid fa-times"></i></button>';
  c.appendChild(row);
}

function removeTier(idx) {
  var el = document.getElementById('tier_' + idx);
  if (el) el.remove();
}

function editPreset(p) {
  document.getElementById('presetModalTitle').textContent = 'Edit Preset';
  document.getElementById('presetId').value = p.id;
  document.getElementById('p_name').value = p.name || '';
  document.getElementById('p_strategy').value = p.strategy || 'fixed';
  document.getElementById('p_currency').value = p.currency || 'USD';
  document.getElementById('p_min_amount').value = p.min_amount || '';
  document.getElementById('p_interest_rate').value = p.interest_rate || '';
  document.getElementById('p_period_days').value = p.period_days || 30;
  document.getElementById('p_payment_period').value = p.payment_period || 'on_maturity';

  // Reset tiers
  document.getElementById('tiersContainer').innerHTML = '';
  tierCount = 0;
  toggleStrategy(p.strategy || 'fixed');

  if (p.strategy === 'flexible' && p.tiers) {
    var tiers = typeof p.tiers === 'string' ? JSON.parse(p.tiers) : p.tiers;
    if (Array.isArray(tiers)) {
      tiers.forEach(function(t) { addTier(t.min_amount, t.rate); });
    }
  }

  document.getElementById('presetModal').classList.add('open');
}

// Close on overlay click
document.addEventListener('click', function(e) {
  ['presetModal', 'planModal'].forEach(function(id) {
    var el = document.getElementById(id);
    if (e.target === el) el.classList.remove('open');
  });
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
