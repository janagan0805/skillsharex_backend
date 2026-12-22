<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "POST method required"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = $_POST;
}

$userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int) $input['user_id'] : 0;
$postId = isset($input['post_id']) && is_numeric($input['post_id']) ? (int) $input['post_id'] : 0;

if ($userId <= 0 || $postId <= 0) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Valid user_id and post_id are required"]);
    exit;
}

// Verify user exists
$uStmt = $conn->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
$uStmt->bind_param("i", $userId);
$uStmt->execute();
$userExists = $uStmt->get_result()->num_rows > 0;
$uStmt->close();
if (!$userExists) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "User not found"]);
    exit;
}

// Verify post exists and is not globally deleted
$pStmt = $conn->prepare("SELECT id FROM community_posts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
$pStmt->bind_param("i", $postId);
$pStmt->execute();
$postExists = $pStmt->get_result()->num_rows > 0;
$pStmt->close();
if (!$postExists) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Post not found or already deleted"]);
    exit;
}

// Idempotent hide record (UNIQUE KEY prevents duplicates; never affects other users or sends notifications)
$ins = $conn->prepare("INSERT IGNORE INTO community_hidden_posts (user_id, post_id) VALUES (?, ?)");
$ins->bind_param("ii", $userId, $postId);
$ok = $ins->execute();
$ins->close();

echo json_encode([
    "success" => $ok,
    "message" => $ok ? "Post hidden from your feed." : "Failed to hide post."
]);
$conn->close();
