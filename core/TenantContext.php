<?php
declare(strict_types=1);

/**
 * Wave 5 — White-Label Multi-Tenant Context Resolver
 * Resolves custom reseller domain (Host header) or webhook ?tenant=<slug> cleanly
 * with encrypted bot token storage (AES-256-GCM via CloudBackup.php).
 */

function tenant_resolve(PDO $pdo, ?string $host = null, ?string $slug = null): ?array
{
    $slug = strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($slug ?? $_GET['tenant'] ?? '')));
    $host = strtolower(preg_replace('/:\d+$/', '', trim((string) ($host ?? $_SERVER['HTTP_HOST'] ?? ''))));

    try {
        if ($slug !== '') {
            $stmt = $pdo->prepare("SELECT * FROM tenants WHERE slug = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$slug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        }
        if ($host !== '') {
            $stmt = $pdo->prepare("SELECT * FROM tenants WHERE custom_domain = ? AND is_active = 1 LIMIT 1");
            $stmt->execute([$host]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        }
    } catch (Throwable $e) {
    }
    return null;
}

function tenant_encrypt_token(string $rawToken, string $masterSecret): string
{
    require_once __DIR__ . '/CloudBackup.php';
    return base64_encode(cloud_encrypt_blob($rawToken, $masterSecret));
}

function tenant_decrypt_token(string $encToken, string $masterSecret): ?string
{
    require_once __DIR__ . '/CloudBackup.php';
    $bin = base64_decode($encToken, true);
    if ($bin === false) {
        return null;
    }
    return cloud_decrypt_blob($bin, $masterSecret);
}
