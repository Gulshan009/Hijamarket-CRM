<?php
include('../db.php');
include('../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata == null) { setresult(false, 'No data received', array()); }

$CompanyID  = $Postdata['CompanyID']  ?? '';
$Operation  = $Postdata['Operation']  ?? 'get'; // get | save
$ScriptText = $Postdata['ScriptText'] ?? '';
$UpdatedBy  = $Postdata['UserID']     ?? '';
$Stamp      = date('Y-m-d G:i:s');

if ($Operation === 'get') {
    $Que = "SELECT ScriptText, UpdatedBy, UpdatedAt FROM CallScript
            WHERE CompanyID = '$CompanyID' LIMIT 1;";
    $result = mysqli_query($conn, $Que);
    if (mysqli_num_rows($result) >= 1) {
        $row = $result->fetch_assoc();
        setresult(true, 'Script found', $row);
    } else {
        setresult(true, 'No script', array('ScriptText' => '', 'UpdatedBy' => '', 'UpdatedAt' => ''));
    }
}

if ($Operation === 'save') {
    if ($ScriptText === '') { setresult(false, 'Script text is empty', array()); }
    $ScriptText = mysqli_real_escape_string($conn, $ScriptText);

    // Check if exists
    $check = mysqli_query($conn, "SELECT Table_id FROM CallScript WHERE CompanyID='$CompanyID' LIMIT 1;");
    if (mysqli_num_rows($check) >= 1) {
        $row = $check->fetch_assoc();
        $id = $row['Table_id'];
        $Que = "UPDATE CallScript SET ScriptText='$ScriptText', UpdatedBy='$UpdatedBy', UpdatedAt='$Stamp'
                WHERE Table_id='$id';";
    } else {
        $Que = "INSERT INTO CallScript (CompanyID, ScriptText, UpdatedBy, UpdatedAt)
                VALUES ('$CompanyID', '$ScriptText', '$UpdatedBy', '$Stamp');";
    }
    mysqli_query($conn, $Que);
    if ($conn->affected_rows >= 1) {
        setresult(true, 'Script saved', array());
    } else {
        setresult(false, 'Failed to save script', array());
    }
}
?>
