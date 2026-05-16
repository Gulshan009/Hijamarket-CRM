<?php
include '../db.php';
include ('../setresult.php');
$Resultdata = array();
$Postdata = json_decode(file_get_contents('php://input'), true);
if($Postdata != null){
    $CompID           = $Postdata['CompID']           ?? '';
    $LogedUser        = $Postdata['UserID']           ?? '';
    $isdepartfilter   = $Postdata['isdepartfilter']   ?? false;
    $islocationfilter = $Postdata['islocationfilter'] ?? false;
    $Departfilter     = $Postdata['Departfilter']     ?? '';
    $Country          = $Postdata['Country']          ?? '';
    $State            = $Postdata['State']            ?? '';
    $City             = $Postdata['City']             ?? '';
    $predata          = $Postdata['predata']          ?? '';
    $LogedUserCompId  = $Postdata['LogedUserCompId']  ?? '';
    $LogedUsersId     = $Postdata['LogedUsersId']     ?? '';
}else{
    goto NoData;
}

$Uniqueid = uniqid()."_".$LogedUser;
$timestamp = date("Y-m-d G:i:s");
$message = "No data available.";

if($isdepartfilter == true){
    $departque = " AND Departments = '$Departfilter' ";
}
if($islocationfilter == true){
    if($Country != "") $Country_que = " AND Country = '$Country' ";
    if($State   != "") $State_que   = " AND State = '$State' ";
    if($City    != "") $City_que    = " AND City = '$City' ";
}

$repeate_Filter = " AND CRepeateCount = '1' ";
$CompFilter     = " AND CompanyID = '$LogedUserCompId' ";

// ── Step 1: Check for admin-pre-assigned leads first ─────────────────────────
// Admin assigns leads via bulkassign.php which sets IssuedUser + IssuedID (non-NA)
// but LastResponse stays 'NA'. Serve those before pulling from the open pool.
$preAssignQue = "SELECT * FROM LeadsDataBase
    WHERE IssuedUser = '$LogedUser'
      AND IssuedID   != 'NA'
      AND IssuedID   != ''
      AND (LastResponse = 'NA' OR LastResponse = '')
      $CompFilter
    ORDER BY IssueStamp ASC
    LIMIT 1;";
$preResult = mysqli_query($conn, $preAssignQue);
if ($preResult && mysqli_num_rows($preResult) >= 1) {
    while ($row = $preResult->fetch_assoc()) {
        array_push($Resultdata, $row);
    }
    $isDNC = false;
    $leadMobile    = $Resultdata[0]['Mobile']    ?? '';
    $leadAltMobile = $Resultdata[0]['AltMobile'] ?? '';
    if ($leadMobile != '' || $leadAltMobile != '') {
        $dncRes = mysqli_query($conn, "SELECT Table_id FROM DNCList WHERE CompanyID='$CompID' AND (Mobile='$leadMobile' OR Mobile='$leadAltMobile') LIMIT 1;");
        if (mysqli_num_rows($dncRes) > 0) $isDNC = true;
    }
    foreach ($Resultdata as &$item) { $item['isDNC'] = $isDNC; }
    unset($item);
    goto GotData;
}

// ── Step 2: Pull a fresh lead from the unassigned pool ────────────────────────
$allow = "UPDATE LeadsDataBase
    SET IssuedID = '$Uniqueid', IssueStamp = '$timestamp', IssuedUser = '$LogedUser'
    WHERE FullName <> ''
      AND IssuedID = 'NA'
      $repeate_Filter $departque $Country_que $State_que $City_que $CompFilter
    LIMIT 1;";
$result = mysqli_query($conn, $allow);
if ($conn->affected_rows >= 1) {

    if ($predata > 1) {
        // Optionally un-issue the previous skipped lead (currently disabled)
        // mysqli_query($conn, "UPDATE LeadsDataBase SET IssuedID='NA', IssueStamp='0000-00-00 00:00:00', IssuedUser='' WHERE Table_id='$predata';");
    }

    $querry = "SELECT * FROM LeadsDataBase WHERE IssuedID = '$Uniqueid';";
    $result = mysqli_query($conn, $querry);
    if (mysqli_num_rows($result) >= 1) {
        while ($row = $result->fetch_assoc()) {
            array_push($Resultdata, $row);
        }
        $isDNC = false;
        $leadMobile    = $Resultdata[0]['Mobile']    ?? '';
        $leadAltMobile = $Resultdata[0]['AltMobile'] ?? '';
        if ($leadMobile != '' || $leadAltMobile != '') {
            $dncRes = mysqli_query($conn, "SELECT Table_id FROM DNCList WHERE CompanyID='$CompID' AND (Mobile='$leadMobile' OR Mobile='$leadAltMobile') LIMIT 1;");
            if (mysqli_num_rows($dncRes) > 0) $isDNC = true;
        }
        foreach ($Resultdata as &$item) { $item['isDNC'] = $isDNC; }
        unset($item);
        goto GotData;
    } else {
        goto NoData;
    }
} else {
    goto NoData;
}




GotData:
    setresult(true,$message,$Resultdata);
NoData:
    setresult(false,$message,$Resultdata);

?>