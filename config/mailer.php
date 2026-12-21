<?php
/**
 * Shared PHPMailer SMTP helper reused by Forgot Password, Change Password OTP,
 * and Registration Email OTP.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/env.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

const OTP_EXPIRY_SECONDS = 600;         // 10 minutes
const OTP_RESEND_COOLDOWN_SECONDS = 60; // 60 seconds
const OTP_MAX_ATTEMPTS = 5;

function createSkillShareXMailer(): PHPMailer
{
    $smtpHost = env('SMTP_HOST', 'smtp.gmail.com');
    $smtpUser = env('SMTP_USER', '');
    $smtpPass = env('SMTP_PASS', '');
    $smtpPort = (int) env('SMTP_PORT', '587');
    $fromEmail = env('SMTP_FROM', 'no-reply@skillsharex.com');
    $fromName = env('SMTP_FROM_NAME', 'SkillShareX');

    if ($smtpUser === '' || $smtpPass === '') {
        throw new MailerException('SMTP credentials are not configured. Please set SMTP_USER and SMTP_PASS in .env.');
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpHost;
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUser;
    $mail->Password = $smtpPass;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = $smtpPort;
    $mail->CharSet = 'UTF-8';

    $mail->setFrom($fromEmail, $fromName);

    return $mail;
}

/**
 * Generic 6-digit OTP email sender supporting registration, password_change, and forgot_password.
 */
function sendPurposeOtpEmail(string $toEmail, string $fullName, string $otp, string $purpose): bool
{
    $safeName = htmlspecialchars($fullName !== '' ? $fullName : 'User', ENT_QUOTES, 'UTF-8');
    $safeOtp = htmlspecialchars($otp, ENT_QUOTES, 'UTF-8');

    switch ($purpose) {
        case 'password_change':
            $subject = 'SkillShareX - Password Change OTP';
            $heading = 'Confirm your password change';
            $intro = 'Use the verification code below to change your SkillShareX account password:';
            break;
        case 'forgot_password':
            $subject = 'SkillShareX - Password Reset OTP';
            $heading = 'Reset your SkillShareX password';
            $intro = 'Use the verification code below to reset your SkillShareX account password:';
            break;
        default:
            $subject = 'SkillShareX - Verify Your Email Address';
            $heading = 'Verify your SkillShareX email';
            $intro = 'Use the verification code below to complete your SkillShareX registration:';
            break;
    }

    $mail = createSkillShareXMailer();
    $mail->addAddress($toEmail);
    $mail->isHTML(true);
    $mail->Subject = $subject;
    $mail->Body = "
        <div style='font-family: Arial, sans-serif; color: #111827; max-width: 480px; margin: 0 auto;'>
            <h2 style='color: #544DCA;'>{$heading}</h2>
            <p>Hi {$safeName},</p>
            <p>{$intro}</p>
            <div style='font-size: 28px; font-weight: bold; letter-spacing: 6px; padding: 14px 20px;
                        background: #F3F4F6; border-radius: 10px; text-align: center; color: #111827;'>
                {$safeOtp}
            </div>
            <p style='margin-top: 16px; color: #4B5563; font-size: 13px;'>
                This code expires in 10 minutes. If you did not request this, you can safely ignore this email.
            </p>
        </div>
    ";
    $mail->AltBody = "Hi {$fullName},\n\n{$intro}\nOTP: {$otp}\nThis code expires in 10 minutes.";

    return $mail->send();
}

function sendRegistrationOtpEmail(string $toEmail, string $fullName, string $otp): bool
{
    return sendPurposeOtpEmail($toEmail, $fullName, $otp, 'registration');
}

function createAndStorePurposeOtp(mysqli $conn, string $email, string $purpose): ?string
{
    $allowedPurposes = ['registration', 'password_change', 'forgot_password'];
    if (!in_array($purpose, $allowedPurposes, true)) {
        return null;
    }

    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    $expirySeconds = OTP_EXPIRY_SECONDS;
    $cooldownSeconds = OTP_RESEND_COOLDOWN_SECONDS;
    $maxAttempts = OTP_MAX_ATTEMPTS;

    $sql = "
        INSERT INTO email_otps (email, purpose, otp_hash, expires_at, attempts, max_attempts, resend_available_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), 0, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
        ON DUPLICATE KEY UPDATE
            otp_hash = VALUES(otp_hash),
            expires_at = VALUES(expires_at),
            attempts = 0,
            max_attempts = VALUES(max_attempts),
            resend_available_at = VALUES(resend_available_at),
            created_at = CURRENT_TIMESTAMP()
    ";

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('sssiii', $email, $purpose, $otpHash, $expirySeconds, $maxAttempts, $cooldownSeconds);
    $ok = $stmt->execute();
    $stmt->close();

    return $ok ? $otp : null;
}

function createAndStoreRegistrationOtp(mysqli $conn, string $email): ?string
{
    return createAndStorePurposeOtp($conn, $email, 'registration');
}

function getPurposeOtpCooldownSeconds(mysqli $conn, string $email, string $purpose): int
{
    $stmt = $conn->prepare("
        SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), resend_available_at)) AS remaining
        FROM email_otps
        WHERE email = ? AND purpose = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param('ss', $email, $purpose);
    $stmt->execute();
    $result = $stmt->get_result();
    $remaining = 0;
    if ($row = $result->fetch_assoc()) {
        $remaining = (int) $row['remaining'];
    }
    $stmt->close();

    return $remaining;
}

function getRegistrationOtpCooldownSeconds(mysqli $conn, string $email): int
{
    return getPurposeOtpCooldownSeconds($conn, $email, 'registration');
}

function deletePurposeOtp(mysqli $conn, string $email, string $purpose): void
{
    $stmt = $conn->prepare("DELETE FROM email_otps WHERE email = ? AND purpose = ?");
    if ($stmt) {
        $stmt->bind_param('ss', $email, $purpose);
        $stmt->execute();
        $stmt->close();
    }
}

function deleteRegistrationOtp(mysqli $conn, string $email): void
{
    deletePurposeOtp($conn, $email, 'registration');
}

/**
 * Verifies a hashed OTP for the given email & purpose.
 * Does NOT delete on success unless $consumeOnSuccess is true.
 * Returns ['ok' => bool, 'message' => string]
 */
function verifyStoredPurposeOtp(mysqli $conn, string $email, string $purpose, string $otp, bool $consumeOnSuccess = true): array
{
    if (!preg_match('/^\d{6}$/', $otp)) {
        return ['ok' => false, 'message' => 'Please enter a valid 6-digit OTP'];
    }

    $stmt = $conn->prepare("
        SELECT id, otp_hash, attempts, max_attempts, (expires_at <= NOW()) AS is_expired
        FROM email_otps
        WHERE email = ? AND purpose = ?
        LIMIT 1
    ");
    if (!$stmt) {
        return ['ok' => false, 'message' => 'Database error while verifying OTP'];
    }

    $stmt->bind_param('ss', $email, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return ['ok' => false, 'message' => 'No active verification OTP found. Please request a new OTP.'];
    }

    if ((int) $row['is_expired'] === 1) {
        deletePurposeOtp($conn, $email, $purpose);
        return ['ok' => false, 'message' => 'OTP has expired. Please request a new OTP.'];
    }

    $attempts = (int) $row['attempts'];
    $maxAttempts = (int) $row['max_attempts'];
    if ($attempts >= $maxAttempts) {
        deletePurposeOtp($conn, $email, $purpose);
        return ['ok' => false, 'message' => 'Too many invalid attempts. Please request a new OTP.'];
    }

    if (!password_verify($otp, $row['otp_hash'])) {
        $newAttempts = $attempts + 1;
        $otpId = (int) $row['id'];
        if ($newAttempts >= $maxAttempts) {
            deletePurposeOtp($conn, $email, $purpose);
            return ['ok' => false, 'message' => 'Too many invalid attempts. Please request a new OTP.'];
        }

        $upd = $conn->prepare("UPDATE email_otps SET attempts = ? WHERE id = ?");
        $upd->bind_param('ii', $newAttempts, $otpId);
        $upd->execute();
        $upd->close();

        $remaining = $maxAttempts - $newAttempts;
        return ['ok' => false, 'message' => "Invalid OTP. {$remaining} attempt(s) remaining."];
    }

    if ($consumeOnSuccess) {
        deletePurposeOtp($conn, $email, $purpose);
    }

    return ['ok' => true, 'message' => 'OTP verified successfully'];
}
