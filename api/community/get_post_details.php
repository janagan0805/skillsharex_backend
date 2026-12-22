<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/../../config/config.php";

$post_id = isset($_GET['post_id']) ? (int) $_GET['post_id'] : 0;
$user_id = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

if ($post_id <= 0) {
    echo json_encode(["success" => false, "message" => "Invalid post ID"]);
    exit;
}

$sqlPost = "
    SELECT
        p.id AS post_id,
        p.topic AS post_type,
        p.user_id AS author_id,
        u.full_name AS user_name,
        u.profile_image AS user_avatar_url,
        p.title AS post_title,
        p.content AS post_content,
        p.image_path,
        p.created_at AS timestamp,
        (SELECT COUNT(*) FROM post_likes WHERE post_id = p.id) AS like_count,
        (SELECT COUNT(*) FROM post_comments WHERE post_id = p.id) AS comment_count,
        EXISTS(SELECT 1 FROM post_likes WHERE post_id = p.id AND user_id = ?) AS is_liked
    FROM community_posts p
    JOIN users u ON p.user_id = u.id
    WHERE p.id = ?
      AND p.deleted_at IS NULL
      AND NOT EXISTS (
          SELECT 1
          FROM community_hidden_posts hp
          WHERE hp.post_id = p.id AND hp.user_id = ?
      )
";

$stmtPost = $conn->prepare($sqlPost);
$stmtPost->bind_param("iii", $user_id, $post_id, $user_id);
$stmtPost->execute();
$row = $stmtPost->get_result()->fetch_assoc();
$stmtPost->close();

if (!$row) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Post not found or no longer available."]);
    $conn->close();
    exit;
}

$dt = DateTime::createFromFormat('Y-m-d H:i:s', (string) $row['timestamp']);
$postDetails = [
    'post_id' => (string) $row['post_id'],
    'author_id' => (int) $row['author_id'],
    'post_type' => $row['post_type'] ? strtolower($row['post_type']) : 'discussion',
    'user_name' => $row['user_name'],
    'user_avatar_url' => $row['user_avatar_url'],
    'post_title' => $row['post_title'],
    'post_content' => $row['post_content'],
    'post_image' => $row['image_path'],
    'like_count' => (int) $row['like_count'],
    'comment_count' => (int) $row['comment_count'],
    'is_liked' => ((int) $row['is_liked']) === 1,
    'timestamp' => $dt ? $dt->format(DateTime::ATOM) : (string) $row['timestamp']
];

$sqlComments = "
    SELECT
        c.id AS comment_id,
        c.parent_comment_id,
        c.content,
        u.full_name AS user_name,
        u.profile_image AS user_avatar_url,
        c.created_at
    FROM post_comments c
    JOIN users u ON c.user_id = u.id
    WHERE c.post_id = ?
    ORDER BY c.created_at ASC, c.id ASC
";

$stmtComments = $conn->prepare($sqlComments);
$stmtComments->bind_param("i", $post_id);
$stmtComments->execute();
$resultComments = $stmtComments->get_result();

$comments = [];
while ($cRow = $resultComments->fetch_assoc()) {
    $cdt = DateTime::createFromFormat('Y-m-d H:i:s', (string) $cRow['created_at']);
    $comments[] = [
        'comment_id' => (string) $cRow['comment_id'],
        'parent_comment_id' => $cRow['parent_comment_id'] !== null ? (string) $cRow['parent_comment_id'] : null,
        'content' => $cRow['content'],
        'user_name' => $cRow['user_name'],
        'user_avatar_url' => $cRow['user_avatar_url'],
        'timestamp' => $cdt ? $cdt->format(DateTime::ATOM) : (string) $cRow['created_at']
    ];
}
$stmtComments->close();

echo json_encode([
    "success" => true,
    "post" => $postDetails,
    "comments" => $comments
], JSON_UNESCAPED_SLASHES);
$conn->close();
?>
