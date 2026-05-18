<?php
/**
 * Mock MT5 API Server
 * Run via: php -S 127.0.0.1:5200 tests/mock_mt5_server.php
 *
 * Reads configured responses from a temp JSON file (set by MockMT5Server::setResponse).
 * Falls back to sensible defaults for all known endpoints so tests work
 * without explicit configuration.
 */

// Must use the same path as MockMT5Server::mapFile() in bootstrap.php
$responseMapFile = __DIR__ . '/mock_responses.json';
$configuredMap   = [];
if (file_exists($responseMapFile)) {
    $configuredMap = json_decode(file_get_contents($responseMapFile), true) ?: [];
}

$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body   = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];

header('Content-Type: application/json');
http_response_code(200);

// Check if caller explicitly configured a response for this path
if (isset($configuredMap[$path])) {
    echo json_encode($configuredMap[$path]);
    exit;
}

// ── Default mock responses per endpoint ──────────────────────────────────────
$login  = (int)($body['login']  ?? 0);
$amount = (float)($body['amount'] ?? 0);

$defaults = match (true) {

    // Account info — return a mock account with configurable balance
    $path === '/api/account' || str_starts_with($path, '/api/account/') => [
        'success' => true,
        'login'   => $login ?: (int)basename($path),
        'balance' => 10000.00,
        'equity'  => 9800.00,
        'margin'  => 500.00,
        'freeMargin' => 9300.00,
        'group'   => 'USD_Retail',
        'leverage'=> 100,
        'currency'=> 'USD',
    ],

    // Balance deposit
    $path === '/api/balance/deposit' => [
        'success' => true,
        'dealId'  => rand(100000, 999999),
        'balance' => $amount + 10000,
        'comment' => $body['comment'] ?? 'Deposit',
    ],

    // Balance withdrawal
    $path === '/api/balance/withdraw' => [
        'success' => true,
        'dealId'  => rand(100000, 999999),
        'balance' => 10000 - $amount,
        'comment' => $body['comment'] ?? 'Withdrawal',
    ],

    // User groups
    $path === '/api/user/groups' => [
        'success' => true,
        'groups'  => ['USD_Retail', 'USD_Pro', 'USD_VIP', 'EUR_Retail', 'GBP_Retail'],
    ],

    // Account creation
    $path === '/api/account/create' => [
        'success' => true,
        'login'   => rand(200000, 299999),
        'password'=> 'MockPass1!',
    ],

    // Password change
    $path === '/api/account/password' => [
        'success' => true,
    ],

    // Account group change
    $path === '/api/account/group' => [
        'success' => true,
    ],

    // Deals / trade history
    $path === '/api/deals' || str_starts_with($path, '/api/deals/') => [
        'success' => true,
        'deals'   => [],
    ],

    // Copy trading endpoints
    str_starts_with($path, '/api/copytrading') => [
        'success' => true,
    ],

    // Performance fee
    str_starts_with($path, '/api/performancefee') => [
        'success' => true,
        'fee'     => 0.00,
    ],

    // Risk analysis
    str_starts_with($path, '/api/risk') => [
        'success' => true,
        'riskScore' => 0,
    ],

    // Healthcheck
    $path === '/health' || $path === '/api/health' => [
        'success' => true,
        'status'  => 'ok',
        'version' => 'mock-1.0',
    ],

    // Catch-all
    default => [
        'success' => true,
        'message' => "Mock response for $method $path",
    ],
};

echo json_encode($defaults);
