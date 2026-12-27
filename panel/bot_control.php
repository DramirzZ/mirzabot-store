<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

$validTabs = ['core', 'shop', 'pay', 'channels', 'discounts', 'admins', 'broadcast', 'cron'];
$tab = (string) ($_GET['tab'] ?? 'core');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'core';
}

$safeAudit = static function (string $action, string $targetType, string $targetId = '', array $meta = []) use ($pdo): void {
    try {
        require_once __DIR__ . '/../shop/features.php';
        $adminUser = (string) ($_SESSION['admin_user'] ?? 'admin');
        panel_audit_log($pdo, $adminUser, $action, $targetType, $targetId, $meta);
    } catch (Throwable $e) {
    }
};

$decodeJsonAssoc = static function ($raw): array {
    if (is_array($raw)) {
        return $raw;
    }
    $dec = json_decode((string) $raw, true);
    return is_array($dec) ? $dec : [];
};

// 1. Core Bot Switches (scope: setting) — exact bot constants
$coreSwitches = [
    ['key' => 'Bot_Status',             'on' => 'botstatuson',            'off' => 'botstatusoff',            'lbl' => 'bc_c_bot'],
    ['key' => 'roll_Status',            'on' => 'rolleon',                'off' => 'rolleoff',                'lbl' => 'bc_c_rules'],
    ['key' => 'statusnewuser',          'on' => 'onnewuser',              'off' => 'offnewuser',              'lbl' => 'bc_c_newuser'],
    ['key' => 'NotUser',                'on' => 'onnotuser',              'off' => 'offnotuser',              'lbl' => 'bc_c_notuser'],
    ['key' => 'inlinebtnmain',          'on' => 'oninline',               'off' => 'offinline',               'lbl' => 'bc_c_inline'],
    ['key' => 'status_keyboard_config', 'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_keycfg'],
    ['key' => 'statussupportpv',        'on' => 'onpvsupport',            'off' => 'offpvsupport',            'lbl' => 'bc_c_suppv'],
    ['key' => 'categoryhelp',           'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_cathelp'],
    ['key' => 'linkappstatus',          'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_linkapp'],
    ['key' => 'get_number',             'on' => 'onAuthenticationphone',  'off' => 'offAuthenticationphone',  'lbl' => 'bc_c_phone'],
    ['key' => 'iran_number',            'on' => 'onAuthenticationiran',   'off' => 'offAuthenticationiran',   'lbl' => 'bc_c_iranphone'],
    ['key' => 'verifystart',            'on' => 'onverify',               'off' => 'offverify',               'lbl' => 'bc_c_verifystart'],
    ['key' => 'verifybucodeuser',       'on' => 'onverify',               'off' => 'offverify',               'lbl' => 'bc_c_verifycode'],
    ['key' => 'bulkbuy',                'on' => 'onbulk',                 'off' => 'offbulk',                 'lbl' => 'bc_c_bulkbuy'],
    ['key' => 'statuscopycart',         'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_copycard'],
    ['key' => 'Debtsettlement',         'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_debt'],
    ['key' => 'alert_balance',          'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_alertbal'],
    ['key' => 'statuslimitchangeloc',   'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_changeloc'],
    ['key' => 'statusnamecustom',       'on' => 'onnamecustom',           'off' => 'offnamecustom',           'lbl' => 'bc_c_namecustom'],
    ['key' => 'statusnoteforf',         'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_noteforf'],
    ['key' => 'statuscategory',         'on' => 'oncategory',             'off' => 'offcategory',             'lbl' => 'bc_c_cat'],
    ['key' => 'statuscategorygenral',   'on' => 'oncategorys',            'off' => 'offcategorys',            'lbl' => 'bc_c_catgen'],
    ['key' => 'scorestatus',            'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_score'],
    ['key' => 'showcard',               'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_showcard'],
    ['key' => 'statusfirstwheel',       'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_firstwheel'],
    ['key' => 'wheelagent',             'on' => '1',                      'off' => '0',                       'lbl' => 'bc_c_wheelagent'],
    // Smart & User Features (synced 1:1 with Telegram Admin Menu pages 4-5)
    ['key' => 'feature_digital_store',  'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_digital_store'],
    ['key' => 'feature_user_hub',       'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_user_hub'],
    ['key' => 'feature_outage_radar',   'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_outage_radar'],
    ['key' => 'feature_concierge',      'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_concierge'],
    ['key' => 'auto_renew_enabled',     'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_auto_renew'],
    ['key' => 'feature_device_panic',   'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_device_panic'],
    ['key' => 'feature_account_merge',  'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_account_merge'],
    ['key' => 'feature_gift_sub',       'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_gift_sub'],
    ['key' => 'savings_badge_enabled',  'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_savings_badge'],
    ['key' => 'abandoned_cart_enabled', 'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_abandoned_cart'],
    ['key' => 'onboard_nudge_enabled',  'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_onboard_nudge'],
    ['key' => 'sla_enabled',            'on' => '1',                      'off' => '0', 'def' => '0',         'lbl' => 'bc_s_sla_enabled'],
    ['key' => 'auto_pause_down_panel',  'on' => '1',                      'off' => '0', 'def' => '0',         'lbl' => 'bc_s_node_autopause'],
    ['key' => 'device_guard_enabled',   'on' => '1',                      'off' => '0', 'def' => '0',         'lbl' => 'bc_s_device_guard'],
    ['key' => 'login_alerts_enabled',   'on' => '1',                      'off' => '0', 'def' => '1',         'lbl' => 'bc_s_login_alerts'],
    ['key' => 'ip_allowlist_enabled',   'on' => '1',                      'off' => '0', 'def' => '0',         'lbl' => 'bc_s_ip_allowlist'],
];

$coreValues = [
    ['key' => 'Channel_Report',      'type' => 'text',   'lbl' => 'bc_n_chreport'],
    ['key' => 'id_support',          'type' => 'text',   'lbl' => 'bc_n_idsupport'],
    ['key' => 'limit_usertest_all',  'type' => 'number', 'lbl' => 'bc_n_testlimit'],
    ['key' => 'daywarn',             'type' => 'number', 'lbl' => 'bc_n_daywarn'],
    ['key' => 'volumewarn',          'type' => 'number', 'lbl' => 'bc_n_volwarn'],
    ['key' => 'cronvolumere',        'type' => 'number', 'lbl' => 'bc_n_cronvol'],
    ['key' => 'removedayc',          'type' => 'number', 'lbl' => 'bc_n_removeday'],
    ['key' => 'on_hold_day',         'type' => 'number', 'lbl' => 'bc_n_onhold'],
    ['key' => 'affiliatespercentage','type' => 'number', 'lbl' => 'bc_n_affpct'],
    ['key' => 'agentreqprice',       'type' => 'number', 'lbl' => 'bc_n_agentprice'],
    ['key' => 'balance_value_alert', 'type' => 'number', 'lbl' => 'bc_n_balalert'],
    ['key' => 'wheelـluck_price',    'type' => 'number', 'lbl' => 'bc_n_wheelprice'],
    ['key' => 'session_timeout_min', 'type' => 'number', 'lbl' => 'bc_n_session'],
];

// 2. Sales & Service Switches (scope: shop) — exact bot constants
$shopSwitches = [
    ['key' => 'statusdirectpabuy',   'on' => 'ondirectbuy',  'off' => 'offdirectbuy',  'lbl' => 'bc_f_directbuy'],
    ['key' => 'statusdisorder',      'on' => 'ondisorder',   'off' => 'offdisorder',   'lbl' => 'bc_f_disorder'],
    ['key' => 'statusextra',         'on' => 'onextra',      'off' => 'offextra',      'lbl' => 'bc_f_extra'],
    ['key' => 'statustimeextra',     'on' => 'ontimeextraa', 'off' => 'offtimeextraa', 'lbl' => 'bc_f_timeextra'],
    ['key' => 'statuschangeservice', 'on' => 'onstatus',     'off' => 'offstatus',     'lbl' => 'bc_f_changeservice'],
    ['key' => 'statusshowprice',     'on' => 'onshowprice',  'off' => 'offshowprice',  'lbl' => 'bc_f_showprice'],
    ['key' => 'backserviecstatus',   'on' => 'on',           'off' => 'off',           'lbl' => 'bc_f_backservice'],
    ['key' => 'configshow',          'on' => 'onconfig',     'off' => 'offconfig',     'lbl' => 'bc_f_configshow'],
];

// 3. Finance Switches & Fields (scope: pay)
$paySwitches = [
    ['key' => 'Cartstatus',        'on' => 'oncard',       'off' => 'offcard',       'lbl' => 'bc_p_cartstatus'],
    ['key' => 'Cartstatuspv',      'on' => 'oncardpv',     'off' => 'offcardpv',     'lbl' => 'bc_p_cartpv'],
    ['key' => 'autoconfirmcart',   'on' => 'onauto',       'off' => 'offauto',       'lbl' => 'bc_p_autocart'],
    ['key' => 'checkpaycartfirst', 'on' => 'onpayverify',  'off' => 'offpayverify',  'lbl' => 'bc_p_firstcart'],
    ['key' => 'tetrapay_sandbox',  'on' => '1',            'off' => '0',             'lbl' => 'bc_p_tetrasandbox'],
];

$paySecrets = [
    ['key' => 'merchant_zarinpal',         'lbl' => 'bc_p_zarinpal'],
    ['key' => 'merchant_id_aqayepardakht', 'lbl' => 'bc_p_aqaye'],
    ['key' => 'marchent_tronseller',       'lbl' => 'bc_p_tronseller'],
    ['key' => 'tetrapay_api_key',          'lbl' => 'bc_p_tetrakey'],
    ['key' => 'tetrapay_webhook_secret',   'lbl' => 'bc_p_tetrasecret'],
];

// 4. Forum Report Topics (scope: topic)
$topicKeys = ['buyreport', 'paymentreport', 'reporttest', 'otherservice', 'otherreport', 'errorreport', 'porsantreport', 'reportnight', 'reportcron', 'backupfile'];

// 5. Cron status switches (scope: setting -> cron_status JSON)
$cronSwitchKeys = [
    'test'            => 'bc_cr_test',
    'day'             => 'bc_cr_day',
    'volume'          => 'bc_cr_volume',
    'on_hold'         => 'bc_cr_onhold',
    'remove'          => 'bc_cr_remove',
    'remove_volume'   => 'bc_cr_remove_vol',
    'uptime_node'     => 'bc_cr_uptime_node',
    'uptime_panel'    => 'bc_cr_uptime_panel',
    'shop_alerts'     => 'bc_cr_shop_alerts',
    'outage_radar'    => 'bc_cr_outage_radar',
    'auto_renew'      => 'bc_cr_auto_renew',
    'growth_nudge'    => 'bc_cr_growth_nudge',
    'status_watchdog' => 'bc_cr_status_watchdog',
    'calendar_reset'  => 'bc_cr_calendar_reset',
    'device_guard'    => 'bc_cr_device_guard',
    'sla_guard'       => 'bc_cr_sla_guard',
];
$cronDefaultOnKeys = ['shop_alerts', 'outage_radar', 'auto_renew', 'growth_nudge', 'status_watchdog', 'calendar_reset', 'device_guard', 'sla_guard'];

$broadcastResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'save_maintenance') {
            $st = (string) ($_POST['Bot_Status'] ?? 'botstatuson');
            if (!in_array($st, ['botstatuson', 'botstatusoff', 'maintenance'], true)) {
                $st = 'botstatuson';
            }
            config_set('setting', 'Bot_Status', $st);
            config_set('setting', 'maintenance_message', trim((string) ($_POST['maintenance_message'] ?? '')));
            config_set('setting', 'maintenance_eta', trim((string) ($_POST['maintenance_eta'] ?? '')));
            $untilRaw = trim((string) ($_POST['maintenance_until_dt'] ?? ''));
            $untilTs = $untilRaw !== '' ? (int) strtotime($untilRaw) : 0;
            config_set('setting', 'maintenance_until', (string) max(0, $untilTs));
            config_set('setting', 'newuser_closed_msg', trim((string) ($_POST['newuser_closed_msg'] ?? '')));
            config_set('setting', 'sales_enabled', !empty($_POST['sales_enabled']) ? '1' : '0');
            config_set('setting', 'renew_enabled', !empty($_POST['renew_enabled']) ? '1' : '0');
            config_set('setting', 'maintenance_support_btn', !empty($_POST['maintenance_support_btn']) ? '1' : '0');
            config_set('setting', 'daily_buy_limit', (string) max(0, (int) ($_POST['daily_buy_limit'] ?? 0)));
            // P1/P2 operational toggles
            config_set('setting', 'wallet_only_purchase', !empty($_POST['wallet_only_purchase']) ? '1' : '0');
            config_set('setting', 'card_micro_offset', !empty($_POST['card_micro_offset']) ? '1' : '0');
            config_set('setting', 'payment_msg_ttl_hours', (string) max(0, (int) ($_POST['payment_msg_ttl_hours'] ?? 0)));
            config_set('setting', 'first_purchase_discount_pct', (string) max(0, min(90, (int) ($_POST['first_purchase_discount_pct'] ?? 0))));
            config_set('setting', 'hide_stop_service_btn', !empty($_POST['hide_stop_service_btn']) ? '1' : '0');
            config_set('setting', 'card_protect_content', !empty($_POST['card_protect_content']) ? '1' : '0');
            config_set('setting', 'convert_enabled', !empty($_POST['convert_enabled']) ? '1' : '0');
            config_set('setting', 'convert_fee_pct', (string) max(0, min(50, (int) ($_POST['convert_fee_pct'] ?? 5))));
            config_set('setting', 'convert_day_price', (string) max(0, (int) ($_POST['convert_day_price'] ?? 500)));
            // 9 Creative Customer Features toggles & parameters
            foreach (['feature_reward_box','feature_volume_forecast','feature_isp_pulse','feature_error_scanner','feature_gift_card','feature_travel_freeze','feature_group_buy','feature_sla_cert','feature_family_pool'] as $fk) {
                config_set('setting', $fk, !empty($_POST[$fk]) ? '1' : '0');
            }
            config_set('setting', 'group_buy_cashback_pct', (string) max(1, min(50, (int) ($_POST['group_buy_cashback_pct'] ?? 10))));
            config_set('setting', 'group_buy_ttl_hours', (string) max(1, min(72, (int) ($_POST['group_buy_ttl_hours'] ?? 24))));
            config_set('setting', 'reward_box_gb', (string) max(1, min(50, (int) ($_POST['reward_box_gb'] ?? 2))));
            config_set('setting', 'reward_box_days', (string) max(1, min(30, (int) ($_POST['reward_box_days'] ?? 3))));
            config_set('setting', 'reward_box_discount_pct', (string) max(1, min(90, (int) ($_POST['reward_box_discount_pct'] ?? 10))));
            config_set('setting', 'reward_box_friend_pct', (string) max(1, min(90, (int) ($_POST['reward_box_friend_pct'] ?? 15))));
            config_set('setting', 'reward_box_wallet_fallback', (string) max(1000, (int) ($_POST['reward_box_wallet_fallback'] ?? 5000)));
            config_set('setting', 'freeze_monthly_quota_days', (string) max(1, min(30, (int) ($_POST['freeze_monthly_quota_days'] ?? 7))));
            config_set('setting', 'family_pool_min_gb', (string) max(10, min(1000, (int) ($_POST['family_pool_min_gb'] ?? 50))));
            config_set('setting', 'family_pool_max_members', (string) max(2, min(15, (int) ($_POST['family_pool_max_members'] ?? 5))));
            $presetsClean = implode(',', array_values(array_filter(array_map(static fn($v) => (int) preg_replace('/\D/', '', (string) $v), explode(',', (string) ($_POST['wallet_preset_amounts'] ?? ''))), static fn($v) => $v > 0)));
            config_set('setting', 'wallet_preset_amounts', $presetsClean);
            config_set('setting', 'auto_pause_fail_threshold', (string) max(1, min(20, (int) ($_POST['auto_pause_fail_threshold'] ?? 3))));
            $safeAudit('bot_control_maintenance', 'config', 'setting');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=core');
            exit;
        }

        if ($action === 'notify_maintenance_users') {
            require_once __DIR__ . '/../core/MaintenanceGuard.php';
            require_once __DIR__ . '/../core/BroadcastEngine.php';
            $curSet = config_all('setting');
            $maint = bot_maintenance_notice($curSet);
            $customText = trim((string) ($_POST['broadcast_preview_text'] ?? '')) ?: $maint['text'];
            $actor = (string) ($_SESSION['admin_user'] ?? 'admin');
            $jobRes = bcast_create_job($pdo, $panelLang === 'fa' ? 'اعلان وضعیت ربات' : 'Bot Status Notice', $customText, ['has_active_sub' => true], 0, $actor);
            if (!empty($jobRes['ok'])) {
                $safeAudit('notify_maintenance_users', 'broadcast_jobs', (string) ($jobRes['job_id'] ?? ''), ['targets' => (int) ($jobRes['total_targets'] ?? 0)]);
                flash('success', $panelLang === 'fa'
                    ? ('اعلان در صف ارسال BroadcastEngine ثبت شد (' . (int) ($jobRes['total_targets'] ?? 0) . ' کاربر فعال).')
                    : ('Notification queued in BroadcastEngine (' . (int) ($jobRes['total_targets'] ?? 0) . ' active users).'));
            } else {
                flash('error', $panelLang === 'fa'
                    ? ('ثبت صف ارسال انجام نشد: ' . (string) ($jobRes['error'] ?? 'unknown'))
                    : ('Failed to queue broadcast: ' . (string) ($jobRes['error'] ?? 'unknown')));
            }
            header('Location: bot_control.php?tab=core');
            exit;
        }

        if ($action === 'save_core') {
            foreach ($coreSwitches as $sw) {
                $isOn = !empty($_POST['sw_' . $sw['key']]);
                config_set('setting', $sw['key'], $isOn ? $sw['on'] : $sw['off']);
            }
            foreach ($coreValues as $f) {
                $postKey = 'val_' . md5($f['key']);
                if (array_key_exists($postKey, $_POST)) {
                    config_set('setting', $f['key'], trim((string) $_POST[$postKey]));
                }
            }
            $safeAudit('bot_control_core', 'config', 'setting');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=core');
            exit;
        }

        if ($action === 'save_shop') {
            foreach ($shopSwitches as $sw) {
                $isOn = !empty($_POST['sw_' . $sw['key']]);
                config_set('shop', $sw['key'], $isOn ? $sw['on'] : $sw['off']);
            }
            config_set('shop', 'minbalancebuybulk', (string) max(0, (int) ($_POST['minbalancebuybulk'] ?? 0)));
            config_set('shop', 'chashbackextend', (string) max(0, min(100, (int) ($_POST['chashbackextend'] ?? 0))));
            $agentCb = [
                'n'  => max(0, min(100, (int) ($_POST['agent_cb_n'] ?? 0))),
                'n2' => max(0, min(100, (int) ($_POST['agent_cb_n2'] ?? 0))),
            ];
            config_set('shop', 'chashbackextend_agent', json_encode($agentCb, JSON_UNESCAPED_UNICODE));
            $safeAudit('bot_control_shop', 'config', 'shop');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=shop');
            exit;
        }

        if ($action === 'save_pay') {
            foreach ($paySwitches as $sw) {
                $isOn = !empty($_POST['sw_' . $sw['key']]);
                config_set('pay', $sw['key'], $isOn ? $sw['on'] : $sw['off']);
            }
            $autoMode = ($_POST['autoconfirm_mode'] ?? 'blacklist') === 'whitelist' ? 'whitelist' : 'blacklist';
            config_set('pay', 'autoconfirm_mode', $autoMode);
            foreach (['cardnumber', 'namecard', 'CartDirect', 'chashbackcart', 'walletaddress'] as $pk) {
                if (array_key_exists($pk, $_POST)) {
                    config_set('pay', $pk, trim((string) $_POST[$pk]));
                }
            }
            $minBal = [
                'f'  => (string) max(0, (int) ($_POST['minbal_f'] ?? 20000)),
                'n'  => (string) max(0, (int) ($_POST['minbal_n'] ?? 20000)),
                'n2' => (string) max(0, (int) ($_POST['minbal_n2'] ?? 20000)),
            ];
            $maxBal = [
                'f'  => (string) max(0, (int) ($_POST['maxbal_f'] ?? 1000000)),
                'n'  => (string) max(0, (int) ($_POST['maxbal_n'] ?? 1000000)),
                'n2' => (string) max(0, (int) ($_POST['maxbal_n2'] ?? 1000000)),
            ];
            config_set('pay', 'minbalance', json_encode($minBal, JSON_UNESCAPED_UNICODE));
            config_set('pay', 'maxbalance', json_encode($maxBal, JSON_UNESCAPED_UNICODE));
            foreach ($paySecrets as $sf) {
                $val = trim((string) ($_POST[$sf['key']] ?? ''));
                if ($val !== '') {
                    config_set('pay', $sf['key'], $val);
                }
            }
            $safeAudit('bot_control_pay', 'config', 'pay');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=pay');
            exit;
        }

        if ($action === 'add_channel') {
            $link = trim((string) ($_POST['link'] ?? ''));
            $remark = trim((string) ($_POST['remark'] ?? ''));
            $linkjoin = trim((string) ($_POST['linkjoin'] ?? ''));
            if ($link !== '') {
                $pdo->prepare("INSERT INTO channels (link, remark, linkjoin) VALUES (?, ?, ?)")->execute([$link, $remark, $linkjoin]);
                $safeAudit('channel_add', 'channels', $link);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=channels');
            exit;
        }

        if ($action === 'delete_channel') {
            $link = trim((string) ($_POST['link'] ?? ''));
            if ($link !== '') {
                $pdo->prepare("DELETE FROM channels WHERE link = ? LIMIT 1")->execute([$link]);
                $safeAudit('channel_delete', 'channels', $link);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=channels');
            exit;
        }

        if ($action === 'save_topics') {
            foreach ($topicKeys as $tk) {
                if (array_key_exists('topic_' . $tk, $_POST)) {
                    config_set('topic', $tk, (string) max(0, (int) $_POST['topic_' . $tk]));
                }
            }
            $safeAudit('bot_control_topics', 'config', 'topic');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=channels');
            exit;
        }

        if ($action === 'add_gift_code') {
            $code = trim((string) ($_POST['code'] ?? ''));
            $price = max(1, (int) ($_POST['price'] ?? 0));
            $limit = max(1, (int) ($_POST['limituse'] ?? 1));
            if ($code !== '') {
                $pdo->prepare("INSERT INTO discount (code, price, limituse, limitused) VALUES (?, ?, ?, 0)")->execute([$code, $price, $limit]);
                $safeAudit('gift_code_add', 'discount', $code);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=discounts');
            exit;
        }

        if ($action === 'delete_gift_code') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM discount WHERE id = ? LIMIT 1")->execute([$id]);
                $safeAudit('gift_code_delete', 'discount', (string) $id);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=discounts');
            exit;
        }

        if ($action === 'add_sell_discount') {
            $code = trim((string) ($_POST['codeDiscount'] ?? ''));
            $price = max(1, (int) ($_POST['price'] ?? 0));
            $limit = max(1, (int) ($_POST['limitDiscount'] ?? 1));
            $agent = in_array($_POST['agent'] ?? 'f', ['f', 'n', 'n2'], true) ? $_POST['agent'] : 'f';
            $type = ($_POST['type'] ?? 'percent') === 'price' ? 'price' : 'percent';
            if ($code !== '') {
                $pdo->prepare("INSERT INTO discountsell (codeDiscount, price, limitDiscount, agent, usefirst, useuser, code_product, code_panel, time, type, usedDiscount) VALUES (?, ?, ?, ?, '0', '0', 'all', 'all', '0', ?, 0)")
                    ->execute([$code, $price, $limit, $agent, $type]);
                $safeAudit('sell_discount_add', 'discountsell', $code);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=discounts');
            exit;
        }

        if ($action === 'delete_sell_discount') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM discountsell WHERE id = ? LIMIT 1")->execute([$id]);
                $safeAudit('sell_discount_delete', 'discountsell', (string) $id);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=discounts');
            exit;
        }

        if ($action === 'add_admin') {
            $tgId = trim((string) ($_POST['id_admin'] ?? ''));
            $uname = trim((string) ($_POST['username'] ?? ''));
            $pass = (string) ($_POST['password'] ?? '');
            $rule = in_array($_POST['rule'] ?? 'administrator', ['administrator', 'support', 'seller'], true) ? $_POST['rule'] : 'administrator';
            if ($tgId !== '' && $uname !== '' && strlen($pass) >= 6) {
                $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]);
                $pdo->prepare("INSERT INTO admin (id_admin, username, password, rule) VALUES (?, ?, ?, ?)")->execute([$tgId, $uname, $hash, $rule]);
                $safeAudit('admin_add', 'admin', $uname, ['rule' => $rule]);
                flash('success', panelShopT('bc_saved_ok'));
            } else {
                flash('error', 'Invalid admin input (password >= 6 chars required).');
            }
            header('Location: bot_control.php?tab=admins');
            exit;
        }

        if ($action === 'delete_admin') {
            $uname = trim((string) ($_POST['username'] ?? ''));
            $totalAdmins = (int) db_count($pdo, "SELECT COUNT(*) FROM admin WHERE rule = 'administrator'");
            if ($uname !== '' && $uname !== ($_SESSION['admin_user'] ?? '') && $totalAdmins > 1) {
                $pdo->prepare("DELETE FROM admin WHERE username = ? LIMIT 1")->execute([$uname]);
                $safeAudit('admin_delete', 'admin', $uname);
                flash('success', panelShopT('bc_saved_ok'));
            } else {
                flash('error', 'Cannot delete active session admin or last administrator.');
            }
            header('Location: bot_control.php?tab=admins');
            exit;
        }

        if ($action === 'add_dept') {
            $name = trim((string) ($_POST['name_departman'] ?? ''));
            $supId = trim((string) ($_POST['idsupport'] ?? ''));
            if ($name !== '' && $supId !== '') {
                $pdo->prepare("INSERT INTO departman (idsupport, name_departman) VALUES (?, ?)")->execute([$supId, $name]);
                $safeAudit('dept_add', 'departman', $name);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=admins');
            exit;
        }

        if ($action === 'delete_dept') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM departman WHERE id = ? LIMIT 1")->execute([$id]);
                $safeAudit('dept_delete', 'departman', (string) $id);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=admins');
            exit;
        }

        if ($action === 'add_help') {
            $osName = trim((string) ($_POST['name_os'] ?? ''));
            $cat = trim((string) ($_POST['category'] ?? 'general'));
            $desc = trim((string) ($_POST['Description_os'] ?? ''));
            if ($osName !== '' && $desc !== '') {
                $pdo->prepare("INSERT INTO help (name_os, Media_os, type_Media_os, category, Description_os) VALUES (?, '0', 'text', ?, ?)")->execute([$osName, $cat, $desc]);
                $safeAudit('help_add', 'help', $osName);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=admins');
            exit;
        }

        if ($action === 'delete_help') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM help WHERE id = ? LIMIT 1")->execute([$id]);
                $safeAudit('help_delete', 'help', (string) $id);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: bot_control.php?tab=admins');
            exit;
        }

        if ($action === 'send_broadcast') {
            $mode = ($_POST['mode'] ?? 'single') === 'batch' ? 'batch' : 'single';
            $targetId = trim((string) ($_POST['target_id'] ?? ''));
            $offset = max(0, (int) ($_POST['offset'] ?? 0));
            $message = trim((string) ($_POST['message'] ?? ''));
            $botToken = (string) ($APIKEY ?? '');
            if ($botToken === '' || $message === '') {
                flash('error', 'Missing bot token or message text.');
            } else {
                $targets = [];
                if ($mode === 'single') {
                    if ($targetId !== '' && ctype_digit($targetId)) {
                        $targets[] = $targetId;
                    }
                } else {
                    $stmt = $pdo->prepare("SELECT id FROM user WHERE User_Status != 'block' ORDER BY id ASC LIMIT 50 OFFSET ?");
                    $stmt->bindValue(1, $offset, PDO::PARAM_INT);
                    $stmt->execute();
                    $targets = $stmt->fetchAll(PDO::FETCH_COLUMN);
                }
                $okCnt = 0;
                $failCnt = 0;
                foreach ($targets as $chatId) {
                    $ch = curl_init("https://api.telegram.org/bot{$botToken}/sendMessage");
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST           => true,
                        CURLOPT_TIMEOUT        => 8,
                        CURLOPT_CONNECTTIMEOUT => 4,
                        CURLOPT_POSTFIELDS     => [
                            'chat_id'    => (string) $chatId,
                            'text'       => $message,
                            'parse_mode' => 'HTML',
                        ],
                    ]);
                    $res = curl_exec($ch);
                    $dec = json_decode((string) $res, true);
                    if (!empty($dec['ok'])) {
                        $okCnt++;
                    } else {
                        $failCnt++;
                    }
                    if ($mode === 'batch') {
                        usleep(45000);
                    }
                }
                $safeAudit('bot_broadcast', 'telegram', $mode, ['sent' => $okCnt, 'failed' => $failCnt, 'offset' => $offset]);
                $broadcastResult = ['sent' => $okCnt, 'failed' => $failCnt, 'total' => count($targets), 'next_offset' => $offset + count($targets)];
            }
        }

        if ($action === 'save_cron') {
            $curCron = $decodeJsonAssoc(config_get('setting', 'cron_status', '{}'));
            foreach ($cronSwitchKeys as $ck => $_) {
                $curCron[$ck] = !empty($_POST['cron_' . $ck]);
            }
            config_set('setting', 'cron_status', json_encode($curCron, JSON_UNESCAPED_UNICODE));
            $safeAudit('bot_control_cron', 'config', 'cron_status', $curCron);
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: bot_control.php?tab=cron');
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: bot_control.php?tab=' . urlencode($tab));
        exit;
    }
}

// Fetch live data for active tab
$channels = [];
if ($tab === 'channels') {
    try { $channels = db_fetchAll($pdo, "SELECT link, remark, linkjoin FROM channels ORDER BY link ASC"); } catch (Throwable $e) {}
}

$giftCodes = $sellDiscounts = [];
if ($tab === 'discounts') {
    try { $giftCodes = db_fetchAll($pdo, "SELECT * FROM discount ORDER BY id DESC LIMIT 100"); } catch (Throwable $e) {}
    try { $sellDiscounts = db_fetchAll($pdo, "SELECT * FROM discountsell ORDER BY id DESC LIMIT 100"); } catch (Throwable $e) {}
}

$adminsList = $deptsList = $helpList = [];
if ($tab === 'admins') {
    try { $adminsList = db_fetchAll($pdo, "SELECT id_admin, username, rule FROM admin ORDER BY rule ASC, username ASC"); } catch (Throwable $e) {}
    try { $deptsList = db_fetchAll($pdo, "SELECT id, idsupport, name_departman FROM departman ORDER BY id DESC"); } catch (Throwable $e) {}
    try { $helpList = db_fetchAll($pdo, "SELECT id, name_os, category, Description_os FROM help ORDER BY id DESC"); } catch (Throwable $e) {}
}

$activeUsersCount = 0;
if ($tab === 'broadcast') {
    try { $activeUsersCount = db_count($pdo, "SELECT COUNT(*) FROM user WHERE User_Status != 'block'"); } catch (Throwable $e) {}
}

$cronJobs = [];
$cronStatus = [];
if ($tab === 'cron') {
    $cronStatus = $decodeJsonAssoc(config_get('setting', 'cron_status', '{}'));
    if (is_file(__DIR__ . '/../cronbot/jobs.php')) {
        require_once __DIR__ . '/../cronbot/jobs.php';
        if (function_exists('mirza_cron_jobs')) {
            $cronJobs = mirza_cron_jobs();
        }
    }
}

$tabMeta = [
    'core'      => ['lbl' => 'bc_tab_core',      'icon' => 'settings'],
    'shop'      => ['lbl' => 'bc_tab_shop',      'icon' => 'store'],
    'pay'       => ['lbl' => 'bc_tab_pay',       'icon' => 'card'],
    'channels'  => ['lbl' => 'bc_tab_channels',  'icon' => 'layers'],
    'discounts' => ['lbl' => 'bc_tab_discounts', 'icon' => 'wallet'],
    'admins'    => ['lbl' => 'bc_tab_admins',    'icon' => 'users'],
    'broadcast' => ['lbl' => 'bc_tab_broadcast', 'icon' => 'edit'],
    'cron'      => ['lbl' => 'bc_tab_cron',      'icon' => 'chart'],
];

$pageTitle = panelShopT('bc_title');
$pageLede = panelShopT('bc_lede');
$activeNav = 'bot_control';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <?php foreach ($tabMeta as $tk => $tm): ?>
        <a href="?tab=<?= $tk ?>" class="bc-tab <?= $tab === $tk ? 'active' : '' ?>">
            <?= icon($tm['icon'], 14) ?>
            <span><?= htmlspecialchars(panelShopT($tm['lbl']), ENT_QUOTES, 'UTF-8') ?></span>
        </a>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'core'):
    $mBotStatus = (string) (config_get('setting', 'Bot_Status', 'botstatuson') ?? 'botstatuson');
    $mMsg = (string) (config_get('setting', 'maintenance_message', '') ?? '');
    $mEta = (string) (config_get('setting', 'maintenance_eta', '') ?? '');
    $mUntil = (int) (config_get('setting', 'maintenance_until', '0') ?? 0);
    $mUntilDt = $mUntil > 0 ? date('Y-m-d\TH:i', $mUntil) : '';
    $mNewClosed = (string) (config_get('setting', 'newuser_closed_msg', '') ?? '');
    $mSalesOn = (string) (config_get('setting', 'sales_enabled', '1') ?? '1') !== '0';
    $mRenewOn = (string) (config_get('setting', 'renew_enabled', '1') ?? '1') !== '0';
    $mSupBtn = (string) (config_get('setting', 'maintenance_support_btn', '1') ?? '1') === '1';
    $mDailyLim = (int) (config_get('setting', 'daily_buy_limit', '0') ?? 0);
    $mWalletOnly = (string) (config_get('setting', 'wallet_only_purchase', '0') ?? '0') === '1';
    $mMicroOff = (string) (config_get('setting', 'card_micro_offset', '0') ?? '0') === '1';
    $mMsgTtl = (int) (config_get('setting', 'payment_msg_ttl_hours', '0') ?? 0);
    $mFirstPct = (int) (config_get('setting', 'first_purchase_discount_pct', '0') ?? 0);
    $mHideStop = (string) (config_get('setting', 'hide_stop_service_btn', '0') ?? '0') === '1';
?>
    <div class="card" style="margin-bottom:16px">
        <div class="card-head">
            <div>
                <div class="card-title">🛠 <?= $panelLang === 'fa' ? 'حالت تعمیرات، کنترل فروش و قوانین خرید' : 'Maintenance, Sales Controls & Purchase Guards' ?></div>
                <div class="card-subtitle"><?= $panelLang === 'fa' ? 'کنترل ۳ حالته ربات، بازگشایی خودکار، سقف خرید روزانه و تنظیمات ضدتقلب' : '3-way bot mode, auto-reopen timer, daily buy limit & anti-fraud controls' ?></div>
            </div>
        </div>
        <div class="card-body">
            <form method="POST" class="ui-stack">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="save_maintenance">
                <div class="bc-grid">
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'وضعیت کلی ربات' : 'Bot Status' ?></label>
                        <select name="Bot_Status" class="select">
                            <option value="botstatuson" <?= $mBotStatus === 'botstatuson' ? 'selected' : '' ?>>🟢 <?= $panelLang === 'fa' ? 'فعال (botstatuson)' : 'Active (botstatuson)' ?></option>
                            <option value="maintenance" <?= $mBotStatus === 'maintenance' ? 'selected' : '' ?>>🟡 <?= $panelLang === 'fa' ? 'حالت تعمیرات (maintenance)' : 'Maintenance (maintenance)' ?></option>
                            <option value="botstatusoff" <?= $mBotStatus === 'botstatusoff' ? 'selected' : '' ?>>🔴 <?= $panelLang === 'fa' ? 'خاموش (botstatusoff)' : 'Offline (botstatusoff)' ?></option>
                        </select>
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'زمان تقریبی بازگشت ({eta})' : 'ETA ({eta} placeholder)' ?></label>
                        <input type="text" name="maintenance_eta" id="mEtaInp" class="input" value="<?= htmlspecialchars($mEta, ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= $panelLang === 'fa' ? 'مثلاً ۳۰ دقیقه دیگر' : 'e.g. 30 minutes' ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'زمان بازگشایی خودکار (کرون)' : 'Auto-Reopen Time' ?></label>
                        <input type="datetime-local" name="maintenance_until_dt" class="input mono" dir="ltr" value="<?= htmlspecialchars($mUntilDt, ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'سقف خرید روزانه هر کاربر (۰ = نامحدود)' : 'Daily Buy Limit / User (0 = ∞)' ?></label>
                        <input type="number" min="0" name="daily_buy_limit" class="input mono" dir="ltr" value="<?= $mDailyLim ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'درصد تخفیف خرید اول (۰ تا ۹۰)' : 'First-Purchase Discount % (0-90)' ?></label>
                        <input type="number" min="0" max="90" name="first_purchase_discount_pct" class="input mono" dir="ltr" value="<?= $mFirstPct ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'حذف خودکار پیام پرداخت‌نشده (ساعت، ۰ = خاموش)' : 'Unpaid Payment Msg TTL (hours, 0 = off)' ?></label>
                        <input type="number" min="0" name="payment_msg_ttl_hours" class="input mono" dir="ltr" value="<?= $mMsgTtl ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'مبالغ پیش‌فرض شارژ کیف‌پول (با ویرگول، خالی = خاموش)' : 'Preset Wallet Top-up Amounts (comma-separated)' ?></label>
                        <input type="text" name="wallet_preset_amounts" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) (config_get('setting', 'wallet_preset_amounts', '50000,100000,200000,500000') ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="50000,100000,200000,500000">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'آستانه خطای متوالی برای غیرفعال‌سازی خودکار پنل' : 'Consecutive Failures to Auto-Disable Panel' ?></label>
                        <input type="number" min="1" max="20" name="auto_pause_fail_threshold" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'auto_pause_fail_threshold', '3') ?? 3) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'کارمزد تبدیل سرویس (درصد — پیش‌فرض ۵٪)' : 'Service Conversion Fee (%)' ?></label>
                        <input type="number" min="0" max="50" name="convert_fee_pct" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'convert_fee_pct', '5') ?? 5) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'هزینه هر روز زمان در تبدیل سرویس (تومان — پیش‌فرض ۵۰۰)' : 'Conversion Price Per Day (Toman)' ?></label>
                        <input type="number" min="0" step="50" name="convert_day_price" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'convert_day_price', '500') ?? 500) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '👥 درصد کش‌بک خرید دونفره (۱ تا ۵۰٪)' : '👥 Group Buy Cashback (%)' ?></label>
                        <input type="number" min="1" max="50" name="group_buy_cashback_pct" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'group_buy_cashback_pct', '10') ?? 10) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '⏳ مهلت لینک خرید دونفره (ساعت)' : '⏳ Group Buy Link TTL (hours)' ?></label>
                        <input type="number" min="1" max="72" name="group_buy_ttl_hours" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'group_buy_ttl_hours', '24') ?? 24) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '🎁 جایزه حجم جعبه پاداش (گیگ)' : '🎁 Reward Box Bonus GB' ?></label>
                        <input type="number" min="1" max="50" name="reward_box_gb" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'reward_box_gb', '2') ?? 2) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '🎁 جایزه روز جعبه پاداش (روز)' : '🎁 Reward Box Bonus Days' ?></label>
                        <input type="number" min="1" max="30" name="reward_box_days" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'reward_box_days', '3') ?? 3) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '🎟 کد تخفیف شخصی جعبه پاداش (٪)' : '🎟 Reward Box Personal Discount (%)' ?></label>
                        <input type="number" min="1" max="90" name="reward_box_discount_pct" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'reward_box_discount_pct', '10') ?? 10) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '🤝 ووچر دوست جعبه پاداش (٪)' : '🤝 Reward Box Friend Voucher (%)' ?></label>
                        <input type="number" min="1" max="90" name="reward_box_friend_pct" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'reward_box_friend_pct', '15') ?? 15) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '💰 جایزه کیف‌پول جایگزین جعبه (تومان)' : '💰 Reward Box Wallet Fallback (Toman)' ?></label>
                        <input type="number" min="1000" step="1000" name="reward_box_wallet_fallback" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'reward_box_wallet_fallback', '5000') ?? 5000) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '❄️ سهمیه فریز ماهانه (روز)' : '❄️ Monthly Freeze Quota (days)' ?></label>
                        <input type="number" min="1" max="30" name="freeze_monthly_quota_days" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'freeze_monthly_quota_days', '7') ?? 7) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '👨‍👩‍👧‍👦 حداقل حجم اشتراک خانوادگی (گیگ)' : '👨‍👩‍👧‍👦 Family Pool Min Volume (GB)' ?></label>
                        <input type="number" min="10" max="1000" name="family_pool_min_gb" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'family_pool_min_gb', '50') ?? 50) ?>">
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? '👥 حداکثر اعضای اشتراک خانوادگی' : '👥 Family Pool Max Members' ?></label>
                        <input type="number" min="2" max="15" name="family_pool_max_members" class="input mono" dir="ltr" value="<?= (int) (config_get('setting', 'family_pool_max_members', '5') ?? 5) ?>">
                    </div>
                </div>
                <div class="bc-grid" style="margin-top:12px">
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'پیام حالت تعمیرات (HTML با پشتیبانی {eta})' : 'Maintenance Message (HTML, supports {eta})' ?></label>
                        <textarea name="maintenance_message" id="mMsgInp" rows="3" class="input" placeholder="<?= $panelLang === 'fa' ? '🛠 ربات در حال بروزرسانی است. بازگشت: {eta}' : '🛠 Bot is under maintenance. Back in: {eta}' ?>"><?= htmlspecialchars($mMsg, ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="field">
                        <label><?= $panelLang === 'fa' ? 'پیش‌نمایش زنده پیام' : 'Live Preview' ?></label>
                        <div id="mLivePreview" style="padding:10px 12px;border:1px solid var(--bd);border-radius:10px;background:var(--sf2);min-height:76px;font-size:.82rem;white-space:pre-wrap"></div>
                    </div>
                </div>
                <div class="field" style="margin-top:10px">
                    <label><?= $panelLang === 'fa' ? 'پیام بسته‌بودن عضویت کاربران جدید (وقتی statusnewuser فعال است)' : 'New-User Closed Message (when statusnewuser is on)' ?></label>
                    <input type="text" name="newuser_closed_msg" class="input" value="<?= htmlspecialchars($mNewClosed, ENT_QUOTES, 'UTF-8') ?>" placeholder="<?= $panelLang === 'fa' ? 'خالی = عضویت باز' : 'Empty = registration open' ?>">
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:14px;margin-top:12px">
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="sales_enabled" value="1" <?= $mSalesOn ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'فروش اشتراک جدید فعال' : 'Sales enabled' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="renew_enabled" value="1" <?= $mRenewOn ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'تمدید سرویس فعال' : 'Renew enabled' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="maintenance_support_btn" value="1" <?= $mSupBtn ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'نمایش دکمه پشتیبانی در حالت تعمیرات' : 'Support button on maintenance' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="wallet_only_purchase" value="1" <?= $mWalletOnly ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'خرید فقط از طریق کیف پول' : 'Wallet-only purchase' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="card_micro_offset" value="1" <?= $mMicroOff ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'آفست تصادفی مبلغ کارت‌به‌کارت' : 'Card micro-toman offset' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="hide_stop_service_btn" value="1" <?= $mHideStop ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'مخفی‌کردن دکمه حذف/توقف سرویس' : 'Hide stop/delete service button' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="card_protect_content" value="1" <?= ((string) config_get('setting', 'card_protect_content', '0') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? 'محافظت از فوروارد/اسکرین‌شات شماره کارت (protect_content)' : 'Protect card message (protect_content)' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="convert_enabled" value="1" <?= ((string) config_get('setting', 'convert_enabled', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '🔄 فعال‌سازی قابلیت تبدیل سرویس‌ها به یکدیگر' : '🔄 Enable Service-to-Service Conversion' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_reward_box" value="1" <?= ((string) config_get('setting', 'feature_reward_box', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '🎁 جعبه پاداش بدون بازنده خرید' : '🎁 Post-Purchase Reward Box' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_volume_forecast" value="1" <?= ((string) config_get('setting', 'feature_volume_forecast', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '📉 پیش‌بینی هوشمند پایان حجم' : '📉 Smart Volume Forecast' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_isp_pulse" value="1" <?= ((string) config_get('setting', 'feature_isp_pulse', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '💓 نبض زنده اپراتورها' : '💓 Live ISP Pulse' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_error_scanner" value="1" <?= ((string) config_get('setting', 'feature_error_scanner', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '🔎 اسکنر فوری خطا و لینک' : '🔎 Instant Error Scanner' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_gift_card" value="1" <?= ((string) config_get('setting', 'feature_gift_card', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '🎁 کارت تحویل هدیه/مبتدی' : '🎁 Ready-to-Forward Gift Card' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_travel_freeze" value="1" <?= ((string) config_get('setting', 'feature_travel_freeze', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '❄️ حالت سفر / فریز موقت' : '❄️ Travel Mode Freeze' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_group_buy" value="1" <?= ((string) config_get('setting', 'feature_group_buy', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '👥 خرید دونفره ۲۴ ساعته' : '👥 24h Group Buy' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_sla_cert" value="1" <?= ((string) config_get('setting', 'feature_sla_cert', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '🛡 گواهی ضمانت SLA' : '🛡 SLA Certificate' ?></label>
                    <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="feature_family_pool" value="1" <?= ((string) config_get('setting', 'feature_family_pool', '1') === '1') ? 'checked' : '' ?>> <?= $panelLang === 'fa' ? '👨‍👩‍👧‍👦 اشتراک خانوادگی' : '👨‍👩‍👧‍👦 Family Volume Pool' ?></label>
                </div>
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px">
                    <button type="submit" class="btn btn-primary btn-sm"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
            <form method="POST" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--bd);display:flex;gap:10px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="notify_maintenance_users">
                <input type="hidden" name="broadcast_preview_text" id="mBcastHidden" value="">
                <select name="btn_color" class="select" style="width:auto">
                    <option value="primary">🔵 Primary Button</option>
                    <option value="success">🟢 Success Button</option>
                    <option value="danger">🔴 Danger Button</option>
                </select>
                <button type="submit" class="btn btn-ghost btn-sm" onclick="document.getElementById('mBcastHidden').value=document.getElementById('mMsgInp').value">📢 <?= $panelLang === 'fa' ? 'ارسال اعلان به کاربران فعال' : 'Notify all active users' ?></button>
            </form>
        </div>
    </div>
    <script>
    (function(){
      var mInp = document.getElementById('mMsgInp'), eInp = document.getElementById('mEtaInp'), pv = document.getElementById('mLivePreview');
      if (!mInp || !pv) return;
      function upd(){
        var defTpl = <?= json_encode($panelLang === 'fa' ? '🛠 ربات موقتاً در حال بروزرسانی است. بازگشت: {eta}' : '🛠 Bot is temporarily under maintenance. Back in: {eta}', JSON_UNESCAPED_UNICODE) ?>;
        var defEta = <?= json_encode($panelLang === 'fa' ? 'به‌زودی' : 'soon', JSON_UNESCAPED_UNICODE) ?>;
        var txt = (mInp.value || defTpl).replaceAll('{eta}', (eInp && eInp.value) ? eInp.value : defEta);
        pv.textContent = txt;
      }
      mInp.addEventListener('input', upd);
      if (eInp) eInp.addEventListener('input', upd);
      upd();
    })();
    </script>

    <form method="POST" class="ui-stack">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="save_core">

        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_sec_core_sw'), ENT_QUOTES, 'UTF-8') ?></div>
                <button type="submit" class="btn btn-primary btn-sm"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
            <div class="card-body">
                <div class="sw-grid">
                    <?php foreach ($coreSwitches as $sw):
                        $defVal = $sw['def'] ?? $sw['off'];
                        $rawCur = config_get('setting', $sw['key'], null);
                        $cur = ($rawCur !== null && $rawCur !== '') ? (string) $rawCur : (string) $defVal;
                        $checked = ($cur === $sw['on']);
                    ?>
                        <label class="sw-row">
                            <span class="sw-meta">
                                <span class="sw-title"><?= htmlspecialchars(panelShopT($sw['lbl']), ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="sw-key"><?= htmlspecialchars($sw['key'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                            <span class="sw-ctrl">
                                <input type="checkbox" name="sw_<?= htmlspecialchars($sw['key'], ENT_QUOTES, 'UTF-8') ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                                <span class="sw-track"></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_sec_core_num'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="card-body">
                <div class="bc-grid">
                    <?php foreach ($coreValues as $f):
                        $val = (string) (config_get('setting', $f['key'], '') ?? '');
                        $postKey = 'val_' . md5($f['key']);
                    ?>
                        <div class="field">
                            <label for="<?= $postKey ?>"><?= htmlspecialchars(panelShopT($f['lbl']), ENT_QUOTES, 'UTF-8') ?></label>
                            <input id="<?= $postKey ?>" name="<?= $postKey ?>" type="<?= $f['type'] === 'number' ? 'number' : 'text' ?>" class="input mono" dir="ltr" value="<?= htmlspecialchars($val, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <div style="margin-top:16px">
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </div>
        </div>
    </form>

<?php elseif ($tab === 'shop'):
    $minBulk = (string) (config_get('shop', 'minbalancebuybulk', '0') ?? '0');
    $cbExt = (string) (config_get('shop', 'chashbackextend', '0') ?? '0');
    $agentCb = $decodeJsonAssoc(config_get('shop', 'chashbackextend_agent', '{"n":0,"n2":0}'));
?>
    <form method="POST" class="ui-stack">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="save_shop">

        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_tab_shop'), ENT_QUOTES, 'UTF-8') ?></div>
                <button type="submit" class="btn btn-primary btn-sm"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
            <div class="card-body">
                <div class="sw-grid" style="margin-bottom:20px">
                    <?php foreach ($shopSwitches as $sw):
                        $cur = (string) (config_get('shop', $sw['key'], $sw['off']) ?? $sw['off']);
                        $checked = ($cur === $sw['on']);
                    ?>
                        <label class="sw-row">
                            <span class="sw-meta">
                                <span class="sw-title"><?= htmlspecialchars(panelShopT($sw['lbl']), ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="sw-key"><?= htmlspecialchars($sw['key'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                            <span class="sw-ctrl">
                                <input type="checkbox" name="sw_<?= htmlspecialchars($sw['key'], ENT_QUOTES, 'UTF-8') ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                                <span class="sw-track"></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="bc-grid">
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_f_minbulk'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="minbalancebuybulk" class="input mono" dir="ltr" value="<?= (int) $minBulk ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_f_cbextend'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="chashbackextend" min="0" max="100" class="input mono" dir="ltr" value="<?= (int) $cbExt ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_f_agentcb_n'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="agent_cb_n" min="0" max="100" class="input mono" dir="ltr" value="<?= (int) ($agentCb['n'] ?? 0) ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_f_agentcb_n2'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="agent_cb_n2" min="0" max="100" class="input mono" dir="ltr" value="<?= (int) ($agentCb['n2'] ?? 0) ?>">
                    </div>
                </div>
                <div style="margin-top:16px">
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </div>
        </div>
    </form>

<?php elseif ($tab === 'pay'):
    $minBal = $decodeJsonAssoc(config_get('pay', 'minbalance', '{"f":20000,"n":20000,"n2":20000}'));
    $maxBal = $decodeJsonAssoc(config_get('pay', 'maxbalance', '{"f":1000000,"n":1000000,"n2":1000000}'));
    $autoMode = (string) (config_get('pay', 'autoconfirm_mode', 'blacklist') ?? 'blacklist');
?>
    <form method="POST" class="ui-stack">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="action" value="save_pay">

        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= htmlspecialchars(panelShopT('bc_tab_pay'), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="card-subtitle"><?= htmlspecialchars(panelShopT('bc_secret_hint'), ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <a href="gateways.php" class="btn btn-ghost btn-sm"><?= icon('wallet', 14) ?> <?= htmlspecialchars(panelShopT('nav_gateways'), ENT_QUOTES, 'UTF-8') ?></a>
                    <button type="submit" class="btn btn-primary btn-sm"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </div>
            <div class="card-body">
                <div class="sw-grid" style="margin-bottom:20px">
                    <?php foreach ($paySwitches as $sw):
                        $cur = (string) (config_get('pay', $sw['key'], $sw['off']) ?? $sw['off']);
                        $checked = ($cur === $sw['on']);
                    ?>
                        <label class="sw-row">
                            <span class="sw-meta">
                                <span class="sw-title"><?= htmlspecialchars(panelShopT($sw['lbl']), ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="sw-key"><?= htmlspecialchars($sw['key'], ENT_QUOTES, 'UTF-8') ?></span>
                            </span>
                            <span class="sw-ctrl">
                                <input type="checkbox" name="sw_<?= htmlspecialchars($sw['key'], ENT_QUOTES, 'UTF-8') ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                                <span class="sw-track"></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="bc-grid" style="margin-bottom:20px">
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_p_cardnum'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="cardnumber" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) (config_get('pay', 'cardnumber', '') ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_p_cardname'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="namecard" class="input" value="<?= htmlspecialchars((string) (config_get('pay', 'namecard', '') ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_p_cartdirect'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="CartDirect" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) (config_get('pay', 'CartDirect', '') ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_p_cartcb'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" name="chashbackcart" min="0" max="100" class="input mono" dir="ltr" value="<?= (int) (config_get('pay', 'chashbackcart', 0) ?? 0) ?>">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_p_automode'), ENT_QUOTES, 'UTF-8') ?></label>
                        <select name="autoconfirm_mode" class="select">
                            <option value="blacklist" <?= $autoMode !== 'whitelist' ? 'selected' : '' ?>>blacklist</option>
                            <option value="whitelist" <?= $autoMode === 'whitelist' ? 'selected' : '' ?>>whitelist</option>
                        </select>
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('bc_p_walletaddr'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="walletaddress" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) (config_get('pay', 'walletaddress', '') ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>

                <div class="bc-grid" style="margin-bottom:20px">
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_p_minbal_f'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="minbal_f" class="input mono" dir="ltr" value="<?= (int) ($minBal['f'] ?? 20000) ?>"></div>
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_p_minbal_n'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="minbal_n" class="input mono" dir="ltr" value="<?= (int) ($minBal['n'] ?? 20000) ?>"></div>
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_p_minbal_n2'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="minbal_n2" class="input mono" dir="ltr" value="<?= (int) ($minBal['n2'] ?? 20000) ?>"></div>
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_p_maxbal_f'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="maxbal_f" class="input mono" dir="ltr" value="<?= (int) ($maxBal['f'] ?? 1000000) ?>"></div>
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_p_maxbal_n'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="maxbal_n" class="input mono" dir="ltr" value="<?= (int) ($maxBal['n'] ?? 1000000) ?>"></div>
                    <div class="field"><label><?= htmlspecialchars(panelShopT('bc_p_maxbal_n2'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="maxbal_n2" class="input mono" dir="ltr" value="<?= (int) ($maxBal['n2'] ?? 1000000) ?>"></div>
                </div>

                <div class="bc-grid">
                    <?php foreach ($paySecrets as $sf):
                        $cur = (string) (config_get('pay', $sf['key'], '') ?? '');
                        $hasVal = ($cur !== '' && $cur !== '0');
                    ?>
                        <div class="field">
                            <label>
                                <?= htmlspecialchars(panelShopT($sf['lbl']), ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($hasVal): ?><span class="badge badge-ok" style="margin-inline-start:6px"><?= htmlspecialchars(panelShopT('bc_configured'), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
                            </label>
                            <input type="password" name="<?= htmlspecialchars($sf['key'], ENT_QUOTES, 'UTF-8') ?>" class="input mono" dir="ltr" placeholder="<?= $hasVal ? '••••••••' : '' ?>" autocomplete="new-password">
                        </div>
                    <?php endforeach; ?>
                </div>

                <div style="margin-top:16px">
                    <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </div>
        </div>
    </form>

<?php elseif ($tab === 'channels'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_tab_channels'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:18px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_channel">
                    <div class="field" style="flex:1;min-width:180px;margin:0">
                        <label><?= htmlspecialchars(panelShopT('bc_ch_link'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="link" class="input mono" dir="ltr" placeholder="@mychannel" required>
                    </div>
                    <div class="field" style="flex:1;min-width:160px;margin:0">
                        <label><?= htmlspecialchars(panelShopT('bc_ch_remark'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="remark" class="input" placeholder="Official Channel">
                    </div>
                    <div class="field" style="flex:1;min-width:180px;margin:0">
                        <label><?= htmlspecialchars(panelShopT('bc_ch_join'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="text" name="linkjoin" class="input mono" dir="ltr" placeholder="https://t.me/...">
                    </div>
                    <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>

                <div class="tbl-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(panelShopT('bc_ch_link'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(panelShopT('bc_ch_remark'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(panelShopT('bc_ch_join'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th style="width:90px"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($channels)): ?>
                                <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($channels as $ch): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) ($ch['link'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) ($ch['remark'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) ($ch['linkjoin'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <form method="POST" style="margin:0">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="delete_channel">
                                            <input type="hidden" name="link" value="<?= htmlspecialchars((string) ($ch['link'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_topics_title'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_topics">
                    <div class="bc-grid">
                        <?php foreach ($topicKeys as $tk):
                            $tv = (string) (config_get('topic', $tk, '0') ?? '0');
                        ?>
                            <div class="field">
                                <label class="mono"><?= htmlspecialchars($tk, ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" name="topic_<?= htmlspecialchars($tk, ENT_QUOTES, 'UTF-8') ?>" class="input mono" dir="ltr" value="<?= (int) $tv ?>">
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div style="margin-top:16px">
                        <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'discounts'): ?>
    <div class="two-col">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('bc_gift_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_gift_code">
                    <div class="field" style="flex:1;min-width:110px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_code'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="code" class="input mono" dir="ltr" required></div>
                    <div class="field" style="flex:1;min-width:110px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_amount_pct'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="price" min="1" class="input mono" dir="ltr" required></div>
                    <div class="field" style="width:90px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_limit'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="limituse" min="1" value="1" class="input mono" dir="ltr"></div>
                    <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th><?= htmlspecialchars(panelShopT('bc_code'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('bc_amount_pct'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('bc_used'), ENT_QUOTES, 'UTF-8') ?></th><th></th></tr></thead>
                        <tbody>
                            <?php if (empty($giftCodes)): ?>
                                <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($giftCodes as $gc): ?>
                                <tr>
                                    <td class="mono"><strong><?= htmlspecialchars((string) $gc['code'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td class="mono"><?= number_format((int) $gc['price']) ?></td>
                                    <td class="mono"><?= (int) ($gc['limitused'] ?? 0) ?> / <?= (int) ($gc['limituse'] ?? 0) ?></td>
                                    <td>
                                        <form method="POST" style="margin:0">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="delete_gift_code">
                                            <input type="hidden" name="id" value="<?= (int) $gc['id'] ?>">
                                            <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('bc_sell_disc_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_sell_discount">
                    <div class="field" style="flex:1;min-width:110px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_code'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="codeDiscount" class="input mono" dir="ltr" required></div>
                    <div class="field" style="width:95px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_amount_pct'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="price" min="1" class="input mono" dir="ltr" required></div>
                    <div class="field" style="width:95px;margin:0">
                        <label>Type</label>
                        <select name="type" class="select"><option value="percent">%</option><option value="price">Fixed</option></select>
                    </div>
                    <div class="field" style="width:80px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_limit'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="limitDiscount" min="1" value="10" class="input mono" dir="ltr"></div>
                    <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th><?= htmlspecialchars(panelShopT('bc_code'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('bc_amount_pct'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('bc_used'), ENT_QUOTES, 'UTF-8') ?></th><th></th></tr></thead>
                        <tbody>
                            <?php if (empty($sellDiscounts)): ?>
                                <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($sellDiscounts as $sd): ?>
                                <tr>
                                    <td class="mono"><strong><?= htmlspecialchars((string) $sd['codeDiscount'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td class="mono"><?= number_format((int) $sd['price']) ?><?= ($sd['type'] ?? '') === 'percent' ? '%' : '' ?></td>
                                    <td class="mono"><?= (int) ($sd['usedDiscount'] ?? 0) ?> / <?= (int) ($sd['limitDiscount'] ?? 0) ?></td>
                                    <td>
                                        <form method="POST" style="margin:0">
                                            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="delete_sell_discount">
                                            <input type="hidden" name="id" value="<?= (int) $sd['id'] ?>">
                                            <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'admins'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('bc_admins_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_admin">
                    <div class="field" style="flex:1;min-width:140px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_admin_tgid'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="id_admin" class="input mono" dir="ltr" required></div>
                    <div class="field" style="flex:1;min-width:140px;margin:0"><label><?= htmlspecialchars(panelShopT('login_username'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="username" class="input mono" dir="ltr" required></div>
                    <div class="field" style="flex:1;min-width:150px;margin:0"><label><?= htmlspecialchars(panelShopT('login_password'), ENT_QUOTES, 'UTF-8') ?></label><input type="password" name="password" class="input" minlength="6" required autocomplete="new-password"></div>
                    <div class="field" style="width:150px;margin:0">
                        <label><?= htmlspecialchars(panelShopT('bc_admin_role'), ENT_QUOTES, 'UTF-8') ?></label>
                        <select name="rule" class="select">
                            <option value="administrator">administrator</option>
                            <option value="support">support</option>
                            <option value="seller">seller</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th><?= htmlspecialchars(panelShopT('bc_admin_tgid'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('login_username'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('bc_admin_role'), ENT_QUOTES, 'UTF-8') ?></th><th style="width:90px"></th></tr></thead>
                        <tbody>
                            <?php foreach ($adminsList as $ad): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $ad['id_admin'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><strong><?= htmlspecialchars((string) $ad['username'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><span class="badge <?= ($ad['rule'] ?? '') === 'administrator' ? 'badge-ok' : '' ?>"><?= htmlspecialchars((string) $ad['rule'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td>
                                        <?php if ($ad['username'] !== ($_SESSION['admin_user'] ?? '')): ?>
                                            <form method="POST" style="margin:0">
                                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="action" value="delete_admin">
                                                <input type="hidden" name="username" value="<?= htmlspecialchars((string) $ad['username'], ENT_QUOTES, 'UTF-8') ?>">
                                                <button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('bc_dept_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="card-body">
                    <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:14px">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="add_dept">
                        <div class="field" style="flex:1;min-width:130px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_ch_remark'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="name_departman" class="input" required></div>
                        <div class="field" style="flex:1;min-width:130px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_admin_tgid'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="idsupport" class="input mono" dir="ltr" required></div>
                        <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?></button>
                    </form>
                    <div class="tbl-wrap">
                        <table>
                            <tbody>
                                <?php if (empty($deptsList)): ?>
                                    <tr><td style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                                <?php else: foreach ($deptsList as $dp): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars((string) $dp['name_departman'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                        <td class="mono"><?= htmlspecialchars((string) $dp['idsupport'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td style="text-align:end">
                                            <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete_dept"><input type="hidden" name="id" value="<?= (int) $dp['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('bc_help_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="card-body">
                    <form method="POST" style="display:flex;flex-direction:column;gap:10px;margin-bottom:14px">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="add_help">
                        <div style="display:flex;gap:8px;flex-wrap:wrap">
                            <div class="field" style="flex:1;min-width:130px;margin:0"><label><?= htmlspecialchars(panelShopT('bc_os_name'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="name_os" class="input" placeholder="iOS / Android / Windows" required></div>
                            <div class="field" style="width:130px;margin:0"><label>Category</label><input type="text" name="category" class="input" value="general"></div>
                        </div>
                        <div class="field" style="margin:0"><label><?= htmlspecialchars(panelShopT('bc_desc'), ENT_QUOTES, 'UTF-8') ?></label><textarea name="Description_os" rows="2" class="textarea" required></textarea></div>
                        <button type="submit" class="btn btn-primary btn-sm" style="align-self:flex-start"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                    </form>
                    <div class="tbl-wrap">
                        <table>
                            <tbody>
                                <?php if (empty($helpList)): ?>
                                    <tr><td style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                                <?php else: foreach ($helpList as $hp): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars((string) $hp['name_os'], ENT_QUOTES, 'UTF-8') ?></strong><div style="font-size:.75rem;color:var(--mute)"><?= htmlspecialchars(mb_substr((string) $hp['Description_os'], 0, 80), ENT_QUOTES, 'UTF-8') ?></div></td>
                                        <td style="text-align:end">
                                            <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete_help"><input type="hidden" name="id" value="<?= (int) $hp['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form>
                                        </td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'broadcast'): ?>
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_bcast_title'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="card-subtitle">Active bot users: <strong class="mono"><?= number_format($activeUsersCount) ?></strong></div>
            </div>
        </div>
        <div class="card-body">
            <?php if (is_array($broadcastResult)): ?>
                <div class="notice notice-ok" style="margin-bottom:16px">
                    Sent: <strong><?= (int) $broadcastResult['sent'] ?></strong> · Failed: <strong><?= (int) $broadcastResult['failed'] ?></strong> · Next offset: <strong class="mono"><?= (int) $broadcastResult['next_offset'] ?></strong>
                </div>
            <?php endif; ?>
            <form method="POST" style="display:flex;flex-direction:column;gap:14px;max-width:720px">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="send_broadcast">
                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('bc_bcast_target'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="mode" id="bcastMode" class="select" onchange="document.getElementById('bcastSingleWrap').style.display=this.value==='single'?'':'none';document.getElementById('bcastOffsetWrap').style.display=this.value==='batch'?'':'none'">
                        <option value="single"><?= htmlspecialchars(panelShopT('bc_bcast_single'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="batch"><?= htmlspecialchars(panelShopT('bc_bcast_all'), ENT_QUOTES, 'UTF-8') ?></option>
                    </select>
                </div>
                <div class="field" id="bcastSingleWrap">
                    <label><?= htmlspecialchars(panelShopT('bc_admin_tgid'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="target_id" class="input mono" dir="ltr" placeholder="7062392497">
                </div>
                <div class="field" id="bcastOffsetWrap" style="display:none">
                    <label>Batch Offset</label>
                    <input type="number" name="offset" min="0" value="<?= (int) ($broadcastResult['next_offset'] ?? 0) ?>" class="input mono" dir="ltr">
                </div>
                <div class="field">
                    <label><?= htmlspecialchars(panelShopT('bc_bcast_msg'), ENT_QUOTES, 'UTF-8') ?></label>
                    <textarea name="message" rows="5" class="textarea" required></textarea>
                </div>
                <button type="submit" class="btn btn-primary" style="align-self:flex-start"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_bcast_send'), ENT_QUOTES, 'UTF-8') ?></button>
            </form>
        </div>
    </div>

<?php elseif ($tab === 'cron'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_cron_sw_title'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_cron">
                    <div class="sw-grid">
                        <?php foreach ($cronSwitchKeys as $ck => $clbl):
                            $checked = array_key_exists($ck, $cronStatus)
                                ? !empty($cronStatus[$ck])
                                : in_array($ck, $cronDefaultOnKeys, true);
                        ?>
                            <label class="sw-row">
                                <span class="sw-meta">
                                    <span class="sw-title"><?= htmlspecialchars(panelShopT($clbl), ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="sw-key">cron_status.<?= htmlspecialchars($ck, ENT_QUOTES, 'UTF-8') ?></span>
                                </span>
                                <span class="sw-ctrl">
                                    <input type="checkbox" name="cron_<?= htmlspecialchars($ck, ENT_QUOTES, 'UTF-8') ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                                    <span class="sw-track"></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div style="margin-top:16px">
                        <button type="submit" class="btn btn-primary"><?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('bc_cron_list_title'), ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="tbl-wrap">
                <table>
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars(panelShopT('bc_job'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(panelShopT('bc_schedule'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(panelShopT('bc_desc'), ENT_QUOTES, 'UTF-8') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($cronJobs)): ?>
                            <tr><td colspan="3" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($cronJobs as $j): ?>
                            <tr>
                                <td class="mono"><strong><?= htmlspecialchars((string) ($j['job'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td class="mono"><span class="badge"><?= htmlspecialchars((string) ($j['schedule'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td><?= htmlspecialchars((string) ($j['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
