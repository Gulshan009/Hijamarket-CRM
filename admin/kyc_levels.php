<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='save_level') {
        $lid = (int)($_POST['level_id']??0);
        $d = [
            'level_index'       => (int)($_POST['level_index']??0),
            'caption'           => trim($_POST['caption']??''),
            'description'       => trim($_POST['description']??''),
            'is_visible'        => isset($_POST['is_visible'])?1:0,
            'is_default'        => isset($_POST['is_default'])?1:0,
            'max_deposit_usd'   => (float)($_POST['max_deposit_usd']??0),
            'max_withdrawal_usd'=> (float)($_POST['max_withdrawal_usd']??0),
            'max_transfer_usd'  => (float)($_POST['max_transfer_usd']??0),
            'can_deposit'       => isset($_POST['can_deposit'])?1:0,
            'can_withdraw'      => isset($_POST['can_withdraw'])?1:0,
            'can_exchange'      => isset($_POST['can_exchange'])?1:0,
            'can_transfer'      => isset($_POST['can_transfer'])?1:0,
        ];
        if (!$d['caption']) { $msg='Caption required.'; $msgType='danger'; }
        else {
            if ($d['is_default']) dbAffect("UPDATE crm_kyc_levels SET is_default=0");
            if ($lid) {
                dbAffect("UPDATE crm_kyc_levels SET level_index=?,caption=?,description=?,is_visible=?,is_default=?,max_deposit_usd=?,max_withdrawal_usd=?,max_transfer_usd=?,can_deposit=?,can_withdraw=?,can_exchange=?,can_transfer=? WHERE id=?",
                    [$d['level_index'],$d['caption'],$d['description'],$d['is_visible'],$d['is_default'],$d['max_deposit_usd'],$d['max_withdrawal_usd'],$d['max_transfer_usd'],$d['can_deposit'],$d['can_withdraw'],$d['can_exchange'],$d['can_transfer'],$lid]);
                $msg='Level updated.'; $msgType='success';
            } else {
                dbExec("INSERT INTO crm_kyc_levels (level_index,caption,description,is_visible,is_default,max_deposit_usd,max_withdrawal_usd,max_transfer_usd,can_deposit,can_withdraw,can_exchange,can_transfer) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                    [$d['level_index'],$d['caption'],$d['description'],$d['is_visible'],$d['is_default'],$d['max_deposit_usd'],$d['max_withdrawal_usd'],$d['max_transfer_usd'],$d['can_deposit'],$d['can_withdraw'],$d['can_exchange'],$d['can_transfer']]);
                $msg='Level created.'; $msgType='success';
            }
        }
    } elseif ($act==='delete_level') {
        $lid = (int)($_POST['level_id']??0);
        if ($lid) { dbAffect("DELETE FROM crm_kyc_levels WHERE id=?",[$lid]); $msg='Level deleted.'; $msgType='success'; }
    } elseif ($act==='assign_level') {
        $clientId = (int)($_POST['client_id']??0);
        $level    = (int)($_POST['kyc_level']??0);
        $reason   = trim($_POST['reason']??'Admin assignment');
        if ($clientId) {
            dbAffect("UPDATE crm_clients SET kyc_level=? WHERE id=?",[$level,$clientId]);
            dbExec("INSERT INTO crm_kyc_overrides (client_id,new_status,override_by,reason) VALUES (?,'level_".$level."',?,?)",[$clientId,$admin->id,$reason]);
            notify('client',$clientId,'Verification Level Updated',"Your verification level has been updated to Level $level.");
            $msg="Client #$clientId upgraded to KYC Level $level."; $msgType='success';
        }
    }
}

$levels = dbRows("SELECT l.*,(SELECT COUNT(*) FROM crm_clients c WHERE c.kyc_level=l.level_index) AS client_count FROM crm_kyc_levels l ORDER BY l.level_index ASC");
$editLevel = null;
if (isset($_GET['edit'])) { $editLevel = dbRow("SELECT * FROM crm_kyc_levels WHERE id=?",[(int)$_GET['edit']]); }

$pageTitle='KYC Verification Levels'; $pageSection='kyc_levels';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-layer-group"></i>KYC Verification Levels</h1>
    <div class="breadcrumb">Define verification tiers with transaction limits and feature permissions</div>
  </div>
  <button onclick="document.getElementById('level-modal').classList.add('open');resetForm()" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add Level</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="grid-2">
<!-- Levels table -->
<div class="card" style="grid-column:1/-1;padding:0">
  <div class="card-header"><h2><i class="fa-solid fa-shield-halved"></i>Verification Levels (<?= count($levels) ?>)</h2></div>
  <div class="table-wrap"><table class="data-table">
  <thead><tr><th>Index</th><th>Caption</th><th>Clients</th><th>Deposit Limit</th><th>Withdrawal Limit</th><th>Permissions</th><th>Default</th><th>Visible</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($levels as $l): ?>
  <tr>
    <td><span class="badge badge-orange" style="font-size:13px;font-weight:700"><?= $l->level_index ?></span></td>
    <td>
      <div style="font-weight:600"><?= e($l->caption) ?></div>
      <?php if($l->description): ?><div style="font-size:11px;color:var(--fg2)"><?= e(mb_strimwidth($l->description,0,50,'…')) ?></div><?php endif; ?>
    </td>
    <td><a href="clients.php?kyc_level=<?= $l->level_index ?>" style="color:var(--acc)"><?= number_format($l->client_count) ?></a></td>
    <td><?= $l->max_deposit_usd>0?'$'.number_format($l->max_deposit_usd):'<span style="color:var(--green)">Unlimited</span>' ?></td>
    <td><?= $l->max_withdrawal_usd>0?'$'.number_format($l->max_withdrawal_usd):'<span style="color:var(--green)">Unlimited</span>' ?></td>
    <td>
      <?php foreach(['can_deposit'=>'Dep','can_withdraw'=>'Wd','can_exchange'=>'Exc','can_transfer'=>'Xfr'] as $f=>$label): ?>
      <span class="badge <?= $l->$f?'badge-green':'badge-red' ?>" style="font-size:10px"><?= $label ?></span>
      <?php endforeach; ?>
    </td>
    <td><?= $l->is_default?'<span class="badge badge-green">Yes</span>':'—' ?></td>
    <td><?= $l->is_visible?'<span class="badge badge-green">Yes</span>':'<span class="badge">Hidden</span>' ?></td>
    <td>
      <button onclick='editLevel(<?= json_encode($l) ?>)' class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></button>
      <?php if(!$l->is_default): ?>
      <form method="post" style="display:inline" onsubmit="return confirm('Delete this level?')">
        <?= csrf_field() ?><input type="hidden" name="action" value="delete_level"><input type="hidden" name="level_id" value="<?= $l->id ?>">
        <button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button>
      </form>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>

<!-- Quick assign -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-user-check"></i>Assign Level to Client</h2></div>
  <form method="post" style="padding:16px 18px;display:flex;flex-direction:column;gap:12px">
    <?= csrf_field() ?><input type="hidden" name="action" value="assign_level">
    <div class="form-group"><label class="form-label">Client ID</label><input type="number" name="client_id" class="form-control" required placeholder="Enter client ID"></div>
    <div class="form-group"><label class="form-label">New Level</label>
      <select name="kyc_level" class="form-control">
        <?php foreach($levels as $l): ?><option value="<?= $l->level_index ?>"><?= $l->level_index ?> — <?= e($l->caption) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="form-group"><label class="form-label">Reason</label><input type="text" name="reason" class="form-control" value="Admin manual assignment"></div>
    <button class="btn btn-primary"><i class="fa-solid fa-arrow-up"></i> Assign Level</button>
  </form>
</div>

<!-- Level permissions guide -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-circle-info"></i>How Levels Work</h2></div>
  <div style="padding:16px 18px;font-size:13px;color:var(--fg2);line-height:1.7">
    <p><strong style="color:var(--fg)">Level 0</strong> is assigned to all new registrations (default level).</p>
    <p><strong style="color:var(--fg)">Transaction limits</strong> of 0 mean unlimited. Set a value to cap deposits/withdrawals per transaction.</p>
    <p><strong style="color:var(--fg)">Permissions</strong> control which features each level can access (deposits, withdrawals, exchange, internal transfers).</p>
    <p><strong style="color:var(--fg)">Hidden levels</strong> are not shown to clients in the KYC flow but can be manually assigned by admins.</p>
    <p>When a client advances to a higher level, their transaction limits and permissions update automatically.</p>
  </div>
</div>
</div>

<!-- Level Edit/Create Modal -->
<div class="modal-overlay" id="level-modal">
<div class="modal" style="max-width:580px">
  <div class="modal-header"><h3 id="level-modal-title">Add KYC Level</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post" style="padding:0 18px 18px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_level">
    <input type="hidden" name="level_id" id="lm-id" value="0">
    <div class="form-row">
      <div class="form-group"><label class="form-label">Level Index</label><input type="number" name="level_index" id="lm-index" class="form-control" min="0" required></div>
      <div class="form-group"><label class="form-label">Caption</label><input type="text" name="caption" id="lm-caption" class="form-control" required placeholder="e.g. Basic KYC"></div>
    </div>
    <div class="form-group"><label class="form-label">Description</label><textarea name="description" id="lm-desc" class="form-control" rows="2"></textarea></div>
    <div style="font-size:12px;font-weight:600;text-transform:uppercase;color:var(--fg2);letter-spacing:.5px;margin:14px 0 8px">Transaction Limits (USD, 0 = unlimited)</div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">Max Deposit</label><input type="number" name="max_deposit_usd" id="lm-dep" class="form-control" min="0" step="0.01" value="0"></div>
      <div class="form-group"><label class="form-label">Max Withdrawal</label><input type="number" name="max_withdrawal_usd" id="lm-wd" class="form-control" min="0" step="0.01" value="0"></div>
      <div class="form-group"><label class="form-label">Max Transfer</label><input type="number" name="max_transfer_usd" id="lm-xfr" class="form-control" min="0" step="0.01" value="0"></div>
    </div>
    <div style="font-size:12px;font-weight:600;text-transform:uppercase;color:var(--fg2);letter-spacing:.5px;margin:14px 0 8px">Feature Permissions</div>
    <div style="display:flex;flex-wrap:wrap;gap:12px;margin-bottom:14px">
      <?php foreach(['can_deposit'=>'Deposits','can_withdraw'=>'Withdrawals','can_exchange'=>'Currency Exchange','can_transfer'=>'Internal Transfers'] as $f=>$label): ?>
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer">
        <input type="checkbox" name="<?= $f ?>" id="lm-<?= $f ?>" checked>
        <span style="font-size:13px"><?= $label ?></span>
      </label>
      <?php endforeach; ?>
    </div>
    <div style="display:flex;gap:16px;margin-bottom:16px">
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" name="is_default" id="lm-default"> <span style="font-size:13px">Default Level (auto-assigned to new clients)</span></label>
      <label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" name="is_visible" id="lm-visible" checked> <span style="font-size:13px">Visible to clients</span></label>
    </div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-save"></i> Save Level</button>
  </form>
</div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
function resetForm() {
  document.getElementById('level-modal-title').textContent = 'Add KYC Level';
  ['id','index','caption','desc','dep','wd','xfr'].forEach(k=>{
    const el=document.getElementById('lm-'+k);
    if(el) el.value = k==='index'?levels.length:'';
  });
  ['can_deposit','can_withdraw','can_exchange','can_transfer'].forEach(f=>{ const el=document.getElementById('lm-'+f); if(el) el.checked=true; });
  document.getElementById('lm-default').checked=false;
  document.getElementById('lm-visible').checked=true;
}
const levels = <?= json_encode(array_map(fn($l)=>$l->level_index, $levels)) ?>;
function editLevel(l) {
  document.getElementById('level-modal-title').textContent = 'Edit Level '+l.level_index;
  document.getElementById('lm-id').value = l.id;
  document.getElementById('lm-index').value = l.level_index;
  document.getElementById('lm-caption').value = l.caption;
  document.getElementById('lm-desc').value = l.description||'';
  document.getElementById('lm-dep').value = l.max_deposit_usd;
  document.getElementById('lm-wd').value = l.max_withdrawal_usd;
  document.getElementById('lm-xfr').value = l.max_transfer_usd;
  ['can_deposit','can_withdraw','can_exchange','can_transfer'].forEach(f=>{ const el=document.getElementById('lm-'+f); if(el) el.checked=!!l[f]; });
  document.getElementById('lm-default').checked=!!l.is_default;
  document.getElementById('lm-visible').checked=!!l.is_visible;
  document.getElementById('level-modal').classList.add('open');
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
