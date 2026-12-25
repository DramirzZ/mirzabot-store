<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../core/GrowthService.php';
require_once __DIR__ . '/../core/ReceiptAutoMatcher.php';
require_auth();

$validTabs = ['campaigns', 'referrals', 'receipts', 'hygiene'];
$tab = (string) ($_GET['tab'] ?? 'campaigns');
if (!in_array($tab, $validTabs, true)) {
    $tab = 'campaigns';
}

$inactiveDays = max(14, min(730, (int) ($_GET['days'] ?? $_POST['inactive_days'] ?? 90)));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');

    try {
        if ($action === 'add_campaign') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) ($_POST['slug'] ?? '')));
            $spend = max(0, (int) ($_POST['spend_toman'] ?? 0));
            $chUrl = trim((string) ($_POST['channel_url'] ?? ''));
            if ($name !== '' && $slug !== '') {
                $pdo->prepare("INSERT INTO ad_campaigns (slug, name, spend_toman, channel_url, is_active) VALUES (?, ?, ?, ?, 1)")
                    ->execute([$slug, $name, $spend, $chUrl]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: growth.php?tab=campaigns');
            exit;
        }

        if ($action === 'delete_campaign') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $pdo->prepare("DELETE FROM ad_campaigns WHERE id = ? LIMIT 1")->execute([$id]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: growth.php?tab=campaigns');
            exit;
        }

        if ($action === 'save_ref_levels') {
            config_set('setting', 'ref_l1_pct', (string) max(0, min(50, (int) ($_POST['ref_l1_pct'] ?? 10))));
            config_set('setting', 'ref_l2_pct', (string) max(0, min(30, (int) ($_POST['ref_l2_pct'] ?? 4))));
            config_set('setting', 'ref_l3_pct', (string) max(0, min(20, (int) ($_POST['ref_l3_pct'] ?? 2))));
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: growth.php?tab=referrals');
            exit;
        }

        if ($action === 'add_contest') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $prize = trim((string) ($_POST['prize_pool'] ?? ''));
            $days = max(1, min(90, (int) ($_POST['duration_days'] ?? 14)));
            if ($title !== '') {
                $now = time();
                $pdo->prepare("INSERT INTO referral_contests (title, starts_at, ends_at, prize_pool, status) VALUES (?, ?, ?, ?, 'active')")
                    ->execute([$title, $now, $now + ($days * 86400), $prize]);
                flash('success', panelShopT('bc_saved_ok'));
            }
            header('Location: growth.php?tab=referrals');
            exit;
        }

        if ($action === 'create_gift_sub') {
            $prodCode = trim((string) ($_POST['product_code'] ?? ''));
            $prod = db_fetch($pdo, "SELECT code_product, Location FROM product WHERE code_product = ? LIMIT 1", [$prodCode]);
            if ($prod) {
                $res = growth_create_gift_sub($pdo, '0', (string) $prod['code_product'], (string) $prod['Location'], 0);
                if (!empty($res['ok'])) {
                    flash('success', 'Gift Code Created: ' . $res['code']);
                }
            }
            header('Location: growth.php?tab=referrals');
            exit;
        }

        if ($action === 'save_receipt_cfg') {
            $sec = trim((string) ($_POST['sms_webhook_secret'] ?? ''));
            if ($sec !== '') {
                config_set('setting', 'sms_webhook_secret', $sec);
            }
            $ocrKey = trim((string) ($_POST['receipt_ocr_api_key'] ?? ''));
            if ($ocrKey !== '') {
                config_set('setting', 'receipt_ocr_api_key', $ocrKey);
            }
            config_set('setting', 'receipt_ocr_endpoint', trim((string) ($_POST['receipt_ocr_endpoint'] ?? '')));
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: growth.php?tab=receipts');
            exit;
        }

        if ($action === 'save_hygiene') {
            config_set('setting', 'onboard_nudge_enabled', !empty($_POST['onboard_nudge_enabled']) ? '1' : '0');
            flash('success', panelShopT('bc_saved_ok'));
            header('Location: growth.php?tab=hygiene&days=' . $inactiveDays);
            exit;
        }

        if ($action === 'prune_inactive') {
            $deleted = growth_prune_inactive_users($pdo, $inactiveDays, (string) ($_SESSION['admin_user'] ?? 'admin'));
            flash('success', "Pruned {$deleted} inactive zero-balance users.");
            header('Location: growth.php?tab=hygiene&days=' . $inactiveDays);
            exit;
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
        header('Location: growth.php?tab=' . urlencode($tab));
        exit;
    }
}

$botUser = ltrim((string) ($usernamebot ?? ''), '@');
$campaigns = $tab === 'campaigns' ? growth_campaign_metrics($pdo) : [];

$giftsList = $contests = $leaderboard = $products = [];
if ($tab === 'referrals') {
    try { $giftsList = db_fetchAll($pdo, "SELECT * FROM gift_subscriptions ORDER BY id DESC LIMIT 30"); } catch (Throwable $e) {}
    try { $contests = db_fetchAll($pdo, "SELECT * FROM referral_contests ORDER BY id DESC LIMIT 10"); } catch (Throwable $e) {}
    try { $products = db_fetchAll($pdo, "SELECT code_product, name_product, Location FROM product ORDER BY id DESC LIMIT 80"); } catch (Throwable $e) {}
    if (!empty($contests[0])) {
        $leaderboard = growth_contest_leaderboard($pdo, (int) $contests[0]['starts_at'], (int) $contests[0]['ends_at'], 10);
    }
}

$receiptMatches = $recentInvoices = [];
if ($tab === 'receipts') {
    try { $receiptMatches = db_fetchAll($pdo, "SELECT * FROM receipt_matches ORDER BY id DESC LIMIT 40"); } catch (Throwable $e) {}
    try { $recentInvoices = db_fetchAll($pdo, "SELECT id_invoice, id_user, username, name_product, price_product, Status FROM invoice ORDER BY time_sell DESC LIMIT 15"); } catch (Throwable $e) {}
}

$inactivePreview = $tab === 'hygiene' ? growth_preview_inactive_users($pdo, $inactiveDays) : 0;

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
$host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$smsHookUrl = $scheme . '://' . $host . '/api/sms_hook';

$pageTitle = panelShopT('gr_title');
$pageLede = panelShopT('gr_lede');
$activeNav = 'growth';
include __DIR__ . '/inc/layout_head.php';
?>

<div class="bc-tabs">
    <a href="?tab=campaigns" class="bc-tab <?= $tab === 'campaigns' ? 'active' : '' ?>"><?= icon('chart', 14) ?><span><?= htmlspecialchars(panelShopT('gr_tab_campaigns'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=referrals" class="bc-tab <?= $tab === 'referrals' ? 'active' : '' ?>"><?= icon('users', 14) ?><span><?= htmlspecialchars(panelShopT('gr_tab_referrals'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=receipts" class="bc-tab <?= $tab === 'receipts' ? 'active' : '' ?>"><?= icon('invoice', 14) ?><span><?= htmlspecialchars(panelShopT('gr_tab_receipts'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="?tab=hygiene" class="bc-tab <?= $tab === 'hygiene' ? 'active' : '' ?>"><?= icon('settings', 14) ?><span><?= htmlspecialchars(panelShopT('gr_tab_hygiene'), ENT_QUOTES, 'UTF-8') ?></span></a>
</div>

<?php if ($tab === 'campaigns'): ?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('gr_add_camp'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="add_campaign">
                    <div class="field" style="flex:1;min-width:160px;margin:0"><label><?= htmlspecialchars(panelShopT('gr_camp_name'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="name" class="input" required></div>
                    <div class="field" style="width:150px;margin:0"><label><?= htmlspecialchars(panelShopT('gr_camp_slug'), ENT_QUOTES, 'UTF-8') ?></label><input type="text" name="slug" class="input mono" dir="ltr" placeholder="tg_ads_1" required></div>
                    <div class="field" style="width:150px;margin:0"><label><?= htmlspecialchars(panelShopT('gr_camp_spend'), ENT_QUOTES, 'UTF-8') ?></label><input type="number" name="spend_toman" min="0" value="0" class="input mono" dir="ltr"></div>
                    <div class="field" style="flex:1;min-width:160px;margin:0"><label>Channel URL</label><input type="text" name="channel_url" class="input mono" dir="ltr" placeholder="@channel"></div>
                    <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th>Campaign</th><th>Deep Link</th><th>Signups</th><th>Buyers (Conv%)</th><th>Revenue</th><th>Spend</th><th>CPA</th><th>ROI</th><th></th></tr></thead>
                    <tbody>
                        <?php if (empty($campaigns)): ?>
                            <tr><td colspan="9" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                        <?php else: foreach ($campaigns as $c):
                            $deepLink = ($botUser !== '' ? "https://t.me/{$botUser}" : 'https://t.me/YOUR_BOT') . '?start=cmp_' . $c['slug'];
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?></strong><div class="mono" style="font-size:.72rem;color:var(--mute)"><?= htmlspecialchars($c['slug'], ENT_QUOTES, 'UTF-8') ?></div></td>
                                <td class="mono" style="font-size:.74rem"><code><?= htmlspecialchars($deepLink, ENT_QUOTES, 'UTF-8') ?></code></td>
                                <td class="mono"><?= number_format($c['signups']) ?></td>
                                <td class="mono"><?= number_format($c['buyers']) ?> <small style="color:var(--mute)">(<?= $c['conversion_pct'] ?>%)</small></td>
                                <td class="mono"><?= number_format($c['revenue']) ?></td>
                                <td class="mono"><?= number_format($c['spend_toman']) ?></td>
                                <td class="mono"><?= number_format($c['cpa']) ?></td>
                                <td class="mono"><span class="badge <?= $c['roi_pct'] >= 0 ? 'badge-ok' : 'badge-no' ?>"><?= $c['roi_pct'] ?>%</span></td>
                                <td>
                                    <form method="POST" style="margin:0"><input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="delete_campaign"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><button type="submit" class="btn btn-ghost btn-sm" style="color:var(--no)"><?= htmlspecialchars(panelShopT('bc_delete'), ENT_QUOTES, 'UTF-8') ?></button></form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'referrals'): ?>
    <div class="ui-stack">
        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('gr_ref_cfg'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="card-body">
                    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="save_ref_levels">
                        <div class="field" style="flex:1;min-width:80px;margin:0"><label>Level 1 (%)</label><input type="number" name="ref_l1_pct" min="0" max="50" class="input mono" dir="ltr" value="<?= (int) config_get('setting', 'ref_l1_pct', 10) ?>"></div>
                        <div class="field" style="flex:1;min-width:80px;margin:0"><label>Level 2 (%)</label><input type="number" name="ref_l2_pct" min="0" max="30" class="input mono" dir="ltr" value="<?= (int) config_get('setting', 'ref_l2_pct', 4) ?>"></div>
                        <div class="field" style="flex:1;min-width:80px;margin:0"><label>Level 3 (%)</label><input type="number" name="ref_l3_pct" min="0" max="20" class="input mono" dir="ltr" value="<?= (int) config_get('setting', 'ref_l3_pct', 2) ?>"></div>
                        <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                    </form>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('gr_gift_create'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="card-body">
                    <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="create_gift_sub">
                        <div class="field" style="flex:1;min-width:180px;margin:0">
                            <label><?= htmlspecialchars(panelShopT('rt_select_plan'), ENT_QUOTES, 'UTF-8') ?></label>
                            <select name="product_code" class="select" required>
                                <?php foreach ($products as $pr): ?>
                                    <option value="<?= htmlspecialchars((string) $pr['code_product'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $pr['name_product'] . ' (' . $pr['Location'] . ')', ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary"><?= icon('plus', 14) ?> <?= htmlspecialchars(panelShopT('bc_add'), ENT_QUOTES, 'UTF-8') ?></button>
                    </form>
                </div>
            </div>
        </div>

        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title">Gift Subscriptions</div></div>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Code</th><th>Plan</th><th>Recipient</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php if (empty($giftsList)): ?>
                                <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($giftsList as $g): ?>
                                <tr>
                                    <td class="mono"><strong><?= htmlspecialchars((string) $g['code'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td class="mono"><?= htmlspecialchars((string) $g['product_code'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) ($g['recipient_user_id'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="badge <?= ($g['status'] ?? '') === 'active' ? 'badge-ok' : '' ?>"><?= htmlspecialchars((string) $g['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title">Referral Contest Leaderboard</div></div>
                <div class="card-body">
                    <form method="POST" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                        <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="add_contest">
                        <input type="text" name="title" class="input" style="flex:1;min-width:130px" placeholder="Contest Title" required>
                        <input type="text" name="prize_pool" class="input" style="width:120px" placeholder="Prize">
                        <input type="number" name="duration_days" min="1" max="90" value="14" class="input mono" style="width:72px">
                        <button type="submit" class="btn btn-primary btn-sm"><?= icon('plus', 14) ?></button>
                    </form>
                    <div class="tbl-wrap">
                        <table>
                            <thead><tr><th>Referrer ID</th><th>Invited Buyers</th><th>Earned</th></tr></thead>
                            <tbody>
                                <?php if (empty($leaderboard)): ?>
                                    <tr><td colspan="3" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                                <?php else: foreach ($leaderboard as $lb): ?>
                                    <tr>
                                        <td class="mono"><?= htmlspecialchars((string) $lb['referrer_user_id'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="mono"><?= (int) $lb['invited_buyers'] ?></td>
                                        <td class="mono"><?= number_format((int) $lb['total_earned']) ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'receipts'):
    require_once __DIR__ . '/../core/ReceiptAutoMatcher.php';
    $smsRelayCfg = receipt_build_sms_relay_config($domainhosts ?? ($_SERVER['HTTP_HOST'] ?? ''));
    $hasSmsSec = $smsRelayCfg['secret'] !== '';
    $hasOcrKey = trim((string) config_get('setting', 'receipt_ocr_api_key', '')) !== '';
?>
    <div class="ui-stack">
        <div class="card">
            <div class="card-head"><div class="card-title">📱 <?= $panelLang === 'fa' ? 'کد آماده اتصال اپلیکیشن SMS Relay' : 'SMS Relay One-Click Import Code' ?></div></div>
            <div class="card-body">
                <div style="display:grid;gap:12px">
                    <div class="field" style="margin:0">
                        <label><?= $panelLang === 'fa' ? 'کد آماده (Base64 — کپی و پیست در برنامه SMS Relay)' : 'Import Code (Base64)' ?></label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <input type="text" id="smsRelayB64" class="input mono" dir="ltr" readonly value="<?= htmlspecialchars($smsRelayCfg['base64_code'], ENT_QUOTES, 'UTF-8') ?>">
                            <button type="button" class="btn btn-primary btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('smsRelayB64').value);this.textContent='✅'"><?= $panelLang === 'fa' ? 'کپی' : 'Copy' ?></button>
                        </div>
                    </div>
                    <div class="field" style="margin:0">
                        <label><?= $panelLang === 'fa' ? 'لینک وب‌هوک آماده (POST — بدون نیاز به هدر اضافه)' : 'Ready Webhook URL (POST)' ?></label>
                        <div style="display:flex;gap:8px;align-items:center">
                            <input type="text" id="smsRelayUrl" class="input mono" dir="ltr" readonly value="<?= htmlspecialchars($smsRelayCfg['url'], ENT_QUOTES, 'UTF-8') ?>">
                            <button type="button" class="btn btn-ghost btn-sm" onclick="navigator.clipboard.writeText(document.getElementById('smsRelayUrl').value);this.textContent='✅'"><?= $panelLang === 'fa' ? 'کپی' : 'Copy' ?></button>
                        </div>
                    </div>
                    <div class="field" style="margin:0">
                        <label><?= $panelLang === 'fa' ? 'کانفیگ JSON آماده' : 'Ready JSON Config' ?></label>
                        <textarea id="smsRelayJson" rows="6" class="input mono" dir="ltr" readonly><?= htmlspecialchars($smsRelayCfg['json'], ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('gr_sms_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <div style="margin-bottom:14px;padding:10px 12px;border-radius:8px;background:var(--sf2);border:1px solid var(--bd);font-size:.78rem">
                    <span style="color:var(--mute)">SMS Webhook URL (POST + <code>X-SMS-Signature</code>):</span>
                    <div class="mono" style="color:var(--ac);margin-top:4px;word-break:break-all"><?= htmlspecialchars($smsHookUrl, ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <form method="POST" class="bc-grid">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_receipt_cfg">
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('gr_sms_secret'), ENT_QUOTES, 'UTF-8') ?> <?php if ($hasSmsSec): ?><span class="badge badge-ok"><?= htmlspecialchars(panelShopT('bc_configured'), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></label>
                        <input type="password" name="sms_webhook_secret" class="input mono" dir="ltr" placeholder="<?= $hasSmsSec ? '••••••••' : 'Enter strong HMAC secret' ?>" autocomplete="new-password">
                    </div>
                    <div class="field">
                        <label><?= htmlspecialchars(panelShopT('gr_ocr_key'), ENT_QUOTES, 'UTF-8') ?> <?php if ($hasOcrKey): ?><span class="badge badge-ok"><?= htmlspecialchars(panelShopT('bc_configured'), ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?></label>
                        <input type="password" name="receipt_ocr_api_key" class="input mono" dir="ltr" placeholder="<?= $hasOcrKey ? '••••••••' : 'Optional Gemini / Vision key' ?>" autocomplete="new-password">
                    </div>
                    <div class="field">
                        <label>Custom OCR Endpoint (optional)</label>
                        <input type="url" name="receipt_ocr_endpoint" class="input mono" dir="ltr" value="<?= htmlspecialchars((string) config_get('setting', 'receipt_ocr_endpoint', ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div style="display:flex;align-items:flex-end">
                        <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                    </div>
                </form>
            </div>
        </div>

        <div class="two-col">
            <div class="card">
                <div class="card-head"><div class="card-title">Auto-Match Log (SMS / OCR)</div></div>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Source</th><th>Amount</th><th>Tracking</th><th>Order</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php if (empty($receiptMatches)): ?>
                                <tr><td colspan="5" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($receiptMatches as $rm): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $rm['source'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= number_format((int) $rm['amount_toman']) ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) ($rm['tracking_code'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= htmlspecialchars((string) ($rm['matched_order_id'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><span class="badge <?= ($rm['status'] ?? '') === 'matched' ? 'badge-ok' : 'badge-warn' ?>"><?= htmlspecialchars((string) $rm['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('inv_print_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div class="tbl-wrap">
                    <table>
                        <thead><tr><th>Username</th><th>Plan</th><th>Amount</th><th></th></tr></thead>
                        <tbody>
                            <?php if (empty($recentInvoices)): ?>
                                <tr><td colspan="4" style="text-align:center;color:var(--dim)"><?= htmlspecialchars(panelShopT('bc_no_data'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: foreach ($recentInvoices as $inv): ?>
                                <tr>
                                    <td class="mono"><?= htmlspecialchars((string) $inv['username'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) $inv['name_product'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="mono"><?= number_format((int) $inv['price_product']) ?></td>
                                    <td><a href="invoice_print.php?type=vpn&id=<?= urlencode((string) $inv['id_invoice']) ?>" target="_blank" class="btn btn-ghost btn-sm"><?= htmlspecialchars(panelShopT('inv_print_btn'), ENT_QUOTES, 'UTF-8') ?></a></td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($tab === 'hygiene'): ?>
    <div class="two-col">
        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('gr_nudge_sw'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="POST" class="ui-stack">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_hygiene">
                    <label class="sw-row">
                        <span class="sw-meta"><span class="sw-title"><?= htmlspecialchars(panelShopT('gr_nudge_sw'), ENT_QUOTES, 'UTF-8') ?></span><span class="sw-key">onboard_nudge_enabled</span></span>
                        <span class="sw-ctrl"><input type="checkbox" name="onboard_nudge_enabled" value="1" <?= config_get('setting', 'onboard_nudge_enabled', '1') !== '0' ? 'checked' : '' ?>><span class="sw-track"></span></span>
                    </label>
                    <button type="submit" class="btn btn-primary" style="align-self:flex-start"><?= htmlspecialchars(panelShopT('bc_save'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div class="card-title"><?= htmlspecialchars(panelShopT('gr_prune_title'), ENT_QUOTES, 'UTF-8') ?></div></div>
            <div class="card-body">
                <form method="GET" style="display:flex;gap:8px;align-items:flex-end;margin-bottom:14px">
                    <input type="hidden" name="tab" value="hygiene">
                    <div class="field" style="width:140px;margin:0"><label>Inactive Days</label><input type="number" name="days" min="14" max="730" value="<?= $inactiveDays ?>" class="input mono" dir="ltr"></div>
                    <button type="submit" class="btn btn-ghost">Preview</button>
                </form>
                <div class="stat" style="margin-bottom:14px">
                    <div class="stat-label">Eligible Zero-Balance / Zero-Order Users (&gt; <?= $inactiveDays ?>d)</div>
                    <div class="stat-num mono"><?= number_format($inactivePreview) ?></div>
                </div>
                <form method="POST">
                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="prune_inactive">
                    <input type="hidden" name="inactive_days" value="<?= $inactiveDays ?>">
                    <button type="submit" class="btn btn-no" <?= $inactivePreview === 0 ? 'disabled' : '' ?>><?= htmlspecialchars(panelShopT('gr_prune_btn'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
