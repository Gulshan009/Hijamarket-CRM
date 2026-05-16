<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $title   = trim($_POST['title']??'');
    $message = trim($_POST['message']??'');
    $target  = $_POST['target']??'all_clients';
    $link    = trim($_POST['link']??'');
    // Restrict link to http/https/relative paths only — block javascript: and other dangerous schemes
    if ($link !== '' && !preg_match('#^(https?://|/)#i', $link)) {
        $link = '';
    }

    if (!$title || !$message) { $msg='Title and message required.'; $msgType='danger'; }
    else {
        $recipients=0;
        if (in_array($target,['all_clients','active_clients','all'])) {
            $cond = $target==='active_clients' ? "WHERE status='active'" : '';
            $clients=dbRows("SELECT id FROM crm_clients $cond");
            foreach($clients as $c) {
                notify('client',(int)$c->id,$title,$message,$link?:'');
                $recipients++;
            }
        }
        if (in_array($target,['all_ibs','active_ibs','all'])) {
            $cond = $target==='active_ibs' ? "WHERE status='active'" : '';
            $ibs=dbRows("SELECT id FROM crm_ibs $cond");
            foreach($ibs as $ib) {
                notify('ib',(int)$ib->id,$title,$message,$link?:'');
                $recipients++;
            }
        }
        dbExec("INSERT INTO crm_mass_notifications (title,message,target,sent_by,recipients_count) VALUES (?,?,?,?,?)",
            [$title,$message,$target,$admin->id,$recipients]);
        audit($admin->id,$admin->name,'broadcast_sent','notification',0,"'$title' to $target ($recipients recipients)");
        $msg="Broadcast sent to $recipients recipients."; $msgType='success';
    }
}

$history = dbRows("SELECT n.*,a.name AS admin_name FROM crm_mass_notifications n LEFT JOIN crm_admins a ON a.id=n.sent_by ORDER BY n.created_at DESC LIMIT 30");

$pageTitle='Broadcast'; $pageSection='broadcast';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-bullhorn"></i>Broadcast Notifications</h1>
    <div class="breadcrumb">Send mass notifications to clients and IB partners</div></div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

<div class="grid-2" style="gap:18px;align-items:start">

<!-- Send Form -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-paper-plane"></i>Send Broadcast</h2></div>
  <div class="card-body">
    <form method="POST">
      <?= csrf_field() ?>
      <div class="form-group"><label>Target Audience *</label>
        <select name="target" class="form-control">
          <option value="all_clients">All Clients</option>
          <option value="active_clients">Active Clients Only</option>
          <option value="all_ibs">All IB Partners</option>
          <option value="active_ibs">Active IB Partners Only</option>
          <option value="all">Everyone (Clients + IBs)</option>
        </select>
      </div>
      <div class="flex-row tbl-sub" style="margin-bottom:12px">
        <span><i class="fa-solid fa-users"></i> <?= (int)dbVal("SELECT COUNT(*) FROM crm_clients") ?> clients</span>
        <span><i class="fa-solid fa-handshake"></i> <?= (int)dbVal("SELECT COUNT(*) FROM crm_ibs") ?> IBs</span>
      </div>
      <div class="form-group"><label>Title *</label><input name="title" class="form-control" placeholder="e.g. Important: Account Maintenance" required></div>
      <div class="form-group"><label>Message *</label><textarea name="message" class="form-control" rows="5" placeholder="Write your announcement…" required></textarea></div>
      <div class="form-group"><label>Link (optional)</label><input name="link" class="form-control" placeholder="e.g. deposit.php or https://..."></div>
      <button class="btn btn-primary btn-block" type="submit" onclick="return confirm('Send this broadcast?')"><i class="fa-solid fa-paper-plane"></i> Send Broadcast</button>
    </form>
  </div>
</div>

<!-- History -->
<div class="card" style="margin-bottom:0">
  <div class="card-header"><h2><i class="fa-solid fa-history"></i>Broadcast History</h2></div>
  <?php if(!$history): ?>
    <div class="empty"><i class="fa-solid fa-bullhorn"></i><p>No broadcasts sent yet.</p></div>
  <?php else: ?>
  <div style="display:flex;flex-direction:column;gap:0">
    <?php foreach($history as $h): ?>
    <div class="notif-item">
      <div class="notif-body">
        <div class="fw-600" style="margin-bottom:3px"><?= e($h->title) ?></div>
        <div class="tbl-sub" style="margin-bottom:6px"><?= e(substr($h->message,0,100)).(strlen($h->message)>100?'…':'') ?></div>
        <div class="flex-row tbl-sub">
          <span><i class="fa-solid fa-users"></i> <?= $h->recipients_count ?> recipients</span>
          <span><i class="fa-solid fa-tag"></i> <?= e($h->target) ?></span>
          <span>by <?= e($h->admin_name??'System') ?></span>
        </div>
      </div>
      <div class="tbl-sub" style="white-space:nowrap"><?= ago($h->created_at) ?></div>
    </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div>

</div>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
