<?php
include '../db.php';
include '../setresult.php';
include '../setupdateStamp.php';

$message = 'No Data Received';

function propercase($value){
    return ucwords(strtolower($value)); 
}

$Postdata = json_decode(file_get_contents('php://input'), true);
if($Postdata != null){
$LogedUserId = $Postdata['LogedUsersId'] ?? $Postdata['LogedUserID'] ?? '';
$LogedUserName = $Postdata['LogedUsersName'] ?? $Postdata['LogedUserName'] ?? '';
$LogedUserCompId = $Postdata['LogedUserCompId'] ?? $Postdata['LogedUserCompID'] ?? '';
$IsNewCompany = $Postdata['IsNewCompany'] ?? '1';
$PreTableId = $Postdata['TableId'] ?? '';
$CompanyId = $Postdata['CompId'] ?? '';
$CompanyName = $Postdata['CompName'] ?? $Postdata['CompanyName'] ?? '';
$CompanyStatus = $Postdata['CompStatus'] ?? $Postdata['CompanyStatus'] ?? '1';
$FullAddress = propercase($Postdata['FullAddress'] ?? '');
$Mobile = $Postdata['CompMobile'] ?? $Postdata['Mobile'] ?? '';
$AltMobile = $Postdata['CompAltMobile'] ?? $Postdata['AltMobile'] ?? '';
$Email = strtolower($Postdata['CompEmail'] ?? $Postdata['Email'] ?? '');
$Website = strtolower($Postdata['Website'] ?? '');
$GSTIN = $Postdata['GSTIN'] ?? '';
$Country = propercase($Postdata['Country'] ?? '');
$State = propercase($Postdata['State'] ?? '');
$City = propercase($Postdata['City'] ?? '');
$Prefix = strtolower($Postdata['CompPrefix'] ?? $Postdata['Prefix'] ?? '');
$EnableSms = $Postdata['SmsEnable'] ?? $Postdata['CanSendSms'] ?? '0';
$EnableMail = $Postdata['MailEnable'] ?? $Postdata['CanSendMail'] ?? '0';
$LastUpdateBy = $Postdata['LastUpdateBy'] ?? $LogedUserId;
$LastUpdateStamp = $Postdata['LastUpdateStamp'] ?? date('Y-m-d G:i:s');
$MaxResponses = $Postdata['MaxResponses'] ?? 0;
$MaxDepartment = $Postdata['MaxDeparts'] ?? $Postdata['MaxDepartments'] ?? 0;
$MaxManager = $Postdata['MaxManagers'] ?? 0;
$MaxTelecaller = $Postdata['MaxTelecallers'] ?? 0;
$ActivateDate = $Postdata['ActivateDate'] ?? date('Y-m-d');
}else{
    goto Failed;
}

$CompanyID = "";
$AddStamp = date('Y-m-d G:i:s');
if($CompanyStatus=='Active'){
    $CompanyStatus = '1';
}else{
    $CompanyStatus = '0';
}

if($MaxResponses >=1 ==false ){
    $message = 'Please enter max response limit';
    goto Failed;
}

if($MaxDepartment >=1 ==false ){
    $message = 'Please enter max department limit';
    goto Failed;
}

if($MaxManager >=1 ==false ){
    $message = 'Please enter max managers limit';
    goto Failed;
}

if($MaxTelecaller >=1 ==false ){
    $message = 'Please enter max telecallers limit';
    goto Failed;
}


if($PreTableId == ''){
    goto InsertCompany ;
}


UpdateCompany:
$Update_comp = "UPDATE CompaniesDetails SET ActivationDate = '$ActivateDate', CompanyName = '$CompanyName', CompanyStatus = '$CompanyStatus', Mobile = '$Mobile', AltMobile = '$AltMobile', Email = '$Email', Country = '$Country', State = '$State', City = '$City', Prefix = '$Prefix', MaxResponses = '$MaxResponses', MaxDepartment = '$MaxDepartment', MaxManager = '$MaxManager', MaxTelecaller = '$MaxTelecaller', EnableSms = '$EnableSms', EnableMail = '$EnableMail', LastUpdateBy = '$LogedUserId', LastUpdateStamp = '$AddStamp' WHERE Table_id = '$PreTableId' AND CompanyID = '$CompanyId' ;";

$result = mysqli_query($conn,$Update_comp);
if($conn->affected_rows){
    $message = 'Compnay updated successfully....';
goto Success;
}else{
    $message = 'Failed to update company...';
goto Failed;
}


InsertCompany:
$uniqueid = uniqid()."_".$LogedUserId;

$insert_comp = " INSERT INTO CompaniesDetails (AddStamp,ActivationDate ,CompanyID, CompanyName, CompanyStatus, FullAddress, Mobile, AltMobile, Email, Website, Country, State, City, Prefix, MaxResponses, MaxDepartment, MaxManager, MaxTelecaller, EnableSms, EnableMail, LastUpdateBy, LastUpdateStamp ) VALUE ('$AddStamp','$ActivateDate' ,'', '$CompanyName', '$CompanyStatus', '$FullAddress', '$Mobile', '$AltMobile', '$Email', '$Website', '$Country', '$State', '$City','$Prefix', '$MaxResponses', '$MaxDepartment', '$MaxManager', '$MaxTelecaller', '$EnableSms', '$EnableMail', '$LogedUserId', '$AddStamp' ) ; ";
$result = mysqli_query($conn,$insert_comp);
if($conn -> affected_rows >=1){
    $InsetedRow = $conn ->insert_id ;
    $newcompid = "agcomp$InsetedRow";
    $updateId = "UPDATE CompaniesDetails SET CompanyID ='$newcompid' WHERE Table_id = '$InsetedRow';";
    $result = mysqli_query($conn,$updateId);
    if($conn ->affected_rows>=1){
        $message = 'New company saved successfully...';
    goto Success;
    }else{
        $message = "Failed to generate company id... $updateId";
    goto Failed;
    }

    
}else{
    $message = 'Failed to save new company...';
goto Failed;
}

Success:
settableupdate($LogedUserCompId,'CompaniesDetails');
setresult(true,$message,array());

Failed:
setresult(false,$message,array());

?>