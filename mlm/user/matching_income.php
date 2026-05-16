<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$user = require_mlm_user();

$pageTitle   = 'Matching Income';
$pageSection = 'matching_income';

$uid = (int)$user->id;

// ── Summary stats ─────────────────────────────────────────────────────────────
$totalEarned   = (float)(mlmVal(
    "SELECT COALESCE(SUM(bonus_amount),0) FROM mlm_matching_income WHERE user_id=? AND status='paid'",
    [$uid]
) ?? 0);

$totalRuns     = (int)(mlmVal(
    "SELECT COUNT(DISTINCT run_id) FROM mlm_matching_income WHERE user_id=?",
    [$uid]
) ?? 0);

$carry = mlmRow("SELECT matched_paid FROM mlm_matching_carry WHERE user_id=?", [$uid]);
$cumulativeMatched = $carry ? (float)$carry->matched_paid : 0.0;

// Current live breakdown (what next run would pay)
$bd = BinaryMatchingService::getUserBreakdown($uid);

// ── Paginated history ─────────────────────────────────────────────────────────
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 30;
$offset  = ($page - 1) * $perPage;

$total = (int)(mlmVal(
    "SELECT COUNT(*) FROM mlm_matching_income mi
     JOIN mlm_matching_runs r ON r.id=mi.run_id
     WHERE mi.user_id=? AND r.status IN ('completed','reverted')",
    [$uid]
) ?? 0);
$pages = max(1, (int)ceil($total / $perPage));

$rows = mlmRows(
    "SELECT mi.*,
            r.period_from, r.period_to, r.label AS run_label, r.created_at AS generated_on, r.status AS run_status,
            b.email AS big_leg_email,
            CONCAT(b.first_name,' ',b.last_name) AS big_leg_name
     FROM mlm_matching_income mi
     JOIN mlm_matching_runs r ON r.id=mi.run_id
     LEFT JOIN mlm_users b ON b.id=mi.big_leg_user_id
     WHERE mi.user_id=? AND r.status IN ('completed','reverted')
     ORDER BY r.period_to DESC, mi.id DESC
     LIMIT $perPage OFFSET $offset",
    [$uid]
);

/* ── CSV Export ── */
if (!empty($_GET['export_csv'])) {
    $allRows = mlmRows(
        "SELECT mi.*,
                r.period_from, r.period_to, r.label AS run_label, r.created_at AS generated_on, r.status AS run_status,
                b.email AS big_leg_email
         FROM mlm_matching_income mi
         JOIN mlm_matching_runs r ON r.id=mi.run_id
         LEFT JOIN mlm_users b ON b.id=mi.big_leg_user_id
         WHERE mi.user_id=? AND r.status IN ('completed','reverted')
         ORDER BY r.period_to DESC",
        [$uid]
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="matching_income_'.date('Ymd').'.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Sl No','Total Business','Big Group User','Big Group Amt','Combined Amt','Matched Amt','Carry Forward Amt','Distributed Amt 3%','From Date','To Date','Generated On','Status']);
    $sl = 1;
    foreach ($allRows as $r) {
        fputcsv($out, [
            $sl++,
            number_format((float)$r->total_business, 2, '.', ''),
            $r->big_leg_email ?? '',
            number_format((float)$r->big_leg_amount, 2, '.', ''),
            number_format((float)$r->combined_amount, 2, '.', ''),
            number_format((float)$r->matched_amount, 2, '.', ''),
            number_format((float)$r->carry_forward, 2, '.', ''),
            number_format((float)$r->bonus_amount, 2, '.', ''),
            $r->period_from,
            $r->period_to,
            $r->generated_on,
            $r->status,
        ]);
    }
    fclose($out);
    exit;
}

include __DIR__.'/_layout.php';
?>

<div class="page-header">
  <div>
    <h1><i class="fa fa-arrows-split-up-and-left" style="color:var(--acc)"></i> Matching Income</h1>
    <p>Binary big-leg / small-leg matching — 3% on balanced volume, with carry forward</p>
  </div>
  <a href="?export_csv=1" class="btn btn-sm" style="background:rgba(52,211,153,.12);color:#34d399;border:1px solid rgba(52,211,153,.25)">
    <i class="fa fa-file-csv"></i> Download CSV
  </a>
</div>

<!-- Summary cards -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(190px,1fr))">
  <div class="stat-card" style="border-color:rgba(167,139,250,.3)">
    <div class="label">Total Earned (Matching)</div>
    <div class="value" style="color:#a78bfa"><?=money($totalEarned)?></div>
    <div class="sub"><?=$totalRuns?> batch run<?=$totalRuns==1?'':'s'?> processed</div>
  </div>
  <div class="stat-card" style="border-color:rgba(108,140,255,.3)">
    <div class="label">Cumulative Matched Volume</div>
    <div class="value" style="color:var(--acc)"><?=money($cumulativeMatched)?></div>
    <div class="sub">Total matched to date (carry base)</div>
  </div>
  <?php if ($bd['eligible']): ?>
  <div class="stat-card" style="border-color:rgba(52,211,153,.3)">
    <div class="label">Current Carry Forward</div>
    <div class="value" style="color:#34d399"><?=money($bd['carry_forward'])?></div>
    <div class="sub">Unmatched excess on big leg</div>
  </div>
  <div class="stat-card" style="border-color:rgba(251,191,36,.3)">
    <div class="label">Pending Next Run</div>
    <div class="value" style="color:#fbbf24"><?=money($bd['potential_bonus'])?></div>
    <div class="sub">Estimated based on current volume</div>
  </div>
  <?php else: ?>
  <div class="stat-card">
    <div class="label">Matching Status</div>
    <div class="value" style="font-size:14px;color:var(--fg2)">Not yet eligible</div>
    <div class="sub"><?=e($bd['reason'] ?? 'Requires direct referrals')?></div>
  </div>
  <?php endif; ?>
</div>

<!-- How it works -->
<?php if ($bd['eligible']): ?>
<div class="card" style="background:rgba(108,140,255,.04);border-color:rgba(108,140,255,.18);margin-bottom:20px">
  <div style="font-size:13px;color:var(--fg2);line-height:1.7">
    <strong style="color:var(--fg)"><i class="fa fa-info-circle" style="color:var(--acc)"></i> Your Current Position</strong><br>
    Total Network Business: <strong style="color:var(--fg)"><?=money($bd['total_business'])?></strong>
    &nbsp;·&nbsp;
    Big Leg: <strong style="color:#a78bfa"><?=money($bd['big_leg_amount'])?></strong>
    &nbsp;·&nbsp;
    Combined (Small Leg): <strong style="color:#34d399"><?=money($bd['combined_amount'])?></strong>
    &nbsp;·&nbsp;
    Matched: <strong style="color:#fbbf24"><?=money($bd['matched_amount'])?></strong>
    &nbsp;·&nbsp;
    New (unpaid): <strong style="color:#f97316"><?=money($bd['new_matched'])?></strong>
  </div>
  <?php if (!empty($bd['branches'])): ?>
  <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
    <?php foreach ($bd['branches'] as $i => $br): ?>
    <div style="background:rgba(255,255,255,.04);border:1px solid var(--bor);border-radius:8px;padding:8px 14px;font-size:12px">
      <?php if ($i === 0): ?><span style="color:#a78bfa;font-size:10px;display:block;margin-bottom:2px">⭐ BIG LEG</span><?php endif; ?>
      <div style="color:var(--fg)"><?=e($br['name'] ?: 'User #'.$br['user_id'])?></div>
      <div style="color:var(--acc);font-weight:700"><?=money($br['vol'])?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- History table -->
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3><i class="fa fa-history"></i> Matching Income History</h3>
    <span style="font-size:12px;color:var(--fg2)"><?=number_format($total)?> record<?=$total==1?'':'s'?></span>
  </div>

  <?php if (empty($rows)): ?>
  <div style="padding:50px;text-align:center;color:var(--fg2)">
    <i class="fa fa-arrows-split-up-and-left" style="font-size:36px;opacity:.2;display:block;margin-bottom:12px"></i>
    No matching income records yet.<br>
    <span style="font-size:12px">Your first batch will appear here once admin runs a matching cycle.</span>
  </div>
  <?php else: ?>
  <div style="overflow-x:auto;-webkit-overflow-scrolling:touch">
  <table style="width:100%;min-width:900px;border-collapse:collapse;font-size:13px">
    <thead>
      <tr style="background:rgba(255,255,255,.03);border-bottom:1px solid var(--bor)">
        <th style="padding:10px 14px;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Sl No</th>
        <th style="padding:10px 14px;text-align:right;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Total Business</th>
        <th style="padding:10px 14px;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Big Group User</th>
        <th style="padding:10px 14px;text-align:right;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Big Group Amt</th>
        <th style="padding:10px 14px;text-align:right;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Combined Amt</th>
        <th style="padding:10px 14px;text-align:right;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Matched Amt</th>
        <th style="padding:10px 14px;text-align:right;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Carry Forward</th>
        <th style="padding:10px 14px;text-align:right;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--acc2,#a78bfa);white-space:nowrap">Distributed Amt <?=round((float)(mlmVal("SELECT setting_value FROM mlm_settings WHERE setting_key='matching_pct'")??0.03)*100,1)?>%</th>
        <th style="padding:10px 14px;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">From / To Date</th>
        <th style="padding:10px 14px;text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.5px;color:var(--fg2);white-space:nowrap">Generated On</th>
      </tr>
    </thead>
    <tbody>
    <?php
    $sl = ($page - 1) * $perPage + 1;
    foreach ($rows as $row):
        $isPaid    = $row->status === 'paid';
        $isReverted = $row->status === 'reverted';
        $bigLegDisplay = $row->big_leg_email
            ? (strlen($row->big_leg_email) > 28
                ? substr($row->big_leg_email, 0, 14).'…'.substr($row->big_leg_email, -10)
                : $row->big_leg_email)
            : '—';
    ?>
    <tr style="border-bottom:1px solid rgba(255,255,255,.04);transition:.15s" onmouseover="this.style.background='rgba(255,255,255,.02)'" onmouseout="this.style.background=''">
      <td style="padding:11px 14px;color:var(--fg3)"><?=$sl++?></td>
      <td style="padding:11px 14px;text-align:right;color:var(--fg);font-weight:600"><?=money((float)$row->total_business)?></td>
      <td style="padding:11px 14px">
        <?php if ($row->big_leg_email): ?>
        <span title="<?=e($row->big_leg_email)?>" style="color:var(--acc);font-size:12px"><?=e($bigLegDisplay)?></span>
        <?php if ($row->big_leg_name && trim($row->big_leg_name)): ?>
        <div style="font-size:11px;color:var(--fg3)"><?=e(trim($row->big_leg_name))?></div>
        <?php endif; ?>
        <?php else: ?>
        <span style="color:var(--fg3)">—</span>
        <?php endif; ?>
      </td>
      <td style="padding:11px 14px;text-align:right;color:#a78bfa;font-weight:600"><?=money((float)$row->big_leg_amount)?></td>
      <td style="padding:11px 14px;text-align:right;color:#34d399;font-weight:600"><?=money((float)$row->combined_amount)?></td>
      <td style="padding:11px 14px;text-align:right;color:#fbbf24;font-weight:600"><?=money((float)$row->matched_amount)?></td>
      <td style="padding:11px 14px;text-align:right;color:var(--fg2)"><?=money((float)$row->carry_forward)?></td>
      <td style="padding:11px 14px;text-align:right">
        <?php if ($isReverted): ?>
        <span style="color:#f87171;text-decoration:line-through"><?=money((float)$row->bonus_amount)?></span>
        <span class="badge badge-danger" style="font-size:10px;margin-left:4px">Reverted</span>
        <?php elseif ($isPaid && (float)$row->bonus_amount > 0): ?>
        <span style="color:#34d399;font-weight:700"><?=money((float)$row->bonus_amount)?></span>
        <?php else: ?>
        <span style="color:var(--fg3)">0.00</span>
        <?php if ((float)$row->bonus_amount <= 0): ?>
        <div style="font-size:10px;color:var(--fg3)">No new matched vol.</div>
        <?php endif; ?>
        <?php endif; ?>
      </td>
      <td style="padding:11px 14px;white-space:nowrap">
        <?php
        $from = $row->period_from;
        $to   = $row->period_to;
        if ($from && $from !== '0000-00-00'):
        ?>
        <span style="font-size:11px;color:var(--fg3)">From</span>
        <span style="color:var(--fg2)"><?=date('d M Y', strtotime($from))?></span><br>
        <?php endif; ?>
        <span style="font-size:11px;color:var(--fg3)">To</span>
        <span style="color:var(--fg)"><?=date('d M Y', strtotime($to))?></span>
      </td>
      <td style="padding:11px 14px;font-size:12px;color:var(--fg2);white-space:nowrap"><?=date('Y-m-d H:i:s', strtotime($row->generated_on))?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <!-- Pagination -->
  <?php if ($pages > 1): ?>
  <div style="padding:14px 18px;border-top:1px solid var(--bor);display:flex;gap:6px;justify-content:center;flex-wrap:wrap">
    <?php for ($i = 1; $i <= $pages; $i++): ?>
    <a href="?p=<?=$i?>" style="padding:5px 11px;border-radius:7px;font-size:13px;border:1px solid <?=$i===$page?'var(--acc)':'var(--bor)'?>;background:<?=$i===$page?'var(--acc-g)':'transparent'?>;color:<?=$i===$page?'var(--acc)':'var(--fg2)'?>;text-decoration:none"><?=$i?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>

  <?php endif; ?>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
