<?php
declare(strict_types=1);

namespace Api\Core;

/**
 * JSON response helper. Every endpoint returns a consistent envelope:
 *   { "success": bool, "data": mixed|null, "message": string|null, "meta": object|null }
 */
final class Response
{
    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function ok(mixed $data = null, ?array $meta = null, string $message = ''): never
    {
        $out = ['success' => true, 'data' => $data];
        if ($message !== '') $out['message'] = $message;
        if ($meta !== null)  $out['meta'] = $meta;
        self::json($out, 200);
    }

    public static function created(mixed $data = null, string $message = 'Created'): never
    {
        self::json(['success' => true, 'data' => $data, 'message' => $message], 201);
    }

    public static function error(string $message, int $status = 400, ?array $extra = null): never
    {
        $out = ['success' => false, 'message' => $message];
        if ($extra !== null) $out['errors'] = $extra;
        self::json($out, $status);
    }

    public static function unauthorized(string $message = 'Authentication required'): never
    {
        self::error($message, 401);
    }

    public static function forbidden(string $message = 'You do not have permission to do that'): never
    {
        self::error($message, 403);
    }

    public static function notFound(string $message = 'Not found'): never
    {
        self::error($message, 404);
    }
}
