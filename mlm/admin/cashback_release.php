<?php
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$pageTitle   = 'Cashback Release';
$pageSection = 'cashback_release';
$ok = $err = '';
$releasedPeriod = null; // Track just-released period for auto-expand

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $action = $_POST['action'] ?? 'release';

    // ── Revert single release ─────────────────────────────────────────────────
    if ($action === 'revert_release') {
        $releaseId = (int)($_POST['release_id'] ?? 0);
        $result    = CashbackCalculator::revertRelease($releaseId, (int)$admin->id);
        if ($result['ok']) { $ok = $result['msg']; }
        else               { $err = $result['msg']; }

    // ── Release monthly cashback ──────────────────────────────────────────────
    } else {
        $year  = (int)($_POST['year']  ?? date('Y'));
        $month = (int)($_POST['month'] ?? date('n'));
        if ($year >= 2020 && $year <= 2099 && $month >= 1 && $month <= 12) {
            $already = mlmVal(
                "SELECT COUNT(*) FROM mlm_cashback_releases
                 WHERE release_year=? AND release_month=? AND (is_reverted=0 OR is_reverted IS NULL)",
                [$year, $month]
            );
            if ($already > 0) {
                $err = "Cashback for {$year}-{$month} has already been released. Revert individual records below if needed.";
            } else {
                try {
                    $result = CashbackCalculator::releaseMonthly($year, $month, $admin->id);
                    $ok = 'Released cashback for '.date('F Y', mktime(0,0,0,$month,1,$year)).'. '
                         .$result['count'].' investments processed, '
                         .money($result['total']).' to investors'
                         .($result['level_income'] > 0 ? ' + '.money($result['level_income']).' in upline level income' : '').'. ';
                    $releasedPeriod = $year.'-'.str_pad($month,2,'0',STR_PAD_LEFT);
                    AuditLogger::log('release_cashback','mlm_cashback_releases',null,null,
                        ['year'=>$year,'month'=>$month,'total'=>$result['total'],'level_income'=>$result['level_income']]);
                } catch (Exception $_re) {
                    $err = 'Release failed: '.$_re->getMessage().' &mdash; <a href="'.MLM_BASE_URL.'/run_db_fix.php" target="_blank">run DB migrations</a> if columns are missing.';
                }
            }
        } else { $err = 'Invalid year or month.'; }
    }
}

// ── Migration guard: check required columns exist ────────────────────────────
$_missingCols = [];
try {
    mlmVal("SELECT is_reverted FROM mlm_cashback_releases LIMIT 1");
} catch (Exception $_e) { $_missingCols[] = 'mlm_cashback_releases.is_reverted'; }
try {
    mlmVal("SELECT cashback_id FROM mlm_commissions LIMIT 1");
} catch (Exception $_e) { $_missingCols[] = 'mlm_commissions.cashback_id'; }

// Pending estimate
$pendingTotal = CashbackCalculator::getPendingTotal();

// Release history — level income only summed if cashback_id column exists
$levelSubquery = empty($_missingCols)
    ? "COALESCE((SELECT SUM(c.amount) FROM mlm_commissions c WHERE c.cashback_id=cr.id AND c.type='level'),0)"
    : "0";
try {
    $history = mlmRows("
        SELECT cr.*,
               CONCAT(u.first_name,' ',u.last_name) AS full_name,
               u.email,
               {$levelSubquery} AS level_income_total
        FROM mlm_cashback_releases cr
        LEFT JOIN mlm_users u ON u.id = cr.user_id
        ORDER BY cr.release_year DESC, cr.release_month DESC, cr.id DESC
        LIMIT 500
    ");
} catch (Exception $_he) {
    $history = [];
    $err = $err ?: 'History query failed: '.$_he->getMessage().' — run DB migrations first.';
}

// Group by year-month period
$periods = [];
$histDetail = [];
foreach ($history as $h) {
    $key = $h->release_year.'-'.str_pad($h->release_month,2,'0',STR_PAD_LEFT);
    if (!isset($periods[$key])) $periods[$key] = ['total'=>0,'level'=>0,'count'=>0,'reverted'=>0];
    $periods[$key]['total']   += (float)$h->amount;
    $periods[$key]['level']   += (float)$h->level_income_total;
    $periods[$key]['count']   += 1;
    $periods[$key]['reverted']+= $h->is_reverted ? 1 : 0;
    $histDetail[$key][] = $h;
}

// (preview data now loaded via AJAX in ajax_cashback_preview.php)

include __DIR__.'/_layout.php';
?>
<div class="page-header">
  <div><h1>Cashback Release</h1><p>Release monthly cashback and manage upline level income</p></div>
</div>
<?php if($ok):?><div class="alert alert-success"><?=e($ok)?></div><?php endif; ?>
<?php if($err):?><div class="alert alert-danger"><?=$err?></div><?php endif; ?>

<?php if (!empty($_missingCols)): ?>
<div style="padding:16px 20px;background:rgba(239,68,68,.1);border:1px solid rgba(239,68,68,.3);border-radius:10px;margin-bottom:20px">
  <strong style="color:#f87171"><i class="fa fa-triangle-exclamation"></i> Database migration required</strong><br>
  <span style="font-size:13px;color:var(--fg2)">Missing columns: <code><?=implode(', ', $_missingCols)?></code></span><br>
  <a href="<?=MLM_BASE_URL?>/run_db_fix.php" target="_blank"
     style="display:inline-block;margin-top:8px;padding:6px 16px;background:#ef4444;color:#fff;border-radius:6px;font-size:13px;text-decoration:none">
    <i class="fa fa-wrench"></i> Run DB Migrations Now
  </a>
  <span style="font-size:12px;color:var(--fg3);margin-left:8px">(opens in new tab — refresh this page after)</span>
</div>
<?php endif; ?>

<!-- Info banner: how level income works -->
<div style="padding:12px 16px;background:rgba(99,102,241,.07);border:1px solid rgba(99,102,241,.2);border-radius:10px;margin-bottom:20px;font-size:13px;color:var(--fg2)">
  <i class="fa fa-circle-info" style="color:var(--acc)"></i>
  <strong style="color:var(--fg)">Level Income on Cashback:</strong>
  When cashback is released to an investor, all upline referrers automatically receive level income
  (L1 direct: <strong>10%</strong> of cashback, L2: <strong>8%</strong>, etc. per your income rate settings).
  Reverting a cashback release also reverses all upline level income from that release.
</div>

<div style="display:grid;grid-template-columns:320px 1fr;gap:20px;align-items:start">

  <!-- Release Panel -->
  <div class="card">
    <h3 style="font-size:14px;font-weight:600;margin-bottom:16px"><i class="fa fa-play-circle" style="color:var(--green)"></i> Release Cashback</h3>
    <div style="background:rgba(34,197,94,.07);border:1px solid rgba(34,197,94,.2);border-radius:10px;padding:14px;margin-bottom:16px;text-align:center">
      <div style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Estimated This Month</div>
      <div style="font-size:28px;font-weight:700;color:var(--green)"><?=money($pendingTotal)?></div>
      <div style="font-size:11px;color:var(--fg2)">investor cashback + upline level income additional on top</div>
    </div>
    <form method="POST" id="releaseForm">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="release">
      <div class="form-group">
        <label>Year</label>
        <input type="number" name="year" class="form-control" value="<?=date('Y')?>" min="2020" max="2099">
      </div>
      <div class="form-group">
        <label>Month</label>
        <select name="month" class="form-control">
          <?php for($m=1;$m<=12;$m++): ?>
          <option value="<?=$m?>" <?=(int)date('n')===$m?'selected':''?>><?=date('F', mktime(0,0,0,$m,1))?></option>
          <?php endfor; ?>
        </select>
      </div>
      <button type="button" class="btn btn-primary" style="width:100%;justify-content:center"
              onclick="openCashbackConfirm()">
        <i class="fa fa-play"></i> Release Cashback
      </button>
    </form>
    <div style="margin-top:14px;padding:10px;background:rgba(255,193,7,.07);border-radius:8px;font-size:12px;color:var(--fg2)">
      <i class="fa fa-info-circle"></i>
      Cashback is capped at 100% of original investment.
      Upline level income is distributed automatically on release.
      Use the <strong>Revert</strong> button to undo any individual release.
    </div>
  </div>

  <!-- History -->
  <div>
    <div class="tbl-wrap">
      <div class="tbl-head"><h3>Release History</h3></div>
      <?php if (empty($periods)): ?>
      <p style="padding:24px;color:var(--fg2);text-align:center">No cashback releases yet.</p>
      <?php else: ?>
      <?php foreach ($periods as $period => $pdata): ?>
      <?php [$yr,$mo] = explode('-',$period); $label = date('F Y', mktime(0,0,0,(int)$mo,1,(int)$yr)); ?>
      <div style="border-bottom:1px solid var(--bor)">
        <!-- Period header -->
        <div style="display:flex;justify-content:space-between;align-items:center;padding:10px 16px;
                    cursor:pointer;background:rgba(108,140,255,.04)"
             onclick="togglePeriod('p<?=$period?>')">
          <div style="font-weight:600"><?=$label?></div>
          <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <span class="badge badge-success"><?=money($pdata['total'])?> cashback</span>
            <?php if($pdata['level'] > 0):?>
            <span class="badge badge-primary"><?=money($pdata['level'])?> level income</span>
            <?php endif;?>
            <span class="badge badge-secondary"><?=$pdata['count']?> recipients</span>
            <?php if($pdata['reverted'] > 0):?>
            <span class="badge badge-danger"><?=$pdata['reverted']?> reverted</span>
            <?php endif;?>
            <i class="fa fa-chevron-down" style="color:var(--fg2);font-size:11px"></i>
          </div>
        </div>
        <!-- Per-user details -->
        <div id="p<?=$period?>" style="display:none;padding:0 4px 4px">
          <table>
            <thead>
              <tr>
                <th>User</th>
                <th>Cashback</th>
                <th>Level Income Paid</th>
                <th>Investment</th>
                <th>Status</th>
                <th>Released</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($histDetail[$period] as $h): ?>
            <tr style="<?=$h->is_reverted?'opacity:.5;text-decoration:line-through':''?>">
              <td>
                <a href="user_view.php?id=<?=(int)$h->user_id?>" style="color:var(--acc)"><?=e($h->full_name)?></a>
                <br><small style="color:var(--fg2)"><?=e($h->email)?></small>
              </td>
              <td style="color:var(--green);font-weight:600"><?=money((float)$h->amount)?></td>
              <td style="color:#a78bfa;font-size:12px">
                <?=(float)$h->level_income_total > 0 ? money((float)$h->level_income_total).' distributed' : '<span style="color:var(--fg3)">—</span>'?>
              </td>
              <td><a href="transactions.php?q=<?=(int)$h->transaction_id?>" style="color:var(--acc);font-size:12px">#<?=(int)$h->transaction_id?></a></td>
              <td>
                <?php if($h->is_reverted): ?>
                  <span class="badge badge-danger">Reverted</span>
                  <?php if($h->reverted_at):?><br><small style="color:var(--fg2)"><?=ago($h->reverted_at)?></small><?php endif;?>
                <?php else: ?>
                  <span class="badge badge-success">Released</span>
                <?php endif; ?>
              </td>
              <td style="font-size:12px;white-space:nowrap"><?=ago($h->created_at)?></td>
              <td>
                <?php if(!$h->is_reverted): ?>
                <form method="POST" style="display:inline"
                      onsubmit="return confirm('Revert this cashback release of <?=money((float)$h->amount)?> for <?=e(addslashes($h->full_name))?>?\nThis will also reverse all upline level income from this release.')">
                  <?=csrf_field()?>
                  <input type="hidden" name="action" value="revert_release">
                  <input type="hidden" name="release_id" value="<?=(int)$h->id?>">
                  <button type="submit" class="btn btn-danger btn-sm"><i class="fa fa-rotate-left"></i> Revert</button>
                </form>
                <?php else: ?>
                <span style="color:var(--fg3);font-size:12px">—</span>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
<script>
function togglePeriod(id) {
  var el = document.getElementById(id);
  el.style.display = el.style.display === 'none' ? 'block' : 'none';
}
<?php if ($releasedPeriod): ?>
document.addEventListener('DOMContentLoaded', function() {
  var el = document.getElementById('p<?=e($releasedPeriod)?>');
  if (el) { el.style.display = 'block'; el.scrollIntoView({behavior:'smooth',block:'start'}); }
});
<?php endif; ?>

/* ── Cashback Preview + Confirm ─────────────────────────────── */
function openCashbackConfirm() {
  var form   = document.getElementById('releaseForm');
  var year   = form.querySelector('[name=year]').value;
  var monthEl= form.querySelector('[name=month]');
  var month  = monthEl.value;
  var monthName = monthEl.options[monthEl.selectedIndex].text;

  var modal = document.getElementById('cashbackConfirmModal');
  modal.style.display = 'flex';
  document.getElementById('cbConfirmPeriod').textContent = monthName + ' ' + year;
  document.getElementById('cbPreviewBody').innerHTML = '';
  document.getElementById('cbPreviewLoading').style.display = 'block';
  document.getElementById('cbPreviewError').style.display = 'none';
  document.getElementById('cbPreviewTable').style.display = 'none';
  document.getElementById('cbPreviewSummary').style.display = 'none';
  document.getElementById('cbConfirmBtn').disabled = true;

  fetch('ajax_cashback_preview.php?year=' + year + '&month=' + month)
    .then(function(r){ return r.json(); })
    .then(function(data){
      document.getElementById('cbPreviewLoading').style.display = 'none';
      if (data.error) {
        document.getElementById('cbPreviewError').style.display = 'block';
        document.getElementById('cbPreviewError').textContent = data.error;
        return;
      }
      if (!data.items || data.items.length === 0) {
        document.getElementById('cbPreviewError').style.display = 'block';
        document.getElementById('cbPreviewError').textContent = 'No eligible investments found for this period.';
        return;
      }
      // Summary
      document.getElementById('cbPreviewSummary').style.display = 'block';
      document.getElementById('cbSummaryTotal').textContent = '$' + parseFloat(data.total).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
      document.getElementById('cbSummaryCount').textContent = data.count + ' investment(s)';

      // Table body
      var tbody = document.getElementById('cbPreviewBody');
      var html = '';
      data.items.forEach(function(it){
        var statusBadge = it.will_mature
          ? '<span class="badge badge-warning" style="font-size:10px">Will Mature 100%</span>'
          : '<span class="badge badge-success" style="font-size:10px">Active</span>';
        html += '<tr>'
          + '<td style="white-space:nowrap"><a href="user_view.php?id='+it.user_id+'" style="color:var(--acc)">'+esc(it.user_name)+'</a>'
          + '<br><small style="color:var(--fg2)">'+esc(it.user_email)+'</small></td>'
          + '<td><span class="badge badge-info" style="font-size:10px">'+esc(it.service_type.replace(/_/g,' '))+'</span></td>'
          + '<td>'+esc(it.pkg_name || '—')+'</td>'
          + '<td style="text-align:right;font-weight:600">$'+parseFloat(it.invested).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})+'</td>'
          + '<td style="text-align:right;font-size:12px">'+parseFloat(it.paid_pct).toFixed(1)+'%</td>'
          + '<td style="text-align:right;font-weight:700;color:var(--green)">$'+parseFloat(it.cashback_now).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2})+'</td>'
          + '<td style="text-align:right;font-size:12px">'+parseFloat(it.after_pct).toFixed(1)+'%</td>'
          + '<td style="text-align:center">'+statusBadge+'</td>'
          + '</tr>';
      });
      tbody.innerHTML = html;
      document.getElementById('cbPreviewTable').style.display = 'block';
      document.getElementById('cbConfirmBtn').disabled = false;
    })
    .catch(function(err){
      document.getElementById('cbPreviewLoading').style.display = 'none';
      document.getElementById('cbPreviewError').style.display = 'block';
      document.getElementById('cbPreviewError').textContent = 'Request failed: ' + err.message;
    });
}
function esc(s) { var d=document.createElement('div'); d.textContent=s; return d.innerHTML; }
function closeCbModal() { document.getElementById('cashbackConfirmModal').style.display = 'none'; }
function confirmCashbackRelease() { closeCbModal(); document.getElementById('releaseForm').submit(); }
document.getElementById('cashbackConfirmModal')?.addEventListener('click', function(e){ if(e.target===this) closeCbModal(); });
</script>

<!-- Cashback Preview + Confirm Modal -->
<div id="cashbackConfirmModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.65);z-index:9999;align-items:center;justify-content:center;padding:20px">
  <div class="card" style="width:960px;max-width:96vw;max-height:90vh;display:flex;flex-direction:column;overflow:hidden">
    <h3 style="font-size:16px;font-weight:700;margin-bottom:4px"><i class="fa fa-play-circle" style="color:var(--green)"></i> Cashback Release Preview</h3>
    <p style="font-size:13px;color:var(--fg2);margin-bottom:12px">Period: <strong id="cbConfirmPeriod"></strong> &mdash; Review all eligible investments below before confirming.</p>

    <!-- Loading -->
    <div id="cbPreviewLoading" style="display:none;text-align:center;padding:40px 0">
      <i class="fa fa-spinner fa-spin" style="font-size:28px;color:var(--acc)"></i>
      <div style="margin-top:12px;color:var(--fg2);font-size:13px">Loading preview&hellip;</div>
    </div>
    <!-- Error -->
    <div id="cbPreviewError" style="display:none;padding:20px;background:rgba(239,68,68,.08);border:1px solid rgba(239,68,68,.2);border-radius:8px;color:#f87171;font-size:13px;text-align:center"></div>
    <!-- Summary bar -->
    <div id="cbPreviewSummary" style="display:none;background:rgba(34,197,94,.07);border:1px solid rgba(34,197,94,.2);border-radius:10px;padding:12px 16px;margin-bottom:12px;display:none">
      <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px">
        <div>
          <span style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Total Cashback</span>
          <div style="font-size:22px;font-weight:700;color:var(--green)" id="cbSummaryTotal"></div>
        </div>
        <div style="text-align:right">
          <span style="font-size:11px;color:var(--fg2);text-transform:uppercase;letter-spacing:.5px">Investments</span>
          <div style="font-size:16px;font-weight:600;color:var(--fg)" id="cbSummaryCount"></div>
        </div>
        <div style="font-size:11px;color:var(--fg2)">+ upline level income will be distributed on top</div>
      </div>
    </div>
    <!-- Preview table (scrollable) -->
    <div id="cbPreviewTable" style="display:none;flex:1;overflow:auto;margin-bottom:12px;border:1px solid var(--bor);border-radius:8px">
      <table style="font-size:12px;width:100%">
        <thead>
          <tr>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2">User</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2">Service</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2">Package</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2;text-align:right">Invested</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2;text-align:right">Paid %</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2;text-align:right">Cashback Now</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2;text-align:right">After %</th>
            <th style="position:sticky;top:0;background:var(--bg2);z-index:2;text-align:center">Status</th>
          </tr>
        </thead>
        <tbody id="cbPreviewBody"></tbody>
      </table>
    </div>

    <div style="background:rgba(245,158,11,.07);border:1px solid rgba(245,158,11,.2);border-radius:8px;padding:10px 14px;margin-bottom:12px;font-size:12px;color:var(--fg2)">
      <i class="fa fa-triangle-exclamation" style="color:#f59e0b"></i>
      This will credit cashback to all listed investors and distribute level income to their uplines. Use individual <strong>Revert</strong> buttons after release if needed.
    </div>

    <div style="display:flex;gap:8px">
      <button type="button" id="cbConfirmBtn" class="btn btn-success" style="flex:1" disabled onclick="confirmCashbackRelease()">
        <i class="fa fa-play"></i> Confirm &amp; Release Now
      </button>
      <button type="button" class="btn btn-secondary" onclick="closeCbModal()">Cancel</button>
    </div>
  </div>
</div>

<?php include __DIR__.'/_layout_end.php'; ?>
