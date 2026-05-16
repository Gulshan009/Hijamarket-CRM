<?php
include '../db.php';
include ('../setresult.php');
$Resultdata = array();
$Postdata = json_decode(file_get_contents('php://input'), true);
if($Postdata != null){
    $CompID = $Postdata['CompID'];
    $LogedUser = $Postdata['UserID'];
    
    $FrDate = $Postdata['FrDate'];
    $ToDate = $Postdata['ToDate'];
    
}


// Follow-ups: leads assigned to this telecaller that have been called (priority set)
// Also include admin-pre-assigned leads not yet responded to
$querry = "SELECT * FROM LeadsDataBase
    WHERE IssuedUser = '$LogedUser'
      AND CompanyID  = '$CompID'
      AND (
        LastPriority LIKE('%lead')
        OR (IssuedID != 'NA' AND IssuedID != '' AND (LastResponse = 'NA' OR LastResponse = ''))
      )
    ORDER BY IssueStamp DESC";
$result = mysqli_query($conn, $querry);
if ($conn->affected_rows >= 1) {
    while ($row = $result->fetch_assoc()) {
        $RespStamp = $row['LastIntDate'];
        $row['LastIntDate'] = ($RespStamp && $RespStamp != '0000-00-00')
            ? date("d-M-y", strtotime($RespStamp)) : '';
        array_push($Resultdata, $row);
    }
    goto GotData;
} else {
    goto NoData;
}




GotData:
    setresult(true,$message,$Resultdata);
NoData:
    setresult(false,$message,$Resultdata);

?>