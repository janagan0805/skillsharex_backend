<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) $input = $_POST;

$userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int) $input['user_id'] : 0;
$enabled = !empty($input['enabled']) ? 1 : 0;

if ($userId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid User ID required"]);
    exit;
}

$stmt = $conn->prepare("UPDATE users SET notifications_enabled = ? WHERE id = ?");
$stmt->bind_param("ii", $enabled, $userId);
$ok = $stmt->execute();
$stmt->close();

echo json_encode([
    "success" => $ok,
    "message" => $ok ? "Notification preference updated" : "Failed to update preference"
]);
