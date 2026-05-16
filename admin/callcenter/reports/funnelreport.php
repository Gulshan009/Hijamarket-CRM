<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $compId     = $Postdata['CompanyID']  ?? '';
    $fromDate   = $Postdata['FromDate']   ?? '';
    $toDate     = $Postdata['ToDate']     ?? '';
    $department = $Postdata['Department'] ?? '';
} else {
    $compId     = '';
    $fromDate   = '';
    $toDate     = '';
    $department = '';
}

if ($compId == '' || $fromDate == '' || $toDate == '') {
    $message = 'CompanyID, FromDate and ToDate are required.';
    goto NoData;
}

// Optional department filter
$deptFilter      = '';
$deptFilterResp  = '';
if ($department != '') {
    $deptFilter     = " AND Departments='$department'";
    $deptFilterResp = " AND Departments='$department'";
}

// Helper: single-count query
function getFunnelCount($conn, $que) {
    $result = mysqli_query($conn, $que);
    if (mysqli_num_rows($result) >= 1) {
        $row = $result->fetch_assoc();
        return (int)($row['Count'] ?? 0);
    }
    return 0;
}

// Stage 1 - TotalLeads added in date range
$q1 = "SELECT COUNT(*) as 'Count' FROM LeadsDataBase
       WHERE CompanyID='$compId'
         AND AddStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
         $deptFilter;";
$totalLeads = getFunnelCount($conn, $q1);

// Stage 2 - Issued in date range
$q2 = "SELECT COUNT(*) as 'Count' FROM LeadsDataBase
       WHERE CompanyID='$compId'
         AND IssuedUser != ''
         AND IssueStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
         $deptFilter;";
$issuedLeads = getFunnelCount($conn, $q2);

// Stage 3 - Called (RespCount > 0 and RespStamp in range)
$q3 = "SELECT COUNT(*) as 'Count' FROM LeadsDataBase
       WHERE CompanyID='$compId'
         AND RespCount > 0
         AND RespStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
         $deptFilter;";
$calledLeads = getFunnelCount($conn, $q3);

// Stage 4 - Interested (Hot Lead)
$q4 = "SELECT COUNT(*) as 'Count' FROM LeadsDataBase
       WHERE CompanyID='$compId'
         AND LastPriority='Hot Lead'
         AND RespStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
         $deptFilter;";
$interestedLeads = getFunnelCount($conn, $q4);

// Stage 5 - Closed/Successful
$q5 = "SELECT COUNT(*) as 'Count' FROM LeadsDataBase
       WHERE CompanyID='$compId'
         AND LastLeadResult='Sucessfull'
         AND RespStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
         $deptFilter;";
$closedLeads = getFunnelCount($conn, $q5);

// Calculate conversion rates (stage / previous stage * 100)
function convRate($current, $previous) {
    if ($previous > 0) {
        return round($current * 100 / $previous, 2);
    }
    return 0.0;
}

$stages = array(
    array('name' => 'Total Leads',  'count' => $totalLeads,    'rate' => 100.0),
    array('name' => 'Issued',       'count' => $issuedLeads,   'rate' => convRate($issuedLeads,   $totalLeads)),
    array('name' => 'Called',       'count' => $calledLeads,   'rate' => convRate($calledLeads,   $issuedLeads)),
    array('name' => 'Interested',   'count' => $interestedLeads,'rate'=> convRate($interestedLeads,$calledLeads)),
    array('name' => 'Closed',       'count' => $closedLeads,   'rate' => convRate($closedLeads,   $interestedLeads)),
);

// Top responses in date range
$topRespQue = "SELECT Response, COUNT(*) as 'Count'
               FROM LeadResponse
               WHERE CompanyID='$compId'
                 AND AddStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
                 $deptFilterResp
               GROUP BY Response
               ORDER BY Count DESC
               LIMIT 10;";
$topRespResult = mysqli_query($conn, $topRespQue);
$topResponses  = array();
if (mysqli_num_rows($topRespResult) >= 1) {
    while ($row = $topRespResult->fetch_assoc()) {
        array_push($topResponses, array(
            'response' => $row['Response'],
            'count'    => (int)$row['Count'],
        ));
    }
}

// Average call duration in date range
$avgDurQue = "SELECT AVG(CallDuration) as 'AvgDur'
              FROM LeadResponse
              WHERE CompanyID='$compId'
                AND AddStamp BETWEEN '$fromDate 00:00:00' AND '$toDate 23:59:59'
                $deptFilterResp;";
$avgDurResult = mysqli_query($conn, $avgDurQue);
$avgCallDuration = 0;
if (mysqli_num_rows($avgDurResult) >= 1) {
    $avgRow = $avgDurResult->fetch_assoc();
    $avgCallDuration = round((float)($avgRow['AvgDur'] ?? 0), 2);
}

$Resultdata['stages']          = $stages;
$Resultdata['topResponses']    = $topResponses;
$Resultdata['avgCallDuration'] = $avgCallDuration;
$message = 'Funnel report generated.';
goto GotData;

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);
?>
