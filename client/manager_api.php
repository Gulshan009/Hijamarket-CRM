<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

/* ── MT5 API helpers ────────────────────────────────────────────────────── */
$MT5_API_BASE  = rtrim(defined('MT5_API_URL') ? MT5_API_URL : 'http://localhost:5199', '/');
$MT5_ADMIN_KEY = defined('MT5_API_ADMIN_KEY') ? MT5_API_ADMIN_KEY : (getenv('MT5_API_ADMIN_KEY') ?: '');

function mapiGet(string $path): array {
    global $MT5_API_BASE, $MT5_ADMIN_KEY;
    $ch = curl_init($MT5_API_BASE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['X-Admin-Key: '.$MT5_ADMIN_KEY],
        CURLOPT_TIMEOUT        => 8,
    ]);
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'data' => $res ? (json_decode($res, true) ?? []) : []];
}

/* ── Find tenant by client email ────────────────────────────────────────── */
$tenant = null;
$sumRes = mapiGet('/api/tenants/usage/summary');
if ($sumRes['code'] === 200) {
    foreach (($sumRes['data']['tenants'] ?? []) as $t) {
        if (strtolower($t['email'] ?? '') === strtolower($client->email ?? '')) {
            $tenant = $t;
            break;
        }
    }
}

$usage = null;
if ($tenant) {
    $ur = mapiGet('/api/tenants/'.(int)$tenant['id'].'/usage?limit=200');
    if ($ur['code'] === 200) $usage = $ur['data'];
}

$plansRes = mapiGet('/api/tenants/plans');
$plans    = [];
if ($plansRes['code'] === 200) {
    foreach ($plansRes['data'] as $p) $plans[$p['id']] = $p;
}

function planLabel(string $planId, array $plans): string {
    $names = array_filter(array_map(fn($p) => $plans[trim($p)]['name'] ?? ucfirst(trim($p)), explode('+', $planId)));
    return implode(' + ', $names);
}

$pageTitle   = 'API Access';
$pageSection = 'manager_api';
ob_start();
?>

<?php if (!$tenant): ?>
<!-- ── No tenant linked ────────────────────────────────────────────────── -->
<div class="page-hdr"><div><h1><i class="fa-solid fa-plug"></i> Manager API Access</h1></div></div>
<div class="card" style="text-align:center;padding:60px 32px">
  <i class="fa-solid fa-plug-circle-xmark" style="font-size:48px;opacity:.2;display:block;margin-bottom:18px;color:var(--fg2)"></i>
  <h3 style="font-size:16px;font-weight:700;margin-bottom:8px">No API Access Found</h3>
  <p style="color:var(--fg2);font-size:13px;max-width:400px;margin:0 auto 20px">
    Your account does not have an active Manager API subscription.<br>
    Contact your account manager to request access.
  </p>
  <a href="support" class="btn btn-primary"><i class="fa-solid fa-headset"></i> Contact Support</a>
</div>

<?php else:
  $pct = (float)($usage['usagePct'] ?? 0);
  $barColor = $pct >= 90 ? 'var(--red)' : ($pct >= 70 ? 'var(--ora)' : 'var(--green)');
  $planLabel = planLabel($tenant['planId'], $plans);
  $statusClass = match($tenant['status'] ?? '') {
      'active'    => 'badge-green',
      'suspended' => 'badge-orange',
      'cancelled' => 'badge-red',
      default     => 'badge-secondary'
  };
  $isExpired  = !empty($tenant['expiresAt']) && strtotime($tenant['expiresAt']) < time();
  $expiresStr = !empty($tenant['expiresAt']) ? date('d M Y', strtotime($tenant['expiresAt'])) : null;
?>

<!-- ── Page header ───────────────────────────────────────────────────── -->
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-plug"></i> Manager API Access</h1>
    <p style="font-size:12px;color:var(--fg2);margin-top:4px"><?= e($planLabel) ?></p>
  </div>
  <div class="page-hdr-right">
    <span class="badge <?= $statusClass ?>"><?= ucfirst($tenant['status'] ?? '') ?></span>
    <?php if ($expiresStr): ?>
    <span style="font-size:12px;color:var(--fg2)" class="<?= $isExpired?'text-red':'' ?>">
      <i class="fa-regular fa-calendar"></i>
      <?= $isExpired ? 'Expired' : 'Expires' ?>: <?= e($expiresStr) ?>
    </span>
    <?php endif; ?>
  </div>
</div>

<!-- ── Stats ─────────────────────────────────────────────────────────── -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:22px">
  <div class="stat-card">
    <div class="val" style="color:<?= $barColor ?>"><?= number_format((int)($usage['callsThisMonth']??0)) ?></div>
    <div class="lbl">Calls This Month</div>
  </div>
  <div class="stat-card">
    <div class="val"><?= ($usage['monthlyLimit']??0) < 0 ? '∞' : number_format((int)($usage['monthlyLimit']??0)) ?></div>
    <div class="lbl">Monthly Limit</div>
  </div>
  <div class="stat-card">
    <div class="val" style="color:<?= $barColor ?>"><?= $pct ?>%</div>
    <div class="lbl">Usage</div>
    <?php if (($usage['monthlyLimit']??0) > 0): ?>
    <div style="height:5px;background:var(--bor);border-radius:3px;margin-top:8px;overflow:hidden">
      <div style="width:<?= min(100,$pct) ?>%;height:100%;background:<?= $barColor ?>;border-radius:3px"></div>
    </div>
    <?php endif; ?>
  </div>
  <div class="stat-card">
    <div class="val"><?= e($tenant['planId']) ?></div>
    <div class="lbl">Plan</div>
  </div>
</div>

<!-- ── API Key ────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-key"></i> Your API Key</h2>
  </div>
  <p style="font-size:13px;color:var(--fg2);margin-bottom:14px">
    Include this key in every request as the <code>X-Api-Key</code> header.
  </p>
  <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
    <code style="flex:1;min-width:200px;padding:12px 16px;font-size:13px;letter-spacing:.05em;display:block">
      mapi_••••••••••••••••••••••••••••••••••••••••
    </code>
    <button class="btn btn-sm btn-outline" onclick="this.disabled=true;this.innerHTML='<i class=\'fa-solid fa-envelope\'></i> Contact admin';window.open('support?subject=API+Key+Request','_blank')">
      <i class="fa-solid fa-eye"></i> Reveal Key
    </button>
  </div>
  <div class="alert alert-info" style="margin-top:16px;margin-bottom:0">
    <i class="fa-solid fa-shield-halved"></i>
    Keep your API key private. Never expose it in frontend code. Contact support immediately if compromised.
  </div>
</div>

<!-- ── Quick Start ───────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header">
    <h2><i class="fa-solid fa-code"></i> Quick Start</h2>
    <a href="<?= e($MT5_API_BASE) ?>/swagger" target="_blank" class="btn btn-sm btn-outline">
      <i class="fa-solid fa-book-open"></i> Full API Docs
    </a>
  </div>
  <p style="font-size:12px;color:var(--fg2);margin-bottom:12px">Base URL: <code><?= e($MT5_API_BASE) ?></code></p>
  <pre style="background:var(--inp);border:1px solid var(--bor);border-radius:10px;padding:18px;font-size:12px;overflow-x:auto;line-height:1.7;color:var(--fg);font-family:'JetBrains Mono','Fira Code',monospace"><?= e('# Get account info
curl -H "X-Api-Key: YOUR_KEY" \
     '.$MT5_API_BASE.'/api/account/12345

# Get open positions
curl -H "X-Api-Key: YOUR_KEY" \
     '.$MT5_API_BASE.'/api/position/12345

# Get deal history (30 days)
curl -H "X-Api-Key: YOUR_KEY" \
     '.$MT5_API_BASE.'/api/deal/12345?days=30

# Balance deposit
curl -X POST -H "X-Api-Key: YOUR_KEY" -H "Content-Type: application/json" \
     -d \'{"login":12345,"amount":1000,"comment":"Deposit"}\' \
     '.$MT5_API_BASE.'/api/balance/deposit') ?></pre>
</div>

<?php if (!empty($usage['byEndpoint'])): ?>
<!-- ── Top Endpoints ──────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i> Top Used Endpoints</h2></div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr><th>Endpoint</th><th>Calls</th><th>Avg Response</th></tr>
      </thead>
      <tbody>
        <?php foreach (array_slice($usage['byEndpoint'], 0, 10) as $ep): ?>
        <tr>
          <td><code><?= e($ep['endpoint']) ?></code></td>
          <td><?= number_format((int)($ep['calls']??0)) ?></td>
          <td style="color:var(--fg2)"><?= (int)($ep['avgMs']??0) ?>ms</td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<!-- ── Plan Features ─────────────────────────────────────────────────── -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-list-check"></i> Your Plan Features</h2>
  </div>
  <?php
  $featureMap = [
      'basic'      => ['Account read (balance, equity, margin, P&L)', 'Open positions monitor', 'Deal & trade history', 'Symbol & live tick data', 'Account full profile'],
      'pro'        => ['All Basic features', 'User management (create / update / delete)', 'Balance deposit & withdrawal', 'Credit, bonus & correction ops', 'Account-to-account transfer', 'Trading reports', 'MT5 group management'],
      'trading'    => ['All Pro features', 'Market order execution (buy / sell)', 'Pending orders (limit / stop)', 'Position close', 'Order & deal deletion'],
      'enterprise' => ['All endpoints', 'Unlimited API calls', 'Priority support'],
      'copytrade'  => ['Copy trading engine control', 'Subscription management', 'Performance fee settlement', 'Admin fee management', 'Instant per-trade fees', 'Multi-broker copy trading'],
      'risk'       => ['Robot / EA detection', 'Scalping pattern analysis', 'Bulk account scan', 'Risk scoring dashboard'],
  ];
  $parts = explode('+', $tenant['planId']);
  foreach ($parts as $part):
      $part = trim($part);
      if (empty($featureMap[$part])) continue;
  ?>
  <div style="margin-bottom:20px">
    <div style="font-weight:700;font-size:13px;margin-bottom:10px;color:var(--fg)">
      <?= e($plans[$part]['name'] ?? ucfirst($part)) ?>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px">
      <?php foreach ($featureMap[$part] as $feat): ?>
      <div style="display:flex;align-items:center;gap:8px;font-size:13px;color:var(--fg2)">
        <i class="fa-solid fa-check" style="color:var(--green);width:16px;flex-shrink:0"></i>
        <?= e($feat) ?>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endforeach; ?>
  <div style="border-top:1px solid var(--bor);padding-top:14px;margin-top:4px;font-size:13px;color:var(--fg2)">
    Want to upgrade? <a href="support" style="color:var(--acc);font-weight:600">Contact your account manager</a>.
  </div>
</div>

<?php endif; ?>

<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
?>
