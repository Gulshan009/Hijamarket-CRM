<?php
/**
 * Demo Exit
 * Cleanly terminates a demo session and redirects appropriately.
 * Works for both demo-account users and real admins who entered demo mode.
 */
require_once __DIR__.'/../config.php';

$adminUrl = defined('ADMIN_URL') ? ADMIN_URL : '';

// Detect real admin before destroying session
$isRealAdmin = false;
if (!empty($_SESSION['crm_admin_id'])) {
    $isDemoAccount = dbVal("SELECT is_demo FROM crm_admins WHERE id=?", [$_SESSION['crm_admin_id']]);
    $isRealAdmin   = ((int)$isDemoAccount === 0);
}

session_destroy();

// Real admins go back to admin login so they can re-authenticate normally.
// Demo-account users return to the demo landing page.
if ($isRealAdmin) {
    header('Location: '.$adminUrl.'/login.php');
} else {
    header('Location: '.$adminUrl.'/demo/');
}
exit;
