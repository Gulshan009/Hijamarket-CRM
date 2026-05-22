<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

$msg = $msgType = '';

if ($_SERVER['REQUEST_METHOD']==='POST' && csrf_check()) {
    $act = $_POST['action']??'';
    if ($act==='new_ticket') {
        $subject  = trim($_POST['subject']??'');
        $priority = $_POST['priority']??'medium';
        $message  = trim($_POST['message']??'');
        if ($subject && $message) {
            $tid = dbExec("INSERT INTO crm_tickets (user_type,user_id,subject,priority,status) VALUES ('client',?,?,'$priority','open')",
                [$client->id,$subject]);
            dbExec("INSERT INTO crm_ticket_messages (ticket_id,sender_type,sender_id,message) VALUES (?,'client',?,?)",
                [$tid,$client->id,$message]);
            notify('admin',0,'New Support Ticket','Client '.$client->first_name.' opened ticket: '.$subject);
            fireEventNotification('ticket_opened',['client_id'=>$client->id,'subject'=>$subject,'ticket_id'=>$tid]);
            if (isDemoMode()) {
                $msg = 'Your support ticket has been submitted successfully.'; $msgType = 'success';
            } else {
                header("Location: ticket_view.php?id=$tid&created=1"); exit;
            }
        } else { $msg='Subject and message are required.'; $msgType='danger'; }
    }
}

$tickets = dbRows("SELECT t.*,(SELECT COUNT(*) FROM crm_ticket_messages m WHERE m.ticket_id=t.id) AS msgs FROM crm_tickets t WHERE t.user_type='client' AND t.user_id=? ORDER BY t.updated_at DESC",[$client->id]);

$pageTitle='Support'; $pageSection='support';
ob_start(); ?>

<div class="page-hdr"><div><h1><i class="fa-solid fa-headset"></i>Support Tickets</h1></div>
  <button onclick="document.getElementById('new-ticket-modal').classList.add('open')" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New Ticket</button>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><i class="fa-solid fa-circle-info"></i><?= e($msg) ?></div><?php endif; ?>
<?php if(isset($_GET['created'])): ?><div class="alert alert-success"><i class="fa-solid fa-check-circle"></i>Ticket created! Our team will reply shortly.</div><?php endif; ?>

<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-list"></i><?= count($tickets) ?> tickets</h2></div>
  <?php if(!$tickets): ?>
  <div class="empty" style="padding:60px 20px">
    <i class="fa-solid fa-headset"></i>
    <p>No support tickets yet.</p>
    <button onclick="document.getElementById('new-ticket-modal').classList.add('open')" class="btn btn-primary" style="margin-top:12px">Open a Ticket</button>
  </div>
  <?php else: ?>
  <div class="table-wrap"><table>
    <thead><tr><th>#</th><th>Subject</th><th>Priority</th><th>Messages</th><th>Status</th><th>Last Update</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach($tickets as $t): ?><tr>
      <td class="tbl-sub"><?= $t->id ?></td>
      <td style="max-width:280px"><a href="ticket_view.php?id=<?= $t->id ?>" class="fw-600" style="color:var(--acc)"><?= e($t->subject) ?></a></td>
      <td><?= badge($t->priority) ?></td>
      <td class="tbl-center"><?= $t->msgs ?></td>
      <td><?= badge($t->status) ?></td>
      <td class="tbl-sub"><?= date('d M Y H:i',strtotime($t->updated_at)) ?></td>
      <td><a href="ticket_view.php?id=<?= $t->id ?>" class="btn btn-xs btn-outline"><i class="fa-solid fa-eye"></i> View</a></td>
    </tr><?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<!-- New Ticket Modal -->
<div class="modal-overlay" id="new-ticket-modal">
<div class="modal">
  <div class="modal-header"><h3><i class="fa-solid fa-plus-circle"></i>Open Support Ticket</h3><button class="modal-close" onclick="closeModal('new-ticket-modal')">&#x2715;</button></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="new_ticket">
    <div class="form-group"><label class="form-label">Subject *</label><input type="text" name="subject" class="form-control" required placeholder="Brief description of your issue"></div>
    <div class="form-group"><label class="form-label">Priority</label>
      <select name="priority" class="form-control">
        <option value="low">Low</option><option value="medium" selected>Medium</option><option value="high">High</option>
      </select>
    </div>
    <div class="form-group"><label class="form-label">Message *</label><textarea name="message" class="form-control" rows="5" required placeholder="Describe your issue in detail…"></textarea></div>
    <div class="modal-footer">
      <button type="button" onclick="closeModal('new-ticket-modal')" class="btn btn-outline">Cancel</button>
      <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Submit Ticket</button>
    </div>
  </form>
</div></div>

<?php $content=ob_get_clean(); include __DIR__.'/_layout.php';
