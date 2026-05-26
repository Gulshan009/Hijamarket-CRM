<?php
declare(strict_types=1);

// ─── Autoloader ──────────────────────────────────────────────────────────────
spl_autoload_register(function (string $class): void {
    $base = dirname(__DIR__) . '/src/';
    $file = $base . str_replace(['App\\', '\\'], ['', '/'], $class) . '.php';
    if (is_file($file)) require $file;
});

// ─── Bootstrap ───────────────────────────────────────────────────────────────
$cfg = require dirname(__DIR__) . '/config/config.php';
date_default_timezone_set($cfg['app']['timezone']);

// ─── CORS headers ────────────────────────────────────────────────────────────
$origin = $cfg['cors']['origin'];
header("Access-Control-Allow-Origin: $origin");
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, X-Requested-With');
header('Content-Type: application/json; charset=UTF-8');

// ─── Global error handler ────────────────────────────────────────────────────
set_exception_handler(function (Throwable $e): void {
    $isDev = (getenv('APP_ENV') ?: 'production') === 'development';
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $isDev ? $e->getMessage() : 'Internal server error',
        'trace'   => $isDev ? $e->getTraceAsString() : null,
    ]);
    exit;
});

// ─── Dependencies ─────────────────────────────────────────────────────────────
use App\Core\{Router, Response};
use App\Middleware\{AuthMiddleware, RateLimiter};
use App\Controllers\{AuthController, LeadController, UserController, CompanyController, ReportController};

// ─── Router ──────────────────────────────────────────────────────────────────
$router = new Router();

// ── Auth ──────────────────────────────────────────────────────────────────────
$router->post('/api/v1/auth/login',           [AuthController::class, 'login'],          [RateLimiter::login()]);
$router->post('/api/v1/auth/logout',          [AuthController::class, 'logout'],         [AuthMiddleware::caller()]);
$router->get( '/api/v1/auth/me',              [AuthController::class, 'me'],             [AuthMiddleware::caller()]);
$router->post('/api/v1/auth/change-password', [AuthController::class, 'changePassword'], [AuthMiddleware::caller()]);

// ── Leads ─────────────────────────────────────────────────────────────────────
$auth   = AuthMiddleware::caller();
$mgrAuth = AuthMiddleware::manager();
$adminAuth = AuthMiddleware::admin();

$router->get(   '/api/v1/leads',                [LeadController::class, 'index'],    [$auth,      RateLimiter::api()]);
$router->post(  '/api/v1/leads',                [LeadController::class, 'store'],    [$mgrAuth,   RateLimiter::api()]);
$router->post(  '/api/v1/leads/bulk',           [LeadController::class, 'bulk'],     [$mgrAuth,   RateLimiter::api()]);
$router->get(   '/api/v1/leads/issue',          [LeadController::class, 'issue'],    [$auth,      RateLimiter::api()]);
$router->get(   '/api/v1/leads/{id}',           [LeadController::class, 'show'],     [$auth,      RateLimiter::api()]);
$router->put(   '/api/v1/leads/{id}',           [LeadController::class, 'update'],   [$mgrAuth,   RateLimiter::api()]);
$router->delete('/api/v1/leads/{id}',           [LeadController::class, 'destroy'],  [$adminAuth, RateLimiter::api()]);
$router->post(  '/api/v1/leads/{id}/respond',   [LeadController::class, 'respond'],  [$auth,      RateLimiter::api()]);
$router->get(   '/api/v1/leads/{id}/history',   [LeadController::class, 'history'],  [$auth,      RateLimiter::api()]);
$router->post(  '/api/v1/leads/{id}/call-start',[LeadController::class, 'callStart'],[$auth,      RateLimiter::api()]);
$router->post(  '/api/v1/leads/{id}/call-end',  [LeadController::class, 'callEnd'],  [$auth,      RateLimiter::api()]);

// ── Users ─────────────────────────────────────────────────────────────────────
$router->get(   '/api/v1/users',         [UserController::class, 'index'],   [$mgrAuth,   RateLimiter::api()]);
$router->post(  '/api/v1/users',         [UserController::class, 'store'],   [$adminAuth, RateLimiter::api()]);
$router->get(   '/api/v1/users/{id}',    [UserController::class, 'show'],    [$mgrAuth,   RateLimiter::api()]);
$router->put(   '/api/v1/users/{id}',    [UserController::class, 'update'],  [$adminAuth, RateLimiter::api()]);
$router->delete('/api/v1/users/{id}',    [UserController::class, 'destroy'], [$adminAuth, RateLimiter::api()]);
$router->get(   '/api/v1/users/{id}/report', [UserController::class, 'report'], [$mgrAuth, RateLimiter::api()]);

// ── Companies (superadmin) ────────────────────────────────────────────────────
$superAuth = AuthMiddleware::superadmin();
$router->get( '/api/v1/companies',                     [CompanyController::class, 'index'],       [$superAuth, RateLimiter::api()]);
$router->post('/api/v1/companies',                     [CompanyController::class, 'store'],       [$superAuth, RateLimiter::api()]);
$router->get( '/api/v1/companies/{id}',                [CompanyController::class, 'show'],        [$adminAuth, RateLimiter::api()]);
$router->put( '/api/v1/companies/{id}',                [CompanyController::class, 'update'],      [$adminAuth, RateLimiter::api()]);
$router->get( '/api/v1/companies/{id}/departments',    [CompanyController::class, 'departments'], [$auth,      RateLimiter::api()]);
$router->get( '/api/v1/companies/{id}/responses',      [CompanyController::class, 'responses'],   [$auth,      RateLimiter::api()]);

// ── Reports ───────────────────────────────────────────────────────────────────
$router->get('/api/v1/reports/dashboard', [ReportController::class, 'dashboard'], [$mgrAuth, RateLimiter::api()]);
$router->get('/api/v1/reports/callers',   [ReportController::class, 'callers'],   [$mgrAuth, RateLimiter::api()]);
$router->get('/api/v1/reports/leads',     [ReportController::class, 'leads'],     [$mgrAuth, RateLimiter::api()]);
$router->get('/api/v1/reports/followups', [ReportController::class, 'followups'], [$mgrAuth, RateLimiter::api()]);

// ── Health check ──────────────────────────────────────────────────────────────
$router->get('/api/v1/health', function (\App\Core\Request $req): never {
    Response::success(['status' => 'ok', 'version' => 'v1', 'time' => date('c')]);
});

// ─── Dispatch ────────────────────────────────────────────────────────────────
$router->dispatch();
