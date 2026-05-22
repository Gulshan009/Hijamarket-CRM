<?php
function require_ib(): object {
    demoExpireCheck();
    if (empty($_SESSION['crm_ib_id'])) {
        header('Location: '.IB_BASE.'/login.php');
        exit;
    }
    global $crm_db;
    $s = $crm_db->prepare("SELECT id,email,name,referral_code,status,total_commission,withdrawn_commission,client_id FROM crm_ibs WHERE id=?");
    $s->execute([$_SESSION['crm_ib_id']]);
    $ib = $s->fetch();
    if (!$ib || $ib->status !== 'active') {
        session_destroy();
        header('Location: '.IB_BASE.'/login.php?err=suspended');
        exit;
    }
    return $ib;
}
