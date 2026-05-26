<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Standardised JSON response envelope.
 * Every response: { success, message, data, meta? }
 * All methods terminate execution via exit.
 */
final class Response
{
    public static function success(mixed $data = null, string $message = 'OK', int $status = 200): never
    {
        self::send(['success' => true, 'message' => $message, 'data' => $data], $status);
    }

    public static function error(string $message, int $status = 400, array $errors = []): never
    {
        $body = ['success' => false, 'message' => $message];
        if ($errors) $body['errors'] = $errors;
        self::send($body, $status);
    }

    public static function paginated(array $rows, int $page, int $perPage, int $total, string $message = 'OK'): never
    {
        self::send([
            'success' => true,
            'message' => $message,
            'data'    => $rows,
            'meta'    => [
                'page'       => $page,
                'per_page'   => $perPage,
                'total'      => $total,
                'last_page'  => (int) ceil($total / max(1, $perPage)),
            ],
        ], 200);
    }

    private static function send(array $body, int $status): never
    {
        http_response_code($status);
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
