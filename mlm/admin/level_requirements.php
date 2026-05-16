<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Level Requirements';
$pageSection = 'level_requirements';
$ok = $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    global $mlm_db;
    $mlm_db->beginTransaction();
    try {
        for ($lvl = 1; $lvl <= MLM_MAX_LEVELS; $lvl++) {
            $refs = (int)($_POST['refs'][$lvl] ?? 0);
            $vol  = (float)($_POST['vol'][$lvl] ?? 0);
            $desc = trim($_POST['desc'][$lvl] ?? '');
            $old = mlmRow("SELECT * FROM mlm_level_requirements WHERE level=?", [$lvl]);
            mlmAffect(
                "INSERT INTO mlm_level_requirements (level, required_direct_refs, required_business_volume, description)
                 VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE
                 required_direct_refs=VALUES(required_direct_refs),
                 required_business_volume=VALUES(required_business_volume),
                 description=VALUES(description)",
                [$lvl, $refs, $vol, $desc]
            );
            AuditLogger::log('update_level_requirement', 'mlm_level_requirements', $lvl,
                $old ? ['refs'=>$old->required_direct_refs,'vol'=>$old->required_business_volume] : null,
                ['refs'=>$refs,'vol'=>$vol]
            );
        }
        $mlm_db->commit();
        $ok = 'Level requirements saved.';
    } catch (Exception $e) {
        $mlm_db->rollBack();
        $err = $e->getMessage();
    }
}

$requirements = mlmRows("SELECT * FROM mlm_level_requirements ORDER BY level");
$reqByLevel = [];
foreach ($requirements as $r) $reqByLevel[(int)$r->level] = $r;

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Level Requirements</h1><p>Configure advancement criteria for each level (L1–L20)</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif; ?>

<div class="alert alert-info" style="margin-bottom:16px">
  <i class="fa fa-info-circle"></i>
  Users must meet <b>BOTH</b> criteria simultaneously to advance. Changes apply to the next advancement check.
</div>

<form method="POST">
  <?=csrf_field()?>
  <div class="tbl-wrap">
    <div class="tbl-head"><h3>Level 1 – 20 Requirements</h3>
      <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save All</button>
    </div>
    <table>
      <thead><tr><th style="width:60px">Level</th><th>Direct Referrals Required</th><th>Business Volume Required ($)</th><th>Description</th></tr></thead>
      <tbody>
      <?php for($lvl=1;$lvl<=MLM_MAX_LEVELS;$lvl++):
        $r = $reqByLevel[$lvl] ?? null; ?>
      <tr>
        <td><span class="badge badge-info">L<?=$lvl?></span></td>
        <td><input type="number" name="refs[<?=$lvl?>]" class="form-control" style="width:120px" min="0" value="<?=(int)($r->required_direct_refs??0)?>"></td>
        <td><input type="number" name="vol[<?=$lvl?>]" class="form-control" style="width:160px" min="0" step="0.01" value="<?=number_format((float)($r->required_business_volume??0),2,'.','')?>"></td>
        <td><input type="text" name="desc[<?=$lvl?>]" class="form-control" placeholder="Optional description" value="<?=e($r->description??'')?>"></td>
      </tr>
      <?php endfor; ?>
      </tbody>
    </table>
  </div>
  <div style="margin-top:14px;text-align:right">
    <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save All Requirements</button>
  </div>
</form>
<?php include __DIR__.'/_layout_end.php'; ?>
