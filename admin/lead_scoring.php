<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Lead Scoring';
$pageSection = 'lead_scoring';


if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'save_rule') {
        $id       = (int)($_POST['rule_id'] ?? 0);
        $label    = trim($_POST['label'] ?? '');
        $field    = trim($_POST['field'] ?? '');
        $operator = in_array($_POST['operator']??'',['equals','not_equals','contains','filled','empty','gte','lte'])?$_POST['operator']:'equals';
        $value    = trim($_POST['value'] ?? '');
        $points   = (int)($_POST['points'] ?? 0);
        $active   = isset($_POST['is_active']) ? 1 : 0;

        if ($label && $field) {
            if ($id) {
                dbAffect("UPDATE crm_lead_scoring_rules SET label=?,field=?,operator=?,value=?,points=?,is_active=? WHERE id=?",
                    [$label,$field,$operator,$value,$points,$active,$id]);
            } else {
                dbExec("INSERT INTO crm_lead_scoring_rules (label,field,operator,value,points,is_active) VALUES (?,?,?,?,?,?)",
                    [$label,$field,$operator,$value,$points,$active]);
            }
            $_SESSION['flash'] = ['msg'=>'Rule saved.','type'=>'success'];
        }
        header('Location: lead_scoring'); exit;

    } elseif ($act === 'delete_rule') {
        dbAffect("DELETE FROM crm_lead_scoring_rules WHERE id=?", [(int)($_POST['rule_id']??0)]);
        $_SESSION['flash'] = ['msg'=>'Rule deleted.','type'=>'warning'];
        header('Location: lead_scoring'); exit;

    } elseif ($act === 'recalculate_all') {
        $rules    = dbRows("SELECT * FROM crm_lead_scoring_rules WHERE is_active=1");
        $triggers = dbRows("SELECT * FROM crm_lead_scoring_triggers WHERE is_active=1");
        $leads    = dbRows("SELECT * FROM crm_leads");
        $updated  = 0; $triggered = 0;
        $brand    = dbVal("SELECT `value` FROM crm_settings WHERE `key`='brand_name'") ?: CRM_BRAND;
        foreach ($leads as $lead) {
            $score = 0; $breakdown = [];
            foreach ($rules as $rule) {
                $fieldVal = $lead->{$rule->field} ?? '';
                $match = match($rule->operator) {
                    'equals'     => (string)$fieldVal === (string)$rule->value,
                    'not_equals' => (string)$fieldVal !== (string)$rule->value,
                    'contains'   => str_contains((string)$fieldVal, $rule->value),
                    'filled'     => !empty($fieldVal),
                    'empty'      => empty($fieldVal),
                    'gte'        => (float)$fieldVal >= (float)$rule->value,
                    'lte'        => (float)$fieldVal <= (float)$rule->value,
                    default      => false,
                };
                if ($match) { $score += (int)$rule->points; $breakdown[] = ['rule'=>$rule->label,'points'=>(int)$rule->points]; }
            }
            $score = max(0, $score);
            try { dbAffect("UPDATE crm_leads SET score=?, score_breakdown=? WHERE id=?", [$score, json_encode($breakdown), $lead->id]); $updated++; } catch(\Throwable $e){}

            // Fire triggers
            foreach ($triggers as $trig) {
                $fires = ($trig->direction === 'above' && $score >= (int)$trig->threshold)
                      || ($trig->direction === 'below' && $score < (int)$trig->threshold);
                if (!$fires) continue;
                // Check fire-once
                if ($trig->fire_once && dbVal("SELECT 1 FROM crm_lead_trigger_log WHERE trigger_id=? AND lead_id=?", [$trig->id, $lead->id])) continue;
                // Execute action
                switch ($trig->action_type) {
                    case 'change_status':
                        dbAffect("UPDATE crm_leads SET status=? WHERE id=?", [$trig->action_data, $lead->id]); break;
                    case 'assign_manager':
                        dbAffect("UPDATE crm_leads SET assigned_to=? WHERE id=? AND (assigned_to IS NULL OR assigned_to=0)", [(int)$trig->action_data, $lead->id]); break;
                    case 'notify_admin':
                        notify('admin', 0, 'Lead Score Trigger: '.$trig->label, "Lead #{$lead->id} {$lead->first_name} {$lead->last_name} score={$score} triggered: {$trig->label}"); break;
                    case 'send_email':
                        if ($lead->email) { $body = str_replace(['{first_name}','{brand}'], [$lead->first_name??'', $brand], $trig->action_data); sendEmail($lead->email, "Update from {$brand}", emailTemplate("Update", "<p>Hi {$lead->first_name},</p>{$body}", $brand), ($lead->first_name??'').' '.($lead->last_name??'')); } break;
                }
                try { dbExec("INSERT IGNORE INTO crm_lead_trigger_log (trigger_id,lead_id) VALUES (?,?)", [$trig->id, $lead->id]); $triggered++; } catch(\Throwable $e){}
            }
        }
        $_SESSION['flash'] = ['msg'=>"Recalculated $updated leads. Triggers fired: $triggered.",'type'=>'success'];
        header('Location: lead_scoring'); exit;

    } elseif ($act === 'save_trigger') {
        $tid   = (int)($_POST['tid'] ?? 0);
        $atype = in_array($_POST['t_action']??'',['change_status','assign_manager','send_email','notify_admin']) ? $_POST['t_action'] : 'notify_admin';
        // Pick the right action_data field based on action type
        $adata = match($atype) {
            'change_status'  => trim($_POST['t_action_data']     ?? ''),
            'assign_manager' => trim($_POST['t_action_data_mgr'] ?? ''),
            'send_email'     => trim($_POST['t_action_data_email'] ?? ''),
            default          => '',
        };
        $tdata = [
            'label'       => trim($_POST['t_label'] ?? ''),
            'threshold'   => max(0, min(200, (int)($_POST['t_threshold'] ?? 50))),
            'direction'   => in_array($_POST['t_direction']??'',['above','below']) ? $_POST['t_direction'] : 'above',
            'action_type' => $atype,
            'action_data' => $adata,
            'is_active'   => isset($_POST['t_active']) ? 1 : 0,
            'fire_once'   => isset($_POST['t_fire_once']) ? 1 : 0,
        ];
        if ($tdata['label']) {
            if ($tid) {
                $cols = implode('=?,', array_keys($tdata)).'=?';
                dbAffect("UPDATE crm_lead_scoring_triggers SET $cols WHERE id=?", array_merge(array_values($tdata), [$tid]));
            } else {
                $cols = implode(',', array_keys($tdata));
                $ph   = implode(',', array_fill(0, count($tdata), '?'));
                dbExec("INSERT INTO crm_lead_scoring_triggers ($cols) VALUES ($ph)", array_values($tdata));
            }
        }
        $_SESSION['flash'] = ['msg'=>'Trigger saved.','type'=>'success'];
        header('Location: lead_scoring'); exit;

    } elseif ($act === 'delete_trigger') {
        dbAffect("DELETE FROM crm_lead_scoring_triggers WHERE id=?", [(int)($_POST['tid']??0)]);
        $_SESSION['flash'] = ['msg'=>'Trigger deleted.','type'=>'warning'];
        header('Location: lead_scoring'); exit;
    }
}

$rules = dbRows("SELECT * FROM crm_lead_scoring_rules ORDER BY is_active DESC, points DESC");

// Score distribution — COALESCE so NULL scores land in bucket 0 instead of disappearing
$distRaw = dbRows("SELECT FLOOR(COALESCE(score,0)/10)*10 AS bucket, COUNT(*) AS cnt FROM crm_leads GROUP BY bucket ORDER BY bucket");

// Fill gaps so every bucket from 0 to max is present (empty buckets show as 0)
$distMap   = [];
foreach ($distRaw as $r) $distMap[(int)$r->bucket] = (int)$r->cnt;
$maxBucket = $distMap ? max(array_keys($distMap)) : 0;
$distRows  = [];
for ($b = 0; $b <= max($maxBucket, 0); $b += 10) {
    $distRows[] = (object)['bucket' => $b, 'cnt' => $distMap[$b] ?? 0];
}

// Summary stats
$totalLeads = (int)dbVal("SELECT COUNT(*) FROM crm_leads");
if (isDemoMode()) { $avgScore = 0; $cntCold = $cntWarm = $cntHot = 0; }
else {
$avgScore   = (float)dbVal("SELECT COALESCE(AVG(COALESCE(score,0)),0) FROM crm_leads");
$cntCold    = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE COALESCE(score,0) < 30");
$cntWarm    = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE COALESCE(score,0) BETWEEN 30 AND 69");
$cntHot     = (int)dbVal("SELECT COUNT(*) FROM crm_leads WHERE COALESCE(score,0) >= 70");
}

$topLeads = isDemoMode() ? [] : dbRows("SELECT id, CONCAT(first_name,' ',last_name) AS name, email, source, status,
    COALESCE(score,0) AS score, score_breakdown
    FROM crm_leads ORDER BY score DESC LIMIT 20");
$maxScore = $topLeads ? max(array_map(fn($l) => (int)$l->score, $topLeads)) : 0;

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-star-half-stroke"></i> Lead Scoring</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span><a href="leads">Leads</a><span class="breadcrumb-sep">›</span>Scoring</div>
  </div>
  <div class="page-hdr-right">
    <form method="POST" onsubmit="return confirm('Recalculate scores for ALL leads? This may take a moment.')">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="recalculate_all">
      <button class="btn btn-outline btn-sm"><i class="fa-solid fa-arrows-rotate"></i> Recalculate All</button>
    </form>
    <button class="btn btn-primary" onclick="openModal('modal-new-rule')"><i class="fa-solid fa-plus"></i> Add Rule</button>
  </div>
</div>

<div class="grid-2" style="margin-bottom:20px">
  <!-- Rules -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-sliders"></i> Scoring Rules (<?= count($rules) ?>)</h2></div>
    <?php if (!$rules): ?><div class="empty" style="padding:30px">No rules. Add your first rule.</div><?php endif; ?>
    <?php foreach ($rules as $r): ?>
    <div style="display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid var(--bor2)">
      <div style="flex:1;opacity:<?= $r->is_active?'1':'.45' ?>">
        <div style="font-weight:600;font-size:13px"><?= e($r->label) ?></div>
        <div style="font-size:11px;color:var(--fg2);margin-top:2px">
          <code style="font-size:10px"><?= e($r->field) ?></code>
          <?= e($r->operator) ?>
          <?php if ($r->value): ?><code style="font-size:10px"><?= e($r->value) ?></code><?php endif; ?>
        </div>
      </div>
      <span class="badge <?= $r->points>=0?'badge-info':'badge-red' ?>" style="font-size:12px;min-width:50px;justify-content:center">
        <?= $r->points>=0?'+':'' ?><?= $r->points ?> pts
      </span>
      <div class="tbl-actions">
        <button class="btn btn-outline btn-xs" onclick="editRule(<?= htmlspecialchars(json_encode($r)) ?>)"><i class="fa-solid fa-pen"></i></button>
        <form method="POST" style="display:inline" onsubmit="return confirm('Delete?')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete_rule">
          <input type="hidden" name="rule_id" value="<?= $r->id ?>">
          <button class="btn btn-danger btn-xs"><i class="fa-solid fa-trash"></i></button>
        </form>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Score distribution chart -->
  <div class="card">
    <div class="card-header"><h2><i class="fa-solid fa-chart-bar"></i> Score Distribution</h2></div>

    <!-- Tier summary strip -->
    <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:1px;background:var(--bor);border-bottom:1px solid var(--bor)">
      <div style="background:var(--card);padding:12px 16px;text-align:center">
        <div style="font-size:20px;font-weight:800"><?= $totalLeads ?></div>
        <div style="font-size:11px;color:var(--fg2);margin-top:2px;text-transform:uppercase;letter-spacing:.5px">Total Leads</div>
      </div>
      <div style="background:var(--card);padding:12px 16px;text-align:center">
        <div style="font-size:20px;font-weight:800;color:var(--red)"><?= $cntCold ?></div>
        <div style="font-size:11px;color:var(--fg2);margin-top:2px;text-transform:uppercase;letter-spacing:.5px">Cold <span style="opacity:.6">(&lt;30)</span></div>
      </div>
      <div style="background:var(--card);padding:12px 16px;text-align:center">
        <div style="font-size:20px;font-weight:800;color:var(--ora)"><?= $cntWarm ?></div>
        <div style="font-size:11px;color:var(--fg2);margin-top:2px;text-transform:uppercase;letter-spacing:.5px">Warm <span style="opacity:.6">(30–69)</span></div>
      </div>
      <div style="background:var(--card);padding:12px 16px;text-align:center">
        <div style="font-size:20px;font-weight:800;color:var(--green)"><?= $cntHot ?></div>
        <div style="font-size:11px;color:var(--fg2);margin-top:2px;text-transform:uppercase;letter-spacing:.5px">Hot <span style="opacity:.6">(&ge;70)</span></div>
      </div>
    </div>
    <div style="padding:6px 16px 4px;font-size:11px;color:var(--fg2);border-bottom:1px solid var(--bor)">
      Avg score: <strong style="color:var(--fg)"><?= round($avgScore, 1) ?></strong>
    </div>

    <?php if (array_sum(array_column($distRows, 'cnt')) > 0): ?>
    <div style="padding:16px"><canvas id="distChart" height="200"></canvas></div>
    <?php else: ?>
    <div class="empty" style="padding:30px"><i class="fa-solid fa-chart-bar"></i><p>No lead scores yet — run <strong>Recalculate All</strong> to populate.</p></div>
    <?php endif; ?>
  </div>
</div>

<!-- Top scored leads -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-trophy"></i> Top Scored Leads</h2></div>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Name</th><th>Email</th><th>Source</th><th>Status</th><th>Score</th><th>Key Signals</th></tr></thead>
      <tbody>
        <?php if (!$topLeads): ?><tr><td colspan="6" class="empty" style="padding:30px">No scored leads. Run recalculate.</td></tr><?php endif; ?>
        <?php foreach ($topLeads as $l):
          $bd = $l->score_breakdown ? json_decode($l->score_breakdown, true) : [];
        ?>
        <tr>
          <td><a href="leads?edit=<?= $l->id ?>" style="color:var(--acc);font-weight:600"><?= e($l->name) ?></a></td>
          <td style="font-size:12px;color:var(--fg2)"><?= e($l->email) ?></td>
          <td><?= e($l->source ?? '—') ?></td>
          <td><?= badge($l->status) ?></td>
          <?php
            $barPct   = $maxScore > 0 ? round($l->score / $maxScore * 100) : 0;
            $barColor = $l->score >= 70 ? 'var(--green)' : ($l->score >= 30 ? 'var(--ora)' : 'var(--red)');
          ?>
          <td>
            <div style="display:flex;align-items:center;gap:8px">
              <div style="width:80px;height:8px;background:var(--bor);border-radius:4px;overflow:hidden">
                <div style="height:100%;background:<?= $barColor ?>;width:<?= $barPct ?>%;transition:width .4s"></div>
              </div>
              <strong style="font-size:14px;color:<?= $barColor ?>"><?= $l->score ?></strong>
            </div>
          </td>
          <td>
            <?php if ($bd): ?>
            <div style="display:flex;flex-wrap:wrap;gap:4px;max-width:280px">
              <?php foreach (array_slice($bd, 0, 4) as $sig): ?>
              <span style="font-size:10px;background:var(--inp);border:1px solid var(--bor);border-radius:12px;padding:2px 8px;color:var(--fg2)">
                <?= e($sig['rule']) ?> <strong style="color:<?= $sig['points']>=0?'var(--green)':'var(--red)' ?>"><?= $sig['points']>=0?'+':'' ?><?= $sig['points'] ?></strong>
              </span>
              <?php endforeach; ?>
            </div>
            <?php else: ?><span style="color:var(--muted)">—</span><?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- New Rule Modal -->
<div class="modal-overlay" id="modal-new-rule">
  <div class="modal">
    <div class="modal-header"><h3><i class="fa-solid fa-plus"></i> Scoring Rule</h3><button class="modal-close">&times;</button></div>
    <form method="POST" id="ruleForm">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_rule">
      <input type="hidden" name="rule_id" id="ruleId" value="0">
      <div class="form-group">
        <label>Rule Label *</label>
        <input type="text" name="label" id="ruleLabel" class="form-control" placeholder="e.g. Phone provided" required>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Lead Field *</label>
          <select name="field" id="ruleField" class="form-control">
            <?php foreach(['first_name','last_name','email','phone','country','source','status','email_verified','utm_campaign','utm_source'] as $f): ?>
            <option value="<?= $f ?>"><?= ucwords(str_replace('_',' ',$f)) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label>Condition</label>
          <select name="operator" id="ruleOp" class="form-control">
            <option value="filled">Is filled (not empty)</option>
            <option value="empty">Is empty</option>
            <option value="equals">Equals value</option>
            <option value="not_equals">Does not equal</option>
            <option value="contains">Contains</option>
            <option value="gte">≥ value (number)</option>
            <option value="lte">≤ value (number)</option>
          </select>
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label>Value (if applicable)</label>
          <input type="text" name="value" id="ruleValue" class="form-control" placeholder="e.g. ib, live_funded, 1">
        </div>
        <div class="form-group">
          <label>Points (negative = penalty)</label>
          <input type="number" name="points" id="rulePoints" class="form-control" value="10" step="1">
        </div>
      </div>
      <label class="toggle-wrap">
        <input type="checkbox" name="is_active" id="ruleActive" checked>
        <span class="toggle-lbl">Rule is active</span>
      </label>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-new-rule')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Rule</button>
      </div>
    </form>
  </div>
</div>

<?php if (array_sum(array_column($distRows, 'cnt')) > 0): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function(){
  const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
  const gc  = isDark ? 'rgba(255,255,255,.06)' : 'rgba(0,0,0,.06)';
  const tc  = isDark ? '#6b7394' : '#64748b';
  const labels  = <?= json_encode(array_map(fn($r) => $r->bucket.'-'.($r->bucket+9), $distRows)) ?>;
  const data    = <?= json_encode(array_map(fn($r) => (int)$r->cnt, $distRows)) ?>;
  const buckets = <?= json_encode(array_map(fn($r) => (int)$r->bucket, $distRows)) ?>;
  const total   = <?= $totalLeads ?: 1 ?>;

  // Colour each bar by tier: cold=red, warm=orange, hot=green
  const bgColors = buckets.map(b =>
    b >= 70 ? 'rgba(5,150,105,.75)'    // green — hot
    : b >= 30 ? 'rgba(217,119,6,.75)'  // orange — warm
    : 'rgba(220,38,38,.65)'            // red — cold
  );
  const bdColors = buckets.map(b =>
    b >= 70 ? '#059669' : b >= 30 ? '#d97706' : '#dc2626'
  );

  new Chart(document.getElementById('distChart'), {
    type: 'bar',
    data: {
      labels,
      datasets: [{
        label: 'Leads',
        data,
        backgroundColor: bgColors,
        borderColor:     bdColors,
        borderWidth: 1,
        borderRadius: 4,
      }]
    },
    options: {
      responsive: true,
      maintainAspectRatio: false,
      plugins: {
        legend: { display: false },
        tooltip: {
          callbacks: {
            title: ctx => 'Score ' + ctx[0].label,
            label: ctx => {
              const n   = ctx.parsed.y;
              const pct = total > 0 ? ((n / total) * 100).toFixed(1) : '0.0';
              return n + ' lead' + (n !== 1 ? 's' : '') + ' (' + pct + '%)';
            }
          }
        }
      },
      scales: {
        x: { grid: { color: gc }, ticks: { color: tc, font: { size: 11 } } },
        y: {
          grid: { color: gc },
          ticks: { color: tc, stepSize: 1, precision: 0 },
          beginAtZero: true
        }
      }
    }
  });
})();
</script>
<?php endif; ?>

<?php
// Triggers section
$scoringTriggers = dbRows("SELECT * FROM crm_lead_scoring_triggers ORDER BY threshold DESC");
$managers = dbRows("SELECT a.id, a.name FROM crm_admins a ORDER BY a.name");
?>

<!-- Triggers Section -->
<div class="card" style="margin-top:20px">
  <div class="card-header" style="display:flex;align-items:center;justify-content:space-between">
    <h2><i class="fa-solid fa-bolt"></i>Auto-Action Triggers</h2>
    <button class="btn btn-sm btn-outline" onclick="openModal('modal-trigger')"><i class="fa-solid fa-plus"></i> Add Trigger</button>
  </div>
  <div style="padding:12px 16px;font-size:12.5px;color:var(--fg2);border-bottom:1px solid var(--bor)">
    Triggers automatically fire when a lead's score crosses a threshold during recalculation.
  </div>
  <?php if(!$scoringTriggers): ?>
  <div class="empty" style="padding:24px"><p>No triggers. Add one to automate actions when leads reach a score threshold.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:12.5px">
  <thead><tr><th>Label</th><th>Condition</th><th>Action</th><th>Fire Once</th><th>Status</th><th></th></tr></thead>
  <tbody>
  <?php foreach($scoringTriggers as $t): ?>
  <tr style="<?= !$t->is_active?'opacity:.5':'' ?>">
    <td style="font-weight:600"><?= e($t->label) ?></td>
    <td>Score <?= $t->direction === 'above' ? '≥' : '<' ?> <strong><?= $t->threshold ?></strong></td>
    <td>
      <span style="background:var(--inp);border-radius:6px;padding:2px 8px;font-size:11.5px">
        <?= match($t->action_type) {
          'change_status'  => '<i class="fa-solid fa-tag"></i> Status → '.e($t->action_data),
          'assign_manager' => '<i class="fa-solid fa-user-tie"></i> Assign manager #'.$t->action_data,
          'notify_admin'   => '<i class="fa-solid fa-bell"></i> Notify admin',
          'send_email'     => '<i class="fa-solid fa-envelope"></i> Send email to lead',
          default          => e($t->action_type)
        } ?>
      </span>
    </td>
    <td><?= $t->fire_once ? '<i class="fa-solid fa-check-circle" style="color:#10b981"></i>' : '<i class="fa-solid fa-infinity" style="color:#6c8cff"></i>' ?></td>
    <td><?= badge($t->is_active ? 'active' : 'inactive') ?></td>
    <td>
      <div style="display:flex;gap:6px">
        <button class="btn btn-xs btn-outline" onclick="editTrigger(<?= htmlspecialchars(json_encode($t)) ?>)"><i class="fa-solid fa-pen"></i></button>
        <form method="post" style="display:inline" onsubmit="return confirm('Delete trigger?')">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_trigger"><input type="hidden" name="tid" value="<?= $t->id ?>">
          <button class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-trash"></i></button>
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

<!-- Trigger Modal -->
<div id="modal-trigger" class="modal" style="display:none">
  <div class="modal-box">
    <div class="modal-hdr"><h3>Auto-Action Trigger</h3><button onclick="closeModal('modal-trigger')" class="modal-close">✕</button></div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_trigger">
      <input type="hidden" name="tid" id="trig-id" value="0">
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Label *</label>
          <input type="text" name="t_label" id="trig-label" class="form-control" required placeholder="Hot Lead Notification">
        </div>
        <div class="form-group">
          <label class="form-label">Score Threshold</label>
          <input type="number" name="t_threshold" id="trig-threshold" class="form-control" value="70" min="0" max="200">
        </div>
      </div>
      <div class="form-row">
        <div class="form-group">
          <label class="form-label">Trigger When Score Is</label>
          <select name="t_direction" id="trig-dir" class="form-control">
            <option value="above">≥ threshold (above/equal)</option>
            <option value="below">< threshold (below)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Action</label>
          <select name="t_action" id="trig-action" class="form-control" onchange="trigActionChanged(this.value)">
            <option value="notify_admin">Notify Admin</option>
            <option value="change_status">Change Lead Status</option>
            <option value="assign_manager">Assign to Manager</option>
            <option value="send_email">Send Email to Lead</option>
          </select>
        </div>
      </div>
      <div class="form-group" id="trig-data-group">
        <label class="form-label" id="trig-data-label">Action Data</label>
        <!-- Changes based on action type -->
        <select name="t_action_data" id="trig-data-status" class="form-control">
          <option value="hot">Hot</option><option value="warm">Warm</option><option value="cold">Cold</option><option value="new">New</option><option value="contacted">Contacted</option>
        </select>
        <select name="t_action_data_mgr" id="trig-data-manager" class="form-control" style="display:none">
          <option value="">— Select Manager —</option>
          <?php foreach($managers as $m): ?>
          <option value="<?= $m->id ?>"><?= e($m->name) ?></option>
          <?php endforeach; ?>
        </select>
        <textarea name="t_action_data_email" id="trig-data-email" class="form-control" rows="3" style="display:none"
                  placeholder="Email HTML body. Use {first_name}, {brand}."></textarea>
        <div id="trig-data-none" style="font-size:12px;color:var(--fg2)">Admin will receive an in-app notification.</div>
      </div>
      <div style="display:flex;gap:14px;margin-bottom:12px">
        <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer">
          <input type="checkbox" name="t_fire_once" id="trig-once" checked> Fire once per lead
        </label>
        <label style="display:flex;align-items:center;gap:6px;font-size:13px;cursor:pointer">
          <input type="checkbox" name="t_active" id="trig-active" checked> Active
        </label>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-trigger')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Trigger</button>
      </div>
    </form>
  </div>
</div>

<script>
function editTrigger(t) {
  document.getElementById('trig-id').value        = t.id;
  document.getElementById('trig-label').value     = t.label;
  document.getElementById('trig-threshold').value = t.threshold;
  document.getElementById('trig-dir').value       = t.direction;
  document.getElementById('trig-action').value    = t.action_type;
  document.getElementById('trig-once').checked    = t.fire_once == 1;
  document.getElementById('trig-active').checked  = t.is_active == 1;
  trigActionChanged(t.action_type, t.action_data);
  openModal('modal-trigger');
}
function trigActionChanged(type, val) {
  val = val || '';
  document.getElementById('trig-data-status').style.display  = type==='change_status'  ? '' : 'none';
  document.getElementById('trig-data-manager').style.display = type==='assign_manager' ? '' : 'none';
  document.getElementById('trig-data-email').style.display   = type==='send_email'     ? '' : 'none';
  document.getElementById('trig-data-none').style.display    = type==='notify_admin'   ? '' : 'none';
  if (val) {
    if (type==='change_status')  document.getElementById('trig-data-status').value  = val;
    if (type==='assign_manager') document.getElementById('trig-data-manager').value = val;
    if (type==='send_email')     document.getElementById('trig-data-email').value   = val;
  }
  // Consolidate the active input name so only the right one submits as t_action_data
  ['trig-data-status','trig-data-manager','trig-data-email'].forEach(function(id) {
    var el = document.getElementById(id);
    el.name = el.style.display==='' ? 't_action_data' : '_unused_'+id;
  });
}
</script>

<script>
function editRule(r) {
  document.getElementById('ruleId').value     = r.id;
  document.getElementById('ruleLabel').value  = r.label;
  document.getElementById('ruleField').value  = r.field;
  document.getElementById('ruleOp').value     = r.operator;
  document.getElementById('ruleValue').value  = r.value || '';
  document.getElementById('rulePoints').value = r.points;
  document.getElementById('ruleActive').checked = r.is_active == 1;
  openModal('modal-new-rule');
}
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
