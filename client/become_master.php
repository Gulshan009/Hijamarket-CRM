<?php
/**
 * Client Portal — Apply to Become a Signal Provider (Master Trader)
 * Self-service form that creates a pending ct_master_profiles record.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Ensure master profiles table exists
try {
    dbExec("CREATE TABLE IF NOT EXISTS ct_master_profiles (
        id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        client_id       INT UNSIGNED NOT NULL,
        mt5_login       INT UNSIGNED NOT NULL,
        display_name    VARCHAR(100) NOT NULL,
        description     TEXT,
        strategy        VARCHAR(200) NOT NULL DEFAULT '',
        risk_level      ENUM('low','medium','high') NOT NULL DEFAULT 'medium',
        perf_fee_pct    DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        min_copy_amount DECIMAL(18,2) NOT NULL DEFAULT 100.00,
        is_public       TINYINT(1) NOT NULL DEFAULT 0,
        is_verified     TINYINT(1) NOT NULL DEFAULT 0,
        status          ENUM('pending','active','suspended','rejected') NOT NULL DEFAULT 'pending',
        followers       INT UNSIGNED NOT NULL DEFAULT 0,
        created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_client(client_id),
        INDEX idx_status(status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

// Check if already applied
$existing = dbRow("SELECT * FROM ct_master_profiles WHERE client_id=?", [$client->id]);

$msg = $msgType = '';

if (!$existing && $_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $mt5Login  = (int)($_POST['mt5_login'] ?? 0);
    $dispName  = trim($_POST['display_name'] ?? '');
    $desc      = trim($_POST['description'] ?? '');
    $strategy  = trim($_POST['strategy'] ?? '');
    $risk      = in_array($_POST['risk_level']??'', ['low','medium','high']) ? $_POST['risk_level'] : 'medium';
    $perfFee   = max(0, min(50, (float)($_POST['perf_fee_pct'] ?? 0)));
    $minCopy   = max(10, (float)($_POST['min_copy_amount'] ?? 100));

    if (!$mt5Login || !$dispName) { $msg = 'MT5 login and display name are required.'; $msgType = 'danger'; }
    else {
        // Verify MT5 login belongs to this client
        $acct = dbRow("SELECT id FROM crm_client_accounts WHERE client_id=? AND mt5_login=? AND status='active' LIMIT 1", [$client->id, $mt5Login]);
        if (!$acct && $client->mt5_login != $mt5Login) {
            $msg = 'This MT5 account is not linked to your profile.'; $msgType = 'danger';
        } else {
            try {
                dbExec("INSERT INTO ct_master_profiles (client_id,mt5_login,display_name,description,strategy,risk_level,perf_fee_pct,min_copy_amount,status) VALUES (?,?,?,?,?,?,?,?,'pending')",
                    [$client->id,$mt5Login,$dispName,$desc,$strategy,$risk,$perfFee,$minCopy]);
                notify('admin', 0, 'New Master Trader Application',
                    "{$client->first_name} {$client->last_name} applied to become a signal provider. MT5: #{$mt5Login}");
                fireEventNotification('ct_master_application', ['client_id'=>$client->id, 'mt5_login'=>$mt5Login, 'display_name'=>$dispName]);
                $existing = dbRow("SELECT * FROM ct_master_profiles WHERE client_id=?", [$client->id]);
                $msg = 'Your application has been submitted. We will review it within 1–2 business days.'; $msgType = 'success';
            } catch(\Throwable $e) {
                $msg = 'Error submitting application.'; $msgType = 'danger';
            }
        }
    }
}

// Client's MT5 accounts for the form
$clientAccounts = getClientAccounts($client->id);

$pageTitle = 'Become a Signal Provider'; $pageSection = 'become_master';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-medal"></i>Become a Signal Provider</h1>
    <div style="font-size:13px;color:var(--fg2)">Share your strategy with followers and earn performance fees</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<?php if($existing && $existing->status !== 'rejected'): ?>
<!-- Status Card -->
<div class="card">
  <div style="padding:24px">
    <?php if($existing->status === 'active'): ?>
    <div style="text-align:center;margin-bottom:20px">
      <i class="fa-solid fa-circle-check" style="font-size:48px;color:#10b981;margin-bottom:14px;display:block"></i>
      <div style="font-size:20px;font-weight:800;color:#10b981">You are a verified Signal Provider!</div>
      <div style="font-size:14px;color:var(--fg2);margin-top:8px">Your master profile is live and accepting followers.</div>
    </div>
    <?php elseif($existing->status === 'pending'): ?>
    <div style="text-align:center;margin-bottom:20px">
      <i class="fa-solid fa-clock" style="font-size:48px;color:#f59e0b;margin-bottom:14px;display:block"></i>
      <div style="font-size:20px;font-weight:800;color:#f59e0b">Application Under Review</div>
      <div style="font-size:14px;color:var(--fg2);margin-top:8px">Your application is being reviewed by our team. Typically takes 1–2 business days.</div>
    </div>
    <?php elseif($existing->status === 'suspended'): ?>
    <div style="text-align:center;margin-bottom:20px">
      <i class="fa-solid fa-circle-xmark" style="font-size:48px;color:#ef4444;margin-bottom:14px;display:block"></i>
      <div style="font-size:20px;font-weight:800;color:#ef4444">Account Suspended</div>
      <div style="font-size:14px;color:var(--fg2);margin-top:8px">Your signal provider account has been suspended. Please contact support.</div>
    </div>
    <?php endif; ?>

    <!-- Profile Summary -->
    <div style="background:var(--inp);border-radius:12px;padding:16px;max-width:500px;margin:0 auto">
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;font-size:13px">
        <div><div style="color:var(--fg2);font-size:11px;font-weight:600">Display Name</div><div style="font-weight:700"><?= e($existing->display_name) ?></div></div>
        <div><div style="color:var(--fg2);font-size:11px;font-weight:600">MT5 Login</div><div style="font-weight:700">#<?= $existing->mt5_login ?></div></div>
        <div><div style="color:var(--fg2);font-size:11px;font-weight:600">Risk Level</div><div style="font-weight:700;text-transform:capitalize"><?= $existing->risk_level ?></div></div>
        <div><div style="color:var(--fg2);font-size:11px;font-weight:600">Performance Fee</div><div style="font-weight:700"><?= $existing->perf_fee_pct ?>%</div></div>
        <div><div style="color:var(--fg2);font-size:11px;font-weight:600">Min Copy Amount</div><div style="font-weight:700"><?= money($existing->min_copy_amount) ?></div></div>
        <div><div style="color:var(--fg2);font-size:11px;font-weight:600">Followers</div><div style="font-weight:700"><?= $existing->followers ?></div></div>
      </div>
      <?php if($existing->status === 'active'): ?>
      <div style="margin-top:14px;display:flex;gap:10px">
        <a href="ct_leaderboard.php" class="btn btn-sm btn-primary"><i class="fa-solid fa-trophy"></i> View Leaderboard</a>
      </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php else: ?>
<!-- Application Form -->
<div class="grid-2" style="gap:16px">

<!-- Benefits -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-star"></i>Why Become a Signal Provider?</h2></div>
  <div style="padding:16px;display:flex;flex-direction:column;gap:14px">
    <?php foreach([
      ['fa-percent','Earn Performance Fees','Get paid a percentage of your followers\' profits automatically.'],
      ['fa-users','Build a Following','Top providers attract hundreds of followers and manage millions in AUM.'],
      ['fa-trophy','Leaderboard Visibility','Top-ranked providers are featured on the leaderboard seen by all clients.'],
      ['fa-shield-halved','Risk-Free Strategy','Your capital is not at risk — you trade your own account, followers copy you.'],
      ['fa-chart-line','Track Your Stats','Real-time performance dashboard showing RoR, MDD, P&L, followers.'],
    ] as [$ico,$title,$desc]): ?>
    <div style="display:flex;gap:12px;align-items:flex-start">
      <div style="width:40px;height:40px;border-radius:10px;background:var(--acc-g);display:flex;align-items:center;justify-content:center;flex-shrink:0;color:var(--acc)">
        <i class="fa-solid <?= $ico ?>"></i>
      </div>
      <div>
        <div style="font-weight:700;font-size:13.5px;margin-bottom:2px"><?= $title ?></div>
        <div style="font-size:12px;color:var(--fg2)"><?= $desc ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Submit Application</h2></div>
  <?php if($existing && $existing->status === 'rejected'): ?>
  <div style="padding:12px 16px;background:rgba(239,68,68,.08);border-bottom:1px solid rgba(239,68,68,.2)">
    <i class="fa-solid fa-circle-xmark" style="color:#ef4444"></i> Your previous application was rejected. You may reapply below.
  </div>
  <?php endif; ?>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?>
    <div class="form-group">
      <label class="form-label">MT5 Trading Account *</label>
      <select name="mt5_login" class="form-control" required>
        <option value="">— Select account —</option>
        <?php foreach($clientAccounts as $acc): ?>
        <option value="<?= $acc->mt5_login ?>">#<?= $acc->mt5_login ?><?= $acc->is_primary?' (Primary)':'' ?></option>
        <?php endforeach; ?>
        <?php if(!$clientAccounts && $client->mt5_login): ?>
        <option value="<?= $client->mt5_login ?>">#<?= $client->mt5_login ?></option>
        <?php endif; ?>
      </select>
      <small style="color:var(--fg2)">This is the account your followers will copy. Its trading history will be used for your performance stats.</small>
    </div>
    <div class="form-group">
      <label class="form-label">Display Name * <small style="color:var(--fg2)">(shown to followers)</small></label>
      <input type="text" name="display_name" class="form-control" required maxlength="100" placeholder="e.g. AlphaTrader, ScalpKing, GoldStrategist">
    </div>
    <div class="form-group">
      <label class="form-label">Strategy Description</label>
      <textarea name="description" class="form-control" rows="3" placeholder="Describe your trading style, risk approach, instruments traded, average holding period…" maxlength="500"></textarea>
    </div>
    <div class="form-group">
      <label class="form-label">Strategy Type</label>
      <input type="text" name="strategy" class="form-control" placeholder="e.g. Scalping, Swing Trading, Position Trading, News Trading" maxlength="200" list="strat-list">
      <datalist id="strat-list">
        <option>Scalping</option><option>Day Trading</option><option>Swing Trading</option>
        <option>Position Trading</option><option>News Trading</option><option>Grid Trading</option>
      </datalist>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label class="form-label">Risk Level</label>
        <select name="risk_level" class="form-control">
          <option value="low">🟢 Low Risk</option>
          <option value="medium" selected>🟡 Medium Risk</option>
          <option value="high">🔴 High Risk</option>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Performance Fee <small style="color:var(--fg2)">(%)</small></label>
        <input type="number" name="perf_fee_pct" class="form-control" min="0" max="50" step="0.5" value="10" placeholder="e.g. 10">
        <small style="color:var(--fg2)">% of follower profits. Max 50%.</small>
      </div>
    </div>
    <div class="form-group">
      <label class="form-label">Minimum Copy Amount <small style="color:var(--fg2)">(USD)</small></label>
      <input type="number" name="min_copy_amount" class="form-control" min="10" step="10" value="100">
    </div>
    <div style="background:rgba(37,99,235,.07);border-radius:8px;padding:12px 14px;font-size:12px;color:var(--fg2);margin-bottom:16px">
      <i class="fa-solid fa-info-circle" style="color:var(--acc)"></i>
      <strong>Review Process:</strong> Applications are reviewed within 1–2 business days. We verify trading history, risk metrics, and minimum trade duration before approval. <a href="help.php?cat=Copy+Trading" style="color:var(--acc)">Learn more →</a>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-paper-plane"></i> Submit Application</button>
  </form>
</div>

</div><!-- /grid -->
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
