<?php
/**
 * Shared notification helper (MySQL persistence + deduplication via event_key
 * + optional FCM HTTP v1 push delivery when config/firebase-service-account.json exists).
 *
 * IMPORTANT:
 * - Never exposes service-account credentials to Android or API responses.
 * - Uses OAuth2 JWT (RS256 via OpenSSL) for FCM HTTP v1 — no deprecated legacy server keys.
 * - Fails safely to DB-only notifications when Firebase credentials are not yet provisioned.
 */

require_once __DIR__ . '/env.php';

function base64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function getFirebaseAccessToken(string $serviceAccountPath): ?array {
    if (!is_file($serviceAccountPath) || !is_readable($serviceAccountPath)) {
        return null;
    }

    $raw = file_get_contents($serviceAccountPath);
    $sa = $raw ? json_decode($raw, true) : null;
    if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key']) || empty($sa['project_id'])) {
        return null;
    }

    // Simple temp-file cache for the short-lived OAuth2 token (~55 min)
    $cacheFile = sys_get_temp_dir() . '/skillsharex_fcm_oauth.json';
    if (is_file($cacheFile)) {
        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['access_token']) && ($cached['expires_at'] ?? 0) > time() + 60) {
            return ['token' => $cached['access_token'], 'project_id' => $sa['project_id']];
        }
    }

    $now = time();
    $header = base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = base64UrlEncode(json_encode([
        'iss' => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud' => $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600
    ]));

    $signature = '';
    if (!openssl_sign("{$header}.{$claims}", $signature, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
        error_log('FCM OAuth JWT signing failed');
        return null;
    }
    $jwt = "{$header}.{$claims}." . base64UrlEncode($signature);

    $ch = curl_init($sa['token_uri'] ?? 'https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt
        ])
    ]);
    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || !$response) {
        error_log("FCM OAuth token exchange failed (HTTP $httpCode)");
        return null;
    }

    $tokData = json_decode($response, true);
    if (empty($tokData['access_token'])) {
        return null;
    }

    @file_put_contents($cacheFile, json_encode([
        'access_token' => $tokData['access_token'],
        'expires_at' => $now + (int) ($tokData['expires_in'] ?? 3500) - 60
    ]));

    return ['token' => $tokData['access_token'], 'project_id' => $sa['project_id']];
}

/**
 * Sends a single FCM HTTP v1 notification if Firebase credentials and user token are available.
 * Automatically clears stale UNREGISTERED tokens.
 */
function sendFcmPushToUser(
    mysqli $conn,
    int $userId,
    string $title,
    string $message,
    string $type = 'general',
    ?string $targetType = null,
    ?int $targetId = null,
    ?int $notificationId = null
): bool {
    $configuredPath = env('FIREBASE_SERVICE_ACCOUNT_PATH', 'config/firebase-service-account.json');
    if (preg_match('/^([A-Za-z]:[\\\\\\/]|\\/)/', $configuredPath)) {
        $saPath = $configuredPath;
    } else {
        $saPath = dirname(__DIR__) . '/' . ltrim($configuredPath, '/\\');
    }
    if (!is_file($saPath)) {
        // Firebase service account not yet provisioned in this environment
        return false;
    }

    $stmt = $conn->prepare("SELECT fcm_token, notifications_enabled FROM users WHERE id = ? LIMIT 1");
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || (int) ($row['notifications_enabled'] ?? 1) !== 1) {
        return false;
    }
    $token = trim((string) ($row['fcm_token'] ?? ''));
    if ($token === '') {
        return false;
    }

    $auth = getFirebaseAccessToken($saPath);
    if (!$auth) {
        return false;
    }

    $url = "https://fcm.googleapis.com/v1/projects/{$auth['project_id']}/messages:send";
    $payload = [
        'message' => [
            'token' => $token,
            'notification' => [
                'title' => $title,
                'body' => $message
            ],
            'data' => [
                'type' => $type,
                'target_type' => (string) ($targetType ?? ''),
                'target_id' => (string) ($targetId ?? 0),
                'notification_id' => (string) ($notificationId ?? 0),
                'recipient_user_id' => (string) $userId
            ],
            'android' => [
                'priority' => 'HIGH',
                'notification' => [
                    'channel_id' => 'skillsharex_updates'
                ]
            ]
        ]
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $auth['token'],
            'Content-Type: application/json'
        ],
        CURLOPT_POSTFIELDS => json_encode($payload)
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode >= 200 && $httpCode < 300) {
        return true;
    }

    // Clear stale/unregistered device token safely
    if ($httpCode === 404 || ($resp && str_contains($resp, 'UNREGISTERED'))) {
        $clr = $conn->prepare("UPDATE users SET fcm_token = NULL WHERE id = ? AND fcm_token = ?");
        if ($clr) {
            $clr->bind_param('is', $userId, $token);
            $clr->execute();
            $clr->close();
        }
    } else {
        error_log("FCM send failed for user=$userId (HTTP $httpCode)");
    }

    return false;
}

function createNotification(
    mysqli $conn,
    int $userId,
    string $title,
    string $message,
    string $type = 'general',
    ?string $targetType = null,
    ?int $targetId = null,
    ?string $eventKey = null
): bool {
    if ($userId <= 0 || trim($title) === '' || trim($message) === '') {
        return false;
    }

    $sql = "
        INSERT IGNORE INTO notifications (user_id, title, message, type, target_type, target_id, event_key)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('issssis', $userId, $title, $message, $type, $targetType, $targetId, $eventKey);
    $ok = $stmt->execute();
    $affected = $stmt->affected_rows;
    $insertedId = (int) $stmt->insert_id;
    $stmt->close();

    // Only attempt push delivery for genuinely new (non-duplicate) notifications
    if ($ok && $affected > 0) {
        sendFcmPushToUser($conn, $userId, $title, $message, $type, $targetType, $targetId, $insertedId);
    }

    return $ok;
}

/**
 * Notify all users (optionally excluding one user ID) who have notifications enabled.
 */
function notifyAllUsers(
    mysqli $conn,
    string $title,
    string $message,
    string $type,
    ?string $targetType,
    ?int $targetId,
    string $eventKey,
    ?int $excludeUserId = null
): int {
    if ($excludeUserId !== null && $excludeUserId > 0) {
        $stmt = $conn->prepare("SELECT id FROM users WHERE notifications_enabled = 1 AND id != ?");
        $stmt->bind_param('i', $excludeUserId);
    } else {
        $stmt = $conn->prepare("SELECT id FROM users WHERE notifications_enabled = 1");
    }

    if (!$stmt) {
        return 0;
    }

    $stmt->execute();
    $result = $stmt->get_result();
    $count = 0;

    while ($row = $result->fetch_assoc()) {
        $uid = (int) $row['id'];
        if (createNotification($conn, $uid, $title, $message, $type, $targetType, $targetId, $eventKey)) {
            $count++;
        }
    }
    $stmt->close();

    return $count;
}
