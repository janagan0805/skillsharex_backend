<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) $input = $_POST;

$userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int) $input['user_id'] : 0;
$token = trim((string) ($input['fcm_token'] ?? ''));

if ($userId <= 0 || $token === '') {
    echo json_encode(["success" => false, "message" => "Valid user_id and fcm_token are required"]);
    exit;
}

$stmt = $conn->prepare("UPDATE users SET fcm_token = ? WHERE id = ?");
$stmt->bind_param("si", $token, $userId);
$ok = $stmt->execute();
$stmt->close();

echo json_encode([
    "success" => $ok,
    "message" => $ok ? "FCM token registered" : "Failed to save FCM token"
]);
