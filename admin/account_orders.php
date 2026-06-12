<?php
/**
 * Admin — Account Orders & Positions
 * Look up an MT5 account's open positions and pending orders, with admin
 * actions to cancel/edit orders, delete a raw position record, or edit/delete
 * a historical deal by ticket.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';
$login = (int)($_GET['login'] ?? $_POST['login'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'cancel_order') {
        $ticket = (int)($_POST['ticket'] ?? 0);
        $symbol = trim($_POST['symbol'] ?? '');
        $res = apiPost("/api/trade/order/{$ticket}/cancel", ['login' => $login, 'symbol' => $symbol]);
        if ($res['success'] ?? false) {
            audit($admin->id, $admin->name, 'cancel_order', 'mt5_order', $ticket, "Login: $login, Symbol: $symbol");
            $msg = "Order #$ticket cancelled."; $msgType = 'success';
        } else {
            $msg = 'Failed to cancel order: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }

    } elseif ($act === 'update_order') {
        $ticket = (int)($_POST['ticket'] ?? 0);
        $symbol = trim($_POST['symbol'] ?? '');
        $body = ['login' => $login, 'symbol' => $symbol];
        foreach (['price','sl','tp'] as $f) {
            if (trim($_POST[$f] ?? '') !== '') $body[$f] = (float)$_POST[$f];
        }
        $res = apiPut("/api/trade/order/{$ticket}", $body);
        if ($res['success'] ?? false) {
            audit($admin->id, $admin->name, 'update_order', 'mt5_order', $ticket, json_encode($body));
            $msg = "Order #$ticket updated."; $msgType = 'success';
        } else {
            $msg = 'Failed to update order: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }

    } elseif ($act === 'delete_position') {
        $ticket = (int)($_POST['ticket'] ?? 0);
        $res = apiDelete("/api/position/{$ticket}");
        if ($res['success'] ?? false) {
            audit($admin->id, $admin->name, 'delete_position_record', 'mt5_position', $ticket, "Login: $login");
            $msg = "Position record #$ticket deleted."; $msgType = 'success';
        } else {
            $msg = 'Failed to delete position: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }

    } elseif ($act === 'update_deal') {
        $ticket   = (int)($_POST['deal_ticket'] ?? 0);
        $fromUnix = strtotime($_POST['deal_from'] ?? '');
        $toUnix   = strtotime($_POST['deal_to'] ?? '');
        $body = ['login' => $login, 'fromUnix' => $fromUnix ?: 0, 'toUnix' => $toUnix ?: 0];
        if (trim($_POST['deal_profit'] ?? '') !== '') $body['profit'] = (float)$_POST['deal_profit'];
        if (trim($_POST['deal_commission'] ?? '') !== '') $body['commission'] = (float)$_POST['deal_commission'];
        if (trim($_POST['deal_comment'] ?? '') !== '') $body['comment'] = trim($_POST['deal_comment']);
        $res = apiPut("/api/deal/deal/{$ticket}", $body);
        if ($res['success'] ?? false) {
            audit($admin->id, $admin->name, 'update_deal', 'mt5_deal', $ticket, json_encode($body));
            $msg = "Deal #$ticket updated."; $msgType = 'success';
        } else {
            $msg = 'Failed to update deal: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }

    } elseif ($act === 'delete_deal') {
        $ticket = (int)($_POST['deal_ticket'] ?? 0);
        $res = apiDelete("/api/deal/deal/{$ticket}");
        if ($res['success'] ?? false) {
            audit($admin->id, $admin->name, 'delete_deal', 'mt5_deal', $ticket, "Login: $login");
            $msg = "Deal #$ticket deleted."; $msgType = 'success';
        } else {
            $msg = 'Failed to delete deal: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
        }
    }
}

$positions = [];
$orders    = [];
if ($login) {
    $posRes = apiGet("/api/position/{$login}");
    if (!isset($posRes['error'])) $positions = $posRes['positions'] ?? [];

    $ordRes = apiGet("/api/trade/orders/{$login}");
    if (!isset($ordRes['error'])) $orders = $ordRes['orders'] ?? $ordRes['data'] ?? [];
}

$pageTitle = 'Account Orders & Positions'; $pageSection = 'account_orders';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-list-check"></i> Account Orders & Positions</h1>
    <div class="breadcrumb">Look up open positions and pending orders for an account, with admin edit/cancel actions</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-magnifying-glass"></i>Find Account</h2></div>
  <form method="GET" style="padding:16px;display:flex;gap:10px;align-items:flex-end">
    <div class="form-group" style="margin-bottom:0;flex:1;max-width:260px">
      <label class="form-label">MT5 Login</label>
      <input type="number" name="login" class="form-control" value="<?= $login ?: '' ?>" placeholder="e.g. 1200123" required>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-search"></i> Search</button>
  </form>
</div>

<?php if ($login): ?>

<!-- Open Positions -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-chart-candlestick"></i>Open Positions — #<?= $login ?></h2></div>
  <?php if (!$positions): ?>
  <div class="empty"><i class="fa-solid fa-chart-candlestick"></i><p>No open positions.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:13px">
  <thead><tr><th>Ticket</th><th>Symbol</th><th>Type</th><th>Volume</th><th>Open Price</th><th>Profit</th><th>Swap</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($positions as $p):
    $ticket = $p['ticket'] ?? $p['Ticket'] ?? 0;
    $symbol = $p['symbol'] ?? $p['Symbol'] ?? '';
  ?>
  <tr>
    <td style="font-weight:700"><?= (int)$ticket ?></td>
    <td style="font-family:monospace"><?= e($symbol) ?></td>
    <td><?= e($p['action'] ?? $p['Action'] ?? $p['type'] ?? '—') ?></td>
    <td><?= e($p['volume'] ?? $p['Volume'] ?? '—') ?></td>
    <td><?= e($p['priceOpen'] ?? $p['PriceOpen'] ?? '—') ?></td>
    <td class="<?= (float)($p['profit'] ?? $p['Profit'] ?? 0) >= 0 ? 'text-green' : 'text-red' ?>"><?= money($p['profit'] ?? $p['Profit'] ?? 0) ?></td>
    <td><?= money($p['swap'] ?? $p['Swap'] ?? 0) ?></td>
    <td>
      <form method="post" onsubmit="return confirm('Delete RAW position record #<?= (int)$ticket ?>? This does NOT close the trade and may desync balances. Use with extreme caution.')">
        <?= csrf_field() ?>
        <input type="hidden" name="login" value="<?= $login ?>">
        <input type="hidden" name="action" value="delete_position">
        <input type="hidden" name="ticket" value="<?= (int)$ticket ?>">
        <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-trash"></i> Delete Record</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</div>

<!-- Pending Orders -->
<div class="card" style="margin-bottom:16px">
  <div class="card-header"><h2><i class="fa-solid fa-clock"></i>Pending Orders — #<?= $login ?></h2></div>
  <?php if (!$orders): ?>
  <div class="empty"><i class="fa-solid fa-clock"></i><p>No pending orders.</p></div>
  <?php else: ?>
  <div class="table-wrap">
  <table class="data-table" style="font-size:13px">
  <thead><tr><th>Ticket</th><th>Symbol</th><th>Type</th><th>Volume</th><th>Price</th><th>S/L</th><th>T/P</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach($orders as $o):
    $ticket = $o['ticket'] ?? $o['Ticket'] ?? 0;
    $symbol = $o['symbol'] ?? $o['Symbol'] ?? '';
    $price  = $o['priceOrder'] ?? $o['PriceOrder'] ?? $o['price'] ?? 0;
    $sl     = $o['sl'] ?? $o['StopLoss'] ?? 0;
    $tp     = $o['tp'] ?? $o['TakeProfit'] ?? 0;
  ?>
  <tr>
    <td style="font-weight:700"><?= (int)$ticket ?></td>
    <td style="font-family:monospace"><?= e($symbol) ?></td>
    <td><?= e($o['type'] ?? $o['Type'] ?? '—') ?></td>
    <td><?= e($o['volume'] ?? $o['Volume'] ?? '—') ?></td>
    <td><?= e($price) ?></td>
    <td><?= e($sl) ?></td>
    <td><?= e($tp) ?></td>
    <td style="white-space:nowrap">
      <button class="btn btn-xs btn-outline" onclick="openEditOrder(<?= (int)$ticket ?>,'<?= e($symbol) ?>',<?= (float)$price ?>,<?= (float)$sl ?>,<?= (float)$tp ?>)" title="Edit price/SL/TP">
        <i class="fa-solid fa-pen"></i>
      </button>
      <form method="post" style="display:inline" onsubmit="return confirm('Cancel pending order #<?= (int)$ticket ?>?')">
        <?= csrf_field() ?>
        <input type="hidden" name="login" value="<?= $login ?>">
        <input type="hidden" name="action" value="cancel_order">
        <input type="hidden" name="ticket" value="<?= (int)$ticket ?>">
        <input type="hidden" name="symbol" value="<?= e($symbol) ?>">
        <button type="submit" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-xmark"></i> Cancel</button>
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
  </tbody></table>
  </div>
  <?php endif; ?>
</div>

<!-- Edit Order Modal -->
<div id="modal-edit-order" class="modal-overlay">
  <div class="modal">
    <div class="modal-header">
      <h3><i class="fa-solid fa-pen"></i> Edit Order</h3>
      <button class="modal-close" onclick="closeModal('modal-edit-order')">✕</button>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="login" value="<?= $login ?>">
      <input type="hidden" name="action" value="update_order">
      <input type="hidden" name="ticket" id="eo_ticket">
      <input type="hidden" name="symbol" id="eo_symbol">
      <div class="form-group"><label class="form-label">Symbol</label><input type="text" id="eo_symbol_display" class="form-control" disabled></div>
      <div class="form-row">
        <div class="form-group"><label class="form-label">Price</label><input type="number" step="0.00001" name="price" id="eo_price" class="form-control"></div>
        <div class="form-group"><label class="form-label">Stop Loss</label><input type="number" step="0.00001" name="sl" id="eo_sl" class="form-control"></div>
        <div class="form-group"><label class="form-label">Take Profit</label><input type="number" step="0.00001" name="tp" id="eo_tp" class="form-control"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="closeModal('modal-edit-order')">Cancel</button>
        <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> Save</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit/Delete Historical Deal -->
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-receipt"></i>Edit / Delete Historical Deal</h2></div>
  <form method="post" style="padding:16px" onsubmit="return confirm('Apply this change to the historical deal? This rewrites trade history.')">
    <?= csrf_field() ?>
    <input type="hidden" name="login" value="<?= $login ?>">
    <div class="form-row">
      <div class="form-group"><label class="form-label">Deal Ticket</label><input type="number" name="deal_ticket" class="form-control" required></div>
      <div class="form-group"><label class="form-label">From Date</label><input type="date" name="deal_from" class="form-control" required value="<?= date('Y-m-d', strtotime('-30 days')) ?>"></div>
      <div class="form-group"><label class="form-label">To Date</label><input type="date" name="deal_to" class="form-control" required value="<?= date('Y-m-d') ?>"></div>
    </div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">New Profit (optional)</label><input type="number" step="0.01" name="deal_profit" class="form-control"></div>
      <div class="form-group"><label class="form-label">New Commission (optional)</label><input type="number" step="0.01" name="deal_commission" class="form-control"></div>
      <div class="form-group"><label class="form-label">New Comment (optional)</label><input type="text" name="deal_comment" class="form-control" maxlength="200"></div>
    </div>
    <div style="display:flex;gap:10px">
      <button type="submit" name="action" value="update_deal" class="btn btn-primary"><i class="fa-solid fa-save"></i> Update Deal</button>
      <button type="submit" name="action" value="delete_deal" class="btn btn-outline" style="border-color:#ef4444;color:#ef4444" onclick="return confirm('Delete this deal permanently? This cannot be undone.')"><i class="fa-solid fa-trash"></i> Delete Deal</button>
    </div>
  </form>
</div>

<?php endif; ?>

<script nonce="<?= defined('CSP_NONCE')?htmlspecialchars(CSP_NONCE,ENT_QUOTES):'' ?>">
function openEditOrder(ticket, symbol, price, sl, tp) {
  document.getElementById('eo_ticket').value = ticket;
  document.getElementById('eo_symbol').value = symbol;
  document.getElementById('eo_symbol_display').value = symbol;
  document.getElementById('eo_price').value = price || '';
  document.getElementById('eo_sl').value = sl || '';
  document.getElementById('eo_tp').value = tp || '';
  document.getElementById('modal-edit-order').classList.add('open');
}
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
