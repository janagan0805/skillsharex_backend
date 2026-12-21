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
    if (is_array($decoded)) {
        $data = $decoded;
    }
}

$email = strtolower(trim((string) ($data['email'] ?? '')));
$otp   = trim((string) ($data['otp'] ?? ''));

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, "Valid email address is required");
}

if (!preg_match('/^\d{6}$/', $otp)) {
    sendResponse(false, "Please enter a valid 6-digit OTP");
}

// Check user record
$userStmt = $conn->prepare("SELECT id, email_verified FROM users WHERE email = ? LIMIT 1");
$userStmt->bind_param("s", $email);
$userStmt->execute();
$user = $userStmt->get_result()->fetch_assoc();
$userStmt->close();

if (!$user) {
    sendResponse(false, "Account not found. Please sign up again.");
}

if ((int) $user['email_verified'] === 1) {
    deleteRegistrationOtp($conn, $email);
    sendResponse(true, "Email is already verified. You can log in now.", [
        "email_verified" => true
    ]);
}

// Fetch OTP record and check expiry using MySQL NOW()
$otpStmt = $conn->prepare("
    SELECT id, otp_hash, attempts, max_attempts, (expires_at <= NOW()) AS is_expired
    FROM email_otps
    WHERE email = ? AND purpose = 'registration'
    LIMIT 1
");
$otpStmt->bind_param("s", $email);
$otpStmt->execute();
$otpRow = $otpStmt->get_result()->fetch_assoc();
$otpStmt->close();

if (!$otpRow) {
    sendResponse(false, "No active verification OTP found. Please request a new OTP.");
}

if ((int) $otpRow['is_expired'] === 1) {
    deleteRegistrationOtp($conn, $email);
    sendResponse(false, "OTP has expired. Please request a new OTP.");
}

$attempts = (int) $otpRow['attempts'];
$maxAttempts = (int) $otpRow['max_attempts'];
if ($attempts >= $maxAttempts) {
    deleteRegistrationOtp($conn, $email);
    sendResponse(false, "Too many invalid attempts. Please request a new OTP.");
}

// Verify hashed OTP
if (!password_verify($otp, $otpRow['otp_hash'])) {
    $newAttempts = $attempts + 1;
    $otpId = (int) $otpRow['id'];

    if ($newAttempts >= $maxAttempts) {
        deleteRegistrationOtp($conn, $email);
        sendResponse(false, "Too many invalid attempts. Please request a new OTP.");
    } else {
        $updAttempt = $conn->prepare("UPDATE email_otps SET attempts = ? WHERE id = ?");
        $updAttempt->bind_param("ii", $newAttempts, $otpId);
        $updAttempt->execute();
        $updAttempt->close();

        $remaining = $maxAttempts - $newAttempts;
        sendResponse(false, "Invalid OTP. {$remaining} attempt(s) remaining.");
    }
}

// Mark email as verified and clear OTP atomically
$conn->begin_transaction();
try {
    $userId = (int) $user['id'];
    $verifyStmt = $conn->prepare("UPDATE users SET email_verified = 1 WHERE id = ?");
    $verifyStmt->bind_param("i", $userId);
    if (!$verifyStmt->execute()) {
        throw new RuntimeException("Failed to verify user");
    }
    $verifyStmt->close();

    deleteRegistrationOtp($conn, $email);
    $conn->commit();

    sendResponse(true, "Email verified successfully. Registration complete!", [
        "email_verified" => true
    ]);
} catch (\Throwable $e) {
    $conn->rollback();
    error_log("SkillShareX verify_registration_otp error for {$email}: {$e->getMessage()}");
    sendResponse(false, "Could not complete verification. Please try again.");
}
