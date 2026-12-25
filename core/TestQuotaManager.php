<?php
declare(strict_types=1);

/**
 * Per-Panel & Per-Category Test Account Quota Manager + Single-Location 250MB/24h Test Helper
 */

function test_quota_get_config(): array
{
    $raw = function_exists('config_get') ? (string) config_get('setting', 'test_limits_json', '') : '';
    $cfg = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($cfg)) {
        $cfg = [];
    }
    $defGlobal = function_exists('config_get') ? max(0, (int) config_get('setting', 'limit_usertest_all', '3')) : 3;
    return [
        'global_max'      => isset($cfg['global_max']) ? max(0, (int) $cfg['global_max']) : $defGlobal,
        'singleloc_mb'    => isset($cfg['singleloc_mb']) ? max(50, (int) $cfg['singleloc_mb']) : 250,
        'singleloc_hours' => isset($cfg['singleloc_hours']) ? max(1, (int) $cfg['singleloc_hours']) : 24,
        'panels'          => isset($cfg['panels']) && is_array($cfg['panels']) ? $cfg['panels'] : [],
        'categories'      => isset($cfg['categories']) && is_array($cfg['categories']) ? $cfg['categories'] : [],
    ];
}

function test_quota_save_config(array $cfg): void
{
    if (!function_exists('config_set')) {
        return;
    }
    config_set('setting', 'test_limits_json', json_encode($cfg, JSON_UNESCAPED_UNICODE));
    if (isset($cfg['global_max'])) {
        config_set('setting', 'limit_usertest_all', (string) max(0, (int) $cfg['global_max']));
    }
}

function test_quota_singleloc_parent(PDO $pdo): ?array
{
    try {
        $st = $pdo->query("SELECT * FROM category WHERE remark LIKE '%تک لوکیشن%' OR remark LIKE '%تک‌لوکیشن%' ORDER BY id ASC LIMIT 1");
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        return null;
    }
}

function test_quota_singleloc_countries(PDO $pdo): array
{
    $parent = test_quota_singleloc_parent($pdo);
    if (!$parent) {
        return [];
    }
    try {
        $st = $pdo->prepare("
            SELECT c.id, c.remark, c.parent_id, c.sales_status,
                   (SELECT p.code_product FROM product p WHERE p.category = c.remark AND p.status_product != 'disable' ORDER BY p.is_custom_volume ASC, p.id ASC LIMIT 1) AS sample_code,
                   (SELECT p.Location FROM product p WHERE p.category = c.remark AND p.status_product != 'disable' ORDER BY p.is_custom_volume ASC, p.id ASC LIMIT 1) AS panel_name
            FROM category c
            WHERE c.parent_id = ?
            ORDER BY c.display_order ASC, c.id ASC
        ");
        $st->execute([(int) $parent['id']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!empty($r['sample_code']) && !empty($r['panel_name'])) {
                $out[] = $r;
            }
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Check if a user is allowed to claim a test account for a panel or specific category.
 * Admins bypass all limits.
 */
function test_quota_check_user(PDO $pdo, string $userId, string $panelName, string $panelCode, ?array $catRow = null): array
{
    $cfg = test_quota_get_config();

    // 1. Global cap (0 = unlimited global, rely on per-panel/per-cat)
    $gMax = (int) $cfg['global_max'];
    if ($gMax > 0) {
        $stG = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND CAST(price_product AS UNSIGNED) = 0 AND Status != 'Unsuccessful'");
        $stG->execute([$userId]);
        $usedG = (int) $stG->fetchColumn();
        if ($usedG >= $gMax) {
            return ['allowed' => false, 'scope' => 'global', 'used' => $usedG, 'limit' => $gMax];
        }
    }

    // 2. Category / Single-location cap
    if (is_array($catRow) && !empty($catRow['id'])) {
        $cid = (string) ((int) $catRow['id']);
        $catRemark = (string) ($catRow['remark'] ?? '');
        $catLim = array_key_exists($cid, $cfg['categories']) ? (int) $cfg['categories'][$cid] : 1;
        if ($catLim === 0) {
            return ['allowed' => false, 'scope' => 'category_disabled', 'used' => 0, 'limit' => 0];
        }
        if ($catLim > 0 && $catRemark !== '') {
            $stC = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND CAST(price_product AS UNSIGNED) = 0 AND Status != 'Unsuccessful' AND name_product LIKE ?");
            $stC->execute([$userId, '%' . $catRemark . '%']);
            $usedC = (int) $stC->fetchColumn();
            if ($usedC >= $catLim) {
                return ['allowed' => false, 'scope' => 'category', 'used' => $usedC, 'limit' => $catLim];
            }
        }
        // Check parent category aggregate cap (e.g. total single-location tests across all countries)
        $pid = (int) ($catRow['parent_id'] ?? 0);
        if ($pid > 0 && array_key_exists((string) $pid, $cfg['categories'])) {
            $pLim = (int) $cfg['categories'][(string) $pid];
            if ($pLim === 0) {
                return ['allowed' => false, 'scope' => 'category_disabled', 'used' => 0, 'limit' => 0];
            }
            if ($pLim > 0) {
                $stP = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND CAST(price_product AS UNSIGNED) = 0 AND Status != 'Unsuccessful' AND name_product LIKE ?");
                $stP->execute([$userId, '%تک‌لوکیشن%']);
                $usedP = (int) $stP->fetchColumn();
                if ($usedP >= $pLim) {
                    return ['allowed' => false, 'scope' => 'parent_category', 'used' => $usedP, 'limit' => $pLim];
                }
            }
        }
        return ['allowed' => true, 'scope' => 'ok', 'used' => 0, 'limit' => $catLim];
    }

    // 3. Per-panel cap (for standard panel test accounts)
    if ($panelCode !== '') {
        $pLim = array_key_exists($panelCode, $cfg['panels']) ? (int) $cfg['panels'][$panelCode] : 1;
        if ($pLim === 0) {
            return ['allowed' => false, 'scope' => 'panel_disabled', 'used' => 0, 'limit' => 0];
        }
        if ($pLim > 0) {
            $stPn = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE id_user = ? AND CAST(price_product AS UNSIGNED) = 0 AND Status != 'Unsuccessful' AND Service_location = ? AND name_product NOT LIKE '%تک‌لوکیشن%'");
            $stPn->execute([$userId, $panelName]);
            $usedPn = (int) $stPn->fetchColumn();
            if ($usedPn >= $pLim) {
                return ['allowed' => false, 'scope' => 'panel', 'used' => $usedPn, 'limit' => $pLim];
            }
        }
    }

    return ['allowed' => true, 'scope' => 'ok', 'used' => 0, 'limit' => 1];
}
