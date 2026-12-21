<?php
/**
 * Generates and persists unique Gemini AI-powered course details in MySQL.
 * Reuses config/gemini.php (API key stays strictly on the server).
 */

require_once __DIR__ . '/gemini.php';

function decodeJsonArray(?string $raw): array
{
    if (!$raw) return [];
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) return [];
    return array_values(array_filter(array_map(function ($item) {
        return is_string($item) ? trim($item) : '';
    }, $decoded), fn($s) => $s !== ''));
}

function generateAndStoreCourseAiDetails(mysqli $conn, int $courseId, bool $force = false): array
{
    if ($courseId <= 0) {
        return ['ok' => false, 'message' => 'Invalid course ID'];
    }

    // Load course record
    $stmt = $conn->prepare("
        SELECT id, title, category, description, ai_status, ai_overview, ai_description,
               ai_what_you_learn, ai_skills_covered, ai_level, ai_duration, ai_language,
               ai_prerequisites, ai_learning_topics, ai_expected_outcomes, ai_generated_at
        FROM courses
        WHERE id = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return ['ok' => false, 'message' => 'Database error'];
    }
    $stmt->bind_param('i', $courseId);
    $stmt->execute();
    $course = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$course) {
        return ['ok' => false, 'message' => 'Course not found'];
    }

    // Return stored content immediately if already generated and not forced
    if (!$force && $course['ai_status'] === 'ready' && !empty($course['ai_overview'])) {
        return ['ok' => true, 'cached' => true, 'data' => formatCourseAiRow($course)];
    }

    // Atomic lock to prevent duplicate simultaneous AI requests for the same course
    $lockSql = $force
        ? "UPDATE courses SET ai_status = 'generating' WHERE id = ? AND ai_status != 'generating'"
        : "UPDATE courses SET ai_status = 'generating' WHERE id = ? AND ai_status IN ('pending', 'failed')";
    $lockStmt = $conn->prepare($lockSql);
    $lockStmt->bind_param('i', $courseId);
    $lockStmt->execute();
    $locked = $lockStmt->affected_rows > 0;
    $lockStmt->close();

    if (!$locked) {
        return ['ok' => false, 'message' => 'AI generation is already in progress for this course. Please try again shortly.'];
    }

    $title = trim((string) $course['title']);
    $category = trim((string) ($course['category'] ?? 'General'));
    $desc = trim((string) ($course['description'] ?? ''));

    $systemInstruction = <<<PROMPT
You are a curriculum content writer for SkillShareX, a FREE peer-to-peer skill-sharing and collaboration platform.
Never mention prices, paid courses, subscriptions, or certificates.
Do NOT claim that you browsed the live web. Write accurate, practical, domain-specific content uniquely tailored to the exact course title and description below.

Respond with ONLY valid JSON (no markdown fences, no commentary) matching this exact schema:
{
  "overview": "2-3 sentence concise overview specific to this course",
  "description": "4-6 sentence detailed description specific to this course",
  "what_you_learn": ["4 to 6 specific, concrete bullet points"],
  "skills_covered": ["4 to 6 short skill tag names"],
  "level": "Beginner | Intermediate | Advanced",
  "duration": "Realistic estimate e.g. 4 weeks or 6 weeks",
  "language": "English",
  "prerequisites": ["2 to 4 realistic prerequisites"],
  "learning_topics": ["4 to 6 ordered module/topic titles"],
  "expected_outcomes": ["3 to 5 clear learner outcomes"]
}
PROMPT;

    $userPrompt = "Course Title: {$title}\nCategory: {$category}\nAuthor Description: {$desc}";

    $aiResult = callGeminiGenerateContent($systemInstruction, $userPrompt, 2048, 'application/json');
    if (!$aiResult['ok']) {
        $failStmt = $conn->prepare("UPDATE courses SET ai_status = 'failed' WHERE id = ?");
        $failStmt->bind_param('i', $courseId);
        $failStmt->execute();
        $failStmt->close();
        return ['ok' => false, 'message' => $aiResult['error']];
    }

    $rawText = trim($aiResult['answer']);
    // Strip markdown code fences if model included them
    $rawText = preg_replace('/^```(?:json)?\s*/i', '', $rawText);
    $rawText = preg_replace('/\s*```$/', '', $rawText);
    $parsed = json_decode($rawText, true);

    if (!is_array($parsed) || empty($parsed['overview'])) {
        error_log("SkillShareX AI course invalid JSON for course_id=$courseId: " . substr($rawText, 0, 400));
        $failStmt = $conn->prepare("UPDATE courses SET ai_status = 'failed' WHERE id = ?");
        $failStmt->bind_param('i', $courseId);
        $failStmt->execute();
        $failStmt->close();
        return ['ok' => false, 'message' => 'Failed to parse generated course details. Please retry.'];
    }

    $allowedLevels = ['Beginner', 'Intermediate', 'Advanced'];
    $level = in_array($parsed['level'] ?? '', $allowedLevels, true) ? $parsed['level'] : 'Beginner';

    $overview = trim((string) ($parsed['overview'] ?? ''));
    $detailedDesc = trim((string) ($parsed['description'] ?? $desc));
    $whatYouLearn = json_encode(array_values(array_slice(array_filter(array_map('strval', $parsed['what_you_learn'] ?? [])), 0, 8)));
    $skillsCovered = json_encode(array_values(array_slice(array_filter(array_map('strval', $parsed['skills_covered'] ?? [])), 0, 8)));
    $duration = trim((string) ($parsed['duration'] ?? '4 weeks'));
    $language = trim((string) ($parsed['language'] ?? 'English'));
    $prerequisites = json_encode(array_values(array_slice(array_filter(array_map('strval', $parsed['prerequisites'] ?? [])), 0, 6)));
    $learningTopics = json_encode(array_values(array_slice(array_filter(array_map('strval', $parsed['learning_topics'] ?? [])), 0, 8)));
    $expectedOutcomes = json_encode(array_values(array_slice(array_filter(array_map('strval', $parsed['expected_outcomes'] ?? [])), 0, 6)));

    $upd = $conn->prepare("
        UPDATE courses
        SET ai_overview = ?,
            ai_description = ?,
            ai_what_you_learn = ?,
            ai_skills_covered = ?,
            ai_level = ?,
            ai_duration = ?,
            ai_language = ?,
            ai_prerequisites = ?,
            ai_learning_topics = ?,
            ai_expected_outcomes = ?,
            ai_status = 'ready',
            ai_generated_at = NOW()
        WHERE id = ?
    ");
    if (!$upd) {
        return ['ok' => false, 'message' => 'Failed to save AI course details'];
    }

    $upd->bind_param(
        'ssssssssssi',
        $overview,
        $detailedDesc,
        $whatYouLearn,
        $skillsCovered,
        $level,
        $duration,
        $language,
        $prerequisites,
        $learningTopics,
        $expectedOutcomes,
        $courseId
    );
    $ok = $upd->execute();
    $upd->close();

    if (!$ok) {
        return ['ok' => false, 'message' => 'Database error saving AI course details'];
    }

    return [
        'ok' => true,
        'cached' => false,
        'data' => [
            'overview' => $overview,
            'detailed_description' => $detailedDesc,
            'what_you_learn' => decodeJsonArray($whatYouLearn),
            'skills_covered' => decodeJsonArray($skillsCovered),
            'level' => $level,
            'duration' => $duration,
            'language' => $language,
            'prerequisites' => decodeJsonArray($prerequisites),
            'learning_topics' => decodeJsonArray($learningTopics),
            'expected_outcomes' => decodeJsonArray($expectedOutcomes),
            'ai_status' => 'ready'
        ]
    ];
}

function formatCourseAiRow(array $row): array
{
    return [
        'overview' => $row['ai_overview'] ?? '',
        'detailed_description' => $row['ai_description'] ?? ($row['description'] ?? ''),
        'what_you_learn' => decodeJsonArray($row['ai_what_you_learn'] ?? null),
        'skills_covered' => decodeJsonArray($row['ai_skills_covered'] ?? null),
        'level' => $row['ai_level'] ?? '',
        'duration' => $row['ai_duration'] ?? '',
        'language' => $row['ai_language'] ?? 'English',
        'prerequisites' => decodeJsonArray($row['ai_prerequisites'] ?? null),
        'learning_topics' => decodeJsonArray($row['ai_learning_topics'] ?? null),
        'expected_outcomes' => decodeJsonArray($row['ai_expected_outcomes'] ?? null),
        'ai_status' => $row['ai_status'] ?? 'pending',
        'ai_generated_at' => $row['ai_generated_at'] ?? null
    ];
}
