<?php
include('../db.php');
include('../setresult.php');

$message = '';
$Resultdata = array();

$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $userId   = $Postdata['UserID']    ?? '';
    $compId   = $Postdata['CompanyID'] ?? '';
    $fcmToken = $Postdata['FCMToken']  ?? '';
    $platform = $Postdata['Platform']  ?? '';
} else {
    $userId   = '';
    $compId   = '';
    $fcmToken = '';
    $platform = '';
}

if ($userId == '' || $compId == '' || $fcmToken == '') {
    $message = 'UserID, CompanyID and FCMToken are required.';
    goto NoData;
}

// Validate platform
$allowedPlatforms = array('android', 'ios', 'web');
if (!in_array(strtolower($platform), $allowedPlatforms)) {
    $platform = 'web';
}
$platform = strtolower($platform);

// INSERT ... ON DUPLICATE KEY UPDATE
$saveQue = "INSERT INTO FCMTokens (UserID, CompanyID, FCMToken, Platform, AddStamp, UpdateStamp)
            VALUES ('$userId', '$compId', '$fcmToken', '$platform', NOW(), NOW())
            ON DUPLICATE KEY UPDATE
              FCMToken='$fcmToken',
              Platform='$platform',
              UpdateStamp=NOW();";
$result = mysqli_query($conn, $saveQue);

if ($conn->affected_rows >= 1) {
    $message = 'FCM token saved successfully.';
    $Resultdata['UserID']   = $userId;
    $Resultdata['Platform'] = $platform;
    goto GotData;
} else {
    $message = 'Failed to save FCM token.';
    goto NoData;
}

GotData:
    setresult(true, $message, $Resultdata);
NoData:
    setresult(false, $message, $Resultdata);
?>
