<?php
ini_set('display_errors', '0');
header("Content-Type: application/json; charset=utf-8");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST method allowed", "data" => null]);
    exit;
}

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/response.php';
require_once __DIR__ . '/../../config/mailer.php';

$data = $_POST;
if (empty($data)) {
    $decoded = json_decode(file_get_contents("php://input"), true);
    if (is_array($decoded)) $data = $decoded;
}

$email = strtolower(trim((string) ($data['email'] ?? '')));
$otp = trim((string) ($data['otp'] ?? ''));
$purpose = trim((string) ($data['purpose'] ?? 'forgot_password'));
if (!in_array($purpose, ['password_change', 'forgot_password'], true)) {
    $purpose = 'forgot_password';
}

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, "Valid email address is required");
}

$res = verifyStoredPurposeOtp($conn, $email, $purpose, $otp, false);
sendResponse($res['ok'], $res['message'], $res['ok'] ? ["verified" => true] : null);
