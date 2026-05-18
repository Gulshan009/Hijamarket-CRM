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
        // Recalculate scores for all leads
        $rules  = dbRows("SELECT * FROM crm_lead_scoring_rules WHERE is_active=1");
        $leads  = dbRows("SELECT * FROM crm_leads");
        $updated = 0;
        foreach ($leads as $lead) {
            $score = 0;
            $breakdown = [];
            foreach ($rules as $rule) {
                $fieldVal = $lead->{$rule->field} ?? '';
                $match = false;
                switch ($rule->operator) {
                    case 'equals':     $match = (string)$fieldVal === (string)$rule->value; break;
                    case 'not_equals': $match = (string)$fieldVal !== (string)$rule->value; break;
                    case 'contains':   $match = str_contains((string)$fieldVal, $rule->value); break;
                    case 'filled':     $match = !empty($fieldVal); break;
                    case 'empty':      $match = empty($fieldVal); break;
                    case 'gte':        $match = (float)$fieldVal >= (float)$rule->value; break;
                    case 'lte':        $match = (float)$fieldVal <= (float)$rule->value; break;
                }
                if ($match) {
                    $score += (int)$rule->points;
                    $breakdown[] = ['rule'=>$rule->label,'points'=>(int)$rule->points];
                }
            }
            try {
                dbAffect("UPDATE crm_leads SET score=?, score_breakdown=? WHERE id=?",
                    [max(0,$score), json_encode($breakdown), $lead->id]);
                $updated++;
            } catch(\Throwable $e) {}
        }
        $_SESSION['flash'] = ['msg'=>"Recalculated scores for $updated leads.",'type'=>'success'];
        header('Location: lead_scoring'); exit;
    }
}

$rules = dbRows("SELECT * FROM crm_lead_scoring_rules ORDER BY is_active DESC, points DESC");

// Score distribution
$distRows = dbRows("SELECT FLOOR(score/10)*10 AS bucket, COUNT(*) AS cnt FROM crm_leads GROUP BY bucket ORDER BY bucket");

$topLeads = dbRows("SELECT id, CONCAT(first_name,' ',last_name) AS name, email, source, status, score, score_breakdown
    FROM crm_leads WHERE score > 0 ORDER BY score DESC LIMIT 20");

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
    <?php if ($distRows): ?>
    <canvas id="distChart" height="220"></canvas>
    <?php else: ?><div class="empty" style="padding:30px"><p>No lead scores calculated yet.</p></div><?php endif; ?>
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
          <td>
            <div style="display:flex;align-items:center;gap:8px">
              <div style="width:80px;height:8px;background:var(--bor);border-radius:4px;overflow:hidden">
                <div style="height:100%;background:<?= $l->score>=50?'var(--green)':($l->score>=25?'var(--ora)':'var(--red)') ?>;width:<?= min(100,$l->score) ?>%"></div>
              </div>
              <strong style="font-size:14px;color:<?= $l->score>=50?'var(--green)':($l->score>=25?'var(--ora)':'var(--red)') ?>"><?= $l->score ?></strong>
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

<?php if ($distRows): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
(function(){
const isDark = document.documentElement.getAttribute('data-theme')==='dark';
const gc = isDark?'rgba(255,255,255,.06)':'rgba(0,0,0,.06)';
const tc = isDark?'#6b7394':'#64748b';
const labels = <?= json_encode(array_map(fn($r)=>$r->bucket.'-'.($r->bucket+9),$distRows)) ?>;
const data   = <?= json_encode(array_map(fn($r)=>(int)$r->cnt,$distRows)) ?>;
new Chart(document.getElementById('distChart'),{
  type:'bar',
  data:{labels,datasets:[{label:'Leads',data,backgroundColor:'rgba(37,99,235,.65)',borderColor:'rgba(37,99,235,1)',borderWidth:1,borderRadius:4}]},
  options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},
    scales:{x:{grid:{color:gc},ticks:{color:tc,font:{size:11}}},y:{grid:{color:gc},ticks:{color:tc}}}}
});
})();
</script>
<?php endif; ?>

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
