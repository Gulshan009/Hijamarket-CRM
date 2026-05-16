<?php
include('../db.php');
include('../setresult.php');
include('../setupdateStamp.php');
include('../logaudit.php');
$ResultMsj = "No Data Found...";

$Postdata = json_decode(file_get_contents('php://input'), true);
if($Postdata == null){
    goto Fail;
}

$TableID   = $Postdata['TableID']  ?? '';
$CompanyID = $Postdata['CompID']   ?? $Postdata['CompId']  ?? '';
$LogedID   = $Postdata['LogedID']  ?? $Postdata['LogedUsersId'] ?? $Postdata['UserId'] ?? '';
$LogedName = $Postdata['LogedName'] ?? $Postdata['LogedUsersName'] ?? '';
$Resultdata = array();

if (empty($TableID)) { setresult(false, "Invalid TableID", $Resultdata); }

$delete_data = "DELETE FROM LeadsDataBase WHERE Table_id = '$TableID';";
$result = mysqli_query($conn, $delete_data);
if ($conn->affected_rows >= 1) {
    if (!empty($CompanyID)) settableupdate($CompanyID, 'LeadsDataBase');
    logaudit($conn, $CompanyID, $LogedID, $LogedName, 'LEAD_DELETED', 'LeadsDataBase', $TableID, "Lead Table_id=$TableID deleted");
    setresult(true, "Lead deleted", $Resultdata);
} else {
    setresult(false, "Failed to delete lead", $Resultdata);
}


Fail:
setresult(false,"Failed to delete lead",$Resultdata);


?>