<?php
/**
 * Admin: Login As User (impersonate MLM user)
 * Allows CRM/MLM admins to access the user portal as any user for support purposes.
 * Audit-logged. A "Return to Admin" link is shown in the user portal.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

$uid = (int)($_GET['id'] ?? 0);
if (!$uid) { header('Location: users.php'); exit; }

$user = mlmRow("SELECT *, CONCAT(first_name,' ',last_name) AS full_name FROM mlm_users WHERE id=?", [$uid]);
if (!$user) { header('Location: users.php'); exit; }

// Store the admin's identity so they can return
$_SESSION['mlm_impersonating_admin_id']   = $admin->id;
$_SESSION['mlm_impersonating_admin_name'] = $admin->name;
$_SESSION['mlm_impersonating_return_url'] = MLM_ADMIN_URL.'/user_view.php?id='.$uid;

// Set the user session
$_SESSION['mlm_user_id'] = $user->id;

// Audit log
AuditLogger::log(
    'impersonate_user',
    'mlm_users',
    $uid,
    null,
    ['admin_id' => $admin->id, 'admin_name' => $admin->name, 'target_user' => $user->full_name]
);

// Redirect to MLM user dashboard
header('Location: '.MLM_USER_URL.'/');
exit;
