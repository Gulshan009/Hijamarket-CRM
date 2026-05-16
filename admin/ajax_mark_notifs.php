<?php
/**
 * Mark admin notifications as read (AJAX POST).
 */
require_once __DIR__.'/../config.php';
require_once __DIR__.'/_auth.php';
require_admin();

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['ok'=>false]); exit; }
if (!csrf_check_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF token mismatch']); exit; }

dbAffect("UPDATE crm_notifications SET is_read=1 WHERE user_type='admin' AND is_read=0");
echo json_encode(['ok'=>true]);
