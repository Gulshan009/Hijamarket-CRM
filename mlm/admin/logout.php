<?php
require_once dirname(__DIR__).'/bootstrap.php';
unset($_SESSION['mlm_admin_id'], $_SESSION['mlm_admin_name'], $_SESSION['mlm_admin_role']);
header('Location: '.MLM_ADMIN_URL.'/login.php'); exit;
