<?php
/**
 * Client Portal — Accreditation Tests
 * Lists active tests, lets client take them, and shows pass/fail history.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';
$activeTest = null;

// ── Handle answer submission ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $testId  = (int)($_POST['test_id'] ?? 0);
    $answers = $_POST['answer'] ?? []; // [question_index => answer_index]

    $test = $testId ? dbRow("SELECT * FROM crm_accreditation_tests WHERE id=? AND is_active=1", [$testId]) : null;
    if ($test) {
        $questions = json_decode($test->questions, true) ?: [];
        $total     = count($questions);
        $correct   = 0;

        $submittedAnswers = [];
        foreach ($questions as $i => $q) {
            $submitted   = isset($answers[$i]) ? (int)$answers[$i] : -1;
            $isCorrect   = ($submitted === (int)$q['answer_index']);
            if ($isCorrect) $correct++;
            $submittedAnswers[] = ['submitted' => $submitted, 'correct' => (int)$q['answer_index'], 'ok' => $isCorrect];
        }

        $score  = $total > 0 ? (int)round($correct / $total * 100) : 0;
        $passed = $score >= (int)$test->passing_score;

        dbExec("INSERT INTO crm_client_test_results (client_id, test_id, score, passed, answers) VALUES (?,?,?,?,?)",
            [$client->id, $testId, $score, $passed ? 1 : 0, json_encode($submittedAnswers)]);

        if ($passed) {
            notify('client', $client->id, 'Test Passed',
                'Congratulations! You passed "'.($test->name ?? 'accreditation test').'" with a score of '.$score.'%.');
            $msg = 'Test passed! Your score: '.$score.'% (required: '.$test->passing_score.'%).'; $msgType = 'success';
        } else {
            $msg = 'Test not passed. Your score: '.$score.'% (required: '.$test->passing_score.'%). You may retake it.'; $msgType = 'warning';
        }
    }
}

// ── Handle viewing a specific test ────────────────────────────────────────────
$viewId = (int)($_GET['take'] ?? 0);
if ($viewId) {
    $activeTest = dbRow("SELECT * FROM crm_accreditation_tests WHERE id=? AND is_active=1", [$viewId]);
}

// ── Load all active tests with client's best results ──────────────────────────
$tests = dbRows(
    "SELECT t.*,
        (SELECT MAX(r.score) FROM crm_client_test_results r WHERE r.client_id=? AND r.test_id=t.id) AS best_score,
        (SELECT COUNT(*)     FROM crm_client_test_results r WHERE r.client_id=? AND r.test_id=t.id AND r.passed=1) AS pass_count,
        (SELECT COUNT(*)     FROM crm_client_test_results r WHERE r.client_id=? AND r.test_id=t.id) AS attempt_count,
        (SELECT r.taken_at   FROM crm_client_test_results r WHERE r.client_id=? AND r.test_id=t.id AND r.passed=1 ORDER BY r.taken_at DESC LIMIT 1) AS passed_at
     FROM crm_accreditation_tests t
     WHERE t.is_active=1
     ORDER BY t.created_at",
    [$client->id, $client->id, $client->id, $client->id]
);

$pageTitle = 'Accreditation Tests'; $pageSection = 'accreditation';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-clipboard-question"></i>Accreditation Tests</h1>
    <div style="font-size:13px;color:var(--fg2)">Complete required tests to unlock account features</div>
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= e($msg) ?></div>
<?php endif; ?>

<?php if ($activeTest): ?>
<!-- ── Test Taking UI ────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-pencil"></i><?= e($activeTest->name) ?></h2>
    <a href="<?= USER_BASE ?>/accreditation" class="btn btn-xs btn-outline">← Back to Tests</a>
  </div>
  <?php if ($activeTest->description): ?>
  <div style="padding:12px 16px;font-size:13px;color:var(--fg2);border-bottom:1px solid var(--bor)"><?= e($activeTest->description) ?></div>
  <?php endif; ?>
  <div style="padding:14px 16px;font-size:13px;color:var(--fg2)">
    <i class="fa-solid fa-info-circle" style="color:var(--acc)"></i>
    Passing score: <strong><?= (int)$activeTest->passing_score ?>%</strong> ·
    <?php $qs = json_decode($activeTest->questions, true) ?: []; ?>
    <?= count($qs) ?> question<?= count($qs) != 1 ? 's' : '' ?> · Choose one answer per question
  </div>
  <form method="post" style="padding:0 16px 16px" id="test-form">
    <?= csrf_field() ?>
    <input type="hidden" name="test_id" value="<?= (int)$activeTest->id ?>">
    <?php foreach ($qs as $i => $q): ?>
    <div style="margin-bottom:20px;padding:16px;background:var(--inp);border-radius:10px;border:1px solid var(--bor)">
      <div style="font-weight:600;margin-bottom:12px;font-size:14px">
        <?= ($i+1) ?>. <?= e($q['q']) ?>
      </div>
      <?php foreach ($q['options'] as $oi => $opt): ?>
      <label style="display:flex;align-items:center;gap:10px;padding:9px 12px;border-radius:7px;cursor:pointer;transition:.12s;border:1px solid transparent;margin-bottom:6px"
             onmouseover="this.style.background='rgba(108,140,255,.06)'" onmouseout="this.style.background=''">
        <input type="radio" name="answer[<?= $i ?>]" value="<?= $oi ?>" required
               style="width:16px;height:16px;accent-color:var(--acc);flex-shrink:0">
        <span style="font-size:13px"><?= e($opt) ?></span>
      </label>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <button type="submit" class="btn btn-primary" style="width:100%"
            onclick="return confirm('Submit your answers? You cannot change them after submission.')">
      <i class="fa-solid fa-paper-plane"></i> Submit Test
    </button>
  </form>
</div>

<?php else: ?>
<!-- ── Test List ─────────────────────────────────────────────────────────────── -->
<?php if (!$tests): ?>
<div class="card">
  <div class="empty"><i class="fa-solid fa-clipboard-question"></i><p>No accreditation tests available at this time.</p></div>
</div>
<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px">
<?php foreach ($tests as $t):
  $passed   = (int)$t->pass_count > 0;
  $bestScore = $t->best_score !== null ? (int)$t->best_score : null;
  $qs2 = json_decode($t->questions, true) ?: [];
?>
<div class="card" style="margin-bottom:0;<?= $passed ? 'border-left:3px solid #10b981' : '' ?>">
  <div class="card-header" style="display:flex;align-items:flex-start;justify-content:space-between;gap:10px">
    <h2 style="font-size:15px;margin:0"><?= e($t->name) ?></h2>
    <?php if ($passed): ?>
    <span style="background:rgba(16,185,129,.15);color:#10b981;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;white-space:nowrap">
      <i class="fa-solid fa-circle-check"></i> PASSED
    </span>
    <?php elseif ($t->attempt_count > 0): ?>
    <span style="background:rgba(245,158,11,.12);color:#f59e0b;padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;white-space:nowrap">
      <i class="fa-solid fa-rotate"></i> RETAKE
    </span>
    <?php else: ?>
    <span style="background:rgba(108,140,255,.12);color:var(--acc);padding:3px 10px;border-radius:20px;font-size:11px;font-weight:700;white-space:nowrap">
      <i class="fa-solid fa-circle-dot"></i> PENDING
    </span>
    <?php endif; ?>
  </div>
  <div style="padding:0 16px 14px">
    <?php if ($t->description): ?>
    <p style="font-size:13px;color:var(--fg2);margin:0 0 12px"><?= e($t->description) ?></p>
    <?php endif; ?>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;font-size:12.5px;margin-bottom:14px">
      <div style="background:var(--inp);border-radius:7px;padding:8px 10px;text-align:center">
        <div style="font-weight:700;font-size:16px"><?= count($qs2) ?></div>
        <div style="color:var(--fg2)">Questions</div>
      </div>
      <div style="background:var(--inp);border-radius:7px;padding:8px 10px;text-align:center">
        <div style="font-weight:700;font-size:16px;color:var(--acc)"><?= $t->passing_score ?>%</div>
        <div style="color:var(--fg2)">Pass Mark</div>
      </div>
      <?php if ($bestScore !== null): ?>
      <div style="background:var(--inp);border-radius:7px;padding:8px 10px;text-align:center">
        <div style="font-weight:700;font-size:16px;color:<?= $bestScore >= (int)$t->passing_score ? '#10b981' : '#ef4444' ?>"><?= $bestScore ?>%</div>
        <div style="color:var(--fg2)">Best Score</div>
      </div>
      <?php endif; ?>
      <div style="background:var(--inp);border-radius:7px;padding:8px 10px;text-align:center">
        <div style="font-weight:700;font-size:16px"><?= $t->attempt_count ?></div>
        <div style="color:var(--fg2)">Attempts</div>
      </div>
    </div>
    <?php if ($passed && $t->passed_at): ?>
    <div style="font-size:12px;color:#10b981;margin-bottom:12px">
      <i class="fa-solid fa-check"></i> Passed on <?= date('d M Y', strtotime($t->passed_at)) ?>
    </div>
    <?php endif; ?>
    <a href="?take=<?= $t->id ?>" class="btn btn-primary" style="width:100%;text-align:center">
      <i class="fa-solid fa-<?= $passed ? 'rotate-right' : 'play' ?>"></i>
      <?= $passed ? 'Retake Test' : ($t->attempt_count > 0 ? 'Try Again' : 'Start Test') ?>
    </a>
  </div>
</div>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
