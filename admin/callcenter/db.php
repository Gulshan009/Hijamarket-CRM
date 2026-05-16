<?php
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, HEAD');
header("Access-Control-Allow-Headers: X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

date_default_timezone_set("Asia/Kolkata");



$hostname = 'localhost';
$database_user = 'agcaller_user';
$password = 'AgCaller@2024#';
$database_name = 'agcaller_db';

$conn= new mysqli($hostname,$database_user,$password,$database_name);
if($conn->connect_error){ die("Connection failed: " . $conn->connect_error); }

?>