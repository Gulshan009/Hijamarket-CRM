<?php
/**
 * Admin — MT5 Groups (live from Manager)
 * Groups are fetched directly from the connected MT5 Manager API.
 * Commission rates per group are set on the Lot Commission Rates page.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$forceRefresh = isset($_GET['refresh']);
$mt5Groups = fetchMT5Groups(!$forceRefresh);

// Per-group client counts from CRM
$clientCounts = [];
if ($mt5Groups) {
    $rows = dbRows("SELECT mt5_group, COUNT(*) AS cnt FROM crm_clients WHERE mt5_group != '' GROUP BY mt5_group");
    foreach ($rows as $r) $clientCounts[$r->mt5_group] = (int)$r->cnt;
}

$pageTitle = 'MT5 Groups'; $pageSection = 'account_types';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-server"></i>MT5 Groups</h1>
    <div class="breadcrumb">Live groups from the connected MT5 Manager — <?= count($mt5Groups) ?> found</div>
  </div>
  <a href="?refresh=1" class="btn btn-outline"><i class="fa-solid fa-rotate"></i> Refresh from MT5</a>
</div>

<?php if (!$mt5Groups): ?>
<div class="alert alert-warning">
  <i class="fa-solid fa-triangle-exclamation"></i>
  Could not connect to MT5 Manager API. Check that the Manager API is running and the API key is configured in Settings.
</div>
<?php else: ?>

<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px">
  <?php foreach ($mt5Groups as $grp):
    $clients = $clientCounts[$grp] ?? 0;
    // Derive a short display label from the group path
    $parts = preg_split('/[\\\\\/]/', $grp);
    $label = end($parts);
  ?>
  <div style="background:var(--glass);border:1px solid var(--bor);border-radius:10px;padding:16px">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:8px;margin-bottom:10px">
      <div>
        <div style="font-weight:700;font-size:14px;margin-bottom:3px"><?= e($label) ?></div>
        <code style="font-size:11px;color:var(--muted)"><?= e($grp) ?></code>
      </div>
      <span style="flex-shrink:0;font-size:11px;background:var(--bg2);border:1px solid var(--bor);border-radius:20px;padding:2px 10px;white-space:nowrap">
        <i class="fa-solid fa-users" style="font-size:10px"></i> <?= $clients ?> client<?= $clients!==1?'s':'' ?>
      </span>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <a href="ib_group_commissions.php" class="btn btn-xs btn-primary"><i class="fa-solid fa-percent"></i> Commission Rates</a>
      <a href="commission_rates.php?group=<?= urlencode($grp) ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-table-cells"></i> Rate Matrix</a>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<div style="margin-top:20px;background:rgba(108,140,255,0.06);border:1px solid rgba(108,140,255,0.2);border-radius:8px;padding:14px;font-size:13px">
  <strong><i class="fa-solid fa-circle-info" style="color:var(--acc)"></i> About MT5 Groups:</strong>
  <ul style="margin:8px 0 0 20px;line-height:2">
    <li>Groups are read live from the MT5 Manager. To add or remove groups, do so in MetaTrader Manager, then click <strong>Refresh from MT5</strong>.</li>
    <li>IB commission rates per group are configured on the <a href="ib_group_commissions.php" style="color:var(--acc)">Lot Commission Rates</a> page.</li>
    <li>Asset-class commission rates (forex, metals, crypto, etc.) are configured on the <a href="commission_rates.php" style="color:var(--acc)">Rate Matrix</a> page.</li>
    <li>When a client opens a trading account, they choose from these groups.</li>
  </ul>
</div>

<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
