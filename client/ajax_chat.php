<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();

header('Content-Type: application/json');
if (!csrf_check_ajax()) { echo json_encode(['error'=>'csrf']); exit; }

$act = $_POST['action'] ?? '';

if ($act === 'open_chat') {
    // Create or resume chat session
    try {
        $existing = dbRow("SELECT id FROM crm_chat_sessions WHERE client_id=? AND status IN ('waiting','active') ORDER BY started_at DESC LIMIT 1", [$client->id]);
        if ($existing) {
            echo json_encode(['session_id' => $existing->id]);
        } else {
            $id = dbExec("INSERT INTO crm_chat_sessions (client_id, status) VALUES (?, 'waiting')", [$client->id]);
            // Add automatic greeting
            $greeting = setting('live_chat_greeting', 'Hi! How can we help you today?');
            dbExec("INSERT INTO crm_chat_messages (session_id,sender_type,sender_name,message) VALUES (?,'bot','Support Bot',?)", [$id, $greeting]);
            notify('admin', 0, 'New Chat', ($client->first_name.' '.$client->last_name).' started a live chat.', 'live_chat');
            echo json_encode(['session_id' => $id]);
        }
    } catch (\Throwable $e) {
        echo json_encode(['error' => 'chat_unavailable']);
    }
    exit;

} elseif ($act === 'send_message') {
    $sid = (int)($_POST['session_id'] ?? 0);
    $msg = trim($_POST['message'] ?? '');
    if (!$sid || !$msg) { echo json_encode(['success'=>false]); exit; }
    try {
        $sess = dbRow("SELECT * FROM crm_chat_sessions WHERE id=? AND client_id=?", [$sid, $client->id]);
        if (!$sess) { echo json_encode(['error'=>'not_found']); exit; }
        dbExec("INSERT INTO crm_chat_messages (session_id,sender_type,sender_id,sender_name,message) VALUES (?,?,?,?,?)",
            [$sid, 'client', $client->id, $client->first_name.' '.$client->last_name, $msg]);
        echo json_encode(['success'=>true]);
    } catch (\Throwable $e) {
        echo json_encode(['success'=>false]);
    }
    exit;

} elseif ($act === 'get_messages') {
    $sid    = (int)($_POST['session_id'] ?? 0);
    $lastId = (int)($_POST['last_id'] ?? 0);
    try {
        $sess = dbRow("SELECT * FROM crm_chat_sessions WHERE id=? AND client_id=?", [$sid, $client->id]);
        if (!$sess) { echo json_encode(['messages'=>[]]); exit; }
        $msgs = dbRows("SELECT id,sender_type,sender_name,message,sent_at,is_read FROM crm_chat_messages WHERE session_id=? AND id>? ORDER BY id ASC LIMIT 50", [$sid, $lastId]);
        $unread = (int)dbVal("SELECT COUNT(*) FROM crm_chat_messages WHERE session_id=? AND sender_type='admin' AND is_read=0", [$sid]);
        dbAffect("UPDATE crm_chat_messages SET is_read=1 WHERE session_id=? AND sender_type='admin' AND is_read=0", [$sid]);
        echo json_encode(['messages'=>$msgs,'unread'=>$unread]);
    } catch (\Throwable $e) {
        echo json_encode(['messages'=>[],'unread'=>0]);
    }
    exit;
}

echo json_encode(['error'=>'unknown_action']);
