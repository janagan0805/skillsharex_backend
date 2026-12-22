<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/notifications_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "POST method required"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = $_POST;
}

$mentorId = isset($input['mentor_id']) && is_numeric($input['mentor_id']) ? (int) $input['mentor_id'] : 0;
$reviewerId = isset($input['reviewer_id']) && is_numeric($input['reviewer_id']) ? (int) $input['reviewer_id'] : 0;
$sessionId = isset($input['session_id']) && is_numeric($input['session_id']) && (int) $input['session_id'] > 0
    ? (int) $input['session_id'] : null;
$courseId = isset($input['course_id']) && is_numeric($input['course_id']) && (int) $input['course_id'] > 0
    ? (int) $input['course_id'] : null;
$rating = isset($input['rating']) && is_numeric($input['rating']) ? (float) $input['rating'] : 0.0;
$comment = trim((string) ($input['comment'] ?? ''));

if ($mentorId <= 0 || $reviewerId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid mentor and reviewer IDs are required"]);
    exit;
}

if ($mentorId === $reviewerId) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "You cannot review yourself"]);
    exit;
}

if ($rating < 1.0 || $rating > 5.0) {
    echo json_encode(["success" => false, "message" => "Rating must be between 1 and 5"]);
    exit;
}

if ($comment === '') {
    echo json_encode(["success" => false, "message" => "Please write a review comment"]);
    exit;
}

// Verify reviewer exists
$checkRev = $conn->prepare("SELECT id, full_name FROM users WHERE id = ? LIMIT 1");
$checkRev->bind_param("i", $reviewerId);
$checkRev->execute();
$reviewer = $checkRev->get_result()->fetch_assoc();
$checkRev->close();
if (!$reviewer) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Reviewer account not found"]);
    exit;
}

// If course_id is provided, derive & strictly verify the target mentor from the course record
if ($courseId !== null) {
    $cStmt = $conn->prepare("SELECT id, user_id, title FROM courses WHERE id = ? LIMIT 1");
    $cStmt->bind_param("i", $courseId);
    $cStmt->execute();
    $course = $cStmt->get_result()->fetch_assoc();
    $cStmt->close();
    if (!$course) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Course not found"]);
        exit;
    }
    $courseOwnerId = (int) $course['user_id'];
    if ($mentorId !== $courseOwnerId) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Invalid mentor for the selected course"]);
        exit;
    }
}

// If session_id is provided, verify the session belongs to that mentor
if ($sessionId !== null) {
    $sStmt = $conn->prepare("SELECT id, mentor_id FROM sessions WHERE id = ? LIMIT 1");
    $sStmt->bind_param("i", $sessionId);
    $sStmt->execute();
    $sess = $sStmt->get_result()->fetch_assoc();
    $sStmt->close();
    if (!$sess || (int) $sess['mentor_id'] !== $mentorId) {
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Invalid mentor for the selected session"]);
        exit;
    }
}

// Verify target mentor exists
$checkMentor = $conn->prepare("SELECT id, full_name FROM users WHERE id = ? LIMIT 1");
$checkMentor->bind_param("i", $mentorId);
$checkMentor->execute();
$mentor = $checkMentor->get_result()->fetch_assoc();
$checkMentor->close();
if (!$mentor) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Target mentor not found"]);
    exit;
}

// Prevent exact duplicate review for the same mentor/course/session context
$dupSql = "
    SELECT id FROM reviews
    WHERE mentor_id = ? AND reviewer_id = ?
      AND (course_id <=> ?)
      AND (session_id <=> ?)
    LIMIT 1
";
$dup = $conn->prepare($dupSql);
$dup->bind_param("iiii", $mentorId, $reviewerId, $courseId, $sessionId);
$dup->execute();
$existingDup = $dup->get_result()->fetch_assoc();
$dup->close();

if ($existingDup) {
    echo json_encode(["success" => false, "message" => "You have already submitted a review for this mentor context."]);
    exit;
}

$stmt = $conn->prepare("
    INSERT INTO reviews (mentor_id, reviewer_id, session_id, course_id, rating, comment)
    VALUES (?, ?, ?, ?, ?, ?)
");
$stmt->bind_param("iiiids", $mentorId, $reviewerId, $sessionId, $courseId, $rating, $comment);

if (!$stmt->execute()) {
    $stmt->close();
    echo json_encode(["success" => false, "message" => "Failed to submit review"]);
    exit;
}
$reviewId = (int) $stmt->insert_id;
$stmt->close();

// Recalculate target mentor rating & count strictly from reviews where mentor_id = ?
$agg = $conn->prepare("SELECT ROUND(AVG(rating), 1) AS avg_rating, COUNT(*) AS cnt FROM reviews WHERE mentor_id = ?");
$agg->bind_param("i", $mentorId);
$agg->execute();
$stats = $agg->get_result()->fetch_assoc();
$agg->close();

if ($stats && (int) $stats['cnt'] > 0) {
    $avgRating = (float) $stats['avg_rating'];
    $cnt = (int) $stats['cnt'];
    $upd = $conn->prepare("UPDATE users SET rating = ?, rating_count = ? WHERE id = ?");
    $upd->bind_param("dii", $avgRating, $cnt, $mentorId);
    $upd->execute();
    $upd->close();
}

// Notify ONLY the reviewed mentor
$reviewerName = $reviewer['full_name'];
createNotification(
    $conn,
    $mentorId,
    "New Review Received",
    "{$reviewerName} rated you {$rating}/5: \"{$comment}\"",
    "review",
    "mentor",
    $mentorId,
    "review_{$reviewId}"
);

echo json_encode([
    "success" => true,
    "message" => "Review submitted successfully",
    "data" => ["id" => $reviewId, "mentor_id" => $mentorId, "reviewer_id" => $reviewerId]
]);
$conn->close();
