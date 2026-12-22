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

$conn->begin_transaction();

try {
    $stmt = $conn->prepare("SELECT id, user_id, deleted_at FROM community_posts WHERE id = ? FOR UPDATE");
    $stmt->bind_param("i", $postId);
    $stmt->execute();
    $post = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$post) {
        $conn->rollback();
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Post not found."]);
        exit;
    }

    // Strict backend authorization: ONLY original post owner may delete for everyone
    if ((int) $post['user_id'] !== $userId) {
        $conn->rollback();
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Forbidden: Only the post owner can delete this post for everyone."]);
        exit;
    }

    if ($post['deleted_at'] !== null) {
        $conn->commit();
        echo json_encode(["success" => true, "message" => "Post was already deleted."]);
        exit;
    }

    $upd = $conn->prepare("UPDATE community_posts SET deleted_at = NOW(), deleted_by = ? WHERE id = ?");
    $upd->bind_param("ii", $userId, $postId);
    $upd->execute();
    $upd->close();

    $conn->commit();
    echo json_encode([
        "success" => true,
        "message" => "Post deleted for everyone."
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    error_log("delete_post.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Failed to delete post."]);
}

$conn->close();
