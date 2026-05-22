<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

$pageTitle   = 'Live Chat';
$pageSection = 'live_chat';

// ── Actions ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check_ajax()) {
    $act = $_POST['action'] ?? '';
    header('Content-Type: application/json');

    if ($act === 'send_message') {
        $sid = (int)($_POST['session_id'] ?? 0);
        $msg = trim($_POST['message'] ?? '');
        if ($sid && $msg) {
            $id = dbExec("INSERT INTO crm_chat_messages (session_id,sender_type,sender_id,sender_name,message) VALUES (?,?,?,?,?)",
                [$sid, 'admin', $admin->id, $admin->name, $msg]);
            // Mark session as active and set first response time
            $sess = dbRow("SELECT * FROM crm_chat_sessions WHERE id=?", [$sid]);
            if ($sess) {
                $fp = $sess->first_response_at ? $sess->first_response_at : date('Y-m-d H:i:s');
                dbAffect("UPDATE crm_chat_sessions SET status='active', assigned_to=?, first_response_at=? WHERE id=? AND status='waiting'",
                    [$admin->id, $fp, $sid]);
                dbAffect("UPDATE crm_chat_sessions SET assigned_to=? WHERE id=? AND assigned_to=0", [$admin->id, $sid]);
                // Notify client
                notify('client', (int)$sess->client_id, 'Live Chat', 'You have a new message from support.');
            }
            echo json_encode(['success'=>true, 'id'=>$id]);
        } else {
            echo json_encode(['success'=>false]);
        }
        exit;

    } elseif ($act === 'resolve_session') {
        $sid = (int)($_POST['session_id'] ?? 0);
        if ($sid) {
            dbAffect("UPDATE crm_chat_sessions SET status='resolved', resolved_at=NOW() WHERE id=?", [$sid]);
            echo json_encode(['success'=>true]);
        } else echo json_encode(['success'=>false]);
        exit;

    } elseif ($act === 'poll_messages') {
        $sid    = (int)($_POST['session_id'] ?? 0);
        $lastId = (int)($_POST['last_id'] ?? 0);
        $msgs   = dbRows("SELECT * FROM crm_chat_messages WHERE session_id=? AND id>? ORDER BY id ASC", [$sid, $lastId]);
        dbAffect("UPDATE crm_chat_messages SET is_read=1 WHERE session_id=? AND sender_type='client' AND is_read=0", [$sid]);
        echo json_encode(['messages'=>$msgs]);
        exit;

    } elseif ($act === 'poll_sessions') {
        $_lcdemo = isDemoMode() ? ' AND c.is_demo=1' : '';
        $sessions = dbRows("SELECT s.*, c.first_name, c.last_name, c.email,
            (SELECT COUNT(*) FROM crm_chat_messages WHERE session_id=s.id AND is_read=0 AND sender_type='client') AS unread,
            (SELECT message FROM crm_chat_messages WHERE session_id=s.id ORDER BY id DESC LIMIT 1) AS last_message
            FROM crm_chat_sessions s JOIN crm_clients c ON c.id=s.client_id
            WHERE s.status IN ('waiting','active')$_lcdemo ORDER BY s.started_at DESC LIMIT 30");
        echo json_encode(['sessions'=>$sessions]);
        exit;
    }
}

$_lcdemo2 = isDemoMode() ? ' AND c.is_demo=1' : '';
// ── Initial data ────────────────────────────────────────────────────────────
$sessions = dbRows("SELECT s.*, c.first_name, c.last_name, c.email,
    (SELECT COUNT(*) FROM crm_chat_messages WHERE session_id=s.id AND is_read=0 AND sender_type='client') AS unread
    FROM crm_chat_sessions s JOIN crm_clients c ON c.id=s.client_id
    WHERE s.status IN ('waiting','active')$_lcdemo2 ORDER BY s.started_at DESC LIMIT 30");

$stats = dbRow("SELECT
    SUM(status='waiting') AS waiting,
    SUM(status='active') AS active,
    SUM(status='resolved' AND DATE(resolved_at)=CURDATE()) AS resolved_today,
    AVG(CASE WHEN first_response_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND,started_at,first_response_at) END) AS avg_response_sec
    FROM crm_chat_sessions WHERE started_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");

ob_start();
?>
<div class="page-hdr">
  <div>
    <h1><i class="fa-solid fa-comments"></i> Live Chat</h1>
    <div class="breadcrumb"><a href="index">Dashboard</a><span class="breadcrumb-sep">›</span> Support<span class="breadcrumb-sep">›</span> Live Chat</div>
  </div>
  <div style="display:flex;align-items:center;gap:8px">
    <span id="chat-status-dot" style="width:10px;height:10px;border-radius:50%;background:var(--green);box-shadow:0 0 8px rgba(5,150,105,.5)"></span>
    <span style="font-size:13px;color:var(--fg2)">Online</span>
  </div>
</div>

<!-- Stats strip -->
<div class="stats-grid" style="grid-template-columns:repeat(4,1fr);margin-bottom:20px">
  <div class="stat-card <?= (int)($stats->waiting??0)>0?'orange':'' ?>" style="padding:14px">
    <div class="val" style="font-size:22px" id="stat-waiting"><?= (int)($stats->waiting??0) ?></div>
    <div class="lbl">Waiting</div>
  </div>
  <div class="stat-card sky" style="padding:14px">
    <div class="val" style="font-size:22px" id="stat-active"><?= (int)($stats->active??0) ?></div>
    <div class="lbl">Active</div>
  </div>
  <div class="stat-card green" style="padding:14px">
    <div class="val" style="font-size:22px"><?= (int)($stats->resolved_today??0) ?></div>
    <div class="lbl">Resolved Today</div>
  </div>
  <div class="stat-card" style="padding:14px">
    <div class="val" style="font-size:22px"><?= $stats->avg_response_sec ? round($stats->avg_response_sec/60,1).'m' : '—' ?></div>
    <div class="lbl">Avg First Response</div>
  </div>
</div>

<!-- Chat interface -->
<div style="display:grid;grid-template-columns:320px 1fr;gap:16px;height:calc(100vh - 320px);min-height:400px">
  <!-- Session list -->
  <div class="card" style="padding:0;overflow:hidden;display:flex;flex-direction:column">
    <div style="padding:14px 16px;border-bottom:1px solid var(--bor);font-weight:700;font-size:13px;display:flex;justify-content:space-between;align-items:center">
      Active Sessions
      <span class="badge badge-orange badge-nd" id="unread-badge" style="display:none">0 new</span>
    </div>
    <div id="session-list" style="flex:1;overflow-y:auto">
      <?php if (!$sessions): ?>
      <div style="padding:30px;text-align:center;color:var(--fg2)">
        <i class="fa-solid fa-comments" style="font-size:32px;opacity:.2;display:block;margin-bottom:10px"></i>
        No active chats
      </div>
      <?php endif; ?>
      <?php foreach ($sessions as $s): ?>
      <div class="chat-session-item <?= $s->status==='waiting'?'waiting':'' ?>" data-id="<?= $s->id ?>"
        style="padding:12px 16px;border-bottom:1px solid var(--bor);cursor:pointer;transition:background var(--tr)"
        onclick="selectSession(<?= $s->id ?>)">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:3px">
          <strong style="font-size:13px"><?= e($s->first_name.' '.$s->last_name) ?></strong>
          <?php if ($s->unread > 0): ?><span class="badge badge-red badge-nd"><?= $s->unread ?></span><?php endif; ?>
        </div>
        <div style="font-size:11px;color:var(--fg2)"><?= e($s->email) ?> · <?= ago($s->started_at) ?></div>
        <?php if ($s->status === 'waiting'): ?>
        <span class="badge badge-orange badge-nd" style="font-size:10px;margin-top:4px">Waiting for reply</span>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <!-- Chat window -->
  <div class="card" id="chat-window" style="padding:0;display:flex;flex-direction:column">
    <div id="chat-header" style="padding:14px 20px;border-bottom:1px solid var(--bor);display:flex;justify-content:space-between;align-items:center">
      <span style="color:var(--fg2);font-size:13px">Select a conversation →</span>
    </div>
    <div id="chat-messages" style="flex:1;overflow-y:auto;padding:20px;display:flex;flex-direction:column;gap:12px">
      <div style="text-align:center;color:var(--fg2);font-size:13px;margin:auto">
        <i class="fa-solid fa-comments" style="font-size:40px;opacity:.15;display:block;margin-bottom:10px"></i>
        No conversation selected
      </div>
    </div>
    <div id="chat-input-area" style="padding:12px 16px;border-top:1px solid var(--bor);display:none">
      <div style="display:flex;gap:8px">
        <input type="text" id="chat-input" class="form-control" placeholder="Type a message…" onkeydown="if(event.key==='Enter'&&!event.shiftKey){sendMsg();event.preventDefault()}">
        <button class="btn btn-primary" onclick="sendMsg()"><i class="fa-solid fa-paper-plane"></i></button>
        <button class="btn btn-outline" id="resolve-btn" onclick="resolveSession()" title="Resolve conversation"><i class="fa-solid fa-check-double"></i></button>
      </div>
      <div style="font-size:11px;color:var(--muted);margin-top:5px">Press Enter to send · Ctrl+Enter for new line</div>
    </div>
  </div>
</div>

<script>
var _activeSession = null;
var _lastMsgId = 0;
var _pollTimer = null;
var _csrf = '<?= csrf_token() ?>';

function selectSession(sid) {
  _activeSession = sid;
  _lastMsgId = 0;
  document.querySelectorAll('.chat-session-item').forEach(el => el.style.background = '');
  var el = document.querySelector('[data-id="'+sid+'"]');
  if (el) el.style.background = 'var(--acc-g)';
  // Load messages
  var sess = <?= json_encode(array_combine(array_column($sessions,'id'),$sessions)) ?>;
  var s = sess[sid];
  if (s) {
    document.getElementById('chat-header').innerHTML =
      '<div><strong>'+s.first_name+' '+s.last_name+'</strong> <span style="font-size:11px;color:var(--fg2)">'+s.email+'</span></div>'+
      '<span class="badge '+(s.status==='waiting'?'badge-orange':'badge-green')+' badge-nd">'+s.status+'</span>';
  }
  document.getElementById('chat-input-area').style.display = 'block';
  document.getElementById('chat-messages').innerHTML = '';
  fetchMessages();
  if (_pollTimer) clearInterval(_pollTimer);
  _pollTimer = setInterval(fetchMessages, 3000);
}

function fetchMessages() {
  if (!_activeSession) return;
  var fd = new FormData();
  fd.set('action','poll_messages'); fd.set('session_id',_activeSession);
  fd.set('last_id',_lastMsgId); fd.set('_csrf',_csrf);
  fetch('live_chat',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
    if (!d.messages || !d.messages.length) return;
    var c = document.getElementById('chat-messages');
    d.messages.forEach(m => {
      _lastMsgId = Math.max(_lastMsgId, m.id);
      var isAdmin = m.sender_type !== 'client';
      var div = document.createElement('div');
      div.style.cssText = 'display:flex;flex-direction:'+(isAdmin?'row-reverse':'row')+';gap:8px;align-items:flex-end';
      div.innerHTML = '<div style="background:'+(isAdmin?'var(--acc-g)':'var(--inp)')+
        ';border:1px solid '+(isAdmin?'var(--bor-acc)':'var(--bor)')+
        ';border-radius:14px;padding:10px 14px;max-width:68%;font-size:13px;line-height:1.5">'+
        '<div style="font-weight:600;font-size:11px;color:var(--fg2);margin-bottom:4px">'+
        (isAdmin?'You':'Client')+'</div>'+
        m.message.replace(/\n/g,'<br>')+'<div style="font-size:10px;color:var(--muted);margin-top:4px;text-align:'+(isAdmin?'right':'left')+'">'+(m.sent_at||'')+'</div></div>';
      c.appendChild(div);
    });
    c.scrollTop = c.scrollHeight;
  });
}

function sendMsg() {
  if (!_activeSession) return;
  var msg = document.getElementById('chat-input').value.trim();
  if (!msg) return;
  document.getElementById('chat-input').value = '';
  var fd = new FormData();
  fd.set('action','send_message'); fd.set('session_id',_activeSession);
  fd.set('message',msg); fd.set('_csrf',_csrf);
  fetch('live_chat',{method:'POST',body:fd}).then(()=>fetchMessages());
}

function resolveSession() {
  if (!_activeSession || !confirm('Mark this conversation as resolved?')) return;
  var fd = new FormData();
  fd.set('action','resolve_session'); fd.set('session_id',_activeSession); fd.set('_csrf',_csrf);
  fetch('live_chat',{method:'POST',body:fd}).then(()=>{
    toast('Conversation resolved.','success');
    var el = document.querySelector('[data-id="'+_activeSession+'"]');
    if (el) el.remove();
    _activeSession = null;
    document.getElementById('chat-input-area').style.display = 'none';
    document.getElementById('chat-messages').innerHTML = '<div style="text-align:center;color:var(--fg2);font-size:13px;margin:auto">Conversation resolved.</div>';
  });
}

// Poll for new sessions every 10s
setInterval(function() {
  var fd = new FormData();
  fd.set('action','poll_sessions'); fd.set('_csrf',_csrf);
  fetch('live_chat',{method:'POST',body:fd}).then(r=>r.json()).then(d=>{
    if (!d.sessions) return;
    var totalUnread = d.sessions.reduce((a,s)=>a+(parseInt(s.unread)||0),0);
    var badge = document.getElementById('unread-badge');
    badge.style.display = totalUnread > 0 ? 'inline-flex' : 'none';
    badge.textContent = totalUnread + ' new';
    document.getElementById('stat-waiting').textContent = d.sessions.filter(s=>s.status==='waiting').length;
    document.getElementById('stat-active').textContent  = d.sessions.filter(s=>s.status==='active').length;
  });
}, 10000);
</script>
<?php
$content = ob_get_clean();
include __DIR__.'/_layout.php';
