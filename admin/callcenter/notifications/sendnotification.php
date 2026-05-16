<?php
include('../db.php');
include('../setresult.php');

function sendFCMNotification($conn, $userIds, $title, $body, $data = []) {
    if (empty($userIds)) return false;

    // Get FCM tokens for users
    $userIdList = "'" . implode("','", $userIds) . "'";
    $tokenQue = "SELECT FCMToken FROM FCMTokens WHERE UserID IN ($userIdList) AND FCMToken IS NOT NULL";
    $result = mysqli_query($conn, $tokenQue);

    $tokens = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $tokens[] = $row['FCMToken'];
    }

    if (empty($tokens)) return false;

    // FCM server key - stored in a config
    $serverKey = getenv('FCM_SERVER_KEY') ?: 'YOUR_FCM_SERVER_KEY_HERE';

    $notification = [
        'registration_ids' => $tokens,
        'notification' => [
            'title' => $title,
            'body' => $body,
            'sound' => 'default',
            'badge' => '1'
        ],
        'data' => array_merge($data, ['click_action' => 'FLUTTER_NOTIFICATION_CLICK']),
        'priority' => 'high'
    ];

    $ch = curl_init('https://fcm.googleapis.com/fcm/send');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: key=' . $serverKey,
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($notification));
    $response = curl_exec($ch);
    curl_close($ch);

    return json_decode($response, true);
}

// Also expose as endpoint for manual trigger
$Postdata = json_decode(file_get_contents('php://input'), true);
if ($Postdata != null) {
    $userIds = $Postdata['UserIds'] ?? [];
    $title = $Postdata['Title'] ?? 'AG Caller';
    $body = $Postdata['Body'] ?? '';
    $data = $Postdata['Data'] ?? [];

    if (empty($userIds) || empty($body)) {
        setresult(false, "UserIds and Body required", array());
    }

    $result = sendFCMNotification($conn, $userIds, $title, $body, $data);
    if ($result && ($result['success'] ?? 0) > 0) {
        setresult(true, "Notification sent", ['success' => $result['success'] ?? 0]);
    } else {
        setresult(false, "Failed to send", array());
    }
}
?>
