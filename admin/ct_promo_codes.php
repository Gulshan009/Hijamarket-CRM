<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='save_promo') {
        $pid      = (int)($_POST['promo_id']??0);
        $masterId = (int)($_POST['master_profile_id']??0);
        $code     = strtoupper(preg_replace('/[^A-Z0-9]/','',strtoupper(trim($_POST['code']??''))));
        $name     = trim($_POST['name']??'');
        $feePlanId= (int)($_POST['fee_plan_id']??0) ?: null;
        $isPartner= isset($_POST['is_partner_promo'])?1:0;
        $partnerLogin = $isPartner ? (int)($_POST['partner_mt5_login']??0) : null;
        $partnerPct   = $isPartner ? max(0,min(100,(float)($_POST['partner_pct']??0))) : 0;
        $maxUses  = (int)($_POST['max_uses']??0) ?: null;
        $expiresAt= trim($_POST['expires_at']??'') ?: null;
        $isActive = isset($_POST['is_active'])?1:0;

        if (!$code) { $msg='Code is required (alphanumeric).'; $msgType='danger'; }
        elseif (!$masterId) { $msg='Master account is required.'; $msgType='danger'; }
        else {
            if ($pid) {
                dbAffect("UPDATE ct_promo_codes SET master_profile_id=?,code=?,name=?,fee_plan_id=?,is_partner_promo=?,partner_mt5_login=?,partner_pct=?,max_uses=?,expires_at=?,is_active=? WHERE id=?",
                    [$masterId,$code,$name,$feePlanId,$isPartner,$partnerLogin,$partnerPct,$maxUses,$expiresAt,$isActive,$pid]);
                $msg='Promo code updated.'; $msgType='success';
            } else {
                try {
                    dbExec("INSERT INTO ct_promo_codes (master_profile_id,code,name,fee_plan_id,is_partner_promo,partner_mt5_login,partner_pct,max_uses,expires_at,is_active) VALUES (?,?,?,?,?,?,?,?,?,?)",
                        [$masterId,$code,$name,$feePlanId,$isPartner,$partnerLogin,$partnerPct,$maxUses,$expiresAt,$isActive]);
                    $msg="Promo code '$code' created."; $msgType='success';
                } catch(\Exception $e) {
                    $msg='Code already exists. Please use a different code.'; $msgType='danger';
                }
            }
        }
    } elseif ($act==='delete_promo') {
        dbAffect("DELETE FROM ct_promo_codes WHERE id=?",[(int)($_POST['promo_id']??0)]);
        $msg='Promo code deleted.'; $msgType='success';
    } elseif ($act==='toggle_promo') {
        dbAffect("UPDATE ct_promo_codes SET is_active=1-is_active WHERE id=?",[(int)($_POST['promo_id']??0)]);
        header('Location: ct_promo_codes'); exit;
    }
}

$promos  = dbRows("SELECT p.*,m.display_name AS master_name,m.mt5_login AS master_login,
                   fp.plan_name AS fee_plan_name
                   FROM ct_promo_codes p
                   LEFT JOIN ct_master_profiles m ON m.id=p.master_profile_id
                   LEFT JOIN ct_service_plans fp ON fp.id=p.fee_plan_id
                   ORDER BY p.created_at DESC");
$masters = dbRows("SELECT id,display_name,mt5_login,account_type FROM ct_master_profiles WHERE is_verified=1 ORDER BY display_name");
$feePlans= dbRows("SELECT id,plan_name,master_profile_id FROM ct_service_plans WHERE is_active=1 ORDER BY plan_name");

$totalActive = count(array_filter($promos, fn($p)=>$p->is_active));
$totalUses   = array_sum(array_column($promos,'usage_count'));
$partnerCount= count(array_filter($promos, fn($p)=>$p->is_partner_promo));

$pageTitle='Promo Codes'; $pageSection='ct_promo_codes';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-tag"></i>Promo Codes</h1>
    <div class="breadcrumb">Discount codes granting investors access to non-default fee plans</div>
  </div>
  <button onclick="openPromoModal()" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New Promo Code</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
  <div class="stat-card green"><div class="val"><?= $totalActive ?></div><div class="lbl">Active Codes</div></div>
  <div class="stat-card"><div class="val"><?= number_format($totalUses) ?></div><div class="lbl">Total Uses</div></div>
  <div class="stat-card orange"><div class="val"><?= $partnerCount ?></div><div class="lbl">Partner Promos</div></div>
</div>

<div class="card" style="padding:0">
<?php if(!$promos): ?>
<div class="empty" style="padding:40px"><i class="fa-solid fa-tag"></i><p>No promo codes yet.</p></div>
<?php else: ?>
<div class="table-wrap"><table class="data-table">
<thead><tr><th>Code</th><th>Master</th><th>Fee Plan</th><th>Type</th><th>Partner %</th><th>Uses</th><th>Expires</th><th>Status</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach($promos as $p): ?>
<tr>
  <td><code style="background:var(--bg2);padding:3px 8px;border-radius:5px;font-size:13px;font-weight:700;letter-spacing:1px"><?= e($p->code) ?></code>
    <?php if($p->name): ?><div style="font-size:11px;color:var(--fg2)"><?= e($p->name) ?></div><?php endif; ?></td>
  <td><a href="ct_master_view.php?id=<?= $p->master_profile_id ?>" style="color:var(--acc)"><?= e($p->master_name??'—') ?></a><div style="font-size:11px;color:var(--fg2)">#<?= $p->master_login ?></div></td>
  <td style="font-size:12px"><?= e($p->fee_plan_name??'<span style="color:var(--fg2)">Default</span>') ?></td>
  <td><?= $p->is_partner_promo ? '<span class="badge badge-orange">Partner</span>' : '<span class="badge">Standard</span>' ?></td>
  <td><?= $p->is_partner_promo ? number_format($p->partner_pct,1).'%' : '—' ?></td>
  <td>
    <?= number_format($p->usage_count) ?><?= $p->max_uses ? '/'.number_format($p->max_uses) : '' ?>
    <?php if($p->max_uses && $p->usage_count >= $p->max_uses): ?><span class="badge badge-red" style="font-size:10px;margin-left:4px">Used up</span><?php endif; ?>
  </td>
  <td style="font-size:12px;color:var(--fg2)">
    <?php if($p->expires_at):
      $expired = strtotime($p->expires_at) < time();
    ?>
    <span style="color:<?= $expired?'var(--red)':'inherit' ?>"><?= date('d M Y H:i',strtotime($p->expires_at)) ?><?= $expired?' <span class="badge badge-red" style="font-size:9px">Expired</span>':'' ?></span>
    <?php else: ?>—<?php endif; ?>
  </td>
  <td><?= $p->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge">Inactive</span>' ?></td>
  <td>
    <button onclick='editPromo(<?= json_encode($p) ?>)' class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></button>
    <form method="post" style="display:inline"><<?= csrf_field() ?><input type="hidden" name="action" value="toggle_promo"><input type="hidden" name="promo_id" value="<?= $p->id ?>"><button class="btn btn-xs btn-outline"><?= $p->is_active?'Pause':'Enable' ?></button></form>
    <form method="post" style="display:inline" onsubmit="return confirm('Delete this promo code?')"><<?= csrf_field() ?><input type="hidden" name="action" value="delete_promo"><input type="hidden" name="promo_id" value="<?= $p->id ?>"><button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button></form>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>

<!-- Create/Edit Promo Modal -->
<div class="modal-overlay" id="promo-modal">
<div class="modal" style="max-width:520px">
  <div class="modal-header"><h3 id="promo-modal-title">New Promo Code</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post" style="padding:0 18px 18px;display:flex;flex-direction:column;gap:12px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_promo">
    <input type="hidden" name="promo_id" id="pm-id" value="0">

    <div class="form-row">
      <div class="form-group">
        <label class="form-label">Master Account *</label>
        <select name="master_profile_id" id="pm-master" class="form-control" required onchange="loadPlans(this.value)">
          <option value="">— Select master —</option>
          <?php foreach($masters as $m): ?>
          <option value="<?= $m->id ?>"><?= e($m->display_name) ?> (#<?= $m->mt5_login ?>, <?= strtoupper($m->account_type) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Code * <small style="color:var(--fg2)">(alphanumeric)</small></label>
        <div style="display:flex;gap:6px">
          <input type="text" name="code" id="pm-code" class="form-control" placeholder="e.g. SUMMER25" maxlength="20" pattern="[A-Za-z0-9]+" required style="text-transform:uppercase">
          <button type="button" onclick="document.getElementById('pm-code').value=Math.random().toString(36).substring(2,8).toUpperCase()" class="btn btn-sm btn-outline">Gen</button>
        </div>
      </div>
    </div>

    <div class="form-group">
      <label class="form-label">Name / Description</label>
      <input type="text" name="name" id="pm-name" class="form-control" placeholder="e.g. Summer 2026 Promotion">
    </div>

    <div class="form-group">
      <label class="form-label">Fee Plan <small style="color:var(--fg2)">(leave blank for master's default)</small></label>
      <select name="fee_plan_id" id="pm-fee-plan" class="form-control">
        <option value="">— Default fee plan —</option>
        <?php foreach($feePlans as $fp): ?>
        <option value="<?= $fp->id ?>" data-master="<?= $fp->master_profile_id ?>"><?= e($fp->plan_name) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div style="padding:12px;background:rgba(255,255,255,.03);border-radius:8px;border:1px solid var(--bor)">
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer;margin-bottom:10px">
        <input type="checkbox" name="is_partner_promo" id="pm-is-partner" onchange="togglePartner(this.checked)">
        <span style="font-size:13px;font-weight:600">Partner Promo <small style="color:var(--fg2);font-weight:400">(IB earns % of fees from this code)</small></span>
      </label>
      <div id="pm-partner-fields" style="display:none">
        <div class="form-row">
          <div class="form-group"><label class="form-label">Partner MT5 Login</label><input type="number" name="partner_mt5_login" id="pm-partner-login" class="form-control" placeholder="MT5 account number"></div>
          <div class="form-group"><label class="form-label">Partner % of Fees</label><input type="number" name="partner_pct" id="pm-partner-pct" class="form-control" min="0" max="100" step="0.5" value="10" placeholder="e.g. 20"></div>
        </div>
      </div>
    </div>

    <div class="form-row">
      <div class="form-group"><label class="form-label">Max Uses <small style="color:var(--fg2)">(blank = unlimited)</small></label><input type="number" name="max_uses" id="pm-max-uses" class="form-control" min="1" placeholder="Unlimited"></div>
      <div class="form-group"><label class="form-label">Expires At <small style="color:var(--fg2)">(optional)</small></label><input type="datetime-local" name="expires_at" id="pm-expires" class="form-control"></div>
    </div>

    <label style="display:flex;align-items:center;gap:8px">
      <input type="checkbox" name="is_active" id="pm-active" checked>
      <span>Active (investors can use this code)</span>
    </label>

    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Promo Code</button>
  </form>
</div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
function openPromoModal() {
  document.getElementById('promo-modal-title').textContent = 'New Promo Code';
  ['pm-id','pm-partner-login','pm-partner-pct','pm-max-uses','pm-expires','pm-name'].forEach(id=>{const el=document.getElementById(id);if(el)el.value='';});
  document.getElementById('pm-id').value='0';
  document.getElementById('pm-code').value='';
  document.getElementById('pm-master').value='';
  document.getElementById('pm-fee-plan').value='';
  document.getElementById('pm-is-partner').checked=false;
  document.getElementById('pm-active').checked=true;
  document.getElementById('pm-partner-fields').style.display='none';
  document.getElementById('promo-modal').classList.add('open');
}
function editPromo(p) {
  document.getElementById('promo-modal-title').textContent = 'Edit Promo Code: '+p.code;
  document.getElementById('pm-id').value = p.id;
  document.getElementById('pm-master').value = p.master_profile_id;
  document.getElementById('pm-code').value = p.code;
  document.getElementById('pm-name').value = p.name||'';
  document.getElementById('pm-fee-plan').value = p.fee_plan_id||'';
  document.getElementById('pm-is-partner').checked = !!p.is_partner_promo;
  document.getElementById('pm-partner-login').value = p.partner_mt5_login||'';
  document.getElementById('pm-partner-pct').value = p.partner_pct||0;
  document.getElementById('pm-max-uses').value = p.max_uses||'';
  document.getElementById('pm-expires').value = p.expires_at ? p.expires_at.replace(' ','T').substring(0,16) : '';
  document.getElementById('pm-active').checked = !!p.is_active;
  togglePartner(!!p.is_partner_promo);
  document.getElementById('promo-modal').classList.add('open');
}
function togglePartner(on) {
  document.getElementById('pm-partner-fields').style.display = on?'block':'none';
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
