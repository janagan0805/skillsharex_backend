<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/../../config/config.php";
require_once __DIR__ . "/../../config/notifications_helper.php";

$data = json_decode(file_get_contents("php://input"), true);
if (!is_array($data)) {
    $data = $_POST;
}

$user_id = (int) ($data['user_id'] ?? 0);
$post_id = (int) ($data['post_id'] ?? 0);

if ($user_id <= 0 || $post_id <= 0) {
    echo json_encode(["success" => false, "message" => "Invalid input"]);
    exit;
}

// Fetch post owner & title (only for non-deleted posts)
$postStmt = $conn->prepare("SELECT user_id, title FROM community_posts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
$postStmt->bind_param("i", $post_id);
$postStmt->execute();
$postRow = $postStmt->get_result()->fetch_assoc();
$postStmt->close();

if (!$postRow) {
    echo json_encode(["success" => false, "message" => "Post not found"]);
    exit;
}

$checkStmt = $conn->prepare("SELECT id FROM post_likes WHERE user_id = ? AND post_id = ?");
$checkStmt->bind_param("ii", $user_id, $post_id);
$checkStmt->execute();
$checkResult = $checkStmt->get_result();
$alreadyLiked = $checkResult->num_rows > 0;
$checkStmt->close();

if ($alreadyLiked) {
    // Unlike (never sends a notification)
    $deleteStmt = $conn->prepare("DELETE FROM post_likes WHERE user_id = ? AND post_id = ?");
    $deleteStmt->bind_param("ii", $user_id, $post_id);
    $deleteStmt->execute();
    $deleteStmt->close();
    $is_liked = false;
} else {
    // Like
    $insertStmt = $conn->prepare("INSERT INTO post_likes (user_id, post_id) VALUES (?, ?)");
    $insertStmt->bind_param("ii", $user_id, $post_id);
    $insertStmt->execute();
    $insertStmt->close();
    $is_liked = true;

    // Notify ONLY the post owner (never self-notify, deduplicated per user+post via event_key)
    $postOwnerId = (int) $postRow['user_id'];
    if ($postOwnerId > 0 && $postOwnerId !== $user_id) {
        $uStmt = $conn->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1");
        $uStmt->bind_param("i", $user_id);
        $uStmt->execute();
        $likerName = (string) ($uStmt->get_result()->fetch_assoc()['full_name'] ?? 'Someone');
        $uStmt->close();

        createNotification(
            $conn,
            $postOwnerId,
            "New Like",
            "{$likerName} liked your post \"{$postRow['title']}\".",
            "community",
            "post_detail",
            $post_id,
            "post_like_{$post_id}_{$user_id}"
        );
    }
}

$countStmt = $conn->prepare("SELECT COUNT(*) as count FROM post_likes WHERE post_id = ?");
$countStmt->bind_param("i", $post_id);
$countStmt->execute();
$like_count = (int) ($countStmt->get_result()->fetch_assoc()['count'] ?? 0);
$countStmt->close();

echo json_encode([
    "success" => true,
    "is_liked" => $is_liked,
    "like_count" => $like_count
]);
$conn->close();
