<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/../../config/config.php";
require_once __DIR__ . "/../../config/notifications_helper.php";

$user_id = (int) ($_POST['user_id'] ?? 0);
$title = trim((string) ($_POST['title'] ?? ""));
$content = trim((string) ($_POST['content'] ?? ""));
$topic = trim((string) ($_POST['topic'] ?? ""));

if (empty($_POST) && empty($_FILES)) {
    $data = json_decode(file_get_contents("php://input"), true);
    if (is_array($data)) {
        $user_id = (int) ($data['user_id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ""));
        $content = trim((string) ($data['content'] ?? ""));
        $topic = trim((string) ($data['topic'] ?? ""));
    }
}

if (
    $user_id <= 0 ||
    $title === "" || mb_strlen($title) > 80 ||
    $content === "" || mb_strlen($content) > 500 ||
    $topic === ""
) {
    echo json_encode(["success" => false, "message" => "Invalid input"]);
    exit;
}

// Verify author exists and fetch display name for notifications
$uStmt = $conn->prepare("SELECT full_name FROM users WHERE id = ? LIMIT 1");
$uStmt->bind_param("i", $user_id);
$uStmt->execute();
$author = $uStmt->get_result()->fetch_assoc();
$uStmt->close();

if (!$author) {
    echo json_encode(["success" => false, "message" => "User not found"]);
    exit;
}
$authorName = (string) $author['full_name'];

$image_path = null;
if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $uploadDir = __DIR__ . '/../../uploads/community/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $fileExt = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    if (in_array($fileExt, $allowed, true)) {
        $newFileName = uniqid('post_', true) . '.' . $fileExt;
        $destPath = $uploadDir . $newFileName;
        if (move_uploaded_file($_FILES['image']['tmp_name'], $destPath)) {
            $image_path = 'uploads/community/' . $newFileName;
        }
    }
}

$stmt = $conn->prepare(
    "INSERT INTO community_posts (user_id, title, content, topic, image_path)
     VALUES (?, ?, ?, ?, ?)"
);
$stmt->bind_param("issss", $user_id, $title, $content, $topic, $image_path);

if (!$stmt->execute()) {
    $stmt->close();
    echo json_encode(["success" => false, "message" => "Database error"]);
    exit;
}
$postId = (int) $stmt->insert_id;
$stmt->close();

// Reuse existing notification pipeline: notify eligible Community users (NEVER author, respects notifications_enabled)
notifyAllUsers(
    $conn,
    "New Community Post",
    "{$authorName} shared a new post in SkillShareX Community: \"{$title}\"",
    "community",
    "post_detail",
    $postId,
    "community_post_{$postId}",
    $user_id
);

echo json_encode([
    "success" => true,
    "post_id" => $postId,
    "image_path" => $image_path
], JSON_UNESCAPED_SLASHES);
$conn->close();
