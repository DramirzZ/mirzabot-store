<?php
declare(strict_types=1);

/**
 * Feature 9 — Family / Shared Subscription Pool with Per-Member Volume Quotas
 * Allows a user with a large volume plan (e.g. >= 50 GB) to split up to 5 separate
 * member links with individual GB limits, independent UUIDs, and controlled DeviceGuard exemption.
 */

function family_pool_ensure_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $mig = __DIR__ . '/../db/migrations/036_creative_customer_features.php';
    if (is_file($mig)) {
        $fn = require $mig;
        if (is_callable($fn)) {
            try {
                $fn($pdo);
            } catch (Throwable $e) {
            }
        }
    }
    $done = true;
}

function family_pool_min_gb(): float
{
    $raw = function_exists('config_get') ? config_get('setting', 'family_pool_min_gb', '50') : '50';
    return max(10.0, (float) $raw);
}

function family_pool_max_members(): int
{
    $raw = function_exists('config_get') ? config_get('setting', 'family_pool_max_members', '5') : '5';
    return max(2, min(15, (int) $raw));
}

function family_pool_get_or_create(PDO $pdo, array $invoice): array
{
    family_pool_ensure_schema($pdo);
    $invId = (string) ($invoice['id_invoice'] ?? '');
    $ownerId = (string) ($invoice['id_user'] ?? '');
    $loc = (string) ($invoice['Service_location'] ?? '');
    $totalGb = (float) ($invoice['Volume'] ?? 0);

    if ($invId === '' || $ownerId === '') {
        return ['ok' => false, 'error' => 'invalid_invoice'];
    }
    if ($totalGb < family_pool_min_gb()) {
        return ['ok' => false, 'error' => 'volume_too_small', 'min_gb' => family_pool_min_gb()];
    }

    $maxM = family_pool_max_members();
    $stmt = $pdo->prepare("SELECT * FROM family_pools WHERE root_invoice_id = ? LIMIT 1");
    $stmt->execute([$invId]);
    $pool = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pool) {
        $pdo->prepare("
            INSERT INTO family_pools (owner_user_id, root_invoice_id, panel_location, total_gb, max_members, status, created_at)
            VALUES (?, ?, ?, ?, ?, 'active', ?)
        ")->execute([$ownerId, $invId, $loc, $totalGb, $maxM, time()]);
        $stmt->execute([$invId]);
        $pool = $stmt->fetch(PDO::FETCH_ASSOC);
    } else {
        $pool['max_members'] = $maxM;
    }
    return ['ok' => true, 'pool' => $pool];
}

function family_pool_list_members(PDO $pdo, int $poolId): array
{
    $stmt = $pdo->prepare("SELECT * FROM family_pool_members WHERE pool_id = ? AND status = 'active' ORDER BY id ASC");
    $stmt->execute([$poolId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function family_pool_allocated_gb(PDO $pdo, int $poolId): float
{
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(quota_gb), 0) FROM family_pool_members WHERE pool_id = ? AND status = 'active'");
    $stmt->execute([$poolId]);
    return round((float) $stmt->fetchColumn(), 2);
}

/**
 * Add a family member sub-account, carving $quotaGb out of the root service's remaining pool.
 *
 * @param callable(string $panelLoc, string $memberUsername, float $quotaGb, int $expireTs): array{ok:bool,sub_url?:string,error?:string} $createMemberFn
 * @param callable(string $panelLoc, string $rootUsername, float $deltaGb): array{ok:bool,error?:string} $adjustRootFn
 */
function family_pool_add_member(
    PDO $pdo,
    array $invoice,
    string $label,
    float $quotaGb,
    int $rootExpireTs,
    callable $createMemberFn,
    callable $adjustRootFn
): array {
    $res = family_pool_get_or_create($pdo, $invoice);
    if (empty($res['ok'])) {
        return $res;
    }
    $pool = $res['pool'];
    $poolId = (int) $pool['id'];
    $maxMembers = max(1, (int) ($pool['max_members'] ?? 5));
    $members = family_pool_list_members($pdo, $poolId);
    if (count($members) >= $maxMembers) {
        return ['ok' => false, 'error' => 'max_members_reached', 'max_members' => $maxMembers];
    }

    $quotaGb = round(max(1.0, $quotaGb), 2);
    $allocated = family_pool_allocated_gb($pdo, $poolId);
    $poolTotal = (float) $pool['total_gb'];
    // Keep at least 5 GB on the root account
    $available = max(0.0, $poolTotal - $allocated - 5.0);
    if ($quotaGb > $available) {
        return ['ok' => false, 'error' => 'insufficient_pool_quota', 'available_gb' => round($available, 2)];
    }

    $cleanLabel = mb_substr(trim($label), 0, 40) ?: ('عضو ' . (count($members) + 1));
    $rootUser = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($invoice['username'] ?? 'fam'));
    $memberUsername = substr($rootUser, 0, 18) . '_f' . (count($members) + 1) . '_' . substr(bin2hex(random_bytes(2)), 0, 4);

    // 1. Create member sub-account on panel
    $cRes = $createMemberFn((string) $pool['panel_location'], $memberUsername, $quotaGb, $rootExpireTs);
    if (empty($cRes['ok'])) {
        return ['ok' => false, 'error' => (string) ($cRes['error'] ?? 'panel_create_failed')];
    }

    // 2. Deduct quotaGb from root service's panel data_limit so total pool stays honest
    $adj = $adjustRootFn((string) $pool['panel_location'], (string) $invoice['username'], -$quotaGb);
    if (empty($adj['ok'])) {
        return ['ok' => false, 'error' => (string) ($adj['error'] ?? 'root_adjust_failed')];
    }

    $subUrl = (string) ($cRes['sub_url'] ?? '');
    $pdo->prepare("
        INSERT INTO family_pool_members (pool_id, label, member_username, quota_gb, sub_url, status, created_at)
        VALUES (?, ?, ?, ?, ?, 'active', ?)
    ")->execute([$poolId, $cleanLabel, $memberUsername, $quotaGb, $subUrl, time()]);

    return [
        'ok'              => true,
        'member_username' => $memberUsername,
        'label'           => $cleanLabel,
        'quota_gb'        => $quotaGb,
        'sub_url'         => $subUrl,
    ];
}

/**
 * Revoke a family member sub-account.
 *
 * @param callable(string $panelLoc, string $memberUsername): array{ok:bool,error?:string} $removeMemberFn
 */
function family_pool_revoke_member(PDO $pdo, int $memberId, string $ownerUserId, callable $removeMemberFn): array
{
    family_pool_ensure_schema($pdo);
    $stmt = $pdo->prepare("
        SELECT m.*, p.owner_user_id, p.panel_location
        FROM family_pool_members m
        INNER JOIN family_pools p ON p.id = m.pool_id
        WHERE m.id = ? AND m.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([$memberId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || (string) $row['owner_user_id'] !== $ownerUserId) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $rm = $removeMemberFn((string) $row['panel_location'], (string) $row['member_username']);
    if (empty($rm['ok'])) {
        return ['ok' => false, 'error' => (string) ($rm['error'] ?? 'panel_remove_failed')];
    }

    $pdo->prepare("UPDATE family_pool_members SET status = 'revoked' WHERE id = ?")->execute([$memberId]);
    return ['ok' => true, 'member' => $row];
}

function family_pool_menu_payload(PDO $pdo, array $invoice, string $lang = 'fa'): array
{
    require_once __DIR__ . '/DelightI18n.php';
    $l = in_array(strtolower(trim($lang)), ['fa', 'en', 'ar', 'ru', 'zh'], true) ? strtolower(trim($lang)) : 'fa';
    $res = family_pool_get_or_create($pdo, $invoice);
    $invId = (string) ($invoice['id_invoice'] ?? '');

    if (empty($res['ok'])) {
        $minGb = (int) ($res['min_gb'] ?? 50);
        $txt = match ($l) {
            'fa' => "👨‍👩‍👧‍👦 <b>اشتراک خانوادگی (سهم‌بندی حجم)</b>\n\nاین قابلیت برای سرویس‌های با حجم حداقل <b>{$minGb} گیگابایت</b> فعال است.",
            'ar' => "👨‍👩‍👧‍👦 <b>الاشتراك العائلي (توزيع الحجم)</b>\n\nيتطلب باقة بحجم لا يقل عن <b>{$minGb} جيجابايت</b>.",
            'ru' => "👨‍👩‍👧‍👦 <b>Семейный пул трафика</b>\n\nДоступно для тарифов от <b>{$minGb} ГБ</b>.",
            'zh' => "👨‍👩‍👧‍👦 <b>家庭共享流量池</b>\n\n需套餐总流量不少于 <b>{$minGb} GB</b>。",
            default => "👨‍👩‍👧‍👦 <b>Family Volume Pool</b>\n\nRequires a plan of at least <b>{$minGb} GB</b>.",
        };
        return [
            'text'     => $txt,
            'keyboard' => json_encode(['inline_keyboard' => [[['text' => delight_t('btn_back', $l), 'callback_data' => 'product_' . $invId, 'style' => 'primary']]]], JSON_UNESCAPED_UNICODE),
        ];
    }

    $pool = $res['pool'];
    $poolId = (int) $pool['id'];
    $members = family_pool_list_members($pdo, $poolId);
    $allocated = family_pool_allocated_gb($pdo, $poolId);
    $total = (float) $pool['total_gb'];
    $avail = max(0.0, round($total - $allocated - 5.0, 2));
    $maxM = (int) $pool['max_members'];
    $mCnt = count($members);

    $txt = match ($l) {
        'fa' => "👨‍👩‍👧‍👦 <b>مدیریت اشتراک خانوادگی</b>\n━━━━━━━━━━━━━━━━━━\n📦 <b>کل حجم استخر:</b> {$total} گیگ\n📊 <b>تخصیص‌یافته:</b> {$allocated} گیگ\n✨ <b>قابل تخصیص جدید:</b> {$avail} گیگ\n👥 <b>اعضای فعال:</b> {$mCnt} / {$maxM}\n",
        'ar' => "👨‍👩‍👧‍👦 <b>إدارة الاشتراك العائلي</b>\n━━━━━━━━━━━━━━━━━━\n📦 <b>إجمالي الحجم:</b> {$total} GB | المخصص: {$allocated} GB | المتاح: {$avail} GB\n👥 <b>الأعضاء:</b> {$mCnt} / {$maxM}\n",
        'ru' => "👨‍👩‍👧‍👦 <b>Семейный пул трафика</b>\n━━━━━━━━━━━━━━━━━━\n📦 <b>Всего:</b> {$total} ГБ | Выделено: {$allocated} ГБ | Свободно: {$avail} ГБ\n👥 <b>Участники:</b> {$mCnt} / {$maxM}\n",
        'zh' => "👨‍👩‍👧‍👦 <b>家庭共享流量池管理</b>\n━━━━━━━━━━━━━━━━━━\n📦 <b>总流量：</b> {$total} GB | 已分配：{$allocated} GB | 可分配：{$avail} GB\n👥 <b>成员数：</b> {$mCnt} / {$maxM}\n",
        default => "👨‍👩‍👧‍👦 <b>Family Volume Pool</b>\n━━━━━━━━━━━━━━━━━━\n📦 <b>Total:</b> {$total} GB | Allocated: {$allocated} GB | Free: {$avail} GB\n👥 <b>Members:</b> {$mCnt} / {$maxM}\n",
    };

    $delPref = match ($l) { 'fa' => '🗑 حذف عضو: ', 'ar' => '🗑 حذف: ', 'ru' => '🗑 Удалить: ', 'zh' => '🗑 移除：', default => '🗑 Revoke: ' };
    $kb = [];
    if (!empty($members)) {
        $txt .= "\n";
        foreach ($members as $m) {
            $mLbl = htmlspecialchars((string) $m['label'], ENT_QUOTES, 'UTF-8');
            $mGb = (float) $m['quota_gb'];
            $mUrl = htmlspecialchars((string) ($m['sub_url'] ?? ''), ENT_QUOTES, 'UTF-8');
            $txt .= "• <b>{$mLbl}</b> ({$mGb} GB)\n";
            if ($mUrl !== '') {
                $txt .= "  <code>{$mUrl}</code>\n";
            }
            $kb[] = [['text' => $delPref . $m['label'], 'callback_data' => "fp_del_{$invId}_{$m['id']}", 'style' => 'danger']];
        }
    }

    if ($mCnt < $maxM && $avail >= 5.0) {
        $presets = array_values(array_filter([10, 20, 30, 50], static fn($g) => $g <= $avail));
        if (empty($presets)) {
            $presets = [(int) floor($avail)];
        }
        $row = [];
        foreach ($presets as $g) {
            $addLbl = match ($l) {
                'fa' => "➕ افزودن عضو ({$g} گیگ)",
                'ar' => "➕ إضافة عضو ({$g} GB)",
                'ru' => "➕ Добавить ({$g} ГБ)",
                'zh' => "➕ 添加成员（{$g} GB）",
                default => "➕ Add Member ({$g} GB)",
            };
            $row[] = ['text' => $addLbl, 'callback_data' => "fp_add_{$invId}_{$g}", 'style' => 'success'];
            if (count($row) === 2) {
                $kb[] = $row;
                $row = [];
            }
        }
        if (!empty($row)) {
            $kb[] = $row;
        }
    }

    $kb[] = [['text' => delight_t('btn_back_service', $l), 'callback_data' => 'product_' . $invId, 'style' => 'primary']];

    return [
        'text'     => $txt,
        'keyboard' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
    ];
}
