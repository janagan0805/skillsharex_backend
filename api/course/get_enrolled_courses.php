<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$rawUserId = $_GET['user_id'] ?? null;
if ($rawUserId === null || !is_numeric($rawUserId) || (int) $rawUserId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid User ID is required", "data" => []]);
    exit;
}

$userId = (int) $rawUserId;

$sql = "
SELECT
    e.id AS enrollment_id,
    e.status AS enrollment_status,
    e.enrolled_at,
    c.id AS course_id,
    c.title AS course_name,
    c.category,
    c.description,
    c.image_path AS cover_image,
    c.rating,
    c.rating_count,
    c.status AS course_status,
    u.id AS mentor_id,
    u.full_name AS mentor_name,
    u.status AS mentor_online_status
FROM enrollments e
JOIN courses c ON c.id = e.course_id
LEFT JOIN users u ON u.id = c.user_id
WHERE e.user_id = ?
ORDER BY e.enrolled_at DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();

$items = [];
while ($row = $result->fetch_assoc()) {
    $items[] = [
        "enrollment_id" => (int) $row['enrollment_id'],
        "enrollment_status" => $row['enrollment_status'],
        "enrolled_at" => $row['enrolled_at'],
        "id" => (int) $row['course_id'],
        "course_name" => $row['course_name'],
        "category" => $row['category'] ?? '',
        "description" => $row['description'] ?? '',
        "cover_image" => $row['cover_image'],
        "rating" => $row['rating'] !== null ? (float) $row['rating'] : 0.0,
        "rating_count" => $row['rating_count'] !== null ? (int) $row['rating_count'] : 0,
        "status" => $row['course_status'],
        "mentor_id" => $row['mentor_id'] !== null ? (int) $row['mentor_id'] : 0,
        "mentor_name" => $row['mentor_name'] ?? 'Unknown Mentor',
        "mentor_online_status" => $row['mentor_online_status'] ?? 'offline'
    ];
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Enrolled courses fetched successfully",
    "data" => $items
]);
