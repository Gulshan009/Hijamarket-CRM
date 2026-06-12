<?php
declare(strict_types=1);

namespace Api\Core;

/**
 * Wraps the incoming HTTP request: method, path, query, JSON body, headers,
 * and route params injected by the Router.
 */
final class Request
{
    public string $method;
    public string $path;
    /** @var array<string,mixed> */
    public array $query;
    /** @var array<string,mixed> */
    public array $body;
    /** @var array<string,string> */
    public array $params = [];
    /** Authenticated principal set by Auth middleware: ['id'=>int,'role'=>string,'row'=>object] */
    public ?array $auth = null;

    public function __construct()
    {
        $this->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        $uri  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        // Strip the public mount prefix so routes are defined relative to it.
        // Production is mounted at /mobile-api (IIS rewrite); local dev uses /api.
        $uri  = preg_replace('#^/(mobile-api|api)#', '', $uri) ?? $uri;
        $this->path = '/' . trim($uri, '/');

        $this->query = [];
        parse_str($_SERVER['QUERY_STRING'] ?? '', $this->query);

        $raw = file_get_contents('php://input') ?: '';
        $decoded = json_decode($raw, true);
        $this->body = is_array($decoded) ? $decoded : ($_POST ?: []);
    }

    public function bearerToken(): ?string
    {
        $hdr = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if ($hdr === '' && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) {
                if (strcasecmp($k, 'Authorization') === 0) { $hdr = $v; break; }
            }
        }
        if (preg_match('/Bearer\s+(.+)/i', (string)$hdr, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    /** Read an arbitrary request header (case-insensitive), e.g. "Idempotency-Key". */
    public function header(string $name): ?string
    {
        $server = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (!empty($_SERVER[$server])) return trim((string)$_SERVER[$server]);
        if (function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) {
                if (strcasecmp($k, $name) === 0) return trim((string)$v);
            }
        }
        return null;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->input($key, $default);
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key, $default);
        return is_numeric($v) ? (int)$v : $default;
    }

    public function param(string $key, string $default = ''): string
    {
        return $this->params[$key] ?? $default;
    }

    public function userId(): int
    {
        return (int)($this->auth['id'] ?? 0);
    }

    public function role(): string
    {
        return (string)($this->auth['role'] ?? '');
    }
}
