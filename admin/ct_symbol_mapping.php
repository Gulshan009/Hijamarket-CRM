<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='add_suffix') {
        $suffix = trim($_POST['suffix']??'');
        if ($suffix) {
            dbExec("INSERT INTO ct_symbol_mappings (mapping_type,suffix,is_active) VALUES ('auto_suffix',?,1)",[$suffix]);
            $msg="Suffix '$suffix' added."; $msgType='success';
        } else { $msg='Suffix cannot be empty.'; $msgType='danger'; }

    } elseif ($act==='delete_suffix') {
        dbAffect("DELETE FROM ct_symbol_mappings WHERE id=? AND mapping_type='auto_suffix'",[(int)($_POST['id']??0)]);
        $msg='Suffix removed.'; $msgType='success';

    } elseif ($act==='toggle_suffix') {
        dbAffect("UPDATE ct_symbol_mappings SET is_active=1-is_active WHERE id=?",[(int)($_POST['id']??0)]);
        header('Location: ct_symbol_mapping'); exit;

    } elseif ($act==='add_manual') {
        $rawSymbols = array_filter(array_map('trim', $_POST['symbols']??[]));
        if (count($rawSymbols) >= 2) {
            dbExec("INSERT INTO ct_symbol_mappings (mapping_type,symbols,is_active) VALUES ('manual',?,1)",[json_encode(array_values($rawSymbols))]);
            $msg='Manual mapping added.'; $msgType='success';
        } else { $msg='Provide at least 2 symbol names.'; $msgType='danger'; }

    } elseif ($act==='delete_manual') {
        dbAffect("DELETE FROM ct_symbol_mappings WHERE id=? AND mapping_type='manual'",[(int)($_POST['id']??0)]);
        $msg='Mapping removed.'; $msgType='success';

    } elseif ($act==='toggle_manual') {
        dbAffect("UPDATE ct_symbol_mappings SET is_active=1-is_active WHERE id=?",[(int)($_POST['id']??0)]);
        header('Location: ct_symbol_mapping'); exit;

    } elseif ($act==='test_mapping') {
        $sym1 = strtoupper(trim($_POST['test_sym1']??''));
        $sym2 = strtoupper(trim($_POST['test_sym2']??''));
        if ($sym1 && $sym2) {
            $mapped = false; $method = '';
            // Check manual first
            $manuals = dbRows("SELECT * FROM ct_symbol_mappings WHERE mapping_type='manual' AND is_active=1");
            foreach ($manuals as $m) {
                $syms = json_decode($m->symbols??'[]',true);
                if (in_array($sym1,$syms) && in_array($sym2,$syms)) { $mapped=true; $method="Manual mapping #{$m->id}"; break; }
            }
            if (!$mapped) {
                // Check auto-suffix
                $suffixes = dbRows("SELECT suffix FROM ct_symbol_mappings WHERE mapping_type='auto_suffix' AND is_active=1");
                foreach ($suffixes as $s) {
                    $base1 = rtrim($sym1,'!.\''); $base2 = rtrim($sym2,'!.\'');
                    if ($base1 === $base2 || ($sym1.$s->suffix===$sym2) || ($sym2.$s->suffix===$sym1)) {
                        $mapped=true; $method="Auto-suffix '{$s->suffix}'"; break;
                    }
                }
            }
            $msg = $mapped ? "✓ $sym1 ↔ $sym2 are mapped via $method" : "✗ No mapping found between $sym1 and $sym2";
            $msgType = $mapped ? 'success' : 'warning';
        }
    }
}

$suffixes = dbRows("SELECT * FROM ct_symbol_mappings WHERE mapping_type='auto_suffix' ORDER BY id");
$manuals  = dbRows("SELECT * FROM ct_symbol_mappings WHERE mapping_type='manual' ORDER BY id");

$pageTitle = 'Symbol Mapping'; $pageSection = 'ct_symbol_mapping';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-shuffle"></i>Symbol Mapping</h1>
    <div class="breadcrumb">Ensure copy trading works when master and investor accounts use different symbol names</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Explanation -->
<div class="card" style="margin-bottom:16px;border-left:3px solid var(--bor-acc)">
  <div style="padding:14px 18px;font-size:13px;color:var(--fg2);line-height:1.7">
    <i class="fa-solid fa-circle-info" style="color:var(--acc)"></i>
    Symbol mapping allows copy trading when master and investor accounts are on different MT5 groups that use different naming conventions (e.g. <code>EURUSD</code> vs <code>EURUSD!</code> vs <code>EURUSDm</code>).
    <strong style="color:var(--fg)"> Manual mappings take priority over auto-suffix mappings.</strong>
  </div>
</div>

<div class="grid-2">

<!-- Auto-Suffix Section -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-wand-magic-sparkles"></i>Auto-Suffix Mappings</h2></div>
  <div style="padding:14px 18px">
    <p style="font-size:13px;color:var(--fg2);margin-bottom:12px">The system automatically appends these suffixes to try matching symbols. E.g. suffix "!" maps EURUSD → EURUSD!</p>
    <?php if($suffixes): ?>
    <table class="data-table" style="margin-bottom:14px">
      <thead><tr><th>Suffix</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach($suffixes as $s): ?>
      <tr>
        <td><code style="background:var(--bg2);padding:2px 8px;border-radius:4px;font-size:13px"><?= e($s->suffix) ?></code></td>
        <td><?= $s->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge">Inactive</span>' ?></td>
        <td>
          <form method="post" style="display:inline"><<?= csrf_field() ?><input type="hidden" name="action" value="toggle_suffix"><input type="hidden" name="id" value="<?= $s->id ?>"><button class="btn btn-xs btn-outline"><?= $s->is_active?'Disable':'Enable' ?></button></form>
          <form method="post" style="display:inline" onsubmit="return confirm('Remove suffix?')"><<?= csrf_field() ?><input type="hidden" name="action" value="delete_suffix"><input type="hidden" name="id" value="<?= $s->id ?>"><button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button></form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
    <p style="color:var(--fg2);font-size:13px;margin-bottom:12px">No auto-suffixes configured.</p>
    <?php endif; ?>
    <form method="post" style="display:flex;gap:8px">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_suffix">
      <input type="text" name="suffix" class="form-control" placeholder="e.g. ! or m or .r" maxlength="10" style="width:120px" required>
      <button class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Add Suffix</button>
    </form>
  </div>
</div>

<!-- Manual Mappings Section -->
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-arrows-left-right"></i>Manual Mappings</h2>
    <button onclick="document.getElementById('manual-modal').classList.add('open')" class="btn btn-sm btn-primary"><i class="fa-solid fa-plus"></i> Add Mapping</button>
  </div>
  <div style="padding:14px 18px">
    <p style="font-size:13px;color:var(--fg2);margin-bottom:12px">Each row groups symbol names that represent the same instrument on different servers.</p>
    <?php if($manuals): ?>
    <table class="data-table">
      <thead><tr><th>Symbols</th><th>Status</th><th>Actions</th></tr></thead>
      <tbody>
      <?php foreach($manuals as $m):
        $syms = json_decode($m->symbols??'[]',true) ?: [];
      ?>
      <tr>
        <td>
          <?php foreach($syms as $sym): ?>
          <code style="background:var(--bg2);padding:2px 6px;border-radius:4px;font-size:12px;margin-right:4px"><?= e($sym) ?></code>
          <?php endforeach; ?>
        </td>
        <td><?= $m->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge">Inactive</span>' ?></td>
        <td>
          <form method="post" style="display:inline"><<?= csrf_field() ?><input type="hidden" name="action" value="toggle_manual"><input type="hidden" name="id" value="<?= $m->id ?>"><button class="btn btn-xs btn-outline"><?= $m->is_active?'Disable':'Enable' ?></button></form>
          <form method="post" style="display:inline" onsubmit="return confirm('Remove mapping?')"><<?= csrf_field() ?><input type="hidden" name="action" value="delete_manual"><input type="hidden" name="id" value="<?= $m->id ?>"><button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button></form>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?><p style="color:var(--fg2);font-size:13px">No manual mappings configured.</p><?php endif; ?>
  </div>
</div>

<!-- Test Tool -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-flask"></i>Test Mapping</h2></div>
  <form method="post" style="padding:14px 18px;display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap">
    <?= csrf_field() ?><input type="hidden" name="action" value="test_mapping">
    <div class="form-group" style="margin:0"><label class="form-label">Symbol A</label><input type="text" name="test_sym1" class="form-control" placeholder="EURUSD" style="width:120px" required></div>
    <div style="padding-bottom:6px;color:var(--fg2)">↔</div>
    <div class="form-group" style="margin:0"><label class="form-label">Symbol B</label><input type="text" name="test_sym2" class="form-control" placeholder="EURUSD!" style="width:120px" required></div>
    <button class="btn btn-outline" style="margin-bottom:0"><i class="fa-solid fa-vial"></i> Test</button>
  </form>
</div>

<!-- Priority explanation -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list-ol"></i>Mapping Priority</h2></div>
  <div style="padding:14px 18px;font-size:13px;color:var(--fg2);line-height:1.8">
    <p><strong style="color:var(--fg)">1. Manual mappings</strong> are checked first. If the master symbol and investor symbol both appear in the same manual mapping group, the position copies successfully.</p>
    <p><strong style="color:var(--fg)">2. Auto-suffix mappings</strong> are tried if no manual mapping matches. The system tries appending each suffix to the master symbol and checks if the result is available in the investor's group.</p>
    <p><strong style="color:var(--fg)">3. If no mapping succeeds</strong>, the position fails to copy and an error is logged in the system.</p>
  </div>
</div>

</div>

<!-- Manual Mapping Modal -->
<div class="modal-overlay" id="manual-modal">
<div class="modal" style="max-width:460px">
  <div class="modal-header"><h3>Add Manual Symbol Mapping</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post" style="padding:0 18px 18px">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_manual">
    <p style="font-size:13px;color:var(--fg2);margin-bottom:12px">Enter all symbol names that represent the same instrument (minimum 2).</p>
    <div id="symbol-rows">
      <div class="form-row" style="margin-bottom:6px">
        <input type="text" name="symbols[]" class="form-control" placeholder="EURUSD" required>
        <input type="text" name="symbols[]" class="form-control" placeholder="EURUSD!" required>
      </div>
    </div>
    <button type="button" onclick="addSymbolRow()" class="btn btn-outline btn-sm" style="margin-bottom:12px"><i class="fa-solid fa-plus"></i> Add Symbol</button><br>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Mapping</button>
  </form>
</div>
</div>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
function addSymbolRow() {
  const div = document.createElement('div');
  div.className = 'form-row'; div.style.marginBottom='6px';
  div.innerHTML = '<input type="text" name="symbols[]" class="form-control" placeholder="Symbol name">'
    +'<button type="button" onclick="this.parentNode.remove()" class="btn btn-xs btn-danger"><i class="fa-solid fa-minus"></i></button>';
  document.getElementById('symbol-rows').appendChild(div);
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
