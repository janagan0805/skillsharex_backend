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
    s.id,
    s.title,
    s.description,
    s.skill,
    s.date,
    s.start_time,
    s.end_time,
    s.status,
    s.mentor_id,
    s.learner_id,
    m.full_name AS mentor_name,
    m.profile_image AS mentor_image,
    l.full_name AS learner_name
FROM sessions s
LEFT JOIN users m ON m.id = s.mentor_id
LEFT JOIN users l ON l.id = s.learner_id
WHERE s.mentor_id = ? OR s.learner_id = ?
ORDER BY FIELD(s.status, 'LIVE', 'UPCOMING', 'COMPLETED', 'CANCELLED'), s.date DESC, s.start_time DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("ii", $userId, $userId);
$stmt->execute();
$result = $stmt->get_result();

$sessions = [];
while ($row = $result->fetch_assoc()) {
    $sessions[] = [
        "id" => (int) $row['id'],
        "title" => $row['title'] ?? '',
        "description" => $row['description'] ?? '',
        "skill" => $row['skill'] ?? '',
        "date" => $row['date'] ?? '',
        "start_time" => $row['start_time'] ? substr($row['start_time'], 0, 5) : '',
        "end_time" => $row['end_time'] ? substr($row['end_time'], 0, 5) : '',
        "status" => $row['status'] ?? 'UPCOMING',
        "mentor_id" => $row['mentor_id'] !== null ? (int) $row['mentor_id'] : 0,
        "mentor_name" => $row['mentor_name'] ?? 'Unknown',
        "mentor_image" => $row['mentor_image'],
        "learner_id" => $row['learner_id'] !== null ? (int) $row['learner_id'] : null,
        "learner_name" => $row['learner_name']
    ];
}
$stmt->close();

echo json_encode([
    "status" => true,
    "message" => "User sessions fetched successfully",
    "data" => $sessions
]);
