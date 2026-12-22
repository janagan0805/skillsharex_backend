<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/learning_helper.php';

$userId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$enrollmentId = isset($_GET['enrollment_id']) && is_numeric($_GET['enrollment_id']) ? (int) $_GET['enrollment_id'] : 0;
$courseIdParam = isset($_GET['course_id']) && is_numeric($_GET['course_id']) ? (int) $_GET['course_id'] : 0;

if ($userId <= 0 || ($enrollmentId <= 0 && $courseIdParam <= 0)) {
    echo json_encode(["success" => false, "message" => "Valid user_id and enrollment_id (or course_id) are required"]);
    exit;
}

if ($enrollmentId > 0) {
    $sql = "
        SELECT
            e.id AS enrollment_id,
            e.user_id AS learner_id,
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
        WHERE e.id = ? AND e.user_id = ?
        LIMIT 1
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $enrollmentId, $userId);
} else {
    $sql = "
        SELECT
            e.id AS enrollment_id,
            e.user_id AS learner_id,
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
        WHERE e.course_id = ? AND e.user_id = ?
        LIMIT 1
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $courseIdParam, $userId);
}

$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$row) {
    echo json_encode(["success" => false, "message" => "Enrollment not found for this user"]);
    exit;
}

$eid = (int) $row['enrollment_id'];
$cid = (int) $row['course_id'];
$mentorId = $row['mentor_id'] !== null ? (int) $row['mentor_id'] : 0;

$progress = computeEnrollmentProgress($conn, $eid, $cid);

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
$tStmt->bind_param("ii", $eid, $cid);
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

// Sessions mapped to this course
$allSessions = fetchSessionsForCourse(
    $conn,
    $cid,
    $mentorId,
    $userId,
    (string) ($row['category'] ?? ''),
    (string) ($row['course_name'] ?? '')
);

$sessionsByTopic = [];
$today = date('Y-m-d');
$todaySessions = [];
$upcomingSessions = [];
$pastSessions = [];

foreach ($allSessions as $s) {
    if (!empty($s['topic_id'])) {
        $sessionsByTopic[(int) $s['topic_id']] = $s;
    }
    if ($s['date'] === $today) {
        $todaySessions[] = $s;
    } elseif ($s['date'] > $today) {
        $upcomingSessions[] = $s;
    } else {
        $pastSessions[] = $s;
    }
}

$topics = [];
foreach ($topicRows as $tr) {
    $tid = (int) $tr['topic_id'];
    $prereqId = $tr['prerequisite_topic_id'] !== null ? (int) $tr['prerequisite_topic_id'] : null;
    $rawStatus = (string) $tr['raw_status'];
    $isLocked = ($prereqId !== null && !isset($completedIds[$prereqId]) && $rawStatus === 'not_started');
    $effectiveStatus = $isLocked ? 'locked' : $rawStatus;

    $topics[] = [
        "topic_id" => $tid,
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
        "rejection_reason" => $tr['rejection_reason'],
        "related_session" => $sessionsByTopic[$tid] ?? null
    ];
}

// Activities for this enrollment
$aSql = "
    SELECT id, activity_type, activity_title, activity_description, created_at
    FROM learning_activities
    WHERE learner_id = ? AND enrollment_id = ?
    ORDER BY created_at DESC, id DESC
    LIMIT 30
";
$aStmt = $conn->prepare($aSql);
$aStmt->bind_param("ii", $userId, $eid);
$aStmt->execute();
$aRes = $aStmt->get_result();

$activities = [];
while ($ar = $aRes->fetch_assoc()) {
    $activities[] = [
        "id" => (int) $ar['id'],
        "enrollment_id" => $eid,
        "course_id" => $cid,
        "course_name" => (string) $row['course_name'],
        "activity_type" => (string) $ar['activity_type'],
        "activity_title" => (string) $ar['activity_title'],
        "activity_description" => (string) ($ar['activity_description'] ?? ''),
        "created_at" => (string) $ar['created_at']
    ];
}
$aStmt->close();

$overview = trim((string) ($row['ai_overview'] ?? ''));
if ($overview === '') {
    $overview = trim((string) ($row['description'] ?? ''));
}

echo json_encode([
    "success" => true,
    "message" => "Learning details loaded successfully",
    "data" => [
        "enrollment_id" => $eid,
        "course_id" => $cid,
        "course_name" => (string) $row['course_name'],
        "category" => (string) ($row['category'] ?? ''),
        "description" => (string) ($row['description'] ?? ''),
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
        "topics" => $topics,
        "today_sessions" => $todaySessions,
        "upcoming_sessions" => $upcomingSessions,
        "past_sessions" => $pastSessions,
        "activities" => $activities
    ]
], JSON_UNESCAPED_SLASHES);
$conn->close();
