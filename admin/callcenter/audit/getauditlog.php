<?php
include('../../db.php');
include('../../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);

$userId     = $Postdata['LogedUsersId'] ?? '';
$loginKey   = $Postdata['LogedUserLoginKey'] ?? '';
$comp       = $Postdata['CompanyID'] ?? '';
$fromDate   = $Postdata['FromDate'] ?? '';
$toDate     = $Postdata['ToDate'] ?? '';
$filterUser = $Postdata['FilterUser'] ?? '';
$filterAction = $Postdata['FilterAction'] ?? '';
$page       = intval($Postdata['Page'] ?? 1);
$perPage    = intval($Postdata['PerPage'] ?? 50);

// Auth check
if (empty($userId) || empty($loginKey)) {
    setresult(false, 'Unauthorized: missing credentials', null);
    exit;
}

$authSql = "SELECT UserID FROM LogedUsers WHERE UserID='$userId' AND LoginKey='$loginKey' LIMIT 1";
$authResult = mysqli_query($conn, $authSql);
if (!$authResult || mysqli_num_rows($authResult) < 1) {
    setresult(false, 'Unauthorized: invalid session', null);
    exit;
}

// Default date range: last 7 days to today
if (empty($fromDate)) {
    $fromDate = date('Y-m-d', strtotime('-7 days'));
}
if (empty($toDate)) {
    $toDate = date('Y-m-d');
}

// Escape inputs
$comp         = mysqli_real_escape_string($conn, $comp);
$fromDate     = mysqli_real_escape_string($conn, $fromDate);
$toDate       = mysqli_real_escape_string($conn, $toDate);
$filterUser   = mysqli_real_escape_string($conn, $filterUser);
$filterAction = mysqli_real_escape_string($conn, $filterAction);

// Build WHERE clause
$where = "WHERE CompanyID='$comp' AND AddStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'";

if (!empty($filterUser)) {
    $where .= " AND UserID='$filterUser'";
}
if (!empty($filterAction)) {
    $where .= " AND Action='$filterAction'";
}

// Get total count
$countSql = "SELECT COUNT(*) AS TotalCount FROM AuditLog $where";
$countResult = mysqli_query($conn, $countSql);
$totalCount = 0;
if ($countResult && mysqli_num_rows($countResult) > 0) {
    $countRow = mysqli_fetch_assoc($countResult);
    $totalCount = intval($countRow['TotalCount']);
}

// Pagination
if ($page < 1) $page = 1;
if ($perPage < 1) $perPage = 50;
$offset = ($page - 1) * $perPage;

// Fetch log entries
$sql = "SELECT Table_id, AddStamp, CompanyID, UserID, UserName, Action, Target, TargetId, Detail, IPAddress
        FROM AuditLog
        $where
        ORDER BY AddStamp DESC
        LIMIT $perPage OFFSET $offset";

$result = mysqli_query($conn, $sql);
$logs = [];
if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $logs[] = $row;
    }
}

// Fetch distinct actions for filter dropdown
$actionsSql = "SELECT DISTINCT Action FROM AuditLog WHERE CompanyID='$comp' ORDER BY Action ASC";
$actionsResult = mysqli_query($conn, $actionsSql);
$actions = [];
if ($actionsResult) {
    while ($row = mysqli_fetch_assoc($actionsResult)) {
        $actions[] = $row['Action'];
    }
}

$data = [
    'Logs'       => $logs,
    'TotalCount' => $totalCount,
    'Page'       => $page,
    'PerPage'    => $perPage,
    'Actions'    => $actions
];

setresult(true, 'Audit log retrieved successfully', $data);
?>
