<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/learning_helper.php';

$rawUserId = $_GET['user_id'] ?? null;
if ($rawUserId === null || !is_numeric($rawUserId) || (int) $rawUserId <= 0) {
    echo json_encode([
        "success" => false,
        "message" => "Valid user_id is required",
        "courses" => [],
        "recent_activities" => [],
        "pending_approvals_count" => 0
    ]);
    exit;
}

$userId = (int) $rawUserId;

$sql = "
    SELECT
        e.id AS enrollment_id,
        e.status AS enrollment_status,
        e.enrolled_at,
        c.id AS course_id,
        c.title AS course_name,
        c.category,
        c.description,
        c.ai_overview,
        c.image_path AS cover_image,
        c.status AS course_status,
        u.id AS mentor_id,
        u.full_name AS mentor_name,
        u.profile_image AS mentor_image,
        u.status AS mentor_online_status,
        u.phone AS mentor_phone
    FROM enrollments e
    JOIN courses c ON c.id = e.course_id
    LEFT JOIN users u ON u.id = c.user_id
    WHERE e.user_id = ?
      AND e.status != 'cancelled'
    ORDER BY e.enrolled_at DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$result = $stmt->get_result();

$courses = [];
while ($row = $result->fetch_assoc()) {
    $enrollmentId = (int) $row['enrollment_id'];
    $courseId = (int) $row['course_id'];
    $mentorId = $row['mentor_id'] !== null ? (int) $row['mentor_id'] : 0;

    $progress = computeEnrollmentProgress($conn, $enrollmentId, $courseId);

    // Fetch topics + progress in one query so expanding a card requires no extra HTTP call
    $tSql = "
        SELECT
            ct.id AS topic_id,
            ct.topic_order,
            ct.topic_title,
            ct.topic_description,
            ct.is_required,
            ct.prerequisite_topic_id,
            ltp.id AS progress_id,
            COALESCE(ltp.status, 'not_started') AS raw_status,
            ltp.submission_note,
            ltp.submitted_at,
            ltp.approved_at,
            ltp.rejection_reason
        FROM course_topics ct
        LEFT JOIN learning_topic_progress ltp
            ON ltp.topic_id = ct.id AND ltp.enrollment_id = ?
        WHERE ct.course_id = ?
        ORDER BY ct.topic_order ASC
    ";
    $tStmt = $conn->prepare($tSql);
    $tStmt->bind_param("ii", $enrollmentId, $courseId);
    $tStmt->execute();
    $tRes = $tStmt->get_result();

    $topicRows = [];
    $completedIds = [];
    while ($tr = $tRes->fetch_assoc()) {
        if ($tr['raw_status'] === 'completed') {
            $completedIds[(int) $tr['topic_id']] = true;
        }
        $topicRows[] = $tr;
    }
    $tStmt->close();

    $topics = [];
    $nextPendingTopic = null;
    foreach ($topicRows as $tr) {
        $prereqId = $tr['prerequisite_topic_id'] !== null ? (int) $tr['prerequisite_topic_id'] : null;
        $rawStatus = (string) $tr['raw_status'];
        $isLocked = ($prereqId !== null && !isset($completedIds[$prereqId]) && $rawStatus === 'not_started');
        $effectiveStatus = $isLocked ? 'locked' : $rawStatus;

        $topicItem = [
            "topic_id" => (int) $tr['topic_id'],
            "progress_id" => $tr['progress_id'] !== null ? (int) $tr['progress_id'] : 0,
            "topic_order" => (int) $tr['topic_order'],
            "topic_title" => (string) $tr['topic_title'],
            "topic_description" => (string) ($tr['topic_description'] ?? ''),
            "is_required" => ((int) $tr['is_required']) === 1,
            "status" => $effectiveStatus,
            "is_locked" => $isLocked,
            "submission_note" => $tr['submission_note'],
            "submitted_at" => $tr['submitted_at'],
            "approved_at" => $tr['approved_at'],
            "rejection_reason" => $tr['rejection_reason']
        ];
        $topics[] = $topicItem;

        if ($nextPendingTopic === null && $effectiveStatus !== 'completed') {
            $nextPendingTopic = (string) $tr['topic_title'];
        }
    }

    // Find next scheduled/today session for this course
    $nextSession = null;
    $courseSessions = fetchSessionsForCourse(
        $conn,
        $courseId,
        $mentorId,
        $userId,
        (string) ($row['category'] ?? ''),
        (string) ($row['course_name'] ?? '')
    );
    $today = date('Y-m-d');
    foreach ($courseSessions as $cs) {
        if ($cs['date'] >= $today && in_array($cs['status'], ['UPCOMING', 'LIVE', 'SCHEDULED', ''], true)) {
            $nextSession = $cs;
            break;
        }
    }

    $overview = trim((string) ($row['ai_overview'] ?? ''));
    if ($overview === '') {
        $overview = trim((string) ($row['description'] ?? ''));
    }

    $courses[] = [
        "enrollment_id" => $enrollmentId,
        "course_id" => $courseId,
        "course_name" => (string) $row['course_name'],
        "category" => (string) ($row['category'] ?? ''),
        "overview" => $overview,
        "cover_image" => $row['cover_image'],
        "course_status" => (string) $row['course_status'],
        "enrollment_status" => (string) $row['enrollment_status'],
        "enrolled_at" => (string) $row['enrolled_at'],
        "mentor_id" => $mentorId,
        "mentor_name" => (string) ($row['mentor_name'] ?? 'Mentor unavailable'),
        "mentor_image" => $row['mentor_image'],
        "mentor_online_status" => (string) ($row['mentor_online_status'] ?? 'offline'),
        "mentor_phone" => (string) ($row['mentor_phone'] ?? ''),
        "progress_percentage" => $progress['progress_percentage'],
        "completed_topics" => $progress['completed_topics'],
        "total_topics" => $progress['total_topics'],
        "remaining_topics" => $progress['remaining_topics'],
        "awaiting_topics" => $progress['awaiting_topics'],
        "has_topics" => $progress['has_topics'],
        "learning_status" => $progress['learning_status'],
        "next_topic" => $nextPendingTopic,
        "next_session" => $nextSession,
        "topics" => $topics
    ];
}
$stmt->close();

// Recent real learning activities (latest 15)
$aSql = "
    SELECT
        la.id,
        la.enrollment_id,
        la.course_id,
        la.topic_id,
        la.activity_type,
        la.activity_title,
        la.activity_description,
        la.created_at,
        c.title AS course_name
    FROM learning_activities la
    LEFT JOIN courses c ON c.id = la.course_id
    WHERE la.learner_id = ?
    ORDER BY la.created_at DESC, la.id DESC
    LIMIT 15
";
$aStmt = $conn->prepare($aSql);
$aStmt->bind_param("i", $userId);
$aStmt->execute();
$aRes = $aStmt->get_result();

$recentActivities = [];
while ($ar = $aRes->fetch_assoc()) {
    $recentActivities[] = [
        "id" => (int) $ar['id'],
        "enrollment_id" => $ar['enrollment_id'] !== null ? (int) $ar['enrollment_id'] : null,
        "course_id" => $ar['course_id'] !== null ? (int) $ar['course_id'] : null,
        "course_name" => (string) ($ar['course_name'] ?? ''),
        "topic_id" => $ar['topic_id'] !== null ? (int) $ar['topic_id'] : null,
        "activity_type" => (string) $ar['activity_type'],
        "activity_title" => (string) $ar['activity_title'],
        "activity_description" => (string) ($ar['activity_description'] ?? ''),
        "created_at" => (string) $ar['created_at']
    ];
}
$aStmt->close();

// Count pending mentor approvals assigned to this user
$pStmt = $conn->prepare("
    SELECT COUNT(*) AS cnt
    FROM learning_topic_progress ltp
    JOIN course_topics ct ON ct.id = ltp.topic_id
    JOIN courses c ON c.id = ct.course_id
    WHERE c.user_id = ? AND ltp.status = 'awaiting_approval'
");
$pStmt->bind_param("i", $userId);
$pStmt->execute();
$pendingApprovalsCount = (int) ($pStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
$pStmt->close();

echo json_encode([
    "success" => true,
    "message" => "My learnings loaded successfully",
    "courses" => $courses,
    "recent_activities" => $recentActivities,
    "pending_approvals_count" => $pendingApprovalsCount
], JSON_UNESCAPED_SLASHES);
$conn->close();
