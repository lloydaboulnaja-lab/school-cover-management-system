<?php
session_start();
require_once '../config/db.php';

header('Content-Type: application/json');

if (!isset($_SESSION['staff_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$staffId = (int)$_SESSION['staff_id'];

$stmt = $pdo->prepare("UPDATE Notification SET is_read = 1 WHERE staff_id = ? AND is_read = 0");
$stmt->execute([$staffId]);

echo json_encode(['success' => true]);