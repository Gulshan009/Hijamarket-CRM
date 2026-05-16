<?php
require_once dirname(__DIR__).'/bootstrap.php';
// Only clear the MLM user session token — CRM session remains active
unset($_SESSION['mlm_user_id']);
// Return to CRM client portal
header('Location: '.CRM_USER_URL.'/index'); exit;
