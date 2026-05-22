<?php
function require_client(): object {
    demoExpireCheck();
    if (empty($_SESSION['crm_client_id'])) {
        header('Location: '.USER_BASE.'/login.php');
        exit;
    }
    $GLOBALS['crm_db_ref'] = $GLOBALS['crm_db'] ?? null;
    global $crm_db;
    $s = $crm_db->prepare("SELECT id,email,first_name,last_name,mt5_login,status,kyc_status,ib_id,phone,country,email_verified FROM crm_clients WHERE id=?");
    $s->execute([$_SESSION['crm_client_id']]);
    $client = $s->fetch();
    if (!$client || $client->status === 'suspended') {
        session_destroy();
        header('Location: '.USER_BASE.'/login.php?err=suspended');
        exit;
    }
    return $client;
}
