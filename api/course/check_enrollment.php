<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$userId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$courseId = isset($_GET['course_id']) && is_numeric($_GET['course_id']) ? (int) $_GET['course_id'] : 0;

if ($userId <= 0 || $courseId <= 0) {
    echo json_encode(["success" => false, "enrolled" => false, "status" => null]);
    exit;
}

$stmt = $conn->prepare("SELECT status FROM enrollments WHERE user_id = ? AND course_id = ? LIMIT 1");
$stmt->bind_param("ii", $userId, $courseId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

$isEnrolled = $row !== null && $row['status'] !== 'cancelled';

echo json_encode([
    "success" => true,
    "enrolled" => $isEnrolled,
    "status" => $row['status'] ?? null
]);
