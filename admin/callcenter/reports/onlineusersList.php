<?php
include '../db.php';
include '../setresult.php';

$Resultdata = array();
$message = '';
$Postdata = json_decode(file_get_contents('php://input'), true);

$CompID   = $Postdata['LogedUserCompId'] ?? '';
$LogedUser = $Postdata['UserID'] ?? '';
$UserPost  = $Postdata['LogedUsersPost'] ?? '';

$Stamp       = date("Y-m-d G:i:s");
$Todaydate   = date("Y-m-d");
$TodayStart  = $Todaydate . ' 00:00:00';
$TodayEnd    = $Todaydate . ' 23:59:59';
// Online if active within last 5 minutes
$OnlineThresh = date("Y-m-d G:i:s", strtotime($Stamp) - 300);

// Company filter (super admin sees all)
$CompFilter = ($UserPost === 'Super Admin' || $CompID === 'agc202101')
    ? ''
    : " AND ld.CompanyID = '$CompID' ";

// Get all active users with their work/call stats
$Que = "
SELECT
    ld.UserID,
    ld.FullName,
    ld.Designation,
    ld.Departments,
    ld.CompanyID,
    ld.CompanyName,
    COALESCE(wh.LastWorkStamp, '2000-01-01') AS LastWorkStamp,
    COALESCE(
        (SELECT COUNT(*) FROM LeadResponse lr
         WHERE lr.Userid = ld.UserID
           AND lr.AddStamp BETWEEN '$TodayStart' AND '$TodayEnd'),
        0
    ) AS TodayCalls,
    COALESCE(
        (SELECT COUNT(*) FROM LeadResponse lr
         WHERE lr.Userid = ld.UserID
           AND lr.AddStamp BETWEEN '$TodayStart' AND '$TodayEnd'
           AND lr.LeadResult = 'Sucessfull'),
        0
    ) AS TodayConversions,
    COALESCE(
        (SELECT ROUND(AVG(CAST(lr.CallDuration AS UNSIGNED)), 0)
         FROM LeadResponse lr
         WHERE lr.Userid = ld.UserID
           AND lr.AddStamp BETWEEN '$TodayStart' AND '$TodayEnd'
           AND lr.CallDuration > 0),
        0
    ) AS AvgCallDuration,
    COALESCE(
        (SELECT COUNT(*) FROM LeadsDataBase ldb
         WHERE ldb.IssuedUser = ld.UserID
           AND (ldb.LastLeadResult = 'Pending' OR ldb.LastResponse = 'NA')),
        0
    ) AS PendingLeads,
    COALESCE(
        (SELECT COUNT(*) FROM LeadsDataBase ldb
         WHERE ldb.IssuedUser = ld.UserID
           AND ldb.LastIntDate = '$Todaydate'
           AND ldb.LastLeadResult = 'Pending'),
        0
    ) AS FollowUpToday
FROM LoginDetails ld
LEFT JOIN (
    SELECT User_Id, MAX(LastWorkStamp) AS LastWorkStamp
    FROM UserWorkhrs
    GROUP BY User_Id
) wh ON wh.User_Id = ld.UserID
WHERE ld.UserStatus = 1
  AND ld.Designation IN ('Telecaller','Manager','Admin')
  $CompFilter
ORDER BY LastWorkStamp DESC;
";

$result = mysqli_query($conn, $Que);
if (mysqli_num_rows($result) >= 1) {
    while ($row = $result->fetch_assoc()) {
        $lastWork = $row['LastWorkStamp'];
        $isonline = strtotime($lastWork) > strtotime($OnlineThresh);

        $onedata = array();
        $onedata['UserID']          = $row['UserID'];
        $onedata['FullName']        = $row['FullName'];
        $onedata['Designation']     = $row['Designation'];
        $onedata['Departments']     = $row['Departments'];
        $onedata['CompanyID']       = $row['CompanyID'];
        $onedata['CompanyName']     = $row['CompanyName'];
        $onedata['Isonlie']         = $isonline;
        $onedata['LastLogin']       = date('d-M h:i A', strtotime($lastWork));
        $onedata['TodayCalls']      = (int)$row['TodayCalls'];
        $onedata['TodayConversions']= (int)$row['TodayConversions'];
        $onedata['AvgCallDuration'] = (int)$row['AvgCallDuration'];
        $onedata['PendingLeads']    = (int)$row['PendingLeads'];
        $onedata['FollowUpToday']   = (int)$row['FollowUpToday'];

        array_push($Resultdata, $onedata);
    }
}

setresult(true, $message, $Resultdata);
?>
