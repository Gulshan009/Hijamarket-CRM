<?php
require_once dirname(__DIR__).'/bootstrap.php';
unset($_SESSION['px_admin_id'], $_SESSION['px_admin_name'], $_SESSION['px_admin_role']);
header('Location: '.PX_ADMIN_URL.'/login.php'); exit;
