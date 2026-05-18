#!/usr/bin/env php
<?php
/**
 * Forex CRM Master QA Test Suite — CLI Entry Point
 *
 * Usage:
 *   php tests/run_tests.php                        Run all tests
 *   php tests/run_tests.php --domain=1             Only Domain 1 (Trading)
 *   php tests/run_tests.php --domain=3             Only Domain 3 (IB)
 *   php tests/run_tests.php --filter=Commission    Only classes containing "Commission"
 *   php tests/run_tests.php --html                 Also generate HTML report
 *   php tests/run_tests.php --bail                 Stop on first failure
 *   php tests/run_tests.php --help                 Show this help
 *
 * Domain numbers:
 *   1 — Trading Platform Integration (MT4/MT5/cTrader API)
 *   2 — Financial Ledger & Payment Gateways
 *   3 — IB & Affiliate Commission Engine
 *   4 — Security, RBAC & Data Leakage
 *   5 — KYC Compliance & UI Data Accuracy
 *
 * Exit code: 0 = all pass, 1 = failures or errors
 */

declare(strict_types=1);

// ── Must run from CLI ────────────────────────────────────────────────────────
if (php_sapi_name() !== 'cli') {
    echo "This script must be run from the command line.\n";
    exit(1);
}

// ── Parse arguments ──────────────────────────────────────────────────────────
$opts = getopt('', ['domain:', 'filter:', 'html', 'bail', 'help']);

if (isset($opts['help'])) {
    echo file_get_contents(__FILE__);
    exit(0);
}

$domainFilter = isset($opts['domain'])  ? (int)$opts['domain'] : null;
$classFilter  = $opts['filter']  ?? null;
$generateHtml = isset($opts['html']);
$bail         = isset($opts['bail']);

// ── Create test database if it doesn't exist ─────────────────────────────────
$dbHost = $_ENV['CRM_DB_HOST'] ?? 'localhost';
$dbUser = $_ENV['CRM_DB_USER'] ?? 'root';
$dbPass = $_ENV['CRM_DB_PASS'] ?? '';

try {
    $setupPdo = new PDO("mysql:host=$dbHost;charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $setupPdo->exec("CREATE DATABASE IF NOT EXISTS `forex_crm_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $setupPdo = null;
} catch (\PDOException $e) {
    echo "\033[0;31mError: Cannot connect to MySQL to create test database.\033[0m\n";
    echo "  Host: $dbHost, User: $dbUser\n";
    echo "  Message: " . $e->getMessage() . "\n\n";
    echo "  Please ensure MySQL is running and credentials are correct.\n";
    echo "  Set environment variables: CRM_DB_HOST, CRM_DB_USER, CRM_DB_PASS\n\n";
    exit(1);
}

// ── Bootstrap (loads config, creates schema, starts mock MT5 server) ─────────
require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/TestRunner.php';

// bootstrap.php is required here — it sets up the test environment
// and must be loaded before any test files
require_once __DIR__ . '/bootstrap.php';

// ── Run ──────────────────────────────────────────────────────────────────────
$runner = new TestRunner(
    domainFilter: $domainFilter,
    classFilter:  $classFilter,
    generateHtml: $generateHtml,
    bail:         $bail,
);

exit($runner->run());
