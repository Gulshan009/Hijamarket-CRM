<?php
/**
 * End impersonation — returns admin to the admin panel
 */
require_once dirname(__DIR__).'/bootstrap.php';

$returnUrl = $_SESSION['mlm_impersonating_return_url'] ?? (MLM_ADMIN_URL.'/users.php');

// Clear the user session and impersonation markers
unset(
    $_SESSION['mlm_user_id'],
    $_SESSION['mlm_impersonating_admin_id'],
    $_SESSION['mlm_impersonating_admin_name'],
    $_SESSION['mlm_impersonating_return_url']
);

header('Location: '.$returnUrl);
exit;
