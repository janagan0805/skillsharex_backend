<?php
header("Content-Type: application/json; charset=utf-8");

require_once __DIR__ . "/../../config/config.php";

$userId = $_GET['user_id'] ?? '';

if ($userId === '' || !is_numeric($userId) || (int) $userId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Valid User ID required",
        "data" => null
    ]);
    exit;
}

$uid = (int) $userId;

$sql = "
    SELECT
        full_name AS name,
        email,
        phone,
        interests,
        role,
        profile_image,
        rating,
        rating_count,
        notifications_enabled
    FROM users
    WHERE id = ?
    LIMIT 1
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    $stmt->close();
    echo json_encode([
        "success" => false,
        "message" => "User not found",
        "data" => null
    ]);
    exit;
}

$row = $result->fetch_assoc();
$stmt->close();

$skillsSql = "
    SELECT DISTINCT s.name
    FROM user_skills us
    JOIN skills s ON us.skill_id = s.id
    WHERE us.user_id = ?
    ORDER BY s.name ASC
";
$skillsStmt = $conn->prepare($skillsSql);
$skillsStmt->bind_param("i", $uid);
$skillsStmt->execute();
$skillsResult = $skillsStmt->get_result();

$skillsArray = [];
while ($skillRow = $skillsResult->fetch_assoc()) {
    $skillsArray[] = $skillRow['name'];
}
$skillsStmt->close();

$interestsArray = [];
if (!empty($row['interests'])) {
    $interestsArray = array_values(array_filter(array_map('trim', explode(',', $row['interests'])), fn($i) => $i !== ''));
}

// Live session count for profile stats
$sessionCount = 0;
$sessStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM sessions WHERE mentor_id = ? OR learner_id = ?");
if ($sessStmt) {
    $sessStmt->bind_param("ii", $uid, $uid);
    $sessStmt->execute();
    $sessionCount = (int) ($sessStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $sessStmt->close();
}

echo json_encode([
    "success" => true,
    "data" => [
        "name" => $row['name'],
        "email" => $row['email'],
        "phone" => $row['phone'],
        "interests" => $interestsArray,
        "role" => $row['role'],
        "profile_image" => $row['profile_image'],
        "rating" => $row['rating'] !== null ? (float) $row['rating'] : 0.0,
        "rating_count" => $row['rating_count'] !== null ? (int) $row['rating_count'] : 0,
        "sessions_count" => $sessionCount,
        "notifications_enabled" => (int) ($row['notifications_enabled'] ?? 1) === 1,
        "skills" => $skillsArray
    ]
]);
