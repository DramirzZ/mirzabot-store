<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

$gatewayDefs = [
    'tetrapay' => [
        'title' => '💳 تتراپی (TetraPay v1)',
        'desc' => 'درگاه آنلاین + کارت‌به‌کارت هوشمند با وبهوک HMAC-SHA256 و حالت Sandbox',
        'status_key' => 'tetrapay_status', 'on' => 'ontetrapay', 'off' => 'offtetrapay',
        'webhook' => 'https://' . $domainhosts . '/payment/tetrapay_webhook.php',
        'fields' => [
            ['key' => 'tetrapay_api_key', 'label' => 'Bearer API Key', 'type' => 'password'],
            ['key' => 'tetrapay_webhook_secret', 'label' => 'Webhook Secret (whsec_...)', 'type' => 'password'],
            ['key' => 'tetrapay_sandbox', 'label' => 'حالت Sandbox (1 = فعال، 0 = غیرفعال)', 'type' => 'select', 'options' => ['0' => 'Production (واقعی)', '1' => 'Sandbox (تست)']],
            ['key' => 'chashbacktetrapay', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalancetetrapay', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalancetetrapay', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
    'zarinpal' => [
        'title' => '💳 زرین‌پال (ZarinPal)',
        'desc' => 'درگاه پرداخت آنلاین ریالی زرین‌پال',
        'status_key' => 'zarinpalstatus', 'on' => 'onzarinpal', 'off' => 'offzarinpal',
        'fields' => [
            ['key' => 'merchant_zarinpal', 'label' => 'Merchant ID', 'type' => 'text'],
            ['key' => 'chashbackzarinpal', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalancezarinpal', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalancezarinpal', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
    'variza' => [
        'title' => '💳 واریزا (Variza)',
        'desc' => 'کارت‌به‌کارت خودکار با تأیید آنی وبهوک',
        'status_key' => 'variza_status', 'on' => 'onvariza', 'off' => 'offvariza',
        'webhook' => 'https://' . $domainhosts . '/payment/variza_webhook.php',
        'fields' => [
            ['key' => 'variza_api_token', 'label' => 'API Token', 'type' => 'password'],
            ['key' => 'variza_webhook_secret', 'label' => 'Webhook Secret', 'type' => 'password'],
            ['key' => 'chashbackvariza', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalancevariza', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalancevariza', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
    'aqayepardakht' => [
        'title' => '💳 آقای پرداخت (AqayePardakht)',
        'desc' => 'درگاه پرداخت آنلاین ریالی',
        'status_key' => 'statusaqayepardakht', 'on' => 'onaqayepardakht', 'off' => 'offaqayepardakht',
        'fields' => [
            ['key' => 'merchant_id_aqayepardakht', 'label' => 'PIN / Merchant ID', 'type' => 'text'],
            ['key' => 'chashbackaqayepardakht', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalanceaqayepardakht', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalanceaqayepardakht', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
    'nowpayment' => [
        'title' => '🪙 NOWPayments (ارز دیجیتال)',
        'desc' => 'پرداخت خودکار با USDT، TRX، BTC و بیش از ۱۰۰ رمزارز',
        'status_key' => 'statusnowpayment', 'on' => '1', 'off' => '0',
        'fields' => [
            ['key' => 'api_key_nowpayment', 'label' => 'NOWPayments API Key', 'type' => 'password'],
            ['key' => 'chashbacknowpayment', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalancenowpayment', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalancenowpayment', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
    'card' => [
        'title' => '🏦 کارت‌به‌کارت دستی',
        'desc' => 'ارسال رسید توسط کاربر و تأیید دستی توسط ادمین',
        'status_key' => 'Cartstatus', 'on' => 'oncard', 'off' => 'offcard',
        'fields' => [
            ['key' => 'chashbackcart', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalancecart', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalancecart', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
    'star' => [
        'title' => '⭐ Telegram Stars',
        'desc' => 'پرداخت مستقیم درون تلگرام با استارز',
        'status_key' => 'statusstar', 'on' => '1', 'off' => '0',
        'fields' => [
            ['key' => 'chashbackstar', 'label' => 'کش‌بک (%)', 'type' => 'number'],
            ['key' => 'minbalancestar', 'label' => 'حداقل مبلغ (تومان)', 'type' => 'number'],
            ['key' => 'maxbalancestar', 'label' => 'حداکثر مبلغ (تومان)', 'type' => 'number'],
        ],
    ],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $gwKey = (string) ($_POST['gateway'] ?? '');
    $action = (string) ($_POST['action'] ?? 'save');

    if (isset($gatewayDefs[$gwKey])) {
        $def = $gatewayDefs[$gwKey];
        if ($action === 'toggle') {
            $cur = (string) getPaySettingValue($def['status_key'], $def['off']);
            $next = ($cur === $def['on']) ? $def['off'] : $def['on'];
            config_set('pay', $def['status_key'], $next);
            $notified = 0;
            if ($cur !== $def['on'] && $next === $def['on'] && is_file(__DIR__ . '/../core/BillingService.php')) {
                require_once __DIR__ . '/../core/BillingService.php';
                $botTok = (string) ($APIKEY ?? '');
                if ($botTok !== '') {
                    $notified = billing_notify_gateway_waitlist($pdo, $gwKey, (string) $def['title'], static function (string $uid, string $txt) use ($botTok): void {
                        $ch = curl_init("https://api.telegram.org/bot{$botTok}/sendMessage");
                        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 5, CURLOPT_POSTFIELDS => ['chat_id' => $uid, 'text' => $txt, 'parse_mode' => 'HTML']]);
                        curl_exec($ch);
                        curl_close($ch);
                    });
                }
            }
            flash('success', $notified > 0 ? "وضعیت درگاه تغییر کرد (اطلاع‌رسانی لیست انتظار: {$notified} کاربر)." : 'وضعیت درگاه تغییر کرد.');
        } elseif ($action === 'save') {
            $prev = (string) getPaySettingValue($def['status_key'], $def['off']);
            $enabled = !empty($_POST['enabled']) ? $def['on'] : $def['off'];
            config_set('pay', $def['status_key'], $enabled);
            if ($prev !== $def['on'] && $enabled === $def['on'] && is_file(__DIR__ . '/../core/BillingService.php')) {
                require_once __DIR__ . '/../core/BillingService.php';
                $botTok = (string) ($APIKEY ?? '');
                if ($botTok !== '') {
                    billing_notify_gateway_waitlist($pdo, $gwKey, (string) $def['title'], static function (string $uid, string $txt) use ($botTok): void {
                        $ch = curl_init("https://api.telegram.org/bot{$botTok}/sendMessage");
                        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 5, CURLOPT_POSTFIELDS => ['chat_id' => $uid, 'text' => $txt, 'parse_mode' => 'HTML']]);
                        curl_exec($ch);
                        curl_close($ch);
                    });
                }
            }
            foreach ($def['fields'] as $f) {
                $val = trim((string) ($_POST['f_' . $f['key']] ?? ''));
                // For password fields, leave existing secret intact if left blank
                if ($f['type'] === 'password' && $val === '') {
                    continue;
                }
                config_set('pay', $f['key'], $val);
            }
            flash('success', 'تنظیمات درگاه ' . $def['title'] . ' ذخیره شد.');
        }
    }
    header('Location: gateways.php');
    exit;
}

$pageTitle = panelShopT('gw_title');
$pageLede = panelShopT('gw_lede');
$activeNav = 'gateways';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="two-col">
    <?php foreach ($gatewayDefs as $gwKey => $def):
        $isOn = ((string) getPaySettingValue($def['status_key'], $def['off'])) === $def['on'];
    ?>
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= htmlspecialchars($def['title']) ?></div>
                    <div class="card-subtitle"><?= htmlspecialchars($def['desc']) ?></div>
                </div>
                <form method="POST" style="display:inline">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="gateway" value="<?= $gwKey ?>">
                    <input type="hidden" name="action" value="toggle">
                    <button type="submit" class="tag <?= $isOn ? 'tag-ok' : 'tag-plain' ?>" style="border:0;cursor:pointer">
                        <?= htmlspecialchars($isOn ? panelShopT('ui_enabled') : panelShopT('ui_disabled'), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                </form>
            </div>
            <div class="card-body">
                <?php if (!empty($def['webhook'])): ?>
                    <div style="margin-bottom:14px;padding:10px 12px;border-radius:8px;background:var(--sf2);border:1px solid var(--bd);font-size:.76rem">
                        <div style="color:var(--mute);margin-bottom:4px">🌐 Webhook URL:</div>
                        <code style="word-break:break-all;color:var(--ac)"><?= htmlspecialchars($def['webhook']) ?></code>
                    </div>
                <?php endif; ?>

                <form method="POST" style="display:flex;flex-direction:column;gap:12px">
                    <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
                    <input type="hidden" name="gateway" value="<?= $gwKey ?>">
                    <input type="hidden" name="action" value="save">

                    <label class="sw-row" style="margin-bottom:4px">
                        <span class="sw-title"><?= htmlspecialchars(panelShopT('gw_enable_lbl'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="sw-ctrl">
                            <input type="checkbox" name="enabled" value="1" <?= $isOn ? 'checked' : '' ?>>
                            <span class="sw-track"></span>
                        </span>
                    </label>

                    <div class="form-grid">
                        <?php foreach ($def['fields'] as $f):
                            $curVal = (string) getPaySettingValue($f['key'], '');
                            $isFull = in_array($f['type'], ['password', 'text', 'select'], true);
                        ?>
                            <div class="field <?= $isFull ? 'full' : '' ?>">
                                <label><?= htmlspecialchars($f['label']) ?></label>
                                <?php if ($f['type'] === 'select'): ?>
                                    <select name="f_<?= $f['key'] ?>" class="select">
                                        <?php foreach ($f['options'] as $ov => $ol): ?>
                                            <option value="<?= htmlspecialchars($ov) ?>" <?= $curVal === (string) $ov ? 'selected' : '' ?>><?= htmlspecialchars($ol) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php elseif ($f['type'] === 'password'): ?>
                                    <input type="password" name="f_<?= $f['key'] ?>" class="input" dir="ltr"
                                        placeholder="<?= ($curVal !== '' && $curVal !== '0') ? '•••• (تنظیم شده — برای تغییر وارد کنید)' : 'وارد کنید...' ?>"
                                        autocomplete="new-password">
                                <?php else: ?>
                                    <input type="<?= $f['type'] ?>" name="f_<?= $f['key'] ?>" class="input" dir="ltr"
                                        value="<?= htmlspecialchars($curVal === '0' && $f['type'] === 'text' ? '' : $curVal) ?>">
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm" style="align-self:flex-start">
                        <?= icon('check', 14) ?> <?= htmlspecialchars(panelShopT('ui_save_settings'), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                </form>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
