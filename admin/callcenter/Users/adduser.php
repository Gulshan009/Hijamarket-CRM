<?php

include('../db.php');
include('../setresult.php');
include('../setupdateStamp.php');
include('../logaudit.php');
$ResultMsj = "No Data Found...";

function nullcheck($value){
    if($value==''or $value== null){
        return 'Not Available';
    }else{
        return ucwords(strtolower($value));
    }
 
}


$Postdata = json_decode(file_get_contents('php://input'), true);
if($Postdata == null){goto FailedSaving;}
//print_r($Postdatada
//die("NO Data");

$LogedUserId = $Postdata['LogedUsersId'] ?? $Postdata['LogedUserId'] ?? '';
$LogedUserName = $Postdata['LogedUsersName'] ?? $Postdata['LogedUserName'] ?? '';
$Isnewuser = $Postdata['Isnewuser'] ?? '1';
$PreTableId = $Postdata['PreTableId'] ?? 0;
$CompanyID = $Postdata['CompanyID'] ?? ($Postdata['LogedUserCompId'] ?? '');
$CompanyName = $Postdata['CompanyName'] ?? ($Postdata['LogedUserCompName'] ?? '');
$UserID = $Postdata['UserID'] ?? '';
$FullName = nullcheck($Postdata['FullName'] ?? '');
$UserStatus = $Postdata['UserStatus'] ?? '1';
$Mobile = $Postdata['Mobile'] ?? '';
$AltMobile = $Postdata['AltMobile'] ?? '';
$Email = nullcheck($Postdata['Email'] ?? '');
$Country = nullcheck($Postdata['Country'] ?? '');
$State = nullcheck($Postdata['State'] ?? '');
$City = nullcheck($Postdata['City'] ?? '');
$Pincode = nullcheck($Postdata['Pincode'] ?? '');
$BankName = nullcheck($Postdata['BankName'] ?? '');
$AccountNumber = nullcheck($Postdata['AccountNumber'] ?? '');
$IFSC = nullcheck($Postdata['IFSC'] ?? '');
$Gender = $Postdata['Gender'] ?? '';
$UserPassword = $Postdata['Password'] ?? '';
$DataCode = $Postdata['DataCode'] ?? '';
$ImagePic = $Postdata['ImagePic'] ?? '';
$AddressPic = $Postdata['AddressPic'] ?? '';
$Designation = $Postdata['Designation'] ?? '';
$Department = $Postdata['Department'] ?? '';
$Permission = (int)($Postdata['Permission'] ?? 0);

///Permissions
$AddEditSubAdmin = 0;
$AddEditDesignation = 0;
$AddEditDepartmetn = (int)($Postdata['AddEditDepartmetn'] ?? 0);
$AddEditResponse = (int)($Postdata['AddEditResponse'] ?? 0);
$AddEditUser = (int)($Postdata['AddEditUser'] ?? 0);
$AddEditLead = (int)($Postdata['AddEditLead'] ?? 0);
$DeleteUpdateLead = (int)($Postdata['DeleteUpdateLead'] ?? 0);
$ViewReports = (int)($Postdata['ViewReports'] ?? 0);
$DownloadReport = (int)($Postdata['DownloadReport'] ?? 0);
$UpdateReport = (int)($Postdata['UpdateReport'] ?? 0);
$MakeCall = (int)($Postdata['MakeCall'] ?? 0);
$SendSms = (int)($Postdata['SendSms'] ?? 0);
$SendMail = (int)($Postdata['SendMail'] ?? 0);
$DataMaskEnabled = (int)($Postdata['DataMaskEnabled'] ?? 0);
$LastUpdateBy = $Postdata['LastUpdateBy'] ?? $LogedUserId;

//$AddStamp = date("Y-m-d h:m:s", DateTime('now'));
$AddStamp = date("Y-m-d G:i:s");

if($UserStatus=="Active"){
    $UserStatus = '1';
}else{
    $UserStatus = '0';
}

if($Designation == 'Admin'){
$AddEditDepartmetn = "1";
$AddEditResponse = "1";
$AddEditUser = "1";
$AddEditLead = "1";
$DeleteUpdateLead = "1";
$ViewReports = "1";
$DownloadReport = "1";
$UpdateReport = "1";
$MakeCall = "1";
$SendSms = "1";
$SendMail = "1";
}


if( $PreTableId > 1){
    
     goto UpdateData;
}else{
   goto insertdata;
}


UpdateData:
$updatecount = 0;//$PreTableId
if($UserID==''){
$Getid = "SELECT UserID FROM `UserDetails` WHERE Table_id = '$PreTableId';";
$result =mysqli_query($conn,$Getid);
if($conn->affected_rows>=1){
    $row =$result->fetch_assoc();
    //$UserID = $row['UserID'];
}

}

$UpdatePermission = "UPDATE PermissionDetails SET FullName = '$FullName', Designation = '$Designation', AddEditSubAdmin = '$AddEditSubAdmin', AddEditDepartmetn = '$AddEditDepartmetn', AddEditResponse = '$AddEditResponse', AddEditUser = '$AddEditUser', AddEditLead = '$AddEditLead', DeleteUpdateLead = '$DeleteUpdateLead', ViewReports = '$ViewReports', DownloadReport = '$DownloadReport', UpdateReport = '$UpdateReport', MakeCall = '$MakeCall', SendSms = '$SendSms', SendMail = '$SendMail', DataMaskEnabled = '$DataMaskEnabled' WHERE UserID = '$UserID' ;";
$result =mysqli_query($conn,$UpdatePermission);
if($conn->affected_rows>=1){
    $updatecount = $updatecount+1;
}
$UpdateLogin = "UPDATE LoginDetails SET  UserPassword = '$UserPassword',  FullName = '$FullName',UserStatus = '$UserStatus', Designation = '$Designation', Departments = '$Department', DataCode = '$DataCode', LastUpdateBy = '$LogedUserId', LastUpdateStamp = '$AddStamp' WHERE UserID = '$UserID' ;";

$result =mysqli_query($conn,$UpdateLogin);
if($conn->affected_rows>=1){
    $updatecount = $updatecount+1;
}

$UpdateUser = "UPDATE UserDetails SET FullName = '$FullName', Mobile = '$Mobile', AltMobile = '$AltMobile', Email = '$Email', Country = '$Country', State = '$State', City = '$City', BankName = '$BankName', AccountNumber = '$AccountNumber', IFSC = '$IFSC', Gender = '$Gender', Designation = '$Designation', Department = '$Department', LastUpdateBy = '$LogedUserId', LastUpdateStamp = '$AddStamp' WHERE UserID = '$UserID' ;";
$result =mysqli_query($conn,$UpdateUser);
if($conn->affected_rows>=1){
    $updatecount = $updatecount+1;
}

if($updatecount ==0){
    $ResultMsj = "Failed to update record... $UserID";
    goto FailedSaving;
}else{
    
    $updatekey = "UPDATE LoginDetails SET LoginKey = 'nokey' WHERE UserID = '$UserID';";
    $result =mysqli_query($conn,$updatekey);
    $ResultMsj = "Record updated...";
    goto RecordSaved;
    
}


insertdata:

$IDhead = "aguser";
if($Designation =='Admin'){
    $IDhead = "agadmin";
}
if($Designation =='Manager'){
    $IDhead = "agman";
}
if($Designation =='Telecaller'){
    $IDhead = "agtel";
}
if($Designation =='Super Admin'){
    $IDhead = "agsuper";
}
    
$insert_user = "INSERT INTO UserDetails (AddStamp, CompanyID, CompanyName, UserID, FullName,  Mobile, AltMobile, Email, Country, State, City,  BankName, AccountNumber, IFSC, Gender,Designation, Department, Permission, LastUpdateBy, LastUpdateStamp ) VALUE ('$AddStamp', '$CompanyID', '$CompanyName', '', '$FullName',  '$Mobile', '$AltMobile', '$Email', '$Country', '$State', '$City',  '$BankName', '$AccountNumber', '$IFSC','$Gender', '$Designation', '$Department', 0, '$LogedUserId', '$AddStamp' ) ;";
$result3 =mysqli_query($conn,$insert_user);
if($conn->affected_rows>=1){
     $Usertableid = $conn->insert_id;
     $Userid = $IDhead.($Usertableid + 210801) ;
     $Updateid = "UPDATE UserDetails SET UserID = '$Userid' WHERE Table_id = '$Usertableid';";
     $result4 =mysqli_query($conn,$Updateid);
       
    $insert_permi = "INSERT INTO PermissionDetails (AddStamp, CompanyID, CompanyName, UserID, FullName, Designation, AddEditSubAdmin, AddEditDepartmetn, AddEditResponse, AddEditUser, AddEditLead, DeleteUpdateLead, ViewReports, DownloadReport, UpdateReport, MakeCall, SendSms, SendMail, DataMaskEnabled, LastUpdateBy, LastUpdateStamp ) VALUE ('$AddStamp', '$CompanyID', '$CompanyName', '$Userid', '$FullName', '$Designation', '$AddEditSubAdmin',  '$AddEditDepartmetn', '$AddEditResponse', '$AddEditUser', '$AddEditLead', '$DeleteUpdateLead', '$ViewReports', '$DownloadReport', '$UpdateReport', '$MakeCall', '$SendSms', '$SendMail', '$DataMaskEnabled', '$LogedUserId', '$AddStamp' ) ;";
    $result =mysqli_query($conn,$insert_permi);
    if($conn->affected_rows>=1){
        $PermissionID = $conn->insert_id;
        
        $updateuser = "UPDATE UserDetails SET Permission = '$PermissionID' WHERE UserID = '$Userid' ;";
        $result2 =mysqli_query($conn,$updateuser);
        
        $CompStatus_que = "SELECT CompanyStatus FROM CompaniesDetails WHERE CompanyID = '$CompanyID' LIMIT 1;";
        $cs_result = mysqli_query($conn, $CompStatus_que);
        $cs_row = mysqli_fetch_assoc($cs_result);
        $CompanyStatus = $cs_row['CompanyStatus'] ?? '1';
        $insert_login = "INSERT INTO LoginDetails (AddStamp, CompanyID, CompanyName, CompanyStatus, UserID, UserPassword, FullName, Designation, Departments, LastUpdateBy, LastUpdateStamp, UserStatus) VALUE ('$AddStamp', '$CompanyID', '$CompanyName', '$CompanyStatus', '$Userid', '$UserPassword', '$FullName', '$Designation', '$Department', '$LogedUserId', '$AddStamp', '$UserStatus');";
        $result2 =mysqli_query($conn,$insert_login);
        if($conn->affected_rows>=1){
        $ResultMsj = "User Added...";
        goto RecordSaved;
            
        }else{
            goto FailedSaving;
        }
        
    }else{
        goto FailedSaving;
    }  
    
}else{
    
    goto FailedSaving;
}
    

    
    



RecordSaved:
$auditAction = ($Isnewuser == '1' || $PreTableId <= 1) ? 'USER_CREATED' : 'USER_UPDATED';
logaudit($conn, $CompanyID, $LogedUserId, $LogedUserName, $auditAction, 'UserDetails', $UserID ?? $Userid ?? '', "$FullName ($Designation)");
settableupdate($CompanyID,'PermissionDetails');
settableupdate($CompanyID,'UserDetails');
settableupdate($CompanyID,'LoginDetails');
setresult(true,$ResultMsj,array());

FailedSaving:
setresult(false,$ResultMsj ??'Failed to save record...',"");


?>