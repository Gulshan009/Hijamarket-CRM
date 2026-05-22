<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$client = require_client();
csrf_check_ajax();
$_SESSION['onboarding_dismissed_'.$client->id] = true;
jsonResp(['success' => true]);
