<?php
include('../db.php');
include('../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) {
    setresult(false, "No Data Received...", array());
}

$CompanyID    = $Postdata['CompanyID']   ?? $Postdata['CompId']   ?? '';
$CompanyName  = $Postdata['CompanyName'] ?? $Postdata['CompName'] ?? '';
$Department   = ucwords(strtolower($Postdata['Department'] ?? ''));
$ResponsesList = $Postdata['Responses']  ?? null;
$LastUpdateBy = $Postdata['LogedUsersId'] ?? $Postdata['LogedID'] ?? '';
$Tableid      = $Postdata['Tableid']     ?? $Postdata['TableId']  ?? '';

if ($ResponsesList == null) {
    setresult(false, "Please select responses", array());
}

$Stamp = date("Y-m-d G:i:s");

// Responses can arrive as array or comma-separated string
if (is_array($ResponsesList)) {
    $Responses = implode(",", $ResponsesList);
} else {
    $Responses = $ResponsesList;
}

if ($Department == '') {
    setresult(false, "Please enter department name", array());
}

if ($Tableid != '') {
    $update = "UPDATE DepartmentsDetails SET Department = '$Department', Responses = '$Responses', LastUpdateBy = '$LastUpdateBy', LastUpdateStamp = '$Stamp' WHERE Table_id = '$Tableid';";
    $result1 = mysqli_query($conn, $update);
    if ($conn->affected_rows >= 1) {
        setresult(true, "Department updated", array());
    } else {
        setresult(false, "Failed to update department", array());
    }
}

$check = "SELECT * FROM DepartmentsDetails WHERE CompanyID = '$CompanyID' AND Department = '$Department';";
$result1 = mysqli_query($conn, $check);
if ($conn->affected_rows >= 1) {
    setresult(false, "Department already exists", array());
}

$Que = "INSERT INTO DepartmentsDetails (CompanyID, CompanyName, Department, Responses, LastUpdateBy, LastUpdateStamp) VALUE ('$CompanyID', '$CompanyName', '$Department', '$Responses', '$LastUpdateBy', '$Stamp');";
$result = mysqli_query($conn, $Que);
if ($conn->affected_rows >= 1) {
    setresult(true, "Department added successfully", array());
} else {
    setresult(false, "Something went wrong...", array());
}
?>
