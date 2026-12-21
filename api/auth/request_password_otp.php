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
$purpose = trim((string) ($data['purpose'] ?? 'forgot_password'));
if (!in_array($purpose, ['password_change', 'forgot_password'], true)) {
    $purpose = 'forgot_password';
}

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, "Valid email address is required");
}

$userStmt = $conn->prepare("SELECT id, full_name FROM users WHERE email = ? LIMIT 1");
$userStmt->bind_param("s", $email);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();
$userStmt->close();

if (!$user) {
    sendResponse(false, "No account found with this email address");
}

$cooldown = getPurposeOtpCooldownSeconds($conn, $email, $purpose);
if ($cooldown > 0) {
    sendResponse(false, "Please wait {$cooldown} seconds before requesting a new OTP.", [
        "retry_after" => $cooldown
    ]);
}

$otp = createAndStorePurposeOtp($conn, $email, $purpose);
if ($otp === null) {
    sendResponse(false, "Could not generate OTP. Please try again.");
}

try {
    sendPurposeOtpEmail($email, (string) $user['full_name'], $otp, $purpose);
    sendResponse(true, "OTP sent to your registered email address.", [
        "expires_in" => OTP_EXPIRY_SECONDS,
        "resend_cooldown" => OTP_RESEND_COOLDOWN_SECONDS
    ]);
} catch (\Throwable $e) {
    error_log("SkillShareX password OTP mail error ($purpose): {$e->getMessage()}");
    deletePurposeOtp($conn, $email, $purpose);
    sendResponse(false, "Could not send OTP email. Please try again later.");
}
