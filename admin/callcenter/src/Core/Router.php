<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Lightweight REST router.
 * Usage:
 *   $r = new Router();
 *   $r->add('GET', '/leads/{id}', [LeadController::class, 'show'], [$authMiddleware]);
 *   $r->dispatch();
 */
final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable|array $handler, array $middleware = []): void
    {
        $this->routes[] = [
            'method'     => strtoupper($method),
            'regex'      => $this->patternToRegex($pattern),
            'handler'    => $handler,
            'middleware' => $middleware,
        ];
    }

    // Shorthand helpers
    public function get(string $p, callable|array $h, array $m = []): void  { $this->add('GET',    $p, $h, $m); }
    public function post(string $p, callable|array $h, array $m = []): void { $this->add('POST',   $p, $h, $m); }
    public function put(string $p, callable|array $h, array $m = []): void  { $this->add('PUT',    $p, $h, $m); }
    public function delete(string $p, callable|array $h, array $m = []): void { $this->add('DELETE', $p, $h, $m); }

    public function dispatch(): void
    {
        $method = $_SERVER['REQUEST_METHOD'];
        // Handle preflight
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

        // Auto-detect deployment subdirectory and strip it.
        // e.g. SCRIPT_NAME=/callcenter/api/index.php → appBase=/callcenter
        // so /callcenter/api/v1/health → /api/v1/health
        $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php');
        $appBase   = dirname($scriptDir);
        if ($appBase !== '/' && $appBase !== '\\' && str_starts_with($uri, $appBase)) {
            $uri = substr($uri, strlen($appBase));
        }

        $uri = '/' . ltrim($uri, '/');

        foreach ($this->routes as $route) {
            if ($route['method'] !== $method) continue;
            if (!preg_match($route['regex'], $uri, $matches)) continue;

            // Extract named captures as request params
            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);

            $request = new Request($params);

            // Run middleware chain
            foreach ($route['middleware'] as $mw) {
                $mw($request);
            }

            // Invoke controller (closure or [class, method])
            $handler = $route['handler'];
            if (is_callable($handler) && !is_array($handler)) {
                $handler($request);
            } else {
                [$class, $action] = $handler;
                $controller = new $class();
                $controller->$action($request);
            }
            return;
        }

        Response::error('Route not found', 404);
    }

    private function patternToRegex(string $pattern): string
    {
        $regex = preg_replace('/\{(\w+)\}/', '(?P<$1>[^/]+)', $pattern);
        return '#^' . $regex . '$#';
    }
}
