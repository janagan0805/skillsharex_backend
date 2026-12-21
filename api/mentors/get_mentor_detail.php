<?php
header("Content-Type: application/json");

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/response.php';

$mentorId = $_GET['mentor_id'] ?? null;

if ($mentorId === null || !is_numeric($mentorId) || (int) $mentorId <= 0) {
    sendResponse(false, "Valid Mentor ID is required");
    exit;
}

$mentorId = (int) $mentorId;

/*
 We will fetch:
 - mentor basic info (users)
 - mentor skill (skills via user_skills)
 - mentor phone (users table)
 - mentor rating & rating_count (users table)
*/

$sql = "
SELECT 
    u.id,
    u.full_name,
    u.status,
    u.phone,
    u.profile_image,
    u.rating,
    u.rating_count,
    u.created_at,
    GROUP_CONCAT(DISTINCT s.name SEPARATOR ',') AS skill_names
FROM users u
LEFT JOIN user_skills us
    ON us.user_id = u.id AND us.type = 'mentor'
LEFT JOIN skills s
    ON s.id = us.skill_id
WHERE u.id = ?
AND u.role = 'mentor'
GROUP BY u.id
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $mentorId);
$stmt->execute();
$result = $stmt->get_result();

if (!$row = $result->fetch_assoc()) {
    sendResponse(false, "Mentor not found");
    exit;
}

/*
 Calculate experience years from created_at
 (simple & demo-safe)
*/
$createdYear = $row["created_at"] ? (int) date("Y", strtotime($row["created_at"])) : (int) date("Y");
$currentYear = (int) date("Y");
$experienceYears = max(0, $currentYear - $createdYear);

/*
 Build expertise list safely (supports mentors with zero or multiple skills)
*/
$expertiseList = $row['skill_names']
    ? array_values(array_filter(array_map('trim', explode(',', $row['skill_names'])), fn($s) => $s !== ''))
    : [];
$primarySkill = $expertiseList[0] ?? "";
$bio = $primarySkill !== ""
    ? "Experienced mentor in " . $primarySkill . " with real-world teaching experience."
    : "Mentor on SkillShareX ready to guide learners.";

$data = [
    "id" => (int) $row["id"],
    "name" => $row["full_name"],
    "skill" => $primarySkill,
    "phone" => $row["phone"] !== null ? $row["phone"] : "",
    "rating" => $row["rating"] !== null ? (float) $row["rating"] : 0.0,
    "ratingCount" => $row["rating_count"] !== null ? (int) $row["rating_count"] : 0,
    "bio" => $bio,
    "experienceYears" => $experienceYears,
    "expertiseList" => $expertiseList,
    "image" => $row["profile_image"],
    "status" => $row["status"] ?? "offline",
];

sendResponse(true, "Mentor details fetched successfully", $data);
