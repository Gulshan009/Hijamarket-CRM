<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

// ── Look up any IB account for this client (by client_id, fallback by email) ──
$ibAccount = dbRow(
    "SELECT * FROM crm_ibs WHERE client_id=? AND client_id>0
     UNION
     SELECT * FROM crm_ibs WHERE client_id=0 AND email=?
     ORDER BY FIELD(status,'active','pending','suspended') LIMIT 1",
    [$client->id, $client->email]
);

// ── Handle IB application ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'apply_ib' && !$ibAccount) {
        $company    = trim($_POST['company']    ?? '');
        $experience = trim($_POST['experience'] ?? '');
        $reason     = trim($_POST['reason']     ?? '');

        if (!$experience) {
            $msg = 'Please select your trading experience level.';
            $msgType = 'danger';
        } else {
            // Generate unique referral code
            do {
                $initials = strtoupper(
                    substr(preg_replace('/[^A-Za-z]/', '', $client->first_name ?? ''), 0, 2) .
                    substr(preg_replace('/[^A-Za-z]/', '', $client->last_name  ?? ''), 0, 2)
                );
                $code = ($initials ?: 'IB') . mt_rand(1000, 9999);
            } while (dbVal("SELECT id FROM crm_ibs WHERE referral_code=?", [$code]));

            $notes   = "Applied from client portal. Experience: $experience." . ($reason ? " Reason: $reason" : '');

            // If this client was itself referred by an IB, set that IB as parent
            $parentId = (int)($client->ib_id ?? 0);

            $ibId = dbExec(
                "INSERT INTO crm_ibs
                    (email, password, name, phone, country, company, referral_code,
                     commission_type, parent_ib_id, status, client_id, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'lot', ?, 'pending', ?, ?)",
                [
                    $client->email,
                    password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT),
                    trim(($client->first_name ?? '') . ' ' . ($client->last_name ?? '')),
                    $client->phone   ?? '',
                    $client->country ?? '',
                    $company,
                    $code,
                    $parentId,
                    $client->id,
                    $notes,
                ]
            );

            notify('admin', 0, 'New IB Application',
                "{$client->first_name} {$client->last_name} applied to become an IB partner.",
                ADMIN_URL.'/ibs');
            notify('client', $client->id, 'IB Application Received',
                'Your IB partnership application has been submitted. We will review it within 1-2 business days.',
                'ib_apply.php');

            $ibAccount = dbRow("SELECT * FROM crm_ibs WHERE id=?", [$ibId]);
            $msg = 'Your IB application has been submitted! We will review it within 1-2 business days and notify you by email.';
            $msgType = 'success';
        }
    }
}

$pageTitle  = 'IB Partnership';
$pageSection = 'ib_apply';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-handshake"></i>IB Partnership</h1>
    <div class="breadcrumb">Become an Introducing Broker and earn commissions on every referral</div>
  </div>
  <?php if ($ibAccount && $ibAccount->status === 'active'): ?>
  <a href="ib_portal_access.php" class="btn btn-primary" style="padding:10px 22px">
    <i class="fa-solid fa-arrow-right-to-bracket"></i> Open IB Portal
  </a>
  <?php endif; ?>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>" style="margin-bottom:18px">
  <i class="fa-solid fa-circle-info"></i> <?= e($msg) ?>
</div>
<?php endif; ?>

<?php if ($ibAccount): ?>

  <?php if ($ibAccount->status === 'active'): ?>
  <!-- ═══ ACTIVE IB ══════════════════════════════════════════════════════════ -->
  <?php
    $ibClientCount = (int)dbVal("SELECT COUNT(*) FROM crm_clients WHERE ib_id=?", [$ibAccount->id]);
    $ibPending     = (float)$ibAccount->total_commission - (float)$ibAccount->withdrawn_commission;
  ?>
  <div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(145px,1fr));margin-bottom:18px">
    <div class="stat-card green">
      <div class="val"><?= e($ibAccount->referral_code) ?></div>
      <div class="lbl">Referral Code</div>
    </div>
    <div class="stat-card">
      <div class="val"><?= number_format((float)$ibAccount->commission_rate, 2) ?>%</div>
      <div class="lbl">Commission Rate</div>
    </div>
    <div class="stat-card green">
      <div class="val"><?= money((float)$ibAccount->total_commission) ?></div>
      <div class="lbl">Total Earned</div>
    </div>
    <div class="stat-card orange">
      <div class="val"><?= money(max(0, $ibPending)) ?></div>
      <div class="lbl">Available</div>
    </div>
    <div class="stat-card purple">
      <div class="val"><?= $ibClientCount ?></div>
      <div class="lbl">My Clients</div>
    </div>
  </div>

  <div class="card" style="margin-bottom:18px">
    <div class="card-header">
      <h2><i class="fa-solid fa-circle-check" style="color:#22c55e"></i> IB Account Active</h2>
      <a href="ib_portal_access.php" class="btn btn-primary">
        <i class="fa-solid fa-arrow-right-to-bracket"></i> Enter Full IB Portal
      </a>
    </div>
    <div style="padding:8px 0 6px">
      <p style="color:var(--fg2);font-size:14px;margin-bottom:16px">
        Access the full IB partner portal to manage clients, track commissions, share referral links, and request payouts.
      </p>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px">
        <a href="ib_portal_access.php?goto=index" class="btn btn-outline" style="text-align:center;padding:14px">
          <i class="fa-solid fa-gauge" style="display:block;font-size:22px;margin-bottom:5px;color:var(--acc)"></i>
          <span style="font-size:12px">Dashboard</span>
        </a>
        <a href="ib_portal_access.php?goto=commissions" class="btn btn-outline" style="text-align:center;padding:14px">
          <i class="fa-solid fa-coins" style="display:block;font-size:22px;margin-bottom:5px;color:#f59e0b"></i>
          <span style="font-size:12px">Commissions</span>
        </a>
        <a href="ib_portal_access.php?goto=clients" class="btn btn-outline" style="text-align:center;padding:14px">
          <i class="fa-solid fa-users" style="display:block;font-size:22px;margin-bottom:5px;color:#6c8cff"></i>
          <span style="font-size:12px">My Clients</span>
        </a>
        <a href="ib_portal_access.php?goto=links" class="btn btn-outline" style="text-align:center;padding:14px">
          <i class="fa-solid fa-link" style="display:block;font-size:22px;margin-bottom:5px;color:#22c55e"></i>
          <span style="font-size:12px">Referral Links</span>
        </a>
        <a href="ib_portal_access.php?goto=withdrawal" class="btn btn-outline" style="text-align:center;padding:14px">
          <i class="fa-solid fa-upload" style="display:block;font-size:22px;margin-bottom:5px;color:#e09028"></i>
          <span style="font-size:12px">Withdraw</span>
        </a>
        <a href="ib_portal_access.php?goto=reports" class="btn btn-outline" style="text-align:center;padding:14px">
          <i class="fa-solid fa-chart-bar" style="display:block;font-size:22px;margin-bottom:5px;color:#a78bfa"></i>
          <span style="font-size:12px">Reports</span>
        </a>
      </div>
    </div>
  </div>

  <?php elseif ($ibAccount->status === 'pending'): ?>
  <!-- ═══ PENDING APPLICATION ════════════════════════════════════════════════ -->
  <div class="card" style="max-width:600px;margin:0 auto;text-align:center">
    <div style="padding:44px 28px">
      <i class="fa-solid fa-clock-rotate-left" style="font-size:52px;color:#f59e0b;margin-bottom:18px;display:block"></i>
      <h2 style="margin-bottom:10px">Application Under Review</h2>
      <p style="color:var(--fg2);font-size:14px;max-width:400px;margin:0 auto 22px;line-height:1.6">
        Your IB application has been submitted and is currently under review by our team.
        This usually takes 1–2 business days.
      </p>
      <div class="info-table" style="text-align:left;max-width:360px;margin:0 auto 22px">
        <div class="info-row"><div class="info-key">Referral Code</div><div class="info-val"><code><?= e($ibAccount->referral_code) ?></code></div></div>
        <div class="info-row"><div class="info-key">Applied</div><div class="info-val"><?= date('d M Y, H:i', strtotime($ibAccount->created_at)) ?></div></div>
        <div class="info-row"><div class="info-key">Status</div><div class="info-val"><?= badge($ibAccount->status) ?></div></div>
      </div>
      <p style="font-size:13px;color:var(--fg2)">
        <i class="fa-solid fa-envelope" style="margin-right:6px"></i>
        You will receive an email notification once your application is approved.
      </p>
    </div>
  </div>

  <?php elseif ($ibAccount->status === 'suspended'): ?>
  <!-- ═══ SUSPENDED ══════════════════════════════════════════════════════════ -->
  <div class="alert alert-danger">
    <i class="fa-solid fa-ban"></i>
    Your IB account has been suspended. Please <a href="support.php" style="color:#fff;text-decoration:underline">contact support</a> for assistance.
  </div>

  <?php endif; ?>

<?php else: ?>
<!-- ═══════════════════════════════════════════════════════════════════════════
     NO IB ACCOUNT — benefits + application form
     ═══════════════════════════════════════════════════════════════════════════ -->

<div class="grid-2col" style="gap:20px;align-items:start">

  <!-- Benefits panel -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-star" style="color:#f59e0b"></i> Why Become an IB?</h2></div>
    <div>
      <?php $perks = [
        ['fa-coins',    '#f59e0b', 'Earn Commission Per Trade', 'Earn a commission for every lot traded and every deposit made by your referred clients — up to 20 levels deep.'],
        ['fa-users',    '#6c8cff', 'Unlimited Client Referrals','No cap on how many clients you can refer or how much you can earn.'],
        ['fa-chart-bar','#22c55e', 'Real-Time Dashboard',       'Track all clients, commissions, and payouts in a dedicated IB partner portal.'],
        ['fa-link',     '#e09028', 'Shareable Referral Links',  'Get a unique referral URL and marketing materials to promote your network online.'],
        ['fa-sitemap',  '#a78bfa', 'Multi-Level IB Network',    'Build a downline of sub-IBs and earn commissions on their clients too.'],
      ];
      foreach ($perks as [$icon, $color, $title, $desc]): ?>
      <div style="display:flex;gap:14px;padding:14px 4px;border-bottom:1px solid var(--bor)">
        <i class="fa-solid <?= $icon ?>" style="font-size:20px;color:<?= $color ?>;flex-shrink:0;margin-top:2px;width:22px;text-align:center"></i>
        <div>
          <div style="font-weight:600;font-size:13px;margin-bottom:2px"><?= $title ?></div>
          <div style="font-size:12px;color:var(--fg2);line-height:1.5"><?= $desc ?></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Application form -->
  <div class="card">
    <div class="card-header">
      <h2><i class="fa-solid fa-file-signature"></i>Apply for IB Partnership</h2>
    </div>
    <div style="padding:4px 0 8px">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="apply_ib">

        <div class="form-group">
          <label>
            <i class="fa-solid fa-building"></i> Company / Business Name
            <span style="font-size:11px;color:var(--fg2);margin-left:4px">(Optional)</span>
          </label>
          <input type="text" name="company" class="form-control"
            placeholder="e.g. ABC Trading Ltd"
            value="<?= e($_POST['company'] ?? '') ?>">
        </div>

        <div class="form-group">
          <label><i class="fa-solid fa-chart-line"></i> Trading / IB Experience *</label>
          <select name="experience" class="form-control" required>
            <option value="">— Select experience level —</option>
            <option value="beginner"     <?= ($_POST['experience'] ?? '') === 'beginner'     ? 'selected' : '' ?>>Less than 1 year</option>
            <option value="intermediate" <?= ($_POST['experience'] ?? '') === 'intermediate' ? 'selected' : '' ?>>1–3 years</option>
            <option value="experienced"  <?= ($_POST['experience'] ?? '') === 'experienced'  ? 'selected' : '' ?>>3–5 years</option>
            <option value="professional" <?= ($_POST['experience'] ?? '') === 'professional' ? 'selected' : '' ?>>5+ years (Professional)</option>
          </select>
        </div>

        <div class="form-group">
          <label>
            <i class="fa-solid fa-comment"></i> Tell us your plan
            <span style="font-size:11px;color:var(--fg2);margin-left:4px">(Optional)</span>
          </label>
          <textarea name="reason" class="form-control" rows="3"
            placeholder="Describe how you plan to attract and support clients…"><?= e($_POST['reason'] ?? '') ?></textarea>
        </div>

        <div style="background:rgba(108,140,255,0.07);border:1px solid rgba(108,140,255,0.18);border-radius:8px;padding:12px 14px;font-size:12px;color:var(--fg2);margin-bottom:20px;line-height:1.6">
          <i class="fa-solid fa-circle-info" style="color:#6c8cff;margin-right:6px"></i>
          Applications are reviewed within 1–2 business days. Once approved, you can access the full IB portal directly from your client dashboard.
        </div>

        <button type="submit" class="btn btn-primary" style="min-width:200px;padding:13px;font-size:14px">
          <i class="fa-solid fa-paper-plane"></i> Submit Application
        </button>
      </form>
    </div>
  </div>

</div><!-- /grid -->

<?php endif; ?>

<?php
$content = ob_get_clean();
include __DIR__ . '/_layout.php';
