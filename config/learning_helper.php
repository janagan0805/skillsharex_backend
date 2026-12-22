<?php
/**
 * Shared My Learnings helper functions.
 * Handles topic syncing from existing courses.ai_learning_topics JSON,
 * server-side progress calculation, skill progress updates, and activity logging.
 */

require_once __DIR__ . '/notifications_helper.php';

/**
 * Ensures course_topics has rows for a course if courses.ai_learning_topics contains a JSON list.
 * Never invents fake topics when ai_learning_topics is empty.
 */
function ensureCourseTopicsFromAi(mysqli $conn, int $courseId): int {
    $countStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM course_topics WHERE course_id = ?");
    $countStmt->bind_param("i", $courseId);
    $countStmt->execute();
    $existingCount = (int) ($countStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $countStmt->close();

    if ($existingCount > 0) {
        return $existingCount;
    }

    $cStmt = $conn->prepare("SELECT title, ai_learning_topics FROM courses WHERE id = ? LIMIT 1");
    $cStmt->bind_param("i", $courseId);
    $cStmt->execute();
    $course = $cStmt->get_result()->fetch_assoc();
    $cStmt->close();

    if (!$course || empty($course['ai_learning_topics'])) {
        return 0;
    }

    $decoded = json_decode((string) $course['ai_learning_topics'], true);
    if (!is_array($decoded) || count($decoded) === 0) {
        return 0;
    }

    $ins = $conn->prepare("
        INSERT IGNORE INTO course_topics (course_id, topic_order, topic_title, topic_description, is_required, prerequisite_topic_id)
        VALUES (?, ?, ?, ?, 1, ?)
    ");

    $order = 1;
    $prevTopicId = null;
    $inserted = 0;

    foreach ($decoded as $item) {
        if (is_array($item)) {
            $title = trim((string) ($item['title'] ?? $item['name'] ?? ''));
            $desc = trim((string) ($item['description'] ?? ''));
        } else {
            $title = trim((string) $item);
            $desc = '';
        }

        if ($title === '') {
            continue;
        }
        $title = mb_substr($title, 0, 200);
        if ($desc === '') {
            $desc = "Study and practice \"{$title}\" with guidance from your mentor.";
        }

        $ins->bind_param("iissi", $courseId, $order, $title, $desc, $prevTopicId);
        if ($ins->execute() && $ins->insert_id > 0) {
            $prevTopicId = (int) $ins->insert_id;
            $inserted++;
            $order++;
        } else {
            // Look up existing id if INSERT IGNORE skipped it
            $lookup = $conn->prepare("SELECT id FROM course_topics WHERE course_id = ? AND topic_order = ? LIMIT 1");
            $lookup->bind_param("ii", $courseId, $order);
            $lookup->execute();
            $found = $lookup->get_result()->fetch_assoc();
            $lookup->close();
            if ($found) {
                $prevTopicId = (int) $found['id'];
            }
            $order++;
        }
    }
    $ins->close();

    return $inserted;
}

/**
 * Logs a real learning activity event.
 */
function logLearningActivity(
    mysqli $conn,
    int $learnerId,
    ?int $enrollmentId,
    ?int $courseId,
    ?int $topicId,
    string $activityType,
    string $title,
    ?string $description = null
): bool {
    if ($learnerId <= 0 || trim($title) === '') {
        return false;
    }

    $stmt = $conn->prepare("
        INSERT INTO learning_activities (learner_id, enrollment_id, course_id, topic_id, activity_type, activity_title, activity_description)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    if (!$stmt) {
        return false;
    }
    $safeTitle = mb_substr(trim($title), 0, 180);
    $stmt->bind_param("iiiisss", $learnerId, $enrollmentId, $courseId, $topicId, $activityType, $safeTitle, $description);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * Computes authoritative course learning progress for a single enrollment.
 * Only mentor-approved ('completed') required topics count toward progress.
 */
function computeEnrollmentProgress(mysqli $conn, int $enrollmentId, int $courseId): array {
    ensureCourseTopicsFromAi($conn, $courseId);

    $sql = "
        SELECT
            COUNT(CASE WHEN ct.is_required = 1 THEN 1 END) AS total_required,
            COUNT(CASE WHEN ct.is_required = 1 AND ltp.status = 'completed' THEN 1 END) AS completed_required,
            COUNT(CASE WHEN ltp.status = 'awaiting_approval' THEN 1 END) AS awaiting_count,
            COUNT(CASE WHEN ltp.status = 'in_progress' THEN 1 END) AS in_progress_count,
            COUNT(CASE WHEN ltp.status = 'rejected' THEN 1 END) AS rejected_count
        FROM course_topics ct
        LEFT JOIN learning_topic_progress ltp
            ON ltp.topic_id = ct.id AND ltp.enrollment_id = ?
        WHERE ct.course_id = ?
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $enrollmentId, $courseId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $total = (int) ($row['total_required'] ?? 0);
    $completed = (int) ($row['completed_required'] ?? 0);
    $awaiting = (int) ($row['awaiting_count'] ?? 0);
    $inProgress = (int) ($row['in_progress_count'] ?? 0);
    $rejected = (int) ($row['rejected_count'] ?? 0);

    $progressPct = $total > 0 ? round(($completed / $total) * 100, 1) : 0.0;
    if ($progressPct > 100.0) {
        $progressPct = 100.0;
    }

    if ($total === 0) {
        $learningStatus = 'Enrolled';
    } elseif ($completed >= $total) {
        $learningStatus = 'Completed';
    } elseif ($awaiting > 0 && $completed === 0) {
        $learningStatus = 'Awaiting Approval';
    } elseif ($completed > 0 || $inProgress > 0 || $awaiting > 0 || $rejected > 0) {
        $learningStatus = 'In Progress';
    } else {
        $learningStatus = 'Not Started';
    }

    return [
        'total_topics' => $total,
        'completed_topics' => $completed,
        'remaining_topics' => max(0, $total - $completed),
        'awaiting_topics' => $awaiting,
        'progress_percentage' => $progressPct,
        'has_topics' => $total > 0,
        'learning_status' => $learningStatus
    ];
}

/**
 * Resolves the canonical skill name + optional skills.id for a course.
 */
function resolveCourseSkill(mysqli $conn, int $courseId): array {
    $stmt = $conn->prepare("SELECT title, category FROM courses WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $courseId);
    $stmt->execute();
    $course = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$course) {
        return ['skill_name' => '', 'skill_id' => null];
    }

    $category = trim((string) ($course['category'] ?? ''));
    $title = trim((string) ($course['title'] ?? ''));
    $skillName = $category !== '' ? $category : $title;
    $skillId = null;

    if ($skillName !== '') {
        $sStmt = $conn->prepare("SELECT id, name FROM skills WHERE LOWER(name) = LOWER(?) LIMIT 1");
        $sStmt->bind_param("s", $skillName);
        $sStmt->execute();
        $found = $sStmt->get_result()->fetch_assoc();
        $sStmt->close();
        if ($found) {
            $skillId = (int) $found['id'];
            $skillName = (string) $found['name'];
        }
    }

    return ['skill_name' => mb_substr($skillName, 0, 120), 'skill_id' => $skillId];
}

/**
 * Recomputes and stores enrollment status + learner_skill_progress after approval/rejection.
 */
function syncEnrollmentAndSkillProgress(mysqli $conn, int $enrollmentId, int $learnerId, int $courseId): array {
    $progress = computeEnrollmentProgress($conn, $enrollmentId, $courseId);

    // Sync enrollment status ('completed' only when all required topics are approved)
    $newEnrollStatus = ($progress['total_topics'] > 0 && $progress['completed_topics'] >= $progress['total_topics'])
        ? 'completed'
        : 'enrolled';

    $prevStmt = $conn->prepare("SELECT status FROM enrollments WHERE id = ? LIMIT 1");
    $prevStmt->bind_param("i", $enrollmentId);
    $prevStmt->execute();
    $prevRow = $prevStmt->get_result()->fetch_assoc();
    $prevStmt->close();
    $wasCompleted = ($prevRow && $prevRow['status'] === 'completed');

    if (!$prevRow || $prevRow['status'] !== 'cancelled') {
        $upd = $conn->prepare("UPDATE enrollments SET status = ? WHERE id = ?");
        $upd->bind_param("si", $newEnrollStatus, $enrollmentId);
        $upd->execute();
        $upd->close();
    }

    // Update learner_skill_progress linked to this course's skill (only if course has real topics)
    $skill = resolveCourseSkill($conn, $courseId);
    if ($skill['skill_name'] !== '' && $progress['total_topics'] > 0) {
        $upsert = $conn->prepare("
            INSERT INTO learner_skill_progress (learner_id, skill_name, skill_id, course_id, completed_topics, total_topics, progress_percentage)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                skill_id = VALUES(skill_id),
                completed_topics = VALUES(completed_topics),
                total_topics = VALUES(total_topics),
                progress_percentage = VALUES(progress_percentage)
        ");
        $upsert->bind_param(
            "isiiiid",
            $learnerId,
            $skill['skill_name'],
            $skill['skill_id'],
            $courseId,
            $progress['completed_topics'],
            $progress['total_topics'],
            $progress['progress_percentage']
        );
        $upsert->execute();
        $upsert->close();
    }

    // Log course completion milestone once
    if (!$wasCompleted && $newEnrollStatus === 'completed') {
        $cStmt = $conn->prepare("SELECT title FROM courses WHERE id = ? LIMIT 1");
        $cStmt->bind_param("i", $courseId);
        $cStmt->execute();
        $cTitle = (string) ($cStmt->get_result()->fetch_assoc()['title'] ?? 'Course');
        $cStmt->close();

        logLearningActivity(
            $conn,
            $learnerId,
            $enrollmentId,
            $courseId,
            null,
            'course_completed',
            "Completed course: {$cTitle}",
            "All {$progress['total_topics']} required topics were approved by your mentor."
        );
    }

    return $progress;
}

/**
 * Fetches upcoming/today mentorship sessions related to a course (by direct course_id, mentor_id + skill/category match, or mentor_id + learner_id).
 */
function fetchSessionsForCourse(mysqli $conn, int $courseId, int $mentorId, int $learnerId, string $courseCategory, string $courseTitle): array {
    $likeCat = '%' . trim($courseCategory) . '%';
    $likeTitle = '%' . trim($courseTitle) . '%';
    $hasCat = trim($courseCategory) !== '';

    $sql = "
        SELECT
            s.id,
            s.title,
            s.description,
            s.skill,
            s.mentor_id,
            s.learner_id,
            s.course_id,
            s.topic_id,
            s.date,
            s.start_time,
            s.end_time,
            s.status,
            u.full_name AS mentor_name,
            u.profile_image AS mentor_image,
            u.phone AS mentor_phone,
            ct.topic_title
        FROM sessions s
        JOIN users u ON u.id = s.mentor_id
        LEFT JOIN course_topics ct ON ct.id = s.topic_id
        WHERE (
            s.course_id = ?
            OR (
                s.mentor_id = ?
                AND (
                    s.learner_id IS NULL
                    OR s.learner_id = ?
                )
                AND (
                    (? = 1 AND LOWER(COALESCE(s.skill, '')) LIKE LOWER(?))
                    OR LOWER(COALESCE(s.title, '')) LIKE LOWER(?)
                    OR LOWER(COALESCE(s.skill, '')) LIKE LOWER(?)
                    OR s.learner_id = ?
                )
            )
        )
        ORDER BY (s.date = CURDATE()) DESC, (s.date > CURDATE()) DESC, s.date ASC, s.start_time ASC
        LIMIT 15
    ";

    $hasCatFlag = $hasCat ? 1 : 0;
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iiiisssi", $courseId, $mentorId, $learnerId, $hasCatFlag, $likeCat, $likeTitle, $likeCat, $learnerId);
    $stmt->execute();
    $res = $stmt->get_result();

    $sessions = [];
    while ($row = $res->fetch_assoc()) {
        $sessions[] = [
            'id' => (int) $row['id'],
            'title' => (string) ($row['title'] ?? 'Mentorship Session'),
            'description' => (string) ($row['description'] ?? ''),
            'skill' => (string) ($row['skill'] ?? ''),
            'topic_id' => $row['topic_id'] !== null ? (int) $row['topic_id'] : null,
            'topic_title' => $row['topic_title'] ?? null,
            'mentor_id' => (int) $row['mentor_id'],
            'mentor_name' => (string) ($row['mentor_name'] ?? 'Mentor'),
            'mentor_image' => $row['mentor_image'],
            'mentor_phone' => (string) ($row['mentor_phone'] ?? ''),
            'date' => (string) ($row['date'] ?? ''),
            'start_time' => $row['start_time'] ? substr((string) $row['start_time'], 0, 5) : '',
            'end_time' => $row['end_time'] ? substr((string) $row['end_time'], 0, 5) : '',
            'status' => strtoupper((string) ($row['status'] ?? 'UPCOMING'))
        ];
    }
    $stmt->close();

    return $sessions;
}
