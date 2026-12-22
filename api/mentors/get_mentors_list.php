<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$excludeUserId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$skillFilter = isset($_GET['skill']) ? trim((string) $_GET['skill']) : '';
$search = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
$sort = isset($_GET['sort']) ? strtolower(trim((string) $_GET['sort'])) : 'rating';

$where = ["u.role = 'mentor'"];
$types = '';
$params = [];

if ($excludeUserId > 0) {
    $where[] = "u.id != ?";
    $types .= 'i';
    $params[] = $excludeUserId;
}

if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = "(LOWER(u.full_name) LIKE LOWER(?) OR EXISTS (SELECT 1 FROM user_skills us2 JOIN skills s2 ON s2.id = us2.skill_id WHERE us2.user_id = u.id AND us2.type = 'mentor' AND LOWER(s2.name) LIKE LOWER(?)))";
    $types .= 'ss';
    $params[] = $like;
    $params[] = $like;
}

if ($skillFilter !== '' && strcasecmp($skillFilter, 'All') !== 0) {
    $where[] = "EXISTS (SELECT 1 FROM user_skills us3 JOIN skills s3 ON s3.id = us3.skill_id WHERE us3.user_id = u.id AND us3.type = 'mentor' AND LOWER(s3.name) = LOWER(?))";
    $types .= 's';
    $params[] = $skillFilter;
}

$orderBy = match ($sort) {
    'online', 'available' => "ORDER BY (u.status = 'online') DESC, u.rating DESC, u.rating_count DESC",
    'reviews', 'popular' => "ORDER BY u.rating_count DESC, u.rating DESC",
    default => "ORDER BY u.rating DESC, u.rating_count DESC, (u.status = 'online') DESC"
};

$whereSql = implode(' AND ', $where);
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
    WHERE {$whereSql}
    GROUP BY u.id
    {$orderBy}
";

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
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
    "message" => "Mentors fetched successfully",
    "data" => array_values($mentors)
], JSON_UNESCAPED_SLASHES);
$conn->close();
