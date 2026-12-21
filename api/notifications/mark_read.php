<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) $input = $_POST;

$userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int) $input['user_id'] : 0;
$notificationId = isset($input['notification_id']) && is_numeric($input['notification_id']) ? (int) $input['notification_id'] : 0;
$markAll = !empty($input['mark_all']);

if ($userId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid User ID required"]);
    exit;
}

if ($markAll) {
    $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
    $stmt->bind_param("i", $userId);
    $ok = $stmt->execute();
    $stmt->close();
    echo json_encode(["success" => $ok, "message" => $ok ? "All notifications marked as read" : "Failed to update"]);
    exit;
}

if ($notificationId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid Notification ID required"]);
    exit;
}

$stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
$stmt->bind_param("ii", $notificationId, $userId);
$ok = $stmt->execute();
$stmt->close();

echo json_encode(["success" => $ok, "message" => $ok ? "Notification marked as read" : "Failed to update"]);
