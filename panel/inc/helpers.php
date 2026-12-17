<?php

function flash(string $key, string $msg): void
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    $_SESSION["flash_{$key}"] = $msg;
}

function get_flash(string $key): ?string
{
    if (session_status() === PHP_SESSION_NONE)
        session_start();
    $msg = $_SESSION["flash_{$key}"] ?? null;
    unset($_SESSION["flash_{$key}"]);
    return $msg;
}

function trunc(string $str, int $max = 30): string
{
    return mb_strlen($str, 'UTF-8') > $max
        ? mb_substr($str, 0, $max, 'UTF-8') . '…'
        : $str;
}

function safe_date($ts, string $fmt = 'Y/m/d'): string
{
    if (!$ts)
        return '—';
    if (!is_numeric($ts))
        return htmlspecialchars((string) $ts);
    return date($fmt, (int) $ts);
}

function user_role_label(string $agent): string
{
    global $textbotlang;
    return match ($agent) {
        'n' => $textbotlang['panel']['configRoleN'],
        'n2' => $textbotlang['panel']['configRoleN2'],
        'all' => $textbotlang['panel']['configRoleAll'],
        default => $textbotlang['panel']['configRoleDefault'],
    };
}

function user_role_tag(string $agent): string
{
    return match ($agent) {
        'f' => 'tag-info',
        'n' => 'tag-info',
        'n2' => 'tag-warn',
        'all' => 'tag-ok',
        default => 'tag-plain',
    };
}

function is_test_invoice(array $inv): bool
{
    $name = trim((string) ($inv['name_product'] ?? ''));
    if ($name === '') {
        return false;
    }
    $lower = mb_strtolower($name, 'UTF-8');
    $langTest = trim((string) ($GLOBALS['textbotlang']['common']['labels']['testServiceName'] ?? ''));
    $exactNames = ['سرویس تست', 'اکانت تست', 'usertest', 'test service', 'test account', 'حساب تجريبي', 'тестовый сервис', '测试服务'];
    if ($langTest !== '') {
        $exactNames[] = mb_strtolower($langTest, 'UTF-8');
    }
    if (in_array($lower, $exactNames, true)) {
        return true;
    }
    return (int) ($inv['price_product'] ?? 0) === 0
        && (mb_stripos($name, 'تست', 0, 'UTF-8') !== false || stripos($name, 'test') !== false);
}

function test_invoice_badge(): string
{
    $label = (($GLOBALS['panelLang'] ?? 'fa') === 'fa') ? '🧪 اکانت تست' : '🧪 Test';
    return '<span class="tag tag-test" style="margin-inline-start:6px">' . $label . '</span>';
}

function test_invoice_sql_condition(): string
{
    return "(LOWER(COALESCE(name_product,'')) IN ('usertest','test service','test account')"
        . " OR COALESCE(name_product,'') IN ('سرویس تست','اکانت تست','حساب تجريبي','Тестовый сервис','测试服务')"
        . " OR (CAST(COALESCE(price_product,'0') AS UNSIGNED) = 0 AND (LOWER(COALESCE(name_product,'')) LIKE '%test%' OR COALESCE(name_product,'') LIKE '%تست%')))";
}
