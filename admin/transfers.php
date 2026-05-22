<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';

    if ($act==='create_transfer') {
        $fromClientId = (int)($_POST['from_client_id']??0);
        $toClientId   = (int)($_POST['to_client_id']??0);
        $amount       = abs((float)($_POST['amount']??0));
        $currency     = trim($_POST['currency']??'USD');
        $note         = trim($_POST['note']??'');

        if (!$fromClientId || !$toClientId) { $msg='Both sender and recipient are required.'; $msgType='danger'; }
        elseif ($fromClientId === $toClientId) { $msg='Sender and recipient must be different.'; $msgType='danger'; }
        elseif ($amount <= 0) { $msg='Amount must be greater than 0.'; $msgType='danger'; }
        else {
            $_tcl = isDemoMode() ? ' AND is_demo=1' : '';
            $from = dbRow("SELECT id,first_name,last_name,email FROM crm_clients WHERE id=? AND status='active'$_tcl",[$fromClientId]);
            $to   = dbRow("SELECT id,first_name,last_name,email FROM crm_clients WHERE id=? AND status='active'$_tcl",[$toClientId]);
            if (!$from || !$to) { $msg='One or both clients not found or not active.'; $msgType='danger'; }
            else {
                dbExec("INSERT INTO crm_exchanges (client_id,from_currency,to_currency,from_amount,to_amount,rate,markup_pct,commission,status,performed_by,notes)
                        VALUES (?,?,?,?,?,1,0,0,'completed',?,?)",
                    [$fromClientId,$currency,$currency,$amount,$amount,$admin->id,"Internal transfer to #{$toClientId} ({$to->first_name} {$to->last_name}): $note"]);
                $transferId = dbVal("SELECT LAST_INSERT_ID()");
                // Record in exchange table with negative/positive entries; use balance_ops for both
                dbExec("INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,comment,performed_by,status)
                        VALUES (?,0,'withdraw',?,?,?,'ok')",
                    [$fromClientId,$amount,"Internal transfer OUT to #{$toClientId} {$to->first_name}: $note",$admin->id]);
                dbExec("INSERT INTO crm_balance_ops (client_id,mt5_login,op_type,amount,comment,performed_by,status)
                        VALUES (?,0,'deposit',?,?,?,'ok')",
                    [$toClientId,$amount,"Internal transfer IN from #{$fromClientId} {$from->first_name}: $note",$admin->id]);
                notify('client',$fromClientId,'Transfer Sent',"$".number_format($amount,2)." $currency has been transferred to {$to->first_name} {$to->last_name}.");
                notify('client',$toClientId,'Transfer Received',"$".number_format($amount,2)." $currency has been received from {$from->first_name} {$from->last_name}.");
                audit($admin->id,$admin->name,'INTERNAL_TRANSFER','client',$fromClientId,"Transfer $amount $currency from #{$fromClientId} to #{$toClientId}");
                $msg="Transfer of $".number_format($amount,2)." $currency from {$from->first_name} to {$to->first_name} completed.";
                $msgType='success';
            }
        }
    }
}

$page    = max(1,(int)($_GET['page']??1));
$perPage = 30;
$search  = trim($_GET['q']??'');

$_dtc = isDemoMode() ? ' AND c.is_demo=1' : '';
$_dtcs = isDemoMode() ? " AND client_id IN (SELECT id FROM crm_clients WHERE is_demo=1)" : '';
// Internal transfers are stored as exchange records with from_currency=to_currency and admin performed_by
$where = ["e.from_currency=e.to_currency","e.performed_by IS NOT NULL","e.notes LIKE 'Internal transfer%'"]; $params=[];
if (isDemoMode()) { $where[]='c.is_demo=1'; }
if ($search) { $where[]='(c.first_name LIKE ? OR c.last_name LIKE ? OR c.email LIKE ?)'; $s="%$search%"; $params=[$s,$s,$s]; }
$whereStr = implode(' AND ',$where);

$total     = (int)dbVal("SELECT COUNT(*) FROM crm_exchanges e LEFT JOIN crm_clients c ON c.id=e.client_id WHERE $whereStr",$params);
$transfers = dbRows("SELECT e.*,c.first_name,c.last_name,c.email,a.name AS admin_name
                     FROM crm_exchanges e
                     LEFT JOIN crm_clients c ON c.id=e.client_id
                     LEFT JOIN crm_admins a ON a.id=e.performed_by
                     WHERE $whereStr ORDER BY e.created_at DESC LIMIT $perPage OFFSET ".(($page-1)*$perPage),$params);
$pages     = max(1,ceil($total/$perPage));

$totalVol  = (float)dbVal("SELECT COALESCE(SUM(from_amount),0) FROM crm_exchanges WHERE from_currency=to_currency AND performed_by IS NOT NULL AND notes LIKE 'Internal transfer%'$_dtcs");
$todayVol  = (float)dbVal("SELECT COALESCE(SUM(from_amount),0) FROM crm_exchanges WHERE from_currency=to_currency AND performed_by IS NOT NULL AND notes LIKE 'Internal transfer%' AND DATE(created_at)=CURDATE()$_dtcs");
$_demoClientFilter = isDemoMode() ? ' AND is_demo=1' : '';
$recentClients = dbRows("SELECT id,first_name,last_name,email FROM crm_clients WHERE status='active'$_demoClientFilter ORDER BY last_login DESC LIMIT 200");

$pageTitle='Internal Transfers'; $pageSection='transfers';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-arrows-left-right-to-line"></i>Internal Transfers</h1>
    <div class="breadcrumb">Admin-initiated fund transfers between clients within the platform</div>
  </div>
  <button onclick="document.getElementById('transfer-modal').classList.add('open')" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New Transfer</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:16px">
  <div class="stat-card green"><div class="val"><?= number_format($total) ?></div><div class="lbl">Total Transfers</div></div>
  <div class="stat-card"><div class="val"><?= money($totalVol) ?></div><div class="lbl">Total Volume</div></div>
  <div class="stat-card orange"><div class="val"><?= money($todayVol) ?></div><div class="lbl">Today's Volume</div></div>
</div>

<div class="card" style="padding:0">
  <div class="card-header" style="padding:12px 18px">
    <h2><i class="fa-solid fa-list"></i>Transfer History</h2>
    <form method="get" style="display:flex;gap:6px">
      <input type="text" name="q" class="form-control form-control-sm" placeholder="Search client…" value="<?= e($search) ?>" style="width:200px">
      <button class="btn btn-sm btn-outline"><i class="fa-solid fa-search"></i></button>
      <?php if($search): ?><a href="transfers" class="btn btn-sm btn-outline">Clear</a><?php endif; ?>
    </form>
  </div>
  <?php if(!$transfers): ?>
  <div class="empty" style="padding:40px"><i class="fa-solid fa-arrows-left-right-to-line"></i><p>No transfers found.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="data-table">
    <thead><tr><th>Date</th><th>From Client</th><th>Amount</th><th>Currency</th><th>Notes</th><th>By</th></tr></thead>
    <tbody>
    <?php foreach($transfers as $t): ?>
    <tr>
      <td style="font-size:12px;color:var(--fg2)"><?= date('d M Y H:i',strtotime($t->created_at)) ?></td>
      <td><a href="client_view.php?id=<?= $t->client_id ?>" style="color:var(--acc)"><?= e($t->first_name.' '.$t->last_name) ?></a><div style="font-size:11px;color:var(--fg2)"><?= e($t->email) ?></div></td>
      <td class="text-green" style="font-weight:600"><?= money($t->from_amount) ?></td>
      <td><?= e($t->from_currency) ?></td>
      <td style="font-size:12px;color:var(--fg2)"><?= e(mb_strimwidth($t->notes??'',0,60,'…')) ?></td>
      <td style="font-size:12px"><?= e($t->admin_name??'System') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?php if($pages>1): ?>
  <div style="display:flex;justify-content:center;gap:5px;padding:14px">
    <?php for($p=1;$p<=$pages;$p++): ?>
    <a href="?q=<?= urlencode($search) ?>&page=<?= $p ?>" class="btn btn-sm <?= $p===$page?'btn-primary':'btn-outline' ?>"><?= $p ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Create Transfer Modal -->
<div class="modal-overlay" id="transfer-modal">
<div class="modal" style="max-width:480px">
  <div class="modal-header"><h3><i class="fa-solid fa-arrows-left-right-to-line"></i>New Internal Transfer</h3><button onclick="this.closest('.modal-overlay').classList.remove('open')" class="modal-close">✕</button></div>
  <form method="post" style="padding:0 18px 18px">
    <?= csrf_field() ?><input type="hidden" name="action" value="create_transfer">
    <div class="alert" style="margin:16px 0;background:rgba(108,140,255,.08);border-color:rgba(108,140,255,.25);font-size:12.5px">
      <i class="fa-solid fa-circle-info"></i> This records the transfer and notifies both clients. It does NOT move actual MT5 balance — use Balance Ops for MT5-linked accounts.
    </div>
    <div class="form-group">
      <label class="form-label">From Client (Sender)</label>
      <input type="number" name="from_client_id" class="form-control" placeholder="Enter client ID" required>
    </div>
    <div class="form-group">
      <label class="form-label">To Client (Recipient)</label>
      <input type="number" name="to_client_id" class="form-control" placeholder="Enter client ID" required>
    </div>
    <div class="form-row">
      <div class="form-group"><label class="form-label">Amount</label><input type="number" name="amount" class="form-control" min="0.01" step="0.01" required></div>
      <div class="form-group"><label class="form-label">Currency</label>
        <select name="currency" class="form-control">
          <option>USD</option><option>EUR</option><option>GBP</option><option>USDT</option><option>BTC</option>
        </select>
      </div>
    </div>
    <div class="form-group"><label class="form-label">Note <small style="color:var(--fg2)">(optional)</small></label><textarea name="note" class="form-control" rows="2" placeholder="Reason for transfer…"></textarea></div>
    <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-arrows-left-right-to-line"></i> Execute Transfer</button>
  </form>
</div>
</div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
