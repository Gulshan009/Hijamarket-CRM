<?php
/**
 * Admin AJAX — MT5 History Manager
 *
 * action=fetch    : fetch deals directly from MT5 server for a login + date range + type filter
 * action=delete   : permanently delete selected deals from MT5 server (DealDelete manager API)
 *
 * POST params (fetch):  mt5_login, date_from, date_to, type_filter
 * POST params (delete): mt5_login, deals (JSON array of {deal_id, ...})
 *
 * Response: JSON
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
$admin = require_admin();

header('Content-Type: application/json; charset=utf-8');

if (isDemoMode()) { echo json_encode(['success'=>false,'error'=>'Not available in demo mode.']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'POST required']); exit;
}
if (!csrf_check_ajax()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'CSRF mismatch']); exit;
}

$action   = trim($_POST['action'] ?? '');
$mt5Login = (int)($_POST['mt5_login'] ?? 0);

if (!$mt5Login) {
    echo json_encode(['success' => false, 'error' => 'MT5 login required']); exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/** Normalise deal action field → integer */
function mhd_action(mixed $raw): int
{
    if (is_numeric($raw)) return (int)$raw;
    $map = [
        'DEAL_TYPE_BUY'        => 0, 'BUY'        => 0, 'DEAL_BUY'        => 0,
        'DEAL_TYPE_SELL'       => 1, 'SELL'       => 1, 'DEAL_SELL'       => 1,
        'DEAL_TYPE_BALANCE'    => 2, 'BALANCE'    => 2, 'DEAL_BALANCE'    => 2,
        'DEAL_TYPE_CREDIT'     => 3, 'CREDIT'     => 3, 'DEAL_CREDIT'     => 3,
        'DEAL_TYPE_CHARGE'     => 4, 'CHARGE'     => 4, 'DEAL_CHARGE'     => 4,
        'DEAL_TYPE_CORRECTION' => 5, 'CORRECTION' => 5, 'DEAL_CORRECTION' => 5,
        'DEAL_TYPE_BONUS'      => 6, 'BONUS'      => 6, 'DEAL_BONUS'      => 6,
        'DEAL_TYPE_COMMISSION' => 7, 'COMMISSION' => 7, 'DEAL_COMMISSION' => 7,
    ];
    return $map[strtoupper(trim((string)$raw))] ?? (is_numeric($raw) ? (int)$raw : -1);
}

/** Human label for action int */
function mhd_label(int $a, float $profit): string
{
    return match($a) {
        0 => 'Trade (Buy)',
        1 => 'Trade (Sell)',
        2 => $profit >= 0 ? 'Deposit' : 'Withdrawal',
        3 => 'Credit',
        4 => 'Charge',
        5 => 'Correction',
        6 => 'Bonus',
        7 => 'Commission',
        default => "Type $a",
    };
}

/** Category slug for filtering */
function mhd_category(int $a, float $profit): string
{
    return match($a) {
        0, 1 => 'trade',
        2    => $profit >= 0 ? 'deposit' : 'withdrawal',
        3    => 'credit',
        5    => 'correction',
        6    => 'bonus',
        default => 'other',
    };
}

// ─────────────────────────────────────────────────────────────────────────────
// ACTION: fetch
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'fetch') {
    $dateFrom    = trim($_POST['date_from'] ?? '');
    $dateTo      = trim($_POST['date_to']   ?? '');
    $typeFilter  = trim($_POST['type_filter'] ?? 'all');

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        echo json_encode(['success' => false, 'error' => 'Invalid date format. Use YYYY-MM-DD']); exit;
    }

    // Fetch all deals from MT5
    $res = apiGetLong("/api/deal/{$mt5Login}/range?from={$dateFrom}&to={$dateTo}");
    if (!($res['success'] ?? false)) {
        echo json_encode(['success' => false,
            'error'     => 'MT5 API error: ' . ($res['error'] ?? $res['message'] ?? 'Unknown'),
            'raw_response' => $res,
        ]); exit;
    }
    $rawDeals = $res['deals'] ?? [];

    // "No deals in range" returns HTTP 200 with no 'deals' key — treat as empty
    if (!isset($res['deals'])) {
        echo json_encode([
            'success'    => true,
            'count'      => 0,
            'deals'      => [],
            'date_from'  => $dateFrom,
            'date_to'    => $dateTo,
            'mt5_login'  => $mt5Login,
            'raw_count'  => 0,
            'first_raw'  => null,
            'mt5_message'=> $res['message'] ?? null,
        ]); exit;
    }

    $deals = [];
    foreach ($rawDeals as $d) {
        $dealId    = (int)($d['dealId']  ?? $d['DealId']  ?? $d['deal']  ?? 0);
        $action_   = $d['action']  ?? $d['Action']  ?? 0;
        $profit    = (float)($d['profit']  ?? $d['Profit']  ?? 0);
        $volume    = (float)($d['volume']  ?? $d['Volume']  ?? 0);
        $comment   = trim((string)($d['comment'] ?? $d['Comment'] ?? ''));
        $symbol    = trim((string)($d['symbol']  ?? $d['Symbol']  ?? ''));
        $time      = $d['time'] ?? $d['Time'] ?? null;
        $entry     = $d['entry'] ?? $d['Entry'] ?? null;
        $positionId = (int)($d['positionId'] ?? $d['PositionId'] ?? 0);
        $orderId    = (int)($d['orderId']    ?? $d['OrderId']    ?? 0);
        $swap       = (float)($d['swap']       ?? $d['Swap']      ?? 0);
        $commission = (float)($d['commission'] ?? $d['Commission'] ?? 0);

        $actionInt = mhd_action($action_);
        $category  = mhd_category($actionInt, $profit);
        $label     = mhd_label($actionInt, $profit);

        // Apply type filter
        if ($typeFilter !== 'all' && $category !== $typeFilter) continue;
        // Skip zero-amount non-trade deals
        if ($actionInt >= 2 && abs($profit) < 0.001 && $volume < 0.001) continue;

        $deals[] = [
            'deal_id'     => $dealId,
            'position_id' => $positionId,
            'order_id'    => $orderId,
            'action'      => $actionInt,
            'category'    => $category,
            'label'       => $label,
            'profit'      => $profit,
            'swap'        => $swap,
            'commission'  => $commission,
            'volume'      => $volume,
            'symbol'      => $symbol,
            'comment'     => $comment,
            'time'        => $time ? date('Y-m-d H:i:s', strtotime((string)$time)) : null,
            'entry'       => $entry,
        ];
    }

    // Sort newest first
    usort($deals, fn($a, $b) => strcmp((string)$b['time'], (string)$a['time']));

    echo json_encode([
        'success'       => true,
        'count'         => count($deals),
        'deals'         => $deals,
        'date_from'     => $dateFrom,
        'date_to'       => $dateTo,
        'mt5_login'     => $mt5Login,
        'raw_count'     => count($rawDeals),
        'first_raw'     => count($rawDeals) > 0 ? $rawDeals[0] : null,
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// ACTION: delete
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'delete') {
    $dealsJson = trim($_POST['deals'] ?? '[]');
    $selected  = json_decode($dealsJson, true);
    if (!is_array($selected) || count($selected) === 0) {
        echo json_encode(['success' => false, 'error' => 'No deals selected']); exit;
    }

    // Build a map of deal_id → deal metadata (action, profit) for balance correction
    $dealMap = [];
    foreach ($selected as $d) {
        $id = (int)($d['deal_id'] ?? 0);
        if ($id > 0) $dealMap[$id] = $d;
    }

    // Collect ticket IDs
    $tickets = array_keys($dealMap);

    if (count($tickets) === 0) {
        echo json_encode(['success' => false, 'error' => 'No valid deal IDs']); exit;
    }

    // ── Step 1: Delete deals from MT5 history ──
    $batchRes = apiPost('/api/Deal/batch-delete', ['tickets' => $tickets]);

    $details      = [];
    $successCount = 0;
    $failCount    = 0;
    $errors       = [];

    if (isset($batchRes['results']) && is_array($batchRes['results'])) {
        foreach ($batchRes['results'] as $r) {
            $ok  = (bool)($r['success'] ?? false);
            $tid = (int)($r['ticket'] ?? 0);
            $msg = (string)($r['message'] ?? '');
            if ($ok) $successCount++; else { $failCount++; $errors[] = "Deal #{$tid}: {$msg}"; }
            $details[] = ['deal_id' => $tid, 'success' => $ok, 'message' => $msg];
        }
    } else {
        $errMsg = $batchRes['error'] ?? $batchRes['message'] ?? 'Unknown API error';
        echo json_encode(['success' => false, 'error' => 'MT5 API error: ' . $errMsg]); exit;
    }

    // ── Step 2: Post balance corrections for each successfully deleted deal ──
    // Deleting a deal from MT5 history does NOT automatically change the balance.
    // We must post a counter-entry (DEAL_CORRECTION) of -profit to keep balance accurate.
    // Only applies to non-trade deals (action >= 2) that actually affected the balance.
    $balanceCorrections = [];
    $balanceCorrectionErrors = [];

    foreach ($details as $det) {
        if (!$det['success']) continue;
        $tid = $det['deal_id'];
        $deal = $dealMap[$tid] ?? null;
        if (!$deal) continue;

        $actionInt = (int)($deal['action'] ?? -1);
        $profit    = (float)($deal['profit'] ?? 0);

        // Only balance-type deals (not trades): action 2=balance, 3=credit, 4=charge, 5=correction, 6=bonus, 7=commission
        if ($actionInt < 2) continue;
        if (abs($profit) < 0.001) continue;

        // Counter-amount: opposite sign of what the deal did to the balance
        $counterAmount = round(-$profit, 2);
        $corrLabel     = $deal['label'] ?? "Deal #{$tid}";
        $comment       = "Balance fix: {$corrLabel} #{$tid} deleted";

        $corrRes = apiPost('/api/balance/correction', [
            'login'   => $mt5Login,
            'amount'  => $counterAmount,
            'comment' => $comment,
        ]);

        if ($corrRes['success'] ?? false) {
            $balanceCorrections[] = [
                'deal_id'        => $tid,
                'correction'     => $counterAmount,
                'correction_deal'=> $corrRes['dealId'] ?? null,
                'label'          => $corrLabel,
            ];
        } else {
            $corrErr = $corrRes['error'] ?? $corrRes['message'] ?? 'Unknown';
            $balanceCorrectionErrors[] = "Balance correction for deal #{$tid} failed: {$corrErr}";
            $errors[] = "Balance correction failed for #{$tid}: {$corrErr}";
        }
    }

    $totalCorrected = count($balanceCorrections);
    $auditNote = "MT5 deal delete: {$successCount} deleted, {$failCount} failed. {$totalCorrected} balance correction(s) posted. Login #{$mt5Login}. Tickets: " . implode(', ', $tickets);
    audit($admin->id, $admin->name, 'MT5_HISTORY_DELETE', 'mt5_account', $mt5Login, $auditNote);

    echo json_encode([
        'success'             => true,
        'total'               => count($tickets),
        'deleted'             => $successCount,
        'failed'              => $failCount,
        'errors'              => $errors,
        'details'             => $details,
        'balance_corrections' => $balanceCorrections,
        'corrections_count'   => $totalCorrected,
    ]);
    exit;
}

// Unknown action
echo json_encode(['success' => false, 'error' => "Unknown action: " . htmlspecialchars($action)]);
exit;
