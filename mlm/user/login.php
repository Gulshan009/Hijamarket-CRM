<?php
/**
 * MLM user login is disabled — access is only via CRM client portal.
 * This page automatically redirects to the CRM client login.
 */
require_once dirname(__DIR__).'/bootstrap.php';

// Already logged in via CRM? Go straight to MLM portal
if (!empty($_SESSION['crm_client_id'])) {
    header('Location: '.MLM_USER_URL.'/index.php'); exit;
}
// Impersonation active?
if (!empty($_SESSION['mlm_user_id']) && !empty($_SESSION['mlm_impersonating_admin_id'])) {
    header('Location: '.MLM_USER_URL.'/index.php'); exit;
}

// Redirect to CRM client login
header('Location: '.CRM_USER_URL.'/login?redirect='.urlencode(MLM_USER_URL.'/')); exit;
