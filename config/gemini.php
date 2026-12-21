<?php
/**
 * Server-side Gemini API configuration and helper.
 *
 * API key lookup order (never put API keys in Kotlin/APK or public git repos):
 *   1. .env / environment variable: GEMINI_API_KEY (and optional GEMINI_MODEL)
 *   2. Optional untracked fallback: config/gemini.local.php
 */

require_once __DIR__ . '/env.php';

$envGeminiKey = trim(env('GEMINI_API_KEY', ''));
$envGeminiModel = trim(env('GEMINI_MODEL', ''));

if ($envGeminiKey !== '') {
    define('GEMINI_API_KEY', $envGeminiKey);
}
if ($envGeminiModel !== '') {
    define('GEMINI_MODEL', $envGeminiModel);
}

$localGeminiConfig = __DIR__ . '/gemini.local.php';
if ((!defined('GEMINI_API_KEY') || !defined('GEMINI_MODEL')) && is_file($localGeminiConfig)) {
    require_once $localGeminiConfig;
}

if (!defined('GEMINI_API_KEY')) {
    define('GEMINI_API_KEY', '');
}

if (!defined('GEMINI_MODEL')) {
    define('GEMINI_MODEL', 'gemini-3.5-flash-lite');
}

/**
 * Calls the Google Gemini generateContent REST API using PHP cURL.
 *
 * Returns array:
 *   ['ok' => true, 'answer' => string]
 * or:
 *   ['ok' => false, 'httpCode' => int, 'error' => string]
 */
function callGeminiGenerateContent(
    string $systemInstruction,
    string $userMessage,
    int $maxOutputTokens = 512,
    ?string $responseMimeType = null
): array
{
    if (GEMINI_API_KEY === '' || GEMINI_API_KEY === 'YOUR_GEMINI_API_KEY_HERE') {
        return [
            'ok' => false,
            'httpCode' => 503,
            'error' => 'AI assistant is not configured on the server yet. Please set GEMINI_API_KEY in config/gemini.local.php or the server environment.'
        ];
    }

    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'httpCode' => 500,
            'error' => 'Server PHP cURL extension is not enabled.'
        ];
    }

    $model = preg_replace('/[^a-zA-Z0-9._-]/', '', GEMINI_MODEL) ?: 'gemini-3.5-flash-lite';
    $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';

    $generationConfig = [
        'temperature' => 0.3,
        'maxOutputTokens' => $maxOutputTokens
    ];
    if ($responseMimeType !== null && $responseMimeType !== '') {
        $generationConfig['responseMimeType'] = $responseMimeType;
    }

    $payload = [
        'system_instruction' => [
            'parts' => [
                ['text' => $systemInstruction]
            ]
        ],
        'contents' => [
            [
                'role' => 'user',
                'parts' => [
                    ['text' => $userMessage]
                ]
            ]
        ],
        'generationConfig' => $generationConfig
    ];

    $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($encodedPayload === false) {
        return [
            'ok' => false,
            'httpCode' => 500,
            'error' => 'Failed to encode AI request.'
        ];
    }

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . GEMINI_API_KEY
        ],
        CURLOPT_POSTFIELDS => $encodedPayload,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30
    ]);

    $rawResponse = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($rawResponse === false || $curlErrNo !== 0) {
        error_log("SkillShareX Gemini cURL error ($curlErrNo): $curlError");
        return [
            'ok' => false,
            'httpCode' => 504,
            'error' => 'Could not reach the AI service right now. Please try again.'
        ];
    }

    $decoded = json_decode($rawResponse, true);
    if (!is_array($decoded)) {
        error_log("SkillShareX Gemini invalid JSON (HTTP $httpStatus): " . substr($rawResponse, 0, 500));
        return [
            'ok' => false,
            'httpCode' => 502,
            'error' => 'Received an invalid response from the AI service.'
        ];
    }

    if ($httpStatus < 200 || $httpStatus >= 300) {
        $apiMessage = $decoded['error']['message'] ?? 'Unknown Gemini API error';
        error_log("SkillShareX Gemini API error (HTTP $httpStatus): $apiMessage");

        if ($httpStatus === 401 || $httpStatus === 403) {
            return [
                'ok' => false,
                'httpCode' => 502,
                'error' => 'AI service authentication failed on the server. Please verify the Gemini API key.'
            ];
        }
        if ($httpStatus === 429) {
            return [
                'ok' => false,
                'httpCode' => 429,
                'error' => 'AI service rate limit reached. Please try again in a moment.'
            ];
        }
        if ($httpStatus === 404) {
            return [
                'ok' => false,
                'httpCode' => 502,
                'error' => 'Configured Gemini model was not found. Please check GEMINI_MODEL on the server.'
            ];
        }

        return [
            'ok' => false,
            'httpCode' => 502,
            'error' => 'AI service is temporarily unavailable. Please try again.'
        ];
    }

    $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
    $textChunks = [];
    if (is_array($parts)) {
        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $textChunks[] = $part['text'];
            }
        }
    }

    $answer = trim(implode("\n", $textChunks));
    if ($answer === '') {
        error_log("SkillShareX Gemini empty answer: " . substr($rawResponse, 0, 500));
        return [
            'ok' => false,
            'httpCode' => 502,
            'error' => 'The AI assistant did not return an answer. Please try rephrasing your question.'
        ];
    }

    return [
        'ok' => true,
        'answer' => $answer
    ];
}
