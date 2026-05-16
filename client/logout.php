<?php
require_once __DIR__.'/../config.php';
session_destroy();
header('Location: '.USER_BASE.'/login.php');
exit;
