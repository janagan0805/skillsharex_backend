<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$mentorId = isset($_GET['mentor_id']) && is_numeric($_GET['mentor_id']) ? (int) $_GET['mentor_id'] : 0;
$statusFilter = isset($_GET['status']) ? trim((string) $_GET['status']) : 'awaiting_approval';

if ($mentorId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid mentor_id is required", "data" => []]);
    exit;
}

if ($statusFilter === 'all') {
    $sql = "
        SELECT
            ltp.id AS progress_id,
            ltp.enrollment_id,
            ltp.topic_id,
            ltp.learner_id,
            ltp.status,
            ltp.submission_note,
            ltp.submitted_at,
            ltp.approved_at,
            ltp.rejection_reason,
            ct.topic_order,
            ct.topic_title,
            c.id AS course_id,
            c.title AS course_name,
            u.full_name AS learner_name,
            u.profile_image AS learner_image
        FROM learning_topic_progress ltp
        JOIN course_topics ct ON ct.id = ltp.topic_id
        JOIN courses c ON c.id = ct.course_id
        JOIN users u ON u.id = ltp.learner_id
        WHERE c.user_id = ?
          AND ltp.status IN ('awaiting_approval', 'completed', 'rejected')
        ORDER BY (ltp.status = 'awaiting_approval') DESC, ltp.submitted_at DESC, ltp.updated_at DESC
        LIMIT 50
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $mentorId);
} else {
    $sql = "
        SELECT
            ltp.id AS progress_id,
            ltp.enrollment_id,
            ltp.topic_id,
            ltp.learner_id,
            ltp.status,
            ltp.submission_note,
            ltp.submitted_at,
            ltp.approved_at,
            ltp.rejection_reason,
            ct.topic_order,
            ct.topic_title,
            c.id AS course_id,
            c.title AS course_name,
            u.full_name AS learner_name,
            u.profile_image AS learner_image
        FROM learning_topic_progress ltp
        JOIN course_topics ct ON ct.id = ltp.topic_id
        JOIN courses c ON c.id = ct.course_id
        JOIN users u ON u.id = ltp.learner_id
        WHERE c.user_id = ?
          AND ltp.status = 'awaiting_approval'
        ORDER BY ltp.submitted_at ASC
        LIMIT 50
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $mentorId);
}

$stmt->execute();
$res = $stmt->get_result();

$items = [];
while ($row = $res->fetch_assoc()) {
    $items[] = [
        "progress_id" => (int) $row['progress_id'],
        "enrollment_id" => (int) $row['enrollment_id'],
        "course_id" => (int) $row['course_id'],
        "course_name" => (string) $row['course_name'],
        "topic_id" => (int) $row['topic_id'],
        "topic_order" => (int) $row['topic_order'],
        "topic_title" => (string) $row['topic_title'],
        "learner_id" => (int) $row['learner_id'],
        "learner_name" => (string) $row['learner_name'],
        "learner_image" => $row['learner_image'],
        "status" => (string) $row['status'],
        "submission_note" => $row['submission_note'],
        "submitted_at" => $row['submitted_at'],
        "approved_at" => $row['approved_at'],
        "rejection_reason" => $row['rejection_reason']
    ];
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Mentor approval requests fetched",
    "data" => $items
], JSON_UNESCAPED_SLASHES);
$conn->close();
