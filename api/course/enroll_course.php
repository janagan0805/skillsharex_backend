<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/response.php';
require_once __DIR__ . '/../../config/notifications_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, "POST method required", null, 405);
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = $_POST;
}

$userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int) $input['user_id'] : 0;
$courseId = isset($input['course_id']) && is_numeric($input['course_id']) ? (int) $input['course_id'] : 0;

if ($userId <= 0 || $courseId <= 0) {
    sendResponse(false, "Valid user_id and course_id are required", null, 400);
}

// Verify user exists
$uStmt = $conn->prepare("SELECT id, full_name FROM users WHERE id = ? LIMIT 1");
$uStmt->bind_param("i", $userId);
$uStmt->execute();
$user = $uStmt->get_result()->fetch_assoc();
$uStmt->close();
if (!$user) {
    sendResponse(false, "User not found", null, 404);
}

// Verify course exists and is active
$cStmt = $conn->prepare("SELECT id, title, user_id AS mentor_id, status FROM courses WHERE id = ? LIMIT 1");
$cStmt->bind_param("i", $courseId);
$cStmt->execute();
$course = $cStmt->get_result()->fetch_assoc();
$cStmt->close();

if (!$course) {
    sendResponse(false, "Course not found or no longer available", null, 404);
}

if ($course['status'] !== 'active') {
    sendResponse(false, "This course is currently inactive and unavailable for enrollment", null, 400);
}

if ((int) $course['mentor_id'] === $userId) {
    sendResponse(false, "You cannot enroll in your own course", null, 400);
}

// Prevent duplicate enrollment
$dupStmt = $conn->prepare("SELECT id, status FROM enrollments WHERE user_id = ? AND course_id = ? LIMIT 1");
$dupStmt->bind_param("ii", $userId, $courseId);
$dupStmt->execute();
$existing = $dupStmt->get_result()->fetch_assoc();
$dupStmt->close();

if ($existing && $existing['status'] !== 'cancelled') {
    sendResponse(false, "You are already enrolled in this course.", [
        "already_enrolled" => true,
        "status" => $existing['status']
    ], 200);
}

if ($existing && $existing['status'] === 'cancelled') {
    $eid = (int) $existing['id'];
    $upd = $conn->prepare("UPDATE enrollments SET status = 'enrolled', enrolled_at = NOW() WHERE id = ?");
    $upd->bind_param("i", $eid);
    $ok = $upd->execute();
    $upd->close();
    $enrollmentId = $eid;
} else {
    $ins = $conn->prepare("INSERT INTO enrollments (user_id, course_id, status) VALUES (?, ?, 'enrolled')");
    $ins->bind_param("ii", $userId, $courseId);
    $ok = $ins->execute();
    $enrollmentId = (int) $ins->insert_id;
    $ins->close();
}

if (!$ok) {
    sendResponse(false, "Failed to enroll in course. Please try again.", null, 500);
}

require_once __DIR__ . '/../../config/learning_helper.php';

$mentorId = (int) $course['mentor_id'];
$learnerName = $user['full_name'];
$courseTitle = $course['title'];

// Ensure course topics exist (if AI topics are ready), log real enrollment activity, and initialize skill progress row
if ($enrollmentId > 0) {
    ensureCourseTopicsFromAi($conn, $courseId);
    logLearningActivity(
        $conn,
        $userId,
        $enrollmentId,
        $courseId,
        null,
        'enrolled',
        "Enrolled in {$courseTitle}",
        "Started learning journey for {$courseTitle}."
    );
    syncEnrollmentAndSkillProgress($conn, $enrollmentId, $userId, $courseId);
}

// Notify mentor about the new learner enrollment (deduplicated)
createNotification(
    $conn,
    $mentorId,
    "New Learner Enrolled",
    "{$learnerName} enrolled in your course \"{$courseTitle}\".",
    "course",
    "course",
    $courseId,
    "enroll_{$userId}_{$courseId}"
);

sendResponse(true, "Successfully enrolled in \"{$courseTitle}\"!", [
    "enrollment_id" => $enrollmentId,
    "course_id" => $courseId,
    "status" => "enrolled"
]);
