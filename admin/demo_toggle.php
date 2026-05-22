<?php
/**
 * Demo Mode Quick Toggle
 * Works regardless of current session type (demo or real admin).
 * Only non-demo admins (is_demo=0) can actually change the setting.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// Demo admins (is_demo=1) cannot change production settings
$canToggle = !($admin->is_demo ?? 0);

if ($canToggle && $_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $current = (string)dbVal("SELECT `value` FROM crm_settings WHERE `key`='demo_mode_enabled'");
    $new = ($current === '1') ? '0' : '1';
    _dbExec_real(
        "INSERT INTO crm_settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=?, updated_at=NOW()",
        ['demo_mode_enabled', $new, $new]
    );
    $msg = 'Demo mode ' . ($new === '1' ? 'enabled' : 'disabled') . ' successfully.';
    $msgType = $new === '1' ? 'success' : 'warning';
}

$demoOn = (string)dbVal("SELECT `value` FROM crm_settings WHERE `key`='demo_mode_enabled'") === '1';

$pageTitle = 'Demo Mode'; $pageSection = 'demo_toggle';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-flask"></i> Demo Mode</h1>
    <div class="breadcrumb"><a href="settings.php">Settings</a> / Demo Mode</div>
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-check"></i> <?= e($msg) ?></div>
<?php endif; ?>

<?php if (!$canToggle): ?>
<div class="alert alert-warning">
  <i class="fa-solid fa-triangle-exclamation"></i>
  You are logged in as a demo account and cannot change production settings.
  <a href="logout.php" style="color:inherit;font-weight:700;text-decoration:underline;margin-left:8px">Exit Demo →</a>
</div>
<?php endif; ?>

<div class="card" style="max-width:520px;border-top:3px solid <?= $demoOn ? 'var(--green,#22c55e)' : 'var(--red,#ef4444)' ?>">
  <div class="card-header"><h2><i class="fa-solid fa-flask" style="color:<?= $demoOn ? 'var(--green,#22c55e)' : 'var(--red,#ef4444)' ?>"></i> Demo Portal Status</h2></div>
  <div style="padding:24px">
    <div style="display:flex;align-items:center;gap:16px;margin-bottom:20px">
      <span style="font-size:48px"><?= $demoOn ? '🟢' : '🔴' ?></span>
      <div>
        <div style="font-size:22px;font-weight:700;color:<?= $demoOn ? 'var(--green,#22c55e)' : 'var(--red,#ef4444)' ?>">
          <?= $demoOn ? 'ENABLED' : 'DISABLED' ?>
        </div>
        <div style="font-size:13px;color:var(--fg2);margin-top:4px">
          <?php if ($demoOn): ?>
            Public demo is accessible at <a href="<?= e(ADMIN_URL) ?>/demo/" target="_blank" style="color:var(--acc)"><?= e(ADMIN_URL) ?>/demo/</a>
          <?php else: ?>
            The demo portal is currently unavailable to the public.
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($canToggle): ?>
    <form method="post">
      <?= csrf_field() ?>
      <button type="submit" class="btn <?= $demoOn ? 'btn-danger' : 'btn-success' ?>" style="width:100%;padding:14px;font-size:16px;font-weight:700">
        <i class="fa-solid fa-power-off"></i>
        <?= $demoOn ? 'Disable Demo Mode' : 'Enable Demo Mode' ?>
      </button>
    </form>
    <?php else: ?>
    <button class="btn btn-outline" style="width:100%;padding:14px;font-size:15px" disabled>
      <i class="fa-solid fa-lock"></i> Toggle unavailable in demo session
    </button>
    <?php endif; ?>

    <div style="margin-top:16px;font-size:12px;color:var(--fg3);line-height:1.6">
      <strong>What this controls:</strong> Whether the public demo portal at <code>/demo/</code> is accessible to prospects.
      Disabling it shows a "Demo Unavailable" message. It does <em>not</em> affect live admin/client/IB portals.
    </div>
  </div>
</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
