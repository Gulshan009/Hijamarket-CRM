<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$ib = require_ib();

// ── Ensure table exists ──────────────────────────────────────────────────────
try {
    dbExec("CREATE TABLE IF NOT EXISTS crm_ib_referral_links (
        id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ib_id         INT UNSIGNED NOT NULL,
        alias         VARCHAR(80)  NOT NULL DEFAULT '',
        code          VARCHAR(32)  NOT NULL,
        account_group VARCHAR(60)  NOT NULL DEFAULT '',
        utm_campaign  VARCHAR(100) NOT NULL DEFAULT '',
        is_active     TINYINT(1)   NOT NULL DEFAULT 1,
        clicks        INT UNSIGNED NOT NULL DEFAULT 0,
        registrations INT UNSIGNED NOT NULL DEFAULT 0,
        created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ib(ib_id), INDEX idx_code(code),
        UNIQUE KEY uq_code(code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch(\Throwable $e) {}

$msg = $msgType = '';

// ── POST actions ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'create') {
        $alias = trim($_POST['alias'] ?? '');
        $group = trim($_POST['account_group'] ?? '');
        $camp  = trim($_POST['utm_campaign'] ?? '');
        if (!$alias) { $msg = 'Alias is required.'; $msgType = 'danger'; }
        else {
            // Generate unique code
            $code = substr(preg_replace('/[^a-z0-9]/i','', $alias), 0, 6).strtoupper(substr(md5($ib->id.microtime()),0,6));
            try {
                dbExec("INSERT INTO crm_ib_referral_links (ib_id,alias,code,account_group,utm_campaign) VALUES (?,?,?,?,?)",
                    [$ib->id, $alias, $code, $group, $camp]);
                $msg = "Link '<strong>" . e($alias) . "</strong>' created."; $msgType = 'success';
            } catch(\Throwable $e) {
                $msg = 'Error creating link: ' . e($e->getMessage()); $msgType = 'danger';
            }
        }
    } elseif ($act === 'toggle') {
        $lid = (int)($_POST['link_id'] ?? 0);
        $row = dbRow("SELECT id,is_active FROM crm_ib_referral_links WHERE id=? AND ib_id=?", [$lid, $ib->id]);
        if ($row) {
            dbAffect("UPDATE crm_ib_referral_links SET is_active=? WHERE id=?", [1 - $row->is_active, $lid]);
            $msg = 'Link ' . ($row->is_active ? 'paused' : 'activated') . '.'; $msgType = 'success';
        }
    } elseif ($act === 'delete') {
        $lid = (int)($_POST['link_id'] ?? 0);
        dbAffect("DELETE FROM crm_ib_referral_links WHERE id=? AND ib_id=?", [$lid, $ib->id]);
        $msg = 'Link deleted.'; $msgType = 'success';
    }
}

// ── Fetch links ──────────────────────────────────────────────────────────────
$links = dbRows("SELECT * FROM crm_ib_referral_links WHERE ib_id=? ORDER BY created_at DESC", [$ib->id]);

// Groups from MT5 API
$mt5Groups = [];
try { $gr = apiGet('/api/groups'); $mt5Groups = $gr['groups'] ?? $gr ?? []; } catch(\Throwable $e) {}

$pageTitle = 'Referral Links'; $pageSection = 'referral_links';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-link"></i>Referral Links</h1>
    <div style="font-size:13px;color:var(--fg2)">Create unlimited trackable links for different campaigns, accounts, or markets</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="grid-2col" style="gap:16px">

<!-- Create New Link -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-plus"></i>Create New Referral Link</h2></div>
  <form method="post" style="padding:16px">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="form-group">
      <label class="form-label">Link Alias / Label <span style="color:var(--red)">*</span></label>
      <input type="text" name="alias" class="form-control" required placeholder="e.g. Telegram Campaign, WhatsApp Group, Dubai Event" maxlength="80">
      <small style="color:var(--fg2)">A friendly name to identify this link</small>
    </div>
    <div class="form-group">
      <label class="form-label">Account Group <span style="color:var(--fg2);font-weight:400">(optional)</span></label>
      <input type="text" name="account_group" class="form-control" placeholder="e.g. STD, STD-PV, ECN" maxlength="60"
             list="mt5-groups-list">
      <datalist id="mt5-groups-list">
        <?php foreach($mt5Groups as $g): ?>
        <option value="<?= e(is_array($g) ? ($g['name']??'') : $g) ?>">
        <?php endforeach; ?>
      </datalist>
      <small style="color:var(--fg2)">Clients registering via this link will be assigned to this MT5 group</small>
    </div>
    <div class="form-group">
      <label class="form-label">UTM Campaign Tag <span style="color:var(--fg2);font-weight:400">(optional)</span></label>
      <input type="text" name="utm_campaign" class="form-control" placeholder="e.g. telegram_nov2026, dubai_expo" maxlength="100">
      <small style="color:var(--fg2)">Auto-appended as <code>utm_campaign=</code> to your link for analytics tracking</small>
    </div>
    <button type="submit" class="btn btn-primary" style="width:100%"><i class="fa-solid fa-plus"></i> Create Link</button>
  </form>
</div>

<!-- Default Link -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-star"></i>Default Referral Link</h2></div>
  <div style="padding:16px">
    <p style="font-size:13px;color:var(--fg2);margin-bottom:14px">Your default referral link, generated from your IB code. Always active.</p>
    <?php
    $defaultUrl = USER_URL.'/register?ref='.urlencode($ib->referral_code).'&utm_source=ib&utm_medium=referral&utm_campaign=default';
    ?>
    <div class="form-group">
      <label class="form-label">Client Registration</label>
      <div style="display:flex;gap:8px">
        <input type="text" id="def-url" class="form-control" value="<?= e($defaultUrl) ?>" readonly style="font-size:12px;font-family:monospace">
        <button onclick="copyText('def-url',this)" class="btn btn-primary" style="white-space:nowrap"><i class="fa-solid fa-copy"></i></button>
      </div>
    </div>
    <div style="margin-top:10px;background:var(--inp);border-radius:8px;padding:12px">
      <div style="font-size:11px;font-weight:700;text-transform:uppercase;color:var(--fg2);margin-bottom:8px;letter-spacing:.5px">QR Code</div>
      <div id="def-qr" style="background:#fff;padding:8px;border-radius:8px;display:inline-block"></div>
      <div style="margin-top:8px"><button onclick="dlQR('def-qr','default-qr')" class="btn btn-sm btn-outline"><i class="fa-solid fa-download"></i> Download PNG</button></div>
    </div>
  </div>
</div>

</div>

<!-- All Custom Links -->
<div class="card" style="margin-top:14px">
  <div class="card-header">
    <h2><i class="fa-solid fa-list"></i>Your Custom Links (<?= count($links) ?>)</h2>
  </div>
  <?php if(!$links): ?>
  <div class="empty"><i class="fa-solid fa-link"></i><p>No custom links yet. Create your first one above.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table">
    <thead><tr>
      <th>Alias / Label</th>
      <th>Referral Link</th>
      <th>Account Group</th>
      <th style="text-align:center">Clicks</th>
      <th style="text-align:center">Signups</th>
      <th style="text-align:center">Status</th>
      <th>QR</th>
      <th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($links as $lnk):
      $fullUrl = USER_URL.'/register?ref='.urlencode($lnk->code)
        .'&utm_source=ib&utm_medium=referral'
        .($lnk->utm_campaign ? '&utm_campaign='.urlencode($lnk->utm_campaign) : '')
        .($lnk->account_group ? '&grp='.urlencode($lnk->account_group) : '');
    ?>
    <tr>
      <td>
        <div style="font-weight:700;font-size:13px"><?= e($lnk->alias) ?></div>
        <code style="font-size:11px;color:var(--fg2)"><?= e($lnk->code) ?></code>
        <?php if($lnk->utm_campaign): ?><div style="font-size:11px;color:var(--fg2)">utm: <?= e($lnk->utm_campaign) ?></div><?php endif; ?>
      </td>
      <td style="max-width:260px">
        <div style="display:flex;align-items:center;gap:6px">
          <input type="text" id="url-<?= $lnk->id ?>" value="<?= e($fullUrl) ?>" readonly class="form-control" style="font-size:11px;font-family:monospace;height:30px;padding:4px 8px">
          <button onclick="copyText('url-<?= $lnk->id ?>',this)" class="btn btn-xs btn-outline" title="Copy"><i class="fa-solid fa-copy"></i></button>
        </div>
      </td>
      <td style="font-size:12px;color:var(--fg2)"><?= $lnk->account_group ? e($lnk->account_group) : '<span style="opacity:.4">Default</span>' ?></td>
      <td style="text-align:center;font-weight:700"><?= number_format($lnk->clicks) ?></td>
      <td style="text-align:center;font-weight:700;color:#10b981"><?= number_format($lnk->registrations) ?></td>
      <td style="text-align:center">
        <?php if($lnk->is_active): ?>
        <span style="background:rgba(16,185,129,.12);color:#10b981;padding:2px 10px;border-radius:10px;font-size:11px;font-weight:700">Active</span>
        <?php else: ?>
        <span style="background:rgba(239,68,68,.1);color:#ef4444;padding:2px 10px;border-radius:10px;font-size:11px;font-weight:700">Paused</span>
        <?php endif; ?>
      </td>
      <td>
        <div id="qr-mini-<?= $lnk->id ?>" style="width:50px;height:50px;background:#fff;border-radius:4px;overflow:hidden;display:inline-block"></div>
      </td>
      <td>
        <div style="display:flex;gap:6px;flex-wrap:wrap">
          <button onclick="showFullQR(<?= $lnk->id ?>, <?= json_encode($fullUrl) ?>)" class="btn btn-xs btn-outline" title="Full QR"><i class="fa-solid fa-qrcode"></i></button>
          <form method="post" style="display:inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="link_id" value="<?= $lnk->id ?>">
            <button type="submit" class="btn btn-xs btn-outline" title="<?= $lnk->is_active?'Pause':'Activate' ?>">
              <i class="fa-solid fa-<?= $lnk->is_active?'pause':'play' ?>"></i>
            </button>
          </form>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this link?')">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="link_id" value="<?= $lnk->id ?>">
            <button type="submit" class="btn btn-xs" style="background:rgba(239,68,68,.1);color:#ef4444;border-color:rgba(239,68,68,.2)" title="Delete"><i class="fa-solid fa-trash"></i></button>
          </form>
        </div>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>
</div>

<!-- Full QR modal -->
<div id="qr-modal-overlay" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:10000;align-items:center;justify-content:center">
  <div style="background:var(--card);border-radius:14px;padding:28px;text-align:center;max-width:340px;width:100%;box-shadow:0 12px 40px rgba(0,0,0,.35)">
    <div style="font-size:15px;font-weight:700;margin-bottom:16px" id="qr-modal-label">QR Code</div>
    <div id="qr-modal-container" style="background:#fff;padding:12px;border-radius:10px;display:inline-block"></div>
    <div style="margin-top:16px;display:flex;gap:10px;justify-content:center">
      <button onclick="dlQR('qr-modal-container','referral-qr')" class="btn btn-primary"><i class="fa-solid fa-download"></i> Download PNG</button>
      <button onclick="closeQrModal()" class="btn btn-outline">Close</button>
    </div>
  </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" crossorigin="anonymous"></script>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function copyText(id, btn) {
  var el = document.getElementById(id);
  var val = el.value || el.textContent;
  navigator.clipboard.writeText(val).then(function(){
    var o=btn.innerHTML; btn.innerHTML='<i class="fa-solid fa-check"></i>';
    setTimeout(function(){btn.innerHTML=o;},2000);
  });
}

function dlQR(containerId, name) {
  var c = document.getElementById(containerId);
  var canvas = c.querySelector('canvas');
  var img = c.querySelector('img');
  var a = document.createElement('a');
  a.download = name+'.png';
  if(canvas) a.href = canvas.toDataURL('image/png');
  else if(img) a.href = img.src;
  else return;
  a.click();
}

// Generate default QR
new QRCode(document.getElementById('def-qr'), {
  text: <?= json_encode($defaultUrl) ?>, width:140, height:140,
  colorDark:'#1c2444', colorLight:'#ffffff', correctLevel: QRCode.CorrectLevel.H
});

// Mini QRs for each link
<?php foreach($links as $lnk):
  $fullUrl = USER_URL.'/register?ref='.urlencode($lnk->code)
    .'&utm_source=ib&utm_medium=referral'
    .($lnk->utm_campaign ? '&utm_campaign='.urlencode($lnk->utm_campaign) : '');
?>
new QRCode(document.getElementById('qr-mini-<?= $lnk->id ?>'), {
  text: <?= json_encode($fullUrl) ?>, width:50, height:50,
  colorDark:'#1c2444', colorLight:'#ffffff', correctLevel: QRCode.CorrectLevel.M
});
<?php endforeach; ?>

var _modalQR = null;
function showFullQR(id, url) {
  var modal = document.getElementById('qr-modal-overlay');
  var cont  = document.getElementById('qr-modal-container');
  cont.innerHTML = '';
  _modalQR = new QRCode(cont, {
    text: url, width:200, height:200,
    colorDark:'#1c2444', colorLight:'#ffffff', correctLevel: QRCode.CorrectLevel.H
  });
  modal.style.display = 'flex';
}
function closeQrModal() {
  document.getElementById('qr-modal-overlay').style.display = 'none';
}
document.getElementById('qr-modal-overlay').addEventListener('click', function(e){
  if(e.target===this) closeQrModal();
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
