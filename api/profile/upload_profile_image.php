<?php
header("Content-Type: application/json; charset=utf-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

error_reporting(0);
ini_set('display_errors', '0');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendErrorAndExit("POST request is required.", 405);
}

require_once(__DIR__ . "/../../config/config.php");
require_once(__DIR__ . "/../../config/response.php");

function sendErrorAndExit(string $message, int $code = 400): void
{
    http_response_code($code);
    echo json_encode([
        'success' => false,
        'message' => $message,
        'data' => null
    ]);
    exit;
}

function fixImageOrientation($image, string $filePath)
{
    if (!function_exists('exif_read_data') || !function_exists('imagerotate')) {
        return $image;
    }

    $exif = @exif_read_data($filePath);
    if (!$exif || !isset($exif['Orientation'])) {
        return $image;
    }

    switch ((int) $exif['Orientation']) {
        case 3:
            $rotated = @imagerotate($image, 180, 0);
            if ($rotated !== false) return $rotated;
            break;
        case 6:
            $rotated = @imagerotate($image, -90, 0);
            if ($rotated !== false) return $rotated;
            break;
        case 8:
            $rotated = @imagerotate($image, 90, 0);
            if ($rotated !== false) return $rotated;
            break;
    }

    return $image;
}

$rawUserId = $_POST['user_id'] ?? null;
if ($rawUserId === null || !is_numeric($rawUserId) || (int) $rawUserId <= 0) {
    sendResponse(false, "Valid User ID is required", null, 400);
}
$userId = (int) $rawUserId;

// Check for uploaded file
if (!isset($_FILES['image'])) {
    sendResponse(false, "Image key 'image' not found in request", null, 400);
}

if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
    $errorCode = (int) $_FILES['image']['error'];
    $errorMessages = [
        UPLOAD_ERR_INI_SIZE   => 'The uploaded file exceeds the server upload size limit.',
        UPLOAD_ERR_FORM_SIZE  => 'The uploaded file exceeds the maximum allowed size.',
        UPLOAD_ERR_PARTIAL    => 'The uploaded file was only partially uploaded.',
        UPLOAD_ERR_NO_FILE    => 'No image file was uploaded.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server error: missing temporary upload folder.',
        UPLOAD_ERR_CANT_WRITE => 'Server error: failed to write file to disk.',
        UPLOAD_ERR_EXTENSION  => 'A server extension stopped the file upload.',
    ];
    $msg = $errorMessages[$errorCode] ?? "Upload error (code $errorCode).";
    sendResponse(false, $msg, null, 400);
}

$tempFile = $_FILES['image']['tmp_name'];
if (!is_string($tempFile) || $tempFile === '' || !is_uploaded_file($tempFile)) {
    sendResponse(false, "Invalid uploaded file.", null, 400);
}

// Validate real image bytes and MIME type (do not trust client-supplied Content-Type alone)
$imageInfo = @getimagesize($tempFile);
if ($imageInfo === false || empty($imageInfo['mime'])) {
    sendResponse(false, "Invalid image file. Please select a valid photo.", null, 400);
}

$mimeType = $imageInfo['mime'];
$allowedExtensions = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];

if (!isset($allowedExtensions[$mimeType])) {
    sendResponse(false, "Unsupported image format. Allowed: JPEG, PNG, WebP, GIF.", null, 400);
}

// Reasonable file size guard (10 MB)
$maxBytes = 10 * 1024 * 1024;
$fileSize = (int) ($_FILES['image']['size'] ?? 0);
if ($fileSize <= 0 || $fileSize > $maxBytes) {
    sendResponse(false, "Image size must be between 1 byte and 10 MB.", null, 400);
}

$uploadsRoot = realpath(__DIR__ . "/../../uploads");
if ($uploadsRoot === false) {
    $uploadsRootDir = __DIR__ . "/../../uploads";
    if (!@mkdir($uploadsRootDir, 0775, true) && !is_dir($uploadsRootDir)) {
        sendResponse(false, "Server error: could not create uploads directory.", null, 500);
    }
    $uploadsRoot = realpath($uploadsRootDir);
}

$targetDir = __DIR__ . "/../../uploads/profile/";
if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true)) {
    sendResponse(false, "Server error: could not create profile upload directory.", null, 500);
}

if (!is_writable($targetDir)) {
    sendResponse(false, "Server error: profile upload directory is not writable.", null, 500);
}

// Fetch user's full name and existing profile image path
$stmtUser = $conn->prepare("SELECT full_name, profile_image FROM users WHERE id = ? LIMIT 1");
if (!$stmtUser) {
    sendResponse(false, "Database error while checking user.", null, 500);
}
$stmtUser->bind_param("i", $userId);
$stmtUser->execute();
$resultUser = $stmtUser->get_result();

if ($resultUser->num_rows === 0) {
    $stmtUser->close();
    sendResponse(false, "User not found.", null, 404);
}

$userRow = $resultUser->fetch_assoc();
$fullName = (string) ($userRow['full_name'] ?? 'user');
$oldImagePath = $userRow['profile_image'] ?? null;
$stmtUser->close();

// Unique, URL-safe filename
$sanitizedName = preg_replace('/[^a-zA-Z0-9_-]/', '', $fullName);
if ($sanitizedName === '') {
    $sanitizedName = 'user';
}
$uniqueSuffix = time() . "_" . bin2hex(random_bytes(3));
$useGd = extension_loaded('gd');
$saved = false;
$fileName = "";
$targetFile = "";

if ($useGd) {
    $sourceImage = null;
    switch ($mimeType) {
        case 'image/jpeg':
            if (function_exists('imagecreatefromjpeg')) {
                $sourceImage = @imagecreatefromjpeg($tempFile);
                if ($sourceImage !== false) {
                    $sourceImage = fixImageOrientation($sourceImage, $tempFile);
                }
            }
            break;
        case 'image/png':
            if (function_exists('imagecreatefrompng')) {
                $sourceImage = @imagecreatefrompng($tempFile);
                if ($sourceImage !== false) {
                    @imagesavealpha($sourceImage, true);
                }
            }
            break;
        case 'image/gif':
            if (function_exists('imagecreatefromgif')) {
                $sourceImage = @imagecreatefromgif($tempFile);
            }
            break;
        case 'image/webp':
            if (function_exists('imagecreatefromwebp')) {
                $sourceImage = @imagecreatefromwebp($tempFile);
            }
            break;
    }

    if ($sourceImage !== false && $sourceImage !== null) {
        $fileName = $sanitizedName . "_" . $userId . "_" . $uniqueSuffix . ".png";
        $targetFile = $targetDir . $fileName;
        if (@imagepng($sourceImage, $targetFile)) {
            $saved = true;
        }
        @imagedestroy($sourceImage);
    }
}

// Fallback when PHP GD extension is disabled or GD conversion fails: save validated upload directly
if (!$saved) {
    $ext = $allowedExtensions[$mimeType];
    $fileName = $sanitizedName . "_" . $userId . "_" . $uniqueSuffix . "." . $ext;
    $targetFile = $targetDir . $fileName;
    $saved = @move_uploaded_file($tempFile, $targetFile);
}

if (!$saved || !is_file($targetFile) || filesize($targetFile) <= 0) {
    error_log("SkillShareX profile upload failed to save file for user_id=$userId (gd=" . ($useGd ? 'on' : 'off') . ")");
    sendResponse(false, "Failed to save uploaded image on server.", null, 500);
}

$imagePath = "uploads/profile/" . $fileName;

// Update DB BEFORE removing old image so a DB error never causes data loss
$stmt = $conn->prepare("UPDATE users SET profile_image = ? WHERE id = ?");
if (!$stmt) {
    @unlink($targetFile);
    sendResponse(false, "Database error while updating profile image.", null, 500);
}
$stmt->bind_param("si", $imagePath, $userId);

if (!$stmt->execute()) {
    $stmt->close();
    @unlink($targetFile);
    sendResponse(false, "Database update failed.", null, 500);
}
$stmt->close();

// Safely delete the old file only if it lives inside uploads/profile/ and differs from the new file
if (!empty($oldImagePath) && $oldImagePath !== $imagePath) {
    $profileDirReal = realpath($targetDir);
    $oldFileReal = realpath(__DIR__ . "/../../" . ltrim($oldImagePath, "/\\"));
    if ($profileDirReal !== false && $oldFileReal !== false && $oldFileReal !== realpath($targetFile)) {
        if (strpos($oldFileReal, $profileDirReal . DIRECTORY_SEPARATOR) === 0 && is_file($oldFileReal)) {
            @unlink($oldFileReal);
        }
    }
}

sendResponse(true, "Image uploaded successfully", [
    "image_url" => $imagePath,
    "updated_at" => time()
]);
