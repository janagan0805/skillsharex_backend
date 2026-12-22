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
$parent_comment_id = isset($data['parent_comment_id']) && is_numeric($data['parent_comment_id']) && (int) $data['parent_comment_id'] > 0
    ? (int) $data['parent_comment_id']
    : null;
$content = trim((string) ($data['content'] ?? ""));

if ($user_id <= 0 || $post_id <= 0 || $content === "") {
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

// If replying, validate parent comment belongs to the same post
$parentAuthorId = 0;
if ($parent_comment_id !== null) {
    $pStmt = $conn->prepare("SELECT user_id FROM post_comments WHERE id = ? AND post_id = ? LIMIT 1");
    $pStmt->bind_param("ii", $parent_comment_id, $post_id);
    $pStmt->execute();
    $pRow = $pStmt->get_result()->fetch_assoc();
    $pStmt->close();
    if (!$pRow) {
        echo json_encode(["success" => false, "message" => "Parent comment not found"]);
        exit;
    }
    $parentAuthorId = (int) $pRow['user_id'];
}

$stmt = $conn->prepare("INSERT INTO post_comments (post_id, parent_comment_id, user_id, content) VALUES (?, ?, ?, ?)");
$stmt->bind_param("iiis", $post_id, $parent_comment_id, $user_id, $content);

if ($stmt->execute()) {
    $comment_id = (int) $stmt->insert_id;
    $stmt->close();

    $countStmt = $conn->prepare("SELECT COUNT(*) as count FROM post_comments WHERE post_id = ?");
    $countStmt->bind_param("i", $post_id);
    $countStmt->execute();
    $comment_count = (int) ($countStmt->get_result()->fetch_assoc()['count'] ?? 0);
    $countStmt->close();

    $uStmt = $conn->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1");
    $uStmt->bind_param("i", $user_id);
    $uStmt->execute();
    $actorName = (string) ($uStmt->get_result()->fetch_assoc()['full_name'] ?? 'Someone');
    $uStmt->close();

    $preview = mb_substr($content, 0, 90);
    $postAuthorId = (int) $postRow['user_id'];

    // Notify parent comment author if this is a reply (never self-notify)
    if ($parent_comment_id !== null && $parentAuthorId > 0 && $parentAuthorId !== $user_id) {
        createNotification(
            $conn,
            $parentAuthorId,
            "New Reply",
            "{$actorName} replied to your comment: \"{$preview}\"",
            "community",
            "post_detail",
            $post_id,
            "reply_{$comment_id}"
        );
    }

    // Notify post author if someone else commented (avoid duplicate if same person as parent comment author)
    if ($postAuthorId > 0 && $postAuthorId !== $user_id && $postAuthorId !== $parentAuthorId) {
        createNotification(
            $conn,
            $postAuthorId,
            "New Comment",
            "{$actorName} commented on \"{$postRow['title']}\": \"{$preview}\"",
            "community",
            "post_detail",
            $post_id,
            "comment_{$comment_id}"
        );
    }

    echo json_encode([
        "success" => true,
        "comment_id" => $comment_id,
        "parent_comment_id" => $parent_comment_id,
        "comment_count" => $comment_count
    ]);
} else {
    $stmt->close();
    echo json_encode(["success" => false, "message" => "Database error"]);
}

$conn->close();
?>
