<?php
/**
 * Admin — Islamic (Swap-Free) Account Requests
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $rid    = (int)($_POST['rid'] ?? 0);
    $act    = $_POST['action'] ?? '';
    $note   = trim($_POST['admin_note'] ?? '');

    if ($rid && in_array($act, ['approve','reject'])) {
        $r = dbRow("SELECT * FROM crm_islamic_requests WHERE id=?", [$rid]);
        if ($r && $r->status === 'pending') {
            $status = $act === 'approve' ? 'approved' : 'rejected';
            dbAffect("UPDATE crm_islamic_requests SET status=?, admin_note=?, updated_at=NOW() WHERE id=?",
                [$status, $note, $rid]);

            $oldGroup = null;
            if ($status === 'approved') {
                // Capture current group so the decision can be undone via the Action Journal
                try {
                    $userInfo = apiGet("/api/User/{$r->mt5_login}");
                    $oldGroup = $userInfo['group'] ?? $userInfo['Group'] ?? null;
                } catch(\Throwable $e) { /* best-effort */ }

                // Move the account to the configured Islamic/swap-free MT5 group, if one exists
                $islamicGroup = dbVal("SELECT mt5_group FROM crm_account_groups
                    WHERE is_active=1 AND mt5_group<>'' AND (name LIKE '%islamic%' OR label LIKE '%islamic%' OR name LIKE '%swap%' OR label LIKE '%swap%')
                    LIMIT 1");
                if ($islamicGroup) {
                    try {
                        $gr = apiPut("/api/account/{$r->mt5_login}/group", ['group'=>$islamicGroup]);
                        if (!($gr['success'] ?? false)) {
                            audit($admin->id, $admin->name, 'islamic_group_change_failed', 'islamic_request', $rid,
                                'Failed to move MT5 #'.$r->mt5_login.' to swap-free group "'.$islamicGroup.'": '.($gr['error'] ?? 'unknown error'));
                        }
                    } catch(\Throwable $e) {
                        audit($admin->id, $admin->name, 'islamic_group_change_failed', 'islamic_request', $rid,
                            'Failed to move MT5 #'.$r->mt5_login.' to swap-free group "'.$islamicGroup.'": '.$e->getMessage());
                    }
                } else {
                    audit($admin->id, $admin->name, 'islamic_group_missing_config', 'islamic_request', $rid,
                        'No Islamic/swap-free MT5 group configured — MT5 #'.$r->mt5_login.' was approved but not moved automatically.');
                }
                notify('client', (int)$r->client_id, 'Islamic Account Approved',
                    'Your MT5 #'.$r->mt5_login.' has been converted to a swap-free account.');
            } else {
                notify('client', (int)$r->client_id, 'Islamic Account Request',
                    'Your swap-free account request was not approved.'.($note?' Reason: '.$note:''));
            }
            audit($admin->id, $admin->name, 'islamic_'.$act, 'islamic_request', $rid,
                ucfirst($status).' Islamic request for MT5 #'.$r->mt5_login.' (client #'.$r->client_id.')');
            record_action([
                'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
                'action_type'=>'islamic.'.$act,'entity_type'=>'islamic_request','entity_id'=>$rid,
                'mt5_login'=>(int)$r->mt5_login,
                'before_state'=>$oldGroup!==null?['group'=>$oldGroup]:null,
                'after_state'=>['status'=>$status],
            ]);
            $msg = "Request #$rid ".ucfirst($status).'.'; $msgType = 'success';
        }
    }
}

$filterStatus = $_GET['status'] ?? 'pending';
$rows = dbRows(
    "SELECT ir.*, c.first_name, c.last_name, c.email
     FROM crm_islamic_requests ir
     JOIN crm_clients c ON c.id=ir.client_id
     WHERE ".($filterStatus && $filterStatus!=='all' ? "ir.status=?" : "1=1")."
     ORDER BY ir.created_at DESC LIMIT 100",
    $filterStatus && $filterStatus!=='all' ? [$filterStatus] : []
);

$counts = [];
foreach(['pending','approved','rejected'] as $s) {
    $counts[$s] = (int)dbVal("SELECT COUNT(*) FROM crm_islamic_requests WHERE status=?", [$s]);
}

$pageTitle = 'Islamic Account Requests'; $pageSection = 'islamic_requests';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-moon"></i>Islamic Account Requests</h1>
    <div style="font-size:13px;color:var(--fg2)">Review and approve swap-free account conversion requests</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<!-- Stats + Tabs -->
<div class="stats-grid" style="grid-template-columns:repeat(3,1fr);margin-bottom:14px;max-width:500px">
  <div class="stat-card orange"><div class="val"><?= $counts['pending'] ?></div><div class="lbl">Pending</div></div>
  <div class="stat-card green"><div class="val"><?= $counts['approved'] ?></div><div class="lbl">Approved</div></div>
  <div class="stat-card red"><div class="val"><?= $counts['rejected'] ?></div><div class="lbl">Rejected</div></div>
</div>
<div style="display:flex;gap:8px;margin-bottom:14px">
  <?php foreach(['pending'=>'Pending','approved'=>'Approved','rejected'=>'Rejected','all'=>'All'] as $sv=>$sl): ?>
  <a href="?status=<?= $sv ?>" class="btn <?= $filterStatus===$sv?'btn-primary':'btn-outline' ?>" style="font-size:13px">
    <?= $sl ?><?php if(isset($counts[$sv])): ?> <span style="background:rgba(255,255,255,.18);border-radius:10px;padding:1px 7px;font-size:11px"><?= $counts[$sv] ?></span><?php endif; ?>
  </a>
  <?php endforeach; ?>
</div>

<div class="card">
<?php if(!$rows): ?>
<div class="empty"><i class="fa-solid fa-moon"></i><p>No <?= $filterStatus!=='all'?$filterStatus:'' ?> Islamic account requests.</p></div>
<?php else: ?>
<div class="table-wrap">
<table class="data-table" style="font-size:13px">
<thead><tr><th>#</th><th>Client</th><th>MT5 Login</th><th>Reason</th><th>Submitted</th><th>Status</th><th>Actions</th></tr></thead>
<tbody>
<?php foreach($rows as $r): ?>
<tr>
  <td style="color:var(--fg2);font-size:11.5px"><?= $r->id ?></td>
  <td>
    <a href="client_view.php?id=<?= $r->client_id ?>" style="color:var(--acc);font-weight:600"><?= e($r->first_name.' '.$r->last_name) ?></a>
    <div style="font-size:11px;color:var(--fg2)"><?= e($r->email) ?></div>
  </td>
  <td><code style="font-size:12px">#<?= $r->mt5_login ?></code></td>
  <td style="font-size:12px;color:var(--fg2);max-width:200px"><?= $r->reason ? e(substr($r->reason,0,80)).(strlen($r->reason)>80?'…':'') : '—' ?></td>
  <td style="font-size:11.5px;color:var(--fg2);white-space:nowrap"><?= date('d M Y', strtotime($r->created_at)) ?></td>
  <td><?= badge($r->status) ?></td>
  <td>
    <?php if($r->status === 'pending'): ?>
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <form method="post" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="approve">
        <input type="hidden" name="rid" value="<?= $r->id ?>">
        <button type="submit" class="btn btn-xs btn-success">
          <i class="fa-solid fa-check"></i> Approve
        </button>
      </form>
      <button type="button" class="btn btn-xs btn-outline" style="border-color:#ef4444;color:#ef4444"
              onclick="openReject(<?= $r->id ?>)">
        <i class="fa-solid fa-xmark"></i> Reject
      </button>
    </div>
    <?php else: ?>
    <span style="font-size:11.5px;color:var(--fg2)"><?= $r->admin_note ? e(substr($r->admin_note,0,40)) : '—' ?></span>
    <?php endif; ?>
  </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div>

<!-- Reject Modal -->
<div id="reject-modal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:9000;align-items:center;justify-content:center">
  <div style="background:var(--card);border-radius:14px;padding:24px;max-width:420px;width:100%">
    <h3 style="margin:0 0 14px"><i class="fa-solid fa-xmark-circle" style="color:#ef4444"></i> Reject Request</h3>
    <form method="post" id="reject-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reject">
      <input type="hidden" name="rid" id="reject-rid">
      <div class="form-group">
        <label class="form-label">Reason <small style="color:var(--fg2)">(sent to client)</small></label>
        <textarea name="admin_note" class="form-control" rows="3" placeholder="e.g. Account type not eligible, please contact support."></textarea>
      </div>
      <div style="display:flex;gap:10px;justify-content:flex-end">
        <button type="button" onclick="document.getElementById('reject-modal').style.display='none'" class="btn btn-outline">Cancel</button>
        <button type="submit" class="btn btn-outline" style="border-color:#ef4444;color:#ef4444"><i class="fa-solid fa-xmark"></i> Reject</button>
      </div>
    </form>
  </div>
</div>
<script nonce="<?= defined('CSP_NONCE') ? htmlspecialchars(CSP_NONCE,ENT_QUOTES) : '' ?>">
function openReject(id) {
  document.getElementById('reject-rid').value = id;
  var m = document.getElementById('reject-modal');
  m.style.display = 'flex';
  setTimeout(()=>m.querySelector('textarea').focus(), 50);
}
document.getElementById('reject-modal').addEventListener('click', function(e) {
  if (e.target === this) this.style.display = 'none';
});
</script>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
