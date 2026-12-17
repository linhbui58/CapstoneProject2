<?php

function getPayOsConfig(bool $required = true): array
{
    $configPath = dirname(__DIR__) . '/config/payos.php';
    $config = [];
    if (is_file($configPath)) {
        ob_start();
        try {
            $loadedConfig = require $configPath;
            $configOutput = ob_get_clean();
        } catch (Throwable $exception) {
            ob_end_clean();
            throw new RuntimeException('payOS configuration could not be loaded.', 0, $exception);
        }

        if ($configOutput !== '' || !is_array($loadedConfig)) {
            throw new RuntimeException('payOS configuration must return an array without producing output.');
        }
        $config = $loadedConfig;
    }

    $readSetting = static function (string $environmentKey, string $configKey) use ($config): string {
        $value = getenv($environmentKey);
        if (!is_string($value) || trim($value) === '') {
            $value = $config[$configKey] ?? '';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    };

    $clientId = $readSetting('PAYOS_CLIENT_ID', 'client_id');
    $apiKey = $readSetting('PAYOS_API_KEY', 'api_key');
    $checksumKey = $readSetting('PAYOS_CHECKSUM_KEY', 'checksum_key');

    if ($clientId === '' && $apiKey === '' && $checksumKey === '' && !$required) {
        return [];
    }
    if ($clientId === '' || $apiKey === '' || $checksumKey === '') {
        throw new RuntimeException('payOS configuration requires client_id, api_key, and checksum_key.');
    }

    return [
        'client_id' => $clientId,
        'api_key' => $apiKey,
        'checksum_key' => $checksumKey,
    ];
}

function createPayOsPaymentLink(array $config, int $orderCode, int $amount, string $returnUrl, string $cancelUrl): string
{
    $description = 'DONATE';
    $signatureData = sprintf(
        'amount=%d&cancelUrl=%s&description=%s&orderCode=%d&returnUrl=%s',
        $amount,
        $cancelUrl,
        $description,
        $orderCode,
        $returnUrl
    );
    $body = [
        'orderCode' => $orderCode,
        'amount' => $amount,
        'description' => $description,
        'returnUrl' => $returnUrl,
        'cancelUrl' => $cancelUrl,
        'signature' => hash_hmac('sha256', $signatureData, $config['checksum_key']),
    ];
    $response = callPayOsApi($config, 'POST', '/v2/payment-requests', $body);
    $checkoutUrl = $response['data']['checkoutUrl'] ?? null;
    if (!is_string($checkoutUrl) || filter_var($checkoutUrl, FILTER_VALIDATE_URL) === false
        || parse_url($checkoutUrl, PHP_URL_SCHEME) !== 'https') {
        throw new RuntimeException('payOS did not return a valid secure checkout URL.');
    }

    return $checkoutUrl;
}

function getPayOsPaymentRequest(array $config, int $orderCode): array
{
    return callPayOsApi($config, 'GET', '/v2/payment-requests/' . $orderCode, null, 8);
}

function recordPayOsPayment(
    mysqli $db,
    int $donationId,
    float $paidAmount,
    string $transactionDate,
    string $referenceCode,
    string $bankName
): bool {
    if ($donationId < 1 || !is_finite($paidAmount) || $paidAmount <= 0) {
        return false;
    }

    if (!$db->begin_transaction()) {
        throw new RuntimeException('Unable to start PayOS payment recording: ' . $db->error);
    }

    try {
        $donation = $db->prepare(
            "SELECT donor_id, amount, status, channel, payment_provider
             FROM donations
             WHERE id = ?
             LIMIT 1 FOR UPDATE"
        );
        if (!$donation) {
            throw new RuntimeException('Unable to prepare PayOS donation lookup: ' . $db->error);
        }
        if (!$donation->bind_param('i', $donationId) || !$donation->execute()) {
            throw new RuntimeException('Unable to look up PayOS donation: ' . $donation->error);
        }
        $donation->bind_result($donorId, $donationAmount, $donationStatus, $channel, $paymentProvider);
        $found = $donation->fetch();
        $donation->close();

        if (!$found || $channel !== 'bank_transfer' || $paymentProvider !== 'payos'
            || number_format((float) $donationAmount, 2, '.', '') !== number_format($paidAmount, 2, '.', '')) {
            $db->rollback();
            return false;
        }

        $existing = $db->prepare('SELECT id FROM transactions WHERE donation_id = ? LIMIT 1 FOR UPDATE');
        if (!$existing) {
            throw new RuntimeException('Unable to prepare existing PayOS transaction check: ' . $db->error);
        }
        if (!$existing->bind_param('i', $donationId) || !$existing->execute()) {
            throw new RuntimeException('Unable to check existing PayOS transaction: ' . $existing->error);
        }
        $existing->store_result();
        $alreadyRecorded = $existing->num_rows > 0;
        $existing->close();
        if ($alreadyRecorded) {
            if (!$db->commit()) {
                throw new RuntimeException('Unable to commit existing PayOS transaction check: ' . $db->error);
            }
            return true;
        }
        if ($donationStatus !== 'pending') {
            $db->rollback();
            return false;
        }

        $referenceCode = trim($referenceCode);
        if ($referenceCode === '') {
            $referenceCode = 'PAYOS-' . $donationId;
        }
        $referenceCode = substr($referenceCode, 0, 100);
        $bankName = trim($bankName) !== '' ? substr(trim($bankName), 0, 100) : 'PayOS bank transfer';
        $transaction = $db->prepare(
            "INSERT INTO transactions
                (donation_id, reference_code, bank_name, transaction_date, amount_transferred, verification_status)
             VALUES (?, ?, ?, ?, ?, 'pending_verification')"
        );
        if (!$transaction) {
            throw new RuntimeException('Unable to prepare PayOS transaction insert: ' . $db->error);
        }
        if (!$transaction->bind_param('isssd', $donationId, $referenceCode, $bankName, $transactionDate, $paidAmount)
            || !$transaction->execute()) {
            throw new RuntimeException('Unable to save PayOS transaction: ' . $transaction->error);
        }
        $transactionId = (int) $db->insert_id;
        $transaction->close();

        $historyNotes = sprintf(
            'payOS confirmed receipt of %s VND. Finance staff verification is still required.',
            number_format($paidAmount, 0, '.', ',')
        );
        $history = $db->prepare(
            "INSERT INTO verification_history (transaction_id, action, performed_by, old_status, new_status, notes)
             VALUES (?, 'submitted', ?, NULL, 'pending_verification', ?)"
        );
        if (!$history) {
            throw new RuntimeException('Unable to prepare PayOS verification history: ' . $db->error);
        }
        if (!$history->bind_param('iis', $transactionId, $donorId, $historyNotes) || !$history->execute()) {
            throw new RuntimeException('Unable to save PayOS verification history: ' . $history->error);
        }
        $history->close();

        $notificationTitle = 'Payment received';
        $notificationMessage = 'payOS confirmed receipt of ' . number_format($paidAmount, 0, '.', ',')
            . ' VND. Your donation is awaiting Finance Staff verification.';
        $notificationType = 'system';
        $notification = $db->prepare(
            'INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)'
        );
        if (!$notification) {
            throw new RuntimeException('Unable to prepare PayOS payment notification: ' . $db->error);
        }
        if (!$notification->bind_param('isss', $donorId, $notificationTitle, $notificationMessage, $notificationType)
            || !$notification->execute()) {
            throw new RuntimeException('Unable to save PayOS payment notification: ' . $notification->error);
        }
        $notification->close();

        if (!$db->commit()) {
            throw new RuntimeException('Unable to commit PayOS payment: ' . $db->error);
        }
        return true;
    } catch (Throwable $exception) {
        $db->rollback();
        throw $exception;
    }
}

function callPayOsApi(array $config, string $method, string $path, ?array $body = null, int $timeoutSeconds = 20): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required to connect to payOS.');
    }

    $curl = curl_init('https://api-merchant.payos.vn' . $path);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the payOS API request.');
    }

    $headers = [
        'x-client-id: ' . $config['client_id'],
        'x-api-key: ' . $config['api_key'],
        'Accept: application/json',
    ];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method,
    ];
    if ($body !== null) {
        $encodedBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encodedBody)) {
            curl_close($curl);
            throw new RuntimeException('Unable to encode the payOS API request.');
        }
        $options[CURLOPT_POSTFIELDS] = $encodedBody;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        throw new RuntimeException('Unable to configure the payOS API request.');
    }

    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if (!is_string($responseBody)) {
        throw new RuntimeException('payOS API request failed: ' . $curlError);
    }
    $response = json_decode($responseBody, true);
    if (!is_array($response)) {
        throw new RuntimeException('payOS returned an invalid response (HTTP ' . $httpStatus . ').');
    }
    if ($httpStatus < 200 || $httpStatus >= 300 || ($response['code'] ?? null) !== '00') {
        $description = is_string($response['desc'] ?? null) ? $response['desc'] : 'Unknown API error';
        throw new RuntimeException('payOS API request failed (HTTP ' . $httpStatus . '): ' . $description);
    }

    return $response;
}
