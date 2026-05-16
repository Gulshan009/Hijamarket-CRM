<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();
session_destroy();
header('Location: login.php'); exit;
