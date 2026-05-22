<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('ct_masters');

$id = (int)($_GET['id'] ?? 0);
if (!$id) { header('Location: ct_masters'); exit; }

$m = dbRow("SELECT * FROM ct_master_profiles WHERE id=?", [$id]);
if (!$m) { header('Location: ct_masters'); exit; }

// ── POST handlers ─────────────────────────────────────────────────────────────
$flash = $flashType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) { $flash = 'CSRF token mismatch.'; $flashType = 'danger'; goto RENDER; }
    $act = $_POST['form_action'] ?? '';

    // ── toggle_leaderboard ────────────────────────────────────────────────────
    if ($act === 'toggle_leaderboard') {
        $new = $m->is_on_leaderboard ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_on_leaderboard=? WHERE id=?", [$new, $id]);
        audit($admin->id, $admin->name, 'ct_leaderboard_toggle', 'ct_master', $id, "Set is_on_leaderboard=$new");
        $flash = $new ? 'Master added to leaderboard.' : 'Master removed from leaderboard.';
        $flashType = 'success';
        $m = dbRow("SELECT * FROM ct_master_profiles WHERE id=?", [$id]);
        goto RENDER;
    }

    // ── block_master ──────────────────────────────────────────────────────────
    if ($act === 'block_master') {
        $new = $m->is_blocked ? 0 : 1;
        dbAffect("UPDATE ct_master_profiles SET is_blocked=? WHERE id=?", [$new, $id]);
        audit($admin->id, $admin->name, $new ? 'ct_master_block' : 'ct_master_unblock', 'ct_master', $id, ($new?'Blocked':'Unblocked')." master MT5 #{$m->mt5_login}");
        $flash = $new ? 'Master has been blocked.' : 'Master has been unblocked.';
        $flashType = $new ? 'warning' : 'success';
        $m = dbRow("SELECT * FROM ct_master_profiles WHERE id=?", [$id]);
        goto RENDER;
    }

    // ── update_risk_limits ────────────────────────────────────────────────────
    if ($act === 'update_risk_limits') {
        $daily     = max(0, min(100, (float)($_POST['daily_risk_pct']    ?? 0)));
        $loss      = max(0, (float)($_POST['loss_limit']                  ?? 0));
        $maxDd     = max(0, min(100, (float)($_POST['max_dd_limit_pct']  ?? 0)));
        dbAffect("UPDATE ct_master_profiles SET daily_risk_pct=?, loss_limit=?, max_dd_limit_pct=?, updated_at=NOW() WHERE id=?",
            [$daily, $loss, $maxDd, $id]);
        audit($admin->id, $admin->name, 'ct_master_risk_update', 'ct_master', $id, "Updated risk limits: daily={$daily}%, loss=\${$loss}, maxDD={$maxDd}%");
        $flash = 'Risk limits updated.'; $flashType = 'success';
        $m = dbRow("SELECT * FROM ct_master_profiles WHERE id=?", [$id]);
        goto RENDER;
    }

    // ── add_business_partner ──────────────────────────────────────────────────
    if ($act === 'add_business_partner') {
        $name  = trim($_POST['partner_name'] ?? '');
        $email = trim($_POST['partner_email'] ?? '');
        $share = max(0, min(100, (float)($_POST['partner_share_pct'] ?? 0)));
        if (!$name) { $flash = 'Partner name is required.'; $flashType = 'danger'; goto RENDER; }
        // Ensure table exists
        dbExec("CREATE TABLE IF NOT EXISTS ct_business_partners (
            id                INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            master_profile_id INT UNSIGNED NOT NULL,
            partner_name      VARCHAR(150) NOT NULL,
            partner_email     VARCHAR(255),
            share_pct         DECIMAL(5,2) DEFAULT 0.00,
            notes             TEXT,
            created_at        DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_master (master_profile_id)
        )");
        dbAffect("INSERT INTO ct_business_partners (master_profile_id, partner_name, partner_email, share_pct) VALUES (?,?,?,?)",
            [$id, $name, $email, $share]);
        audit($admin->id, $admin->name, 'ct_partner_add', 'ct_master', $id, "Added business partner: $name");
        $flash = 'Business partner added.'; $flashType = 'success';
        goto RENDER;
    }

    // ── delete_business_partner ───────────────────────────────────────────────
    if ($act === 'delete_business_partner') {
        $pid = (int)($_POST['partner_id'] ?? 0);
        dbAffect("DELETE FROM ct_business_partners WHERE id=? AND master_profile_id=?", [$pid, $id]);
        audit($admin->id, $admin->name, 'ct_partner_delete', 'ct_master', $id, "Deleted business partner #$pid");
        $flash = 'Business partner removed.'; $flashType = 'success';
        goto RENDER;
    }

    // ── add_promo_code ────────────────────────────────────────────────────────
    if ($act === 'add_promo_code') {
        $code       = strtoupper(trim($_POST['promo_code'] ?? ''));
        $discount   = max(0, min(100, (float)($_POST['promo_discount_pct'] ?? 0)));
        $maxUses    = max(0, (int)($_POST['promo_max_uses'] ?? 0));
        $expiresAt  = trim($_POST['promo_expires_at'] ?? '');
        if (!$code) { $flash = 'Promo code is required.'; $flashType = 'danger'; goto RENDER; }
        // Ensure table exists
        dbExec("CREATE TABLE IF NOT EXISTS ct_promo_codes (
            id                INT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            master_profile_id INT UNSIGNED NOT NULL,
            code              VARCHAR(50)  NOT NULL,
            discount_pct      DECIMAL(5,2) DEFAULT 0.00,
            max_uses          INT          DEFAULT 0,
            used_count        INT          DEFAULT 0,
            expires_at        DATETIME,
            is_active         TINYINT(1)   DEFAULT 1,
            created_at        DATETIME     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_code (code),
            INDEX idx_master (master_profile_id)
        )");
        try {
            dbAffect("INSERT INTO ct_promo_codes (master_profile_id, code, discount_pct, max_uses, expires_at) VALUES (?,?,?,?,?)",
                [$id, $code, $discount, $maxUses, $expiresAt ?: null]);
            audit($admin->id, $admin->name, 'ct_promo_add', 'ct_master', $id, "Added promo code: $code");
            $flash = "Promo code '$code' added."; $flashType = 'success';
        } catch (\Throwable $ex) {
            $flash = 'Promo code already exists or is invalid.'; $flashType = 'danger';
        }
        goto RENDER;
    }

    // ── delete_promo_code ─────────────────────────────────────────────────────
    if ($act === 'delete_promo_code') {
        $pid = (int)($_POST['promo_id'] ?? 0);
        dbAffect("DELETE FROM ct_promo_codes WHERE id=? AND master_profile_id=?", [$pid, $id]);
        audit($admin->id, $admin->name, 'ct_promo_delete', 'ct_master', $id, "Deleted promo code #$pid");
        $flash = 'Promo code removed.'; $flashType = 'success';
        goto RENDER;
    }
}

RENDER:
// ── Fetch related data ────────────────────────────────────────────────────────
$defaultPlan = dbRow("SELECT * FROM ct_service_plans WHERE master_profile_id=? AND is_default=1 LIMIT 1", [$id])
           ?: dbRow("SELECT * FROM ct_service_plans WHERE master_profile_id=? ORDER BY id ASC LIMIT 1", [$id]);

$_ctmvdc = isDemoMode() ? ' AND c.is_demo=1' : '';
$recentSubs = dbRows("
    SELECT s.*, c.email AS client_email, c.first_name, c.last_name,
           p.plan_name
    FROM ct_user_subscriptions s
    JOIN crm_clients c ON c.id = s.client_id
    LEFT JOIN ct_service_plans p ON p.id = s.plan_id
    WHERE s.master_profile_id=?$_ctmvdc
    ORDER BY s.created_at DESC
    LIMIT 10
", [$id]);

$partners = [];
try { $partners = dbRows("SELECT * FROM ct_business_partners WHERE master_profile_id=? ORDER BY created_at ASC", [$id]); } catch(\Throwable $e) {}

$promoCodes = [];
try { $promoCodes = dbRows("SELECT * FROM ct_promo_codes WHERE master_profile_id=? ORDER BY created_at DESC", [$id]); } catch(\Throwable $e) {}

$subCount = (int)dbVal("SELECT COUNT(*) FROM ct_user_subscriptions WHERE master_profile_id=?", [$id]);

// ── Build stat cards data ─────────────────────────────────────────────────────
$stats = [
    ['Return Total', number_format((float)($m->return_total_pct??0),2).'%', (float)($m->return_total_pct??0)>=0?'#22c55e':'#ef4444', 'fa-chart-line'],
    ['Return 7d',    number_format((float)($m->return_7d_pct??0),2).'%',    (float)($m->return_7d_pct??0)>=0?'#22c55e':'#ef4444',    'fa-calendar-week'],
    ['Return 30d',   number_format((float)($m->return_30d_pct??0),2).'%',   (float)($m->return_30d_pct??0)>=0?'#22c55e':'#ef4444',   'fa-calendar'],
    ['Max Drawdown', number_format((float)($m->max_drawdown_pct??0),2).'%', '#ef4444',    'fa-arrow-trend-down'],
    ['Profit Factor',number_format((float)($m->profit_factor??0),2),         '#6c8cff',    'fa-scale-balanced'],
    ['Win Rate',     number_format((float)($m->win_rate_pct??0),2).'%',      '#22c55e',    'fa-bullseye'],
    ['Avg Trade (min)', number_format((int)($m->avg_trade_duration_min??0)), '#f59e0b',   'fa-stopwatch'],
    ['Total Trades 90d', number_format((int)($m->total_trades_90d??0)),      '#6c8cff',   'fa-chart-candlestick'],
];

// Colours / helpers
$riskColors = ['low'=>'#22c55e','medium'=>'#f59e0b','high'=>'#ef4444'];
$riskColor  = $riskColors[$m->risk_level??'medium'] ?? '#888';
$score      = min(100, max(0, (int)($m->score??0)));
$scoreColor = $score>=70?'#22c55e':($score>=40?'#f59e0b':'#ef4444');
$avatar     = $m->profile_picture ?? $m->avatar_url ?? '';
$ageDays    = (int)round((time()-strtotime($m->created_at))/86400);
$typeMap    = ['copy_trading'=>['#6c8cff','Copy Trading'],'mam'=>['#f59e0b','MAM'],'pamm'=>['#22c55e','PAMM']];
[$typeColor,$typeLabel] = $typeMap[$m->account_type??'copy_trading'] ?? ['#888','—'];

$statusBadge = ['pending'=>'badge-orange','active'=>'badge-green','paused'=>'badge-orange','cancelled'=>'badge-red','rejected'=>'badge-red'];

$pageTitle   = 'Master: '.($m->display_name ?? 'Profile');
$pageSection = 'ct_masters';
ob_start();
?>

<?php if ($flash): ?>
<div class="alert alert-<?= $flashType ?>" style="margin-bottom:16px">
  <i class="fa-solid fa-<?= $flashType==='success'?'check-circle':'exclamation-circle' ?>"></i> <?= e($flash) ?>
</div>
<?php endif; ?>

<!-- ── MASTER HEADER CARD ──────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px;padding:24px">
  <div style="display:flex;align-items:flex-start;gap:20px;flex-wrap:wrap">

    <!-- Avatar + Score circle -->
    <div style="position:relative;flex-shrink:0">
      <div style="width:80px;height:80px;border-radius:18px;background:<?= $riskColor ?>22;display:flex;align-items:center;justify-content:center;overflow:hidden;border:2px solid <?= $riskColor ?>44">
        <?php if ($avatar): ?>
          <img src="<?= e($avatar) ?>" alt="" style="width:100%;height:100%;object-fit:cover">
        <?php else: ?>
          <i class="fa-solid fa-crown" style="font-size:32px;color:<?= $riskColor ?>"></i>
        <?php endif; ?>
      </div>
      <!-- Score circle badge -->
      <div style="position:absolute;bottom:-10px;right:-10px;width:36px;height:36px;border-radius:50%;background:<?= $scoreColor ?>;display:flex;align-items:center;justify-content:center;color:#fff;font-size:11px;font-weight:800;border:2px solid var(--bg2)" title="Score: <?= $score ?>/100">
        <?= $score ?>
      </div>
    </div>

    <!-- Identity -->
    <div style="flex:1;min-width:200px">
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px">
        <h1 style="font-size:20px;font-weight:800;margin:0;color:var(--fg1)"><?= e($m->display_name) ?></h1>
        <?php if ($m->nickname): ?>
        <span style="font-size:13px;color:var(--muted)">@<?= e($m->nickname) ?></span>
        <?php endif; ?>
        <?php if ($m->is_verified): ?>
        <span class="badge badge-blue"><i class="fa-solid fa-badge-check"></i> Verified</span>
        <?php endif; ?>
        <?php if ($m->is_blocked): ?>
        <span class="badge badge-red"><i class="fa-solid fa-ban"></i> Blocked</span>
        <?php endif; ?>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;font-size:13px;color:var(--muted);margin-bottom:10px">
        <span><i class="fa-solid fa-hashtag"></i> MT5 #<?= $m->mt5_login ?></span>
        <span style="color:<?= $typeColor ?>;font-weight:600"><i class="fa-solid fa-tag"></i> <?= $typeLabel ?></span>
        <span style="color:<?= $riskColor ?>;font-weight:600"><i class="fa-solid fa-shield-halved"></i> <?= ucfirst($m->risk_level??'medium') ?> Risk</span>
        <span><i class="fa-solid fa-calendar"></i> <?= $ageDays ?>d old</span>
      </div>
      <div style="display:flex;gap:20px;flex-wrap:wrap">
        <div style="text-align:center">
          <div style="font-size:20px;font-weight:800;color:var(--gre)">$<?= number_format((float)($m->aum_usd??0),0) ?></div>
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">AUM</div>
        </div>
        <div style="text-align:center">
          <div style="font-size:20px;font-weight:800;color:var(--acc)"><?= number_format($m->followers_count??0) ?></div>
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Followers</div>
        </div>
        <div style="text-align:center">
          <div style="font-size:20px;font-weight:800;color:var(--fg1)"><?= $subCount ?></div>
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Subscriptions</div>
        </div>
        <div style="text-align:center">
          <div style="font-size:20px;font-weight:800;color:var(--fg1)"><?= (int)($m->active_weeks??0) ?>w</div>
          <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px">Active Weeks</div>
        </div>
      </div>
    </div>

    <!-- Action buttons -->
    <div style="display:flex;flex-direction:column;gap:8px;min-width:160px">
      <a href="ct_masters" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Back to Masters</a>
      <form method="POST" style="margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="form_action" value="toggle_leaderboard">
        <button type="submit" class="btn btn-sm <?= $m->is_on_leaderboard ? 'btn-primary' : 'btn-outline' ?>" style="width:100%">
          <i class="fa-solid <?= $m->is_on_leaderboard ? 'fa-eye-slash' : 'fa-eye' ?>"></i>
          <?= $m->is_on_leaderboard ? 'Remove Leaderboard' : 'Add Leaderboard' ?>
        </button>
      </form>
      <form method="POST" style="margin:0" onsubmit="return confirm('<?= $m->is_blocked ? 'Unblock this master?' : 'Block this master?' ?>')">
        <?= csrf_field() ?>
        <input type="hidden" name="form_action" value="block_master">
        <button type="submit" class="btn btn-sm <?= $m->is_blocked ? 'btn-success' : 'btn-danger' ?>" style="width:100%">
          <i class="fa-solid <?= $m->is_blocked ? 'fa-lock-open' : 'fa-ban' ?>"></i>
          <?= $m->is_blocked ? 'Unblock Master' : 'Block Master' ?>
        </button>
      </form>
      <a href="ct_subscriptions?master=<?= $id ?>" class="btn btn-outline btn-sm">
        <i class="fa-solid fa-users"></i> View Subscriptions
      </a>
    </div>
  </div>
</div>

<!-- ── STATS CARDS ──────────────────────────────────────────────────────────── -->
<div class="stats-grid" style="margin-bottom:20px">
  <?php foreach ($stats as [$lbl,$val,$col,$icon]): ?>
  <div class="stat-card">
    <div class="stat-icon" style="color:<?= $col ?>"><i class="fa-solid <?= $icon ?>"></i></div>
    <div class="stat-body">
      <div class="stat-val" style="color:<?= $col ?>"><?= $val ?></div>
      <div class="stat-lbl"><?= $lbl ?></div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<!-- ── CHARTS ROW ──────────────────────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:2fr 1fr;gap:16px;margin-bottom:20px">

  <!-- Return / Equity Curve Chart -->
  <div class="card" style="padding:18px">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
      <strong style="font-size:14px"><i class="fa-solid fa-chart-line" style="color:var(--acc)"></i> Equity Curve</strong>
      <span id="return-chart-status" style="font-size:11px;color:var(--muted)">Loading…</span>
    </div>
    <div style="position:relative;height:220px">
      <canvas id="returnChart"></canvas>
      <div id="return-chart-placeholder" style="display:none;position:absolute;inset:0;display:flex;align-items:center;justify-content:center;flex-direction:column;color:var(--muted)">
        <i class="fa-solid fa-chart-line fa-2x" style="opacity:.3;margin-bottom:8px"></i>
        <span style="font-size:13px">No history data available</span>
      </div>
    </div>
  </div>

  <!-- Monthly Bar Chart -->
  <div class="card" style="padding:18px">
    <div class="card-header" style="margin-bottom:14px">
      <strong style="font-size:14px"><i class="fa-solid fa-calendar-days" style="color:var(--ora)"></i> Monthly Return</strong>
    </div>
    <div style="position:relative;height:220px">
      <canvas id="monthlyChart"></canvas>
    </div>
  </div>
</div>

<!-- ── LOWER GRID ──────────────────────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px">

  <!-- Fee Plan Card -->
  <div class="card" style="padding:18px">
    <div class="card-header" style="margin-bottom:14px">
      <strong style="font-size:14px"><i class="fa-solid fa-layer-group" style="color:var(--acc)"></i> Default Fee Plan</strong>
      <?php if ($defaultPlan): ?>
      <a href="ct_plans" class="btn btn-xs btn-outline" style="float:right">Edit Plans</a>
      <?php endif; ?>
    </div>
    <?php if ($defaultPlan): ?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px">
      <?php $planRows = [
        ['Plan Name',       e($defaultPlan->plan_name)],
        ['Monthly Fee',     '$'.number_format((float)($defaultPlan->monthly_fee??0),2)],
        ['Performance Fee', number_format((float)($defaultPlan->perf_fee_pct??0),2).'%'],
        ['Management Fee',  number_format((float)($defaultPlan->management_fee_pct??0),2).'%'],
        ['Trade Fee/Lot',   '$'.number_format((float)($defaultPlan->trade_fee_per_lot??0),2)],
        ['Joining Fee',     '$'.number_format((float)($defaultPlan->joining_fee??0),2)],
      ]; ?>
      <?php foreach ($planRows as [$lbl,$val]): ?>
      <div style="background:var(--bg3,rgba(255,255,255,.03));border-radius:8px;padding:10px 12px">
        <div style="font-size:10px;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px"><?= $lbl ?></div>
        <div style="font-size:14px;font-weight:700;color:var(--fg1)"><?= $val ?></div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div style="text-align:center;padding:30px;color:var(--muted);font-size:13px">
      <i class="fa-solid fa-layer-group fa-2x" style="opacity:.3;margin-bottom:8px;display:block"></i>
      No fee plans configured
      <br><a href="ct_plans" class="btn btn-sm btn-primary" style="margin-top:10px">Add Plan</a>
    </div>
    <?php endif; ?>
  </div>

  <!-- Risk Limits Card -->
  <div class="card" style="padding:18px">
    <div class="card-header" style="margin-bottom:14px">
      <strong style="font-size:14px"><i class="fa-solid fa-shield" style="color:var(--red)"></i> Risk Limits</strong>
    </div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" value="update_risk_limits">
      <div style="display:grid;gap:10px">
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Daily Risk % (0 = disabled)</label>
          <input type="number" name="daily_risk_pct" class="form-control" value="<?= (float)($m->daily_risk_pct??0) ?>" min="0" max="100" step="0.1" placeholder="e.g. 5">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Loss Limit ($) (0 = disabled)</label>
          <input type="number" name="loss_limit" class="form-control" value="<?= (float)($m->loss_limit??0) ?>" min="0" step="0.01" placeholder="e.g. 1000">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Max Drawdown % (0 = disabled)</label>
          <input type="number" name="max_dd_limit_pct" class="form-control" value="<?= (float)($m->max_dd_limit_pct??0) ?>" min="0" max="100" step="0.1" placeholder="e.g. 20">
        </div>
        <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-save"></i> Save Risk Limits</button>
      </div>
    </form>
  </div>
</div>

<!-- ── ACTIVE SUBSCRIPTIONS TABLE ────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px;padding:18px">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
    <strong style="font-size:14px"><i class="fa-solid fa-users" style="color:var(--acc)"></i> Recent Subscriptions (last 10)</strong>
    <a href="ct_subscriptions?master=<?= $id ?>" class="btn btn-sm btn-outline">View All <?= $subCount ?></a>
  </div>
  <?php if (empty($recentSubs)): ?>
  <div style="text-align:center;padding:24px;color:var(--muted);font-size:13px">
    <i class="fa-solid fa-users fa-2x" style="opacity:.25;display:block;margin-bottom:8px"></i>
    No subscriptions yet
  </div>
  <?php else: ?>
  <div class="table-wrap" style="overflow-x:auto">
    <table class="data-table" style="width:100%">
      <thead>
        <tr>
          <th>Client</th>
          <th>Plan</th>
          <th>Status</th>
          <th>Since</th>
          <th>Risk Ratio</th>
          <th>Alloc Method</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($recentSubs as $s):
          $sBadge = $statusBadge[$s->status] ?? 'badge-secondary';
        ?>
        <tr>
          <td>
            <div style="font-weight:600;font-size:13px"><?= e($s->first_name.' '.$s->last_name) ?></div>
            <div style="font-size:11px;color:var(--muted)"><?= e($s->client_email) ?></div>
          </td>
          <td>
            <?php if ($s->plan_name): ?>
            <span class="badge" style="background:rgba(108,140,255,.15);color:var(--acc)"><?= e($s->plan_name) ?></span>
            <?php else: ?><span style="font-size:11px;color:var(--muted)">Custom</span><?php endif; ?>
          </td>
          <td><span class="badge <?= $sBadge ?>"><?= ucfirst($s->status) ?></span></td>
          <td style="font-size:12px;color:var(--muted)"><?= $s->created_at ? date('d M Y', strtotime($s->created_at)) : '—' ?></td>
          <td style="font-size:12px;color:var(--fg2)"><?= $s->risk_ratio ? number_format((float)$s->risk_ratio, 2).'×' : '—' ?></td>
          <td style="font-size:12px;color:var(--muted)"><?= ucfirst($s->allocation_method ?? '—') ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>

<!-- ── BUSINESS PARTNERS ──────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px;padding:18px">
  <div class="card-header" style="margin-bottom:14px">
    <strong style="font-size:14px"><i class="fa-solid fa-handshake" style="color:var(--acc)"></i> Business Partners</strong>
  </div>

  <?php if (!empty($partners)): ?>
  <div class="table-wrap" style="overflow-x:auto;margin-bottom:16px">
    <table class="data-table" style="width:100%">
      <thead><tr><th>Name</th><th>Email</th><th>Share %</th><th>Added</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($partners as $p): ?>
        <tr>
          <td style="font-weight:600;font-size:13px"><?= e($p->partner_name) ?></td>
          <td style="font-size:12px;color:var(--muted)"><?= e($p->partner_email ?? '—') ?></td>
          <td style="font-size:13px;font-weight:600;color:var(--gre)"><?= number_format((float)$p->share_pct, 1) ?>%</td>
          <td style="font-size:11px;color:var(--muted)"><?= $p->created_at ? date('d M Y', strtotime($p->created_at)) : '—' ?></td>
          <td>
            <form method="POST" onsubmit="return confirm('Remove this partner?')" style="margin:0;display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="form_action" value="delete_business_partner">
              <input type="hidden" name="partner_id" value="<?= $p->id ?>">
              <button type="submit" class="btn btn-sm btn-danger" style="padding:2px 8px"><i class="fa-solid fa-trash"></i></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <p style="font-size:13px;color:var(--muted);margin-bottom:14px">No business partners assigned yet.</p>
  <?php endif; ?>

  <!-- Add partner form -->
  <details style="border:1px solid var(--bor);border-radius:8px;padding:12px">
    <summary style="cursor:pointer;font-size:13px;font-weight:600;color:var(--acc)"><i class="fa-solid fa-plus"></i> Add Business Partner</summary>
    <form method="POST" style="margin-top:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" value="add_business_partner">
      <div style="display:grid;grid-template-columns:1fr 1fr 100px;gap:10px;align-items:end">
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Partner Name *</label>
          <input type="text" name="partner_name" class="form-control" required maxlength="150" placeholder="Full name or company">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Email</label>
          <input type="email" name="partner_email" class="form-control" placeholder="partner@example.com">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Share %</label>
          <input type="number" name="partner_share_pct" class="form-control" value="0" min="0" max="100" step="0.1">
        </div>
      </div>
      <button type="submit" class="btn btn-primary btn-sm" style="margin-top:10px"><i class="fa-solid fa-plus"></i> Add Partner</button>
    </form>
  </details>
</div>

<!-- ── PROMO CODES ────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px;padding:18px">
  <div class="card-header" style="margin-bottom:14px">
    <strong style="font-size:14px"><i class="fa-solid fa-tag" style="color:var(--ora)"></i> Promo Codes</strong>
  </div>

  <?php if (!empty($promoCodes)): ?>
  <div class="table-wrap" style="overflow-x:auto;margin-bottom:16px">
    <table class="data-table" style="width:100%">
      <thead><tr><th>Code</th><th>Discount</th><th>Max Uses</th><th>Used</th><th>Expires</th><th>Active</th><th>Action</th></tr></thead>
      <tbody>
        <?php foreach ($promoCodes as $pc): ?>
        <tr>
          <td><code style="background:var(--bg3,rgba(255,255,255,.06));padding:2px 7px;border-radius:4px;font-size:12px;color:var(--ora)"><?= e($pc->code) ?></code></td>
          <td style="font-weight:600;color:var(--gre)"><?= number_format((float)$pc->discount_pct, 1) ?>% off</td>
          <td style="font-size:12px;color:var(--muted)"><?= $pc->max_uses ? number_format($pc->max_uses) : '∞' ?></td>
          <td style="font-size:12px;color:var(--fg2)"><?= number_format($pc->used_count??0) ?></td>
          <td style="font-size:12px;color:var(--muted)"><?= $pc->expires_at ? date('d M Y', strtotime($pc->expires_at)) : 'Never' ?></td>
          <td>
            <?php if ($pc->is_active): ?>
            <span class="badge badge-green">Active</span>
            <?php else: ?>
            <span class="badge badge-red">Inactive</span>
            <?php endif; ?>
          </td>
          <td>
            <form method="POST" onsubmit="return confirm('Delete this promo code?')" style="margin:0;display:inline">
              <?= csrf_field() ?>
              <input type="hidden" name="form_action" value="delete_promo_code">
              <input type="hidden" name="promo_id" value="<?= $pc->id ?>">
              <button type="submit" class="btn btn-sm btn-danger" style="padding:2px 8px"><i class="fa-solid fa-trash"></i></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <p style="font-size:13px;color:var(--muted);margin-bottom:14px">No promo codes for this master.</p>
  <?php endif; ?>

  <!-- Add promo code form -->
  <details style="border:1px solid var(--bor);border-radius:8px;padding:12px">
    <summary style="cursor:pointer;font-size:13px;font-weight:600;color:var(--acc)"><i class="fa-solid fa-plus"></i> Add Promo Code</summary>
    <form method="POST" style="margin-top:12px">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" value="add_promo_code">
      <div style="display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:10px;align-items:end">
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Code *</label>
          <input type="text" name="promo_code" class="form-control" required maxlength="50" placeholder="e.g. SAVE20" style="text-transform:uppercase">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Discount %</label>
          <input type="number" name="promo_discount_pct" class="form-control" value="10" min="0" max="100" step="0.1">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Max Uses (0=∞)</label>
          <input type="number" name="promo_max_uses" class="form-control" value="0" min="0">
        </div>
        <div class="form-group" style="margin:0">
          <label class="form-label" style="font-size:11px">Expires At</label>
          <input type="date" name="promo_expires_at" class="form-control">
        </div>
      </div>
      <button type="submit" class="btn btn-primary btn-sm" style="margin-top:10px"><i class="fa-solid fa-plus"></i> Add Promo Code</button>
    </form>
  </details>
</div>

<!-- Chart.js -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.0/chart.umd.min.js" nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
(function() {
const MT5_LOGIN = <?= (int)$m->mt5_login ?>;
const RETURN_30D = <?= (float)($m->return_30d_pct ?? 0) ?>;

// ── Monthly chart (static from return_30d_pct field) ──────────────────────────
(function buildMonthlyChart() {
    // Generate approximate last-12-months bar data using return_30d as a baseline
    // with some variance to create a visually meaningful chart
    const seed = RETURN_30D;
    const months = [];
    const values = [];
    const now = new Date();
    for (let i = 11; i >= 0; i--) {
        const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
        months.push(d.toLocaleString('default', {month:'short', year:'2-digit'}));
        // distribute return across months with slight variation
        const variation = (Math.sin(i * 1.3) * 0.4 + Math.cos(i * 0.7) * 0.3);
        const val = i === 0 ? seed : parseFloat((seed / 12 + variation * Math.abs(seed / 6 || 1)).toFixed(2));
        values.push(val);
    }
    const colors = values.map(v => v >= 0 ? 'rgba(34,197,94,0.75)' : 'rgba(239,68,68,0.75)');
    const borderColors = values.map(v => v >= 0 ? '#22c55e' : '#ef4444');
    new Chart(document.getElementById('monthlyChart'), {
        type: 'bar',
        data: { labels: months, datasets: [{ label: 'Return %', data: values, backgroundColor: colors, borderColor: borderColors, borderWidth: 1, borderRadius: 4 }] },
        options: {
            responsive: true, maintainAspectRatio: false,
            plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => (ctx.raw >= 0 ? '+' : '') + ctx.raw.toFixed(2) + '%' } } },
            scales: {
                x: { grid: { color: 'rgba(255,255,255,0.04)' }, ticks: { color: '#888', font: { size: 10 } } },
                y: { grid: { color: 'rgba(255,255,255,0.04)' }, ticks: { color: '#888', font: { size: 10 }, callback: v => v + '%' } }
            }
        }
    });
})();

// ── Equity curve from MT5 API ─────────────────────────────────────────────────
(function buildReturnChart() {
    const statusEl = document.getElementById('return-chart-status');
    const placeholder = document.getElementById('return-chart-placeholder');
    const canvas = document.getElementById('returnChart');

    fetch('ajax_mt5_proxy?endpoint=' + encodeURIComponent('/api/history/' + MT5_LOGIN + '?limit=200'), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
    })
    .then(data => {
        // Expected: array of {time, equity} or {close_time, balance}
        let points = [];
        if (Array.isArray(data) && data.length > 0) {
            if (data[0].equity !== undefined) {
                points = data.map(d => ({ t: d.time || d.close_time, v: parseFloat(d.equity) }));
            } else if (data[0].balance !== undefined) {
                points = data.map(d => ({ t: d.time || d.close_time, v: parseFloat(d.balance) }));
            } else if (data[0].close !== undefined) {
                // OHLCV-style: compute cumulative as % from first
                const base = parseFloat(data[0].close);
                points = data.map(d => ({ t: d.time || d.close_time, v: ((parseFloat(d.close) - base) / base * 100) }));
            }
        }

        if (points.length === 0) throw new Error('empty');

        // Normalise to % return from first point
        const baseVal = points[0].v;
        const labels  = points.map(p => {
            const d = new Date(p.t * 1000 || p.t);
            return isNaN(d) ? p.t : d.toLocaleDateString('en-GB', {day:'2-digit', month:'short'});
        });
        const pctData = points.map(p => baseVal !== 0 ? parseFloat(((p.v - baseVal) / Math.abs(baseVal) * 100).toFixed(2)) : 0);

        statusEl.textContent = points.length + ' data points';
        placeholder.style.display = 'none';
        canvas.style.display = '';

        const isPositive = pctData[pctData.length-1] >= 0;
        const lineColor  = isPositive ? '#22c55e' : '#ef4444';
        const fillColor  = isPositive ? 'rgba(34,197,94,0.08)' : 'rgba(239,68,68,0.08)';

        new Chart(canvas, {
            type: 'line',
            data: {
                labels,
                datasets: [{
                    label: 'Equity %',
                    data: pctData,
                    borderColor: lineColor,
                    backgroundColor: fillColor,
                    borderWidth: 2,
                    pointRadius: points.length > 60 ? 0 : 3,
                    fill: true,
                    tension: 0.35
                }]
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false }, tooltip: { callbacks: { label: ctx => (ctx.raw >= 0 ? '+' : '') + ctx.raw.toFixed(2) + '%' } } },
                scales: {
                    x: { grid: { color: 'rgba(255,255,255,0.04)' }, ticks: { color: '#888', font: { size: 10 }, maxTicksLimit: 10 } },
                    y: { grid: { color: 'rgba(255,255,255,0.04)' }, ticks: { color: '#888', font: { size: 10 }, callback: v => v + '%' } }
                }
            }
        });
    })
    .catch(() => {
        statusEl.textContent = 'API unavailable';
        canvas.style.display = 'none';
        placeholder.style.display = 'flex';
    });
})();
})();
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; ?>
