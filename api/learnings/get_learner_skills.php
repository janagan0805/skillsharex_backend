<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$rawUserId = $_GET['user_id'] ?? null;
if ($rawUserId === null || !is_numeric($rawUserId) || (int) $rawUserId <= 0) {
    echo json_encode(["success" => false, "message" => "Valid user_id is required", "data" => []]);
    exit;
}

$userId = (int) $rawUserId;

// Aggregate verified skill progress strictly across unique (learner_id, course_id, skill_name) rows
// using weighted sum (SUM completed_topics / SUM total_topics * 100) so no activity is double-counted.
$sql = "
    SELECT
        lsp.skill_name,
        MAX(lsp.skill_id) AS skill_id,
        SUM(lsp.completed_topics) AS completed_topics,
        SUM(lsp.total_topics) AS total_topics,
        COUNT(DISTINCT lsp.course_id) AS course_count,
        GROUP_CONCAT(DISTINCT c.title ORDER BY c.title SEPARATOR ', ') AS course_names,
        MAX(lsp.updated_at) AS updated_at
    FROM learner_skill_progress lsp
    JOIN courses c ON c.id = lsp.course_id
    JOIN enrollments e ON e.user_id = lsp.learner_id AND e.course_id = lsp.course_id AND e.status != 'cancelled'
    WHERE lsp.learner_id = ?
      AND lsp.total_topics > 0
    GROUP BY lsp.skill_name
    ORDER BY (SUM(lsp.completed_topics) / SUM(lsp.total_topics)) DESC, lsp.skill_name ASC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$res = $stmt->get_result();

$skills = [];
while ($row = $res->fetch_assoc()) {
    $completed = (int) $row['completed_topics'];
    $total = (int) $row['total_topics'];
    $pct = $total > 0 ? round(($completed / $total) * 100, 1) : 0.0;
    if ($pct > 100.0) {
        $pct = 100.0;
    }

    $statusLabel = match (true) {
        $total > 0 && $completed >= $total => 'Course Completed',
        $completed > 0 => 'In Progress',
        default => 'Not Started'
    };

    $skills[] = [
        "skill_id" => $row['skill_id'] !== null ? (int) $row['skill_id'] : null,
        "skill_name" => (string) $row['skill_name'],
        "related_courses" => (string) ($row['course_names'] ?? ''),
        "course_count" => (int) $row['course_count'],
        "completed_topics" => $completed,
        "total_topics" => $total,
        "progress_percentage" => $pct,
        "learning_status" => $statusLabel,
        "updated_at" => (string) $row['updated_at']
    ];
}
$stmt->close();

echo json_encode([
    "success" => true,
    "message" => "Learner skill progress fetched",
    "data" => $skills
], JSON_UNESCAPED_SLASHES);
$conn->close();
