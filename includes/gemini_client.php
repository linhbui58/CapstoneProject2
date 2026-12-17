<?php

/**
 * Load Gemini API configuration from environment variables first,
 * falling back to an untracked local config/gemini.php file if present.
 */
function getGeminiConfig(bool $required = true): array
{
    $configPath = dirname(__DIR__) . '/config/gemini.php';
    $config = [];
    if (is_file($configPath)) {
        ob_start();
        try {
            $loaded = require $configPath;
            $output = ob_get_clean();
        } catch (Throwable $exception) {
            ob_end_clean();
            throw new RuntimeException('Gemini configuration could not be loaded.', 0, $exception);
        }

        if ($output !== '' || !is_array($loaded)) {
            throw new RuntimeException('Gemini configuration must return an array without producing output.');
        }
        $config = $loaded;
    }

    $readSetting = static function (string $envKey, string $configKey) use ($config): string {
        $value = getenv($envKey);
        if (!is_string($value) || trim($value) === '') {
            $value = $config[$configKey] ?? '';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    };

    $apiKey = $readSetting('GEMINI_API_KEY', 'api_key');
    $model = $readSetting('GEMINI_MODEL', 'model');
    $diagnostics = ($config['diagnostics'] ?? false) === true;
    if ($model === '') {
        $model = 'gemini-3.8-flash';
    }

    if ($apiKey === '') {
        if (!$required) {
            return [
                'configured' => false,
                'api_key' => '',
                'model' => $model,
                'diagnostics' => $diagnostics,
            ];
        }
        throw new RuntimeException(
            'Gemini is not configured. Set GEMINI_API_KEY in Apache/PHP environment variables (or config/gemini.php) and restart Apache.'
        );
    }

    if (!preg_match('/^[A-Za-z0-9._-]{1,80}$/', $model)) {
        throw new RuntimeException('GEMINI_MODEL contains unsupported characters.');
    }

    return [
        'configured' => true,
        'api_key' => $apiKey,
        'model' => $model,
        'diagnostics' => $diagnostics,
    ];
}

/**
 * Execute a Gemini generateContent request with bounded retries for transient errors.
 */
function callGeminiGenerateContent(array $requestPayload, int $timeoutSeconds = 60): array
{
    $config = getGeminiConfig(true);

    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for AI features.');
    }

    try {
        $requestBody = json_encode($requestPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } catch (JsonException $exception) {
        throw new RuntimeException('Unable to prepare the Gemini request.', 0, $exception);
    }

    $url = 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($config['model']) . ':generateContent';
    $maxAttempts = 3;
    $retryableStatuses = [408, 429, 500, 502, 503, 504];
    $deadline = microtime(true) + max(15, $timeoutSeconds);
    $responseBody = false;
    $curlError = '';
    $httpStatus = 0;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $remainingSeconds = $deadline - microtime(true);
        if ($remainingSeconds <= 0) {
            break;
        }

        $attemptTimeout = max(1, (int) ceil($remainingSeconds));
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException('Unable to initialize the Gemini request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $requestBody,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $config['api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(10, $attemptTimeout),
            CURLOPT_TIMEOUT => $attemptTimeout,
        ]);

        $responseBody = curl_exec($handle);
        $curlError = curl_error($handle);
        $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);

        if ($responseBody === false
            || !in_array($httpStatus, $retryableStatuses, true)
            || $attempt === $maxAttempts) {
            break;
        }

        error_log('Gemini returned transient HTTP ' . $httpStatus . '; retry attempt ' . ($attempt + 1) . '.');
        $delayMicroseconds = (500000 * (2 ** ($attempt - 1))) + random_int(0, 250000);
        if (microtime(true) + ($delayMicroseconds / 1000000) >= $deadline) {
            break;
        }
        usleep($delayMicroseconds);
    }

    if ($responseBody === false) {
        error_log('Gemini request failed: ' . $curlError);
        throw new RuntimeException(
            'Gemini could not be reached via cURL: '
            . ($curlError !== '' ? $curlError : 'unknown transport error')
        );
    }

    try {
        $response = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        error_log('Gemini returned an invalid response (HTTP ' . $httpStatus . ').');
        throw new RuntimeException('Gemini returned an unreadable response. Please try again.', 0, $exception);
    }

    if ($httpStatus < 200 || $httpStatus >= 300) {
        $providerMessage = $response['error']['message'] ?? '';
        if (is_string($providerMessage) && stripos($providerMessage, 'API key') !== false) {
            error_log('Gemini rejected the configured API key (HTTP ' . $httpStatus . ').');
            throw new RuntimeException('Gemini rejected the API key. Check GEMINI_API_KEY in the Apache/PHP environment.');
        }
        error_log('Gemini request returned HTTP ' . $httpStatus . ': ' . (is_string($providerMessage) ? $providerMessage : ''));
        if ($httpStatus === 404) {
            throw new RuntimeException(
                'Gemini model "' . $config['model'] . '" was not found or is unavailable for this API key. '
                . 'Set GEMINI_MODEL to a currently supported model, such as gemini-3.8-flash.'
            );
        }
        if ($httpStatus === 429) {
            throw new RuntimeException('Gemini quota or rate limit reached. Check the Google AI quota and try again later.');
        }
        if ($httpStatus === 503) {
            throw new RuntimeException('Gemini is temporarily unavailable after retrying. Please try again shortly.');
        }
        throw new RuntimeException('Gemini returned HTTP ' . $httpStatus . '.');
    }

    return $response;
}
