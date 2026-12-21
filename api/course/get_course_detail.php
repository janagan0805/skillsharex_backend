<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/response.php';
require_once __DIR__ . '/../../config/course_ai_helper.php';

$courseId = $_GET['course_id'] ?? null;
$autoGenerate = isset($_GET['auto_generate']) ? ((string) $_GET['auto_generate'] === '1') : true;

if ($courseId === null || !is_numeric($courseId) || (int) $courseId <= 0) {
    sendResponse(false, "Valid Course ID is required");
}
$cid = (int) $courseId;

$sql = "
SELECT
    c.id,
    c.title,
    c.category,
    c.description,
    c.image_path,
    c.rating,
    c.rating_count,
    c.status,
    c.ai_overview,
    c.ai_description,
    c.ai_what_you_learn,
    c.ai_skills_covered,
    c.ai_level,
    c.ai_duration,
    c.ai_language,
    c.ai_prerequisites,
    c.ai_learning_topics,
    c.ai_expected_outcomes,
    c.ai_status,
    c.ai_generated_at,
    u.id AS mentor_id,
    u.full_name AS mentor_name,
    u.status AS mentor_status,
    u.profile_image AS mentor_image,
    (
        SELECT s.name
        FROM user_skills us
        JOIN skills s ON s.id = us.skill_id
        WHERE us.user_id = u.id AND us.type = 'mentor'
        LIMIT 1
    ) AS mentor_skill
FROM courses c
JOIN users u
    ON u.id = c.user_id AND u.role = 'mentor'
WHERE c.id = ?
LIMIT 1
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $cid);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    sendResponse(false, "Course not found");
}

$aiData = formatCourseAiRow($row);

// Lazy-generate unique Gemini course details ONCE if not yet stored in MySQL
if ($autoGenerate && ($row['ai_status'] === 'pending' || ($row['ai_status'] === 'ready' && empty($row['ai_overview'])))) {
    $gen = generateAndStoreCourseAiDetails($conn, $cid, false);
    if ($gen['ok']) {
        $aiData = $gen['data'];
    } else {
        $aiData['ai_status'] = 'failed';
        $aiData['ai_error'] = $gen['message'];
    }
}

sendResponse(true, "Course details fetched successfully", [
    "id" => (int) $row["id"],
    "course_name" => $row["title"],
    "category" => $row["category"] ?? "",
    "description" => $row["description"] ?? "",
    "cover_image" => $row["image_path"],
    "rating" => (float) $row["rating"],
    "rating_count" => (int) $row["rating_count"],
    "status" => $row["status"],
    "ai_details" => $aiData,
    "mentor" => [
        "id" => (int) $row["mentor_id"],
        "name" => $row["mentor_name"],
        "status" => $row["mentor_status"],
        "image" => $row["mentor_image"],
        "skill" => $row["mentor_skill"] ?? ""
    ]
]);
