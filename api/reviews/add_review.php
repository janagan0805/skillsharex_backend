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
$rating = isset($input['rating']) && is_numeric($input['rating']) ? (float) $input['rating'] : 0.0;
$comment = trim((string) ($input['comment'] ?? ''));

if ($mentorId <= 0 || $reviewerId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid mentor and reviewer IDs are required"]);
    exit;
}

if ($mentorId === $reviewerId) {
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

// Verify reviewer & mentor exist
$check = $conn->prepare("SELECT id, full_name FROM users WHERE id = ? LIMIT 1");
$check->bind_param("i", $reviewerId);
$check->execute();
$reviewer = $check->get_result()->fetch_assoc();
$check->close();
if (!$reviewer) {
    echo json_encode(["success" => false, "message" => "Reviewer not found"]);
    exit;
}

$stmt = $conn->prepare("INSERT INTO reviews (mentor_id, reviewer_id, session_id, rating, comment) VALUES (?, ?, ?, ?, ?)");
$stmt->bind_param("iiids", $mentorId, $reviewerId, $sessionId, $rating, $comment);

if (!$stmt->execute()) {
    $stmt->close();
    echo json_encode(["success" => false, "message" => "Failed to submit review"]);
    exit;
}
$reviewId = (int) $stmt->insert_id;
$stmt->close();

// Recalculate mentor rating & count from real reviews table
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

// Notify mentor about the new review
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
    "data" => ["id" => $reviewId]
]);
