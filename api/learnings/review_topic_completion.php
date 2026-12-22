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

$mentorId = isset($input['mentor_id']) && is_numeric($input['mentor_id']) ? (int) $input['mentor_id'] : 0;
$progressId = isset($input['progress_id']) && is_numeric($input['progress_id']) ? (int) $input['progress_id'] : 0;
$action = strtolower(trim((string) ($input['action'] ?? '')));
$rejectionReason = trim((string) ($input['rejection_reason'] ?? ''));

if ($mentorId <= 0 || $progressId <= 0 || !in_array($action, ['approve', 'reject'], true)) {
    echo json_encode(["success" => false, "message" => "Valid mentor_id, progress_id, and action ('approve' or 'reject') are required"]);
    exit;
}

$conn->begin_transaction();

try {
    // Lock progress row and strictly verify course ownership by mentor
    $stmt = $conn->prepare("
        SELECT
            ltp.id AS progress_id,
            ltp.enrollment_id,
            ltp.topic_id,
            ltp.learner_id,
            ltp.status,
            ct.topic_title,
            c.id AS course_id,
            c.title AS course_name,
            c.user_id AS course_owner_id,
            m.full_name AS mentor_name
        FROM learning_topic_progress ltp
        JOIN course_topics ct ON ct.id = ltp.topic_id
        JOIN courses c ON c.id = ct.course_id
        JOIN users m ON m.id = c.user_id
        WHERE ltp.id = ?
        FOR UPDATE
    ");
    $stmt->bind_param("i", $progressId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => "Completion request not found"]);
        exit;
    }

    // Strict authorization: only the assigned course mentor may approve/reject
    if ((int) $row['course_owner_id'] !== $mentorId) {
        $conn->rollback();
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Forbidden: Only the assigned course mentor can review this request."]);
        exit;
    }

    // Prevent learner self-approval even if somehow mentor==learner
    if ((int) $row['learner_id'] === $mentorId) {
        $conn->rollback();
        http_response_code(403);
        echo json_encode(["success" => false, "message" => "Forbidden: Learners cannot approve their own topic completion."]);
        exit;
    }

    if ($row['status'] !== 'awaiting_approval') {
        $conn->rollback();
        echo json_encode(["success" => false, "message" => "This request has already been reviewed (status: {$row['status']})."]);
        exit;
    }

    $enrollmentId = (int) $row['enrollment_id'];
    $topicId = (int) $row['topic_id'];
    $learnerId = (int) $row['learner_id'];
    $courseId = (int) $row['course_id'];

    if ($action === 'approve') {
        $upd = $conn->prepare("
            UPDATE learning_topic_progress
            SET status = 'completed',
                approved_by = ?,
                approved_at = NOW(),
                rejection_reason = NULL
            WHERE id = ?
        ");
        $upd->bind_param("ii", $mentorId, $progressId);
        $upd->execute();
        $upd->close();

        logLearningActivity(
            $conn,
            $learnerId,
            $enrollmentId,
            $courseId,
            $topicId,
            'topic_approved',
            "Approved: {$row['topic_title']}",
            "{$row['mentor_name']} approved your completion of \"{$row['topic_title']}\" in {$row['course_name']}."
        );

        $notifTitle = "Topic Approved!";
        $notifMessage = "{$row['mentor_name']} approved \"{$row['topic_title']}\" in {$row['course_name']}.";
        $newStatus = "completed";
    } else {
        $reason = $rejectionReason !== ''
            ? mb_substr($rejectionReason, 0, 500)
            : "Needs more review before approval. Please revisit the topic and resubmit.";

        $upd = $conn->prepare("
            UPDATE learning_topic_progress
            SET status = 'rejected',
                approved_by = NULL,
                approved_at = NULL,
                rejection_reason = ?
            WHERE id = ?
        ");
        $upd->bind_param("si", $reason, $progressId);
        $upd->execute();
        $upd->close();

        logLearningActivity(
            $conn,
            $learnerId,
            $enrollmentId,
            $courseId,
            $topicId,
            'topic_rejected',
            "Revision requested: {$row['topic_title']}",
            $reason
        );

        $notifTitle = "Topic Needs Revision";
        $notifMessage = "{$row['mentor_name']} requested revision on \"{$row['topic_title']}\" ({$row['course_name']}): {$reason}";
        $newStatus = "rejected";
    }

    // Recalculate authoritative course progress + learner skill progress
    $progress = syncEnrollmentAndSkillProgress($conn, $enrollmentId, $learnerId, $courseId);

    $conn->commit();

    createNotification(
        $conn,
        $learnerId,
        $notifTitle,
        $notifMessage,
        "learning",
        "learning_detail",
        $enrollmentId,
        "topic_review_{$progressId}_{$newStatus}_" . date('YmdHi')
    );

    echo json_encode([
        "success" => true,
        "message" => $action === 'approve'
            ? "Topic approved and learner progress updated."
            : "Revision requested; learner has been notified.",
        "data" => [
            "progress_id" => $progressId,
            "status" => $newStatus,
            "course_progress" => $progress
        ]
    ]);
} catch (Throwable $e) {
    $conn->rollback();
    error_log("review_topic_completion error: " . $e->getMessage());
    echo json_encode(["success" => false, "message" => "Failed to process review. Please try again."]);
}

$conn->close();
