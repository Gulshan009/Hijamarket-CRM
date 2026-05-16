<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $compId       = $Postdata['CompanyID']    ?? '';
    $fromDate     = $Postdata['FromDate']     ?? '';
    $toDate       = $Postdata['ToDate']       ?? '';
    $department   = $Postdata['Department']   ?? '';
    $logedUsersId = $Postdata['LogedUsersId'] ?? '';
} else {
    $compId       = '';
    $fromDate     = '';
    $toDate       = '';
    $department   = '';
    $logedUsersId = '';
}

if ($compId == '' || $fromDate == '' || $toDate == '') {
    $message = 'CompanyID, FromDate and ToDate are required.';
    goto NoData;
}

// Optional department filter
$deptFilter = '';
if ($department != '') {
    $deptFilter = " AND lr.Department='$department'";
}

// Query 1 - Per telecaller call stats
$statsQue = "SELECT lr.Userid, ud.FullName,
               COUNT(*) as TotalCalls,
               SUM(lr.CallDuration) as TotalDuration,
               AVG(lr.CallDuration) as AvgDuration,
               SUM(CASE WHEN lr.Priority='Hot Lead' THEN 1 ELSE 0 END) as HotLeads,
               SUM(CASE WHEN lr.LeadResult='Sucessfull' THEN 1 ELSE 0 END) as Conversions,
               SUM(CASE WHEN lr.LeadResult='Pending' THEN 1 ELSE 0 END) as Pending
             FROM LeadResponse lr
             LEFT JOIN UserDetails ud ON lr.Userid = ud.UserID
             WHERE lr.CompanyID='$compId'
               AND lr.AddStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
               $deptFilter
             GROUP BY lr.Userid
             ORDER BY TotalCalls DESC;";
$statsResult = mysqli_query($conn, $statsQue);

$leaderboard = array();
$rank = 1;
if (mysqli_num_rows($statsResult) >= 1) {
    while ($row = $statsResult->fetch_assoc()) {
        $entry = array(
            'rank'         => $rank,
            'Userid'       => $row['Userid'],
            'FullName'     => $row['FullName'] ?? $row['Userid'],
            'TotalCalls'   => (int)$row['TotalCalls'],
            'TotalDuration'=> (int)$row['TotalDuration'],
            'AvgDuration'  => round((float)$row['AvgDuration'], 2),
            'HotLeads'     => (int)$row['HotLeads'],
            'Conversions'  => (int)$row['Conversions'],
            'Pending'      => (int)$row['Pending'],
            'responses'    => array(),
        );
        array_push($leaderboard, $entry);
        $rank++;
    }
}

// Query 2 - Top 5 responses per telecaller
foreach ($leaderboard as $idx => $entry) {
    $userId = $entry['Userid'];
    $respQue = "SELECT lr.Response, COUNT(*) as UseCount
                FROM LeadResponse lr
                WHERE lr.CompanyID='$compId'
                  AND lr.Userid='$userId'
                  AND lr.AddStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
                GROUP BY lr.Response
                ORDER BY UseCount DESC
                LIMIT 5;";
    $respResult = mysqli_query($conn, $respQue);
    $responses  = array();
    if (mysqli_num_rows($respResult) >= 1) {
        while ($rrow = $respResult->fetch_assoc()) {
            array_push($responses, array(
                'response' => $rrow['Response'],
                'count'    => (int)$rrow['UseCount'],
            ));
        }
    }
    $leaderboard[$idx]['responses'] = $responses;
}

if (count($leaderboard) < 1) {
    $message = 'No performance data found for the given period.';
    goto NoData;
}

$Resultdata['leaderboard'] = $leaderboard;
$Resultdata['totalUsers']  = count($leaderboard);
$message = 'Performance report generated.';
goto GotData;

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);
?>
