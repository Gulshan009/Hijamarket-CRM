<?php
declare(strict_types=1);

/**
 * Mobile API front controller — /api/v1/*
 *
 * Reuses the CRM core (config.php) for the PDO connection ($crm_db), helper
 * functions (dbRow/dbRows/dbAffect, setting, sendEmail, totp_verify, e) and the
 * MT5WebAPI bridge (apiGet/apiPost/...). Auth here is stateless JWT, NOT the
 * PHP session used by the web portals.
 */

use Api\Core\{Request, Router, Response};

require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/action_journal.php';

// ── PSR-4-ish autoloader for the Api\ namespace ───────────────────────────────
spl_autoload_register(function (string $class): void {
    if (!str_starts_with($class, 'Api\\')) return;
    $rel  = str_replace(['Api\\', '\\'], ['', '/'], $class);
    $file = __DIR__ . '/src/' . $rel . '.php';
    if (is_file($file)) require $file;
});

// ── CORS — native apps send no Origin; only reflect known web origins ─────────
$allowedOrigins = [
    'https://admin.hijamarket.com',
    'http://localhost:19010', 'http://127.0.0.1:19010', // Expo web dev
    'http://localhost:8081',  'http://127.0.0.1:8081',
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With, Idempotency-Key');
header('Access-Control-Max-Age: 86400');
header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Convert errors/exceptions to clean JSON ───────────────────────────────────
set_exception_handler(function (\Throwable $e): void {
    error_log('[mobile-api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $dev = (($_ENV['APP_ENV'] ?? '') === 'development');
    Response::error($dev ? $e->getMessage() : 'Internal server error', 500);
});
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return false;
    throw new \ErrorException($str, 0, $no, $file, $line);
});

// ── Structured request logging (one JSON line per request) ────────────────────
$__t0 = microtime(true);
register_shutdown_function(function () use ($__t0): void {
    $line = json_encode([
        't'      => date('c'),
        'ip'     => $_SERVER['REMOTE_ADDR'] ?? '',
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'path'   => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH),
        'status' => http_response_code() ?: 0,
        'ms'     => (int)round((microtime(true) - $__t0) * 1000),
    ], JSON_UNESCAPED_SLASHES);
    $dir = __DIR__ . '/../../logs';
    if (is_dir($dir) && is_writable($dir)) {
        @file_put_contents($dir . '/mobile-api-' . date('Ymd') . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }
});

$req    = new Request();
$router = new Router();
require __DIR__ . '/routes.php';   // registers all endpoints onto $router
$router->dispatch($req);
