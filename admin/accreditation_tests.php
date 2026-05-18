<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='save_test') {
        $tid   = (int)($_POST['test_id']??0);
        $name  = trim($_POST['name']??'');
        $desc  = trim($_POST['description']??'');
        $score = max(1,min(100,(int)($_POST['passing_score']??70)));
        $isActive = isset($_POST['is_active'])?1:0;

        // Build questions array from POST
        $questions = [];
        $qs = $_POST['q']??[];
        $opts = $_POST['opts']??[];
        $answers = $_POST['answer']??[];
        foreach ($qs as $i => $qtext) {
            $qtext = trim($qtext);
            if (!$qtext) continue;
            $qOpts = array_filter(array_map('trim', $opts[$i]??[]));
            if (count($qOpts) < 2) continue;
            $questions[] = [
                'q'            => $qtext,
                'options'      => array_values($qOpts),
                'answer_index' => (int)($answers[$i]??0),
            ];
        }
        if (!$name) { $msg='Name required.'; $msgType='danger'; }
        elseif (count($questions) < 1) { $msg='At least 1 question required.'; $msgType='danger'; }
        else {
            $qJson = json_encode($questions);
            if ($tid) {
                dbAffect("UPDATE crm_accreditation_tests SET name=?,description=?,passing_score=?,questions=?,is_active=? WHERE id=?",
                    [$name,$desc,$score,$qJson,$isActive,$tid]);
                $msg='Test updated.'; $msgType='success';
            } else {
                dbExec("INSERT INTO crm_accreditation_tests (name,description,passing_score,questions,is_active) VALUES (?,?,?,?,?)",
                    [$name,$desc,$score,$qJson,$isActive]);
                $msg='Test created.'; $msgType='success';
            }
        }
    } elseif ($act==='delete_test') {
        $tid = (int)($_POST['test_id']??0);
        if ($tid) { dbAffect("DELETE FROM crm_accreditation_tests WHERE id=?",[$tid]); $msg='Test deleted.'; $msgType='success'; }
    } elseif ($act==='toggle_test') {
        $tid = (int)($_POST['test_id']??0);
        if ($tid) { dbAffect("UPDATE crm_accreditation_tests SET is_active=1-is_active WHERE id=?",[$tid]); }
        header('Location: accreditation_tests.php'); exit;
    }
}

$tests = dbRows("SELECT t.*,(SELECT COUNT(*) FROM crm_client_test_results r WHERE r.test_id=t.id) AS attempt_count,(SELECT COUNT(*) FROM crm_client_test_results r WHERE r.test_id=t.id AND r.passed=1) AS pass_count FROM crm_accreditation_tests t ORDER BY t.created_at DESC");
$editTest = isset($_GET['edit']) ? dbRow("SELECT * FROM crm_accreditation_tests WHERE id=?",[  (int)$_GET['edit']]) : null;

$pageTitle='Accreditation Tests'; $pageSection='accreditation_tests';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-clipboard-question"></i>Client Accreditation Tests</h1>
    <div class="breadcrumb">Quiz-based assessments clients must pass before advancing KYC levels</div>
  </div>
  <a href="?create=1" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Create Test</a>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<?php if(isset($_GET['create']) || $editTest): ?>
<!-- Test Editor -->
<?php $t = $editTest; ?>
<div class="card" style="margin-bottom:16px">
  <div class="card-header">
    <h2><i class="fa-solid fa-pen"></i><?= $t ? 'Edit Test: '.e($t->name) : 'Create New Test' ?></h2>
    <?php if($t): ?><a href="accreditation_tests.php" class="btn btn-sm btn-outline">← Cancel</a><?php endif; ?>
  </div>
  <form method="post" style="padding:18px" id="test-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_test">
    <input type="hidden" name="test_id" value="<?= $t?$t->id:0 ?>">
    <div class="form-row">
      <div class="form-group"><label class="form-label">Test Name *</label><input type="text" name="name" class="form-control" required value="<?= e($t->name??'') ?>"></div>
      <div class="form-group"><label class="form-label">Passing Score (%)</label><input type="number" name="passing_score" class="form-control" min="1" max="100" value="<?= $t->passing_score??70 ?>"></div>
    </div>
    <div class="form-group"><label class="form-label">Description</label><textarea name="description" class="form-control" rows="2"><?= e($t->description??'') ?></textarea></div>
    <label style="display:flex;align-items:center;gap:8px;margin-bottom:16px"><input type="checkbox" name="is_active" <?= ($t->is_active??1)?'checked':'' ?>> <span>Active (clients can take this test)</span></label>

    <div style="font-size:13px;font-weight:700;margin-bottom:12px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Questions</div>
    <div id="questions-container">
      <?php
      $qs = $t ? json_decode($t->questions??'[]',true) : [];
      if(!$qs) $qs = [['q'=>'','options'=>['','','',''],'answer_index'=>0]];
      foreach($qs as $qi=>$q): ?>
      <div class="question-block" style="background:rgba(255,255,255,.03);border:1px solid var(--bor);border-radius:10px;padding:14px;margin-bottom:12px" data-idx="<?= $qi ?>">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
          <span style="font-size:12px;font-weight:600;color:var(--acc)">Q<?= $qi+1 ?></span>
          <input type="text" name="q[<?= $qi ?>]" class="form-control" placeholder="Question text *" value="<?= e($q['q']??'') ?>" required style="flex:1">
          <button type="button" onclick="removeQ(this)" class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
          <?php for($oi=0;$oi<4;$oi++): ?>
          <div style="display:flex;align-items:center;gap:6px">
            <input type="radio" name="answer[<?= $qi ?>]" value="<?= $oi ?>" <?= ($q['answer_index']??0)==$oi?'checked':'' ?> title="Mark as correct answer">
            <input type="text" name="opts[<?= $qi ?>][<?= $oi ?>]" class="form-control" placeholder="Option <?= $oi+1 ?>" value="<?= e($q['options'][$oi]??'') ?>">
          </div>
          <?php endfor; ?>
        </div>
        <div style="font-size:11px;color:var(--fg2);margin-top:6px"><i class="fa-solid fa-circle-info"></i> Select the radio button next to the correct answer</div>
      </div>
      <?php endforeach; ?>
    </div>
    <button type="button" onclick="addQuestion()" class="btn btn-outline btn-sm" style="margin-bottom:16px"><i class="fa-solid fa-plus"></i> Add Question</button>
    <div style="display:flex;gap:8px">
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Test</button>
      <a href="accreditation_tests.php" class="btn btn-outline">Cancel</a>
    </div>
  </form>
</div>
<?php else: ?>

<!-- Tests List -->
<div class="card" style="padding:0">
  <?php if(!$tests): ?>
  <div class="empty" style="padding:40px"><i class="fa-solid fa-clipboard-question"></i><p>No accreditation tests yet.</p><a href="?create=1" class="btn btn-primary" style="margin-top:12px"><i class="fa-solid fa-plus"></i> Create First Test</a></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>Name</th><th>Passing Score</th><th>Questions</th><th>Attempts</th><th>Pass Rate</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach($tests as $t):
      $qCount = count(json_decode($t->questions??'[]',true));
      $passRate = $t->attempt_count>0 ? round(($t->pass_count/$t->attempt_count)*100,0) : 0;
    ?>
    <tr>
      <td>
        <div style="font-weight:600"><?= e($t->name) ?></div>
        <?php if($t->description): ?><div style="font-size:11px;color:var(--fg2)"><?= e(mb_strimwidth($t->description,0,60,'…')) ?></div><?php endif; ?>
      </td>
      <td><?= $t->passing_score ?>%</td>
      <td><?= $qCount ?></td>
      <td><?= number_format($t->attempt_count) ?></td>
      <td>
        <?php if($t->attempt_count > 0): ?>
        <div style="display:flex;align-items:center;gap:6px">
          <div style="flex:1;height:6px;background:var(--bg2);border-radius:3px"><div style="width:<?= $passRate ?>%;height:100%;background:<?= $passRate>=70?'var(--green)':'var(--red)' ?>;border-radius:3px"></div></div>
          <span style="font-size:12px"><?= $passRate ?>%</span>
        </div>
        <?php else: ?><span style="color:var(--fg2);font-size:12px">—</span><?php endif; ?>
      </td>
      <td><?= $t->is_active?'<span class="badge badge-green">Active</span>':'<span class="badge">Inactive</span>' ?></td>
      <td>
        <a href="?edit=<?= $t->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-pen"></i></a>
        <form method="post" style="display:inline"><<?= csrf_field() ?><input type="hidden" name="action" value="toggle_test"><input type="hidden" name="test_id" value="<?= $t->id ?>"><button class="btn btn-xs btn-outline" title="Toggle active"><?= $t->is_active?'Pause':'Enable' ?></button></form>
        <?php if($t->attempt_count==0): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete this test?')"><<?= csrf_field() ?><input type="hidden" name="action" value="delete_test"><input type="hidden" name="test_id" value="<?= $t->id ?>"><button class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button></form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php endif; ?>
</div>

<!-- Info box -->
<div class="card" style="margin-top:16px">
  <div class="card-header"><h3><i class="fa-solid fa-circle-info"></i>How Accreditation Tests Work</h3></div>
  <div style="padding:16px 18px;font-size:13px;color:var(--fg2);line-height:1.7">
    <p>Tests are linked to KYC verification levels. A client must pass the assigned test before they can submit documents for that level.</p>
    <p>Each test is a multiple-choice quiz. The passing score (%) determines the minimum correct answers needed.</p>
    <p>Results are recorded in <code>crm_client_test_results</code> and visible in the History tab of each client profile.</p>
    <p>Clients can retake tests if they fail, up to a system-configured limit.</p>
  </div>
</div>

<?php endif; ?>

<script nonce="<?= htmlspecialchars(CSP_NONCE,ENT_QUOTES) ?>">
let qIdx = document.querySelectorAll('.question-block').length;
function addQuestion() {
  const c = document.getElementById('questions-container');
  const div = document.createElement('div');
  div.className = 'question-block';
  div.style.cssText = 'background:rgba(255,255,255,.03);border:1px solid var(--bor);border-radius:10px;padding:14px;margin-bottom:12px';
  div.dataset.idx = qIdx;
  div.innerHTML = `<div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
    <span style="font-size:12px;font-weight:600;color:var(--acc)">Q${qIdx+1}</span>
    <input type="text" name="q[${qIdx}]" class="form-control" placeholder="Question text *" required style="flex:1">
    <button type="button" onclick="removeQ(this)" class="btn btn-xs btn-danger"><i class="fa-solid fa-trash"></i></button>
  </div>
  <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
    ${[0,1,2,3].map(oi=>`<div style="display:flex;align-items:center;gap:6px">
      <input type="radio" name="answer[${qIdx}]" value="${oi}" ${oi===0?'checked':''} title="Correct answer">
      <input type="text" name="opts[${qIdx}][${oi}]" class="form-control" placeholder="Option ${oi+1}">
    </div>`).join('')}
  </div>
  <div style="font-size:11px;color:var(--fg2);margin-top:6px"><i class="fa-solid fa-circle-info"></i> Select the radio button next to the correct answer</div>`;
  c.appendChild(div);
  qIdx++;
}
function removeQ(btn) {
  const block = btn.closest('.question-block');
  if (document.querySelectorAll('.question-block').length <= 1) { toast('Must have at least 1 question','warning'); return; }
  block.remove();
}
</script>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
