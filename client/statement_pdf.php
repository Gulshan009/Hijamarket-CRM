<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

// ── Parameters ─────────────────────────────────────────────────────────────
$year  = (int)($_GET['year']  ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
$year  = max(2020, min((int)date('Y'), $year));
$month = max(1, min(12, $month));

$dateFrom = sprintf('%04d-%02d-01', $year, $month);
$dateTo   = date('Y-m-t', strtotime($dateFrom));
$label    = date('F Y', strtotime($dateFrom));

$brand    = setting('brand_name', CRM_BRAND);
$address  = setting('company_address', '');

// ── Transactions ────────────────────────────────────────────────────────────
$deposits = dbRows("SELECT d.*, a.label AS account_label FROM crm_deposits d
    LEFT JOIN crm_client_accounts a ON a.client_id=d.client_id AND a.mt5_login=d.mt5_login
    WHERE d.client_id=? AND d.status='approved' AND DATE(d.created_at) BETWEEN ? AND ?
    ORDER BY d.created_at ASC", [$client->id, $dateFrom, $dateTo]);

$withdrawals = dbRows("SELECT w.*, a.label AS account_label FROM crm_withdrawals w
    LEFT JOIN crm_client_accounts a ON a.client_id=w.client_id AND a.mt5_login=w.mt5_login
    WHERE w.client_id=? AND w.status='approved' AND DATE(w.created_at) BETWEEN ? AND ?
    ORDER BY w.created_at ASC", [$client->id, $dateFrom, $dateTo]);

$totalDep = array_sum(array_column($deposits,  'amount'));
$totalWd  = array_sum(array_column($withdrawals,'amount'));
$netFlow  = $totalDep - $totalWd;

// ── MT5 accounts ────────────────────────────────────────────────────────────
$accounts = getClientAccounts($client->id);

// ── IB info ─────────────────────────────────────────────────────────────────
$ibComms = dbRows("SELECT ic.*, i.name AS ib_name FROM crm_ib_commissions ic JOIN crm_ibs i ON i.id=ic.ib_id
    WHERE ic.client_id=? AND DATE(ic.created_at) BETWEEN ? AND ?",
    [$client->id, $dateFrom, $dateTo]);

$isPrint = isset($_GET['print']);
if ($isPrint) header('Content-Type: text/html');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Statement <?= $label ?> — <?= e($brand) ?></title>
<style>
@media print {
  .no-print { display: none !important; }
  body { background: #fff; }
  .page-break { page-break-before: always; }
}
* { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: 'Segoe UI', Arial, sans-serif; background: #f5f7fa; color: #1e293b; font-size: 13px; }
.container { max-width: 860px; margin: 0 auto; padding: 24px 20px; }
.header { background: linear-gradient(135deg, #1c2444, #2d3a5e); color: #fff; border-radius: 12px; padding: 32px 36px; margin-bottom: 24px; display: flex; justify-content: space-between; align-items: flex-start; }
.brand-name { font-size: 22px; font-weight: 800; letter-spacing: -.3px; margin-bottom: 4px; }
.header-right { text-align: right; font-size: 12px; opacity: .85; line-height: 1.6; }
.client-info { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 20px 24px; margin-bottom: 20px; display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 16px; }
.ci-label { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; color: #64748b; margin-bottom: 3px; }
.ci-value { font-size: 14px; font-weight: 600; color: #1e293b; }
.summary-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 20px; }
.summary-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 16px 18px; text-align: center; }
.summary-card .val { font-size: 20px; font-weight: 800; }
.summary-card .lbl { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; color: #64748b; margin-top: 4px; }
.section-title { font-size: 14px; font-weight: 700; margin-bottom: 12px; padding-bottom: 8px; border-bottom: 2px solid #e2e8f0; display: flex; align-items: center; gap: 8px; }
.section-title i { color: #2563eb; }
table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 10px; overflow: hidden; border: 1px solid #e2e8f0; margin-bottom: 20px; }
th { background: #f8fafc; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; color: #64748b; padding: 10px 14px; text-align: left; border-bottom: 1px solid #e2e8f0; }
td { padding: 11px 14px; border-bottom: 1px solid #f1f5f9; color: #1e293b; font-size: 12px; }
tr:last-child td { border-bottom: none; }
.green { color: #059669; font-weight: 700; }
.red { color: #dc2626; font-weight: 700; }
.badge { display: inline-block; padding: 2px 8px; border-radius: 20px; font-size: 10px; font-weight: 700; background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
.actions { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 16px 20px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-bottom: 20px; }
.btn { display: inline-flex; align-items: center; gap: 6px; padding: 9px 18px; border-radius: 8px; font-size: 13px; font-weight: 600; border: none; cursor: pointer; text-decoration: none; }
.btn-primary { background: #2563eb; color: #fff; }
.btn-outline { background: transparent; border: 1px solid #e2e8f0; color: #64748b; }
.btn-outline:hover { border-color: #2563eb; color: #2563eb; }
select { padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; font-family: inherit; font-size: 13px; color: #1e293b; }
.footer { text-align: center; font-size: 11px; color: #94a3b8; padding: 20px 0; }
.empty-msg { text-align: center; padding: 24px; color: #94a3b8; font-style: italic; }
</style>
</head>
<body>
<div class="container">
  <!-- Actions bar -->
  <div class="actions no-print">
    <strong style="font-size:15px">Account Statement — <?= $label ?></strong>
    <div style="margin-left:auto;display:flex;gap:8px;align-items:center">
      <form method="GET" style="display:flex;gap:6px;align-items:center">
        <select name="year">
          <?php for($y=date('Y');$y>=2020;$y--): ?>
          <option value="<?= $y ?>" <?= $year==$y?'selected':'' ?>><?= $y ?></option>
          <?php endfor; ?>
        </select>
        <select name="month">
          <?php for($m=1;$m<=12;$m++): ?>
          <option value="<?= $m ?>" <?= $month==$m?'selected':'' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
          <?php endfor; ?>
        </select>
        <button type="submit" class="btn btn-outline" style="padding:8px 12px">View</button>
      </form>
      <button class="btn btn-primary" onclick="window.print()">🖨 Print / Save PDF</button>
      <a href="index" class="btn btn-outline">← Back</a>
    </div>
  </div>

  <!-- Header -->
  <div class="header">
    <div>
      <div class="brand-name"><?= e($brand) ?></div>
      <div style="font-size:13px;opacity:.8;margin-top:2px">Account Statement</div>
      <div style="font-size:18px;font-weight:700;margin-top:8px;opacity:.95"><?= $label ?></div>
    </div>
    <div class="header-right">
      <div>Statement Date: <?= date('d M Y') ?></div>
      <div>Period: <?= date('d M Y', strtotime($dateFrom)) ?> – <?= date('d M Y', strtotime($dateTo)) ?></div>
      <?php if ($address): ?><div style="margin-top:8px;max-width:200px;text-align:right"><?= nl2br(e($address)) ?></div><?php endif; ?>
    </div>
  </div>

  <!-- Client info -->
  <div class="client-info">
    <div>
      <div class="ci-label">Client Name</div>
      <div class="ci-value"><?= e($client->first_name.' '.$client->last_name) ?></div>
    </div>
    <div>
      <div class="ci-label">Email</div>
      <div class="ci-value"><?= e($client->email) ?></div>
    </div>
    <div>
      <div class="ci-label">Account Status</div>
      <div class="ci-value"><?= ucfirst(e($client->status)) ?></div>
    </div>
    <div>
      <div class="ci-label">KYC Status</div>
      <div class="ci-value"><?= ucfirst(e($client->kyc_status ?? 'none')) ?></div>
    </div>
    <div>
      <div class="ci-label">MT5 Login(s)</div>
      <div class="ci-value"><?= implode(', ', array_map(fn($a)=>$a->mt5_login, $accounts)) ?: '—' ?></div>
    </div>
    <div>
      <div class="ci-label">Member Since</div>
      <div class="ci-value"><?= date('d M Y', strtotime($client->created_at)) ?></div>
    </div>
  </div>

  <!-- Summary -->
  <div class="summary-row">
    <div class="summary-card">
      <div class="val green">$<?= number_format($totalDep, 2) ?></div>
      <div class="lbl">Total Deposited</div>
    </div>
    <div class="summary-card">
      <div class="val red">$<?= number_format($totalWd, 2) ?></div>
      <div class="lbl">Total Withdrawn</div>
    </div>
    <div class="summary-card">
      <div class="val <?= $netFlow >= 0 ? 'green' : 'red' ?>">$<?= number_format(abs($netFlow), 2) ?></div>
      <div class="lbl">Net <?= $netFlow >= 0 ? 'Inflow' : 'Outflow' ?></div>
    </div>
    <div class="summary-card">
      <div class="val"><?= count($deposits) + count($withdrawals) ?></div>
      <div class="lbl">Transactions</div>
    </div>
  </div>

  <!-- Deposits -->
  <div class="section-title"><i>📥</i> Deposits</div>
  <?php if (!$deposits): ?>
  <table><tr><td class="empty-msg">No deposits in <?= $label ?></td></tr></table>
  <?php else: ?>
  <table>
    <thead><tr><th>#</th><th>Date</th><th>Method</th><th>Account</th><th>Reference</th><th>Amount</th><th>Status</th></tr></thead>
    <tbody>
      <?php foreach ($deposits as $d): ?>
      <tr>
        <td style="color:#94a3b8"><?= $d->id ?></td>
        <td><?= date('d M Y H:i', strtotime($d->created_at)) ?></td>
        <td><?= e(ucwords($d->method ?? '—')) ?></td>
        <td><?= e($d->mt5_login) ?><?= $d->account_label ? ' ('.$d->account_label.')' : '' ?></td>
        <td style="font-family:monospace;font-size:11px"><?= e($d->reference ?? '—') ?></td>
        <td class="green">+$<?= number_format($d->amount, 2) ?></td>
        <td><span class="badge"><?= ucfirst($d->status) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <tr style="font-weight:700;background:#f8fafc">
        <td colspan="5" style="text-align:right;font-size:11px;color:#64748b">TOTAL DEPOSITED</td>
        <td class="green">+$<?= number_format($totalDep, 2) ?></td>
        <td></td>
      </tr>
    </tbody>
  </table>
  <?php endif; ?>

  <!-- Withdrawals -->
  <div class="section-title"><i>📤</i> Withdrawals</div>
  <?php if (!$withdrawals): ?>
  <table><tr><td class="empty-msg">No withdrawals in <?= $label ?></td></tr></table>
  <?php else: ?>
  <table>
    <thead><tr><th>#</th><th>Date</th><th>Method</th><th>Account</th><th>Amount</th><th>Status</th></tr></thead>
    <tbody>
      <?php foreach ($withdrawals as $w): ?>
      <tr>
        <td style="color:#94a3b8"><?= $w->id ?></td>
        <td><?= date('d M Y H:i', strtotime($w->created_at)) ?></td>
        <td><?= e(ucwords($w->method ?? '—')) ?></td>
        <td><?= e($w->mt5_login) ?><?= $w->account_label ? ' ('.$w->account_label.')' : '' ?></td>
        <td class="red">-$<?= number_format($w->amount, 2) ?></td>
        <td><span class="badge" style="background:#fff1f2;color:#991b1b;border-color:#fecaca"><?= ucfirst($w->status) ?></span></td>
      </tr>
      <?php endforeach; ?>
      <tr style="font-weight:700;background:#f8fafc">
        <td colspan="4" style="text-align:right;font-size:11px;color:#64748b">TOTAL WITHDRAWN</td>
        <td class="red">-$<?= number_format($totalWd, 2) ?></td>
        <td></td>
      </tr>
    </tbody>
  </table>
  <?php endif; ?>

  <!-- MT5 Account summary -->
  <?php if ($accounts): ?>
  <div class="section-title"><i>📊</i> Trading Accounts</div>
  <table>
    <thead><tr><th>MT5 Login</th><th>Label</th><th>Group</th><th>Status</th></tr></thead>
    <tbody>
      <?php foreach ($accounts as $a): ?>
      <tr>
        <td style="font-family:monospace;font-weight:700"><?= $a->mt5_login ?></td>
        <td><?= e($a->label ?: '—') ?></td>
        <td><code style="font-size:11px"><?= e($a->mt5_group ?: '—') ?></code></td>
        <td><span class="badge" style="background:#eff6ff;color:#1d4ed8;border-color:#bfdbfe"><?= ucfirst($a->status ?? 'active') ?></span></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <div class="footer">
    Statement generated on <?= date('d M Y \a\t H:i') ?> UTC
    · <?= e($brand) ?>
    <?php if ($address): ?> · <?= e(str_replace("\n", ', ', $address)) ?><?php endif; ?>
    <br>This is an automated statement. For queries contact our support team.
  </div>
</div>
</body>
</html>
