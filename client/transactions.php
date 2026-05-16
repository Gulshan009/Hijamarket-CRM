<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$type    = $_GET['type'] ?? 'crm_deposits';
$page    = max(1, (int)($_GET['p'] ?? 1));
$perPage = 20;
$rows = []; $total = 0; $pages = 1;

// ── CRM counts (for tab badges) ──────────────────────────────────────────────
$crmDepCount = (int)dbVal("SELECT COUNT(*) FROM crm_deposits WHERE client_id=?", [$client->id]);
$crmWdCount  = (int)dbVal("SELECT COUNT(*) FROM crm_withdrawals WHERE client_id=?", [$client->id]);

// ── MLM link & counts ─────────────────────────────────────────────────────────
$mlmUserId = null;
$mlmCounts = ['invest' => 0, 'commission' => 0, 'cashback' => 0, 'withdrawal' => 0];
try {
    $lnk = dbRow("SELECT id FROM mlm_system.mlm_users WHERE crm_client_id=? LIMIT 1", [$client->id]);
    if ($lnk) {
        $mlmUserId = (int)$lnk->id;
        $mlmCounts['invest']    = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_transactions WHERE user_id=?",  [$mlmUserId]);
        $mlmCounts['commission']= (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_commissions WHERE user_id=? AND status!='cancelled'", [$mlmUserId]);
        $mlmCounts['cashback']  = (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_cashback_releases WHERE user_id=?", [$mlmUserId]);
        $mlmCounts['withdrawal']= (int)dbVal("SELECT COUNT(*) FROM mlm_system.mlm_withdrawals WHERE user_id=?", [$mlmUserId]);
    }
} catch (\Throwable $e) { /* cross-db not available */ }
$mlmTotal = array_sum($mlmCounts);

// ── Label maps ────────────────────────────────────────────────────────────────
$svcLabel = [
    'solar'         => ['Solar Energy',    'badge-warning', '#f59e0b'],
    'fixed_deposit' => ['Fixed Deposit',   'badge-info',    '#6366f1'],
    'property'      => ['Property',        'badge-success', '#10b981'],
    'copy_trading'  => ['Copy Trading',    'badge-primary', '#3b82f6'],
    'robofund'      => ['RoboTrade Fund',  'badge-primary', '#6c8cff'],
];
$commLabel = [
    'direct'     => ['Direct Income',   '#6c8cff'],
    'level'      => ['Level Income',    '#34d399'],
    'booster'    => ['Booster Income',  '#f59e0b'],
    'matching'   => ['Matching Income', '#a78bfa'],
    'cashback'   => ['Cashback',        '#38bdf8'],
    'fd_referral'=> ['FD Referral',     '#fbbf24'],
    'ct_profit'  => ['CT Profit',       '#3b82f6'],
];
$mlmWdLabel = [
    'commission'       => 'Commission',
    'mt5_profit'       => 'MT5 Profit',
    'fixed_deposit'    => 'FD Maturity',
    'ct_profit'        => 'CT Profit',
    'robofund_profit'  => 'RoboFund Profit',
    'matching_income'  => 'Matching Income',
];
$statusColor = [
    'pending'    => '#f59e0b',
    'approved'   => '#34d399',
    'completed'  => '#34d399',
    'locked'     => '#6c8cff',
    'matured'    => '#a78bfa',
    'cancelled'  => '#ef4444',
    'rejected'   => '#ef4444',
    'paid'       => '#34d399',
    'processing' => '#38bdf8',
];

// ── Fetch data based on selected tab ──────────────────────────────────────────
switch ($type) {
    // ─── CRM Deposits ─────────────────────────────────────────────────────
    case 'crm_deposits':
        $all = dbRows(
            "SELECT id, created_at, amount, mt5_login, method, status,
                    admin_notes AS note, notes AS restore_notes
             FROM crm_deposits WHERE client_id=? ORDER BY created_at DESC",
            [$client->id]
        );
        $total = count($all);
        $pages = max(1, (int)ceil($total / $perPage));
        $rows  = array_slice($all, ($page - 1) * $perPage, $perPage);
        break;

    // ─── CRM Withdrawals ─────────────────────────────────────────────────
    case 'crm_withdrawals':
        $all = dbRows(
            "SELECT id, created_at, amount, mt5_login, method, status,
                    reject_reason AS note, notes AS restore_notes
             FROM crm_withdrawals WHERE client_id=? ORDER BY created_at DESC",
            [$client->id]
        );
        $total = count($all);
        $pages = max(1, (int)ceil($total / $perPage));
        $rows  = array_slice($all, ($page - 1) * $perPage, $perPage);
        break;

    // ─── MLM Investments ──────────────────────────────────────────────────
    case 'mlm_investments':
        if ($mlmUserId) {
            $all = dbRows(
                "SELECT t.id, t.created_at, t.amount, t.status, t.service_type,
                        t.period_months, t.activated_at, t.maturity_date,
                        t.crm_deposit_id, t.reject_reason,
                        COALESCE(p.name, '') AS pkg_name
                 FROM mlm_system.mlm_transactions t
                 LEFT JOIN mlm_system.mlm_service_packages p ON p.id=t.package_id
                 WHERE t.user_id=?
                 ORDER BY t.created_at DESC",
                [$mlmUserId]
            );
            $total = count($all);
            $pages = max(1, (int)ceil($total / $perPage));
            $rows  = array_slice($all, ($page - 1) * $perPage, $perPage);
        }
        break;

    // ─── MLM Commissions ──────────────────────────────────────────────────
    case 'mlm_commissions':
        if ($mlmUserId) {
            $all = dbRows(
                "SELECT c.id, c.created_at, c.amount, c.status, c.type AS comm_type,
                        c.notes
                 FROM mlm_system.mlm_commissions c
                 WHERE c.user_id=? AND c.status IN ('paid','pending')
                 ORDER BY c.created_at DESC",
                [$mlmUserId]
            );
            $total = count($all);
            $pages = max(1, (int)ceil($total / $perPage));
            $rows  = array_slice($all, ($page - 1) * $perPage, $perPage);
        }
        break;

    // ─── MLM Cashback ─────────────────────────────────────────────────────
    case 'mlm_cashback':
        if ($mlmUserId) {
            $all = dbRows(
                "SELECT cr.id, cr.created_at, cr.amount, 'paid' AS status,
                        cr.release_year, cr.release_month, cr.period_from, cr.period_to,
                        cr.is_reverted
                 FROM mlm_system.mlm_cashback_releases cr
                 WHERE cr.user_id=?
                 ORDER BY cr.created_at DESC",
                [$mlmUserId]
            );
            $total = count($all);
            $pages = max(1, (int)ceil($total / $perPage));
            $rows  = array_slice($all, ($page - 1) * $perPage, $perPage);
        }
        break;

    // ─── MLM Withdrawals ──────────────────────────────────────────────────
    case 'mlm_withdrawals':
        if ($mlmUserId) {
            $all = dbRows(
                "SELECT w.id, w.created_at, w.amount, w.status, w.type AS wtype,
                        w.admin_notes
                 FROM mlm_system.mlm_withdrawals w
                 WHERE w.user_id=?
                 ORDER BY w.created_at DESC",
                [$mlmUserId]
            );
            $total = count($all);
            $pages = max(1, (int)ceil($total / $perPage));
            $rows  = array_slice($all, ($page - 1) * $perPage, $perPage);
        }
        break;

    default:
        header('Location: ?type=crm_deposits');
        exit;
}

// Restored count for badge
$restoredCount = 0;
if ($type === 'crm_deposits') {
    foreach ($rows as $_r) {
        if (str_starts_with($_r->restore_notes ?? '', 'Restored from MT5')) $restoredCount++;
    }
}

$isCrm = str_starts_with($type, 'crm_');
$isMlm = str_starts_with($type, 'mlm_');

$pageTitle   = 'Transactions';
$pageSection = 'transactions';
ob_start();
?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-clock-rotate-left"></i> Transaction History</h1>
    <?php if ($restoredCount): ?>
    <div class="breadcrumb"><i class="fa-solid fa-clock-rotate-left"></i> <?= $restoredCount ?> transaction<?= $restoredCount != 1 ? 's' : '' ?> restored from MT5 history</div>
    <?php endif; ?>
  </div>
</div>

<!-- ── Navigation Tabs ─────────────────────────────────────────────────────── -->
<div class="summary-strip" style="flex-wrap:wrap;gap:4px">
  <!-- CRM Section -->
  <span style="font-size:10px;color:var(--fg2,#777);text-transform:uppercase;letter-spacing:.8px;padding:4px 8px;font-weight:700">Trading</span>
  <a href="?type=crm_deposits"    class="<?= $type === 'crm_deposits'    ? 'active' : '' ?>">
    <i class="fa-solid fa-arrow-down-to-line"></i> Deposits
    <?php if($crmDepCount): ?><span style="background:rgba(52,211,153,.15);color:#34d399;border-radius:12px;padding:1px 7px;font-size:11px;margin-left:2px"><?= $crmDepCount ?></span><?php endif; ?>
  </a>
  <a href="?type=crm_withdrawals" class="<?= $type === 'crm_withdrawals' ? 'active' : '' ?>">
    <i class="fa-solid fa-arrow-up-from-line"></i> Withdrawals
    <?php if($crmWdCount): ?><span style="background:rgba(248,113,113,.15);color:#f87171;border-radius:12px;padding:1px 7px;font-size:11px;margin-left:2px"><?= $crmWdCount ?></span><?php endif; ?>
  </a>

  <?php if ($mlmUserId): ?>
  <!-- Separator -->
  <div class="sep"></div>

  <!-- Auro Network Section -->
  <span style="font-size:10px;color:#a78bfa;text-transform:uppercase;letter-spacing:.8px;padding:4px 8px;font-weight:700"><i class="fa-solid fa-network-wired" style="font-size:9px"></i> Auro Network</span>
  <a href="?type=mlm_investments"  class="<?= $type === 'mlm_investments'  ? 'active' : '' ?>" style="<?= $type === 'mlm_investments'  ? '' : 'border-color:rgba(167,139,250,.2);color:#c4b5fd' ?>">
    <i class="fa-solid fa-coins"></i> Investments
    <?php if($mlmCounts['invest']): ?><span style="background:rgba(167,139,250,.15);color:#a78bfa;border-radius:12px;padding:1px 7px;font-size:11px;margin-left:2px"><?= $mlmCounts['invest'] ?></span><?php endif; ?>
  </a>
  <a href="?type=mlm_commissions"  class="<?= $type === 'mlm_commissions'  ? 'active' : '' ?>" style="<?= $type === 'mlm_commissions'  ? '' : 'border-color:rgba(167,139,250,.2);color:#c4b5fd' ?>">
    <i class="fa-solid fa-chart-bar"></i> Commissions
    <?php if($mlmCounts['commission']): ?><span style="background:rgba(167,139,250,.15);color:#a78bfa;border-radius:12px;padding:1px 7px;font-size:11px;margin-left:2px"><?= $mlmCounts['commission'] ?></span><?php endif; ?>
  </a>
  <a href="?type=mlm_cashback"     class="<?= $type === 'mlm_cashback'     ? 'active' : '' ?>" style="<?= $type === 'mlm_cashback'     ? '' : 'border-color:rgba(167,139,250,.2);color:#c4b5fd' ?>">
    <i class="fa-solid fa-percent"></i> Cashback
    <?php if($mlmCounts['cashback']): ?><span style="background:rgba(167,139,250,.15);color:#a78bfa;border-radius:12px;padding:1px 7px;font-size:11px;margin-left:2px"><?= $mlmCounts['cashback'] ?></span><?php endif; ?>
  </a>
  <a href="?type=mlm_withdrawals"  class="<?= $type === 'mlm_withdrawals'  ? 'active' : '' ?>" style="<?= $type === 'mlm_withdrawals'  ? '' : 'border-color:rgba(167,139,250,.2);color:#c4b5fd' ?>">
    <i class="fa-solid fa-wallet"></i> Withdrawals
    <?php if($mlmCounts['withdrawal']): ?><span style="background:rgba(167,139,250,.15);color:#a78bfa;border-radius:12px;padding:1px 7px;font-size:11px;margin-left:2px"><?= $mlmCounts['withdrawal'] ?></span><?php endif; ?>
  </a>
  <?php endif; ?>
</div>

<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  CRM DEPOSITS
// ═══════════════════════════════════════════════════════════════════════════════
if ($type === 'crm_deposits'): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-download"></i> Deposits (<?= number_format($total) ?>)</h2></div>
  <?php if (!$rows): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No deposits found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>MT5</th><th>Amount</th><th>Method</th><th>Status</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
        <td style="font-size:12px"><code><?= $r->mt5_login ?></code></td>
        <td class="text-green fw-700">+<?= money($r->amount) ?></td>
        <td class="tbl-sub">
          <?= e($r->method ?? '—') ?>
          <?php if (str_starts_with($r->restore_notes ?? '', 'Restored from MT5')): ?>
          <span class="badge badge-orange" style="font-size:9px"><i class="fa-solid fa-clock-rotate-left"></i> MT5</span>
          <?php endif; ?>
          <?php
          try {
            $linkedMlm = dbRow("SELECT t.service_type FROM mlm_system.mlm_transactions t WHERE t.crm_deposit_id=? LIMIT 1", [(int)$r->id]);
            if ($linkedMlm) {
              [$svl] = $svcLabel[$linkedMlm->service_type] ?? ['Auro Investment'];
              echo ' <span class="badge" style="background:rgba(167,139,250,.12);color:#a78bfa;border:1px solid rgba(167,139,250,.22);font-size:9px"><i class="fa-solid fa-network-wired"></i> '.e($svl).'</span>';
            }
          } catch(\Throwable $e2) {}
          ?>
        </td>
        <td><?= badge($r->status) ?></td>
        <td class="tbl-sub" style="max-width:200px"><?= e($r->note ?? '') ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = 1; $i <= $pages; $i++): ?><a href="?type=<?= e($type) ?>&p=<?= $i ?>" class="pg-btn<?= $i === $page ? ' active' : '' ?>"><?= $i ?></a><?php endfor; ?>
  </div></div><?php endif; ?>
</div>

<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  CRM WITHDRAWALS
// ═══════════════════════════════════════════════════════════════════════════════
elseif ($type === 'crm_withdrawals'): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-upload"></i> Withdrawals (<?= number_format($total) ?>)</h2></div>
  <?php if (!$rows): ?>
  <div class="empty"><i class="fa-solid fa-inbox"></i><p>No withdrawals found.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>MT5</th><th>Amount</th><th>Method</th><th>Status</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
        <td style="font-size:12px"><code><?= $r->mt5_login ?></code></td>
        <td class="text-red fw-700">-<?= money($r->amount) ?></td>
        <td class="tbl-sub">
          <?= e($r->method ?? '—') ?>
          <?php if (str_starts_with($r->restore_notes ?? '', 'Restored from MT5')): ?>
          <span class="badge badge-orange" style="font-size:9px"><i class="fa-solid fa-clock-rotate-left"></i> MT5</span>
          <?php endif; ?>
        </td>
        <td><?= badge($r->status) ?></td>
        <td class="tbl-sub" style="max-width:200px"><?= e($r->note ?? '') ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = 1; $i <= $pages; $i++): ?><a href="?type=<?= e($type) ?>&p=<?= $i ?>" class="pg-btn<?= $i === $page ? ' active' : '' ?>"><?= $i ?></a><?php endfor; ?>
  </div></div><?php endif; ?>
</div>

<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  MLM INVESTMENTS
// ═══════════════════════════════════════════════════════════════════════════════
elseif ($type === 'mlm_investments'): ?>
<?php if (!$mlmUserId): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-network-wired" style="font-size:32px;color:#a78bfa;opacity:.4;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No Auro Network account linked to your profile.</p>
</div>
<?php elseif (empty($rows)): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-coins" style="font-size:32px;opacity:.3;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No investments found.</p>
</div>
<?php else: ?>
<div class="card" style="border-color:rgba(167,139,250,.15)">
  <div class="card-header"><h2><i class="fa-solid fa-coins" style="color:#a78bfa"></i> Auro Network Investments (<?= number_format($total) ?>)</h2></div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>Service</th><th>Package</th><th>Amount</th><th>Period</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
        [$svl, $svb] = $svcLabel[$r->service_type] ?? ['Investment', 'badge-secondary'];
        $stColor = $statusColor[$r->status] ?? '#888';
      ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
        <td><span class="badge <?= $svb ?>"><?= e($svl) ?></span></td>
        <td style="font-size:12px;font-weight:600"><?= e($r->pkg_name ?: '—') ?></td>
        <td class="fw-700 text-green">+<?= money($r->amount) ?></td>
        <td class="tbl-sub">
          <?php if ($r->period_months): ?><?= (int)$r->period_months ?> months<?php else: ?>—<?php endif; ?>
          <?php if ($r->maturity_date && $r->maturity_date !== '0000-00-00'): ?>
          <div style="font-size:10px;color:#a78bfa">Matures: <?= date('d M Y', strtotime($r->maturity_date)) ?></div>
          <?php endif; ?>
        </td>
        <td>
          <span class="badge" style="background:<?= $stColor ?>22;color:<?= $stColor ?>;border:1px solid <?= $stColor ?>44;font-size:11px"><?= ucfirst($r->status) ?></span>
          <?php if ($r->crm_deposit_id): ?>
          <div style="font-size:10px;color:var(--muted,#888)">CRM #<?= (int)$r->crm_deposit_id ?></div>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = 1; $i <= $pages; $i++): ?><a href="?type=<?= e($type) ?>&p=<?= $i ?>" class="pg-btn<?= $i === $page ? ' active' : '' ?>"><?= $i ?></a><?php endfor; ?>
  </div></div><?php endif; ?>
</div>
<?php endif; ?>

<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  MLM COMMISSIONS
// ═══════════════════════════════════════════════════════════════════════════════
elseif ($type === 'mlm_commissions'): ?>
<?php if (!$mlmUserId): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-network-wired" style="font-size:32px;color:#a78bfa;opacity:.4;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No Auro Network account linked to your profile.</p>
</div>
<?php elseif (empty($rows)): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-chart-bar" style="font-size:32px;opacity:.3;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No commissions found.</p>
</div>
<?php else: ?>
<div class="card" style="border-color:rgba(167,139,250,.15)">
  <div class="card-header"><h2><i class="fa-solid fa-chart-bar" style="color:#a78bfa"></i> Auro Network Commissions (<?= number_format($total) ?>)</h2></div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>Type</th><th>Amount</th><th>Status</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
        [$cl, $cc] = $commLabel[$r->comm_type ?? ''] ?? [ucfirst(str_replace('_', ' ', $r->comm_type ?? '')), '#34d399'];
        $stColor = $statusColor[$r->status] ?? '#888';
      ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
        <td><span style="font-size:12px;font-weight:600;color:<?= $cc ?>"><?= e($cl) ?></span></td>
        <td class="fw-700 text-green">+<?= money($r->amount) ?></td>
        <td>
          <span class="badge" style="background:<?= $stColor ?>22;color:<?= $stColor ?>;border:1px solid <?= $stColor ?>44;font-size:11px"><?= ucfirst($r->status) ?></span>
        </td>
        <td class="tbl-sub" style="max-width:200px;font-size:11px"><?= e(substr($r->notes ?? '', 0, 80)) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = 1; $i <= $pages; $i++): ?><a href="?type=<?= e($type) ?>&p=<?= $i ?>" class="pg-btn<?= $i === $page ? ' active' : '' ?>"><?= $i ?></a><?php endfor; ?>
  </div></div><?php endif; ?>
</div>
<?php endif; ?>

<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  MLM CASHBACK
// ═══════════════════════════════════════════════════════════════════════════════
elseif ($type === 'mlm_cashback'): ?>
<?php if (!$mlmUserId): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-network-wired" style="font-size:32px;color:#a78bfa;opacity:.4;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No Auro Network account linked to your profile.</p>
</div>
<?php elseif (empty($rows)): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-percent" style="font-size:32px;opacity:.3;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No cashback releases found.</p>
</div>
<?php else: ?>
<div class="card" style="border-color:rgba(167,139,250,.15)">
  <div class="card-header"><h2><i class="fa-solid fa-percent" style="color:#38bdf8"></i> Auro Network Cashback (<?= number_format($total) ?>)</h2></div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>Period</th><th>Amount</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
        <td style="font-size:12px;font-weight:600">
          <?php if (!empty($r->period_from) && !empty($r->period_to)): ?>
          <?= date('d M', strtotime($r->period_from)) ?> – <?= date('d M Y', strtotime($r->period_to)) ?>
          <?php else: ?>
          <?= $r->release_year ?? '' ?>-<?= str_pad($r->release_month ?? '', 2, '0', STR_PAD_LEFT) ?>
          <?php endif; ?>
        </td>
        <td class="fw-700 text-green">+<?= money($r->amount) ?></td>
        <td>
          <?php if ($r->is_reverted): ?>
          <span class="badge badge-orange" style="font-size:11px">Reverted</span>
          <?php else: ?>
          <span class="badge badge-green" style="font-size:11px">Paid</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = 1; $i <= $pages; $i++): ?><a href="?type=<?= e($type) ?>&p=<?= $i ?>" class="pg-btn<?= $i === $page ? ' active' : '' ?>"><?= $i ?></a><?php endfor; ?>
  </div></div><?php endif; ?>
</div>
<?php endif; ?>

<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  MLM WITHDRAWALS
// ═══════════════════════════════════════════════════════════════════════════════
elseif ($type === 'mlm_withdrawals'): ?>
<?php if (!$mlmUserId): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-network-wired" style="font-size:32px;color:#a78bfa;opacity:.4;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No Auro Network account linked to your profile.</p>
</div>
<?php elseif (empty($rows)): ?>
<div class="card" style="text-align:center;padding:40px">
  <i class="fa-solid fa-wallet" style="font-size:32px;opacity:.3;display:block;margin-bottom:12px"></i>
  <p style="color:var(--muted,#888)">No Auro Network withdrawals found.</p>
</div>
<?php else: ?>
<div class="card" style="border-color:rgba(167,139,250,.15)">
  <div class="card-header"><h2><i class="fa-solid fa-wallet" style="color:#a78bfa"></i> Auro Network Withdrawals (<?= number_format($total) ?>)</h2></div>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Date</th><th>Type</th><th>Amount</th><th>Status</th><th>Note</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
        $stColor = $statusColor[$r->status] ?? '#888';
      ?>
      <tr>
        <td class="tbl-sub" style="white-space:nowrap"><?= date('d M Y H:i', strtotime($r->created_at)) ?></td>
        <td style="font-size:12px;font-weight:600"><?= e($mlmWdLabel[$r->wtype ?? ''] ?? ucfirst(str_replace('_', ' ', $r->wtype ?? ''))) ?></td>
        <td class="fw-700" style="color:#f87171">-<?= money($r->amount) ?></td>
        <td>
          <span class="badge" style="background:<?= $stColor ?>22;color:<?= $stColor ?>;border:1px solid <?= $stColor ?>44;font-size:11px"><?= ucfirst($r->status) ?></span>
        </td>
        <td class="tbl-sub" style="max-width:200px;font-size:11px"><?= e(substr($r->admin_notes ?? '', 0, 80)) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pg"><div class="pg-info">Page <?= $page ?> of <?= $pages ?></div><div class="pg-btns">
    <?php for ($i = 1; $i <= $pages; $i++): ?><a href="?type=<?= e($type) ?>&p=<?= $i ?>" class="pg-btn<?= $i === $page ? ' active' : '' ?>"><?= $i ?></a><?php endfor; ?>
  </div></div><?php endif; ?>
</div>
<?php endif; ?>

<?php endif; ?>

<?php
$content = ob_get_clean();
include __DIR__ . '/_layout.php';
