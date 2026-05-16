<?php
include('../db.php');
include('../setresult.php');

$Postdata = json_decode(file_get_contents('php://input'), true);
$operation = $Postdata['operation'] ?? $_GET['operation'] ?? '';

$baseUrl = 'https://admin.hijamarket.com';

$links = [
    'Mobile App'  => $baseUrl . '/downloads/agcaller.apk',
    'Web App'     => $baseUrl . '/agcaller/',
    'Window App'  => '',
];

if ($operation === '' || !array_key_exists($operation, $links)) {
    setresult(false, "Invalid operation", "");
}

$url = $links[$operation];

if ($url === '') {
    setresult(false, "Not available yet", "");
}

setresult(true, "Got link", [
    'gotapplink' => true,
    'applink'    => $url,
]);
?>
