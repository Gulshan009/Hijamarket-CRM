<?php
/**
 * Admin — Lot Commission Rates by MT5 Group
 *
 * Standard broker model:
 *   Admin configures ONE global grid: MT5 group × Level = $/lot
 *   Every IB at that level automatically earns that rate.
 *   Per-IB overrides are available in the Advanced section for special cases.
 *
 * Priority (in calcIbTradeCommission):
 *   1. crm_ib_group_rates  — per-IB override (Advanced section below)
 *   2. crm_lot_commission_rates — global default (main grid here)  ← NEW
 *   3. 0 (no commission)
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

// ── Handle POST ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act  = $_POST['action'] ?? '';
    $ibId = (int)($_POST['ib_id'] ?? 0);

    // ── Save global lot commission rates (new main table) ─────────────────────
    if ($act === 'save_global_lot_rates') {
        $groups  = dbRows("SELECT mt5_group, MIN(sort_order) AS so, MIN(id) AS mid FROM crm_account_types WHERE enabled=1 GROUP BY mt5_group ORDER BY so, mid");
        $updated = 0;
        foreach ($groups as $gRow) {
            $grp = $gRow->mt5_group;
            for ($lvl = 1; $lvl <= IB_MAX_LEVELS; $lvl++) {
                $key = 'glr_' . md5($grp) . '_' . $lvl;
                $val = $_POST[$key] ?? '';
                if ($val !== '' && is_numeric($val) && (float)$val >= 0) {
                    dbExec(
                        "INSERT INTO crm_lot_commission_rates (mt5_group, level, lot_rate)
                         VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE lot_rate=VALUES(lot_rate)",
                        [$grp, $lvl, round((float)$val, 6)]
                    );
                    $updated++;
                } elseif ($val === '') {
                    dbAffect("DELETE FROM crm_lot_commission_rates WHERE mt5_group=? AND level=?", [$grp, $lvl]);
                }
            }
        }
        audit($admin->id, $admin->name, 'save_global_lot_rates', 'system', 0,
              "Saved global lot commission rates ($updated cells)");
        $msg = "Global lot commission rates saved ($updated cells)."; $msgType = 'success';
    }

    // ── Save per-IB group rate override (Advanced section) ────────────────────
    if ($act === 'save_ib_override' && $ibId) {
        $groups = dbRows("SELECT mt5_group, MIN(sort_order) AS so, MIN(id) AS mid FROM crm_account_types WHERE enabled=1 GROUP BY mt5_group ORDER BY so, mid");
        foreach ($groups as $gRow) {
            $grp = $gRow->mt5_group;
            for ($lvl = 1; $lvl <= IB_MAX_LEVELS; $lvl++) {
                $key = 'ovr_' . md5($grp) . '_' . $lvl;
                $val = $_POST[$key] ?? '';
                if ($val !== '' && is_numeric($val) && (float)$val >= 0) {
                    dbExec(
                        "INSERT INTO crm_ib_group_rates (ib_id, mt5_group, level, rate, lot_rate)
                         VALUES (?, ?, ?, 0, ?)
                         ON DUPLICATE KEY UPDATE lot_rate=VALUES(lot_rate)",
                        [$ibId, $grp, $lvl, round((float)$val, 6)]
                    );
                } elseif ($val === '') {
                    // Empty = remove override (falls back to global)
                    dbAffect(
                        "DELETE FROM crm_ib_group_rates WHERE ib_id=? AND mt5_group=? AND level=?",
                        [$ibId, $grp, $lvl]
                    );
                }
            }
        }
        $ib = dbRow("SELECT name FROM crm_ibs WHERE id=?", [$ibId]);
        audit($admin->id, $admin->name, 'save_ib_lot_override', 'ib', $ibId,
              "Saved per-IB lot rate overrides for " . ($ib->name ?? 'IB') . " #$ibId");
        $msg = "Per-IB override rates saved for " . e($ib->name ?? "IB #$ibId") . ".";
        $msgType = 'success';
    }

    // ── Clear per-IB overrides ────────────────────────────────────────────────
    if ($act === 'clear_ib_overrides' && $ibId) {
        $deleted = dbAffect("DELETE FROM crm_ib_group_rates WHERE ib_id=?", [$ibId]);
        $ib = dbRow("SELECT name FROM crm_ibs WHERE id=?", [$ibId]);
        audit($admin->id, $admin->name, 'clear_ib_lot_overrides', 'ib', $ibId,
              "Cleared all per-IB lot overrides for " . ($ib->name ?? 'IB') . " #$ibId");
        $msg = "All overrides cleared — IB now inherits global rates."; $msgType = 'success';
    }
}

// ── Data ──────────────────────────────────────────────────────────────────────
$selectedIbId = (int)($_GET['ib_id'] ?? ($_POST['ib_id'] ?? 0));

// Account types
$accountTypes = dbRows(
    "SELECT at.*,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.mt5_group=at.mt5_group) AS client_count
     FROM crm_account_types at WHERE at.enabled=1 ORDER BY at.sort_order, at.id"
);

// Global lot commission rates keyed by [mt5_group][level]
$globalLotRates = [];
$gRows = dbRows("SELECT mt5_group, level, lot_rate FROM crm_lot_commission_rates ORDER BY mt5_group, level");
foreach ($gRows as $r) {
    $globalLotRates[$r->mt5_group][(int)$r->level] = (float)$r->lot_rate;
}

// IB list for the override section
$ibs = dbRows(
    "SELECT i.id, i.name, i.email, i.parent_ib_id,
        (SELECT COUNT(*) FROM crm_clients c WHERE c.ib_id=i.id) AS client_count
     FROM crm_ibs i WHERE i.status!='deleted' ORDER BY i.name"
);
$selectedIb = $selectedIbId ? dbRow("SELECT * FROM crm_ibs WHERE id=?", [$selectedIbId]) : null;

// Per-IB overrides for selected IB keyed by [mt5_group][level]
$ibOverrides = [];
if ($selectedIbId) {
    $oRows = dbRows("SELECT mt5_group, level, lot_rate FROM crm_ib_group_rates WHERE ib_id=?", [$selectedIbId]);
    foreach ($oRows as $r) {
        $ibOverrides[$r->mt5_group][(int)$r->level] = (float)$r->lot_rate;
    }
}

// How many IBs have any override set?
$ibsWithOverrides = (int)dbVal("SELECT COUNT(DISTINCT ib_id) FROM crm_ib_group_rates WHERE lot_rate > 0");

$pageTitle = 'Lot Commission Rates'; $pageSection = 'ib_group_commissions';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-table-cells"></i>Lot Commission Rates</h1>
    <div class="breadcrumb">Set $/lot commission per MT5 group per IB level — applies globally to all IBs</div></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <button id="syncGroupsBtn" class="btn btn-outline" onclick="syncMT5Groups()">
      <i class="fa-solid fa-rotate"></i> Sync Groups from MT5
    </button>
    <a href="ib_commission_regen.php" class="btn btn-outline" style="border-color:var(--ora);color:var(--ora)"><i class="fa-solid fa-arrows-rotate"></i> Regen Commissions</a>
    <a href="ib_trade_commissions.php" class="btn btn-primary"><i class="fa-solid fa-calculator"></i> Trade Calculator</a>
  </div>
</div>

<?php if($msg): ?>
<div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i> <?= $msg ?></div>
<?php endif; ?>

<div id="syncMessage" style="display:none" class="alert alert-info"></div>

<!-- ── How It Works ─────────────────────────────────────────────────────────── -->
<div style="background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px;margin-bottom:20px;font-size:13px">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> How Global Lot Commission Works:</strong>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-top:10px">
    <div style="background:rgba(34,197,94,0.08);border:1px solid rgba(34,197,94,0.2);border-radius:6px;padding:10px">
      <strong style="color:#22c55e">Set Once, Apply to All IBs</strong><br>
      Configure $/lot per MT5 group per level. Every IB at that level earns the rate automatically — no per-IB setup needed.
    </div>
    <div style="background:rgba(245,158,11,0.08);border:1px solid rgba(245,158,11,0.2);border-radius:6px;padding:10px">
      <strong style="color:#f59e0b">Level = Depth in IB Tree</strong><br>
      L1 = the IB who directly referred the client. L2 = that IB's parent. L3 = grandparent. Up to L<?= IB_MAX_LEVELS ?>.
    </div>
    <div style="background:rgba(108,140,255,0.08);border:1px solid rgba(108,140,255,0.2);border-radius:6px;padding:10px">
      <strong style="color:var(--acc)">Priority</strong><br>
      Per-IB override (Advanced) <strong>→</strong> Global grid (this page) <strong>→</strong> $0 (no commission)<br>
      <small style="color:var(--muted)">Leave empty = no commission for that level.</small>
    </div>
  </div>
</div>

<!-- Rate change reminder -->
<div style="background:rgba(245,158,11,0.07);border:1px solid rgba(245,158,11,0.25);border-radius:8px;padding:12px 16px;margin-bottom:20px;font-size:13px;display:flex;align-items:center;gap:10px">
  <i class="fa-solid fa-triangle-exclamation" style="color:var(--ora);font-size:16px;flex-shrink:0"></i>
  <span><strong>After changing rates</strong>, existing commissions are NOT recalculated. To apply new rates to past trades, use
    <a href="ib_commission_regen.php" style="color:var(--acc);font-weight:600"><i class="fa-solid fa-arrows-rotate"></i> Regen Commissions</a>
    with "Delete &amp; Recalculate" mode for the desired date range.</span>
</div>

<!-- ── Global Lot Commission Rate Grid ────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
    <h2><i class="fa-solid fa-globe" style="color:#22c55e"></i> Global Lot Commission Rates</h2>
    <span style="font-size:12px;color:var(--muted)">Applied automatically to all IBs — configure once</span>
  </div>

  <?php if (!$accountTypes): ?>
  <div class="empty"><i class="fa-solid fa-layer-group"></i>
    <p>No account types configured. <a href="account_types.php">Add account types first</a>.</p>
  </div>
  <?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save_global_lot_rates">

    <div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:12.5px">
      <thead>
        <tr style="background:var(--glass)">
          <th style="padding:10px 16px;text-align:left;border-bottom:1px solid var(--bor);min-width:180px">MT5 Group / Account Type</th>
          <?php for($l=1;$l<=IB_MAX_LEVELS;$l++): ?>
          <th style="padding:10px 6px;text-align:center;border-bottom:1px solid var(--bor);min-width:76px;color:<?= $l===1?'#22c55e':($l<=3?'#f59e0b':'var(--fg)') ?>">
            <?= $l===1 ? '<i class="fa-solid fa-star" style="font-size:9px"></i> ' : '' ?>L<?= $l ?>
            <?php if($l===1): ?><br><small style="color:var(--muted);font-weight:400">Direct</small><?php endif; ?>
          </th>
          <?php endfor; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach($accountTypes as $at):
        $grp = $at->mt5_group;
      ?>
      <tr style="border-bottom:1px solid var(--bor)">
        <td style="padding:10px 16px">
          <div style="display:flex;align-items:center;gap:10px">
            <div style="width:12px;height:12px;border-radius:50%;background:<?= e($at->color) ?>;flex-shrink:0"></div>
            <div>
              <strong><?= e($at->name) ?></strong>
              <div><code style="font-size:11px;color:var(--muted)"><?= e($grp) ?></code></div>
              <div style="font-size:11px;color:var(--muted)"><?= $at->client_count ?> clients</div>
            </div>
          </div>
        </td>
        <?php for($lvl=1; $lvl<=IB_MAX_LEVELS; $lvl++):
          $key      = 'glr_' . md5($grp) . '_' . $lvl;
          $hasRate  = isset($globalLotRates[$grp][$lvl]) && $globalLotRates[$grp][$lvl] > 0;
          $curRate  = $hasRate ? $globalLotRates[$grp][$lvl] : '';
        ?>
        <td style="padding:5px 4px;text-align:center">
          <input type="number" name="<?= $key ?>"
            class="form-control"
            style="width:72px;font-size:12px;padding:4px 5px;text-align:center;<?= $hasRate ? 'background:rgba(34,197,94,0.1);border-color:rgba(34,197,94,0.3)' : '' ?>"
            min="0" step="0.000001"
            value="<?= $hasRate ? number_format($curRate, 6, '.', '') : '' ?>"
            placeholder="—"
            title="Group: <?= e($grp) ?> · Level <?= $lvl ?> · $/lot">
        </td>
        <?php endfor; ?>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>

    <div style="padding:12px 16px;display:flex;align-items:center;justify-content:space-between;border-top:1px solid var(--bor)">
      <div style="font-size:12px;color:var(--muted)">
        <i class="fa-solid fa-info-circle"></i>
        Enter $/lot rate for each group+level. <strong>Leave blank</strong> = no commission for that level. <strong>0</strong> = explicitly disabled.
      </div>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Global Rates</button>
    </div>
  </form>
  <?php endif; ?>
</div>

<!-- ── Per-IB Override Section (Advanced) ────────────────────────────────── -->
<details id="advanced-overrides" <?= $selectedIbId ? 'open' : '' ?>>
  <summary style="cursor:pointer;user-select:none;padding:12px 16px;background:var(--glass);border:1px solid var(--bor);border-radius:8px;margin-bottom:0;font-size:14px;font-weight:600;display:flex;align-items:center;gap:8px;list-style:none">
    <i class="fa-solid fa-chevron-right" id="adv-arrow" style="transition:transform 0.2s;font-size:11px"></i>
    <i class="fa-solid fa-user-shield" style="color:#f59e0b"></i>
    Per-IB Override Rates
    <span style="font-weight:400;color:var(--muted);font-size:12px;margin-left:4px">— For special IBs that need rates different from the global grid</span>
    <?php if($ibsWithOverrides>0): ?>
    <span style="margin-left:auto;background:rgba(245,158,11,0.15);border:1px solid rgba(245,158,11,0.3);color:#f59e0b;border-radius:12px;padding:2px 10px;font-size:11px;font-weight:600"><?= $ibsWithOverrides ?> IB<?= $ibsWithOverrides===1?'':'s' ?> with overrides</span>
    <?php endif; ?>
  </summary>

  <div style="border:1px solid var(--bor);border-top:none;border-radius:0 0 8px 8px;padding:16px;margin-bottom:0">

    <div style="background:rgba(245,158,11,0.06);border:1px solid rgba(245,158,11,0.2);border-radius:6px;padding:10px;font-size:12px;margin-bottom:16px">
      <i class="fa-solid fa-triangle-exclamation" style="color:#f59e0b"></i>
      <strong>Advanced:</strong> Only use this for IBs with a special negotiated deal. Most IBs should just use the global rates above.
      An override rate takes priority over the global rate for that specific IB, group, and level. Leave a cell empty to remove the override (revert to global).
    </div>

    <div class="grid-sidebar" style="grid-template-columns:260px 1fr">

      <!-- IB Selector -->
      <div class="card" style="margin-bottom:0;height:fit-content">
        <div class="card-header"><h2><i class="fa-solid fa-handshake"></i>Select IB</h2></div>
        <div style="padding:8px;max-height:420px;overflow-y:auto">
          <?php foreach($ibs as $ib):
            $hasOvr = dbVal("SELECT COUNT(*) FROM crm_ib_group_rates WHERE ib_id=? AND lot_rate>0", [$ib->id]);
          ?>
          <a href="?ib_id=<?= $ib->id ?>#advanced-overrides"
            style="display:flex;align-items:center;justify-content:space-between;padding:8px 12px;border-radius:7px;text-decoration:none;color:var(--fg);background:<?= $selectedIbId===$ib->id?'rgba(108,140,255,0.12)':'transparent' ?>;border:1px solid <?= $selectedIbId===$ib->id?'rgba(108,140,255,0.3)':'transparent' ?>;margin-bottom:3px">
            <div>
              <div style="font-weight:<?= $ib->parent_ib_id?400:600 ?>"><?= e($ib->name) ?></div>
              <div style="font-size:11px;color:var(--muted)"><?= $ib->client_count ?> clients<?= $hasOvr?' · <span style="color:#f59e0b">overrides set</span>':'' ?></div>
            </div>
            <?php if($selectedIbId===$ib->id): ?><i class="fa-solid fa-chevron-right" style="color:var(--acc)"></i><?php endif; ?>
          </a>
          <?php endforeach; ?>
          <?php if(!$ibs): ?><div class="empty"><p>No IB partners.</p></div><?php endif; ?>
        </div>
      </div>

      <!-- Override Grid -->
      <div>
      <?php if(!$selectedIb): ?>
        <div class="card" style="margin-bottom:0"><div class="empty" style="padding:24px">
          <i class="fa-solid fa-hand-pointer"></i>
          <p>Select an IB from the left to set their specific override rates.</p>
        </div></div>
      <?php elseif(!$accountTypes): ?>
        <div class="card" style="margin-bottom:0"><div class="empty">
          <p>No account types configured.</p>
        </div></div>
      <?php else: ?>
        <div class="card" style="margin-bottom:0">
          <div class="card-header" style="display:flex;justify-content:space-between;align-items:center">
            <h2><i class="fa-solid fa-pen-to-square"></i> Override for: <?= e($selectedIb->name) ?></h2>
            <form method="post" style="margin:0" onsubmit="return confirm('Clear ALL override rates for this IB? They will inherit global rates.')">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="clear_ib_overrides">
              <input type="hidden" name="ib_id" value="<?= $selectedIb->id ?>">
              <button type="submit" class="btn btn-xs btn-outline" style="color:#ef4444;border-color:#ef4444">
                <i class="fa-solid fa-trash"></i> Clear All Overrides
              </button>
            </form>
          </div>

          <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_ib_override">
            <input type="hidden" name="ib_id" value="<?= $selectedIb->id ?>">

            <div style="overflow-x:auto">
            <table style="width:100%;border-collapse:collapse;font-size:12px">
              <thead>
                <tr style="background:var(--glass)">
                  <th style="padding:10px 14px;text-align:left;border-bottom:1px solid var(--bor);min-width:180px">MT5 Group</th>
                  <?php for($l=1;$l<=IB_MAX_LEVELS;$l++): ?>
                  <th style="padding:10px 4px;text-align:center;border-bottom:1px solid var(--bor);min-width:72px;color:<?= $l===1?'#22c55e':($l<=3?'#f59e0b':'var(--fg)') ?>">L<?= $l ?></th>
                  <?php endfor; ?>
                </tr>
              </thead>
              <tbody>
              <?php foreach($accountTypes as $at):
                $grp = $at->mt5_group;
              ?>
              <tr style="border-bottom:1px solid var(--bor)">
                <td style="padding:8px 14px">
                  <div style="display:flex;align-items:center;gap:8px">
                    <div style="width:10px;height:10px;border-radius:50%;background:<?= e($at->color) ?>;flex-shrink:0"></div>
                    <div>
                      <strong style="font-size:12px"><?= e($at->name) ?></strong>
                      <div><code style="font-size:10px;color:var(--muted)"><?= e($grp) ?></code></div>
                    </div>
                  </div>
                </td>
                <?php for($lvl=1; $lvl<=IB_MAX_LEVELS; $lvl++):
                  $key      = 'ovr_' . md5($grp) . '_' . $lvl;
                  $hasOvr   = isset($ibOverrides[$grp][$lvl]);
                  $ovrRate  = $hasOvr ? $ibOverrides[$grp][$lvl] : '';
                  $globalR  = $globalLotRates[$grp][$lvl] ?? 0;
                ?>
                <td style="padding:4px 3px;text-align:center">
                  <input type="number" name="<?= $key ?>"
                    class="form-control"
                    style="width:68px;font-size:11px;padding:3px 4px;text-align:center;<?= $hasOvr ? 'background:rgba(245,158,11,0.1);border-color:rgba(245,158,11,0.4)' : '' ?>"
                    min="0" step="0.000001"
                    value="<?= $hasOvr ? number_format($ovrRate, 6, '.', '') : '' ?>"
                    placeholder="<?= $globalR > 0 ? number_format($globalR, 2) : '—' ?>"
                    title="Override for <?= e($grp) ?> L<?= $lvl ?>. Placeholder = global rate. Empty = use global.">
                </td>
                <?php endfor; ?>
              </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
            </div>

            <div style="padding:10px 14px;display:flex;align-items:center;justify-content:space-between;border-top:1px solid var(--bor)">
              <div style="font-size:11px;color:var(--muted)">
                <span style="background:rgba(245,158,11,0.1);border:1px solid rgba(245,158,11,0.3);padding:1px 6px;border-radius:4px">Yellow</span> = override set
                &nbsp; Placeholder = global rate (what IB would earn without override)
                &nbsp; Empty = remove override, use global
              </div>
              <button type="submit" class="btn btn-primary btn-sm">
                <i class="fa-solid fa-save"></i> Save Overrides
              </button>
            </div>
          </form>
        </div>
      <?php endif; ?>
      </div>
    </div>
  </div>
</details>

<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
// Rotate arrow on details open/close
const det = document.getElementById('advanced-overrides');
const arw = document.getElementById('adv-arrow');
if (det && arw) {
    const updateArrow = () => arw.style.transform = det.open ? 'rotate(90deg)' : '';
    updateArrow();
    det.addEventListener('toggle', updateArrow);
}

function syncMT5Groups() {
    const btn = document.getElementById('syncGroupsBtn');
    btn.disabled = true;
    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Syncing…';
    fetch('ajax_fetch_groups?action=sync&force=1', { credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => {
        const msg = document.getElementById('syncMessage');
        if (d.success) {
            msg.className = 'alert alert-success';
            msg.textContent = '✓ ' + (d.message || 'Groups synced.') + ' (' + d.count + ' total)';
        } else {
            msg.className = 'alert alert-warning';
            msg.textContent = '⚠ ' + (d.warning || d.error || 'Check Manager API connection.');
        }
        msg.style.display = '';
        if (d.added > 0) setTimeout(() => location.reload(), 1500);
    })
    .catch(err => {
        const msg = document.getElementById('syncMessage');
        msg.className = 'alert alert-danger';
        msg.textContent = 'Error: ' + err.message;
        msg.style.display = '';
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa-solid fa-rotate"></i> Sync Groups from MT5';
    });
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
