<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';

$userId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

if ($userId <= 0) {
    echo json_encode(["success" => true, "message" => "No user specified", "data" => []]);
    exit;
}

// Gather authenticated user's real skills + interests for matching
$userTerms = [];

$skStmt = $conn->prepare("
    SELECT s.name
    FROM user_skills us
    JOIN skills s ON s.id = us.skill_id
    WHERE us.user_id = ?
");
$skStmt->bind_param("i", $userId);
$skStmt->execute();
$skRes = $skStmt->get_result();
while ($r = $skRes->fetch_assoc()) {
    $t = strtolower(trim((string) $r['name']));
    if ($t !== '') $userTerms[$t] = true;
}
$skStmt->close();

$uStmt = $conn->prepare("SELECT interests FROM users WHERE id = ? LIMIT 1");
$uStmt->bind_param("i", $userId);
$uStmt->execute();
$uRow = $uStmt->get_result()->fetch_assoc();
$uStmt->close();
if ($uRow && !empty($uRow['interests'])) {
    foreach (explode(',', (string) $uRow['interests']) as $part) {
        $t = strtolower(trim($part));
        if ($t !== '') $userTerms[$t] = true;
    }
}

// Never recommend the logged-in user as their own mentor
$mSql = "
    SELECT
        u.id,
        u.full_name,
        u.status,
        u.phone,
        u.profile_image,
        u.rating,
        u.rating_count,
        GROUP_CONCAT(DISTINCT s.name SEPARATOR ',') AS skill_names
    FROM users u
    LEFT JOIN user_skills us ON us.user_id = u.id AND us.type = 'mentor'
    LEFT JOIN skills s ON s.id = us.skill_id
    WHERE u.role = 'mentor' AND u.id != ?
    GROUP BY u.id
    ORDER BY (u.status = 'online') DESC, u.rating DESC, u.rating_count DESC
    LIMIT 30
";
$mStmt = $conn->prepare($mSql);
$mStmt->bind_param("i", $userId);
$mStmt->execute();
$mRes = $mStmt->get_result();

$scored = [];
while ($row = $mRes->fetch_assoc()) {
    $skills = $row['skill_names']
        ? array_values(array_filter(array_map('trim', explode(',', $row['skill_names'])), fn($s) => $s !== ''))
        : [];

    $matchScore = 0;
    foreach ($skills as $sk) {
        $lowerSk = strtolower($sk);
        foreach (array_keys($userTerms) as $term) {
            if ($lowerSk === $term || str_contains($lowerSk, $term) || str_contains($term, $lowerSk)) {
                $matchScore++;
                break;
            }
        }
    }

    // Only recommend mentors who actually match user skills/interests (no random fallback)
    if (count($userTerms) > 0 && $matchScore === 0) {
        continue;
    }

    $scored[] = [
        "score" => $matchScore,
        "online" => strtolower((string) ($row['status'] ?? '')) === 'online' ? 1 : 0,
        "rating" => $row['rating'] !== null ? (float) $row['rating'] : 0.0,
        "item" => [
            "id" => (int) $row['id'],
            "name" => $row['full_name'],
            "status" => $row['status'] ?? "offline",
            "phone" => $row['phone'],
            "imageUrl" => $row['profile_image'],
            "rating" => $row['rating'] !== null ? (float) $row['rating'] : 0.0,
            "rating_count" => $row['rating_count'] !== null ? (int) $row['rating_count'] : 0,
            "skill" => $skills
        ]
    ];
}
$mStmt->close();

usort($scored, function ($a, $b) {
    if ($a['score'] !== $b['score']) return $b['score'] <=> $a['score'];
    if ($a['online'] !== $b['online']) return $b['online'] <=> $a['online'];
    return $b['rating'] <=> $a['rating'];
});

// Return strictly real matching mentors (max 5); empty if user has no skill/interest matches
$data = count($userTerms) > 0
    ? array_map(fn($x) => $x['item'], array_slice($scored, 0, 5))
    : [];

echo json_encode([
    "success" => true,
    "message" => count($data) > 0 ? "Recommended mentors fetched" : "No matching mentors found",
    "data" => $data
], JSON_UNESCAPED_SLASHES);
$conn->close();
