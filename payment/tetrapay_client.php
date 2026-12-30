<?php

if (!function_exists('getTetraPayBaseUrl')) {
function getTetraPayBaseUrl(): string
{
    $sandbox = trim((string) getPaySettingValue('tetrapay_sandbox', '0'));
    if ($sandbox === '1' || strtolower($sandbox) === 'true' || strtolower($sandbox) === 'on') {
        return 'https://api.sandbox.tetra98.com/api/v1';
    }
    return 'https://api.tetra98.com/api/v1';
}

function tetraPayRequest(string $method, string $path, ?array $body = null): array
{
    $apiKey = trim((string) getPaySettingValue('tetrapay_api_key', ''));
    if ($apiKey === '' || $apiKey === '0') {
        return ['status' => 0, 'error' => 'tetrapay_api_key not configured'];
    }

    $url = rtrim(getTetraPayBaseUrl(), '/') . $path;
    $ch = curl_init($url);
    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Accept: application/json',
    ];

    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
    ];

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }

    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($raw === false || $err !== '') {
        return ['status' => 0, 'error' => $err !== '' ? $err : 'curl_exec_failed'];
    }

    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return [
            'status' => $httpCode,
            'error' => 'Invalid JSON from TetraPay (HTTP ' . $httpCode . ')',
            'raw' => $raw,
        ];
    }

    if ($httpCode >= 400) {
        $errMsg = $decoded['error']['message'] ?? $decoded['error']['code'] ?? ('HTTP ' . $httpCode);
        return [
            'status' => $httpCode,
            'error' => $errMsg,
            'error_code' => $decoded['error']['code'] ?? null,
            'data' => $decoded,
        ];
    }

    return [
        'status' => $httpCode,
        'data' => $decoded,
    ];
}

function createPayTetraPay($priceToman, string $order_id, string $description = '', ?string $customerPhone = null): array
{
    global $domainhosts, $usernamebot;

    $amountRials = (string) ((int) $priceToman * 10);
    $customCb = trim((string) getPaySettingValue('tetrapay_callback_url', ''));
    $callbackUrl = $customCb !== '' && $customCb !== '0'
        ? $customCb
        : ('https://' . $domainhosts . '/payment/tetrapay.php?order=' . rawurlencode($order_id));

    $payload = [
        'amount' => $amountRials,
        'order_id' => $order_id,
        'callback_url' => $callbackUrl,
    ];

    if ($description !== '') {
        $payload['description'] = mb_substr($description, 0, 255);
    }
    if ($customerPhone !== null) {
        $phoneDigits = preg_replace('/\D+/', '', trim($customerPhone));
        if (preg_match('/^(?:98|0)?(9\d{9})$/', (string) $phoneDigits, $pm)) {
            $payload['customer_phone'] = '0' . $pm[1];
        }
    }

    $webhookSecret = trim((string) getPaySettingValue('tetrapay_webhook_secret', ''));
    if ($webhookSecret !== '' && $webhookSecret !== '0') {
        $payload['webhook_url'] = 'https://' . $domainhosts . '/payment/tetrapay_webhook.php';
    }

    $res = tetraPayRequest('POST', '/payments', $payload);
    // If merchant domain is registered as Telegram bot URL on TetraPay, retry with https://t.me/<bot>
    if (!empty($res['error']) && (($res['error_code'] ?? '') === 'INVALID_CALLBACK') && !empty($usernamebot)) {
        $botHandle = ltrim(trim((string) $usernamebot), '@');
        if ($botHandle !== '') {
            $payload['callback_url'] = 'https://t.me/' . $botHandle . '?start=tp_' . rawurlencode($order_id);
            $res = tetraPayRequest('POST', '/payments', $payload);
        }
    }
    if (!empty($res['error'])) {
        $errObj = $res['data']['error'] ?? [];
        return [
            'error' => $res['error'],
            'error_code' => $res['error_code'] ?? null,
            'min_toman' => isset($errObj['min']) && is_numeric($errObj['min']) ? (int) ceil(((int) $errObj['min']) / 10) : null,
            'max_toman' => isset($errObj['max']) && is_numeric($errObj['max']) ? (int) floor(((int) $errObj['max']) / 10) : null,
        ];
    }

    $data = $res['data'] ?? [];
    if (empty($data['payment_url']) || empty($data['token'])) {
        return ['error' => 'Missing payment_url or token in TetraPay response'];
    }

    return [
        'token' => (string) $data['token'],
        'pay_url' => (string) $data['payment_url'],
        'bot_pay_url' => (string) ($data['bot_payment_url'] ?? ''),
        'amount' => (string) ($data['amount'] ?? $amountRials),
        'payable_amount' => (string) ($data['payable_amount'] ?? $amountRials),
        'expires_at' => (string) ($data['expires_at'] ?? ''),
    ];
}

function verifyPayTetraPay(string $token): array
{
    return tetraPayRequest('POST', '/payments/' . rawurlencode($token) . '/verify');
}

function inquiryPayTetraPay(string $token): array
{
    return tetraPayRequest('GET', '/payments/' . rawurlencode($token));
}

function verifyTetraPayWebhookSignature(string $rawBody, string $sigHeader, string $secret, int $toleranceSeconds = 300): bool
{
    if ($rawBody === '' || $sigHeader === '' || $secret === '') {
        return false;
    }

    $parts = [];
    foreach (explode(',', $sigHeader) as $segment) {
        $kv = explode('=', trim($segment), 2);
        if (count($kv) === 2) {
            $parts[trim($kv[0])] = trim($kv[1]);
        }
    }

    $timestamp = $parts['t'] ?? '';
    $v1 = $parts['v1'] ?? '';
    if ($timestamp === '' || !ctype_digit($timestamp) || $v1 === '') {
        return false;
    }

    if (abs(time() - (int) $timestamp) > $toleranceSeconds) {
        return false;
    }

    $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    return hash_equals($expected, strtolower($v1));
}
}
