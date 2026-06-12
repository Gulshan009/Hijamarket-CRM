<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin('manager_api_tenants');
// Demo: page visible in view-only mode — create/edit/delete are blocked via demoBlock()

/* ── MT5 API helpers ────────────────────────────────────────────────────── */
$MT5_API_BASE  = rtrim(defined('MT5_API_URL') ? MT5_API_URL : 'http://localhost:5199', '/');
$MT5_ADMIN_KEY = defined('MT5_API_ADMIN_KEY') ? MT5_API_ADMIN_KEY : (getenv('MT5_API_ADMIN_KEY') ?: '');

function mt5api(string $method, string $path, ?array $body = null): array {
    global $MT5_API_BASE, $MT5_ADMIN_KEY;
    $ch = curl_init($MT5_API_BASE . $path);
    $headers = ['Content-Type: application/json', 'X-Admin-Key: '.$MT5_ADMIN_KEY];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 10,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'data' => $res ? (json_decode($res, true) ?? []) : []];
}

$msg = $msgType = '';
$newApiKey = null;

/* ── AJAX ──────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_ajax'])) {
    header('Content-Type: application/json');
    if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF']); exit; }
    demoBlock(); // blocks all AJAX writes in demo mode
    $act = $_POST['action'] ?? '';

    if ($act === 'set_status') {
        $r = mt5api('POST', '/api/tenants/'.(int)$_POST['id'].'/status', ['status' => $_POST['status'] ?? '']);
        echo json_encode(['ok' => $r['code']===200, 'msg' => $r['data']['message'] ?? $r['data']['error'] ?? '']);
        exit;
    }
    if ($act === 'rotate_key') {
        $r = mt5api('POST', '/api/tenants/'.(int)$_POST['id'].'/rotate-key');
        echo json_encode($r['code']===200
            ? ['ok'=>true, 'apiKey'=>$r['data']['apiKey'], 'msg'=>'Key rotated']
            : ['ok'=>false, 'msg'=>$r['data']['error']??'Error']);
        exit;
    }
    if ($act === 'reset_usage') {
        $r = mt5api('POST', '/api/tenants/'.(int)$_POST['id'].'/reset-usage');
        echo json_encode(['ok'=>$r['code']===200, 'msg'=>$r['data']['message']??$r['data']['error']??'']);
        exit;
    }
    if ($act === 'delete') {
        $r = mt5api('DELETE', '/api/tenants/'.(int)$_POST['id']);
        echo json_encode(['ok'=>$r['code']===200, 'msg'=>$r['data']['message']??$r['data']['error']??'']);
        exit;
    }
    if ($act === 'get_usage') {
        $r = mt5api('GET', '/api/tenants/'.(int)$_POST['id'].'/usage?limit=200');
        echo json_encode(['ok'=>$r['code']===200, 'data'=>$r['data']]);
        exit;
    }
    echo json_encode(['ok'=>false,'msg'=>'Unknown action']); exit;
}

/* ── Form: Create / Edit ────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['_ajax'])) {
    if (!csrf_check()) { $msg='CSRF error'; $msgType='danger'; goto RENDER; }
    if (demoBlock()) { $msg='View-only demo mode — tenant management is disabled.'; $msgType='warning'; goto RENDER; }
    $act = $_POST['form_action'] ?? '';

    $planId = trim($_POST['plan_id'] ?? 'basic');
    $addons = array_filter(['copytrade','risk'], fn($a) => !empty($_POST["addon_{$a}"]));
    if ($addons) $planId .= '+'.implode('+', $addons);

    // Parse IP whitelist — comma/newline separated, store as JSON array
    $rawIPs = trim($_POST['allowed_ips'] ?? '');
    $allowedIPs = null;
    if ($rawIPs) {
        $ips = array_values(array_filter(array_map('trim', preg_split('/[\n,]+/', $rawIPs))));
        $allowedIPs = $ips ? json_encode($ips) : null;
    }

    $body = [
        'name'               => trim($_POST['name']  ?? ''),
        'email'              => trim($_POST['email'] ?? ''),
        'company'            => trim($_POST['company'] ?? '') ?: null,
        'planId'             => $planId,
        'monthlyLimit'       => (int)($_POST['monthly_limit'] ?? 0) ?: null,
        'priceUsd'           => strlen(trim($_POST['price_usd']??'')) ? (float)$_POST['price_usd'] : null,
        'mt5Server'          => trim($_POST['mt5_server'] ?? '') ?: null,
        'mt5Login'           => (int)($_POST['mt5_login'] ?? 0) ?: null,
        'notes'              => trim($_POST['notes'] ?? '') ?: null,
        'expiresAt'          => !empty($_POST['expires_at']) ? $_POST['expires_at'].'T00:00:00Z' : null,
        'allowedIPs'         => $allowedIPs,
        'rateLimitPerMinute' => (int)($_POST['rate_limit_per_minute'] ?? 0) ?: null,
    ];

    if ($act === 'create') {
        $r = mt5api('POST', '/api/tenants', $body);
        if ($r['code'] === 200) {
            $newApiKey = $r['data']['apiKey'] ?? null;
            audit($admin->id, $admin->name, 'mapi_tenant_create', 'api_tenant', $r['data']['id']??0, "Created tenant: {$body['name']}");
            $msg = 'Tenant created successfully.'; $msgType = 'success';
        } else { $msg = $r['data']['error'] ?? 'API error ('.$r['code'].')'; $msgType = 'danger'; }
    } elseif ($act === 'edit') {
        $id = (int)($_POST['edit_id'] ?? 0);
        $r  = mt5api('PUT', "/api/tenants/{$id}", $body);
        if ($r['code'] === 200) {
            audit($admin->id, $admin->name, 'mapi_tenant_edit', 'api_tenant', $id, "Updated tenant: {$body['name']}");
            $msg = 'Tenant updated.'; $msgType = 'success';
        } else { $msg = $r['data']['error'] ?? 'API error ('.$r['code'].')'; $msgType = 'danger'; }
    }
}

RENDER:
$tenantsRes = mt5api('GET', '/api/tenants?limit=500');
$tenants    = $tenantsRes['code'] === 200 ? ($tenantsRes['data'] ?? []) : [];
$plansRes   = mt5api('GET', '/api/tenants/plans');
$plans      = $plansRes['code'] === 200  ? ($plansRes['data'] ?? [])  : [];
$summaryRes = mt5api('GET', '/api/tenants/usage/summary');
$summary    = $summaryRes['code'] === 200 ? ($summaryRes['data'] ?? []) : [];
$apiOnline  = $tenantsRes['code'] !== 0;

$pageTitle   = 'Manager API Tenants';
$pageSection = 'manager_api_tenants';
ob_start();
?>

<!-- Toast wrapper -->
<div class="toast-wrap" id="toastWrap"></div>

<?php if ($newApiKey): ?>
<div class="alert alert-success key-banner" style="align-items:flex-start;gap:14px;padding:20px 22px;flex-wrap:wrap">
  <i class="fa-solid fa-key" style="margin-top:3px;font-size:18px;flex-shrink:0"></i>
  <div style="flex:1;min-width:0">
    <strong>Tenant Created — Save This API Key Now</strong>
    <div style="font-size:12px;opacity:.85;margin-top:2px">Shown only once. Send it to the client securely — it cannot be retrieved again.</div>
    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:10px">
      <code><?= e($newApiKey) ?></code>
      <button class="btn btn-sm btn-success" onclick="copyToClip('<?= e($newApiKey) ?>',this)" style="flex-shrink:0">
        <i class="fa-solid fa-copy"></i> Copy Key
      </button>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>">
  <i class="fa-solid fa-<?= $msgType==='success'?'check-circle':'exclamation-circle' ?>"></i>
  <?= e($msg) ?>
</div>
<?php endif; ?>

<?php if (!$apiOnline): ?>
<div class="alert alert-warning">
  <i class="fa-solid fa-triangle-exclamation"></i>
  Cannot reach MT5WebAPI at <code><?= e($MT5_API_BASE) ?></code>. Check that the service is running.
</div>
<?php endif; ?>

<!-- ── Page header ────────────────────────────────────────────────────── -->
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-plug"></i> Manager API Tenants</h1>
    <div class="breadcrumb" style="margin-top:6px">Manage clients renting access to the MT5 Manager API</div>
  </div>
  <div class="page-hdr-right">
    <button class="btn btn-primary" onclick="openCreate()">
      <i class="fa-solid fa-plus"></i> New Tenant
    </button>
  </div>
</div>

<!-- ── Stats ──────────────────────────────────────────────────────────── -->
<div class="stats-grid">
  <div class="stat-card green">
    <div class="val"><?= (int)($summary['activeTenants']??0) ?></div>
    <div class="lbl">Active Tenants</div>
    <div class="sub"><?= (int)($summary['suspendedTenants']??0) ?> suspended</div>
    <i class="fa-solid fa-users stat-icon"></i>
  </div>
  <div class="stat-card">
    <div class="val">$<?= number_format((float)($summary['monthlyRevenue']??0),0) ?></div>
    <div class="lbl">Monthly Revenue</div>
    <div class="sub">Active subscriptions</div>
    <i class="fa-solid fa-coins stat-icon"></i>
  </div>
  <div class="stat-card orange">
    <div class="val"><?= number_format((int)($summary['callsToday']??0)) ?></div>
    <div class="lbl">Calls Today</div>
    <div class="sub">Across all tenants</div>
    <i class="fa-solid fa-bolt stat-icon"></i>
  </div>
  <div class="stat-card purple">
    <div class="val"><?= number_format((int)($summary['totalCallsThisMonth']??0)) ?></div>
    <div class="lbl">Calls This Month</div>
    <div class="sub">Current billing cycle</div>
    <i class="fa-solid fa-chart-line stat-icon"></i>
  </div>
</div>

<!-- ── Tenant table ───────────────────────────────────────────────────── -->
<div class="card" style="padding:0">
  <div class="table-wrap" style="border-radius:var(--r);overflow:hidden">
    <table>
      <thead>
        <tr>
          <th>#</th>
          <th>Client</th>
          <th>Plan</th>
          <th>Status</th>
          <th>Usage</th>
          <th>Price</th>
          <th>Expires</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($tenants)): ?>
        <tr><td colspan="8">
          <div class="empty">
            <i class="fa-solid fa-plug-circle-xmark"></i>
            <h3>No Tenants Yet</h3>
            <p>Click "New Tenant" to add the first API client.</p>
          </div>
        </td></tr>
        <?php endif; ?>
        <?php foreach ($tenants as $t):
          $pct = (float)($t['usagePct'] ?? 0);
          $barColor = $pct >= 90 ? 'var(--red)' : ($pct >= 70 ? 'var(--ora)' : 'var(--green)');
          $badgeClass = match($t['status'] ?? '') {
              'active'    => 'badge-green',
              'suspended' => 'badge-orange',
              'cancelled' => 'badge-red',
              default     => 'badge-secondary'
          };
          $expiresAt = !empty($t['expiresAt']) ? date('d M Y', strtotime($t['expiresAt'])) : '—';
          $isExpired = !empty($t['expiresAt']) && strtotime($t['expiresAt']) < time();
        ?>
        <tr>
          <td class="text-muted text-sm">#<?= (int)$t['id'] ?></td>
          <td>
            <div style="font-weight:600;font-size:13px"><?= e($t['name']) ?></div>
            <?php if (!empty($t['company'])): ?>
            <div class="text-muted text-xs"><?= e($t['company']) ?></div>
            <?php endif; ?>
            <div class="text-muted text-xs"><?= e($t['email']) ?></div>
          </td>
          <td><span class="badge badge-info badge-nd"><?= e($t['planId']) ?></span></td>
          <td>
            <span class="badge <?= $badgeClass ?>"><?= ucfirst($t['status'] ?? '') ?></span>
            <?php if (!empty($t['allowedIPs'])): ?>
            <span class="badge badge-info badge-nd" title="IP whitelist active" style="margin-left:4px"><i class="fa-solid fa-shield-halved"></i></span>
            <?php endif; ?>
            <?php if (!empty($t['rateLimitPerMinute'])): ?>
            <span class="badge badge-secondary badge-nd" title="Rate limit: <?= (int)$t['rateLimitPerMinute'] ?>/min" style="margin-left:4px"><i class="fa-solid fa-gauge"></i> <?= (int)$t['rateLimitPerMinute'] ?>/m</span>
            <?php endif; ?>
          </td>
          <td style="min-width:140px">
            <div style="display:flex;justify-content:space-between;font-size:11px;color:var(--fg2);margin-bottom:5px">
              <span><?= number_format((int)($t['callsThisMonth']??0)) ?> / <?= ($t['monthlyLimit']??0) < 0 ? '∞' : number_format((int)($t['monthlyLimit']??0)) ?></span>
              <span style="font-weight:700;color:<?= $barColor ?>"><?= $pct ?>%</span>
            </div>
            <?php if (($t['monthlyLimit']??0) > 0): ?>
            <div class="usage-bar">
              <div class="usage-bar-fill" style="width:<?= min(100,$pct) ?>%;background:<?= $barColor ?>"></div>
            </div>
            <?php endif; ?>
          </td>
          <td style="font-weight:600">$<?= number_format((float)($t['priceUsd']??0),0) ?>/mo</td>
          <td class="<?= $isExpired ? 'text-red' : 'text-muted' ?> text-sm"><?= $expiresAt ?></td>
          <td>
            <div class="tbl-actions">
              <button class="btn btn-xs btn-outline" title="Edit tenant" onclick='openEdit(<?= json_encode($t) ?>)'>
                <i class="fa-solid fa-pen"></i>
              </button>
              <button class="btn btn-xs btn-outline" title="View usage stats" onclick="showUsage(<?= (int)$t['id'] ?>, '<?= e($t['name'], ENT_QUOTES) ?>')">
                <i class="fa-solid fa-chart-line"></i>
              </button>
              <button class="btn btn-xs btn-outline" title="Rotate API key" onclick="rotateKey(<?= (int)$t['id'] ?>, '<?= e($t['name'], ENT_QUOTES) ?>')">
                <i class="fa-solid fa-rotate" style="color:var(--ora)"></i>
              </button>
              <?php if (($t['status']??'') === 'active'): ?>
              <button class="btn btn-xs btn-outline" title="Suspend access" onclick="setStatus(<?= (int)$t['id'] ?>,'suspended')" style="color:var(--ora)">
                <i class="fa-solid fa-pause"></i>
              </button>
              <?php else: ?>
              <button class="btn btn-xs btn-success" title="Activate" onclick="setStatus(<?= (int)$t['id'] ?>,'active')">
                <i class="fa-solid fa-play"></i>
              </button>
              <?php endif; ?>
              <button class="btn btn-xs btn-danger" title="Delete tenant permanently" onclick="deleteTenant(<?= (int)$t['id'] ?>,'<?= e($t['name'], ENT_QUOTES) ?>')">
                <i class="fa-solid fa-trash"></i>
              </button>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════
     CREATE / EDIT MODAL
     ══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="tenantModal" onclick="modalOverlayClose(event,'tenantModal')">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 id="modalTitle"><i class="fa-solid fa-plug"></i> New Tenant</h3>
      <button class="modal-close" onclick="closeModal('tenantModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <form method="post" id="tenantForm">
      <?= csrf_field() ?>
      <input type="hidden" name="form_action" id="formAction" value="create">
      <input type="hidden" name="edit_id"    id="editId"     value="">
      <div class="modal-body">

        <div class="form-row">
          <div class="form-group">
            <label>Client Name *</label>
            <input type="text" name="name" id="fName" class="form-control" required placeholder="John Smith / Acme Ltd">
          </div>
          <div class="form-group">
            <label>Email *</label>
            <input type="email" name="email" id="fEmail" class="form-control" required placeholder="client@example.com">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label>Company</label>
            <input type="text" name="company" id="fCompany" class="form-control" placeholder="Optional company name">
          </div>
          <div class="form-group">
            <label>Expires At</label>
            <input type="date" name="expires_at" id="fExpiresAt" class="form-control">
          </div>
        </div>

        <!-- Plan selection -->
        <div class="form-group">
          <label>Base Plan *</label>
          <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-top:4px">
            <?php
            $basePlans = array_filter($plans, fn($p) => !in_array($p['id'],['copytrade','risk']));
            foreach ($basePlans as $p):
              $desc = $p['monthlyLimit'] < 0 ? '∞ calls/mo' : number_format($p['monthlyLimit']).' calls/mo';
            ?>
            <label style="cursor:pointer;margin:0" for="plan_<?= $p['id'] ?>">
              <input type="radio" name="plan_id" id="plan_<?= $p['id'] ?>" value="<?= $p['id'] ?>"
                     style="display:none" class="plan-radio" onchange="updatePlanUI()">
              <div class="plan-opt" id="planopt_<?= $p['id'] ?>"
                   style="border:2px solid var(--bor);border-radius:10px;padding:14px 16px;transition:.2s;background:var(--inp)">
                <div style="font-weight:700;font-size:13px"><?= e($p['name']) ?></div>
                <div style="color:var(--acc);font-weight:700;font-size:16px;margin:4px 0">$<?= $p['priceUsd'] ?>/mo</div>
                <div style="font-size:11px;color:var(--fg2)"><?= $desc ?></div>
              </div>
            </label>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Add-ons -->
        <?php
        $addonPlans = array_filter($plans, fn($p) => in_array($p['id'],['copytrade','risk']));
        if ($addonPlans):
        ?>
        <div class="form-group">
          <label>Add-ons</label>
          <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:4px">
            <?php foreach ($addonPlans as $p): ?>
            <label class="toggle-wrap" style="margin:0">
              <input type="checkbox" name="addon_<?= $p['id'] ?>" id="addon_<?= $p['id'] ?>" value="1">
              <span class="toggle-lbl"><?= e($p['name']) ?><span class="toggle-hint">+$<?= $p['priceUsd'] ?>/mo</span></span>
            </label>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <div class="form-row cols3">
          <div class="form-group">
            <label>Monthly Limit</label>
            <input type="number" name="monthly_limit" id="fMonthlyLimit" class="form-control" placeholder="Blank = plan default" min="-1">
            <div class="form-hint">-1 = unlimited</div>
          </div>
          <div class="form-group">
            <label>Price (USD/mo)</label>
            <input type="number" name="price_usd" id="fPriceUsd" class="form-control" step="0.01" placeholder="Blank = plan default">
          </div>
          <div class="form-group">
            <label>MT5 Login (optional)</label>
            <input type="number" name="mt5_login" id="fMt5Login" class="form-control" placeholder="Manager login">
          </div>
        </div>

        <div class="form-group">
          <label>MT5 Server (optional)</label>
          <input type="text" name="mt5_server" id="fMt5Server" class="form-control" placeholder="e.g. trade.broker.com:443">
        </div>

        <div class="form-group">
          <label>Internal Notes</label>
          <textarea name="notes" id="fNotes" class="form-control" rows="2" placeholder="Notes visible only to admins…"></textarea>
        </div>

        <!-- ── Security settings ──────────────────────────────────────── -->
        <div style="border-top:1px solid var(--bor);padding-top:16px;margin-top:4px">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.7px;color:var(--muted);margin-bottom:12px">
            <i class="fa-solid fa-shield-halved"></i> Security
          </div>
          <div class="form-row">
            <div class="form-group">
              <label>IP Whitelist <span style="font-weight:400;text-transform:none;font-size:11px">(optional — comma or newline separated IPs/CIDRs)</span></label>
              <textarea name="allowed_ips" id="fAllowedIPs" class="form-control" rows="3"
                placeholder="Leave blank to allow all IPs&#10;e.g. 1.2.3.4, 10.0.0.0/8, 192.168.1.100"></textarea>
              <div class="form-hint">Supports IPv4, IPv6, and CIDR notation. One per line or comma-separated.</div>
            </div>
            <div class="form-group">
              <label>Rate Limit (requests/minute) <span style="font-weight:400;text-transform:none;font-size:11px">(0 = no limit)</span></label>
              <input type="number" name="rate_limit_per_minute" id="fRateLimit" class="form-control"
                     min="0" max="10000" placeholder="0 = no per-minute limit" value="0">
              <div class="form-hint">Caps how many API calls this tenant can make per minute. Use 0 to disable.</div>
            </div>
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('tenantModal')">Cancel</button>
        <button type="submit" class="btn btn-primary" id="saveBtn">
          <i class="fa-solid fa-plus"></i> Create Tenant
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════
     USAGE MODAL
     ══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="usageModal" onclick="modalOverlayClose(event,'usageModal')">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 id="usageTitle"><i class="fa-solid fa-chart-line"></i> Usage</h3>
      <button class="modal-close" onclick="closeModal('usageModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div id="usageBody" style="min-height:120px">
      <div style="text-align:center;padding:40px;color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin fa-2x"></i></div>
    </div>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════
     ROTATE KEY MODAL
     ══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="keyModal" onclick="modalOverlayClose(event,'keyModal')">
  <div class="modal">
    <div class="modal-header">
      <h3><i class="fa-solid fa-key"></i> New API Key</h3>
      <button class="modal-close" onclick="closeModal('keyModal')"><i class="fa-solid fa-xmark"></i></button>
    </div>
    <div class="alert alert-warning" style="margin-bottom:16px">
      <i class="fa-solid fa-triangle-exclamation"></i>
      Save this key now — it will <strong>never be shown again</strong>.
    </div>
    <code id="rotatedKey" style="display:block;padding:14px;font-size:13px;word-break:break-all;margin-bottom:12px"></code>
    <div class="modal-footer" style="margin-top:0;padding-top:0;border-top:none">
      <button class="btn btn-outline" onclick="closeModal('keyModal')">Close</button>
      <button class="btn btn-primary" onclick="copyToClip(document.getElementById('rotatedKey').textContent,this)">
        <i class="fa-solid fa-copy"></i> Copy Key
      </button>
    </div>
  </div>
</div>

<style>
/* ── Page-specific styles ─────────────────────────────────────────────── */
.modal-body { padding-bottom: 4px; }

/* Plan option cards */
.plan-opt { cursor: pointer; }
.plan-opt:hover { border-color: var(--acc) !important; background: var(--acc-g) !important; }

/* Rotate icon colour inside outline btn */
.btn-outline .fa-rotate { color: var(--ora); }

/* Usage progress bar (reuse progress class) */
.usage-bar { height: 5px; background: var(--bor); border-radius: 4px; overflow: hidden; margin-top: 4px; }
.usage-bar-fill { height: 100%; border-radius: 4px; transition: width .4s ease; }

/* API key banner code block */
.key-banner code { display: block; flex: 1; min-width: 200px; padding: 10px 16px; font-size: 13px; }
</style>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE, ENT_QUOTES) : '' ?>">
/* ── CSRF ─────────────────────────────────────────────────────────────── */
var CSRF_TOKEN = '<?= csrf_token() ?>';
var CSRF_NAME  = '_csrf';

/* ── Modal helpers ────────────────────────────────────────────────────── */
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
function modalOverlayClose(e, id) { if (e.target === document.getElementById(id)) closeModal(id); }

/* ── Plan UI ──────────────────────────────────────────────────────────── */
function updatePlanUI() {
    document.querySelectorAll('.plan-radio').forEach(function(r) {
        var opt = document.getElementById('planopt_' + r.value);
        if (!opt) return;
        if (r.checked) {
            opt.style.borderColor = 'var(--acc)';
            opt.style.background  = 'var(--acc-g)';
        } else {
            opt.style.borderColor = 'var(--bor)';
            opt.style.background  = 'var(--inp)';
        }
    });
}
// select basic on load
(function(){ var el=document.getElementById('plan_basic'); if(el){el.checked=true;updatePlanUI();} })();

/* ── Create ───────────────────────────────────────────────────────────── */
function openCreate() {
    document.getElementById('modalTitle').innerHTML = '<i class="fa-solid fa-plus"></i> New Tenant';
    document.getElementById('formAction').value = 'create';
    document.getElementById('editId').value    = '';
    document.getElementById('saveBtn').innerHTML = '<i class="fa-solid fa-plus"></i> Create Tenant';
    document.getElementById('tenantForm').reset();
    var el = document.getElementById('plan_basic');
    if (el) { el.checked = true; updatePlanUI(); }
    ['copytrade','risk'].forEach(function(a){ var cb=document.getElementById('addon_'+a); if(cb) cb.checked=false; });
    openModal('tenantModal');
}

/* ── Edit ─────────────────────────────────────────────────────────────── */
function openEdit(t) {
    document.getElementById('modalTitle').innerHTML = '<i class="fa-solid fa-pen"></i> Edit — ' + esc(t.name);
    document.getElementById('formAction').value = 'edit';
    document.getElementById('editId').value    = t.id;
    document.getElementById('saveBtn').innerHTML = '<i class="fa-solid fa-floppy-disk"></i> Save Changes';
    document.getElementById('fName').value         = t.name    || '';
    document.getElementById('fEmail').value        = t.email   || '';
    document.getElementById('fCompany').value      = t.company || '';
    document.getElementById('fNotes').value        = t.notes   || '';
    document.getElementById('fMt5Server').value    = t.mt5Server || '';
    document.getElementById('fMt5Login').value     = t.mt5Login  || '';
    document.getElementById('fMonthlyLimit').value = t.monthlyLimit > 0 ? t.monthlyLimit : '';
    document.getElementById('fPriceUsd').value     = t.priceUsd  || '';
    document.getElementById('fExpiresAt').value    = t.expiresAt ? t.expiresAt.substring(0,10) : '';

    // Security fields
    var ips = t.allowedIPs ? JSON.parse(t.allowedIPs || '[]') : [];
    document.getElementById('fAllowedIPs').value  = Array.isArray(ips) ? ips.join('\n') : '';
    document.getElementById('fRateLimit').value   = t.rateLimitPerMinute || 0;

    var parts = (t.planId || 'basic').split('+');
    var base  = parts[0];
    var el    = document.getElementById('plan_' + base);
    if (el) { el.checked = true; }
    updatePlanUI();
    ['copytrade','risk'].forEach(function(a){
        var cb = document.getElementById('addon_' + a);
        if (cb) cb.checked = parts.includes(a);
    });
    openModal('tenantModal');
}

/* ── Status toggle ────────────────────────────────────────────────────── */
function setStatus(id, status) {
    var label = status === 'active' ? 'activate' : 'suspend';
    if (!confirm('Are you sure you want to ' + label + ' this tenant?')) return;
    ajax({action:'set_status', id:id, status:status}, function(r) {
        if (r.ok) { toast(r.msg || 'Updated', 'success'); setTimeout(function(){location.reload()},800); }
        else toast(r.msg || 'Error', 'error');
    });
}

/* ── Rotate key ───────────────────────────────────────────────────────── */
function rotateKey(id, name) {
    if (!confirm('Rotate API key for "' + name + '"?\nThe old key will stop working immediately.')) return;
    ajax({action:'rotate_key', id:id}, function(r) {
        if (r.ok) {
            document.getElementById('rotatedKey').textContent = r.apiKey;
            openModal('keyModal');
        } else toast(r.msg || 'Error', 'error');
    });
}

/* ── Delete ───────────────────────────────────────────────────────────── */
function deleteTenant(id, name) {
    if (!confirm('Permanently delete tenant "' + name + '"?\nThis cannot be undone.')) return;
    ajax({action:'delete', id:id}, function(r) {
        if (r.ok) { toast('Tenant deleted', 'success'); setTimeout(function(){location.reload()},800); }
        else toast(r.msg || 'Error', 'error');
    });
}

/* ── Usage modal ──────────────────────────────────────────────────────── */
function showUsage(id, name) {
    document.getElementById('usageTitle').innerHTML = '<i class="fa-solid fa-chart-line"></i> Usage — ' + esc(name);
    document.getElementById('usageBody').innerHTML  = '<div style="text-align:center;padding:40px;color:var(--fg2)"><i class="fa-solid fa-spinner fa-spin fa-2x"></i></div>';
    openModal('usageModal');
    ajax({action:'get_usage', id:id}, function(r) {
        if (!r.ok) { document.getElementById('usageBody').innerHTML = '<div class="alert alert-danger"><i class="fa-solid fa-circle-xmark"></i> Could not load usage data.</div>'; return; }
        var d   = r.data;
        var pct = d.usagePct || 0;
        var bar = pct >= 90 ? 'var(--red)' : (pct >= 70 ? 'var(--ora)' : 'var(--green)');
        var lim = (d.monthlyLimit < 0) ? '∞' : fmt(d.monthlyLimit);

        var eRows = (d.byEndpoint || []).slice(0,12).map(function(e) {
            return '<tr><td><code>'+esc(e.endpoint)+'</code></td><td>'+fmt(e.calls)+'</td><td>'+e.avgMs+'ms</td></tr>';
        }).join('');

        var dRows = (d.byDay || []).map(function(e) {
            return '<tr><td>'+esc(e.date)+'</td><td>'+fmt(e.calls)+'</td></tr>';
        }).join('');

        document.getElementById('usageBody').innerHTML =
            '<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:20px">'
            +'  <div class="stat-card" style="margin:0"><div class="val">'+fmt(d.callsThisMonth)+'</div><div class="lbl">Calls This Month</div></div>'
            +'  <div class="stat-card" style="margin:0"><div class="val">'+lim+'</div><div class="lbl">Monthly Limit</div></div>'
            +'  <div class="stat-card" style="margin:0"><div class="val" style="color:'+bar+'">'+pct+'%</div><div class="lbl">Usage</div></div>'
            +'</div>'
            +'<div style="margin-bottom:20px">'
            +'  <div style="display:flex;justify-content:space-between;font-size:11px;color:var(--fg2);margin-bottom:6px"><span>Usage</span><span style="font-weight:700;color:'+bar+'">'+pct+'%</span></div>'
            +'  <div style="height:8px;background:var(--bor);border-radius:6px;overflow:hidden"><div style="width:'+Math.min(100,pct)+'%;height:100%;background:'+bar+';border-radius:6px;transition:.4s"></div></div>'
            +'</div>'
            +(eRows ? '<h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--fg2);margin-bottom:10px">Top Endpoints</h4>'
            +'<div class="table-wrap" style="margin-bottom:20px"><table><thead><tr><th>Endpoint</th><th>Calls</th><th>Avg Time</th></tr></thead><tbody>'+eRows+'</tbody></table></div>' : '')
            +(dRows ? '<h4 style="font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--fg2);margin-bottom:10px">Daily Calls</h4>'
            +'<div class="table-wrap"><table><thead><tr><th>Date</th><th>Calls</th></tr></thead><tbody>'+dRows+'</tbody></table></div>' : '');
    });
}

/* ── Utilities ────────────────────────────────────────────────────────── */
function ajax(data, cb) {
    data[CSRF_NAME] = CSRF_TOKEN;
    data['_ajax']   = 1;
    fetch(location.href, {
        method: 'POST',
        headers: {'Content-Type':'application/x-www-form-urlencoded'},
        body: new URLSearchParams(data)
    }).then(function(r){ return r.json(); }).then(cb).catch(function(){ toast('Network error','error'); });
}

function toast(msg, type) {
    var wrap = document.getElementById('toastWrap');
    var t    = document.createElement('div');
    t.className = 'toast toast-' + (type==='error'?'error':type==='success'?'success':type==='warning'?'warning':'info');
    t.innerHTML = '<i class="fa-solid fa-'+(type==='error'?'circle-xmark':type==='success'?'circle-check':'circle-info')+'"></i> ' + esc(msg);
    wrap.appendChild(t);
    setTimeout(function(){ if(t.parentNode) t.parentNode.removeChild(t); }, 4200);
}

function copyToClip(text, btn) {
    navigator.clipboard.writeText(text.trim()).then(function(){
        var orig = btn.innerHTML;
        btn.innerHTML = '<i class="fa-solid fa-check"></i> Copied!';
        setTimeout(function(){ btn.innerHTML = orig; }, 2000);
    });
}

function esc(str) {
    return String(str||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

function fmt(n) {
    return Number(n||0).toLocaleString();
}
</script>

<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
?>
