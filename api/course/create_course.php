<?php
ob_start();

header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type");

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/notifications_helper.php';
require_once __DIR__ . '/../../config/course_ai_helper.php';

function sendCourseCreateResponse($status, $message, $courseId = null) {
    ob_clean();
    $payload = ["status" => $status, "message" => $message];
    if ($courseId !== null) $payload["course_id"] = $courseId;
    echo json_encode($payload);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendCourseCreateResponse(false, "Invalid request method. Only POST is allowed.");
}

$userId = $_POST['user_id'] ?? null;
$title = trim((string) ($_POST['title'] ?? ''));
$category = trim((string) ($_POST['category'] ?? ''));
$status = trim((string) ($_POST['status'] ?? ''));
$description = trim((string) ($_POST['description'] ?? ''));

if (!$userId || $title === '' || $status === '') {
    sendCourseCreateResponse(false, "Missing required fields: user_id, title, or status.");
}

$allowedStatuses = ['active', 'inactive'];
if (!in_array($status, $allowedStatuses, true)) {
    sendCourseCreateResponse(false, "Invalid status. Allowed values: 'active', 'inactive'.");
}

if ($status === 'active') {
    $checkSql = "SELECT id FROM courses WHERE user_id = ? AND status = 'active' LIMIT 1";
    $checkStmt = $conn->prepare($checkSql);
    $checkStmt->bind_param("i", $userId);
    $checkStmt->execute();
    $checkStmt->store_result();
    if ($checkStmt->num_rows > 0) {
        $checkStmt->close();
        sendCourseCreateResponse(false, "You already have an active course. Please deactivate it before creating a new active course.");
    }
    $checkStmt->close();
}

if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    sendCourseCreateResponse(false, "Image file is required and must be valid.");
}

$fileTmpPath = $_FILES['image']['tmp_name'];
$originalFileName = $_FILES['image']['name'];
$allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
$fileExtension = strtolower(pathinfo($originalFileName, PATHINFO_EXTENSION));

if (!in_array($fileExtension, $allowedExtensions, true)) {
    sendCourseCreateResponse(false, "Invalid image format. Allowed: jpg, jpeg, png, webp.");
}

$uploadDir = __DIR__ . '/../../uploads/courses/';
if (!is_dir($uploadDir) && !mkdir($uploadDir, 0775, true)) {
    sendCourseCreateResponse(false, "Server error: Unable to create upload directory.");
}

$newFileName = uniqid('course_', true) . '.' . $fileExtension;
$destinationPath = $uploadDir . $newFileName;
$dbPath = 'uploads/courses/' . $newFileName;

if (!move_uploaded_file($fileTmpPath, $destinationPath)) {
    sendCourseCreateResponse(false, "Failed to upload image.");
}

$catParam = $category !== '' ? $category : null;
$sql = "INSERT INTO courses (user_id, title, category, description, status, image_path) VALUES (?, ?, ?, ?, ?, ?)";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    if (file_exists($destinationPath)) unlink($destinationPath);
    sendCourseCreateResponse(false, "Database error: Unable to prepare statement.");
}

$uid = (int) $userId;
$stmt->bind_param("isssss", $uid, $title, $catParam, $description, $status, $dbPath);

if (!$stmt->execute()) {
    $stmt->close();
    if (file_exists($destinationPath)) unlink($destinationPath);
    sendCourseCreateResponse(false, "Database error: Failed to insert course data.");
}
$newCourseId = (int) $stmt->insert_id;
$stmt->close();

// Trigger deduplicated notifications when a course is created as active
if ($status === 'active') {
    notifyAllUsers(
        $conn,
        "New Course Available",
        "Check out the new course \"{$title}\" on SkillShareX!",
        "course",
        "course",
        $newCourseId,
        "course_new_{$newCourseId}",
        $uid
    );
}

// Attempt initial Gemini AI detail generation safely (non-fatal if Gemini is slow/unavailable)
generateAndStoreCourseAiDetails($conn, $newCourseId, false);

sendCourseCreateResponse(true, "Course created successfully.", $newCourseId);
