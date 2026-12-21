<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$category = isset($_GET['category']) ? trim((string) $_GET['category']) : '';

if ($category !== '' && strcasecmp($category, 'All') !== 0) {
    $likePattern = '%' . $category . '%';
    $sql = "
        SELECT
            c.id AS course_id,
            c.title,
            c.category,
            c.image_path,
            c.rating,
            c.rating_count,
            c.status,
            u.full_name AS mentor_name,
            u.status AS mentor_status
        FROM courses c
        JOIN users u
            ON u.id = c.user_id AND u.role = 'mentor'
        WHERE (
            LOWER(COALESCE(c.category, '')) = LOWER(?)
            OR LOWER(c.title) LIKE LOWER(?)
            OR LOWER(COALESCE(c.ai_skills_covered, '')) LIKE LOWER(?)
        )
        ORDER BY (c.status = 'active') DESC, c.created_at DESC
        LIMIT 20
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("sss", $category, $likePattern, $likePattern);
} else {
    $sql = "
        SELECT
            c.id AS course_id,
            c.title,
            c.category,
            c.image_path,
            c.rating,
            c.rating_count,
            c.status,
            u.full_name AS mentor_name,
            u.status AS mentor_status
        FROM courses c
        JOIN users u
            ON u.id = c.user_id AND u.role = 'mentor'
        ORDER BY (c.status = 'active') DESC, c.created_at DESC
        LIMIT 20
    ";
    $stmt = $conn->prepare($sql);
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
        "mentor_online_status" => $row["mentor_status"],
        "status" => $row["status"]
    ];
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Courses fetched successfully",
    "data" => $courses
]);
