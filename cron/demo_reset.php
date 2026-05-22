<?php
// Nightly demo data reset — run via Windows Task Scheduler at 03:00
// Command: php C:\crm\cron\demo_reset.php
if (php_sapi_name() !== 'cli') { die('CLI only'); }
require_once __DIR__.'/../demo/seed_demo.php';
