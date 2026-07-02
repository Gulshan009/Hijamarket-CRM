<?php
/**
 * Admin AJAX: MT5 account operations.
 * Actions: reset_password, reset_investor_password, change_leverage, change_group, flag_client, unflag_client, add_tag, remove_tag, save_note
 * Called via fetch() / XHR from admin pages — returns JSON.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_once __DIR__.'/../includes/action_journal.php';
$admin = require_admin();

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['ok'=>false,'msg'=>'Method not allowed']); exit; }
if (!csrf_check_ajax()) { http_response_code(403); echo json_encode(['ok'=>false,'msg'=>'CSRF token mismatch']); exit; }
if (isDemoMode()) { echo json_encode(['ok'=>true,'msg'=>'(Demo) Operation simulated.']); exit; }

$action   = $_POST['action'] ?? '';
$clientId = (int)($_POST['client_id'] ?? 0);

// ── Direct MT5 password reset (any MT5 login, no client required) ────────────
if ($action === 'reset_mt5_password_direct') {
    $mt5Login = (int)($_POST['mt5_login'] ?? 0);
    $pw       = trim($_POST['password'] ?? '');
    $pwType   = in_array($_POST['pw_type'] ?? '', ['master','investor']) ? $_POST['pw_type'] : 'master';
    if ($mt5Login < 1) { echo json_encode(['ok'=>false,'msg'=>'Invalid MT5 login number']); exit; }
    if (strlen($pw) < 8) { echo json_encode(['ok'=>false,'msg'=>'Password must be at least 8 characters']); exit; }
    if ($pwType === 'master' && (!preg_match('/[A-Z]/', $pw) || !preg_match('/[0-9]/', $pw))) {
        echo json_encode(['ok'=>false,'msg'=>'Main password must contain at least one uppercase letter and one digit']); exit;
    }
    $res = apiPost("/api/User/{$mt5Login}/password/{$pwType}", ['password' => $pw]);
    if ($res['success'] ?? false) {
        // Store the new password
        $pwCol = $pwType === 'investor' ? 'investor_password' : 'master_password';
        dbAffect("UPDATE crm_client_accounts SET $pwCol=? WHERE mt5_login=?", [$pw, $mt5Login]);
        $linked = dbRow("SELECT id FROM crm_clients WHERE mt5_login=?", [$mt5Login]);
        if (!$linked) {
            // Also check crm_client_accounts
            $linked = dbRow("SELECT client_id AS id FROM crm_client_accounts WHERE mt5_login=? LIMIT 1", [$mt5Login]);
        }
        audit($admin->id, $admin->name, 'MT5_PASSWORD_RESET_DIRECT', 'account', $mt5Login,
            "MT5 #{$mt5Login} {$pwType} password reset by admin");
        if ($linked) logClientEvent((int)$linked->id, 'MT5_PASSWORD_RESET',
            "Admin {$admin->name} reset MT5 #{$mt5Login} {$pwType} password", $admin->id);
        record_action([
            'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
            'action_type'=>'account.password_reset','entity_type'=>'account','entity_id'=>$mt5Login,
            'mt5_login'=>$mt5Login,
            'after_state'=>['pwType'=>$pwType],
            'reversible'=>false,
        ]);
        echo json_encode(['ok'=>true,'msg'=>ucfirst($pwType).' password reset successfully for MT5 #'.$mt5Login]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>$res['error']??$res['message']??'MT5 API error']);
    }
    exit;
}

// Validate client exists (for all other actions)
if ($clientId < 1) { echo json_encode(['ok'=>false,'msg'=>'Invalid client ID']); exit; }
$client = dbRow("SELECT * FROM crm_clients WHERE id=?", [$clientId]);
if (!$client) { echo json_encode(['ok'=>false,'msg'=>'Client not found']); exit; }

// Helper: resolve which MT5 login to use — explicit param or fall back to client's primary
function resolveLogin($client, $clientId) {
    $explicitLogin = (int)($_POST['mt5_login'] ?? 0);
    if ($explicitLogin) {
        // Validate it belongs to this client
        $valid = dbRow("SELECT 1 FROM crm_client_accounts WHERE client_id=? AND mt5_login=?", [$clientId, $explicitLogin]);
        if ($valid) return $explicitLogin;
        // Also check legacy primary
        if ((int)$client->mt5_login === $explicitLogin) return $explicitLogin;
    }
    return (int)$client->mt5_login;
}

// ── Password reset (main) ─────────────────────────────────────────
if ($action === 'reset_password') {
    $login = resolveLogin($client, $clientId);
    if (!$login) { echo json_encode(['ok'=>false,'msg'=>'No MT5 account linked']); exit; }
    $pw = trim($_POST['password'] ?? '');
    if (strlen($pw) < 8) { echo json_encode(['ok'=>false,'msg'=>'Password must be at least 8 characters']); exit; }
    if (!preg_match('/[A-Z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
        echo json_encode(['ok'=>false,'msg'=>'Password must contain uppercase and a digit']); exit;
    }
    $res = apiPost("/api/User/{$login}/password/master", ['password'=>$pw]);
    if ($res['success']??false) {
        // Store the new password
        dbAffect("UPDATE crm_client_accounts SET master_password=? WHERE client_id=? AND mt5_login=?", [crmEncrypt($pw), $clientId, $login]);
        audit($admin->id, $admin->name, 'MT5_PASSWORD_RESET', 'client', $clientId, "MT5 login {$login} — main password reset");
        logClientEvent($clientId, 'MT5_PASSWORD_RESET', "Admin {$admin->name} reset MT5 #{$login} main password", $admin->id);
        record_action([
            'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
            'action_type'=>'account.password_reset','entity_type'=>'client','entity_id'=>$clientId,
            'mt5_login'=>$login,
            'after_state'=>['pwType'=>'master'],
            'reversible'=>false,
        ]);
        echo json_encode(['ok'=>true,'msg'=>"Main password reset successfully for MT5 #$login"]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>$res['error']??'MT5 API error']);
    }
    exit;
}

// ── Investor password reset ───────────────────────────────────────
if ($action === 'reset_investor_password') {
    $login = resolveLogin($client, $clientId);
    if (!$login) { echo json_encode(['ok'=>false,'msg'=>'No MT5 account linked']); exit; }
    $pw = trim($_POST['password'] ?? '');
    if (strlen($pw) < 8) { echo json_encode(['ok'=>false,'msg'=>'Password must be at least 8 characters']); exit; }
    $res = apiPost("/api/User/{$login}/password/investor", ['password'=>$pw]);
    if ($res['success']??false) {
        // Store the new password
        dbAffect("UPDATE crm_client_accounts SET investor_password=? WHERE client_id=? AND mt5_login=?", [crmEncrypt($pw), $clientId, $login]);
        audit($admin->id, $admin->name, 'MT5_INVESTOR_PASS_RESET', 'client', $clientId, "MT5 login {$login} — investor password reset");
        logClientEvent($clientId, 'MT5_INVESTOR_PASS_RESET', "Admin {$admin->name} reset MT5 #{$login} investor password", $admin->id);
        record_action([
            'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
            'action_type'=>'account.password_reset','entity_type'=>'client','entity_id'=>$clientId,
            'mt5_login'=>$login,
            'after_state'=>['pwType'=>'investor'],
            'reversible'=>false,
        ]);
        echo json_encode(['ok'=>true,'msg'=>"Investor password reset successfully for MT5 #$login"]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>$res['error']??'MT5 API error']);
    }
    exit;
}

// ── Leverage change ───────────────────────────────────────────────
if ($action === 'change_leverage') {
    $login = resolveLogin($client, $clientId);
    if (!$login) { echo json_encode(['ok'=>false,'msg'=>'No MT5 account linked']); exit; }
    $leverage = (int)($_POST['leverage'] ?? 0);
    if ($leverage < 1 || $leverage > 2000) { echo json_encode(['ok'=>false,'msg'=>'Leverage must be between 1 and 2000']); exit; }
    $oldLeverage = null;
    try {
        $userInfo = apiGet("/api/User/{$login}");
        $oldLeverage = $userInfo['leverage'] ?? $userInfo['Leverage'] ?? null;
    } catch(\Throwable $e) { /* best-effort */ }
    $res = apiPut("/api/User/{$login}", ['leverage'=>$leverage]);
    if ($res['success']??false) {
        audit($admin->id, $admin->name, 'MT5_LEVERAGE_CHANGE', 'client', $clientId, "MT5 login {$login} — leverage set to 1:{$leverage}");
        logClientEvent($clientId, 'LEVERAGE_CHANGED', "Admin {$admin->name} changed MT5 #{$login} leverage to 1:{$leverage}", $admin->id);
        record_action([
            'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
            'action_type'=>'account.change_leverage','entity_type'=>'client','entity_id'=>$clientId,
            'mt5_login'=>$login,
            'before_state'=>$oldLeverage!==null?['leverage'=>$oldLeverage]:null,
            'after_state'=>['leverage'=>$leverage],
            'reversible'=>$oldLeverage!==null,
        ]);
        // Update leverage_requests if one was pending for this login
        dbAffect("UPDATE crm_leverage_requests SET status='approved',admin_note=?,processed_by=?,processed_at=NOW() WHERE client_id=? AND mt5_login=? AND status='pending'",
            ["Approved — leverage set to 1:$leverage by admin", $admin->id, $clientId, $login]);
        echo json_encode(['ok'=>true,'msg'=>"Leverage changed to 1:$leverage on MT5 #$login"]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>$res['error']??'MT5 API error']);
    }
    exit;
}

// ── MT5 Group change ──────────────────────────────────────────────
if ($action === 'change_group') {
    $login = resolveLogin($client, $clientId);
    if (!$login) { echo json_encode(['ok'=>false,'msg'=>'No MT5 account linked']); exit; }
    $group = trim($_POST['group'] ?? '');
    if (!$group) { echo json_encode(['ok'=>false,'msg'=>'Group is required']); exit; }
    $oldGroup = null;
    try {
        $userInfo = apiGet("/api/User/{$login}");
        $oldGroup = $userInfo['group'] ?? $userInfo['Group'] ?? null;
    } catch(\Throwable $e) { /* best-effort */ }
    $res = apiPut("/api/User/{$login}", ['group'=>$group]);
    if ($res['success']??false) {
        // Update both tables
        dbAffect("UPDATE crm_client_accounts SET mt5_group=? WHERE client_id=? AND mt5_login=?", [$group, $clientId, $login]);
        if ((int)$client->mt5_login === $login) {
            dbAffect("UPDATE crm_clients SET mt5_group=? WHERE id=?", [$group, $clientId]);
        }
        audit($admin->id, $admin->name, 'MT5_GROUP_CHANGE', 'client', $clientId, "MT5 login {$login} — moved to group '$group'");
        logClientEvent($clientId, 'GROUP_CHANGED', "Admin {$admin->name} moved MT5 #{$login} to group '$group'", $admin->id);
        record_action([
            'actor_type'=>'admin','actor_id'=>$admin->id,'actor_name'=>$admin->name,
            'action_type'=>'account.change_group','entity_type'=>'client','entity_id'=>$clientId,
            'mt5_login'=>$login,
            'before_state'=>$oldGroup!==null?['group'=>$oldGroup]:null,
            'after_state'=>['group'=>$group],
            'reversible'=>$oldGroup!==null,
        ]);
        echo json_encode(['ok'=>true,'msg'=>"MT5 #$login moved to group: $group"]);
    } else {
        echo json_encode(['ok'=>false,'msg'=>$res['error']??'MT5 API error']);
    }
    exit;
}

// ── Flag / Unflag client ──────────────────────────────────────────
if ($action === 'flag_client') {
    $reason = trim($_POST['reason'] ?? '');
    dbAffect("UPDATE crm_clients SET is_flagged=1,flag_reason=? WHERE id=?", [$reason, $clientId]);
    audit($admin->id, $admin->name, 'CLIENT_FLAGGED', 'client', $clientId, "Flagged: $reason");
    logClientEvent($clientId, 'FLAGGED', "Admin {$admin->name} flagged client: $reason", $admin->id);
    echo json_encode(['ok'=>true,'msg'=>'Client flagged']);
    exit;
}
if ($action === 'unflag_client') {
    dbAffect("UPDATE crm_clients SET is_flagged=0,flag_reason='' WHERE id=?", [$clientId]);
    audit($admin->id, $admin->name, 'CLIENT_UNFLAGGED', 'client', $clientId, "Flag removed");
    logClientEvent($clientId, 'UNFLAGGED', "Admin {$admin->name} removed flag", $admin->id);
    echo json_encode(['ok'=>true,'msg'=>'Client unflagged']);
    exit;
}

// ── Client tags ───────────────────────────────────────────────────
if ($action === 'add_tag') {
    $tag   = strtolower(trim($_POST['tag'] ?? ''));
    $color = trim($_POST['color'] ?? '#6c8cff');
    if (!$tag || strlen($tag) > 40) { echo json_encode(['ok'=>false,'msg'=>'Invalid tag']); exit; }
    // Validate hex color
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) $color = '#6c8cff';
    addClientTag($clientId, $tag, $color, $admin->id);
    $tags = getClientTags($clientId);
    echo json_encode(['ok'=>true,'tags'=>$tags]);
    exit;
}
if ($action === 'remove_tag') {
    $tagId = (int)($_POST['tag_id'] ?? 0);
    removeClientTag($clientId, $tagId);
    $tags = getClientTags($clientId);
    echo json_encode(['ok'=>true,'tags'=>$tags]);
    exit;
}

// ── Save admin note ───────────────────────────────────────────────
if ($action === 'save_note') {
    $note = trim($_POST['note'] ?? '');
    dbAffect("UPDATE crm_clients SET notes=? WHERE id=?", [$note, $clientId]);
    logClientEvent($clientId, 'NOTE_UPDATED', "Admin {$admin->name} updated notes", $admin->id);
    echo json_encode(['ok'=>true,'msg'=>'Note saved']);
    exit;
}

echo json_encode(['ok'=>false,'msg'=>'Unknown action']);
