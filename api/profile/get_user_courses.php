<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$rawUserId = $_GET['user_id'] ?? null;
if ($rawUserId === null || !is_numeric($rawUserId) || (int) $rawUserId <= 0) {
    echo json_encode([
        "status" => false,
        "message" => "Valid User ID is required",
        "data" => []
    ]);
    exit;
}

$userId = (int) $rawUserId;

$sql = "
SELECT
    id,
    title,
    category,
    description,
    image_path,
    rating,
    rating_count,
    status
FROM courses
WHERE user_id = ?
ORDER BY (status = 'active') DESC, created_at DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();

$courses = [];
while ($row = $result->fetch_assoc()) {
    $courses[] = [
        "id" => (int) $row['id'],
        "title" => $row['title'],
        "category" => $row['category'] ?? '',
        "description" => $row['description'] ?? '',
        "image_path" => $row['image_path'] ?? '',
        "rating" => $row['rating'] !== null ? (float) $row['rating'] : 0.0,
        "rating_count" => $row['rating_count'] !== null ? (int) $row['rating_count'] : 0,
        "status" => $row['status']
    ];
}
$stmt->close();

echo json_encode([
    "status" => true,
    "message" => "Courses fetched successfully",
    "data" => $courses
]);
