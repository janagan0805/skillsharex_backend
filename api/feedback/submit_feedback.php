<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "POST method required"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) $input = $_POST;

$userId = isset($input['user_id']) && is_numeric($input['user_id']) && (int) $input['user_id'] > 0
    ? (int) $input['user_id'] : null;
$subject = trim((string) ($input['subject'] ?? ''));
$message = trim((string) ($input['message'] ?? ''));

if ($subject === '' || $message === '') {
    echo json_encode(["success" => false, "message" => "Subject and feedback message are required"]);
    exit;
}

$stmt = $conn->prepare("INSERT INTO feedback (user_id, subject, message) VALUES (?, ?, ?)");
$stmt->bind_param("iss", $userId, $subject, $message);
$ok = $stmt->execute();
$stmt->close();

echo json_encode([
    "success" => $ok,
    "message" => $ok ? "Thank you! Your feedback has been submitted." : "Failed to submit feedback"
]);
