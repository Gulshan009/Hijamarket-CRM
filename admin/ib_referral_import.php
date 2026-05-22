<?php
/**
 * Admin Tool: Import referral relationships from old_crm.tbl_downline_commission_log
 * Assigns parent_email as IB of downline_email in both CRM and MLM systems.
 */
require __DIR__.'/../config.php';
require __DIR__.'/_auth.php';
$admin = require_admin();

if (isDemoMode()) { header('Location: index.php'); exit; }

// ── Old CRM DB connection ──────────────────────────────
try {
    $old_db = new PDO('mysql:host=localhost;dbname=old_crm;charset=utf8', 'root', '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
} catch (Exception $e) {
    $pageTitle = 'Import Referrals'; $pageSection = 'ibs';
    ob_start(); ?>
    <div class="page-hdr"><div><h1><i class="fa-solid fa-code-branch"></i> Import Referrals</h1></div></div>
    <div class="alert alert-warning"><i class="fa-solid fa-triangle-exclamation"></i>
      <strong>Legacy migration tool — not needed.</strong>
      The <code>old_crm</code> database is not present on this server. This tool was used during the initial CRM migration and is no longer required.
      <br>All referral relationships should be managed via <a href="ibs" class="alert-link">IB Partners</a>.
    </div>
    <?php $content = ob_get_clean(); include __DIR__.'/_layout.php'; exit;
}

// ── MLM DB connection ──────────────────────────────────
try {
    $mlm_db = new PDO('mysql:host=localhost;dbname=mlm_system;charset=utf8', 'root', '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
} catch (Exception $e) {
    $mlm_db = null;
}

// ── Helpers ────────────────────────────────────────────
function oldRows(PDO $db, string $sql, array $p = []): array {
    $s = $db->prepare($sql); $s->execute($p); return $s->fetchAll();
}
function oldRow(PDO $db, string $sql, array $p = []): ?object {
    $s = $db->prepare($sql); $s->execute($p); $r = $s->fetch(); return $r ?: null;
}

$msg = ''; $msgType = 'success';

// ── Fetch all unique level-1 pairs from old_crm ────────
$pairs = oldRows($old_db,
    "SELECT parent_email, downline_email
     FROM tbl_downline_commission_log
     WHERE level = 1
     GROUP BY parent_email, downline_email
     ORDER BY parent_email, downline_email");

// Build lookup maps from new system (email → record) — load all into memory for speed
$crmIbs     = []; // LOWER(email) => ib object
$crmClients = []; // LOWER(email) => client object
$mlmUsers   = []; // LOWER(email) => mlm_user object

foreach (dbRows("SELECT id, email, name FROM crm_ibs") as $r)
    $crmIbs[strtolower(trim($r->email))] = $r;

foreach (dbRows("SELECT id, email, first_name, last_name, ib_id FROM crm_clients") as $r)
    $crmClients[strtolower(trim($r->email))] = $r;

if ($mlm_db) {
    foreach (oldRows($mlm_db, "SELECT id, email, first_name, last_name, referrer_id FROM mlm_users") as $r)
        $mlmUsers[strtolower(trim($r->email))] = $r;
}

// Classify each pair
$crmMatchable  = []; // will fix crm_clients.ib_id
$mlmMatchable  = []; // will fix mlm_users.referrer_id
$noMatchPairs  = [];

foreach ($pairs as $pair) {
    $pe = strtolower(trim($pair->parent_email));
    $de = strtolower(trim($pair->downline_email));

    $crmIb     = $crmIbs[$pe]     ?? null;
    $crmClient = $crmClients[$de] ?? null;
    $mlmParent = $mlmUsers[$pe]   ?? null;
    $mlmChild  = $mlmUsers[$de]   ?? null;

    $crmMatch = $crmIb && $crmClient;
    $mlmMatch = $mlmParent && $mlmChild;

    if ($crmMatch) {
        $crmMatchable[] = [
            'parent_email'    => $pair->parent_email,
            'downline_email'  => $pair->downline_email,
            'ib_id'           => (int)$crmIb->id,
            'ib_name'         => $crmIb->name,
            'client_id'       => (int)$crmClient->id,
            'client_name'     => $crmClient->first_name.' '.$crmClient->last_name,
            'already_linked'  => (int)$crmClient->ib_id === (int)$crmIb->id,
            'has_other_ib'    => (int)$crmClient->ib_id > 0 && (int)$crmClient->ib_id !== (int)$crmIb->id,
        ];
    }
    if ($mlmMatch) {
        $mlmMatchable[] = [
            'parent_email'    => $pair->parent_email,
            'downline_email'  => $pair->downline_email,
            'parent_id'       => (int)$mlmParent->id,
            'parent_name'     => $mlmParent->first_name.' '.$mlmParent->last_name,
            'child_id'        => (int)$mlmChild->id,
            'child_name'      => $mlmChild->first_name.' '.$mlmChild->last_name,
            'already_linked'  => (int)$mlmChild->referrer_id === (int)$mlmParent->id,
            'has_other_ref'   => (int)$mlmChild->referrer_id > 0 && (int)$mlmChild->referrer_id !== (int)$mlmParent->id,
        ];
    }
    if (!$crmMatch && !$mlmMatch) {
        $noMatchPairs[] = $pair;
    }
}

// ── Handle POST actions ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    if ($action === 'apply_crm') {
        $updated = 0; $skipped = 0;
        foreach ($crmMatchable as $m) {
            if ($m['already_linked']) { $skipped++; continue; }
            if ($m['has_other_ib'] && !isset($_POST['overwrite_crm'])) { $skipped++; continue; }
            dbExec("UPDATE crm_clients SET ib_id=? WHERE id=? AND (ib_id=0 OR ib_id IS NULL OR 1=?)",
                [$m['ib_id'], $m['client_id'], isset($_POST['overwrite_crm']) ? 1 : 0]);
            $updated++;
        }
        audit($admin->id, $admin->name, 'referral_import_crm', '', 0, "Imported CRM referrals from old_crm: $updated updated, $skipped skipped");
        $msg = "CRM: $updated client(s) assigned to their IB. $skipped skipped (already linked or no overwrite).";
        // Refresh client data
        $crmClients = [];
        foreach (dbRows("SELECT id, email, first_name, last_name, ib_id FROM crm_clients") as $r)
            $crmClients[strtolower(trim($r->email))] = $r;
        // Reclassify
        $crmMatchable = [];
        foreach ($pairs as $pair) {
            $pe = strtolower(trim($pair->parent_email));
            $de = strtolower(trim($pair->downline_email));
            $crmIb = $crmIbs[$pe] ?? null;
            $crmClient = $crmClients[$de] ?? null;
            if ($crmIb && $crmClient) {
                $crmMatchable[] = [
                    'parent_email' => $pair->parent_email, 'downline_email' => $pair->downline_email,
                    'ib_id' => (int)$crmIb->id, 'ib_name' => $crmIb->name,
                    'client_id' => (int)$crmClient->id, 'client_name' => $crmClient->first_name.' '.$crmClient->last_name,
                    'already_linked' => (int)$crmClient->ib_id === (int)$crmIb->id,
                    'has_other_ib' => (int)$crmClient->ib_id > 0 && (int)$crmClient->ib_id !== (int)$crmIb->id,
                ];
            }
        }
    }

    if ($action === 'apply_mlm' && $mlm_db) {
        $updated = 0; $skipped = 0;
        foreach ($mlmMatchable as $m) {
            if ($m['already_linked']) { $skipped++; continue; }
            if ($m['has_other_ref'] && !isset($_POST['overwrite_mlm'])) { $skipped++; continue; }
            $mlm_db->prepare("UPDATE mlm_users SET referrer_id=? WHERE id=?")->execute([$m['parent_id'], $m['child_id']]);
            // Insert into mlm_referrals if not exists
            $exists = oldRow($mlm_db, "SELECT id FROM mlm_referrals WHERE user_id=?", [$m['child_id']]);
            if (!$exists) {
                $mlm_db->prepare("INSERT INTO mlm_referrals (referrer_id, user_id, level_at_time) VALUES (?,?,1)")->execute([$m['parent_id'], $m['child_id']]);
            }
            $updated++;
        }
        audit($admin->id, $admin->name, 'referral_import_mlm', '', 0, "Imported MLM referrals from old_crm: $updated updated, $skipped skipped");
        $msg = "MLM: $updated user(s) assigned to their referrer. $skipped skipped.";
        // Refresh mlm data
        $mlmUsers = [];
        foreach (oldRows($mlm_db, "SELECT id, email, first_name, last_name, referrer_id FROM mlm_users") as $r)
            $mlmUsers[strtolower(trim($r->email))] = $r;
        // Reclassify
        $mlmMatchable = [];
        foreach ($pairs as $pair) {
            $pe = strtolower(trim($pair->parent_email));
            $de = strtolower(trim($pair->downline_email));
            $mlmParent = $mlmUsers[$pe] ?? null;
            $mlmChild  = $mlmUsers[$de] ?? null;
            if ($mlmParent && $mlmChild) {
                $mlmMatchable[] = [
                    'parent_email' => $pair->parent_email, 'downline_email' => $pair->downline_email,
                    'parent_id' => (int)$mlmParent->id, 'parent_name' => $mlmParent->first_name.' '.$mlmParent->last_name,
                    'child_id' => (int)$mlmChild->id, 'child_name' => $mlmChild->first_name.' '.$mlmChild->last_name,
                    'already_linked' => (int)$mlmChild->referrer_id === (int)$mlmParent->id,
                    'has_other_ref' => (int)$mlmChild->referrer_id > 0 && (int)$mlmChild->referrer_id !== (int)$mlmParent->id,
                ];
            }
        }
    }
}

// Counts
$crmNew      = count(array_filter($crmMatchable, fn($m) => !$m['already_linked'] && !$m['has_other_ib']));
$crmDone     = count(array_filter($crmMatchable, fn($m) =>  $m['already_linked']));
$crmConflict = count(array_filter($crmMatchable, fn($m) => !$m['already_linked'] &&  $m['has_other_ib']));
$mlmNew      = count(array_filter($mlmMatchable, fn($m) => !$m['already_linked'] && !$m['has_other_ref']));
$mlmDone     = count(array_filter($mlmMatchable, fn($m) =>  $m['already_linked']));
$mlmConflict = count(array_filter($mlmMatchable, fn($m) => !$m['already_linked'] &&  $m['has_other_ref']));

$pageTitle = 'Import Referrals from Old CRM'; $pageSection = 'ibs';
ob_start();
?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-code-branch"></i> Import Referrals from Old CRM</h1>
    <div class="breadcrumb"><a href="ibs.php">IB Partners</a> / Referral Import</div>
  </div>
</div>

<?php if ($msg): ?>
<div class="alert alert-<?= $msgType ?>" style="margin-bottom:16px"><i class="fa-solid fa-circle-check"></i> <?= e($msg) ?></div>
<?php endif; ?>

<!-- Summary Stats -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(160px,1fr));margin-bottom:20px">
  <div class="stat-card"><div class="val"><?= count($pairs) ?></div><div class="lbl">Total Level-1 Pairs (Old CRM)</div></div>
  <div class="stat-card green"><div class="val"><?= $crmNew ?></div><div class="lbl">CRM: Ready to Assign</div></div>
  <div class="stat-card"><div class="val"><?= $crmDone ?></div><div class="lbl">CRM: Already Correct</div></div>
  <div class="stat-card orange"><div class="val"><?= $crmConflict ?></div><div class="lbl">CRM: Conflicts (different IB)</div></div>
  <div class="stat-card green"><div class="val"><?= $mlmNew ?></div><div class="lbl">MLM: Ready to Assign</div></div>
  <div class="stat-card"><div class="val"><?= $mlmDone ?></div><div class="lbl">MLM: Already Correct</div></div>
  <div class="stat-card orange"><div class="val"><?= $mlmConflict ?></div><div class="lbl">MLM: Conflicts</div></div>
  <div class="stat-card"><div class="val"><?= count($noMatchPairs) ?></div><div class="lbl">No Match (email not found)</div></div>
</div>

<!-- CRM Apply Panel -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header">
    <h2><i class="fa-solid fa-users"></i> CRM — Assign IB to Clients</h2>
    <span class="badge badge-<?= $crmNew > 0 ? 'green' : 'secondary' ?>"><?= count($crmMatchable) ?> matchable</span>
  </div>

  <?php if ($crmMatchable): ?>
  <form method="post" style="padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;gap:14px;align-items:center;flex-wrap:wrap">
    <?= csrf_field() ?><input type="hidden" name="action" value="apply_crm">
    <label style="display:flex;align-items:center;gap:6px;font-size:.85rem;cursor:pointer">
      <input type="checkbox" name="overwrite_crm" value="1"> Overwrite clients already assigned to a different IB (<?= $crmConflict ?> conflicts)
    </label>
    <button type="submit" class="btn btn-primary" onclick="return confirm('Assign <?= $crmNew ?> client(s) to their IB from old CRM data?')" <?= $crmNew === 0 && $crmConflict === 0 ? 'disabled' : '' ?>>
      <i class="fa-solid fa-check"></i> Apply CRM Assignments (<?= $crmNew ?> new)
    </button>
  </form>

  <div class="table-wrap" style="max-height:360px;overflow-y:auto">
    <table class="data-table">
      <thead><tr>
        <th>Parent (IB)</th><th>Downline (Client)</th><th>IB ID</th><th>Client ID</th><th>Status</th>
      </tr></thead>
      <tbody>
      <?php foreach ($crmMatchable as $m): ?>
      <tr>
        <td><div style="font-size:.85rem"><?= e($m['parent_email']) ?></div><div style="font-size:.75rem;color:var(--fg3)"><?= e($m['ib_name']) ?></div></td>
        <td><div style="font-size:.85rem"><?= e($m['downline_email']) ?></div><div style="font-size:.75rem;color:var(--fg3)"><?= e($m['client_name']) ?></div></td>
        <td style="font-size:.82rem">#<?= $m['ib_id'] ?></td>
        <td style="font-size:.82rem">#<?= $m['client_id'] ?></td>
        <td>
          <?php if ($m['already_linked']): ?>
          <span class="badge badge-green"><i class="fa-solid fa-check"></i> Already correct</span>
          <?php elseif ($m['has_other_ib']): ?>
          <span class="badge badge-orange"><i class="fa-solid fa-triangle-exclamation"></i> Has different IB</span>
          <?php else: ?>
          <span class="badge badge-info"><i class="fa-solid fa-arrow-right"></i> Will assign</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div style="padding:24px;text-align:center;color:var(--fg3)">No matchable CRM client-IB pairs found. Parent emails must exist in <code>crm_ibs</code> and downline emails in <code>crm_clients</code>.</div>
  <?php endif; ?>
</div>

<!-- MLM Apply Panel -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header">
    <h2><i class="fa-solid fa-diagram-project"></i> MLM — Assign Referrer to Users</h2>
    <span class="badge badge-<?= $mlmNew > 0 ? 'green' : 'secondary' ?>"><?= count($mlmMatchable) ?> matchable</span>
  </div>

  <?php if ($mlmMatchable): ?>
  <form method="post" style="padding:14px 18px;border-bottom:1px solid var(--bor);display:flex;gap:14px;align-items:center;flex-wrap:wrap">
    <?= csrf_field() ?><input type="hidden" name="action" value="apply_mlm">
    <label style="display:flex;align-items:center;gap:6px;font-size:.85rem;cursor:pointer">
      <input type="checkbox" name="overwrite_mlm" value="1"> Overwrite users already assigned to a different referrer (<?= $mlmConflict ?> conflicts)
    </label>
    <button type="submit" class="btn btn-primary" onclick="return confirm('Assign <?= $mlmNew ?> MLM user(s) to their referrer?')" <?= $mlmNew === 0 && $mlmConflict === 0 ? 'disabled' : '' ?>>
      <i class="fa-solid fa-check"></i> Apply MLM Assignments (<?= $mlmNew ?> new)
    </button>
  </form>

  <div class="table-wrap" style="max-height:360px;overflow-y:auto">
    <table class="data-table">
      <thead><tr>
        <th>Parent (Referrer)</th><th>Downline (User)</th><th>Status</th>
      </tr></thead>
      <tbody>
      <?php foreach ($mlmMatchable as $m): ?>
      <tr>
        <td><div style="font-size:.85rem"><?= e($m['parent_email']) ?></div><div style="font-size:.75rem;color:var(--fg3)"><?= e($m['parent_name']) ?> #<?= $m['parent_id'] ?></div></td>
        <td><div style="font-size:.85rem"><?= e($m['downline_email']) ?></div><div style="font-size:.75rem;color:var(--fg3)"><?= e($m['child_name']) ?> #<?= $m['child_id'] ?></div></td>
        <td>
          <?php if ($m['already_linked']): ?>
          <span class="badge badge-green"><i class="fa-solid fa-check"></i> Already correct</span>
          <?php elseif ($m['has_other_ref']): ?>
          <span class="badge badge-orange"><i class="fa-solid fa-triangle-exclamation"></i> Has different referrer</span>
          <?php else: ?>
          <span class="badge badge-info"><i class="fa-solid fa-arrow-right"></i> Will assign</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div style="padding:24px;text-align:center;color:var(--fg3)">No matchable MLM user pairs found. Both parent and downline emails must exist in <code>mlm_users</code>.</div>
  <?php endif; ?>
</div>

<!-- Unmatched pairs -->
<?php if ($noMatchPairs): ?>
<div class="card">
  <div class="card-header">
    <h2><i class="fa-solid fa-circle-xmark" style="color:var(--fg3)"></i> Unmatched Pairs (<?= count($noMatchPairs) ?>)</h2>
    <button class="btn btn-sm btn-outline" onclick="document.getElementById('unmatched-tbl').style.display=document.getElementById('unmatched-tbl').style.display==='none'?'':'none'">Toggle</button>
  </div>
  <div id="unmatched-tbl" style="display:none">
    <div style="padding:10px 16px;font-size:.8rem;color:var(--fg3)">These emails from old_crm are not found in CRM or MLM systems.</div>
    <div class="table-wrap" style="max-height:300px;overflow-y:auto">
      <table class="data-table">
        <thead><tr><th>Parent Email</th><th>Downline Email</th><th>In CRM IB?</th><th>In CRM Client?</th><th>In MLM?</th></tr></thead>
        <tbody>
        <?php foreach ($noMatchPairs as $p):
          $pe = strtolower(trim($p->parent_email));
          $de = strtolower(trim($p->downline_email));
        ?>
        <tr>
          <td style="font-size:.82rem"><?= e($p->parent_email) ?></td>
          <td style="font-size:.82rem"><?= e($p->downline_email) ?></td>
          <td><?= isset($crmIbs[$pe]) ? '<span class="badge badge-green">Yes</span>' : '<span class="badge badge-secondary">No</span>' ?></td>
          <td><?= isset($crmClients[$de]) ? '<span class="badge badge-green">Yes</span>' : '<span class="badge badge-secondary">No</span>' ?></td>
          <td><?= isset($mlmUsers[$pe]) && isset($mlmUsers[$de]) ? '<span class="badge badge-green">Both</span>' : (isset($mlmUsers[$pe]) ? '<span class="badge badge-orange">Parent only</span>' : (isset($mlmUsers[$de]) ? '<span class="badge badge-orange">Child only</span>' : '<span class="badge badge-secondary">Neither</span>')) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<?php
$content = ob_get_clean();
require __DIR__ . '/_layout.php';
