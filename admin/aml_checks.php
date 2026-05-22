<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'AML Screening';
$pageSection = 'aml_checks';

// ── Sanctions list screening (local keyword approach) ──────────────────────
// In production integrate with: Refinitiv World-Check, ComplyAdvantage, Dow Jones, or Acuris
function screenName(string $name, int $clientId, string $type = 'manual', int $refId = 0): array {
    $name = trim($name);
    if (!$name) return ['result'=>'unknown','risk_level'=>'low','match_count'=>0,'matches'=>[]];

    $provider = setting('aml_provider', 'local');

    if ($provider === 'local') {
        // Local keyword blacklist from crm_settings
        $blocklist = array_filter(array_map('trim', explode("\n", setting('aml_blocklist', ''))));
        $nameLower = strtolower($name);
        $matches   = [];
        foreach ($blocklist as $entry) {
            if ($entry && str_contains($nameLower, strtolower($entry))) {
                $matches[] = $entry;
            }
        }
        $matchCount = count($matches);
        $result     = $matchCount > 0 ? 'flag' : 'clear';
        $riskLevel  = $matchCount > 2 ? 'high' : ($matchCount > 0 ? 'medium' : 'low');
        $details    = ['provider'=>'local','matches'=>$matches,'checked_at'=>date('c')];
    } else {
        // Placeholder for external API integration
        $result = 'unknown'; $riskLevel = 'low'; $matchCount = 0;
        $details = ['provider'=>$provider,'note'=>'External API not configured'];
    }

    try {
        dbExec("INSERT INTO crm_aml_checks (client_id,check_type,full_name,result,risk_level,match_count,details_json,reference_id)
                VALUES (?,?,?,?,?,?,?,?)",
            [$clientId, $type, $name, $result, $riskLevel, $matchCount, json_encode($details), $refId]);
    } catch (\Throwable $e) {}

    return compact('result','riskLevel','matchCount','details');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'manual_check') {
        $clientId = (int)($_POST['client_id'] ?? 0);
        $name     = trim($_POST['full_name'] ?? '');
        if ($clientId && $name) {
            $res = screenName($name, $clientId, 'manual');
            $_SESSION['flash'] = [
                'msg'  => "Screening complete: ".strtoupper($res['result'])." — Risk: ".strtoupper($res['riskLevel']).". Matches: ".$res['matchCount'],
                'type' => $res['result'] === 'clear' ? 'success' : 'danger'
            ];
        }
        header('Location: aml_checks'); exit;

    } elseif ($act === 'review') {
        $checkId = (int)($_POST['check_id'] ?? 0);
        $notes   = trim($_POST['notes'] ?? '');
        $risk    = in_array($_POST['risk_level']??'', ['low','medium','high','blocked']) ? $_POST['risk_level'] : 'low';
        dbAffect("UPDATE crm_aml_checks SET reviewed_by=?,reviewed_at=NOW(),notes=?,risk_level=? WHERE id=?",
            [$admin->id, $notes, $risk, $checkId]);
        // If blocked — suspend client
        if ($risk === 'blocked') {
            $c = dbRow("SELECT client_id FROM crm_aml_checks WHERE id=?", [$checkId]);
            if ($c) {
                dbAffect("UPDATE crm_clients SET status='suspended' WHERE id=?", [(int)$c->client_id]);
                audit($admin->id,$admin->name,'AML_BLOCK','client',(int)$c->client_id,"AML block — check #$checkId. Notes: $notes");
            }
        }
        $_SESSION['flash'] = ['msg'=>'Review saved.','type'=>'success'];
        header('Location: aml_checks'); exit;

    } elseif ($act === 'save_settings') {
        saveSetting('aml_enabled',       isset($_POST['aml_enabled'])       ? '1' : '0');
        saveSetting('aml_provider',      trim($_POST['aml_provider']        ?? 'local'));
        saveSetting('aml_block_on_flag', isset($_POST['aml_block_on_flag']) ? '1' : '0');
        saveSetting('aml_blocklist',     trim($_POST['aml_blocklist']       ?? ''));
        $_SESSION['flash'] = ['msg'=>'AML settings saved.','type'=>'success'];
        header('Location: aml_checks'); exit;
    }
}

// ── List checks ────────────────────────────────────────────────────────────
$fResult = $_GET['result'] ?? '';
$fRisk   = $_GET['risk'] ?? '';
$fSearch = trim($_GET['q'] ?? '');
$where = ['1=1']; $params = [];
if (isDemoMode()) { $where[] = 'a.client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)'; }
if ($fResult) { $where[] = 'a.result=?'; $params[] = $fResult; }
if ($fRisk)   { $where[] = 'a.risk_level=?'; $params[] = $fRisk; }
if ($fSearch) { $where[] = "(a.full_name LIKE ? OR c.email LIKE ?)"; $params[] = "%$fSearch%"; $params[] = "%$fSearch%"; }
$w = implode(' AND ', $where);

$page   = max(1,(int)($_GET['pg']??1));
$offset = ($page - 1) * 25;
$total  = (int)dbVal("SELECT COUNT(*) FROM crm_aml_checks a JOIN crm_clients c ON c.id=a.client_id WHERE $w", $params);
$checks = dbRows("SELECT a.*, c.first_name, c.last_name, c.email FROM crm_aml_checks a
    JOIN crm_clients c ON c.id=a.client_id WHERE $w ORDER BY a.checked_at DESC LIMIT 25 OFFSET $offset",
    $params);

$resultColors = ['clear'=>'badge-green','flag'=>'badge-red','unknown'=>'badge-secondary'];
$riskColors   = ['low'=>'badge-green','medium'=>'badge-orange','high'=>'badge-red','blocked'=>'badge-red'];

$blocklist = setting('aml_blocklist', '');

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-shield-halved"></i> AML Screening</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Compliance<span class="breadcrumb-sep">›</span> AML</div>
  </div>
  <button class="btn btn-primary" onclick="openModal('modal-manual-check')">
    <i class="fa-solid fa-magnifying-glass"></i> Manual Screen
  </button>
</div>

<?php if (setting('aml_enabled','0') !== '1'): ?>
<div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i>
  AML screening is currently <strong>disabled</strong>.
  <a href="#settings" onclick="document.getElementById('settings-card').scrollIntoView({behavior:'smooth'});return false">Configure settings →</a>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="filter-bar">
  <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div class="filter-g"><label>Search</label>
      <div class="input-icon"><i class="fa-solid fa-magnifying-glass"></i>
        <input type="text" name="q" class="form-control" style="width:200px" placeholder="Name or email" value="<?= e($fSearch) ?>">
      </div>
    </div>
    <div class="filter-g"><label>Result</label>
      <select name="result" class="form-control" style="width:130px">
        <option value="">All</option>
        <option value="clear" <?= $fResult==='clear'?'selected':'' ?>>Clear</option>
        <option value="flag" <?= $fResult==='flag'?'selected':'' ?>>Flagged</option>
        <option value="unknown" <?= $fResult==='unknown'?'selected':'' ?>>Unknown</option>
      </select>
    </div>
    <div class="filter-g"><label>Risk Level</label>
      <select name="risk" class="form-control" style="width:130px">
        <option value="">All</option>
        <option value="low" <?= $fRisk==='low'?'selected':'' ?>>Low</option>
        <option value="medium" <?= $fRisk==='medium'?'selected':'' ?>>Medium</option>
        <option value="high" <?= $fRisk==='high'?'selected':'' ?>>High</option>
        <option value="blocked" <?= $fRisk==='blocked'?'selected':'' ?>>Blocked</option>
      </select>
    </div>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filter</button>
    <a href="aml_checks" class="btn btn-outline btn-sm">Reset</a>
  </form>
</div>

<!-- Checks table -->
<div class="card" style="padding:0">
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Client</th><th>Name Checked</th><th>Type</th><th>Result</th><th>Risk</th><th>Matches</th><th>Reviewed</th><th>Date</th><th>Actions</th></tr></thead>
      <tbody>
        <?php if (!$checks): ?>
        <tr><td colspan="9" class="empty" style="padding:40px">No AML checks found.</td></tr>
        <?php endif; ?>
        <?php foreach ($checks as $c): ?>
        <tr>
          <td><a href="client_view?id=<?= $c->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($c->first_name.' '.$c->last_name) ?></a>
            <div class="tbl-sub"><?= e($c->email) ?></div></td>
          <td><strong><?= e($c->full_name) ?></strong></td>
          <td><span class="badge badge-secondary badge-nd"><?= ucfirst($c->check_type) ?></span></td>
          <td><span class="badge <?= $resultColors[$c->result] ?? 'badge-secondary' ?>"><?= ucfirst($c->result) ?></span></td>
          <td><span class="badge <?= $riskColors[$c->risk_level] ?? 'badge-secondary' ?>"><?= ucfirst($c->risk_level) ?></span></td>
          <td style="font-weight:700"><?= $c->match_count ?></td>
          <td><?= $c->reviewed_by ? '<span class="badge badge-green badge-nd">Reviewed</span>' : '<span class="badge badge-secondary badge-nd">Pending</span>' ?></td>
          <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i', strtotime($c->checked_at)) ?></td>
          <td><button class="btn btn-outline btn-xs" onclick="reviewCheck(<?= htmlspecialchars(json_encode($c)) ?>)">Review</button></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Settings card -->
<div class="card" id="settings-card">
  <div class="card-header"><h2><i class="fa-solid fa-sliders"></i> AML Settings</h2></div>
  <form method="POST">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_settings">
    <div class="form-row">
      <div class="form-group">
        <label>Screening Provider</label>
        <select name="aml_provider" class="form-control">
          <option value="local" <?= setting('aml_provider','local')==='local'?'selected':'' ?>>Local Blocklist (built-in)</option>
          <option value="complyadvantage" <?= setting('aml_provider')==='complyadvantage'?'selected':'' ?>>ComplyAdvantage (API)</option>
          <option value="refinitiv" <?= setting('aml_provider')==='refinitiv'?'selected':'' ?>>Refinitiv World-Check (API)</option>
        </select>
      </div>
    </div>
    <div class="form-row">
      <div>
        <label class="toggle-wrap">
          <input type="checkbox" name="aml_enabled" <?= setting('aml_enabled','0')==='1'?'checked':'' ?>>
          <span class="toggle-lbl">Enable AML screening on registration and deposits</span>
        </label>
        <label class="toggle-wrap">
          <input type="checkbox" name="aml_block_on_flag" <?= setting('aml_block_on_flag','0')==='1'?'checked':'' ?>>
          <span class="toggle-lbl">Auto-suspend client when flagged (high risk)</span>
        </label>
      </div>
    </div>
    <div class="form-group">
      <label>Local Blocklist (one name/keyword per line)</label>
      <textarea name="aml_blocklist" class="form-control" rows="8" placeholder="Enter names, countries, or keywords to screen against…"><?= e($blocklist) ?></textarea>
      <div class="form-hint">Used when provider is "Local". Case-insensitive substring match against full name.</div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save AML Settings</button>
  </form>
</div>

<!-- Manual check modal -->
<div class="modal-overlay" id="modal-manual-check">
  <div class="modal">
    <div class="modal-header"><h3><i class="fa-solid fa-magnifying-glass"></i> Manual AML Screen</h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="manual_check">
      <div class="form-group">
        <label>Client ID *</label>
        <input type="number" name="client_id" class="form-control" placeholder="Enter client ID" required min="1">
      </div>
      <div class="form-group">
        <label>Full Name to Screen *</label>
        <input type="text" name="full_name" class="form-control" placeholder="e.g. John Smith" required>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-manual-check')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-shield-halved"></i> Run Screen</button>
      </div>
    </form>
  </div>
</div>

<!-- Review modal -->
<div class="modal-overlay" id="modal-review">
  <div class="modal">
    <div class="modal-header"><h3><i class="fa-solid fa-clipboard-check"></i> Review AML Check</h3><button class="modal-close">&times;</button></div>
    <form method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="review">
      <input type="hidden" name="check_id" id="reviewId">
      <div id="reviewInfo" style="background:var(--inp);border:1px solid var(--bor);border-radius:8px;padding:12px;margin-bottom:14px;font-size:13px"></div>
      <div class="form-group">
        <label>Risk Level Decision</label>
        <select name="risk_level" id="reviewRisk" class="form-control">
          <option value="low">Low — Clear to proceed</option>
          <option value="medium">Medium — Monitor</option>
          <option value="high">High — Require enhanced due diligence</option>
          <option value="blocked">BLOCKED — Suspend client</option>
        </select>
      </div>
      <div class="form-group">
        <label>Reviewer Notes</label>
        <textarea name="notes" id="reviewNotes" class="form-control" rows="4" placeholder="Document your review decision…"></textarea>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-review')">Cancel</button>
        <button type="submit" class="btn btn-primary" onclick="return document.getElementById('reviewRisk').value==='blocked'?confirm('This will SUSPEND the client. Are you sure?'):true">
          <i class="fa-solid fa-gavel"></i> Submit Decision
        </button>
      </div>
    </form>
  </div>
</div>

<script>
function reviewCheck(c) {
  document.getElementById('reviewId').value = c.id;
  document.getElementById('reviewRisk').value = c.risk_level || 'low';
  document.getElementById('reviewNotes').value = c.notes || '';
  document.getElementById('reviewInfo').innerHTML =
    '<strong>Client:</strong> '+c.first_name+' '+c.last_name+' — <strong>Name checked:</strong> '+c.full_name+
    '<br><strong>Result:</strong> '+c.result+' — <strong>Matches:</strong> '+c.match_count;
  openModal('modal-review');
}
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
