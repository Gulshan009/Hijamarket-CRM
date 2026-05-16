<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Service Investments';
$pageSection = 'service_investments';
$ok = $err = '';

// ── Active service tab ────────────────────────────────────────────────────────
$svcFilter   = $_GET['svc']    ?? 'solar';
$statusFilter= $_GET['st']     ?? 'active';   // active | matured | all
$search      = trim($_GET['q'] ?? '');
$page        = max(1, (int)($_GET['p'] ?? 1));
$perPage     = 30;

$allowedSvcs = ['solar', 'property', 'fixed_deposit'];
if (!in_array($svcFilter, $allowedSvcs)) $svcFilter = 'solar';

// ── POST handlers ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? '';

    // ── Release cashback for a single investment ──────────────────────────────
    if ($action === 'release_one') {
        $txnId      = (int)($_POST['txn_id']      ?? 0);
        $periodFrom = trim($_POST['period_from']   ?? '');
        $periodTo   = trim($_POST['period_to']     ?? '');

        if (!$txnId || !$periodFrom || !$periodTo) {
            $err = 'Investment ID and date range are required.';
        } else {
            $result = CashbackCalculator::releaseForInvestment($txnId, $periodFrom, $periodTo, (int)$admin->id);
            if ($result['ok']) { $ok = $result['msg']; }
            else               { $err = $result['msg']; }
        }

    // ── Revert a specific release ─────────────────────────────────────────────
    } elseif ($action === 'revert_one') {
        $releaseId = (int)($_POST['release_id'] ?? 0);
        $result    = CashbackCalculator::revertRelease($releaseId, (int)$admin->id);
        if ($result['ok']) { $ok = $result['msg']; }
        else               { $err = $result['msg']; }

    // ── Bulk release for a service (full month) ───────────────────────────────
    } elseif ($action === 'release_service') {
        $year  = (int)($_POST['year']  ?? date('Y'));
        $month = (int)($_POST['month'] ?? date('n'));
        $svc   = $_POST['svc_bulk'] ?? $svcFilter;
        if (!in_array($svc, $allowedSvcs)) { $err = 'Invalid service.'; }
        elseif ($year < 2020 || $year > 2099 || $month < 1 || $month > 12) { $err = 'Invalid year/month.'; }
        else {
            $result = CashbackCalculator::releaseForService($svc, $year, $month, (int)$admin->id);
            $svcLabel = ucwords(str_replace('_', ' ', $svc));
            $ok = "Bulk release for $svcLabel ".date('F Y', mktime(0,0,0,$month,1,$year)).": "
                 ."{$result['count']} released, {$result['skipped']} skipped. "
                 ."Total: ".money($result['total'])
                 .($result['level_income'] > 0 ? ' + '.money($result['level_income']).' level income.' : '');
            AuditLogger::log('release_cashback_service','mlm_cashback_releases',null,null,[
                'service'=>$svc,'year'=>$year,'month'=>$month,'count'=>$result['count'],'total'=>$result['total'],
            ]);
        }
    }
}

// ── Build query ───────────────────────────────────────────────────────────────
$conds  = ["t.service_type = ?"];
$params = [$svcFilter];

if ($statusFilter === 'active')  { $conds[] = "t.status IN ('completed','locked')"; }
elseif ($statusFilter === 'matured'){ $conds[] = "t.status = 'matured'"; }
else                             { $conds[] = "t.status IN ('completed','locked','matured')"; }

if ($search) {
    $conds[] = "(CONCAT(u.first_name,' ',u.last_name) LIKE ? OR u.email LIKE ?)";
    $s = "%$search%";
    $params[] = $s; $params[] = $s;
}

$where = implode(' AND ', $conds);
$total = (int)mlmVal(
    "SELECT COUNT(*) FROM mlm_transactions t JOIN mlm_users u ON u.id=t.user_id WHERE $where",
    $params
);
$pages  = max(1, (int)ceil($total / $perPage));
$offset = ($page - 1) * $perPage;

$investments = mlmRows(
    "SELECT t.*,
            CONCAT(u.first_name,' ',u.last_name)  AS full_name,
            u.email,
            u.referral_code,
            p.name                                AS pkg_name,
            p.min_amount                          AS pkg_min,
            p.max_amount                          AS pkg_max,
            fp.months                             AS fd_months,
            fp.roi_pct                            AS fd_roi,
            (SELECT COUNT(*) FROM mlm_cashback_releases cr
              WHERE cr.transaction_id=t.id AND (cr.is_reverted=0 OR cr.is_reverted IS NULL)) AS cb_count,
            (SELECT COALESCE(SUM(cr2.amount),0) FROM mlm_cashback_releases cr2
              WHERE cr2.transaction_id=t.id AND (cr2.is_reverted=0 OR cr2.is_reverted IS NULL)) AS cb_total,
            s.cashback_rate
     FROM mlm_transactions t
     JOIN mlm_users u ON u.id=t.user_id
     JOIN mlm_services s ON s.service_type=t.service_type
     LEFT JOIN mlm_service_packages p ON p.id=t.package_id
     LEFT JOIN mlm_fixed_periods fp ON fp.months=t.period_months AND t.service_type='fixed_deposit'
     WHERE $where
     ORDER BY t.created_at DESC
     LIMIT $perPage OFFSET $offset",
    $params
);

// ── Service summary stats ─────────────────────────────────────────────────────
$stats = [];
foreach ($allowedSvcs as $s) {
    $stats[$s] = [
        'active'   => (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE service_type=? AND status IN ('completed','locked')", [$s]),
        'matured'  => (int)mlmVal("SELECT COUNT(*) FROM mlm_transactions WHERE service_type=? AND status='matured'", [$s]),
        'invested' => (float)mlmVal("SELECT COALESCE(SUM(amount),0) FROM mlm_transactions WHERE service_type=? AND status IN ('completed','locked','matured')", [$s]),
        'paid_cb'  => (float)mlmVal("SELECT COALESCE(SUM(total_cashback_paid),0) FROM mlm_transactions WHERE service_type=? AND status IN ('completed','locked','matured')", [$s]),
    ];
}

// ── Pending estimate for current month ────────────────────────────────────────
$pendingEst = (float)mlmVal(
    "SELECT COALESCE(SUM(t.amount * s.cashback_rate),0)
     FROM mlm_transactions t
     JOIN mlm_services s ON s.service_type=t.service_type
     WHERE t.service_type=? AND t.status IN ('completed','locked')
       AND t.total_cashback_paid < t.amount",
    [$svcFilter]
);

// ── Per-investment cashback history (loaded for the current page) ─────────────
$txnIds = array_map(fn($i) => (int)$i->id, $investments);
$cbHistory = [];
if ($txnIds) {
    $rows = mlmRows(
        "SELECT cr.*, CONCAT(a.first_name,' ',a.last_name) AS admin_name
         FROM mlm_cashback_releases cr
         LEFT JOIN mlm_users a ON a.id=cr.released_by
         WHERE cr.transaction_id IN (".implode(',', $txnIds).")
         ORDER BY cr.created_at DESC",
        []
    );
    foreach ($rows as $r) $cbHistory[(int)$r->transaction_id][] = $r;
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function svcMonthsTotal(object $txn): int {
    if ($txn->service_type === 'fixed_deposit') return max(1, (int)$txn->period_months);
    // solar/property: 100% / 4% per month = 25 months max
    $rate = (float)($txn->cashback_rate ?? 0.04);
    return $rate > 0 ? (int)ceil(1.0 / $rate) : 25;
}
function svcEndDate(object $txn): string {
    if ($txn->maturity_date) return $txn->maturity_date;
    if ($txn->service_type === 'fixed_deposit' && $txn->activated_at && $txn->period_months) {
        return date('Y-m-d', strtotime("+{$txn->period_months} months", strtotime($txn->activated_at)));
    }
    if (in_array($txn->service_type, ['solar','property']) && $txn->activated_at) {
        $rate = (float)($txn->cashback_rate ?? 0.04);
        $months = $rate > 0 ? (int)ceil(1.0 / $rate) : 25;
        return date('Y-m-d', strtotime("+{$months} months", strtotime($txn->activated_at)));
    }
    return '—';
}

include __DIR__.'/_layout.php';
?>
<style>
.svc-tabs{display:flex;gap:6px;margin-bottom:20px;flex-wrap:wrap}
.svc-tab{padding:10px 18px;border-radius:10px;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;transition:.2s;border:1px solid var(--bor);color:var(--fg2)}
.svc-tab:hover{background:var(--glass-hover);color:var(--fg)}
.svc-tab.active{border-color:var(--acc);background:rgba(108,140,255,.12);color:var(--acc)}
.svc-tab .cnt{font-size:11px;background:rgba(255,255,255,.08);padding:1px 6px;border-radius:8px;margin-left:4px}
.inv-table th{white-space:nowrap;font-size:12px;padding:8px 10px}
.inv-table td{font-size:12px;padding:8px 10px;vertical-align:middle}
.inv-table tr:hover td{background:rgba(255,255,255,.02)}
.cb-hist{background:rgba(108,140,255,.04);border-top:1px solid var(--bor)}
.cb-hist td{padding:6px 10px;font-size:11px;color:var(--fg2)}
.progress-bar-wrap{width:80px;background:rgba(255,255,255,.06);border-radius:4px;height:6px;overflow:hidden;display:inline-block;vertical-align:middle;margin-right:4px}
.progress-bar-fill{height:100%;border-radius:4px;background:linear-gradient(90deg,#34d399,#6c8cff)}
.release-form{background:rgba(108,140,255,.05);border:1px solid rgba(108,140,255,.18);border-radius:10px;padding:14px;margin-top:8px}
</style>

<div class="page-header">
  <div>
    <h1><i class="fa fa-briefcase" style="color:var(--acc)"></i> Service Investments</h1>
    <p>Manage investments and cashback for Solar, Property and Fixed Deposit services</p>
  </div>
  <a href="transactions.php" class="btn btn-secondary btn-sm"><i class="fa fa-list"></i> All Transactions</a>
</div>

<?php if($ok):?><div class="alert alert-success"><i class="fa fa-check-circle"></i> <?=e($ok)?></div><?php endif;?>
<?php if($err):?><div class="alert alert-danger"><i class="fa fa-circle-exclamation"></i> <?=e($err)?></div><?php endif;?>

<!-- Summary stats across all services -->
<div class="stat-grid" style="grid-template-columns:repeat(auto-fill,minmax(180px,1fr));margin-bottom:20px">
  <?php
  $svcMeta = ['solar'=>['Solar',       'fa-sun',     '#f59e0b'],
               'property'=>['Property', 'fa-building','#10b981'],
               'fixed_deposit'=>['Fixed Deposit','fa-piggy-bank','#6366f1']];
  foreach($allowedSvcs as $sv): [$sn,$si,$sc] = $svcMeta[$sv]; $st = $stats[$sv]; ?>
  <div class="stat-card" style="border-color:<?=$sc?>33">
    <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
      <i class="fa <?=$si?>" style="color:<?=$sc?>"></i>
      <span style="font-size:12px;font-weight:600;color:<?=$sc?>"><?=$sn?></span>
    </div>
    <div style="font-size:18px;font-weight:700"><?=number_format($st['active'])?> active</div>
    <div style="font-size:11px;color:var(--fg2);margin-top:2px"><?=money($st['invested'])?> invested · <?=money($st['paid_cb'])?> paid out</div>
    <?php if($st['matured']): ?>
    <div style="font-size:11px;color:var(--fg3)"><?=$st['matured']?> matured</div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>

<!-- Service tabs -->
<div class="svc-tabs">
  <?php foreach($allowedSvcs as $sv): [$sn,$si,$sc] = $svcMeta[$sv]; $active = $svcFilter===$sv; ?>
  <a class="svc-tab <?=$active?'active':''?>"
     href="?svc=<?=$sv?>&st=<?=e($statusFilter)?>&q=<?=urlencode($search)?>">
    <i class="fa <?=$si?>" style="color:<?=$sc?>"></i> <?=$sn?>
    <span class="cnt"><?=number_format($stats[$sv]['active'])?></span>
  </a>
  <?php endforeach; ?>
</div>

<!-- Filters + bulk release row -->
<div style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap;align-items:flex-start">
  <!-- Filter form -->
  <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;flex:1">
    <input type="hidden" name="svc" value="<?=e($svcFilter)?>">
    <input type="text" name="q" class="form-control" style="width:200px" placeholder="Name or email…" value="<?=e($search)?>">
    <select name="st" class="form-control" style="width:140px">
      <option value="active"  <?=$statusFilter==='active' ?'selected':''?>>Active only</option>
      <option value="matured" <?=$statusFilter==='matured'?'selected':''?>>Matured only</option>
      <option value="all"     <?=$statusFilter==='all'    ?'selected':''?>>All statuses</option>
    </select>
    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> Search</button>
    <?php if($search):?><a href="?svc=<?=e($svcFilter)?>" class="btn btn-secondary btn-sm">Clear</a><?php endif;?>
  </form>

  <!-- Bulk release form -->
  <form method="POST" onsubmit="return confirm('Release full-month cashback for ALL active <?=ucwords(str_replace('_',' ',$svcFilter))?> investments for this month?')">
    <?=csrf_field()?>
    <input type="hidden" name="action"   value="release_service">
    <input type="hidden" name="svc_bulk" value="<?=e($svcFilter)?>">
    <div style="display:flex;gap:6px;align-items:center">
      <select name="month" class="form-control" style="width:110px">
        <?php for($m=1;$m<=12;$m++): ?>
        <option value="<?=$m?>" <?=(int)date('n')===$m?'selected':''?>><?=date('F',mktime(0,0,0,$m,1))?></option>
        <?php endfor; ?>
      </select>
      <input type="number" name="year" value="<?=date('Y')?>" class="form-control" style="width:80px" min="2020" max="2099">
      <button type="submit" class="btn btn-success btn-sm">
        <i class="fa fa-play"></i> Bulk Release <span style="font-size:11px;opacity:.8">(~<?=money($pendingEst)?>/mo)</span>
      </button>
    </div>
  </form>
</div>

<!-- Investment table -->
<div class="tbl-wrap">
  <div class="tbl-head">
    <h3><i class="fa <?=$svcMeta[$svcFilter][1]?>"></i> <?=ucwords(str_replace('_',' ',$svcFilter))?> Investments
      <span class="badge badge-secondary" style="margin-left:6px"><?=number_format($total)?></span>
    </h3>
  </div>

  <?php if(empty($investments)): ?>
  <div style="padding:40px;text-align:center;color:var(--fg2)">
    <i class="fa fa-inbox" style="font-size:32px;opacity:.3;display:block;margin-bottom:8px"></i>
    No investments found.
  </div>
  <?php else: ?>
  <div class="tbl-wrap-inner">
  <table class="inv-table" style="width:100%">
    <thead>
      <tr style="background:rgba(255,255,255,.03)">
        <th>#</th>
        <th>User</th>
        <th>Amount</th>
        <th>Package</th>
        <th>Invested On</th>
        <th>Activated</th>
        <th>End Date</th>
        <th>Cashback Progress</th>
        <th>Received / Remaining</th>
        <th>Status</th>
        <th style="min-width:160px">Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach($investments as $inv):
      $cbCount    = (int)$inv->cb_count;
      $cbTotal    = (float)$inv->cb_total;
      $cbPct      = $inv->amount > 0 ? min(100, round($cbTotal / (float)$inv->amount * 100, 1)) : 0;
      $remaining  = max(0.0, (float)$inv->amount - $cbTotal);
      $monthlyAmt = (float)$inv->amount * (float)$inv->cashback_rate;
      $cbRemCount = $monthlyAmt > 0 ? (int)ceil($remaining / $monthlyAmt) : 0;
      if ($svcFilter === 'fixed_deposit' && $inv->period_months) {
          $cbRemCount = max(0, (int)$inv->period_months - $cbCount);
      }
      $endDate  = svcEndDate($inv);
      $statusBadge = match($inv->status) {
          'completed' => ['badge-success','Active'],
          'locked'    => ['badge-warning','Locked'],
          'matured'   => ['badge-secondary','Matured'],
          default     => ['badge-secondary', ucfirst($inv->status)]
      };
      $histRows = $cbHistory[(int)$inv->id] ?? [];
    ?>
    <tr id="row-<?=$inv->id?>">
      <td style="color:var(--fg3)"><?=$inv->id?></td>
      <td>
        <div style="font-weight:600;font-size:13px"><?=e($inv->full_name)?></div>
        <div style="color:var(--fg2);font-size:11px"><?=e($inv->email)?></div>
        <div style="color:var(--fg3);font-size:11px"><code><?=e($inv->referral_code)?></code></div>
      </td>
      <td><strong style="font-size:14px"><?=money((float)$inv->amount)?></strong></td>
      <td>
        <?php if($inv->pkg_name): ?>
          <span class="badge badge-secondary"><?=e($inv->pkg_name)?></span>
        <?php elseif($svcFilter==='fixed_deposit' && $inv->period_months): ?>
          <span class="badge badge-info"><?=$inv->period_months?>mo · <?=number_format((float)$inv->roi_pct,0)?>% ROI</span>
        <?php else: ?>
          <span style="color:var(--fg3)">—</span>
        <?php endif; ?>
      </td>
      <td style="color:var(--fg2)"><?=date('d M Y', strtotime($inv->created_at))?></td>
      <td style="color:var(--fg2)">
        <?php if($inv->activated_at): ?>
          <?=date('d M Y', strtotime($inv->activated_at))?>
        <?php else: ?>
          <span style="color:var(--fg3)">Pending</span>
        <?php endif; ?>
      </td>
      <td style="color:var(--fg2)">
        <?php if($endDate !== '—'): ?>
          <?=date('d M Y', strtotime($endDate))?>
          <?php if($endDate < date('Y-m-d') && $inv->status !== 'matured'): ?>
            <span class="badge badge-danger" style="font-size:10px">Overdue</span>
          <?php endif; ?>
        <?php else: ?><span style="color:var(--fg3)">—</span><?php endif; ?>
      </td>
      <td>
        <div style="display:flex;align-items:center;gap:6px">
          <span class="progress-bar-wrap">
            <span class="progress-bar-fill" style="width:<?=$cbPct?>%"></span>
          </span>
          <span style="font-size:11px;color:var(--fg2)"><?=$cbPct?>%</span>
        </div>
        <div style="font-size:11px;color:var(--fg3);margin-top:2px"><?=money($cbTotal)?> of <?=money((float)$inv->amount)?></div>
      </td>
      <td>
        <div style="color:#34d399;font-weight:600"><?=$cbCount?> received</div>
        <?php if($inv->status !== 'matured'): ?>
        <div style="font-size:11px;color:var(--fg2)">~<?=$cbRemCount?> remaining</div>
        <div style="font-size:11px;color:var(--fg3)"><?=money($remaining)?> left</div>
        <?php else: ?>
        <div style="font-size:11px;color:var(--fg3)">Completed</div>
        <?php endif; ?>
      </td>
      <td><span class="badge <?=$statusBadge[0]?>"><?=$statusBadge[1]?></span></td>
      <td>
        <?php if($inv->status !== 'matured'): ?>
        <button class="btn btn-primary btn-sm" style="width:100%;justify-content:center;margin-bottom:4px"
                onclick="toggleRelease(<?=$inv->id?>)">
          <i class="fa fa-play-circle"></i> Release Cashback
        </button>
        <?php endif; ?>
        <?php if(!empty($histRows)): ?>
        <button class="btn btn-sm btn-secondary" style="width:100%;justify-content:center"
                onclick="toggleHistory(<?=$inv->id?>)">
          <i class="fa fa-history"></i> History (<?=count($histRows)?>)
        </button>
        <?php endif; ?>
      </td>
    </tr>

    <!-- Release cashback form (hidden by default) -->
    <?php if($inv->status !== 'matured'): ?>
    <tr id="release-<?=$inv->id?>" style="display:none">
      <td colspan="11" style="padding:0 16px 12px">
        <div class="release-form">
          <div style="font-weight:600;font-size:13px;margin-bottom:12px;color:var(--acc)">
            <i class="fa fa-play-circle"></i> Release Cashback — <?=e($inv->full_name)?> · <?=money((float)$inv->amount)?>
          </div>

          <!-- Pro-rated info for this investment -->
          <?php
            $rate     = (float)$inv->cashback_rate;
            $monthly  = round((float)$inv->amount * $rate, 2);
            $dayRate  = round($monthly / 30, 4);
          ?>
          <div style="background:rgba(245,158,11,.07);border:1px solid rgba(245,158,11,.2);border-radius:8px;padding:10px 14px;margin-bottom:12px;font-size:12px;color:var(--fg2)">
            <i class="fa fa-info-circle" style="color:#f59e0b"></i>
            Standard month = <?=money($monthly)?>/mo (<?=pct($rate*100,1)?> of <?=money((float)$inv->amount)?>).
            Pro-rated: <?=money($dayRate)?>/day (period_from → period_to = days difference).
            <?php if($svcFilter==='fixed_deposit' && $inv->period_months): ?>
              FD: <?=$inv->period_months?>-month plan · monthly installment = <?=money(round((float)$inv->amount * (float)$inv->roi_pct / 100 / (int)$inv->period_months, 2))?>.
            <?php endif; ?>
            Cap remaining: <strong style="color:#34d399"><?=money($remaining)?></strong>
          </div>

          <form method="POST">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="release_one">
            <input type="hidden" name="txn_id" value="<?=$inv->id?>">
            <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end">
              <div>
                <label style="font-size:11px;color:var(--fg2);margin-bottom:4px;display:block">Period From <span style="color:#ef4444">*</span></label>
                <input type="date" name="period_from" class="form-control"
                       value="<?=date('Y-m-01')?>"
                       onchange="calcPreview(<?=$inv->id?>,<?=json_encode((float)$inv->amount)?>,<?=json_encode((float)$inv->cashback_rate)?>,<?=json_encode($svcFilter)?>,<?=json_encode((float)($inv->roi_pct??0))?>,<?=json_encode((int)($inv->period_months??0))?>)"
                       required>
              </div>
              <div>
                <label style="font-size:11px;color:var(--fg2);margin-bottom:4px;display:block">Period To <span style="color:#ef4444">*</span></label>
                <input type="date" name="period_to" class="form-control"
                       value="<?=date('Y-m-t')?>"
                       onchange="calcPreview(<?=$inv->id?>,<?=json_encode((float)$inv->amount)?>,<?=json_encode((float)$inv->cashback_rate)?>,<?=json_encode($svcFilter)?>,<?=json_encode((float)($inv->roi_pct??0))?>,<?=json_encode((int)($inv->period_months??0))?>)"
                       required>
              </div>
              <div>
                <button type="submit" class="btn btn-success"
                        onclick="return confirm('Release cashback for this investment?')">
                  <i class="fa fa-paper-plane"></i> Confirm Release
                </button>
              </div>
            </div>
            <div id="preview-<?=$inv->id?>" style="margin-top:8px;font-size:12px;color:var(--fg2)"></div>
          </form>

          <!-- Quick presets -->
          <div style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;font-size:11px">
            <span style="color:var(--fg3);align-self:center">Quick set:</span>
            <?php
            $thisMonth = (int)date('n'); $thisYear = (int)date('Y');
            $prevMonth = $thisMonth === 1 ? 12 : $thisMonth-1;
            $prevYear  = $thisMonth === 1 ? $thisYear-1 : $thisYear;
            $months = [
              'This Month' => [date('Y-m-01'), date('Y-m-t')],
              'Last Month' => [date("$prevYear-".str_pad($prevMonth,2,'0',STR_PAD_LEFT).'-01'),
                               date("$prevYear-".str_pad($prevMonth,2,'0',STR_PAD_LEFT).'-t')],
            ];
            foreach($months as $lbl=>$range): ?>
            <button type="button" class="btn btn-secondary btn-sm"
                    onclick="setDateRange(<?=$inv->id?>, '<?=$range[0]?>', '<?=$range[1]?>')">
              <?=$lbl?>
            </button>
            <?php endforeach; ?>
          </div>
        </div>
      </td>
    </tr>
    <?php endif; ?>

    <!-- Cashback history (hidden by default) -->
    <?php if(!empty($histRows)): ?>
    <tr id="hist-<?=$inv->id?>" style="display:none">
      <td colspan="11" class="cb-hist">
        <div style="padding:10px 14px">
          <div style="font-weight:600;font-size:12px;margin-bottom:8px;color:var(--fg2)">
            <i class="fa fa-history"></i> Cashback History for this investment
          </div>
          <table style="width:100%;font-size:11px">
            <thead>
              <tr style="color:var(--fg3)">
                <th style="padding:4px 8px;text-align:left">#</th>
                <th style="padding:4px 8px;text-align:left">Period</th>
                <th style="padding:4px 8px;text-align:left">Amount</th>
                <th style="padding:4px 8px;text-align:left">Month</th>
                <th style="padding:4px 8px;text-align:left">Released</th>
                <th style="padding:4px 8px;text-align:left">Status</th>
                <th style="padding:4px 8px;text-align:left">Action</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach($histRows as $cb): ?>
            <tr style="border-top:1px solid rgba(255,255,255,.03)">
              <td style="padding:4px 8px;color:var(--fg3)">#<?=$cb->id?></td>
              <td style="padding:4px 8px">
                <?php if($cb->period_from && $cb->period_to): ?>
                  <?=date('d M Y',strtotime($cb->period_from))?> → <?=date('d M Y',strtotime($cb->period_to))?>
                  <?php $days = (new DateTime($cb->period_from))->diff(new DateTime($cb->period_to))->days; ?>
                  <span style="color:var(--fg3)">(<?=$days?> days)</span>
                <?php else: ?>
                  <span style="color:var(--fg3)">Full month</span>
                <?php endif; ?>
              </td>
              <td style="padding:4px 8px;color:#34d399;font-weight:600"><?=money((float)$cb->amount)?></td>
              <td style="padding:4px 8px;color:var(--fg2)"><?=date('M Y',mktime(0,0,0,(int)$cb->release_month,1,(int)$cb->release_year))?></td>
              <td style="padding:4px 8px;color:var(--fg2)"><?=date('d M Y',strtotime($cb->created_at))?></td>
              <td style="padding:4px 8px">
                <?php if($cb->is_reverted): ?>
                  <span class="badge badge-danger">Reverted</span>
                <?php else: ?>
                  <span class="badge badge-success">Released</span>
                <?php endif; ?>
              </td>
              <td style="padding:4px 8px">
                <?php if(!$cb->is_reverted): ?>
                <form method="POST" style="display:inline" onsubmit="return confirm('Revert this cashback release? Wallet will be deducted.')">
                  <?=csrf_field()?>
                  <input type="hidden" name="action"     value="revert_one">
                  <input type="hidden" name="release_id" value="<?=$cb->id?>">
                  <button class="btn btn-danger btn-sm" style="padding:3px 8px;font-size:11px">
                    <i class="fa fa-rotate-left"></i> Revert
                  </button>
                </form>
                <?php else: ?>
                  <span style="font-size:11px;color:var(--fg3)">reverted <?=date('d M',strtotime($cb->reverted_at??$cb->created_at))?></span>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </td>
    </tr>
    <?php endif; ?>

    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <?php endif; ?>

  <!-- Pagination -->
  <?php if($pages > 1): ?>
  <div style="padding:14px 16px;display:flex;gap:6px;flex-wrap:wrap">
    <?php for($pg=max(1,$page-3);$pg<=min($pages,$page+3);$pg++): ?>
    <a href="?svc=<?=e($svcFilter)?>&st=<?=e($statusFilter)?>&q=<?=urlencode($search)?>&p=<?=$pg?>"
       style="padding:5px 12px;border-radius:7px;font-size:12px;text-decoration:none;
              <?=$pg===$page?'background:var(--acc);color:#fff;font-weight:600':'background:rgba(255,255,255,.05);color:var(--fg2);border:1px solid var(--bor)'?>">
      <?=$pg?>
    </a>
    <?php endfor; ?>
    <span style="align-self:center;font-size:12px;color:var(--fg3)">of <?=$pages?> pages</span>
  </div>
  <?php endif; ?>
</div><!-- /tbl-wrap -->

<script>
function toggleRelease(id) {
    var r = document.getElementById('release-'+id);
    var h = document.getElementById('hist-'+id);
    if (h) h.style.display = 'none';
    r.style.display = r.style.display === 'none' ? 'table-row' : 'none';
}
function toggleHistory(id) {
    var h = document.getElementById('hist-'+id);
    var r = document.getElementById('release-'+id);
    if (r) r.style.display = 'none';
    h.style.display = h.style.display === 'none' ? 'table-row' : 'none';
}
function setDateRange(id, from, to) {
    var row = document.getElementById('release-'+id);
    if (!row) return;
    row.querySelector('[name="period_from"]').value = from;
    row.querySelector('[name="period_to"]').value   = to;
    var inp = row.querySelector('[name="period_from"]');
    inp.dispatchEvent(new Event('change'));
}
function calcPreview(id, amount, rate, svc, roiPct, periodMonths) {
    var row  = document.getElementById('release-'+id);
    if (!row) return;
    var from = row.querySelector('[name="period_from"]').value;
    var to   = row.querySelector('[name="period_to"]').value;
    var prev = document.getElementById('preview-'+id);
    if (!from || !to || !prev) return;

    var d1 = new Date(from), d2 = new Date(to);
    if (d2 <= d1) { prev.innerHTML = '<span style="color:#f87171">Period end must be after start.</span>'; return; }

    var days = Math.round((d2 - d1) / 86400000); // non-inclusive
    if (days <= 0) { prev.textContent = ''; return; }

    // days in the "from" month
    var daysInMonth = new Date(d1.getFullYear(), d1.getMonth()+1, 0).getDate();
    var est = 0;
    if (svc === 'fixed_deposit') {
        if (!periodMonths) { prev.textContent = 'Cannot estimate — no period set.'; return; }
        var monthlyROI = roiPct / periodMonths;
        var dailyRate  = (monthlyROI / 100) / daysInMonth;
        est = amount * dailyRate * days;
    } else {
        var dailyRate = rate / daysInMonth;
        est = amount * dailyRate * days;
    }
    est = Math.round(est * 100) / 100;
    prev.innerHTML = '<span style="color:#34d399;font-weight:600">Estimated cashback: $'
        + est.toFixed(2) + '</span>'
        + ' for <strong>' + days + '</strong> days'
        + ' <span style="color:var(--fg3)">(' + from + ' → ' + to + ')</span>';
}
</script>

<?php include __DIR__.'/_layout_end.php'; ?>
