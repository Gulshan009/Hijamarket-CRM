<?php
require_once __DIR__.'/../config.php';
session_destroy();
header('Location: '.IB_BASE.'/login.php');
exit;
