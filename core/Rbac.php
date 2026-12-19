<?php
declare(strict_types=1);

/**
 * Wave 4 — Granular Admin RBAC Matrix (none / own / all)
 */

function rbac_resources(): array
{
    return ['users', 'invoices', 'payments', 'panels', 'shop', 'bot_control', 'operations', 'security', 'backup', 'settings'];
}

function rbac_scope(PDO $pdo, string $username, string $resource): string
{
    if ($username === '') {
        return 'none';
    }
    try {
        $stmt = $pdo->prepare("SELECT scope FROM admin_permissions WHERE username = ? AND resource = ? LIMIT 1");
        $stmt->execute([$username, $resource]);
        $sc = $stmt->fetchColumn();
        if (is_string($sc) && in_array($sc, ['none', 'own', 'all'], true)) {
            return $sc;
        }
        $aStmt = $pdo->prepare("SELECT rule FROM admin WHERE username = ? LIMIT 1");
        $aStmt->execute([$username]);
        $rule = (string) ($aStmt->fetchColumn() ?: '');
        if ($rule === 'administrator') {
            return 'all';
        }
        if ($rule === 'support' && in_array($resource, ['users', 'invoices', 'operations'], true)) {
            return 'own';
        }
    } catch (Throwable $e) {
        return 'all';
    }
    return 'none';
}

function rbac_can(PDO $pdo, string $username, string $resource, string $minScope = 'own'): bool
{
    $rank = ['none' => 0, 'own' => 1, 'all' => 2];
    $have = $rank[rbac_scope($pdo, $username, $resource)] ?? 0;
    $need = $rank[$minScope] ?? 1;
    return $have >= $need;
}

function rbac_set(PDO $pdo, string $username, string $resource, string $scope): void
{
    if (!in_array($resource, rbac_resources(), true) || !in_array($scope, ['none', 'own', 'all'], true)) {
        return;
    }
    $pdo->prepare("
        INSERT INTO admin_permissions (username, resource, scope)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE scope = VALUES(scope)
    ")->execute([$username, $resource, $scope]);
}
