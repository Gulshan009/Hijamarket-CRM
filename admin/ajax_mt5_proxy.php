<?php
/**
 * Ajax MT5 API Proxy
 * Forwards status/reconnect/disconnect requests to the local MT5WebAPI
 * (localhost:5199) from the PHP server — browsers cannot reach localhost:5199.
 *
 * POST  action=status         → GET  /api/health/mt5
 * POST  action=reconnect      → PUT  /api/health/reconnect  (optional: server, login, password, persist)
 * POST  action=clear_override → PUT  /api/health/reconnect/clear-override
 * POST  action=disconnect     → PUT  /api/health/disconnect
 */
header('Content-Type: application/json');
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';

$admin = require_admin();
if ($admin->role !== 'superadmin' && $admin->role !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Access denied']);
    exit;
}
$action = $_POST['action'] ?? '';
if ($action !== 'status' && !csrf_check_ajax()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'CSRF token mismatch']);
    exit;
}

function mt5Proxy(string $method, string $path, ?array $body = null, int $timeout = 20): array
{
    $ch = curl_init(API_URL . $path);
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'X-Api-Key: ' . API_KEY,
    ];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CUSTOMREQUEST  => $method,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) {
        return ['ok' => false, 'error' => 'MT5 WebAPI unreachable: ' . $err, 'code' => 0];
    }
    $data = json_decode($raw, true) ?? [];
    $data['ok']   = ($code >= 200 && $code < 300);
    $data['code'] = $code;
    return $data;
}

switch ($action) {
    case 'status':
        echo json_encode(mt5Proxy('GET', '/api/health/mt5'));
        break;

    case 'reconnect':
        $body = [];
        if (!empty($_POST['server']))   $body['server']   = trim($_POST['server']);
        if (!empty($_POST['login']))    $body['login']     = (int)$_POST['login'];
        if (!empty($_POST['password'])) $body['password']  = $_POST['password'];
        $persist = !empty($_POST['persist']);
        if ($persist) $body['persist'] = true;
        // A bad server/port can legitimately take up to ~46s server-side (4 retry
        // attempts x 10s timeout each — see MT5ManagerService.Connect). Give curl and
        // PHP's own execution time limit enough room so we get the real result back
        // instead of a generic "0 bytes received" proxy timeout.
        set_time_limit(75);
        $res = mt5Proxy('PUT', '/api/health/reconnect', $body ?: null, 65);
        if ($body) {
            $outcome = $res['ok'] ? ($persist ? 'Persisted' : 'Session-only').' override succeeded' : 'Override FAILED — '.($res['error'] ?? 'unknown error');
            audit($admin->id, $admin->name, 'MT5_MANAGER_RECONNECT', 'system', 0,
                $outcome.' — server: '.($body['server'] ?? '(default)').', login: '.($body['login'] ?? '(default)'));
        }
        echo json_encode($res);
        break;

    case 'clear_override':
        set_time_limit(75);
        $res = mt5Proxy('PUT', '/api/health/reconnect/clear-override', null, 65);
        if ($res['ok']) {
            audit($admin->id, $admin->name, 'MT5_MANAGER_RECONNECT', 'system', 0, 'Cleared persisted MT5 Manager-API credential override');
        }
        echo json_encode($res);
        break;

    case 'disconnect':
        echo json_encode(mt5Proxy('PUT', '/api/health/disconnect'));
        break;

    case 'fetch_deals':
        $login = (int)($_POST['login'] ?? 0);
        $from  = preg_replace('/[^0-9\-]/', '', $_POST['from'] ?? '');
        $to    = preg_replace('/[^0-9\-]/', '', $_POST['to']   ?? '');
        if (!$login || !$from || !$to) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Missing login, from or to']);
            break;
        }
        echo json_encode(mt5Proxy('GET', "/api/deal/{$login}/range?from={$from}&to={$to}"));
        break;

    default:
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Unknown action: ' . htmlspecialchars($action)]);
}
