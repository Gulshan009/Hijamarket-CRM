<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$id = (int)($_GET['id']??0);
$ticket = dbRow("SELECT * FROM crm_tickets WHERE id=? AND user_type='client' AND user_id=?",[$id,$client->id]);
if (!$ticket) { header('Location: support.php'); exit; }

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $text = trim($_POST['message']??'');
    if ($text && in_array($ticket->status,['open','in_progress'])) {
        dbExec("INSERT INTO crm_ticket_messages (ticket_id,sender_type,sender_id,message) VALUES (?,'client',?,?)",
            [$id,$client->id,$text]);
        dbAffect("UPDATE crm_tickets SET updated_at=NOW() WHERE id=?",[$id]);
        notify('admin',0,'Ticket Reply','Client '.$client->first_name.' replied to ticket #'.$id.'.');
        $msg='Reply sent.'; $msgType='success';
    }
}

$messages = dbRows("SELECT m.*,
    CASE WHEN m.sender_type='admin' THEN a.name
         ELSE CONCAT(c.first_name,' ',c.last_name) END AS sender_name
  FROM crm_ticket_messages m
  LEFT JOIN crm_admins a ON m.sender_type='admin' AND a.id=m.sender_id
  LEFT JOIN crm_clients c ON m.sender_type='client' AND c.id=m.sender_id
  WHERE m.ticket_id=? ORDER BY m.created_at ASC",[$id]);

$pageTitle='Ticket #'.$id; $pageSection='support';
ob_start(); ?>

<div class="page-hdr">
  <div><h1><i class="fa-solid fa-ticket"></i>Ticket #<?= $id ?></h1><div class="breadcrumb"><a href="support.php">Support</a> / #<?= $id ?></div></div>
  <?= badge($ticket->status) ?>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="card">
  <div class="card-header">
    <div>
      <h2><?= e($ticket->subject) ?></h2>
      <div class="tbl-sub">Priority: <?= badge($ticket->priority) ?> · Opened: <?= date('d M Y H:i',strtotime($ticket->created_at)) ?></div>
    </div>
  </div>

  <div class="msg-wrap">
    <?php foreach($messages as $m):
      $isMe = $m->sender_type === 'client';
    ?>
    <div class="msg-item <?= $isMe?'msg-me':'' ?>">
      <div class="msg-avatar" style="background:<?= $isMe?'var(--acc)':'var(--pur)' ?>"><?= strtoupper(substr($m->sender_name??'?',0,1)) ?></div>
      <div class="msg-body">
        <div class="msg-meta">
          <strong><?= e($m->sender_name??'Unknown') ?></strong>
          <span><?= $isMe?'(You)':'(Support)' ?></span>
          <span class="msg-time"><?= date('d M Y H:i',strtotime($m->created_at)) ?></span>
        </div>
        <div class="msg-text"><?= nl2br(e($m->message)) ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>

  <?php if(in_array($ticket->status,['open','in_progress'])): ?>
  <div class="card-padded" style="border-top:1px solid var(--bor)">
    <form method="post">
      <?= csrf_field() ?>
      <div class="form-group">
        <label class="form-label"><i class="fa-solid fa-reply"></i> Your Reply</label>
        <textarea name="message" class="form-control" rows="4" placeholder="Type your reply…" required></textarea>
      </div>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Send Reply</button>
    </form>
  </div>
  <?php else: ?>
  <div class="empty" style="border-top:1px solid var(--bor)">
    <i class="fa-solid fa-lock"></i>
    <p>This ticket is <?= $ticket->status ?> and no longer accepting replies.</p>
    <a href="support.php" class="btn btn-xs btn-outline">Back to Tickets</a>
  </div>
  <?php endif; ?>
</div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
