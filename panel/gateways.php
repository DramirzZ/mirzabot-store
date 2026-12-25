<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

$gatewayDefs = [
    'tetrapay' => [
        'title' => $panelLang === 'fa' ? '💳 تتراپی (TetraPay v1)' : '💳 TetraPay v1',
        'desc' => $panelLang === 'fa' ? 'درگاه آنلاین + کارت‌به‌کارت هوشمند با وبهوک HMAC-SHA256 و حالت Sandbox' : 'Online gateway + smart card-to-card with HMAC-SHA256 webhook & Sandbox mode',
        'status_key' => 'tetrapay_status', 'on' => 'ontetrapay', 'off' => 'offtetrapay',
        'webhook' => 'https://' . $domainhosts . '/payment/tetrapay_webhook.php',
        'fields' => [
            ['key' => 'tetrapay_api_key', 'label' => 'Bearer API Key', 'type' => 'password'],
            ['key' => 'tetrapay_webhook_secret', 'label' => 'Webhook Secret (whsec_...)', 'type' => 'password'],
            ['key' => 'tetrapay_sandbox', 'label' => $panelLang === 'fa' ? 'حالت Sandbox (1 = فعال، 0 = غیرفعال)' : 'Sandbox Mode (1 = enabled, 0 = disabled)', 'type' => 'select', 'options' => ['0' => $panelLang === 'fa' ? 'Production (واقعی)' : 'Production (Live)', '1' => $panelLang === 'fa' ? 'Sandbox (تست)' : 'Sandbox (Test)']],
            ['key' => 'chashbacktetrapay', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalancetetrapay', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalancetetrapay', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
        ],
    ],
    'zarinpal' => [
        'title' => $panelLang === 'fa' ? '💳 زرین‌پال (ZarinPal)' : '💳 ZarinPal',
        'desc' => $panelLang === 'fa' ? 'درگاه پرداخت آنلاین ریالی زرین‌پال' : 'ZarinPal IRR online payment gateway',
        'status_key' => 'zarinpalstatus', 'on' => 'onzarinpal', 'off' => 'offzarinpal',
        'fields' => [
            ['key' => 'merchant_zarinpal', 'label' => 'Merchant ID', 'type' => 'text'],
            ['key' => 'chashbackzarinpal', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalancezarinpal', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalancezarinpal', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
        ],
    ],
    'variza' => [
        'title' => $panelLang === 'fa' ? '💳 واریزا (Variza)' : '💳 Variza',
        'desc' => $panelLang === 'fa' ? 'کارت‌به‌کارت خودکار با تأیید آنی وبهوک' : 'Automated card-to-card with instant webhook verification',
        'status_key' => 'variza_status', 'on' => 'onvariza', 'off' => 'offvariza',
        'webhook' => 'https://' . $domainhosts . '/payment/variza_webhook.php',
        'fields' => [
            ['key' => 'variza_api_token', 'label' => 'API Token', 'type' => 'password'],
            ['key' => 'variza_webhook_secret', 'label' => 'Webhook Secret', 'type' => 'password'],
            ['key' => 'chashbackvariza', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalancevariza', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalancevariza', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
        ],
    ],
    'aqayepardakht' => [
        'title' => $panelLang === 'fa' ? '💳 آقای پرداخت (AqayePardakht)' : '💳 AqayePardakht',
        'desc' => $panelLang === 'fa' ? 'درگاه پرداخت آنلاین ریالی' : 'IRR online payment gateway',
        'status_key' => 'statusaqayepardakht', 'on' => 'onaqayepardakht', 'off' => 'offaqayepardakht',
        'fields' => [
            ['key' => 'merchant_id_aqayepardakht', 'label' => 'PIN / Merchant ID', 'type' => 'text'],
            ['key' => 'chashbackaqayepardakht', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalanceaqayepardakht', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalanceaqayepardakht', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
        ],
    ],
    'nowpayment' => [
        'title' => $panelLang === 'fa' ? '🪙 NOWPayments (ارز دیجیتال)' : '🪙 NOWPayments (Crypto)',
        'desc' => $panelLang === 'fa' ? 'پرداخت خودکار با USDT، TRX، BTC و بیش از ۱۰۰ رمزارز' : 'Automated payment via USDT, TRX, BTC & 100+ cryptocurrencies',
        'status_key' => 'statusnowpayment', 'on' => '1', 'off' => '0',
        'fields' => [
            ['key' => 'api_key_nowpayment', 'label' => 'NOWPayments API Key', 'type' => 'password'],
            ['key' => 'chashbacknowpayment', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalancenowpayment', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalancenowpayment', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
        ],
    ],
    'card' => [
        'title' => $panelLang === 'fa' ? '🏦 کارت‌به‌کارت دستی' : '🏦 Manual Card-to-Card',
        'desc' => $panelLang === 'fa' ? 'ارسال رسید توسط کاربر و تأیید دستی توسط ادمین' : 'User uploads receipt and admin approves manually',
        'status_key' => 'Cartstatus', 'on' => 'oncard', 'off' => 'offcard',
        'fields' => [
            ['key' => 'chashbackcart', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalancecart', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalancecart', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
        ],
    ],
    'star' => [
        'title' => '⭐ Telegram Stars',
        'desc' => $panelLang === 'fa' ? 'پرداخت مستقیم درون تلگرام با استارز' : 'Direct in-app Telegram Stars payment',
        'status_key' => 'statusstar', 'on' => '1', 'off' => '0',
        'fields' => [
            ['key' => 'chashbackstar', 'label' => $panelLang === 'fa' ? 'کش‌بک (%)' : 'Cashback (%)', 'type' => 'number'],
            ['key' => 'minbalancestar', 'label' => $panelLang === 'fa' ? 'حداقل مبلغ (تومان)' : 'Min Amount (Toman)', 'type' => 'number'],
            ['key' => 'maxbalancestar', 'label' => $panelLang === 'fa' ? 'حداکثر مبلغ (تومان)' : 'Max Amount (Toman)', 'type' => 'number'],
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
                    });
                }
            }
            flash('success', $panelLang === 'fa'
                ? ($notified > 0 ? "وضعیت درگاه تغییر کرد (اطلاع‌رسانی لیست انتظار: {$notified} کاربر)." : 'وضعیت درگاه تغییر کرد.')
                : ($notified > 0 ? "Gateway status updated (waitlist notified: {$notified} users)." : 'Gateway status updated.'));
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
            flash('success', $panelLang === 'fa'
                ? ('تنظیمات درگاه ' . $def['title'] . ' ذخیره شد.')
                : ($def['title'] . ' gateway settings saved.'));
        }
    } elseif ($action === 'save_custom_gateway') {
        $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim((string) ($_POST['cg_slug'] ?? ''))));
        $name = trim((string) ($_POST['cg_name'] ?? ''));
        $apiUrl = trim((string) ($_POST['cg_api_url'] ?? ''));
        $apiKey = trim((string) ($_POST['cg_api_key'] ?? ''));
        $whSec = trim((string) ($_POST['cg_webhook_secret'] ?? ''));
        $tpl = trim((string) ($_POST['cg_payload_template'] ?? '{"amount": "{amount}", "order_id": "{order_id}", "callback_url": "{callback_url}"}'));
        $urlKey = trim((string) ($_POST['cg_response_url_key'] ?? 'payment_url')) ?: 'payment_url';
        $minAmt = max(0, (int) ($_POST['cg_min_amount'] ?? 0));
        $maxAmt = max(0, (int) ($_POST['cg_max_amount'] ?? 0));
        require_once __DIR__ . '/../core/SecurityAuth.php';
        if ($slug !== '' && $name !== '' && security_is_safe_public_url($apiUrl)) {
            $pdo->prepare("
                INSERT INTO custom_gateways (slug, name, api_url, api_key, webhook_secret, payload_template, response_url_key, min_amount, max_amount, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE name=VALUES(name), api_url=VALUES(api_url), api_key=IF(VALUES(api_key)='', api_key, VALUES(api_key)),
                webhook_secret=IF(VALUES(webhook_secret)='', webhook_secret, VALUES(webhook_secret)), payload_template=VALUES(payload_template),
                response_url_key=VALUES(response_url_key), min_amount=VALUES(min_amount), max_amount=VALUES(max_amount)
            ")->execute([$slug, $name, $apiUrl, $apiKey, $whSec, $tpl, $urlKey, $minAmt, $maxAmt]);
            flash('success', $panelLang === 'fa'
                ? 'قالب درگاه سفارشی ذخیره شد (غیرفعال تا زمان اتصال به checkout).'
                : 'Custom gateway template saved (disabled until wired to checkout).');
        } else {
            flash('error', $panelLang === 'fa'
                ? 'شناسه، نام و آدرس عمومی امن (غیرخصوصی/غیرداخلی) الزامی است.'
                : 'Slug, display name, and a safe public (non-private/non-internal) URL are required.');
        }
    } elseif ($action === 'delete_custom_gateway') {
        $cid = (int) ($_POST['cg_id'] ?? 0);
        if ($cid > 0) {
            $pdo->prepare("DELETE FROM custom_gateways WHERE id = ? LIMIT 1")->execute([$cid]);
            flash('success', $panelLang === 'fa' ? 'درگاه سفارشی حذف شد.' : 'Custom gateway deleted.');
        }
    }
    header('Location: gateways.php');
    exit;
}

$customGateways = [];
try {
    $customGateways = $pdo->query("SELECT * FROM custom_gateways ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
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
                                        placeholder="<?= ($curVal !== '' && $curVal !== '0') ? ($panelLang === 'fa' ? '•••• (تنظیم شده — برای تغییر وارد کنید)' : '•••• (configured — enter to change)') : ($panelLang === 'fa' ? 'وارد کنید...' : 'Enter...') ?>"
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

<div class="card" style="margin-top:20px">
    <div class="card-head">
        <div>
            <div class="card-title">🧩 <?= $panelLang === 'fa' ? 'قالب درگاه سفارشی (آزمایشی / غیرفعال در ربات)' : 'Custom Gateway Template (Draft / Disabled in Checkout)' ?></div>
            <div class="card-subtitle"><?= $panelLang === 'fa' ? 'ذخیره قالب API/وب‌هوک برای درگاه‌های جدید (تا زمان اتصال اختصاصی، به‌صورت غیرفعال نگهداری می‌شود)' : 'Store custom API/webhook templates (kept disabled in checkout until wired)' ?></div>
        </div>
    </div>
    <div class="card-body">
        <form method="POST" class="ui-stack">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save_custom_gateway">
            <div class="bc-grid">
                <div class="field"><label>Slug (a-z0-9_-)</label><input type="text" name="cg_slug" class="input mono" dir="ltr" required placeholder="mygateway"></div>
                <div class="field"><label>Display Name</label><input type="text" name="cg_name" class="input" required placeholder="<?= $panelLang === 'fa' ? 'درگاه اختصاصی' : 'Custom Gateway' ?>"></div>
                <div class="field"><label>API Endpoint URL</label><input type="url" name="cg_api_url" class="input mono" dir="ltr" required placeholder="https://api.example.com/pay"></div>
                <div class="field"><label>API Key / Bearer</label><input type="password" name="cg_api_key" class="input mono" dir="ltr"></div>
                <div class="field"><label>Webhook Secret</label><input type="password" name="cg_webhook_secret" class="input mono" dir="ltr"></div>
                <div class="field"><label>Response URL JSON Key</label><input type="text" name="cg_response_url_key" class="input mono" dir="ltr" value="payment_url"></div>
                <div class="field"><label>Min Amount (Toman)</label><input type="number" name="cg_min_amount" class="input mono" dir="ltr" value="20000"></div>
                <div class="field"><label>Max Amount (Toman)</label><input type="number" name="cg_max_amount" class="input mono" dir="ltr" value="10000000"></div>
            </div>
            <div class="field" style="margin-top:10px">
                <label>Payload JSON Template</label>
                <textarea name="cg_payload_template" rows="2" class="input mono" dir="ltr">{"amount":"{amount}","order_id":"{order_id}","callback_url":"{callback_url}"}</textarea>
            </div>
            <div style="margin-top:12px"><button type="submit" class="btn btn-primary btn-sm">➕ <?= $panelLang === 'fa' ? 'ذخیره درگاه سفارشی' : 'Save Custom Gateway' ?></button></div>
        </form>
        <?php if (!empty($customGateways)): ?>
            <div class="tbl-wrap" style="margin-top:16px">
                <table class="tbl-sm">
                    <thead><tr><th>Slug</th><th>Name</th><th>API URL</th><th>Limits</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php foreach ($customGateways as $cg): ?>
                            <tr>
                                <td class="cm"><?= htmlspecialchars((string) $cg['slug'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) $cg['name'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="cm"><?= htmlspecialchars((string) $cg['api_url'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="cn"><?= number_format((int) $cg['min_amount']) ?> – <?= number_format((int) $cg['max_amount']) ?></td>
                                <td>
                                    <form method="POST" style="display:inline">
                                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete_custom_gateway">
                                        <input type="hidden" name="cg_id" value="<?= (int) $cg['id'] ?>">
                                        <button type="submit" class="btn btn-no btn-sm">🗑</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
