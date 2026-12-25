<?php

function menuStylesLoad(bool $fresh = false): array
{
    static $cache = null;
    if ($fresh) {
        $cache = null;
    }
    if ($cache !== null) {
        return $cache;
    }
    $raw = function_exists('config_get') ? config_get('setting', 'menu_button_styles') : null;
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $cache = is_array($decoded) ? $decoded : [];
    return $cache;
}

function menuStylesSave(array $styles): void
{
    if (function_exists('config_set')) {
        config_set('setting', 'menu_button_styles', json_encode($styles, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    menuStylesLoad(true);
}

function menuBtnIsHidden(string $section, string $key): bool
{
    $all = menuStylesLoad();
    return !empty($all[$section][$key]['hidden']);
}

function menuStyleNormalize(?string $style): string
{
    $s = strtolower(trim((string) $style));
    return in_array($s, ['primary', 'success', 'danger'], true) ? $s : '';
}

function menuBtnConfig(string $section, string $key, string $defaultLabel, string $defaultStyle = ''): array
{
    $all = menuStylesLoad();
    $item = $all[$section][$key] ?? null;
    $curLang = 'fa';
    if (isset($GLOBALS['users']['lang']) && is_string($GLOBALS['users']['lang']) && $GLOBALS['users']['lang'] !== '') {
        $curLang = strtolower($GLOBALS['users']['lang']);
    } elseif (isset($GLOBALS['user']['lang']) && is_string($GLOBALS['user']['lang']) && $GLOBALS['user']['lang'] !== '') {
        $curLang = strtolower($GLOBALS['user']['lang']);
    }
    $label = $defaultLabel;
    if (is_array($item)) {
        if (!empty($item['labels'][$curLang]) && trim((string) $item['labels'][$curLang]) !== '') {
            $label = (string) $item['labels'][$curLang];
        } elseif ($curLang === 'fa' && isset($item['label']) && trim((string) $item['label']) !== '') {
            $label = (string) $item['label'];
        }
    }
    $style = (is_array($item) && array_key_exists('style', $item))
        ? menuStyleNormalize((string) $item['style'])
        : menuStyleNormalize($defaultStyle);
    return ['text' => $label, 'style' => $style];
}

function menuInlineBtn(string $section, string $key, string $defaultLabel, string $callbackData, string $defaultStyle = ''): array
{
    $cfg = menuBtnConfig($section, $key, $defaultLabel, $defaultStyle);
    $btn = ['text' => $cfg['text'], 'callback_data' => $callbackData];
    if ($cfg['style'] !== '') {
        $btn['style'] = $cfg['style'];
    }
    return $btn;
}

function menuDefaultMainKeyboard(): array
{
    return [
        [['text' => 'text_sell', 'style' => 'success'], ['text' => 'text_Purchased_services', 'style' => 'primary']],
        [['text' => 'text_extend'], ['text' => 'text_usertest']],
        [['text' => 'accountwallet'], ['text' => 'text_support']],
    ];
}

function menuDefaultShopKeyboard(): array
{
    return [
        [['text' => 'btn_shop', 'style' => 'primary'], ['text' => 'btn_orders']],
        [['text' => 'btn_recover'], ['text' => 'btn_apikey']],
    ];
}

function menuDefaultWalletKeyboard(): array
{
    return [
        [['text' => 'addBalance', 'style' => 'success'], ['text' => 'discount']],
        [['text' => 'text_Tariff_list'], ['text' => 'text_wheel_luck']],
        [['text' => 'text_affiliates'], ['text' => 'text_requestagent']],
        [['text' => 'text_agentpanel'], ['text' => 'text_help']],
        [['text' => 'changeButton', 'style' => 'primary'], ['text' => 'backbtn']],
    ];
}

function menuLayoutLoad(string $section, array $defaultRows): array
{
    if (!function_exists('config_get')) {
        return $defaultRows;
    }
    $key = $section === 'main' ? 'keyboardmain' : ('menu_layout_' . $section);
    $raw = config_get('setting', $key);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($decoded) && !empty($decoded['keyboard']) && is_array($decoded['keyboard'])) {
        return $decoded['keyboard'];
    }
    return $defaultRows;
}

function menuLayoutSave(string $section, array $rows): void
{
    if (!function_exists('config_set')) {
        return;
    }
    $key = $section === 'main' ? 'keyboardmain' : ('menu_layout_' . $section);
    config_set('setting', $key, json_encode(['keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
