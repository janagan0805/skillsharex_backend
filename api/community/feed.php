<?php
// api/community/feed.php

require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0');

$response = [
    'feed_posts' => [],
    'upcoming_events' => []
];

if (!isset($conn) || $conn->connect_error) {
    echo json_encode($response, JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $current_user_id = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 0;
    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
    $offset = isset($_GET['offset']) ? (int) $_GET['offset'] : 0;

    if ($limit < 1) {
        $limit = 20;
    } elseif ($limit > 50) {
        $limit = 50;
    }
    if ($offset < 0) {
        $offset = 0;
    }

    // Use scalar correlated subqueries instead of two LEFT JOINs + COUNT(DISTINCT)
    // to avoid Cartesian row multiplication across post_likes x post_comments.
    $sqlPosts = "
        SELECT
            p.id AS post_id,
            p.user_id AS author_id,
            p.topic AS post_type,
            u.full_name AS user_name,
            u.profile_image AS user_avatar_url,
            p.title AS post_title,
            p.image_path,
            p.content AS post_content,
            p.created_at AS timestamp,
            (SELECT COUNT(*) FROM post_likes l WHERE l.post_id = p.id) AS like_count,
            (SELECT COUNT(*) FROM post_comments c WHERE c.post_id = p.id) AS comment_count,
            EXISTS(
                SELECT 1
                FROM post_likes l2
                WHERE l2.post_id = p.id AND l2.user_id = ?
            ) AS is_liked
        FROM community_posts p
        JOIN users u ON p.user_id = u.id
        WHERE p.deleted_at IS NULL
          AND NOT EXISTS (
              SELECT 1
              FROM community_hidden_posts hp
              WHERE hp.post_id = p.id AND hp.user_id = ?
          )
        ORDER BY p.created_at DESC
        LIMIT ? OFFSET ?
    ";

    $stmtPosts = $conn->prepare($sqlPosts);
    if ($stmtPosts) {
        $stmtPosts->bind_param("iiii", $current_user_id, $current_user_id, $limit, $offset);
        $stmtPosts->execute();
        $resultPosts = $stmtPosts->get_result();

        while ($row = $resultPosts->fetch_assoc()) {
            $post_type = !empty($row['post_type']) ? strtolower($row['post_type']) : 'discussion';
            $dt = DateTime::createFromFormat('Y-m-d H:i:s', (string) ($row['timestamp'] ?? ''));
            $isoTimestamp = $dt ? $dt->format(DateTime::ATOM) : (string) ($row['timestamp'] ?? '');

            $response['feed_posts'][] = [
                'post_id' => (string) $row['post_id'],
                'author_id' => (int) $row['author_id'],
                'post_type' => $post_type,
                'user_name' => $row['user_name'],
                'user_avatar_url' => $row['user_avatar_url'],
                'post_title' => $row['post_title'] ?? 'Untitled',
                'post_content' => $row['post_content'],
                'post_image' => $row['image_path'],
                'like_count' => (int) $row['like_count'],
                'comment_count' => (int) $row['comment_count'],
                'is_liked' => ((int) $row['is_liked']) === 1,
                'timestamp' => $isoTimestamp
            ];
        }
        $stmtPosts->close();
    }

    // Fetch upcoming sessions using actual `sessions` schema columns:
    // id, title, skill, mentor_id, date, start_time, status
    $sqlEvents = "
        SELECT
            s.id AS event_id,
            s.title,
            s.skill,
            u.full_name AS mentor_name,
            s.date,
            s.start_time
        FROM sessions s
        JOIN users u ON s.mentor_id = u.id
        WHERE UPPER(COALESCE(s.status, '')) IN ('LIVE', 'UPCOMING', 'SCHEDULED', '')
          AND s.date >= CURDATE()
        ORDER BY s.date ASC, s.start_time ASC
        LIMIT 5
    ";

    $stmtEvents = $conn->prepare($sqlEvents);
    if ($stmtEvents) {
        $stmtEvents->execute();
        $resultEvents = $stmtEvents->get_result();

        while ($row = $resultEvents->fetch_assoc()) {
            $title = trim((string) ($row['title'] ?? ''));
            $skill = trim((string) ($row['skill'] ?? ''));
            $eventTitle = $title !== ''
                ? $title
                : ($skill !== '' ? $skill . ' Session' : 'Mentorship Session');

            $timeStr = trim((string) ($row['start_time'] ?? '00:00:00'));
            if (strlen($timeStr) === 5) {
                $timeStr .= ':00';
            }
            $dateTimeStr = trim((string) ($row['date'] ?? '')) . ' ' . $timeStr;
            $dt = DateTime::createFromFormat('Y-m-d H:i:s', $dateTimeStr);
            $isoEventDate = $dt ? $dt->format(DateTime::ATOM) : trim((string) ($row['date'] ?? ''));

            $response['upcoming_events'][] = [
                'event_id' => (string) $row['event_id'],
                'event_title' => $eventTitle,
                'mentor_name' => $row['mentor_name'],
                'event_date' => $isoEventDate,
                'platform' => 'Live in-app'
            ];
        }
        $stmtEvents->close();
    }
} catch (Throwable $e) {
    error_log('community/feed.php error: ' . $e->getMessage());
}

echo json_encode($response, JSON_UNESCAPED_SLASHES);
$conn->close();
?>
