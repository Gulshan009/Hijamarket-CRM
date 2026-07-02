<?php
require_once __DIR__.'/../../config.php';

// Demo mode requires a configured HMAC key; without one, refuse to run
// rather than fall back to a guessable shared secret.
$hmacKey = $_ENV['DEMO_HMAC_KEY'] ?? '';

// Check global demo toggle — default on (1) if setting not yet saved
if ($hmacKey === '' || setting('demo_mode_enabled', '1') !== '1') {
    $brand = defined('CRM_BRAND') ? CRM_BRAND : 'CRM';
    http_response_code(503);
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">
    <?php include __DIR__.'/../../_style.php'; ?>
    <title>Demo Unavailable — <?= e($brand) ?></title></head>
    <body style="margin:0;display:flex;align-items:center;justify-content:center;min-height:100vh;background:var(--bg);font-family:Inter,sans-serif">
    <div style="text-align:center;padding:40px">
      <i class="fa-solid fa-flask-vial" style="font-size:48px;color:var(--fg3);margin-bottom:16px;display:block"></i>
      <h2 style="margin:0 0 8px;color:var(--fg)">Demo Temporarily Unavailable</h2>
      <p style="color:var(--fg2);margin:0">The demo portal is currently disabled. Please contact us to arrange a walkthrough.</p>
    </div></body></html>
    <?php exit;
}

$ts = time();
function demoToken(string $portal, int $ts, string $key): string {
    return $ts.'|'.hash_hmac('sha256', $portal.'|'.$ts, $key);
}

$error = match($_GET['err'] ?? '') {
    'nodata'  => 'Demo data is not available yet. Please try again shortly.',
    'token'   => 'Invalid request. Please try again.',
    'expired' => 'Your demo session has expired. Start a new one below.',
    default   => '',
};
$expired = isset($_GET['expired']);

$brand = defined('CRM_BRAND') ? CRM_BRAND : 'ForexCRM';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<?php include __DIR__.'/../../_style.php'; ?>
<title>Try <?= e($brand) ?> — Live Demo</title>
<style>
body { margin:0; font-family:Inter,sans-serif; background:var(--bg); color:var(--fg); min-height:100vh; display:flex; flex-direction:column; align-items:center; justify-content:center; padding:32px 16px; }
.demo-wrap { max-width:820px; width:100%; }
.demo-hero { text-align:center; margin-bottom:48px; }
.demo-hero h1 { font-size:clamp(26px,5vw,42px); font-weight:800; margin:0 0 12px; color:var(--fg); }
.demo-hero p { font-size:16px; color:var(--fg2); margin:0; max-width:520px; display:inline-block; }
.demo-cards { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:20px; }
.demo-card { background:var(--card); border:1px solid var(--glass-bor); border-radius:16px; padding:28px 24px 24px; text-align:center; transition:transform .2s,box-shadow .2s; }
.demo-card:hover { transform:translateY(-4px); box-shadow:0 12px 32px rgba(0,0,0,.1); }
.demo-card .icon { width:56px; height:56px; border-radius:14px; display:flex; align-items:center; justify-content:center; font-size:22px; margin:0 auto 16px; }
.demo-card h3 { font-size:17px; font-weight:700; margin:0 0 8px; color:var(--fg); }
.demo-card p  { font-size:13px; color:var(--fg2); margin:0 0 20px; line-height:1.5; }
.btn-demo { display:block; width:100%; padding:11px; border:none; border-radius:10px; font-size:14px; font-weight:600; cursor:pointer; transition:background .2s,opacity .2s; }
.btn-demo:hover { opacity:.9; }
.features { margin-top:48px; display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:12px; }
.feat-item { background:var(--card); border:1px solid var(--glass-bor); border-radius:10px; padding:14px 16px; font-size:13px; color:var(--fg2); display:flex; align-items:center; gap:10px; }
.feat-item i { color:var(--acc); }
.alert-warn { background:var(--ora-g); border:1px solid var(--ora); color:var(--ora2); padding:12px 16px; border-radius:8px; font-size:13px; margin-bottom:24px; }
.demo-footer { margin-top:40px; text-align:center; font-size:12px; color:var(--fg3); }
</style>
</head>
<body>
<div class="demo-wrap">
  <div class="demo-hero">
    <div style="font-size:40px;margin-bottom:12px">🚀</div>
    <h1>Explore <?= e($brand) ?> Live</h1>
    <p>No signup required. Click any portal below to instantly explore the full system with realistic sample data.</p>
  </div>

  <?php if ($expired): ?>
  <div class="alert-warn"><i class="fa-solid fa-clock"></i> Your demo session expired after 2 hours. Start a fresh session below.</div>
  <?php elseif ($error): ?>
  <div class="alert-warn"><i class="fa-solid fa-triangle-exclamation"></i> <?= e($error) ?></div>
  <?php endif; ?>

  <div class="demo-cards">

    <!-- Admin Portal -->
    <div class="demo-card">
      <div class="icon" style="background:rgba(37,99,235,.1);color:#2563eb"><i class="fa-solid fa-user-shield"></i></div>
      <h3>Admin Portal</h3>
      <p>Full broker back-office: clients, deposits, withdrawals, KYC, copy trading, IB management, analytics & more.</p>
      <form method="post" action="/demo_login.php">
        <input type="hidden" name="portal" value="admin">
        <input type="hidden" name="_demo_token" value="<?= e(demoToken('admin',$ts,$hmacKey)) ?>">
        <button type="submit" class="btn-demo" style="background:#2563eb;color:#fff">Enter as Admin</button>
      </form>
    </div>

    <!-- Client Portal -->
    <div class="demo-card">
      <div class="icon" style="background:rgba(5,150,105,.1);color:#059669"><i class="fa-solid fa-user"></i></div>
      <h3>Client Portal</h3>
      <p>Trader dashboard: deposit, withdraw, trading history, copy trading, KYC documents, support tickets.</p>
      <form method="post" action="/demo_login.php">
        <input type="hidden" name="portal" value="client">
        <input type="hidden" name="_demo_token" value="<?= e(demoToken('client',$ts,$hmacKey)) ?>">
        <button type="submit" class="btn-demo" style="background:#059669;color:#fff">Enter as Client</button>
      </form>
    </div>

    <!-- IB Portal -->
    <div class="demo-card">
      <div class="icon" style="background:rgba(217,119,6,.1);color:#d97706"><i class="fa-solid fa-network-wired"></i></div>
      <h3>IB Portal</h3>
      <p>Introducing Broker dashboard: network tree, commissions, referral links, sub-IB management, reports.</p>
      <form method="post" action="/demo_login.php">
        <input type="hidden" name="portal" value="ib">
        <input type="hidden" name="_demo_token" value="<?= e(demoToken('ib',$ts,$hmacKey)) ?>">
        <button type="submit" class="btn-demo" style="background:#d97706;color:#fff">Enter as IB</button>
      </form>
    </div>

  </div>

  <div class="features">
    <div class="feat-item"><i class="fa-solid fa-check-circle"></i> All features unlocked</div>
    <div class="feat-item"><i class="fa-solid fa-clock"></i> 2-hour session</div>
    <div class="feat-item"><i class="fa-solid fa-shield-halved"></i> Read-only safe</div>
    <div class="feat-item"><i class="fa-solid fa-refresh"></i> Data resets daily</div>
    <div class="feat-item"><i class="fa-solid fa-lock"></i> No account needed</div>
  </div>

  <div class="demo-footer">
    Interested in a personalised walkthrough? <a href="mailto:<?= e(setting('support_email','sales@example.com')) ?>" style="color:var(--acc)">Contact us</a>
  </div>
</div>
</body>
</html>
