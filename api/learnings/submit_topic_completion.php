<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/learning_helper.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["success" => false, "message" => "POST method required"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = $_POST;
}

$userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int) $input['user_id'] : 0;
$enrollmentId = isset($input['enrollment_id']) && is_numeric($input['enrollment_id']) ? (int) $input['enrollment_id'] : 0;
$topicId = isset($input['topic_id']) && is_numeric($input['topic_id']) ? (int) $input['topic_id'] : 0;
$note = trim((string) ($input['note'] ?? ''));

if ($userId <= 0 || $enrollmentId <= 0 || $topicId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid user_id, enrollment_id, and topic_id are required"]);
    exit;
}

// Learners may NEVER directly pass a status='completed' override; this endpoint always sets 'awaiting_approval'.
$conn->begin_transaction();

try {
    $stmt = $conn->prepare("
        SELECT e.id AS enrollment_id, e.course_id, e.status AS enrollment_status,
               c.user_id AS mentor_id, c.title AS course_name,
               u.full_name AS learner_name,
               ct.id AS topic_id, ct.topic_title, ct.prerequisite_topic_id
        FROM enrollments e
        JOIN courses c ON c.id = e.course_id
        JOIN users u ON u.id = e.user_id
        JOIN course_topics ct ON ct.id = ? AND ct.course_id = e.course_id
        WHERE e.id = ? AND e.user_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("iii", $topicId, $enrollmentId, $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => "Enrollment or topic not found for this user"]);
        exit;
    }

    if ($row['enrollment_status'] === 'cancelled') {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => "Cannot submit topics for a cancelled enrollment"]);
        exit;
    }

    // Verify prerequisite is already mentor-approved
    $prereqId = $row['prerequisite_topic_id'] !== null ? (int) $row['prerequisite_topic_id'] : null;
    if ($prereqId !== null) {
        $pr = $conn->prepare("SELECT status FROM learning_topic_progress WHERE enrollment_id = ? AND topic_id = ? LIMIT 1");
        $pr->bind_param("ii", $enrollmentId, $prereqId);
        $pr->execute();
        $prRow = $pr->get_result()->fetch_assoc();
        $pr->close();
        if (!$prRow || $prRow['status'] !== 'completed') {
            $conn->rollback();
            echo json_encode(["success" => false, "message" => "Previous topic must be approved by your mentor before submitting this topic."]);
            exit;
        }
    }

    // Lock existing progress row (prevents duplicate concurrent submissions)
    $chk = $conn->prepare("SELECT id, status FROM learning_topic_progress WHERE enrollment_id = ? AND topic_id = ? FOR UPDATE");
    $chk->bind_param("ii", $enrollmentId, $topicId);
    $chk->execute();
    $existing = $chk->get_result()->fetch_assoc();
    $chk->close();

    if ($existing && $existing['status'] === 'completed') {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => "This topic is already approved and completed."]);
        exit;
    }

    if ($existing && $existing['status'] === 'awaiting_approval') {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => "Completion request is already awaiting mentor approval."]);
        exit;
    }

    $mentorId = (int) $row['mentor_id'];
    $courseId = (int) $row['course_id'];
    $safeNote = $note !== '' ? mb_substr($note, 0, 500) : null;

    if ($existing) {
        $pid = (int) $existing['id'];
        $upd = $conn->prepare("
            UPDATE learning_topic_progress
            SET status = 'awaiting_approval',
                mentor_id = ?,
                submission_note = ?,
                submitted_at = NOW(),
                rejection_reason = NULL
            WHERE id = ?
        ");
        $upd->bind_param("isi", $mentorId, $safeNote, $pid);
        $upd->execute();
        $upd->close();
        $progressId = $pid;
    } else {
        $ins = $conn->prepare("
            INSERT INTO learning_topic_progress (enrollment_id, topic_id, learner_id, mentor_id, status, submission_note, submitted_at)
            VALUES (?, ?, ?, ?, 'awaiting_approval', ?, NOW())
        ");
        $ins->bind_param("iiiis", $enrollmentId, $topicId, $userId, $mentorId, $safeNote);
        $ins->execute();
        $progressId = (int) $ins->insert_id;
        $ins->close();
    }

    logLearningActivity(
        $conn,
        $userId,
        $enrollmentId,
        $courseId,
        $topicId,
        'completion_submitted',
        "Submitted for approval: {$row['topic_title']}",
        $safeNote ?: "Awaiting mentor review for \"{$row['topic_title']}\" in {$row['course_name']}."
    );

    $conn->commit();

    // Notify assigned mentor (outside transaction)
    createNotification(
        $conn,
        $mentorId,
        "Topic Completion Request",
        "{$row['learner_name']} submitted \"{$row['topic_title']}\" ({$row['course_name']}) for your approval.",
        "learning",
        "topic_approval",
        $progressId,
        "topic_submit_{$progressId}_" . date('YmdHi')
    );

    echo json_encode([
        "success" => true,
        "message" => "Completion request sent to your mentor for approval.",
        "data" => [
            "progress_id" => $progressId,
            "status" => "awaiting_approval"
        ]
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    error_log("submit_topic_completion error: " . $e->getMessage());
    echo json_encode(["success" => false, "message" => "Failed to submit completion request. Please try again."]);
}

$conn->close();
