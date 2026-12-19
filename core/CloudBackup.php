<?php
declare(strict_types=1);

/**
 * Wave 4 — Encrypted Cloud Backups (AES-256-GCM + S3/R2 SigV4 + Selective Export)
 * Zero external SDK dependencies — pure PHP 8.5 OpenSSL + cURL SigV4.
 */

function cloud_encrypt_blob(string $plaintext, string $passphrase): string
{
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $passphrase, $salt, 60000, 32, true);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('AES-256-GCM encryption failed');
    }
    return "MBK1" . $salt . $iv . $tag . $cipher;
}

function cloud_decrypt_blob(string $blob, string $passphrase): ?string
{
    if (strlen($blob) < 48 || substr($blob, 0, 4) !== 'MBK1') {
        return null;
    }
    $salt = substr($blob, 4, 16);
    $iv = substr($blob, 20, 12);
    $tag = substr($blob, 32, 16);
    $cipher = substr($blob, 48);
    $key = hash_pbkdf2('sha256', $passphrase, $salt, 60000, 32, true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

function cloud_table_groups(): array
{
    return [
        'users'   => ['user', 'admin', 'admin_permissions', 'affiliates'],
        'vpn'     => ['marzban_panel', 'product', 'category', 'invoice'],
        'shop'    => ['shop_categories', 'shop_products', 'shop_stock_items', 'shop_orders', 'shop_coupons', 'shop_vouchers', 'shop_api_keys', 'shop_suppliers'],
        'finance' => ['payment_report', 'discount', 'discountsell', 'card_number', 'fx_rate_locks'],
        'config'  => ['config', 'channels', 'help', 'departman', 'ad_campaigns', 'support_macros'],
    ];
}

function cloud_selective_export_json(PDO $pdo, array $groupKeys): string
{
    $groups = cloud_table_groups();
    $tables = [];
    foreach ($groupKeys as $gk) {
        if (isset($groups[$gk])) {
            $tables = array_merge($tables, $groups[$gk]);
        }
    }
    $tables = array_values(array_unique($tables));
    $dump = ['version' => 1, 'exported_at' => gmdate('c'), 'groups' => $groupKeys, 'tables' => []];
    foreach ($tables as $t) {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $t)) {
            continue;
        }
        try {
            $dump['tables'][$t] = $pdo->query("SELECT * FROM `{$t}` LIMIT 50000")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
        }
    }
    return gzencode(json_encode($dump, JSON_UNESCAPED_UNICODE), 6) ?: '{}';
}

/**
 * Pure PHP AWS SigV4 PUT Object (compatible with Cloudflare R2, AWS S3, MinIO, Backblaze B2).
 */
function cloud_s3_put_object(string $endpoint, string $bucket, string $objectKey, string $body, string $accessKey, string $secretKey, string $region = 'auto'): array
{
    $endpoint = rtrim($endpoint, '/');
    $parsed = parse_url($endpoint);
    if (!$parsed || empty($parsed['host'])) {
        return ['ok' => false, 'error' => 'invalid_endpoint'];
    }
    $host = $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
    $canonicalUri = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($objectKey, '/'))));
    $url = $endpoint . $canonicalUri;

    $amzDate = gmdate('Ymd\THis\Z');
    $dateStamp = gmdate('Ymd');
    $payloadHash = hash('sha256', $body);

    $canonicalHeaders = "host:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
    $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "PUT\n{$canonicalUri}\n\n{$canonicalHeaders}\n{$signedHeaders}\n{$payloadHash}";
    $credentialScope = "{$dateStamp}/{$region}/s3/aws4_request";
    $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$credentialScope}\n" . hash('sha256', $canonicalRequest);

    $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $kSigning);

    $authHeader = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'PUT',
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            "Host: {$host}",
            "x-amz-date: {$amzDate}",
            "x-amz-content-sha256: {$payloadHash}",
            "Authorization: {$authHeader}",
            'Content-Type: application/octet-stream',
        ],
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    return ($code >= 200 && $code < 300)
        ? ['ok' => true, 'http' => $code]
        : ['ok' => false, 'http' => $code, 'error' => $err ?: mb_substr((string) $res, 0, 180)];
}
