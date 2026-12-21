<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/response.php';
require_once __DIR__ . '/../../config/course_ai_helper.php';

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) $input = $_POST;

$courseId = isset($input['course_id']) && is_numeric($input['course_id'])
    ? (int) $input['course_id']
    : (isset($_GET['course_id']) && is_numeric($_GET['course_id']) ? (int) $_GET['course_id'] : 0);

$force = !empty($input['force']) || (isset($_GET['force']) && $_GET['force'] === '1');

if ($courseId <= 0) {
    sendResponse(false, "Valid course_id is required", null, 400);
}

$result = generateAndStoreCourseAiDetails($conn, $courseId, $force);
if ($result['ok']) {
    sendResponse(true, $result['cached'] ? "Stored AI course details loaded" : "AI course details generated and saved", $result['data']);
} else {
    sendResponse(false, $result['message'], null, 502);
}
