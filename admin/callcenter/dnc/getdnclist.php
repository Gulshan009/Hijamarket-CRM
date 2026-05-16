<?php
include('../../db.php');
include('../../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);

$comp    = $Postdata['CompanyID'] ?? '';
$page    = intval($Postdata['Page'] ?? 1);
$perPage = intval($Postdata['PerPage'] ?? 50);
$search  = $Postdata['Search'] ?? '';

if (empty($comp)) {
    setresult(false, 'CompanyID is required', null);
    exit;
}

$comp   = mysqli_real_escape_string($conn, $comp);
$search = mysqli_real_escape_string($conn, $search);

// Build WHERE clause
$where = "WHERE CompanyID='$comp'";
if (!empty($search)) {
    $where .= " AND (Mobile LIKE '%$search%' OR AddedByName LIKE '%$search%' OR Reason LIKE '%$search%')";
}

// Get total count
$countSql = "SELECT COUNT(*) AS TotalCount FROM DNCList $where";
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

// Fetch DNC list
$sql = "SELECT Table_id, Mobile, CompanyID, Reason, AddedBy, AddedByName, AddStamp
        FROM DNCList
        $where
        ORDER BY AddStamp DESC
        LIMIT $perPage OFFSET $offset";

$result = mysqli_query($conn, $sql);
$dncList = [];
if ($result) {
    while ($row = mysqli_fetch_assoc($result)) {
        $dncList[] = $row;
    }
}

$data = [
    'DNCList'    => $dncList,
    'TotalCount' => $totalCount,
    'Page'       => $page,
    'PerPage'    => $perPage
];

setresult(true, 'DNC list retrieved successfully', $data);
?>
