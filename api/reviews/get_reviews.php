<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$mentorParam = isset($_GET['mentor_id']) && is_numeric($_GET['mentor_id']) ? (int) $_GET['mentor_id'] : 0;
$userParam = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
$type = strtolower(trim((string) ($_GET['type'] ?? '')));

// Backward-compatible default:
// - If mentor_id is supplied -> return ONLY reviews received by that mentor (r.mentor_id = ?)
// - If user_id is supplied with type='given' -> return ONLY reviews written by that user (r.reviewer_id = ?)
// - If user_id is supplied with type='received' (or omitted) -> return ONLY reviews received by that user (r.mentor_id = ?)
if ($mentorParam > 0 && $userParam <= 0) {
    $targetId = $mentorParam;
    $mode = 'received';
} elseif ($userParam > 0) {
    $targetId = $userParam;
    $mode = in_array($type, ['received', 'given'], true) ? $type : 'received';
} else {
    echo json_encode([
        "success" => false,
        "message" => "Valid user_id or mentor_id is required",
        "data" => [],
        "received" => [],
        "given" => []
    ]);
    exit;
}

function fetchReviewsByColumn(mysqli $conn, string $column, int $targetId): array {
    $allowed = $column === 'mentor_id' ? 'r.mentor_id' : 'r.reviewer_id';
    $sql = "
        SELECT
            r.id,
            r.mentor_id,
            r.reviewer_id,
            r.session_id,
            r.course_id,
            r.rating,
            r.comment,
            r.created_at,
            rv.full_name AS reviewer_name,
            rv.profile_image AS reviewer_image,
            m.full_name AS mentor_name,
            s.title AS session_title,
            c.title AS course_title
        FROM reviews r
        LEFT JOIN users rv ON rv.id = r.reviewer_id
        LEFT JOIN users m ON m.id = r.mentor_id
        LEFT JOIN sessions s ON s.id = r.session_id
        LEFT JOIN courses c ON c.id = r.course_id
        WHERE {$allowed} = ?
        ORDER BY r.created_at DESC, r.id DESC
    ";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $targetId);
    $stmt->execute();
    $res = $stmt->get_result();

    $items = [];
    while ($row = $res->fetch_assoc()) {
        $items[] = [
            "id" => (int) $row['id'],
            "mentor_id" => (int) $row['mentor_id'],
            "reviewer_id" => (int) $row['reviewer_id'],
            "session_id" => $row['session_id'] !== null ? (int) $row['session_id'] : null,
            "course_id" => $row['course_id'] !== null ? (int) $row['course_id'] : null,
            "rating" => (float) $row['rating'],
            "comment" => (string) $row['comment'],
            "reviewer_name" => (string) ($row['reviewer_name'] ?? 'Anonymous'),
            "reviewer_image" => $row['reviewer_image'],
            "mentor_name" => (string) ($row['mentor_name'] ?? 'Mentor'),
            "session_title" => $row['session_title'],
            "course_title" => $row['course_title'],
            "review_type" => $column === 'mentor_id' ? 'received' : 'given',
            "created_at" => (string) $row['created_at']
        ];
    }
    $stmt->close();
    return $items;
}

// Always compute strict separated lists so callers never mix received vs given
$received = fetchReviewsByColumn($conn, 'mentor_id', $targetId);
$given = ($userParam > 0) ? fetchReviewsByColumn($conn, 'reviewer_id', $targetId) : [];

// Primary `data` matches requested mode (strictly received for mentor profiles — never mixed!)
$primary = ($mode === 'given') ? $given : $received;

echo json_encode([
    "success" => true,
    "message" => "Reviews fetched successfully",
    "data" => $primary,
    "received" => $received,
    "given" => $given
], JSON_UNESCAPED_SLASHES);
$conn->close();
