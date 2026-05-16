<?php
/**
 * Ends an impersonation session and returns the admin to the admin panel.
 * Works for both client and IB impersonation.
 */
require_once __DIR__.'/../config.php';

if (empty($_SESSION['crm_impersonating_admin_id'])) {
    // Not impersonating — redirect to appropriate home
    if (!empty($_SESSION['crm_admin_id'])) { header('Location: /index.php'); exit; }
    if (!empty($_SESSION['crm_client_id'])) { header('Location: '.USER_BASE.'/index'); exit; }
    header('Location: /login.php'); exit;
}

$adminId   = (int)$_SESSION['crm_impersonating_admin_id'];
$adminName = $_SESSION['crm_impersonating_admin_name']??'Admin';

// Clear impersonated session keys
unset($_SESSION['crm_client_id']);
unset($_SESSION['crm_ib_id']);
unset($_SESSION['crm_impersonating_admin_id']);
unset($_SESSION['crm_impersonating_admin_name']);
unset($_SESSION['crm_impersonating_return']);

// Restore admin session
$_SESSION['crm_admin_id']   = $adminId;
$admin = dbRow("SELECT id,name,role FROM crm_admins WHERE id=?",[$adminId]);
if ($admin) {
    $_SESSION['crm_admin_name'] = $admin->name;
    $_SESSION['crm_admin_role'] = $admin->role;
}

audit($adminId, $adminName, 'end_impersonation', '', 0, 'Returned to admin panel');
session_write_close();
header('Location: /login_as.php?returned=1');
exit;
