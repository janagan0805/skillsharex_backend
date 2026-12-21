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

$fullName = trim((string) ($data['full_name'] ?? ''));
$email    = strtolower(trim((string) ($data['email'] ?? '')));
$password = (string) ($data['password'] ?? '');
$phone    = trim((string) ($data['phone'] ?? ''));

// Validation
if ($fullName === '' || $email === '' || $password === '' || $phone === '') {
    sendResponse(false, "All fields are required");
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    sendResponse(false, "Invalid email address");
}

if (strlen($password) < 6) {
    sendResponse(false, "Password must be at least 6 characters");
}

if (!preg_match("/^[0-9]{10,15}$/", $phone)) {
    sendResponse(false, "Invalid phone number");
}

$hashedPassword = password_hash($password, PASSWORD_BCRYPT);

// Check if email already exists
$check = $conn->prepare("SELECT id, email_verified FROM users WHERE email = ? LIMIT 1");
$check->bind_param("s", $email);
$check->execute();
$result = $check->get_result();
$existingUser = $result->fetch_assoc();
$check->close();

if ($existingUser) {
    if ((int) $existingUser['email_verified'] === 1) {
        sendResponse(false, "Email already registered");
    }

    // Existing unverified registration: enforce resend cooldown before issuing a new OTP
    $cooldown = getRegistrationOtpCooldownSeconds($conn, $email);
    if ($cooldown > 0) {
        sendResponse(
            true,
            "An OTP was already sent. Please check your email or wait {$cooldown}s to resend.",
            [
                "requires_verification" => true,
                "email" => $email,
                "expires_in" => OTP_EXPIRY_SECONDS,
                "resend_cooldown" => $cooldown
            ]
        );
    }

    // Update pending unverified user's registration details
    $upd = $conn->prepare("UPDATE users SET full_name = ?, phone = ?, password = ? WHERE id = ? AND email_verified = 0");
    $existingId = (int) $existingUser['id'];
    $upd->bind_param("sssi", $fullName, $phone, $hashedPassword, $existingId);
    if (!$upd->execute()) {
        $upd->close();
        sendResponse(false, "Registration failed. Please try again.");
    }
    $upd->close();
} else {
    // Insert new user as unverified until email OTP is confirmed
    $stmt = $conn->prepare(
        "INSERT INTO users (full_name, email, email_verified, phone, password) VALUES (?, ?, 0, ?, ?)"
    );
    $stmt->bind_param("ssss", $fullName, $email, $phone, $hashedPassword);
    if (!$stmt->execute()) {
        $stmt->close();
        sendResponse(false, "Registration failed. Please try again.");
    }
    $stmt->close();
}

// Generate & store hashed 6-digit OTP
$otp = createAndStoreRegistrationOtp($conn, $email);
if ($otp === null) {
    sendResponse(false, "Could not generate verification OTP. Please try again.");
}

// Send verification OTP email using shared PHPMailer configuration
try {
    sendRegistrationOtpEmail($email, $fullName, $otp);
    sendResponse(true, "Verification OTP sent to your email.", [
        "requires_verification" => true,
        "email" => $email,
        "expires_in" => OTP_EXPIRY_SECONDS,
        "resend_cooldown" => OTP_RESEND_COOLDOWN_SECONDS
    ]);
} catch (\Throwable $e) {
    error_log("SkillShareX registration OTP email error for {$email}: {$e->getMessage()}");
    deleteRegistrationOtp($conn, $email);
    sendResponse(false, "Could not send verification email. Please check the email address and try again.");
}
