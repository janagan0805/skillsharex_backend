<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$excludeUserId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

if ($excludeUserId > 0) {
    $sql = "
        SELECT
            u.id,
            u.full_name,
            u.status,
            u.phone,
            u.profile_image,
            u.rating,
            u.rating_count,
            GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ',') AS skill_names
        FROM users u
        LEFT JOIN user_skills us
            ON us.user_id = u.id AND us.type = 'mentor'
        LEFT JOIN skills s
            ON s.id = us.skill_id
        WHERE u.role = 'mentor' AND u.id != ?
        GROUP BY u.id
        ORDER BY u.rating DESC, u.rating_count DESC
        LIMIT 5
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $excludeUserId);
} else {
    $sql = "
        SELECT
            u.id,
            u.full_name,
            u.status,
            u.phone,
            u.profile_image,
            u.rating,
            u.rating_count,
            GROUP_CONCAT(DISTINCT s.name ORDER BY s.name SEPARATOR ',') AS skill_names
        FROM users u
        LEFT JOIN user_skills us
            ON us.user_id = u.id AND us.type = 'mentor'
        LEFT JOIN skills s
            ON s.id = us.skill_id
        WHERE u.role = 'mentor'
        GROUP BY u.id
        ORDER BY u.rating DESC, u.rating_count DESC
        LIMIT 5
    ";
    $stmt = $conn->prepare($sql);
}

$stmt->execute();
$result = $stmt->get_result();

$mentors = [];
while ($row = $result->fetch_assoc()) {
    $mentorId = (int) $row['id'];
    if (!isset($mentors[$mentorId])) {
        $skills = $row['skill_names']
            ? array_values(array_filter(array_map('trim', explode(',', $row['skill_names'])), fn($s) => $s !== ''))
            : [];

        $mentors[$mentorId] = [
            "id" => $mentorId,
            "name" => $row['full_name'],
            "status" => $row['status'] ?? "offline",
            "phone" => $row['phone'],
            "imageUrl" => $row['profile_image'],
            "rating" => $row['rating'] !== null ? (float) $row['rating'] : 0.0,
            "rating_count" => $row['rating_count'] !== null ? (int) $row['rating_count'] : 0,
            "skill" => $skills
        ];
    }
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Top mentors fetched successfully",
    "data" => array_values($mentors)
], JSON_UNESCAPED_SLASHES);
$conn->close();
