<?php
include('../db.php');
include('../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) {
    setresult(false, "No Data Received...", array());
}

$CompanyID   = $Postdata['CompanyID']   ?? $Postdata['CompId']   ?? '';
$CompanyName = $Postdata['CompanyName'] ?? $Postdata['CompName'] ?? '';
$Response    = ucwords(strtolower($Postdata['Response'] ?? ''));
$NeedIntDate = $Postdata['NeedIntDate'] ?? '0';
$NeedRemark  = $Postdata['NeedRemark']  ?? '0';
$SendSms     = $Postdata['SendSms']     ?? '0';
$SendMail    = $Postdata['SendMail']    ?? '0';
$LastUpdateBy = $Postdata['LogedUsersId'] ?? $Postdata['LogedID'] ?? '';
$TableId     = $Postdata['TableId']     ?? '';

if ($Response == '') {
    setresult(false, "Please enter response name", array());
}

$Stamp = date("Y-m-d G:i:s");

if ($TableId != '') {
    $Update = "UPDATE ResponsesDetails SET Response = '$Response', NeedIntDate = '$NeedIntDate', NeedRemark = '$NeedRemark', SendSms = '$SendSms', SendMail = '$SendMail', LastUpdateBy = '$LastUpdateBy', LastUpdateStamp = '$Stamp' WHERE Table_id = '$TableId';";
    $result1 = mysqli_query($conn, $Update);
    if ($conn->affected_rows >= 1) {
        setresult(true, "Response updated", array());
    } else {
        setresult(false, "Failed to update response", array());
    }
}

$check = "SELECT * FROM ResponsesDetails WHERE CompanyID = '$CompanyID' AND Response = '$Response';";
$result1 = mysqli_query($conn, $check);
if ($conn->affected_rows >= 1) {
    setresult(false, "Response already exists", array());
}

$Que = "INSERT INTO ResponsesDetails (CompanyID, CompanyName, Response, NeedIntDate, NeedRemark, SendSms, SendMail, LastUpdateBy, LastUpdateStamp) VALUE ('$CompanyID', '$CompanyName', '$Response', '$NeedIntDate', '$NeedRemark', '$SendSms', '$SendMail', '$LastUpdateBy', '$Stamp');";
$result = mysqli_query($conn, $Que);
if ($conn->affected_rows >= 1) {
    setresult(true, "Response added successfully", array());
} else {
    setresult(false, "Something went wrong...", array());
}
?>
