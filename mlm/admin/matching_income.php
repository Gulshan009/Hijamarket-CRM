<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Matching Income';
$pageSection = 'matching_income';
$ok = $err = '';

// ── Default rates from settings ───────────────────────────────────────────────
$defaultPct = (float)(mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='matching_pct'") ?? 0.03);

// ── POST handlers ──────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    // ── Trigger a new batch run ────────────────────────────────────────────────
    if ($action === 'run_batch') {
        $periodFrom  = trim($_POST['period_from']  ?? '');
        $periodTo    = trim($_POST['period_to']    ?? '');
        $matchingPct = max(0.001, min(1.0, (float)($_POST['matching_pct'] ?? $defaultPct)));
        $label       = trim($_POST['label'] ?? '');

        if (!$periodFrom || !$periodTo) {
            $err = 'Period from and to dates are required.';
        } elseif ($periodTo < $periodFrom) {
            $err = 'Period To must be on or after Period From.';
        } else {
            // Check no overlapping completed run exists
            $overlap = mlmVal(
                "SELECT id FROM mlm_matching_runs
                 WHERE status='completed' AND NOT (period_to < ? OR period_from > ?)",
                [$periodFrom, $periodTo]
            );
            if ($overlap) {
                $err = "An overlapping completed run already exists (run #$overlap). Revert it first or choose a different period.";
            } else {
                try {
                    $result = BinaryMatchingService::runBatch($periodFrom, $periodTo, (int)$admin->id, $matchingPct, $label);
                    $ok = "Run #{$result['run_id']} completed: {$result['paid_count']} paid, {$result['skipped_count']} skipped. "
                        . "Total paid: " . money($result['total_paid']) . " at " . round($matchingPct*100,1) . "%.";
                } catch (Exception $e) {
                    $err = 'Run failed: ' . $e->getMessage();
                }
            }
        }

    // ── Revert a run ──────────────────────────────────────────────────────────
    } elseif ($action === 'revert_run') {
        $runId = (int)($_POST['run_id'] ?? 0);
        $result = BinaryMatchingService::revertRun($runId, (int)$admin->id);
        if ($result['ok']) { $ok  = $result['msg']; }
        else               { $err = $result['msg']; }

    // ── Update setting ────────────────────────────────────────────────────────
    } elseif ($action === 'save_settings') {
        $newPct = max(0.001, min(1.0, (float)($_POST['matching_pct_setting'] ?? 0.03)));
        mlmAffect("INSERT INTO mlm_settings (setting_key,setting_value) VALUES ('matching_pct',?)
                   ON DUPLICATE KEY UPDATE setting_value=?", [$newPct, $newPct]);
        $defaultPct = $newPct;
        $ok = 'Default matching rate updated to ' . round($newPct*100,2) . '%.';
    }
}

// ── Load runs (paginated) ─────────────────────────────────────────────────────
$viewRun  = isset($_GET['run_id']) ? (int)$_GET['run_id'] : null;
$viewUser = isset($_GET['user_id']) ? (int)$_GET['user_id'] : null;

$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 30;
$offset  = ($page-1)*$perPage;

$runs = mlmRows(
    "SELECT r.*, CONCAT(a.first_name,' ',a.last_name) AS admin_name
     FROM mlm_matching_runs r
     LEFT JOIN mlm_users a ON a.id=r.run_by
     ORDER BY r.created_at DESC LIMIT 50",
    []
);

// ── Per-run detail ────────────────────────────────────────────────────────────
$runDetail = null;
$runEntries = [];
if ($viewRun) {
    $runDetail = mlmRow("SELECT * FROM mlm_matching_runs WHERE id=?", [$viewRun]);
    if ($runDetail) {
        $total = (int)mlmVal("SELECT COUNT(*) FROM mlm_matching_income WHERE run_id=?", [$viewRun]);
        $pages = max(1, (int)ceil($total/$perPage));
        $runEntries = mlmRows(
            "SELECT mi.*,
                    CONCAT(u.first_name,' ',u.last_name) AS user_name, u.email, u.referral_code,
                    CONCAT(b.first_name,' ',b.last_name) AS big_leg_name, b.email AS big_leg_email
             FROM mlm_matching_income mi
             JOIN mlm_users u ON u.id=mi.user_id
             LEFT JOIN mlm_users b ON b.id=mi.big_leg_user_id
             WHERE mi.run_id=?
             ORDER BY mi.bonus_amount DESC, mi.new_matched DESC
             LIMIT $perPage OFFSET $offset",
            [$viewRun]
        );
    }
}

// ── Carry table for user drill-down ──────────────────────────────────────────
$carryTopUsers = mlmRows(
    "SELECT mc.*, CONCAT(u.first_name,' ',u.last_name) AS full_name, u.email,
            u.current_level, u.wallet_balance
     FROM mlm_matching_carry mc
     JOIN mlm_users u ON u.id=mc.user_id
     ORDER BY mc.matched_paid DESC LIMIT 20",
    []
);

// ── Live preview for a user ───────────────────────────────────────────────────
$preview = null;
if ($viewUser) {
    $preview = BinaryMatchingService::getUserBreakdown($viewUser);
    $previewUser = mlmRow("SELECT first_name, last_name, email FROM mlm_users WHERE id=?", [$viewUser]);
}

include __DIR__.'/_layout.php';
?>
<style>
.run-card{background:var(--card);border:1px solid var(--bor);border-radius:12px;padding:16px;margin-bottom:10px;transition:.2s}
.run-card:hover{border-color:rgba(108,140,255,.3)}
.run-card.reverted{opacity:.55}
.run-status-completed{color:#34d399}
.run-status-reverted{color:#ef4444}
.run-status-processing{color:#f59e0b}
.branch-bar-wrap{width:120px;height:8px;background:rgba(255,255,255,.06);border-radius:4px;overflow:hidden;display:inline-block;vertical-align:middle}
.branch-bar-big{height:100%;background:linear-gradient(90deg,#6c8cff,#a78bfa);display:inline-block}
.branch-bar-sm{height:100%;background:linear-gradient(90deg,#34d399,#10b981);display:inline-block}
</style>

<div class="page-header">
  <div>
    <h1><i class="fa fa-arrows-split-up-and-left" style="color:var(--acc)"></i> Binary Matching Income</h1>
    <p>Big-leg / Small-leg matching — 3% of balanced volume, with perpetual carry forward</p>
  </div>
  <?php if(!$viewRun): ?>
  <button type="button" class="btn btn-primary" onclick="document.getElementById('run-form').style.display='block';this.style.display='none'">
    <i class="fa fa-play"></i> Run New Batch
  </button>
  <?php else: ?>
  <a href="matching_income.php" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left"></i> All Runs</a>
  <?php endif; ?>
</div>

<?php if($ok):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($ok)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Algorithm explainer -->
<div class="card" style="margin-bottom:20px;background:rgba(108,140,255,.05);border-color:rgba(108,140,255,.2)">
  <div style="font-size:13px;color:var(--fg2);line-height:1.7">
    <strong style="color:var(--fg)"><i class="fa fa-info-circle" style="color:var(--acc)"></i> How Binary Matching Works:</strong>
    For each user → find the <em>Biggest Direct Branch</em> (big leg) and sum all remaining branches (small leg / combined).
    <strong>Matched = min(big, combined)</strong>. Bonus = <strong>3% × new matched amount</strong> since last run.
    <strong>Carry forward</strong> = |big − combined| persists indefinitely — big leg excess isn't lost, it rolls to future runs.
    Volume is cumulative ALL-TIME (not per-period), so matching only pays on NEW volume each run.
  </div>
</div>

<?php if(!$viewRun && !$viewUser): ?>

<!-- ── Run New Batch form ──────────────────────────────────────────────────── -->
<div id="run-form" style="display:none;margin-bottom:20px">
<div class="card">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px"><i class="fa fa-play-circle" style="color:var(--acc)"></i> Run New Matching Batch</h3>
  <form method="POST">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="run_batch">
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;margin-bottom:12px">
      <div>
        <label class="form-label">Label <span style="color:var(--fg3);font-size:11px">(optional)</span></label>
        <input type="text" name="label" class="form-control" placeholder="e.g. Week 13 — Mar 2026">
      </div>
      <div>
        <label class="form-label">Period From <span style="color:#ef4444">*</span></label>
        <input type="date" name="period_from" class="form-control" value="<?=date('Y-m-01')?>" required>
      </div>
      <div>
        <label class="form-label">Period To <span style="color:#ef4444">*</span></label>
        <input type="date" name="period_to" class="form-control" value="<?=date('Y-m-d')?>" required>
      </div>
      <div>
        <label class="form-label">Matching % (<?=round($defaultPct*100,2)?>% default)</label>
        <div style="display:flex;align-items:center;gap:6px">
          <input type="number" name="matching_pct" class="form-control" step="0.001" min="0.001" max="1"
                 value="<?=$defaultPct?>" style="width:90px">
          <span style="font-size:12px;color:var(--fg2)">(0.03 = 3%)</span>
        </div>
      </div>
    </div>
    <div style="display:flex;gap:8px;align-items:center">
      <button type="submit" class="btn btn-success"
              onclick="return confirm('Run binary matching batch? This will credit wallets for all eligible users.')">
        <i class="fa fa-play"></i> Execute Batch
      </button>
      <button type="button" class="btn btn-secondary btn-sm" onclick="document.getElementById('run-form').style.display='none'">Cancel</button>
      <span style="font-size:12px;color:var(--fg3)">This may take a moment for large networks.</span>
    </div>
  </form>
</div>
</div>

<!-- ── Settings ────────────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:20px">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
    <h3 style="font-size:14px;font-weight:600">Default Settings</h3>
    <button class="btn btn-secondary btn-sm" onclick="this.closest('.card').querySelector('form').style.display=this.closest('.card').querySelector('form').style.display==='none'?'block':'none'">
      <i class="fa fa-gear"></i> Edit
    </button>
  </div>
  <div style="font-size:13px;color:var(--fg2)">
    Default matching rate: <strong style="color:var(--fg)"><?=round($defaultPct*100,2)?>%</strong>
    · Volume basis: ALL-TIME cumulative investments
    · Carry forward: perpetual (never resets)
  </div>
  <form method="POST" style="display:none;margin-top:12px">
    <?=csrf_field()?>
    <input type="hidden" name="action" value="save_settings">
    <div style="display:flex;gap:8px;align-items:center">
      <label style="font-size:13px">Default Matching %:</label>
      <input type="number" name="matching_pct_setting" value="<?=$defaultPct?>" step="0.001" min="0.001" max="1" class="form-control" style="width:90px">
      <span style="font-size:12px;color:var(--fg2)">(0.03 = 3%)</span>
      <button type="submit" class="btn btn-primary btn-sm">Save</button>
    </div>
  </form>
</div>

<!-- ── Run History ─────────────────────────────────────────────────────────── -->
<div class="tbl-wrap">
  <div class="tbl-head"><h3><i class="fa fa-history"></i> Run History</h3></div>
  <?php if(empty($runs)): ?>
  <div style="padding:40px;text-align:center;color:var(--fg2)">
    <i class="fa fa-inbox" style="font-size:32px;opacity:.3;display:block;margin-bottom:8px"></i>
    No matching income runs yet.
  </div>
  <?php else: ?>
  <div style="padding:16px;display:flex;flex-direction:column;gap:8px">
  <?php foreach($runs as $run): ?>
  <div class="run-card <?=$run->status==='reverted'?'reverted':''?>">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:12px;flex-wrap:wrap">
      <div>
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
          <strong style="font-size:14px"><?=e($run->label)?></strong>
          <span class="badge <?=$run->status==='completed'?'badge-success':($run->status==='reverted'?'badge-danger':'badge-warning')?>">
            <?=ucfirst($run->status)?>
          </span>
          <span style="font-size:11px;color:var(--fg3)">Run #<?=$run->id?></span>
        </div>
        <div style="font-size:12px;color:var(--fg2)">
          <?=date('d M Y',strtotime($run->period_from))?> → <?=date('d M Y',strtotime($run->period_to))?>
          · Rate: <?=round((float)$run->matching_pct*100,1)?>%
          · By: <?=e($run->admin_name ?? 'System')?>
          · <?=date('d M Y H:i',strtotime($run->created_at))?>
        </div>
      </div>
      <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
        <div style="text-align:right">
          <div style="font-size:18px;font-weight:700;color:#34d399"><?=money((float)$run->total_paid)?></div>
          <div style="font-size:11px;color:var(--fg2)"><?=number_format($run->paid_count)?> paid · <?=number_format($run->skipped_count)?> skipped</div>
        </div>
        <div style="display:flex;flex-direction:column;gap:4px">
          <a href="?run_id=<?=$run->id?>" class="btn btn-primary btn-sm">
            <i class="fa fa-eye"></i> View Details
          </a>
          <?php if($run->status==='completed'): ?>
          <form method="POST" onsubmit="return confirm('Revert this run? All wallet credits will be reversed.')">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="revert_run">
            <input type="hidden" name="run_id" value="<?=$run->id?>">
            <button class="btn btn-danger btn-sm" style="width:100%;justify-content:center">
              <i class="fa fa-rotate-left"></i> Revert
            </button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php if($run->notes): ?>
    <div style="margin-top:8px;font-size:11px;color:#f87171;background:rgba(239,68,68,.06);padding:6px 10px;border-radius:6px">
      <i class="fa fa-circle-exclamation"></i> <?=e($run->notes)?>
    </div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<!-- ── Top carry-forward users ─────────────────────────────────────────────── -->
<div class="tbl-wrap" style="margin-top:20px">
  <div class="tbl-head">
    <h3><i class="fa fa-scale-balanced"></i> Cumulative Matched (Top Users)</h3>
    <span style="font-size:12px;color:var(--fg2)">Shows how much each user has already been matched against — future bonus only on NEW volume beyond this.</span>
  </div>
  <?php if(!empty($carryTopUsers)): ?>
  <table style="width:100%;font-size:12px">
    <thead><tr style="background:rgba(255,255,255,.03)">
      <th style="padding:8px 12px;text-align:left">User</th>
      <th style="padding:8px 12px">Level</th>
      <th style="padding:8px 12px">Cumulative Matched Paid</th>
      <th style="padding:8px 12px">Last Run</th>
      <th style="padding:8px 12px">Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach($carryTopUsers as $c): ?>
    <tr style="border-top:1px solid var(--bor)">
      <td style="padding:8px 12px">
        <div style="font-weight:600"><?=e($c->full_name)?></div>
        <div style="color:var(--fg2)"><?=e($c->email)?></div>
      </td>
      <td style="padding:8px 12px;text-align:center">
        <span class="badge badge-secondary">L<?=(int)$c->current_level?></span>
      </td>
      <td style="padding:8px 12px;text-align:right;color:#34d399;font-weight:600"><?=money((float)$c->matched_paid)?></td>
      <td style="padding:8px 12px;text-align:center;color:var(--fg2)"><?=date('d M Y',strtotime($c->updated_at))?></td>
      <td style="padding:8px 12px;text-align:center">
        <a href="?user_id=<?=$c->user_id?>" class="btn btn-secondary btn-sm">
          <i class="fa fa-chart-pie"></i> Breakdown
        </a>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php else: ?>
  <div style="padding:24px;text-align:center;color:var(--fg2);font-size:13px">No matching runs completed yet.</div>
  <?php endif; ?>
</div>

<?php elseif($viewRun && $runDetail): ?>
<!-- ── Run Detail View ─────────────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:16px">
  <div style="display:flex;gap:24px;flex-wrap:wrap">
    <div>
      <div style="font-size:11px;color:var(--fg3)">RUN</div>
      <div style="font-size:18px;font-weight:700"><?=e($runDetail->label)?></div>
      <div style="font-size:12px;color:var(--fg2)"><?=date('d M Y',strtotime($runDetail->period_from))?> → <?=date('d M Y',strtotime($runDetail->period_to))?></div>
    </div>
    <div><div style="font-size:11px;color:var(--fg3)">RATE</div><div style="font-size:20px;font-weight:700;color:var(--acc)"><?=round((float)$runDetail->matching_pct*100,1)?>%</div></div>
    <div><div style="font-size:11px;color:var(--fg3)">TOTAL PAID</div><div style="font-size:20px;font-weight:700;color:#34d399"><?=money((float)$runDetail->total_paid)?></div></div>
    <div><div style="font-size:11px;color:var(--fg3)">USERS PAID</div><div style="font-size:20px;font-weight:700"><?=number_format($runDetail->paid_count)?></div></div>
    <div><div style="font-size:11px;color:var(--fg3)">SKIPPED</div><div style="font-size:20px;font-weight:700;color:var(--fg2)"><?=number_format($runDetail->skipped_count)?></div></div>
    <div><div style="font-size:11px;color:var(--fg3)">STATUS</div>
      <span class="badge <?=$runDetail->status==='completed'?'badge-success':($runDetail->status==='reverted'?'badge-danger':'badge-warning')?>">
        <?=ucfirst($runDetail->status)?>
      </span>
    </div>
  </div>
</div>

<div class="tbl-wrap">
  <div class="tbl-head"><h3>All Entries for Run #<?=$viewRun?></h3></div>
  <div class="tbl-wrap-inner">
  <table style="width:100%;font-size:12px">
    <thead><tr style="background:rgba(255,255,255,.03)">
      <th style="padding:8px 10px;text-align:left">User</th>
      <th style="padding:8px 10px">Total Business</th>
      <th style="padding:8px 10px">Big Leg</th>
      <th style="padding:8px 10px">Combined</th>
      <th style="padding:8px 10px">Prev Matched</th>
      <th style="padding:8px 10px">New Matched</th>
      <th style="padding:8px 10px">Carry Fwd</th>
      <th style="padding:8px 10px">Bonus (<?=round((float)$runDetail->matching_pct*100,1)?>%)</th>
      <th style="padding:8px 10px">Status</th>
    </tr></thead>
    <tbody>
    <?php foreach($runEntries as $e):
      $bigPct = $e->total_business > 0 ? round((float)$e->big_leg_amount/(float)$e->total_business*100) : 0;
    ?>
    <tr style="border-top:1px solid var(--bor)">
      <td style="padding:8px 10px">
        <div style="font-weight:600"><?=e($e->user_name)?></div>
        <div style="color:var(--fg2);font-size:11px"><?=e($e->email)?></div>
        <?php if($e->big_leg_name): ?>
        <div style="font-size:10px;color:var(--fg3)">Big leg: <?=e($e->big_leg_name)?></div>
        <?php endif; ?>
      </td>
      <td style="padding:8px 10px;text-align:right"><?=money((float)$e->total_business)?></td>
      <td style="padding:8px 10px;text-align:right">
        <?=money((float)$e->big_leg_amount)?>
        <div>
          <span class="branch-bar-wrap"><span class="branch-bar-big" style="width:<?=$bigPct?>%"></span></span>
          <span style="color:var(--fg3)"><?=$bigPct?>%</span>
        </div>
      </td>
      <td style="padding:8px 10px;text-align:right"><?=money((float)$e->combined_amount)?></td>
      <td style="padding:8px 10px;text-align:right;color:var(--fg2)"><?=money((float)$e->prev_matched)?></td>
      <td style="padding:8px 10px;text-align:right;color:<?=$e->new_matched>0?'#34d399':'var(--fg3)'?>;font-weight:<?=$e->new_matched>0?'600':'400'?>">
        <?=money((float)$e->new_matched)?>
      </td>
      <td style="padding:8px 10px;text-align:right;color:#f59e0b"><?=money((float)$e->carry_forward)?></td>
      <td style="padding:8px 10px;text-align:right;font-weight:700;color:<?=$e->bonus_amount>0?'#34d399':'var(--fg3)'?>">
        <?=money((float)$e->bonus_amount)?>
      </td>
      <td style="padding:8px 10px;text-align:center">
        <span class="badge <?=$e->status==='paid'?'badge-success':($e->status==='reverted'?'badge-danger':'badge-secondary')?>">
          <?=ucfirst($e->status)?>
        </span>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php if(isset($pages) && $pages > 1): ?>
  <div style="padding:12px 16px;display:flex;gap:6px">
    <?php for($pg=1;$pg<=$pages;$pg++): ?>
    <a href="?run_id=<?=$viewRun?>&p=<?=$pg?>"
       style="padding:5px 12px;border-radius:7px;font-size:12px;text-decoration:none;
              <?=$pg===$page?'background:var(--acc);color:#fff;font-weight:600':'background:rgba(255,255,255,.05);color:var(--fg2);border:1px solid var(--bor)'?>">
      <?=$pg?>
    </a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</div>

<?php elseif($viewUser && $preview): ?>
<!-- ── User Breakdown Preview ─────────────────────────────────────────────── -->
<div class="card" style="margin-bottom:16px">
  <h3 style="font-size:15px;font-weight:600;margin-bottom:16px">
    <i class="fa fa-chart-pie" style="color:var(--acc)"></i>
    Live Breakdown — <?=e($previewUser?->first_name.' '.$previewUser?->last_name)?> (<?=e($previewUser?->email)?>)
  </h3>
  <?php if(!$preview['eligible']): ?>
  <div style="color:var(--fg2)"><?=e($preview['reason'])?></div>
  <?php else: ?>
  <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px;margin-bottom:16px">
    <?php
    $stats = [
      ['Total Business',    money($preview['total_business']),  'var(--fg)',    'Total ALL-TIME downline investment'],
      ['Big Leg',           money($preview['big_leg_amount']),  '#6c8cff',     'Largest single branch volume'],
      ['Combined (Small)',  money($preview['combined_amount']), '#34d399',     'All other branches combined'],
      ['Current Matched',   money($preview['matched_amount']),  '#f59e0b',     'min(big, combined)'],
      ['Carry Forward',     money($preview['carry_forward']),   '#f59e0b',     'Unbalanced excess (big − combined)'],
      ['Prev Matched Paid', money($preview['prev_matched']),    'var(--fg2)',  'Already paid across all runs'],
      ['New Matchable',     money($preview['new_matched']),     '#34d399',     'Would be paid in next run'],
      ['Potential Bonus ('.round($preview['matching_pct']*100,1).'%)', money($preview['potential_bonus']), '#34d399', 'If a run is triggered now'],
    ];
    foreach($stats as [$lbl,$val,$col,$tip]): ?>
    <div style="background:rgba(255,255,255,.03);border:1px solid var(--bor);border-radius:10px;padding:12px">
      <div style="font-size:11px;color:var(--fg3);margin-bottom:4px"><?=$lbl?></div>
      <div style="font-size:17px;font-weight:700;color:<?=$col?>"><?=$val?></div>
      <div style="font-size:10px;color:var(--fg3);margin-top:2px"><?=$tip?></div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Branch breakdown -->
  <h4 style="font-size:13px;font-weight:600;margin-bottom:10px;color:var(--fg2)">Direct Branches</h4>
  <div style="display:flex;flex-direction:column;gap:6px">
    <?php
    $totalBiz = max(0.01, $preview['total_business']);
    foreach($preview['branches'] as $i => $br):
      $brPct = round($br['vol'] / $totalBiz * 100, 1);
      $isBig = $br['user_id'] === $preview['big_leg_user_id'];
    ?>
    <div style="display:flex;align-items:center;gap:10px;padding:8px 12px;background:<?=$isBig?'rgba(108,140,255,.06)':'rgba(255,255,255,.02)'?>;border:1px solid <?=$isBig?'rgba(108,140,255,.3)':'var(--bor)'?>;border-radius:8px">
      <?php if($isBig): ?><span class="badge badge-info" style="font-size:10px">BIG LEG</span><?php else: ?><span style="font-size:11px;color:var(--fg3)">#<?=$i+1?></span><?php endif; ?>
      <div style="flex:1">
        <div style="font-size:13px;font-weight:600"><?=e($br['name'])?></div>
      </div>
      <div style="text-align:right">
        <div style="font-size:14px;font-weight:700;color:<?=$isBig?'#6c8cff':'#34d399'?>"><?=money($br['vol'])?></div>
        <div style="font-size:11px;color:var(--fg3)"><?=$brPct?>% of total</div>
      </div>
      <div style="width:80px">
        <div style="background:rgba(255,255,255,.06);border-radius:4px;height:6px;overflow:hidden">
          <div style="width:<?=$brPct?>%;height:100%;background:<?=$isBig?'#6c8cff':'#34d399'?>;border-radius:4px"></div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

<a href="matching_income.php" class="btn btn-secondary btn-sm"><i class="fa fa-arrow-left"></i> Back</a>
<?php endif; ?>

<?php include __DIR__.'/_layout_end.php'; ?>
