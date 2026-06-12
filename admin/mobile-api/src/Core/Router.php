<?php
declare(strict_types=1);

namespace Api\Core;

/**
 * Tiny path router with {param} placeholders and per-route middleware.
 * Middleware are callables (Request -> void) that may short-circuit via Response.
 */
final class Router
{
    /** @var array<int,array{method:string,regex:string,keys:string[],handler:callable,mw:array}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, array $middleware = []): void
    {
        $keys = [];
        $regex = preg_replace_callback('#\{(\w+)\}#', function ($m) use (&$keys) {
            $keys[] = $m[1];
            return '([^/]+)';
        }, $pattern);
        $this->routes[] = [
            'method'  => strtoupper($method),
            'regex'   => '#^' . $regex . '$#',
            'keys'    => $keys,
            'handler' => $handler,
            'mw'      => $middleware,
        ];
    }

    public function get(string $p, callable $h, array $mw = []): void    { $this->add('GET', $p, $h, $mw); }
    public function post(string $p, callable $h, array $mw = []): void   { $this->add('POST', $p, $h, $mw); }
    public function put(string $p, callable $h, array $mw = []): void    { $this->add('PUT', $p, $h, $mw); }
    public function patch(string $p, callable $h, array $mw = []): void  { $this->add('PATCH', $p, $h, $mw); }
    public function delete(string $p, callable $h, array $mw = []): void { $this->add('DELETE', $p, $h, $mw); }

    public function dispatch(Request $req): void
    {
        $pathMatched = false;
        foreach ($this->routes as $r) {
            if (!preg_match($r['regex'], $req->path, $m)) continue;
            $pathMatched = true;
            if ($r['method'] !== $req->method) continue;

            array_shift($m);
            foreach ($r['keys'] as $i => $k) {
                $req->params[$k] = urldecode($m[$i] ?? '');
            }
            foreach ($r['mw'] as $mw) {
                $mw($req); // throws/exits via Response on failure
            }
            ($r['handler'])($req);
            return; // handler is expected to emit a Response and exit
        }

        if ($pathMatched) {
            Response::error('Method not allowed', 405);
        }
        Response::notFound('No route for ' . $req->method . ' ' . $req->path);
    }
}
