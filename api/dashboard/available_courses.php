<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$category = isset($_GET['category']) ? trim((string) $_GET['category']) : '';
$excludeUserId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

$hasCategory = ($category !== '' && strcasecmp($category, 'All') !== 0);
$hasExcludeUser = ($excludeUserId > 0);

$conditions = [];
$types = '';
$params = [];

if ($hasExcludeUser) {
    $conditions[] = "c.user_id != ?";
    $types .= 'i';
    $params[] = $excludeUserId;
}

if ($hasCategory) {
    $likePattern = '%' . $category . '%';
    $conditions[] = "(LOWER(COALESCE(c.category, '')) = LOWER(?) OR LOWER(c.title) LIKE LOWER(?) OR LOWER(COALESCE(c.ai_skills_covered, '')) LIKE LOWER(?))";
    $types .= 'sss';
    $params[] = $category;
    $params[] = $likePattern;
    $params[] = $likePattern;
}

$whereClause = count($conditions) > 0 ? ('WHERE ' . implode(' AND ', $conditions)) : '';

$sql = "
    SELECT
        c.id AS course_id,
        c.title,
        c.category,
        c.image_path,
        c.rating,
        c.rating_count,
        c.status,
        c.user_id AS owner_id,
        u.full_name AS mentor_name,
        u.status AS mentor_online_status
    FROM courses c
    JOIN users u
        ON u.id = c.user_id AND u.role = 'mentor'
    {$whereClause}
    ORDER BY (c.status = 'active') DESC, c.created_at DESC
    LIMIT 20
";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$result = $stmt->get_result();

$courses = [];
while ($row = $result->fetch_assoc()) {
    $courses[] = [
        "id" => (int) $row["course_id"],
        "course_name" => $row["title"],
        "category" => $row["category"] ?? "",
        "cover_image" => $row["image_path"],
        "rating" => (float) $row["rating"],
        "rating_count" => (int) $row["rating_count"],
        "mentor_name" => $row["mentor_name"],
        "mentor_online_status" => $row["mentor_online_status"],
        "status" => $row["status"]
    ];
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Courses fetched successfully",
    "data" => $courses
]);
$conn->close();
