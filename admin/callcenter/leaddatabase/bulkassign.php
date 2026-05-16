<?php
include('../db.php');
include('../setresult.php');
include('../setupdateStamp.php');
include('../logaudit.php');

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) { setresult(false, 'No data received', array()); }

$CompanyID   = $Postdata['CompanyID']   ?? '';
$TableIds    = $Postdata['TableIds']    ?? [];
$AssignTo    = $Postdata['AssignTo']    ?? '';
$LogedUserId = $Postdata['UserID']      ?? '';
$LogedUserName = $Postdata['UserName']  ?? '';
$Operation   = $Postdata['Operation']  ?? 'assign';
$NewDept     = $Postdata['Department'] ?? '';
$AllSelect   = $Postdata['AllSelect']  ?? false;
$Stamp       = date('Y-m-d G:i:s');

// When "Select All" is used, fetch all matching IDs using the same filter logic
if ($AllSelect == true || $AllSelect === 'true') {
    $LogedUserCompId = $Postdata['LogedUserCompId'] ?? $CompanyID;
    $LogedUsersPost  = $Postdata['LogedUsersPost']  ?? '';
    $CompFilter = ($LogedUsersPost == 'Super Admin' || $LogedUserCompId == 'agc202101')
        ? '' : " AND CompanyID = '$LogedUserCompId'";

    $Isfilter   = $Postdata['Isfilter']   ?? false;
    $FilterName = $Postdata['FilterName'] ?? '';
    $FromDate   = $Postdata['FromDate']   ?? '';
    $ToDate     = $Postdata['ToDate']     ?? '';
    $dateQue    = '';
    if ($FromDate != '') {
        $toEnd   = date('Y-m-d', strtotime($ToDate)) . ' 23:59:59';
        $dateQue = " AND AddStamp BETWEEN '$FromDate' AND '$toEnd'";
    }

    $filterSql = "SELECT Table_id FROM LeadsDataBase WHERE FullName <> '' $dateQue $CompFilter";
    if ($Isfilter && $FilterName == 'Available Leads') {
        $filterSql = "SELECT Table_id FROM LeadsDataBase WHERE IssuedID='NA' $CompFilter";
    } elseif ($Isfilter && $FilterName == 'Recent Uploads') {
        $today = date('Y-m-d');
        $filterSql = "SELECT Table_id FROM LeadsDataBase WHERE DATE(AddStamp)='$today' $CompFilter";
    }

    $fetchResult = mysqli_query($conn, $filterSql);
    if ($fetchResult) {
        $TableIds = array_column(mysqli_fetch_all($fetchResult, MYSQLI_ASSOC), 'Table_id');
    }
}

if (empty($TableIds)) { setresult(false, 'No leads selected', array()); }

$ids = implode(',', array_map('intval', $TableIds));
$updated = 0;

if ($Operation === 'assign' && $AssignTo !== '') {
    $Uniqueid = uniqid() . '_' . $AssignTo;
    $Que = "UPDATE LeadsDataBase SET IssuedUser='$AssignTo', IssuedID='$Uniqueid',
            IssueStamp='$Stamp', LastUpdateBy='$LogedUserId', LastUpdateStamp='$Stamp'
            WHERE Table_id IN ($ids);";
    mysqli_query($conn, $Que);
    $updated = $conn->affected_rows;
    logaudit($conn, $CompanyID, $LogedUserId, $LogedUserName, 'BULK_ASSIGN', 'LeadsDataBase',
        implode(',', $TableIds), "Assigned $updated leads to $AssignTo");
}

if ($Operation === 'unassign') {
    $Que = "UPDATE LeadsDataBase SET IssuedUser='', IssuedID='NA',
            IssueStamp='0000-00-00 00:00:00', LastUpdateBy='$LogedUserId', LastUpdateStamp='$Stamp'
            WHERE Table_id IN ($ids);";
    mysqli_query($conn, $Que);
    $updated = $conn->affected_rows;
}

if ($Operation === 'changedept' && $NewDept !== '') {
    $NewDept = mysqli_real_escape_string($conn, $NewDept);
    $Que = "UPDATE LeadsDataBase SET Departments='$NewDept',
            LastUpdateBy='$LogedUserId', LastUpdateStamp='$Stamp'
            WHERE Table_id IN ($ids);";
    mysqli_query($conn, $Que);
    $updated = $conn->affected_rows;
}

if ($Operation === 'delete') {
    $Que = "DELETE FROM LeadsDataBase WHERE Table_id IN ($ids);";
    mysqli_query($conn, $Que);
    $updated = $conn->affected_rows;
    logaudit($conn, $CompanyID, $LogedUserId, $LogedUserName, 'BULK_DELETE', 'LeadsDataBase',
        implode(',', $TableIds), "Deleted $updated leads");
}

if ($updated >= 0) {
    settableupdate($CompanyID, 'LeadsDataBase');
    setresult(true, "$updated leads updated", array('Updated' => $updated));
} else {
    setresult(false, 'Operation failed', array());
}
?>
