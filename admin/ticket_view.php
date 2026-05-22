<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$id = (int)($_GET['id']??0);
if (!$id) { header('Location: tickets.php'); exit; }

$ticket = dbRow("SELECT t.*,
    CASE WHEN t.user_type='client' THEN CONCAT(c.first_name,' ',c.last_name) ELSE ib.name END AS user_name,
    CASE WHEN t.user_type='client' THEN c.email ELSE ib.email END AS user_email,
    CASE WHEN t.user_type='client' THEN c.id ELSE ib.id END AS user_ref_id
  FROM crm_tickets t
  LEFT JOIN crm_clients c ON t.user_type='client' AND c.id=t.user_id
  LEFT JOIN crm_ibs ib ON t.user_type='ib' AND ib.id=t.user_id
  WHERE t.id=?",[$id]);
if (!$ticket) { header('Location: tickets.php'); exit; }
// Demo: block access to tickets belonging to real users
if (isDemoMode() && $ticket->user_type === 'client') {
    $isDemo = (bool)dbVal("SELECT is_demo FROM crm_clients WHERE id=?", [$ticket->user_id]);
    if (!$isDemo) { header('Location: tickets.php'); exit; }
}

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    if ($act==='reply') {
        $txt = trim($_POST['message']??'');
        if ($txt) {
            dbExec("INSERT INTO crm_ticket_messages (ticket_id,sender_type,sender_id,message) VALUES (?,?,?,?)",
                [$id,'admin',$admin->id,$txt]);
            dbAffect("UPDATE crm_tickets SET status='in_progress',updated_at=NOW() WHERE id=? AND status='open'",[$id]);
            notify((string)$ticket->user_type,(int)$ticket->user_id,'New Reply','Admin replied to ticket: '.e($ticket->subject));
            $msg='Reply sent.'; $msgType='success';
        }
    } elseif ($act==='status') {
        dbAffect("UPDATE crm_tickets SET status=?,updated_at=NOW() WHERE id=?",[$_POST['status']??'open',$id]);
        $ticket = dbRow("SELECT t.* FROM crm_tickets t WHERE t.id=?",[$id]);
        $msg='Status updated.'; $msgType='success';
    }
}

$messages = dbRows("SELECT m.*,
    CASE WHEN m.sender_type='admin' THEN a.name
         WHEN m.sender_type='client' THEN CONCAT(c.first_name,' ',c.last_name)
         ELSE ib.name END AS sender_name
  FROM crm_ticket_messages m
  LEFT JOIN crm_admins a ON m.sender_type='admin' AND a.id=m.sender_id
  LEFT JOIN crm_clients c ON m.sender_type='client' AND c.id=m.sender_id
  LEFT JOIN crm_ibs ib ON m.sender_type='ib' AND ib.id=m.sender_id
  WHERE m.ticket_id=? ORDER BY m.created_at ASC",[$id]);

$pageTitle='Ticket #'.$id; $pageSection='tickets';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-ticket"></i>Ticket #<?= $id ?></h1>
    <div class="breadcrumb"><a href="tickets.php">Tickets</a> / #<?= $id ?></div>
  </div>
  <div class="flex-row">
    <?= badge($ticket->status) ?>
    <form method="post" class="flex-row">
      <?= csrf_field() ?><input type="hidden" name="action" value="status">
      <select name="status" class="form-control" style="padding:6px 10px;font-size:13px">
        <option value="open"        <?= $ticket->status=='open'?'selected':'' ?>>Open</option>
        <option value="in_progress" <?= $ticket->status=='in_progress'?'selected':'' ?>>In Progress</option>
        <option value="resolved"    <?= $ticket->status=='resolved'?'selected':'' ?>>Resolved</option>
        <option value="closed"      <?= $ticket->status=='closed'?'selected':'' ?>>Closed</option>
      </select>
      <button type="submit" class="btn btn-sm btn-outline">Update</button>
    </form>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>

<!-- Ticket Info -->
<div class="card">
  <div class="card-header">
    <h2><?= e($ticket->subject) ?></h2>
    <div class="flex-row tbl-sub">
      <span>Priority: <?= badge($ticket->priority) ?></span>
      <span>From:
        <?php if($ticket->user_type==='client'): ?>
        <a href="client_view.php?id=<?= $ticket->user_ref_id ?>" style="color:var(--acc)"><?= e($ticket->user_name??'—') ?></a>
        <?php else: ?>
        <a href="ib_view.php?id=<?= $ticket->user_ref_id ?>" style="color:var(--acc)"><?= e($ticket->user_name??'—') ?></a>
        <?php endif; ?>
        (<?= e($ticket->user_email??'') ?>)
      </span>
      <span>Opened: <?= date('d M Y H:i',strtotime($ticket->created_at)) ?></span>
    </div>
  </div>

  <!-- Messages Thread -->
  <div class="msg-wrap">
    <?php foreach($messages as $m):
      $isAdmin = $m->sender_type === 'admin';
    ?>
    <div class="msg-item <?= $isAdmin?'msg-admin':'' ?>">
      <div class="msg-avatar"><?= strtoupper(substr($m->sender_name??'?',0,1)) ?></div>
      <div class="msg-body">
        <div class="msg-meta">
          <strong><?= e($m->sender_name??'Unknown') ?></strong>
          <span><?= $isAdmin?'(Admin)':'('.ucfirst($m->sender_type).')' ?></span>
          <span class="msg-time"><?= date('d M Y H:i',strtotime($m->created_at)) ?></span>
        </div>
        <div class="msg-text"><?= nl2br(e($m->message)) ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <!-- Reply Form -->
  <?php if(in_array($ticket->status,['open','in_progress'])): ?>
  <div class="card-padded" style="border-top:1px solid var(--bor)">
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="reply">
      <div class="form-group">
        <label class="form-label"><i class="fa-solid fa-reply"></i> Admin Reply</label>
        <textarea name="message" class="form-control" rows="4" placeholder="Type your reply…" required></textarea>
      </div>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Send Reply</button>
    </form>
  </div>
  <?php else: ?>
  <div class="empty" style="border-top:1px solid var(--bor)">
    <i class="fa-solid fa-lock"></i><p>Ticket is <?= $ticket->status ?>. Change status to reply.</p>
  </div>
  <?php endif; ?>
</div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
