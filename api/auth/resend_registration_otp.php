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

use PHPMailer\PHPMailer\Exception as MailException;

$data = $_POST;
if (empty($data)) {
    $decoded = json_decode(file_get_contents("php://input"), true);
    if (is_array($decoded)) {
        $data = $decoded;
    }
}

$email = strtolower(trim((string) ($data['email'] ?? '')));

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, "Valid email address is required");
}

// Check user exists and is still unverified
$userStmt = $conn->prepare("SELECT id, full_name, email_verified FROM users WHERE email = ? LIMIT 1");
$userStmt->bind_param("s", $email);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();
$userStmt->close();

if (!$user) {
    sendResponse(false, "Account not found. Please sign up first.");
}

if ((int) $user['email_verified'] === 1) {
    sendResponse(false, "Email is already verified. Please log in.");
}

// Enforce resend cooldown
$cooldown = getRegistrationOtpCooldownSeconds($conn, $email);
if ($cooldown > 0) {
    sendResponse(false, "Please wait {$cooldown} seconds before requesting a new OTP.", [
        "retry_after" => $cooldown
    ]);
}

// Generate fresh OTP (resets expiry and attempt counter)
$otp = createAndStoreRegistrationOtp($conn, $email);
if ($otp === null) {
    sendResponse(false, "Could not generate a new OTP. Please try again.");
}

try {
    sendRegistrationOtpEmail($email, (string) $user['full_name'], $otp);
    sendResponse(true, "A new verification OTP has been sent to your email.", [
        "expires_in" => OTP_EXPIRY_SECONDS,
        "resend_cooldown" => OTP_RESEND_COOLDOWN_SECONDS
    ]);
} catch (\Throwable $e) {
    error_log("SkillShareX resend_registration_otp mail error for {$email}: {$e->getMessage()}");
    deleteRegistrationOtp($conn, $email);
    sendResponse(false, "Could not send verification email. Please try again later.");
}
