<?php
/**
 * Admin — Account Types & MT5 Groups
 * Define trading account types (Standard, ECN, Pro, Islamic, etc.)
 * Each type maps to one or more MT5 server groups.
 * IB commission rates can be set per group on the IB commission levels page.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Actions ──────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    $id  = (int)($_POST['at_id']??0);

    if (in_array($act,['add','edit'])) {
        $name        = trim($_POST['name']??'');
        $mt5_group   = trim($_POST['mt5_group']??'');
        $description = trim($_POST['description']??'');
        $min_deposit = max(0,(float)($_POST['min_deposit']??0));
        $max_leverage= max(1,(int)($_POST['max_leverage']??500));
        $spread_type = $_POST['spread_type']??'floating';
        $comm_per_lot= max(0,(float)($_POST['commission_per_lot']??0));
        $swap_free   = isset($_POST['swap_free'])?1:0;
        $currency    = trim($_POST['currency']??'USD');
        $color       = trim($_POST['color']??'#6366f1');
        $icon        = trim($_POST['icon']??'fa-chart-line');
        $sort_order  = max(0,(int)($_POST['sort_order']??0));
        $enabled     = isset($_POST['enabled'])?1:0;

        // Features: textarea, one per line → JSON
        $featLines = array_filter(array_map('trim',explode("\n",$_POST['features']??'')));
        $featJson  = json_encode(array_values($featLines));

        if (!$name || !$mt5_group) { $msg='Name and MT5 Group are required.'; $msgType='danger'; }
        else {
            if ($act==='add' || $id===0) {
                $id = dbExec("INSERT INTO crm_account_types (name,mt5_group,description,min_deposit,max_leverage,spread_type,commission_per_lot,swap_free,currency,features,color,icon,enabled,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                    [$name,$mt5_group,$description,$min_deposit,$max_leverage,$spread_type,$comm_per_lot,$swap_free,$currency,$featJson,$color,$icon,$enabled,$sort_order]);
                audit($admin->id,$admin->name,'add_account_type','account_type',$id,"Added: $name → $mt5_group");
                $msg="Account type '$name' added."; $msgType='success';
            } else {
                dbAffect("UPDATE crm_account_types SET name=?,mt5_group=?,description=?,min_deposit=?,max_leverage=?,spread_type=?,commission_per_lot=?,swap_free=?,currency=?,features=?,color=?,icon=?,enabled=?,sort_order=? WHERE id=?",
                    [$name,$mt5_group,$description,$min_deposit,$max_leverage,$spread_type,$comm_per_lot,$swap_free,$currency,$featJson,$color,$icon,$enabled,$sort_order,$id]);
                audit($admin->id,$admin->name,'edit_account_type','account_type',$id,"Edited: $name → $mt5_group");
                $msg="Account type '$name' updated."; $msgType='success';
            }
        }
    } elseif ($act==='toggle') {
        $id = (int)($_POST['at_id']??0);
        dbAffect("UPDATE crm_account_types SET enabled=1-enabled WHERE id=?",[$id]);
        $msg='Account type status toggled.'; $msgType='success';
    } elseif ($act==='delete') {
        $id = (int)($_POST['at_id']??0);
        $at = dbRow("SELECT name FROM crm_account_types WHERE id=?",[$id]);
        dbAffect("DELETE FROM crm_account_types WHERE id=?",[$id]);
        dbAffect("DELETE FROM crm_ib_group_rates WHERE mt5_group=(SELECT mt5_group FROM crm_account_types WHERE id=? LIMIT 1)",[$id]);
        audit($admin->id,$admin->name,'delete_account_type','account_type',$id,"Deleted: ".($at->name??''));
        $msg='Account type deleted.'; $msgType='success';
    }
}

// Load edit target
$editAt = null;
if (isset($_GET['edit'])) {
    $editAt = dbRow("SELECT * FROM crm_account_types WHERE id=?",[(int)$_GET['edit']]);
    if ($editAt && $editAt->features) {
        $editAt->features_text = implode("\n", json_decode($editAt->features,true)??[]);
    } else { $editAt->features_text = ''; }
}

$accountTypes = dbRows("SELECT at.*,
    (SELECT COUNT(*) FROM crm_clients c WHERE c.mt5_group=at.mt5_group) AS client_count
    FROM crm_account_types at ORDER BY at.sort_order, at.id");

// Fetch MT5 groups from server (for autocomplete / reference)
$mt5Groups = [];
$grpRes = apiGet('/api/User/groups');
if ($grpRes['success']??false) {
    $mt5Groups = $grpRes['groups'] ?? [];
}

$spreadTypes = ['floating'=>'Floating','fixed'=>'Fixed','raw'=>'Raw/Zero'];
$icons = ['fa-chart-line'=>'Chart Line','fa-star'=>'Star','fa-crown'=>'Crown','fa-bolt'=>'Lightning','fa-gem'=>'Diamond','fa-shield-halved'=>'Shield','fa-fire'=>'Fire','fa-leaf'=>'Leaf (Islamic)'];

$pageTitle='Account Types'; $pageSection='account_types';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-layer-group"></i>Account Types</h1>
    <div class="breadcrumb">Define trading account types and map them to MT5 server groups</div></div>
  <button class="btn btn-primary" onclick="openModal('addModal')"><i class="fa-solid fa-plus"></i> Add Account Type</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- HOW IT WORKS -->
<div style="background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px;margin-bottom:18px;font-size:13px">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> How Account Types & Groups Work:</strong>
  <ul style="margin:8px 0 0 20px;line-height:2">
    <li>Each account type maps to a <strong>MT5 server group</strong> (e.g. <code>real\Standard</code>, <code>real\ECN</code>).</li>
    <li>When a client's MT5 group is known, the CRM automatically shows them the correct account type.</li>
    <li>IB commission rates can be set <strong>per group</strong> — go to <a href="ib_group_commissions.php" style="color:var(--acc)">IB Group Rates</a>.</li>
    <li>When a client deposits, the system checks their MT5 group and applies the matching IB group rate (overrides the default rate if found).</li>
  </ul>
</div>

<!-- MT5 Server Groups (live) -->
<?php if($mt5Groups): ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-server"></i>MT5 Server Groups (<?= count($mt5Groups) ?> found)</h2></div>
  <div style="padding:12px 16px;display:flex;flex-wrap:wrap;gap:8px">
    <?php foreach($mt5Groups as $g): ?>
      <code style="background:var(--glass);border:1px solid var(--bor);padding:4px 10px;border-radius:5px;font-size:12px;cursor:pointer"
        onclick="copyGroup('<?= e(addslashes($g)) ?>')" title="Click to copy"><?= e($g) ?></code>
    <?php endforeach; ?>
  </div>
  <div style="padding:0 16px 10px;font-size:11px;color:var(--muted)"><i class="fa-solid fa-hand-pointer"></i> Click any group to copy it</div>
</div>
<?php endif; ?>

<!-- Account Types List -->
<div class="card">
  <div class="card-header"><h2>Configured Account Types (<?= count($accountTypes) ?>)</h2></div>
  <?php if(!$accountTypes): ?>
    <div class="empty"><i class="fa-solid fa-layer-group"></i><p>No account types configured yet. Add one above.</p></div>
  <?php else: ?>
  <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:16px;padding:16px">
    <?php foreach($accountTypes as $at):
      $features = json_decode($at->features??'[]',true)??[];
    ?>
    <div style="background:var(--glass);border:1px solid var(--bor);border-radius:12px;overflow:hidden;<?= $at->enabled?'':'opacity:.55' ?>">
      <!-- Header bar -->
      <div style="background:<?= e($at->color) ?>;padding:14px 18px;display:flex;justify-content:space-between;align-items:center">
        <div>
          <i class="fa-solid <?= e($at->icon) ?>" style="font-size:18px;margin-right:8px"></i>
          <strong style="font-size:16px"><?= e($at->name) ?></strong>
        </div>
        <div style="font-size:11px;opacity:.85"><?= e($at->currency) ?></div>
      </div>
      <!-- Body -->
      <div style="padding:14px 18px">
        <div style="font-size:12px;color:var(--muted);margin-bottom:10px">
          <i class="fa-solid fa-server" style="width:16px"></i> <code><?= e($at->mt5_group) ?></code>
        </div>
        <?php if($at->description): ?>
          <p style="font-size:13px;color:var(--fg);margin:0 0 10px"><?= e($at->description) ?></p>
        <?php endif; ?>
        <div class="grid-form-2" style="gap:6px;font-size:12px;margin-bottom:12px">
          <div><span style="color:var(--muted)">Min Deposit:</span> <strong><?= money($at->min_deposit,0) ?></strong></div>
          <div><span style="color:var(--muted)">Max Leverage:</span> <strong>1:<?= $at->max_leverage ?></strong></div>
          <div><span style="color:var(--muted)">Spread:</span> <strong><?= ucfirst($at->spread_type) ?></strong></div>
          <div><span style="color:var(--muted)">Commission/Lot:</span> <strong><?= $at->commission_per_lot > 0 ? '$'.$at->commission_per_lot : 'None' ?></strong></div>
          <div><span style="color:var(--muted)">Swap:</span> <strong><?= $at->swap_free ? '<span style="color:#22c55e">Free (Islamic)</span>' : 'Yes' ?></strong></div>
          <div><span style="color:var(--muted)">Clients:</span> <strong><?= $at->client_count ?></strong></div>
        </div>
        <?php if($features): ?>
        <div style="margin-bottom:12px">
          <?php foreach($features as $f): ?>
            <div style="font-size:12px;padding:2px 0"><i class="fa-solid fa-check" style="color:#22c55e;width:16px"></i><?= e($f) ?></div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div style="display:flex;gap:8px;align-items:center">
          <a href="?edit=<?= $at->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i> Edit</a>
          <form method="post" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle">
            <input type="hidden" name="at_id" value="<?= $at->id ?>">
            <button class="btn btn-xs btn-outline"><?= $at->enabled?'Disable':'Enable' ?></button>
          </form>
          <a href="ib_group_commissions.php?group=<?= urlencode($at->mt5_group) ?>" class="btn btn-xs btn-primary"><i class="fa-solid fa-percent"></i> IB Rates</a>
          <form method="post" style="display:inline;margin-left:auto" onsubmit="return confirm('Delete this account type?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="at_id" value="<?= $at->id ?>">
            <button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button>
          </form>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<!-- Add/Edit Modal -->
<div class="modal-overlay <?= $editAt?'open':'' ?>" id="addModal">
  <div class="modal" style="max-width:720px">
    <div class="modal-header">
      <h3><?= $editAt?'Edit Account Type':'Add Account Type' ?></h3>
      <button class="modal-close">×</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $editAt?'edit':'add' ?>">
      <?php if($editAt): ?><input type="hidden" name="at_id" value="<?= $editAt->id ?>"><?php endif; ?>
      <div class="modal-body">
        <div class="grid-form-2">
          <div class="form-group">
            <label>Account Type Name *</label>
            <input type="text" name="name" class="form-control" required value="<?= e($editAt->name??'') ?>" placeholder="e.g. Standard, ECN, Pro, Islamic">
          </div>
          <div class="form-group">
            <label>MT5 Server Group * <span style="font-size:11px;color:var(--muted)">(exact group name)</span></label>
            <input type="text" name="mt5_group" class="form-control" required id="mt5GroupInput" value="<?= e($editAt->mt5_group??'') ?>" placeholder="e.g. real\Standard" list="mt5GroupList">
            <?php if($mt5Groups): ?>
            <datalist id="mt5GroupList">
              <?php foreach($mt5Groups as $g): ?>
                <option value="<?= e($g) ?>">
              <?php endforeach; ?>
            </datalist>
            <?php endif; ?>
          </div>
          <div class="form-group">
            <label>Currency</label>
            <input type="text" name="currency" class="form-control" value="<?= e($editAt->currency??'USD') ?>" placeholder="USD, EUR…">
          </div>
          <div class="form-group">
            <label>Sort Order</label>
            <input type="number" name="sort_order" class="form-control" min="0" value="<?= (int)($editAt->sort_order??0) ?>">
          </div>
          <div class="form-group">
            <label>Minimum Deposit ($)</label>
            <input type="number" name="min_deposit" class="form-control" min="0" step="0.01" value="<?= $editAt->min_deposit??0 ?>">
          </div>
          <div class="form-group">
            <label>Max Leverage</label>
            <select name="max_leverage" class="form-control">
              <?php foreach([10,25,50,100,200,500,1000,2000,3000] as $lv): ?>
                <option value="<?= $lv ?>" <?= ($editAt->max_leverage??500)==$lv?'selected':'' ?>>1:<?= $lv ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Spread Type</label>
            <select name="spread_type" class="form-control">
              <?php foreach($spreadTypes as $v=>$l): ?>
                <option value="<?= $v ?>" <?= ($editAt->spread_type??'floating')===$v?'selected':'' ?>><?= $l ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label>Commission Per Lot ($, 0 = none)</label>
            <input type="number" name="commission_per_lot" class="form-control" min="0" step="0.01" value="<?= $editAt->commission_per_lot??0 ?>">
          </div>
          <div class="form-group">
            <label>Badge Color</label>
            <input type="color" name="color" class="form-control" style="height:40px;padding:4px" value="<?= e($editAt->color??'#6366f1') ?>">
          </div>
          <div class="form-group">
            <label>Icon</label>
            <select name="icon" class="form-control">
              <?php foreach($icons as $v=>$l): ?>
                <option value="<?= $v ?>" <?= ($editAt->icon??'fa-chart-line')===$v?'selected':'' ?>><? ?><?= $l ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-group">
          <label>Description</label>
          <textarea name="description" class="form-control" rows="2" placeholder="Short description shown to clients"><?= e($editAt->description??'') ?></textarea>
        </div>
        <div class="form-group">
          <label>Features <span style="font-size:11px;color:var(--muted)">(one per line, shown as ✓ checkmarks)</span></label>
          <textarea name="features" class="form-control" rows="5" placeholder="Tight spreads from 0.1 pips&#10;No requotes&#10;24/7 support&#10;Instant execution"><?= e($editAt->features_text??'') ?></textarea>
        </div>
        <div style="display:flex;gap:20px">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
            <input type="checkbox" name="swap_free" value="1" <?= ($editAt->swap_free??0)?'checked':'' ?>> Swap-Free (Islamic)
          </label>
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
            <input type="checkbox" name="enabled" value="1" <?= ($editAt->enabled??1)?'checked':'' ?>> Enabled
          </label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline modal-close">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> <?= $editAt?'Save Changes':'Add Account Type' ?></button>
      </div>
    </form>
  </div>
</div>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function copyGroup(g) {
  navigator.clipboard.writeText(g).then(function(){
    var el = document.getElementById('mt5GroupInput');
    if(el) el.value = g;
  });
}
<?php if($editAt): ?>
document.addEventListener('DOMContentLoaded',function(){document.getElementById('addModal').classList.add('open');});
<?php endif; ?>
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
