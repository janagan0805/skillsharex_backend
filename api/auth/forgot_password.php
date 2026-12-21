<?php
header("Content-Type: application/json");
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/mailer.php';

use PHPMailer\PHPMailer\Exception;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Method not allowed"]);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
$email = trim($input['email'] ?? '');

if (empty($email)) {
    echo json_encode(["status" => "error", "message" => "Email is required"]);
    exit;
}

// Check if user exists
$stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$result = $stmt->get_result();
if ($result->num_rows === 0) {
    echo json_encode(["status" => "error", "message" => "User not found"]);
    exit;
}
$stmt->close();

// Generate token
$token = bin2hex(random_bytes(32));
$expiry = date("Y-m-d H:i:s", strtotime("+1 hour"));

// Clear old tokens for this email first
$delStmt = $conn->prepare("DELETE FROM password_resets WHERE email = ?");
$delStmt->bind_param("s", $email);
$delStmt->execute();
$delStmt->close();

$insStmt = $conn->prepare("INSERT INTO password_resets (email, token, expiry) VALUES (?, ?, ?)");
$insStmt->bind_param("sss", $email, $token, $expiry);
if (!$insStmt->execute()) {
    echo json_encode(["status" => "error", "message" => "Database error"]);
    exit;
}
$insStmt->close();

// Reuse shared PHPMailer SMTP helper
try {
    $mail = createSkillShareXMailer();
    $mail->addAddress($email);

    $baseUrl = rtrim(env('APP_BASE_URL', 'http://localhost/skillsharex_backend'), '/');
    $resetLink = $baseUrl . "/reset_password_form.html?token=" . urlencode($token);
    $mail->isHTML(true);
    $mail->Subject = 'Password Reset Request';
    $mail->Body = "Click here to reset your password: <a href='$resetLink'>$resetLink</a><br>This link expires in 1 hour.";

    $mail->send();
    echo json_encode(["status" => "success", "message" => "Reset link sent to your email"]);
} catch (Exception $e) {
    $errorInfo = isset($mail) && $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
    error_log("SkillShareX forgot password mail error: {$errorInfo}");
    echo json_encode(["status" => "error", "message" => "Message could not be sent. Mailer Error: {$errorInfo}"]);
}
?>
