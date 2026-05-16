<?php
function logaudit($conn, $comp, $uid, $uname, $action, $target, $targetId, $detail) {
    $stamp = date("Y-m-d G:i:s");
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $action = mysqli_real_escape_string($conn, $action);
    $target = mysqli_real_escape_string($conn, $target);
    $targetId = mysqli_real_escape_string($conn, $targetId);
    $detail = mysqli_real_escape_string($conn, $detail);
    $uname = mysqli_real_escape_string($conn, $uname);
    $sql = "INSERT INTO AuditLog (AddStamp,CompanyID,UserID,UserName,Action,Target,TargetId,Detail,IPAddress) VALUES ('$stamp','$comp','$uid','$uname','$action','$target','$targetId','$detail','$ip')";
    mysqli_query($conn, $sql);
}
?>
