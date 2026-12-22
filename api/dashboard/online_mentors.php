<?php
header("Content-Type: application/json; charset=utf-8");
require_once __DIR__ . "/../../config/config.php";
require_once __DIR__ . "/../../config/response.php";

$excludeUserId = isset($_GET['user_id']) && is_numeric($_GET['user_id']) ? (int) $_GET['user_id'] : 0;

if ($excludeUserId > 0) {
    $stmt = $conn->prepare("SELECT id, full_name, profile_image FROM users WHERE role = 'mentor' AND status = 'online' AND id != ?");
    $stmt->bind_param("i", $excludeUserId);
} else {
    $stmt = $conn->prepare("SELECT id, full_name, profile_image FROM users WHERE role = 'mentor' AND status = 'online'");
}

$stmt->execute();
$result = $stmt->get_result();

$mentors = [];
while ($row = $result->fetch_assoc()) {
    $mentors[] = $row;
}
$stmt->close();

sendResponse(true, "Online mentors", $mentors);
exit;
