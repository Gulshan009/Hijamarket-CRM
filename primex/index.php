<?php
/**
 * PrimeX — Root Entry Point
 * Redirects to the correct panel based on session.
 */
require_once __DIR__.'/../config.php';   // CRM config (session CRMSID, constants)

if (!empty($_SESSION['crm_admin_id'])) {
    header('Location: /primex/admin/');
    exit;
}

if (!empty($_SESSION['crm_client_id'])) {
    header('Location: /primex/user/');
    exit;
}

// Not logged in — send to CRM client login
header('Location: '.USER_URL.'/login.php');
exit;
