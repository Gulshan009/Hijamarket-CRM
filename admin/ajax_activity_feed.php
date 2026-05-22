<?php
/**
 * AJAX — Real-time activity feed for admin dashboard.
 * Returns the N most recent CRM events as JSON (or HTML partial).
 * Supports ?since=unix_timestamp for incremental polling.
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_admin();

header('Content-Type: application/json');
$since  = (int)($_GET['since'] ?? 0);
$limit  = min(50, max(5, (int)($_GET['limit'] ?? 20)));
$format = $_GET['format'] ?? 'json'; // json | html

// ── Merge multiple event sources ──────────────────────────────────────────────
$events = [];

// 1. New registrations
try {
    $sinceStr = $since ? date('Y-m-d H:i:s', $since) : '1970-01-01';
    $rows = dbRows(
        "SELECT id, first_name, last_name, email, country, created_at, status
         FROM crm_clients
         WHERE created_at > ?
         ORDER BY created_at DESC LIMIT ?",
        [$sinceStr, $limit]
    );
    foreach($rows as $r) {
        $events[] = [
            'ts'      => strtotime($r->created_at),
            'type'    => 'registration',
            'icon'    => 'fa-user-plus',
            'color'   => '#6c8cff',
            'title'   => 'New Registration',
            'body'    => e($r->first_name.' '.$r->last_name).' ('.e($r->email).')',
            'sub'     => e($r->country ?? ''),
            'link'    => 'client_view.php?id='.(int)$r->id,
            'time'    => $r->created_at,
        ];
    }
} catch(\Throwable $e){}

// 2. Deposits (pending + approved)
try {
    $rows = dbRows(
        "SELECT d.id, d.amount, d.status, d.created_at, c.first_name, c.last_name, c.id AS client_id
         FROM crm_deposits d JOIN crm_clients c ON c.id=d.client_id
         WHERE d.created_at > ?
         ORDER BY d.created_at DESC LIMIT ?",
        [date('Y-m-d H:i:s', $since ?: strtotime('-1 day')), $limit]
    );
    foreach($rows as $r) {
        $col = $r->status === 'approved' ? '#10b981' : '#f59e0b';
        $events[] = [
            'ts'    => strtotime($r->created_at),
            'type'  => 'deposit',
            'icon'  => 'fa-arrow-down-to-line',
            'color' => $col,
            'title' => ucfirst($r->status).' Deposit',
            'body'  => '$'.number_format((float)$r->amount, 2).' — '.e($r->first_name.' '.$r->last_name),
            'sub'   => '',
            'link'  => 'client_view.php?id='.(int)$r->client_id.'#tab-deposits',
            'time'  => $r->created_at,
        ];
    }
} catch(\Throwable $e){}

// 3. Withdrawals
try {
    $rows = dbRows(
        "SELECT w.id, w.amount, w.status, w.created_at, c.first_name, c.last_name, c.id AS client_id
         FROM crm_withdrawals w JOIN crm_clients c ON c.id=w.client_id
         WHERE w.created_at > ?
         ORDER BY w.created_at DESC LIMIT ?",
        [date('Y-m-d H:i:s', $since ?: strtotime('-1 day')), $limit]
    );
    foreach($rows as $r) {
        $events[] = [
            'ts'    => strtotime($r->created_at),
            'type'  => 'withdrawal',
            'icon'  => 'fa-arrow-up-from-line',
            'color' => '#f97316',
            'title' => ucfirst($r->status).' Withdrawal',
            'body'  => '$'.number_format((float)$r->amount, 2).' — '.e($r->first_name.' '.$r->last_name),
            'sub'   => '',
            'link'  => 'client_view.php?id='.(int)$r->client_id.'#tab-withdrawals',
            'time'  => $r->created_at,
        ];
    }
} catch(\Throwable $e){}

// 4. KYC submissions
try {
    $rows = dbRows(
        "SELECT d.id, d.status, d.created_at, c.first_name, c.last_name, c.id AS client_id, d.doc_type
         FROM crm_documents d JOIN crm_clients c ON c.id=d.client_id
         WHERE d.created_at > ?
         ORDER BY d.created_at DESC LIMIT ?",
        [date('Y-m-d H:i:s', $since ?: strtotime('-1 day')), $limit]
    );
    foreach($rows as $r) {
        $col = $r->status === 'approved' ? '#10b981' : ($r->status === 'rejected' ? '#ef4444' : '#6c8cff');
        $events[] = [
            'ts'    => strtotime($r->created_at),
            'type'  => 'kyc',
            'icon'  => 'fa-id-card',
            'color' => $col,
            'title' => 'KYC '.ucfirst($r->status),
            'body'  => e($r->first_name.' '.$r->last_name),
            'sub'   => e(ucwords(str_replace('_',' ',$r->doc_type ?? ''))),
            'link'  => 'client_view.php?id='.(int)$r->client_id.'#tab-kyc',
            'time'  => $r->created_at,
        ];
    }
} catch(\Throwable $e){}

// 5. Support tickets
try {
    $rows = dbRows(
        "SELECT t.id, t.subject, t.status, t.created_at, c.first_name, c.last_name, c.id AS client_id
         FROM crm_tickets t JOIN crm_clients c ON c.id=t.client_id
         WHERE t.created_at > ?
         ORDER BY t.created_at DESC LIMIT ?",
        [date('Y-m-d H:i:s', $since ?: strtotime('-1 day')), $limit]
    );
    foreach($rows as $r) {
        $events[] = [
            'ts'    => strtotime($r->created_at),
            'type'  => 'ticket',
            'icon'  => 'fa-headset',
            'color' => '#8b5cf6',
            'title' => 'Ticket Opened',
            'body'  => e(substr($r->subject, 0, 60)).($r->subject > 60 ? '…' : ''),
            'sub'   => e($r->first_name.' '.$r->last_name),
            'link'  => 'tickets.php?id='.(int)$r->id,
            'time'  => $r->created_at,
        ];
    }
} catch(\Throwable $e){}

// Sort by timestamp descending, take top N
usort($events, fn($a,$b) => $b['ts'] <=> $a['ts']);
$events = array_slice($events, 0, $limit);

$latestTs = $events ? $events[0]['ts'] : time();

echo json_encode([
    'ok'     => true,
    'events' => $events,
    'latest' => $latestTs,
    'count'  => count($events),
]);
