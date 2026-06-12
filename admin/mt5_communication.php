<?php
/**
 * Admin — MT5 Communication
 * Send internal MT5 mail to a specific account, or broadcast a news item
 * to all clients on the trading server.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$msg = $msgType = '';
$tab = $_GET['tab'] ?? 'mail';
if (!in_array($tab, ['mail','news'], true)) $tab = 'mail';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check()) {
    $act = $_POST['action'] ?? '';

    if ($act === 'send_mail') {
        $tab = 'mail';
        $toLogin = (int)($_POST['to_login'] ?? 0);
        $subject = trim($_POST['subject'] ?? '');
        $message = trim($_POST['message'] ?? '');
        if (!$toLogin || $subject === '' || $message === '') {
            $msg = 'Login, subject and message are all required.'; $msgType = 'danger';
        } else {
            $res = apiPost('/api/communication/mail/send', [
                'toLogin' => $toLogin, 'subject' => $subject, 'message' => $message,
            ]);
            if ($res['success'] ?? false) {
                audit($admin->id, $admin->name, 'send_mt5_mail', 'mt5_account', $toLogin, "Subject: $subject");
                $msg = "Mail sent to account #$toLogin."; $msgType = 'success';
            } else {
                $msg = 'Failed to send mail: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
            }
        }

    } elseif ($act === 'send_news') {
        $tab = 'news';
        $subject  = trim($_POST['subject'] ?? '');
        $body     = trim($_POST['body'] ?? '');
        $category = trim($_POST['category'] ?? 'general');
        $language = trim($_POST['language'] ?? 'EN');
        if ($subject === '' || $body === '') {
            $msg = 'Subject and body are required.'; $msgType = 'danger';
        } else {
            $res = apiPost('/api/communication/news/send', [
                'subject' => $subject, 'body' => $body, 'category' => $category, 'language' => $language,
            ]);
            if ($res['success'] ?? false) {
                audit($admin->id, $admin->name, 'broadcast_mt5_news', 'mt5_news', 0, "Subject: $subject");
                $msg = 'News broadcast sent.'; $msgType = 'success';
            } else {
                $msg = 'Failed to send news: '.($res['error'] ?? 'Unknown error'); $msgType = 'danger';
            }
        }
    }
}

$pageTitle = 'MT5 Communication'; $pageSection = 'mt5_communication';
ob_start(); ?>

<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-tower-broadcast"></i> MT5 Communication</h1>
    <div class="breadcrumb">Send internal mail to a trading account, or broadcast news to all clients</div>
  </div>
</div>

<?php if($msg): ?><div class="alert alert-<?= $msgType ?>"><?= e($msg) ?></div><?php endif; ?>

<div class="tabs" style="margin-bottom:16px">
  <a href="?tab=mail" class="tab <?= $tab==='mail'?'active':'' ?>"><i class="fa-solid fa-envelope"></i> Internal Mail</a>
  <a href="?tab=news" class="tab <?= $tab==='news'?'active':'' ?>"><i class="fa-solid fa-newspaper"></i> News Broadcast</a>
</div>

<?php if ($tab === 'mail'): ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-envelope"></i>Send Internal Mail</h2></div>
  <form method="post" style="padding:16px;max-width:600px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="send_mail">
    <div class="form-group">
      <label class="form-label">MT5 Login</label>
      <input type="number" name="to_login" class="form-control" required placeholder="e.g. 1200123">
    </div>
    <div class="form-group">
      <label class="form-label">Subject</label>
      <input type="text" name="subject" class="form-control" required maxlength="200">
    </div>
    <div class="form-group">
      <label class="form-label">Message</label>
      <textarea name="message" class="form-control" rows="6" required maxlength="2000"></textarea>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Send Mail</button>
  </form>
</div>
<?php else: ?>
<div class="card">
  <div class="card-header"><h2><i class="fa-solid fa-newspaper"></i>Broadcast News</h2></div>
  <form method="post" style="padding:16px;max-width:600px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="send_news">
    <div class="form-group">
      <label class="form-label">Subject</label>
      <input type="text" name="subject" class="form-control" required maxlength="200">
    </div>
    <div class="form-group">
      <label class="form-label">Body</label>
      <textarea name="body" class="form-control" rows="6" required maxlength="4000"></textarea>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label class="form-label">Category</label>
        <input type="text" name="category" class="form-control" value="general" maxlength="50">
      </div>
      <div class="form-group">
        <label class="form-label">Language</label>
        <input type="text" name="language" class="form-control" value="EN" maxlength="10" style="text-transform:uppercase">
      </div>
    </div>
    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-bullhorn"></i> Broadcast News</button>
  </form>
</div>
<?php endif; ?>

<?php $content = ob_get_clean(); include __DIR__.'/_layout.php';
