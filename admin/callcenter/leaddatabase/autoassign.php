<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $compId       = $Postdata['CompanyID']    ?? '';
    $dept         = $Postdata['Department']   ?? '';
    $leadCount    = (int)($Postdata['LeadCount']    ?? 1);
    $logedUsersId = $Postdata['LogedUsersId'] ?? '';
} else {
    $compId       = '';
    $dept         = '';
    $leadCount    = 1;
    $logedUsersId = '';
}

if ($compId == '' || $dept == '') {
    $message = 'CompanyID and Department are required.';
    goto NoData;
}

if ($leadCount < 1) { $leadCount = 1; }

// Get active telecallers in the department
$callersQue = "SELECT UserID FROM LoginDetails
               WHERE CompanyID='$compId'
                 AND Designation='Telecaller'
                 AND UserStatus=1
                 AND Departments LIKE '%$dept%'
               ORDER BY LastLogin DESC;";
$callersResult = mysqli_query($conn, $callersQue);
if (mysqli_num_rows($callersResult) < 1) {
    $message = 'No active telecallers found for this department.';
    goto NoData;
}

$callers = array();
while ($row = $callersResult->fetch_assoc()) {
    array_push($callers, $row['UserID']);
}

// Get last assigned user from AssignmentQueue
$queueQue = "SELECT LastAssignedUserID FROM AssignmentQueue
             WHERE CompanyID='$compId' AND Department='$dept'
             LIMIT 1;";
$queueResult = mysqli_query($conn, $queueQue);
$lastAssignedUserID = '';
$queueExists = false;
if (mysqli_num_rows($queueResult) >= 1) {
    $queueRow = $queueResult->fetch_assoc();
    $lastAssignedUserID = $queueRow['LastAssignedUserID'] ?? '';
    $queueExists = true;
}

// Round-robin: find next user after lastAssignedUserID
$nextUser = $callers[0]; // default to first
if ($lastAssignedUserID != '') {
    $lastIndex = array_search($lastAssignedUserID, $callers);
    if ($lastIndex !== false) {
        $nextIndex = ($lastIndex + 1) % count($callers);
        $nextUser  = $callers[$nextIndex];
    }
}

// Get unassigned leads ordered by LeadScore DESC
$leadsQue = "SELECT Table_id FROM LeadsDataBase
             WHERE CompanyID='$compId'
               AND Departments='$dept'
               AND IssuedUser=''
               AND LastLeadResult='NA'
             ORDER BY LeadScore DESC
             LIMIT $leadCount;";
$leadsResult = mysqli_query($conn, $leadsQue);
if (mysqli_num_rows($leadsResult) < 1) {
    $message = 'No unassigned leads available.';
    goto NoData;
}

$leadIds = array();
while ($row = $leadsResult->fetch_assoc()) {
    array_push($leadIds, $row['Table_id']);
}

// Assign leads to next user
$issuedId  = uniqid();
$idsIn     = "'" . implode("','", $leadIds) . "'";
$assignQue = "UPDATE LeadsDataBase
              SET IssuedUser='$nextUser',
                  IssuedID='" . $issuedId . "',
                  IssueStamp=NOW()
              WHERE Table_id IN ($idsIn);";
$assignResult = mysqli_query($conn, $assignQue);
$assignedCount = $conn->affected_rows;

if ($assignedCount < 1) {
    $message = 'Failed to assign leads.';
    goto NoData;
}

// Update or insert AssignmentQueue
if ($queueExists) {
    $queueUpdateQue = "UPDATE AssignmentQueue
                       SET LastAssignedUserID='$nextUser', UpdateStamp=NOW()
                       WHERE CompanyID='$compId' AND Department='$dept';";
} else {
    $queueUpdateQue = "INSERT INTO AssignmentQueue (CompanyID, Department, LastAssignedUserID, UpdateStamp)
                       VALUES ('$compId', '$dept', '$nextUser', NOW());";
}
mysqli_query($conn, $queueUpdateQue);

$Resultdata['assigned'] = $assignedCount;
$Resultdata['toUser']   = $nextUser;
$Resultdata['leadIds']  = $leadIds;
$message = 'Leads assigned successfully.';
goto GotData;

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);
?>
