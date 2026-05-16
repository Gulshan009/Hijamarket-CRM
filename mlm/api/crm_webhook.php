<?php
/**
 * CRM Webhook Receiver
 * POST /mlm/api/crm_webhook.php
 *
 * Called by the CRM system when a client makes a deposit, so that the MLM
 * system can trigger commission processing for that deposit.
 *
 * Authentication: X-MLM-Key header must match MLM_WEBHOOK_KEY in config.
 *
 * Expected POST body (JSON):
 * {
 *   "event":        "deposit",          // only "deposit" is handled right now
 *   "crm_client_id": 123,
 *   "amount":        500.00,
 *   "crm_deposit_id": "dep_abc123",
 *   "service_type":  "solar"            // optional; defaults to "solar"
 * }
 */
define('MLM_WEBHOOK', true);
require_once dirname(__DIR__).'/bootstrap.php';

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}

// Authenticate via header
$webhookKey = defined('MLM_WEBHOOK_KEY') ? MLM_WEBHOOK_KEY : mlmSetting('webhook_key');
$incomingKey = $_SERVER['HTTP_X_MLM_KEY'] ?? '';
if (!$webhookKey || !hash_equals((string)$webhookKey, (string)$incomingKey)) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

// Parse JSON body
$body = json_decode(file_get_contents('php://input'), true);
if (!$body) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

$event       = $body['event'] ?? '';
$crmClientId = (int)($body['crm_client_id'] ?? 0);
$amount      = (float)($body['amount'] ?? 0);
$depositId   = $body['crm_deposit_id'] ?? null;
$serviceType = $body['service_type'] ?? 'solar';

if ($event !== 'deposit') {
    http_response_code(200);
    echo json_encode(['status' => 'skipped', 'reason' => 'Unhandled event type']);
    exit;
}

if (!$crmClientId || $amount <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing or invalid crm_client_id or amount']);
    exit;
}

// Idempotency check — prevent double-processing same deposit
if ($depositId) {
    $exists = mlmVal("SELECT id FROM mlm_transactions WHERE crm_deposit_id=?", [$depositId]);
    if ($exists) {
        http_response_code(200);
        echo json_encode(['status' => 'already_processed', 'transaction_id' => $exists]);
        exit;
    }
}

try {
    $result = CrmBridgeService::processCrmDeposit($crmClientId, $amount, $depositId, $serviceType);
    if ($result) {
        http_response_code(200);
        echo json_encode(['status' => 'ok', 'transaction_id' => $result]);
    } else {
        http_response_code(422);
        echo json_encode(['status' => 'error', 'error' => 'MLM user not found or processing failed']);
    }
} catch (Throwable $e) {
    error_log('[CRM Webhook] '.$e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}
