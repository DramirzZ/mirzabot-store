<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/pricing_engine.php';
require_auth();
shopEnsureSmartSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $action = (string) ($_POST['action'] ?? '');
    $admin = (string) ($_SESSION['admin_user'] ?? 'admin');
    try {
        if ($action === 'save_cost') {
            $prodId = (int) ($_POST['product_id'] ?? 0);
            $cost = max(0, (int) ($_POST['cost_price'] ?? 0));
            $floor = max(0.0, min(90.0, (float) ($_POST['min_margin_percent'] ?? 10)));
            if ($prodId > 0) {
                $pdo->prepare("
                    INSERT INTO shop_product_costs (product_id, cost_price, min_margin_percent)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE cost_price = VALUES(cost_price), min_margin_percent = VALUES(min_margin_percent)
                ")->execute([$prodId, $cost, $floor]);
                panel_audit_log($pdo, $admin, 'cost_update', 'shop_product', (string) $prodId, ['cost' => $cost, 'floor_pct' => $floor]);
                flash('success', panelShopT('cc_flash_cost_saved'));
            }
        } elseif ($action === 'quick_markdown') {
            $prodId = (int) ($_POST['product_id'] ?? 0);
            if ($prodId > 0) {
                $starts = date('Y-m-d H:i:s');
                $ends = date('Y-m-d H:i:s', strtotime('+48 hours'));
                $pdo->prepare("
                    INSERT INTO shop_flash_sales (title, product_id, discount_type, discount_value, starts_at, ends_at, is_active)
                    VALUES (?, ?, 'percent', 10, ?, ?, 1)
                ")->execute(['Dead-Stock 10% Clear', $prodId, $starts, $ends]);
                panel_audit_log($pdo, $admin, 'deadstock_markdown', 'shop_product', (string) $prodId, ['pct' => 10, 'hours' => 48]);
                flash('success', panelShopT('cc_flash_markdown'));
            }
        } elseif ($action === 'queue_winback') {
            $title = trim((string) ($_POST['title'] ?? 'Win-Back Campaign'));
            $inactiveDays = max(7, min(365, (int) ($_POST['inactive_days'] ?? 30)));
            $coupon = strtoupper(trim((string) ($_POST['coupon_code'] ?? ''))) ?: null;
            $template = trim((string) ($_POST['message_template'] ?? ''));
            $estCount = max(0, (int) ($_POST['estimated_count'] ?? 0));
            if ($template === '') {
                flash('error', panelShopT('cc_flash_msg_req'));
            } else {
                $pdo->prepare("
                    INSERT INTO shop_winback_campaigns (title, inactive_days, coupon_code, message_template, estimated_count, status, created_by)
                    VALUES (?, ?, ?, ?, ?, 'draft', ?)
                ")->execute([$title, $inactiveDays, $coupon, $template, $estCount, $admin]);
                panel_audit_log($pdo, $admin, 'winback_draft', 'shop_winback', $title, ['inactive_days' => $inactiveDays, 'est' => $estCount]);
                flash('success', panelShopT('cc_flash_winback'));
            }
        }
    } catch (Throwable $e) {
        error_log('command_center error: ' . $e->getMessage());
        flash('error', panelShopT('op_failed'));
    }
    header('Location: command_center.php');
    exit;
}

$churnDays = max(7, min(365, (int) ($_GET['churn_days'] ?? 30)));
$deadDays = max(7, min(365, (int) ($_GET['dead_days'] ?? 21)));
$pulse = shopGetCommercePulse($pdo, $churnDays, $deadDays);
$campaigns = db_fetchAll($pdo, "SELECT * FROM shop_winback_campaigns ORDER BY id DESC LIMIT 10");

$revSeries = array_column($pulse['series'], 'rev');
$profitSeries = array_column($pulse['series'], 'profit');

$pageTitle = panelShopT('cc_title');
$pageLede = panelShopT('cc_lede');
$activeNav = 'command_center';
$csrf = csrf_token();
include __DIR__ . '/inc/layout_head.php';
?>

<div class="stats fade-up">
    <div class="stat ok">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('cc_rev_14d'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= number_format((int) $pulse['rev_14d']) ?></div>
        <?= renderSvgSparkline($revSeries, '#22c55e') ?>
    </div>
    <div class="stat">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('cc_profit_14d'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= number_format((int) $pulse['profit_14d']) ?></div>
        <?= renderSvgSparkline($profitSeries, '#38bdf8') ?>
    </div>
    <div class="stat <?= $pulse['avg_margin_pct'] < 10 ? 'warn' : 'ok' ?>">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('cc_avg_margin'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= htmlspecialchars((string) $pulse['avg_margin_pct'], ENT_QUOTES, 'UTF-8') ?>%</div>
    </div>
    <div class="stat <?= count($pulse['dead_stock']) > 0 || count($pulse['churn_risk']) > 0 ? 'warn' : '' ?>">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('cc_dead_churn'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= count($pulse['dead_stock']) ?> / <?= count($pulse['churn_risk']) ?></div>
    </div>
</div>

<div class="ui-stack" style="margin-top:16px">
    <div class="card fade-up">
        <div class="card-head">
            <div class="card-title"><?= htmlspecialchars(panelShopT('cc_margin_guard'), ENT_QUOTES, 'UTF-8') ?></div>
        </div>
        <div class="tbl-wrap">
            <table>
                <thead><tr><th><?= htmlspecialchars(panelShopT('cc_col_product'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cc_col_sale_price'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cc_col_cost_floor'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cc_col_margin'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
                <tbody>
                <?php if (empty($pulse['margins'])): ?>
                    <tr><td colspan="4"><div class="empty" style="padding:20px"><p><?= htmlspecialchars(panelShopT('cc_no_products'), ENT_QUOTES, 'UTF-8') ?></p></div></td></tr>
                <?php else: foreach ($pulse['margins'] as $m):
                    $price = (int) $m['price'];
                    $cost = (int) $m['cost_price'];
                    $floor = (float) $m['min_margin_percent'];
                    $pct = ($price > 0 && $cost > 0) ? round((($price - $cost) / $price) * 100, 1) : null;
                    $barW = $pct !== null ? max(0, min(100, $pct)) : 0;
                    $isLow = $pct !== null && $pct < $floor;
                ?>
                    <tr>
                        <td><?= htmlspecialchars((string) $m['name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="cn"><?= number_format($price) ?></td>
                        <td>
                            <form method="post" class="ui-btn-row">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="save_cost">
                                <input type="hidden" name="product_id" value="<?= (int) $m['id'] ?>">
                                <input class="ui-input tnum" style="width:110px;min-height:34px" type="number" min="0" name="cost_price" value="<?= $cost ?>">
                                <input class="ui-input tnum" style="width:80px;min-height:34px" type="number" step="0.5" min="0" max="90" name="min_margin_percent" value="<?= htmlspecialchars((string) $floor, ENT_QUOTES, 'UTF-8') ?>">
                                <button class="ui-btn-sm primary" type="submit"><?= htmlspecialchars(panelShopT('save'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </td>
                        <td>
                            <?php if ($pct === null): ?>
                                <span class="cf"><?= htmlspecialchars(panelShopT('cc_set_cost'), ENT_QUOTES, 'UTF-8') ?></span>
                            <?php else: ?>
                                <span class="tag <?= $isLow ? 'tag-no' : 'tag-ok' ?>"><?= $pct ?>%</span>
                                <div class="margin-track"><div class="margin-fill <?= $isLow ? 'low' : '' ?>" style="width:<?= $barW ?>%"></div></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="two-col">
        <div class="card fade-up">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('cc_dead_radar'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="card-subtitle"><?= $deadDays ?>d+</div>
            </div>
            <div class="tbl-wrap">
                <table>
                    <thead><tr><th><?= htmlspecialchars(panelShopT('cc_col_product'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cc_col_stock'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('action'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
                    <tbody>
                    <?php if (empty($pulse['dead_stock'])): ?>
                        <tr><td colspan="3"><div class="empty" style="padding:18px"><p><?= htmlspecialchars(panelShopT('cc_all_moving'), ENT_QUOTES, 'UTF-8') ?></p></div></td></tr>
                    <?php else: foreach ($pulse['dead_stock'] as $ds): ?>
                        <tr>
                            <td><?= htmlspecialchars((string) $ds['name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="cn"><?= (int) $ds['avail'] ?></td>
                            <td>
                                <form method="post" style="display:inline">
                                    <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="quick_markdown">
                                    <input type="hidden" name="product_id" value="<?= (int) $ds['id'] ?>">
                                    <button class="ui-btn-sm" type="submit">-10% / 48h</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card fade-up">
            <div class="card-head">
                <div class="card-title"><?= htmlspecialchars(panelShopT('cc_churn_title'), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="card-subtitle"><?= count($pulse['churn_risk']) ?> (<?= $churnDays ?>d+)</div>
            </div>
            <form method="post" class="ui-stack" style="gap:10px;padding:16px 20px">
                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="queue_winback">
                <input type="hidden" name="inactive_days" value="<?= $churnDays ?>">
                <input type="hidden" name="estimated_count" value="<?= count($pulse['churn_risk']) ?>">
                <div class="ui-form-grid" style="padding:0">
                    <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cc_camp_title'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" name="title" value="Win-Back <?= date('M Y') ?>" required></div>
                    <div class="ui-field"><label><?= htmlspecialchars(panelShopT('cc_camp_coupon'), ENT_QUOTES, 'UTF-8') ?></label><input class="ui-input" name="coupon_code" placeholder="WELCOME15"></div>
                </div>
                <div class="ui-field">
                    <label><?= htmlspecialchars(panelShopT('cc_camp_msg'), ENT_QUOTES, 'UTF-8') ?></label>
                    <textarea class="ui-textarea" name="message_template" required placeholder="<?= htmlspecialchars(panelShopT('cc_camp_placeholder'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
                </div>
                <button class="ui-btn-sm primary" type="submit"><?= htmlspecialchars(panelShopT('cc_save_draft'), ENT_QUOTES, 'UTF-8') ?> (<?= count($pulse['churn_risk']) ?>)</button>
            </form>
            <?php if (!empty($campaigns)): ?>
                <div class="tbl-wrap" style="margin-top:8px">
                    <table>
                        <thead><tr><th><?= htmlspecialchars(panelShopT('cc_col_title'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('cc_col_est'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(panelShopT('status'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead>
                        <tbody>
                        <?php foreach ($campaigns as $cmp): ?>
                            <tr>
                                <td><?= htmlspecialchars((string) $cmp['title'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="cn"><?= (int) $cmp['estimated_count'] ?></td>
                                <td><span class="tag tag-info"><?= htmlspecialchars((string) $cmp['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
