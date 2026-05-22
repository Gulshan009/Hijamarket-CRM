<?php
/**
 * Client Portal — Refer a Friend
 * Each client gets a personal referral URL. If they're also an IB,
 * they see their full IB referral stats here too.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// Reload client to pick up ref_code and other new fields not in _auth.php SELECT
$client = dbRow("SELECT id,email,first_name,last_name,mt5_login,ref_code FROM crm_clients WHERE id=?", [$client->id]);

// Generate or fetch this client's personal referral code
if (empty($client->ref_code)) {
    $code = 'C'.strtoupper(base_convert((string)$client->id, 10, 36)).substr(md5($client->id.$client->email), 0, 4);
    try {
        dbAffect("UPDATE crm_clients SET ref_code=? WHERE id=?", [$code, $client->id]);
        $client->ref_code = $code;
    } catch(\Throwable $e) {
        $client->ref_code = $code; // use in-memory even if save failed
    }
}

$_baseUrl = defined('USER_URL') ? rtrim(USER_URL, '/') : ('https://'.($_SERVER['HTTP_HOST']??'localhost'));
// Strip /client suffix to get root URL
$_rootUrl = preg_replace('#/client$#', '', $_baseUrl);
$refUrl   = $_rootUrl.'/client/register.php?ref='.$client->ref_code;
$ibPortal = $_rootUrl.'/ib/register.php?ref='.$client->ref_code;

// Referred clients list
$referredClients = [];
try {
    $referredClients = dbRows(
        "SELECT r.*, c.first_name, c.last_name, c.email, c.kyc_status, c.status AS client_status, c.created_at AS reg_at,
                (SELECT COALESCE(SUM(d.amount),0) FROM crm_deposits d WHERE d.client_id=c.id AND d.status='approved') AS total_dep
         FROM crm_client_referrals r
         JOIN crm_clients c ON c.id = r.referred_id
         WHERE r.referrer_id=?
         ORDER BY r.created_at DESC",
        [$client->id]
    );
} catch(\Throwable $e) {}

// Also record referral if this session came in via a ?ref= link to register
// (handled in register.php — crm_client_referrals insert happens there)

// Stats
$totalReferred = count($referredClients);
$totalFunded   = count(array_filter($referredClients, fn($r) => (float)$r->total_dep > 0));
$totalDeposited = array_sum(array_map(fn($r) => (float)$r->total_dep, $referredClients));

// IB info if this client is also an IB
$clientIb = null;
try {
    $clientIb = dbRow("SELECT * FROM crm_ibs WHERE (client_id=? AND client_id>0) OR (client_id=0 AND email=?) LIMIT 1",
        [$client->id, $client->email]);
} catch(\Throwable $e) {}

$pageTitle = 'Refer a Friend'; $pageSection = 'referral';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-user-plus"></i>Refer a Friend</h1>
    <div style="font-size:13px;color:var(--fg2)">Share your referral link and earn rewards for every friend who joins</div>
  </div>
</div>

<!-- Referral Link Card -->
<div class="card" style="margin-bottom:16px">
  <div style="padding:20px 24px">
    <div style="display:grid;grid-template-columns:1fr auto;gap:16px;align-items:center;flex-wrap:wrap" class="mobile-stack">
      <div>
        <div style="font-size:13px;font-weight:700;margin-bottom:6px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Your Referral Link</div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
          <input type="text" id="ref-link" value="<?= e($refUrl) ?>" readonly
                 style="flex:1;min-width:220px;background:var(--inp);border:1.5px solid var(--acc);border-radius:8px;padding:9px 14px;font-size:13px;font-family:monospace;color:var(--fg)">
          <button onclick="copyRef()" class="btn btn-primary" id="copy-btn">
            <i class="fa-solid fa-copy" id="copy-icon"></i> Copy
          </button>
          <button onclick="shareRef()" class="btn btn-outline" id="share-btn" style="display:none">
            <i class="fa-solid fa-share-nodes"></i> Share
          </button>
        </div>
        <div style="margin-top:8px;font-size:12px;color:var(--fg2)">
          Your code: <code style="background:var(--inp);padding:2px 8px;border-radius:4px;font-size:12px;color:var(--acc)"><?= e($client->ref_code) ?></code>
        </div>
      </div>
      <!-- QR -->
      <div id="ref-qr" style="width:100px;height:100px;flex-shrink:0"></div>
    </div>
  </div>
</div>

<!-- Stats Row -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(140px,1fr));margin-bottom:18px">
  <div class="stat-card blue"><div class="val"><?= $totalReferred ?></div><div class="lbl">Friends Referred</div></div>
  <div class="stat-card green"><div class="val"><?= $totalFunded ?></div><div class="lbl">Funded Friends</div></div>
  <div class="stat-card"><div class="val"><?= money($totalDeposited) ?></div><div class="lbl">Friends' Total Deposits</div></div>
</div>

<?php if($clientIb && $clientIb->status === 'active'): ?>
<!-- IB Referral Stats (richer data for IB clients) -->
<div class="card" style="margin-bottom:16px;border-left:3px solid #f59e0b">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2 style="margin:0"><i class="fa-solid fa-handshake" style="color:#f59e0b"></i>IB Partner Dashboard</h2>
    <a href="ib_portal_access.php" class="btn btn-xs btn-outline" style="border-color:#f59e0b;color:#f59e0b">
      <i class="fa-solid fa-external-link"></i> Open IB Portal
    </a>
  </div>
  <div style="padding:12px 16px;display:flex;gap:14px;flex-wrap:wrap">
    <div style="text-align:center;min-width:100px">
      <div style="font-size:20px;font-weight:800;color:#f59e0b"><?= money((float)$clientIb->total_commission) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Total Commission</div>
    </div>
    <div style="text-align:center;min-width:100px">
      <div style="font-size:20px;font-weight:800;color:#10b981"><?= money((float)$clientIb->total_commission - (float)$clientIb->withdrawn_commission) ?></div>
      <div style="font-size:11px;color:var(--fg2)">Available</div>
    </div>
    <div style="text-align:center;min-width:100px">
      <div style="font-size:20px;font-weight:800"><?= e($clientIb->referral_code ?? '—') ?></div>
      <div style="font-size:11px;color:var(--fg2)">IB Referral Code</div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- How it works -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>How the Referral Program Works</h2></div>
  <div style="padding:16px;display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px">
    <?php foreach([
      ['fa-link','1. Share Your Link','Copy your unique referral link and share it with friends via WhatsApp, Telegram, email or social media.'],
      ['fa-user-check','2. Friend Registers','Your friend signs up using your link and creates their trading account.'],
      ['fa-coins','3. Friend Deposits','Once your friend makes their first deposit, the referral is counted as funded.'],
      ['fa-gift','4. Earn Rewards','You earn rewards for every funded friend. Contact support to learn about current promotions.'],
    ] as [$ico,$title,$desc]): ?>
    <div style="display:flex;flex-direction:column;align-items:center;text-align:center;gap:8px">
      <div style="width:48px;height:48px;border-radius:12px;background:var(--acc-g);display:flex;align-items:center;justify-content:center;color:var(--acc);font-size:20px">
        <i class="fa-solid <?= $ico ?>"></i>
      </div>
      <div style="font-weight:700;font-size:13.5px"><?= $title ?></div>
      <div style="font-size:12px;color:var(--fg2);line-height:1.5"><?= $desc ?></div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<!-- Referred Friends Table -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-users"></i>Your Referred Friends (<?= $totalReferred ?>)</h2></div>
  <?php if(!$referredClients): ?>
  <div class="empty"><i class="fa-solid fa-user-plus"></i><p>You haven't referred anyone yet. Share your link to get started!</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:13px">
  <thead><tr><th>Name</th><th>Registered</th><th>KYC</th><th>Deposited</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach($referredClients as $r): ?>
  <tr>
    <td>
      <div style="font-weight:600"><?= e($r->first_name.' '.$r->last_name) ?></div>
      <div style="font-size:11px;color:var(--fg2)"><?= e(substr($r->email, 0, strrpos($r->email,'@')+3)).'…' ?></div>
    </td>
    <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y', strtotime($r->reg_at)) ?></td>
    <td><?= badge($r->kyc_status ?? 'pending') ?></td>
    <td style="font-weight:700;color:<?= (float)$r->total_dep > 0 ? '#10b981' : 'var(--fg2)' ?>">
      <?= (float)$r->total_dep > 0 ? money($r->total_dep) : '—' ?>
    </td>
    <td><?= badge($r->client_status ?? 'pending') ?></td>
  </tr>
  <?php endforeach; ?>
  </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// QR Code
new QRCode(document.getElementById('ref-qr'), {
  text: <?= json_encode($refUrl) ?>,
  width: 100, height: 100,
  colorDark: '#6c8cff', colorLight: 'transparent',
  correctLevel: QRCode.CorrectLevel.M
});

function copyRef() {
  var inp = document.getElementById('ref-link');
  inp.select(); inp.setSelectionRange(0,9999);
  navigator.clipboard.writeText(inp.value).catch(()=>{
    document.execCommand('copy');
  });
  var btn = document.getElementById('copy-btn');
  var ico = document.getElementById('copy-icon');
  ico.className = 'fa-solid fa-check';
  btn.style.background = '#10b981';
  setTimeout(function(){ ico.className='fa-solid fa-copy'; btn.style.background=''; }, 2000);
}

function shareRef() {
  if (navigator.share) {
    navigator.share({
      title: 'Join me on <?= e(defined("CRM_BRAND") ? CRM_BRAND : "the platform") ?>',
      text: 'Use my referral link to register:',
      url: <?= json_encode($refUrl) ?>
    });
  }
}

// Show native share button on mobile
if (navigator.share) {
  document.getElementById('share-btn').style.display = '';
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
