<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='save_partner') {
        $pid      = (int)($_POST['partner_id']??0);
        $masterId = (int)($_POST['master_profile_id']??0);
        $clientId = (int)($_POST['client_id']??0);
        $rewardLogin = (int)($_POST['reward_mt5_login']??0);
        $pct      = max(0,min(100,(float)($_POST['reward_pct']??0)));
        $desc     = trim($_POST['description']??'');
        $isActive = isset($_POST['is_active'])?1:0;

        if (!$masterId||!$clientId||$pct<=0) { $msg='Master, client, and reward % are required.'; $msgType='danger'; }
        else {
            // Check total % won't exceed 100 for this master
            $existing = (float)dbVal("SELECT COALESCE(SUM(reward_pct),0) FROM ct_business_partners WHERE master_profile_id=? AND is_active=1".(($pid)?" AND id!=$pid":''),[$masterId]);
            if ($existing + $pct > 100) { $msg="Total partner % cannot exceed 100% (currently $existing% allocated)."; $msgType='danger'; }
            else {
                if ($pid) {
                    dbAffect("UPDATE ct_business_partners SET master_profile_id=?,client_id=?,reward_mt5_login=?,reward_pct=?,description=?,is_active=? WHERE id=?",
                        [$masterId,$clientId,$rewardLogin,$pct,$desc,$isActive,$pid]);
                    $msg='Partner updated.'; $msgType='success';
                } else {
                    dbExec("INSERT INTO ct_business_partners (master_profile_id,client_id,reward_mt5_login,reward_pct,description,is_active) VALUES (?,?,?,?,?,?)",
                        [$masterId,$clientId,$rewardLogin,$pct,$desc,$isActive]);
                    $msg='Business partner added.'; $msgType='success';
                }
            }
        }
    } elseif ($act==='delete_partner') {
        dbAffect("DELETE FROM ct_business_partners WHERE id=?",[(int)($_POST['partner_id']??0)]);
        $msg='Partner removed.'; $msgType='success';
    } elseif ($act==='toggle_partner') {
        dbAffect("UPDATE ct_business_partners SET is_active=1-is_active WHERE id=?",[(int)($_POST['partner_id']??0)]);
        header('Location: ct_business_partners'); exit;
    }
}

$masterFilter = (int)($_GET['master']??0);
$where = $masterFilter ? "WHERE bp.master_profile_id=$masterFilter" : '';
$partners = dbRows("SELECT bp.*,m.display_name AS master_name,m.mt5_login AS master_login,
                    c.first_name,c.last_name,c.email AS client_email
                    FROM ct_business_partners bp
                    LEFT JOIN ct_master_profiles m ON m.id=bp.master_profile_id
                    LEFT JOIN crm_clients c ON c.id=bp.client_id
                    $where ORDER BY bp.master_profile_id,bp.reward_pct DESC");

$masters = dbRows("SELECT id,display_name,mt5_login FROM ct_master_profiles WHERE is_verified=1 ORDER BY display_name");
$totalActive = count(array_filter($partners,fn($p)=>$p->is_active));
$totalAlloc  = array_sum(array_column(array_filter($partners,fn($p)=>$p->is_active),'reward_pct'));

$pageTitle='Business Partners'; $pageSection='ct_business_partners';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-people-arrows"></i>Business Partners</h1>
    <div class="breadcrumb">Reward partners (risk managers, analysts) who assist in managing master accounts</div>
  </div>
  <button onclick="openPartnerModal()" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add Partner</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
  <div class="stat-card green"><div class="val"><?= $totalActive ?></div><div class="lbl">Active Partners</div></div>
  <div class="stat-card orange"><div class="val"><?= number_format($totalAlloc,1) ?>%</div><div class="lbl">Total Allocated %</div></div>
  <div class="stat-card"><div class="val"><?= count($masters) ?></div><div class="lbl">Masters Configured</div></div>
</div>

<!-- Filter by master -->
<div style="display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap">
  <a href="ct_business_partners" class="btn btn-sm <?= !$masterFilter?'btn-primary':'btn-outline' ?>">All Masters</a>
  <?php foreach($masters as $m): ?>
  <?php if(array_filter($partners,fn($p)=>$p->master_profile_id==$m->id)): ?>
  <a href="?master=<?= $m->id ?>" class="btn btn-sm <?= $masterFilter==$m->id?'btn-primary':'btn-outline' ?>"><?= e($m->display_name) ?></a>
  <?php endif; ?>
  <?php endforeach; ?>
</div>

<div class="card" style="padding:0">
<?php if(!$partners): ?>
<div class="empty" style="padding:40px"><i class="fa-solid fa-people-arrows"></i><p>No business partners configured yet.</p><p style="font-size:13px;color:var(--fg2)">Partners receive a % of fees earned from investor subscriptions after IB commissions are deducted.</p></div>
<?php else: ?>
<div class="table-wrap"><table class="data-table">
<thead><tr><th>Master</th><th>Partner Client</th><th>Reward MT5</th><th>Reward %</th><th>Description</th><th>Status</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach($partners as $p): ?>
<tr>
  <td><a href="ct_master_view.php?id=<?= $p->master_profile_id ?>" style="color:var(--acc);font-weight:600"><?= e($p->master_name??'—') ?></a><div style="font-size:11px;color:var(--fg2)">#<?= $p->master_login ?></div></td>
  <td><div style="font-weight:500"><?= e($p->first_name.' '.$p->last_name) ?></div><div style="font-size:11px;color:var(--fg2)"><?= e($p->client_email) ?></div></td>
  <td style="font-family:monospace"><?= $p->reward_mt5_login ?: '—' ?></td>
  <td><span style="font-size:16px;font-weight:700;color:var(--acc)"><?= number_format($p->reward_pct,1) ?>%</span></td>
  <td style="font-size:12px;color:var(--fg2)"><?= e($p->description??'—') ?></td>
  <td><?= $p->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge">Inactive</span>' ?></td>
  <td>
    <button onclick='editPartner(<?= json_encode($p) ?>)' class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></button>
    <form method="post" style="display:inline"><<?= csrf_field() ?><input type="hidden" name="action" value="toggle_partner"><input type="hidden" name="partner_id" value="<?= $p->id ?>"><button class="btn btn-xs btn-outline"><?= $p->is_active?'Pause':'Enable' ?></button></form>
    <form method="post" style="display:inline" onsubmit="return confirm('Remove this partner?')"><<?= csrf_field() ?><input type="hidden" name="action" value="delete_partner"><input type="hidden" name="partner_id" value="<?= $p->id ?>"><button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button></form>
  </td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div>

<!-- Fee distribution explanation -->
<div class="card" style="margin-top:16px">
  <div class="card-header"><h3><i class="fa-solid fa-circle-info"></i>Fee Distribution Order</h3></div>
  <div style="padding:16px 18px;font-size:13px;color:var(--fg2);line-height:1.8">
    <ol style="margin-left:16px">
      <li><strong style="color:var(--fg)">IB Partner</strong> — Receives their configured % of fees from referred investment accounts</li>
      <li><strong style="color:var(--fg)">Business Partners</strong> — Each partner receives their % of the <em>remaining</em> fees after IB commission</li>
      <li><strong style="color:var(--fg)">Master Account Owner</strong> — Receives everything that remains after IB and business partner payouts</li>
    </ol>
    <p style="margin-top:8px">Total business partner % across all partners for a single master cannot exceed 100%.</p>
  </div>
</div>

<!-- Add/Edit Modal -->
<div class="modal-overlay" id="partner-modal">
<div class="modal" style="max-width:480px">
  <div class="modal-header"><h3 id="pm-title">Add Business Partner</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post" style="padding:0 18px 18px;display:flex;flex-direction:column;gap:12px">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_partner">
    <input type="hidden" name="partner_id" id="ppm-id" value="0">
    <div class="form-group">
      <label class="form-label">Master Account *</label>
      <select name="master_profile_id" id="ppm-master" class="form-control" required>
        <option value="">— Select master —</option>
        <?php foreach($masters as $m): ?><option value="<?= $m->id ?>"><?= e($m->display_name) ?> (#<?= $m->mt5_login ?>)</option><?php endforeach; ?>
      </select>
    </div>
    <div class="form-group">
      <label class="form-label">Partner (Client ID) *</label>
      <input type="number" name="client_id" id="ppm-client" class="form-control" placeholder="Client ID" required>
      <small style="color:var(--fg2)">Must be a registered client with an active account</small>
    </div>
    <div class="form-group">
      <label class="form-label">Reward MT5 Login <small style="color:var(--fg2)">(account where fees are credited)</small></label>
      <input type="number" name="reward_mt5_login" id="ppm-login" class="form-control" placeholder="MT5 account number">
    </div>
    <div class="form-group">
      <label class="form-label">Reward % of Fees *</label>
      <input type="number" name="reward_pct" id="ppm-pct" class="form-control" min="0.1" max="100" step="0.5" required placeholder="e.g. 20">
    </div>
    <div class="form-group">
      <label class="form-label">Description</label>
      <input type="text" name="description" id="ppm-desc" class="form-control" placeholder="e.g. Risk Manager, Analyst">
    </div>
    <label style="display:flex;align-items:center;gap:8px"><input type="checkbox" name="is_active" id="ppm-active" checked> <span>Active</span></label>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Partner</button>
  </form>
</div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
function openPartnerModal() {
  document.getElementById('pm-title').textContent='Add Business Partner';
  ['ppm-id','ppm-client','ppm-login','ppm-pct','ppm-desc'].forEach(id=>{const el=document.getElementById(id);if(el)el.value='';});
  document.getElementById('ppm-id').value='0';
  document.getElementById('ppm-master').value='';
  document.getElementById('ppm-active').checked=true;
  document.getElementById('partner-modal').classList.add('open');
}
function editPartner(p) {
  document.getElementById('pm-title').textContent='Edit Partner';
  document.getElementById('ppm-id').value=p.id;
  document.getElementById('ppm-master').value=p.master_profile_id;
  document.getElementById('ppm-client').value=p.client_id;
  document.getElementById('ppm-login').value=p.reward_mt5_login||'';
  document.getElementById('ppm-pct').value=p.reward_pct;
  document.getElementById('ppm-desc').value=p.description||'';
  document.getElementById('ppm-active').checked=!!p.is_active;
  document.getElementById('partner-modal').classList.add('open');
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
