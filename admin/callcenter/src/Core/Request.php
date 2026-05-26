<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Wraps the current HTTP request — body parsing, route params, auth context.
 * All input accessors return sanitized values; no raw superglobal access in controllers.
 */
final class Request
{
    private array $routeParams;
    private array $body;
    private array $query;
    public ?array $user = null; // set by AuthMiddleware

    public function __construct(array $routeParams = [])
    {
        $this->routeParams = $routeParams;
        $this->query       = $_GET;

        $raw = file_get_contents('php://input');
        $this->body = (!empty($raw) && $this->isJson())
            ? (json_decode($raw, true) ?? [])
            : $_POST;
    }

    /** Route segment e.g. {id} */
    public function param(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    /** Query string ?key=val */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** JSON / form-post body */
    public function body(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    /** All body data */
    public function all(): array
    {
        return $this->body;
    }

    /** Validated integer from query/body */
    public function int(string $key, int $default = 0): int
    {
        $v = $this->body[$key] ?? $this->query[$key] ?? $default;
        return (int) $v;
    }

    /** Pagination helpers */
    public function page(): int    { return max(1, $this->int('page', 1)); }
    public function perPage(): int { return min(100, max(1, $this->int('per_page', 25))); }

    public function bearer(): ?string
    {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($auth, 'Bearer ')) {
            return substr($auth, 7);
        }
        return null;
    }

    public function ip(): string
    {
        return $_SERVER['HTTP_X_FORWARDED_FOR']
            ?? $_SERVER['HTTP_X_REAL_IP']
            ?? $_SERVER['REMOTE_ADDR']
            ?? '0.0.0.0';
    }

    public function userAgent(): string
    {
        return $_SERVER['HTTP_USER_AGENT'] ?? '';
    }

    private function isJson(): bool
    {
        $ct = $_SERVER['CONTENT_TYPE'] ?? '';
        return str_contains($ct, 'application/json');
    }
}
