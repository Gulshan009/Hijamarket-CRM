<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) { $message = 'No Data'; goto Fail; }

$CompanyID = $Postdata['CompanyID'] ?? '';
$UserID    = $Postdata['UserID']    ?? '';
$Post      = $Postdata['Post']      ?? '';   // 'Telecaller', 'Manager', or '' for all

if ($CompanyID == '') { $message = 'CompanyID required'; goto Fail; }

$postFilter = ($Post != '') ? "AND Designation='$Post'" : '';

// Fetch users with their current lead counts
$query = "
    SELECT
        l.UserID,
        l.FullName,
        l.Designation,
        l.Departments  AS Department,
        l.UserStatus,
        COUNT(ld.Table_id) AS LeadCount
    FROM LoginDetails l
    LEFT JOIN LeadsDataBase ld
        ON ld.IssuedUser = l.UserID
        AND ld.CompanyID = '$CompanyID'
        AND (ld.LastLeadResult = 'NA' OR ld.LastLeadResult = '' OR ld.LastLeadResult IS NULL)
    WHERE l.CompanyID = '$CompanyID'
      $postFilter
    GROUP BY l.UserID, l.FullName, l.Designation, l.Departments, l.UserStatus
    ORDER BY LeadCount ASC, l.FullName ASC;
";

$result = mysqli_query($conn, $query);
if (!$result) { $message = 'Query failed'; goto Fail; }

while ($row = $result->fetch_assoc()) {
    $row['UserStatus'] = ($row['UserStatus'] == '1' || $row['UserStatus'] == 'Active') ? 'Active' : 'Blocked';
    array_push($Resultdata, $row);
}

if (count($Resultdata) == 0) { $message = 'No users found'; goto Fail; }

$message = 'Success';
setresult(true, $message, $Resultdata);
Fail:
setresult(false, $message, $Resultdata);
?>
