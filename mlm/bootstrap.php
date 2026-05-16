<?php
/**
 * Autoloader / Bootstrapper — include in every page:
 *   require_once dirname(__DIR__).'/bootstrap.php';
 */
$mlmRoot = __DIR__; // C:\crm\mlm
require_once $mlmRoot.'/config.php';

// Load all service classes
$services = [
    'ReferralChainService', 'LevelAdvancementService', 'AuditLogger',
    'DirectIncomeCalculator', 'LevelIncomeCalculator', 'BoosterIncomeCalculator',
    'MatchingIncomeCalculator', 'FdReferralIncomeCalculator', 'CommissionProcessor',
    'CashbackCalculator', 'MT5SyncService', 'CrmBridgeService', 'CTMasterService',
    'BinaryMatchingService',
];
foreach ($services as $svc) {
    require_once $mlmRoot.'/app/services/'.$svc.'.php';
}
