<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$rawUserId = $_GET['user_id'] ?? ($_GET['mentor_id'] ?? null);
if ($rawUserId === null || !is_numeric($rawUserId) || (int) $rawUserId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Valid User ID is required",
        "data" => []
    ]);
    exit;
}

$targetId = (int) $rawUserId;

$sql = "
SELECT
    r.id,
    r.mentor_id,
    r.reviewer_id,
    r.session_id,
    r.rating,
    r.comment,
    r.created_at,
    rv.full_name AS reviewer_name,
    rv.profile_image AS reviewer_image,
    m.full_name AS mentor_name,
    s.title AS session_title
FROM reviews r
LEFT JOIN users rv ON rv.id = r.reviewer_id
LEFT JOIN users m ON m.id = r.mentor_id
LEFT JOIN sessions s ON s.id = r.session_id
WHERE r.mentor_id = ? OR r.reviewer_id = ?
ORDER BY r.created_at DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("ii", $targetId, $targetId);
$stmt->execute();
$result = $stmt->get_result();

$reviews = [];
while ($row = $result->fetch_assoc()) {
    $reviews[] = [
        "id" => (int) $row['id'],
        "mentor_id" => (int) $row['mentor_id'],
        "reviewer_id" => (int) $row['reviewer_id'],
        "session_id" => $row['session_id'] !== null ? (int) $row['session_id'] : null,
        "rating" => (float) $row['rating'],
        "comment" => $row['comment'],
        "reviewer_name" => $row['reviewer_name'] ?? 'Anonymous',
        "reviewer_image" => $row['reviewer_image'],
        "mentor_name" => $row['mentor_name'] ?? 'Mentor',
        "session_title" => $row['session_title'],
        "created_at" => $row['created_at']
    ];
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Reviews fetched successfully",
    "data" => $reviews
]);
