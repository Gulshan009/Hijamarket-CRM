<?php
/**
 * PrimeX — Autoloader / Bootstrapper
 * Include this file at the top of every PrimeX page:
 *   require_once dirname(__DIR__).'/bootstrap.php';   // from admin/ or user/
 *   require_once __DIR__.'/bootstrap.php';            // from root
 */
$pxRoot = __DIR__;
require_once $pxRoot.'/config.php';

// Load service classes
$services = [
    'RankService',
    'DistributionService',
    'AuditLogger',
];
foreach ($services as $svc) {
    require_once $pxRoot.'/app/services/'.$svc.'.php';
}
