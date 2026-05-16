<?php
/**
 * AJAX endpoint — Cashback preview (dry-run).
 * Returns JSON with per-investment breakdown before admin confirms release.
 */
require_once dirname(__DIR__).'/bootstrap.php';
require_once __DIR__.'/_auth.php';
$admin = require_mlm_admin();

header('Content-Type: application/json; charset=utf-8');

$year  = (int)($_GET['year']  ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));

if ($year < 2020 || $year > 2099 || $month < 1 || $month > 12) {
    echo json_encode(['error' => 'Invalid year or month.']);
    exit;
}

// Check if already released
$already = (int)mlmVal(
    "SELECT COUNT(*) FROM mlm_cashback_releases
     WHERE release_year=? AND release_month=? AND (is_reverted=0 OR is_reverted IS NULL)",
    [$year, $month]
);

if ($already > 0) {
    echo json_encode(['error' => 'Cashback for this period has already been released.']);
    exit;
}

try {
    $preview = CashbackCalculator::preview($year, $month);
    echo json_encode([
        'ok'    => true,
        'year'  => $year,
        'month' => $month,
        'label' => date('F Y', mktime(0, 0, 0, $month, 1, $year)),
        'total' => $preview['total'],
        'count' => $preview['count'],
        'items' => $preview['items'],
    ]);
} catch (Exception $e) {
    echo json_encode(['error' => 'Preview failed: ' . $e->getMessage()]);
}
