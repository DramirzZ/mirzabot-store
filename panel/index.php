<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

$totalUsers = 0;
$newToday = 0;
$totalRevenue = 0;
$activeNow = 0;
$pendingPay = 0;
$txToday = 0;
$shopProductsCount = 0;
$shopPendingOrders = 0;
$shopRevenue = 0;
$shopActiveKeys = 0;

try {
    $totalUsers = db_count($pdo, "SELECT COUNT(*) FROM user");
    $newToday = db_count($pdo, "SELECT COUNT(*) FROM user WHERE CAST(register AS UNSIGNED) >= ?", [strtotime('today')]);
} catch (Exception $e) {
}

try {
    $totalRevenue = (int) db_query($pdo, "SELECT COALESCE(SUM(price_product),0) FROM invoice WHERE Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold')")->fetchColumn();
    $activeNow = db_count($pdo, "SELECT COUNT(*) FROM invoice WHERE Status='active'");
} catch (Exception $e) {
}

try {
    $pendingPay = db_count($pdo, "SELECT COUNT(*) FROM payment_report WHERE payment_Status='waiting'");
    $txToday = db_count($pdo, "SELECT COUNT(*) FROM payment_report WHERE time LIKE ?", [date('Y/m/d') . '%']);
} catch (Exception $e) {
}

try {
    $shopProductsCount = db_count($pdo, "SELECT COUNT(*) FROM shop_products WHERE is_active = 1");
    $shopPendingOrders = db_count($pdo, "SELECT COUNT(*) FROM shop_orders WHERE status IN ('manual_pending','pending')");
    $shopRevenue = (int) db_query($pdo, "SELECT COALESCE(SUM(total_price), 0) FROM shop_orders WHERE status IN ('completed','manual_pending')")->fetchColumn();
    $shopActiveKeys = db_count($pdo, "SELECT COUNT(*) FROM shop_api_keys WHERE is_active = 1");
} catch (Throwable $e) {
}

$chartRanges = [
    'today' => [strtotime('today'), 24, 'hour', 'Y-m-d H', 'H:00'],
    'week' => [strtotime('today -6 days'), 7, 'day', 'Y-m-d', 'm-d'],
    'month' => [strtotime('today -29 days'), 30, 'day', 'Y-m-d', 'm-d'],
    'quarter' => [strtotime('today -89 days'), 90, 'day', 'Y-m-d', 'm-d'],
    'year' => [strtotime(date('Y-m-01') . ' -11 months'), 12, 'month', 'Y-m', 'Y-m'],
];
$chartRange = isset($chartRanges[$_GET['range'] ?? '']) ? $_GET['range'] : 'month';
[$chartStart, $chartCount, $chartStep, $chartKey, $chartLabel] = $chartRanges[$chartRange];
$chartBuckets = [];
$chartLabels = [];
for ($slot = 0; $slot < $chartCount; $slot++) {
    $slotTime = strtotime("+$slot $chartStep", $chartStart);
    $chartBuckets[date($chartKey, $slotTime)] = 0;
    $chartLabels[date($chartKey, $slotTime)] = date($chartLabel, $slotTime);
}
$salesAmount = $salesCount = $paymentAmount = $newUsers = $chartBuckets;
try {
    $rows = db_fetchAll($pdo, "SELECT time_sell, price_product FROM invoice WHERE CAST(time_sell AS UNSIGNED) >= ? AND Status IN ('active','end_of_time','end_of_volume','sendedwarn','send_on_hold') AND name_product != ?", [$chartStart, $textbotlang['common']['labels']['testServiceName']]);
    foreach ($rows as $row) {
        $slot = date($chartKey, (int) $row['time_sell']);
        if (isset($salesCount[$slot])) {
            $salesCount[$slot]++;
            $salesAmount[$slot] += (int) $row['price_product'];
        }
    }
    $rows = db_fetchAll($pdo, "SELECT time, price FROM payment_report WHERE payment_Status = 'paid' AND time >= ?", [date('Y/m/d H:i:s', $chartStart)]);
    foreach ($rows as $row) {
        $paidAt = strtotime((string) $row['time']);
        $slot = $paidAt ? date($chartKey, $paidAt) : null;
        if (isset($paymentAmount[$slot])) {
            $paymentAmount[$slot] += (int) $row['price'];
        }
    }
    $rows = db_fetchAll($pdo, "SELECT register FROM user WHERE CAST(register AS UNSIGNED) >= ?", [$chartStart]);
    foreach ($rows as $row) {
        $slot = date($chartKey, (int) $row['register']);
        if (isset($newUsers[$slot])) {
            $newUsers[$slot]++;
        }
    }
} catch (Exception $e) {
}
$dailyCharts = [
    ['title' => $textbotlang['panel']['dashChartSalesAmount'], 'unit' => $textbotlang['panel']['dashChartUnitToman'], 'series' => $salesAmount],
    ['title' => $textbotlang['panel']['dashChartSalesCount'], 'unit' => $textbotlang['panel']['dashChartUnitOrder'], 'series' => $salesCount],
    ['title' => $textbotlang['panel']['dashChartPayments'], 'unit' => $textbotlang['panel']['dashChartUnitToman'], 'series' => $paymentAmount],
    ['title' => $textbotlang['panel']['dashChartNewUsers'], 'unit' => $textbotlang['panel']['dashChartUnitUser'], 'series' => $newUsers],
];
foreach ($dailyCharts as $index => $chart) {
    $dailyCharts[$index]['points'] = array_map(fn($slot, $value) => ['d' => $chartLabels[$slot], 'v' => $value], array_keys($chart['series']), $chart['series']);
    $dailyCharts[$index]['total'] = number_format(array_sum($chart['series']));
}
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_map(fn($chart) => ['points' => $chart['points'], 'total' => $chart['total']], $dailyCharts));
    exit;
}

$recentInvoices = [];
$recentUsers = [];
try {
    $recentInvoices = db_fetchAll($pdo, "SELECT * FROM invoice ORDER BY time_sell DESC LIMIT 8");
} catch (Exception $e) {
}
try {
    $recentUsers = db_fetchAll($pdo, "SELECT * FROM user ORDER BY register DESC LIMIT 8");
} catch (Exception $e) {
}

$dashRadar = ['status' => 'unknown', 'label' => '', 'score' => null, 'is_disrupted' => false];
try {
    if (is_file(__DIR__ . '/../panels/OutageRadar.php')) {
        require_once __DIR__ . '/../panels/OutageRadar.php';
        $dashRadar = radar_cross_reference($pdo, 'IR', $panelLang);
    }
} catch (Throwable $e) {
}
$dashRadarColor = match ($dashRadar['status'] ?? 'unknown') {
    'normal' => '#22C55E',
    'degraded' => '#F59E0B',
    'major_outage' => '#FB375F',
    default => '#3B82F6',
};

$pageTitle = $textbotlang['panel']['dashboardTitle'];
$activeNav = 'dashboard';
$showPageHead = false;
include __DIR__ . '/inc/layout_head.php';
?>

<div class="quick-actions fade-up">
    <a href="command_center.php" class="qa-pill"><?= icon('chart', 15) ?><span><?= htmlspecialchars(panelShopT('nav_command_center'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="payment.php" class="qa-pill"><?= icon('card', 15) ?><span><?= htmlspecialchars(panelShopT('qa_payments'), ENT_QUOTES, 'UTF-8') ?></span><?php if ($pendingPay > 0): ?><span class="qa-badge"><?= $pendingPay ?></span><?php endif; ?></a>
    <a href="shop.php?tab=orders" class="qa-pill"><?= icon('layers', 15) ?><span><?= htmlspecialchars(panelShopT('qa_shop_orders'), ENT_QUOTES, 'UTF-8') ?></span><?php if ($shopPendingOrders > 0): ?><span class="qa-badge"><?= $shopPendingOrders ?></span><?php endif; ?></a>
    <a href="shop.php?tab=products" class="qa-pill"><?= icon('store', 15) ?><span><?= htmlspecialchars(panelShopT('qa_products_stock'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="shop_keys.php" class="qa-pill"><?= icon('key', 15) ?><span><?= htmlspecialchars(panelShopT('nav_api_keys'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="user_diagnostics.php" class="qa-pill"><?= icon('search', 15) ?><span><?= htmlspecialchars(panelShopT('nav_user_diagnostics'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="outage_radar.php" class="qa-pill"><?= icon('server', 15) ?><span><?= htmlspecialchars(panelShopT('nav_outage_radar'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="flow.php" class="qa-pill"><?= icon('layers', 15) ?><span><?= htmlspecialchars(panelShopT('nav_flow'), ENT_QUOTES, 'UTF-8') ?></span></a>
    <a href="settings.php" class="qa-pill"><?= icon('settings', 15) ?><span><?= htmlspecialchars(panelShopT('qa_settings'), ENT_QUOTES, 'UTF-8') ?></span></a>
</div>

<div class="card dash-radar-strip fade-up" style="--radar-color:<?= htmlspecialchars($dashRadarColor, ENT_QUOTES, 'UTF-8') ?>">
    <div style="display:flex;align-items:center;gap:14px">
        <svg viewBox="0 0 120 120" style="width:46px;height:46px;flex-shrink:0" aria-hidden="true">
            <circle cx="60" cy="60" r="50" class="radar-ring"/>
            <circle cx="60" cy="60" r="28" class="radar-ring"/>
            <g class="radar-sweep">
                <path d="M60 60 L60 10 A50 50 0 0 1 103 35 Z" fill="var(--radar-color)" fill-opacity="0.26"/>
                <line x1="60" y1="60" x2="103" y2="35" stroke="var(--radar-color)" stroke-width="2.5"/>
            </g>
            <circle cx="60" cy="60" r="5" fill="var(--radar-color)"/>
        </svg>
        <div>
            <div style="font-size:.76rem;color:var(--mute,#8B8E9F)"><span class="pulse-dot" style="--dot-color:<?= htmlspecialchars($dashRadarColor, ENT_QUOTES, 'UTF-8') ?>"></span><?= htmlspecialchars(panelShopT('rd_title'), ENT_QUOTES, 'UTF-8') ?></div>
            <div style="font-size:.98rem;font-weight:800;margin-top:2px">
                <?= htmlspecialchars((string) ($dashRadar['label'] ?: '—'), ENT_QUOTES, 'UTF-8') ?>
                <?php if ($dashRadar['score'] !== null): ?><span class="mono" style="font-size:.82rem;color:var(--mute,#8B8E9F);margin-inline-start:6px">IR · <?= (int) $dashRadar['score'] ?>/100</span><?php endif; ?>
            </div>
        </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a href="outage_radar.php" class="btn btn-ghost" style="font-size:.8rem"><?= htmlspecialchars(panelShopT('ud_btn_view_radar'), ENT_QUOTES, 'UTF-8') ?></a>
        <a href="user_diagnostics.php" class="btn btn-ghost" style="font-size:.8rem"><?= htmlspecialchars(panelShopT('nav_user_diagnostics'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>
</div>

<div class="stats fade-up">
    <div class="stat">
        <div class="stat-label"><?= $textbotlang['panel']['dashTotalUsers'] ?></div>
        <div class="stat-num"><?= number_format($totalUsers) ?></div>
        <div class="stat-meta"><?= $newToday > 0 ? '<span class="up">+' . $newToday . $textbotlang['panel']['dashTodaySpan'] : $textbotlang['panel']['dashNoChange'] ?>
        </div>
    </div>
    <div class="stat ok">
        <div class="stat-label"><?= $textbotlang['panel']['dashTotalRevenue'] ?></div>
        <div class="stat-num">
            <?= $totalRevenue >= 1_000_000
                ? number_format($totalRevenue / 1_000_000, 1) . $textbotlang['panel']['dashUnitMillionToman']
                : number_format($totalRevenue) . $textbotlang['panel']['dashUnitToman'] ?>
        </div>
        <div class="stat-meta"><?= $textbotlang['panel']['dashTotalSales'] ?></div>
    </div>
    <div class="stat warn">
        <div class="stat-label"><?= $textbotlang['panel']['dashActiveService'] ?></div>
        <div class="stat-num"><?= number_format($activeNow) ?></div>
    </div>
    <div class="stat <?= $pendingPay > 0 ? 'no' : '' ?>">
        <div class="stat-label"><?= $pendingPay > 0 ? $textbotlang['panel']['dashPendingPayment'] : $textbotlang['panel']['dashTodayTransaction'] ?></div>
        <div class="stat-num" style="<?= $pendingPay > 0 ? 'color:var(--no)' : '' ?>">
            <?= number_format($pendingPay > 0 ? $pendingPay : $txToday) ?>
        </div>
        <div class="stat-meta">
            <?= $pendingPay > 0 ? $textbotlang['panel']['dashReviewLink'] : $textbotlang['panel']['dashStatusRegistered'] ?>
        </div>
    </div>
</div>

<?php if ($shopProductsCount > 0 || $shopPendingOrders > 0 || $shopRevenue > 0 || $shopActiveKeys > 0): ?>
<div class="stats fade-up">
    <div class="stat">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('kpi_shop_products'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= number_format($shopProductsCount) ?></div>
    </div>
    <div class="stat ok">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('kpi_shop_revenue'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= $shopRevenue >= 1_000_000 ? number_format($shopRevenue / 1_000_000, 1) . 'M' : number_format($shopRevenue) ?></div>
    </div>
    <div class="stat <?= $shopPendingOrders > 0 ? 'warn' : '' ?>">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('kpi_shop_pending'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= number_format($shopPendingOrders) ?></div>
    </div>
    <div class="stat">
        <div class="stat-label"><?= htmlspecialchars(panelShopT('kpi_shop_keys'), ENT_QUOTES, 'UTF-8') ?></div>
        <div class="stat-num"><?= number_format($shopActiveKeys) ?></div>
    </div>
</div>
<?php endif; ?>

<div class="range-tabs fade-up" id="charts">
    <?php foreach (['today' => 'dashRangeToday', 'week' => 'dashRangeWeek', 'month' => 'dashRangeMonth', 'quarter' => 'dashRangeQuarter', 'year' => 'dashRangeYear'] as $rangeKey => $rangeText): ?>
        <a href="?range=<?= $rangeKey ?>#charts" class="<?= $chartRange === $rangeKey ? 'active' : '' ?>"><?= $textbotlang['panel'][$rangeText] ?></a>
    <?php endforeach; ?>
</div>

<div class="two-col chart-grid fade-up">
    <?php foreach ($dailyCharts as $chart): ?>
        <div class="card">
            <div class="card-head">
                <div>
                    <div class="card-title"><?= htmlspecialchars($chart['title']) ?></div>
                    <div class="card-subtitle"><?= $textbotlang['panel']['dashChartTotal'] ?> <span class="chart-total"><?= $chart['total'] ?></span> <?= htmlspecialchars($chart['unit']) ?></div>
                </div>
            </div>
            <div class="day-chart" role="img" aria-label="<?= htmlspecialchars($chart['title']) ?>"
                data-unit="<?= htmlspecialchars($chart['unit']) ?>"
                data-series="<?= htmlspecialchars(json_encode($chart['points']), ENT_QUOTES) ?>"></div>
        </div>
    <?php endforeach; ?>
</div>

<div class="two-col">
    <div class="card fade-up d1">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['dashRecentOrders'] ?></div>
                <div class="card-subtitle"><?= count($recentInvoices) ?> <?= $textbotlang['panel']['dashRecentItem'] ?></div>
            </div>
            <a href="invoice.php" class="btn-link" style="font-size:.78rem"><?= $textbotlang['panel']['dashViewAll'] ?></a>
        </div>
        <div class="tbl-wrap">
            <table class="tbl-sm">
                <thead>
                    <tr>
                        <th><?= $textbotlang['panel']['dashColUser'] ?></th>
                        <th><?= $textbotlang['panel']['dashColProduct'] ?></th>
                        <th><?= $textbotlang['panel']['dashColAmount'] ?></th>
                        <th><?= $textbotlang['panel']['dashColStatus'] ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentInvoices)): ?>
                        <tr>
                            <td colspan="4">
                                <div class="empty" style="padding:24px">
                                    <p><?= $textbotlang['panel']['dashNoOrdersYet'] ?></p>
                                </div>
                            </td>
                        </tr>
                    <?php else:
                        $statusMap = [
                            'active'         => ['tag-ok',    $textbotlang['panel']['dashStatusActive']],
                            'end_of_time'    => ['tag-warn',  $textbotlang['panel']['dashStatusExpired']],
                            'end_of_volume'  => ['tag-no',    $textbotlang['panel']['dashStatusVolumeFinished']],
                            'sendedwarn'     => ['tag-warn',  $textbotlang['panel']['dashStatusWarning']],
                            'send_on_hold'   => ['tag-plain', $textbotlang['panel']['dashStatusWaiting']],
                            'unpaid'         => ['tag-warn',  $textbotlang['panel']['invoiceStatusUnpaid']],
                        ];
                        foreach ($recentInvoices as $inv):
                            [$tagClass, $label] = $statusMap[$inv['Status'] ?? ''] ?? ['tag-plain', $inv['Status'] ?? '—'];
                            ?>
                            <tr>
                                <td class="cm cf"><?= htmlspecialchars($inv['id_user'] ?? '—') ?></td>
                                <td class="cs"
                                    style="max-width:200px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                                    <?= htmlspecialchars(trunc($inv['name_product'] ?? '—', 20)) ?><?= is_test_invoice($inv) ? test_invoice_badge() : '' ?>
                                </td>
                                <td class="cn" style="white-space:nowrap">
                                    <?= number_format((int) ($inv['price_product'] ?? 0)) ?> <span class="cf"><?= $textbotlang['panel']['dashTomanShort'] ?></span>
                                </td>
                                <td><span class="tag <?= $tagClass ?>"><?= $label ?></span></td>
                            </tr>
                        <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card fade-up d2">
        <div class="card-head">
            <div>
                <div class="card-title"><?= $textbotlang['panel']['dashRecentUsers'] ?></div>
                <div class="card-subtitle"><?= count($recentUsers) ?> <?= $textbotlang['panel']['dashRecentItem2'] ?></div>
            </div>
            <a href="users.php" class="btn-link" style="font-size:.78rem"><?= $textbotlang['panel']['dashViewAll2'] ?></a>
        </div>
        <div class="tbl-wrap">
            <table class="tbl-sm">
                <thead>
                    <tr>
                        <th><?= $textbotlang['panel']['dashColId'] ?></th>
                        <th><?= $textbotlang['panel']['dashColName'] ?></th>
                        <th><?= $textbotlang['panel']['dashColBalance'] ?></th>
                        <th><?= $textbotlang['panel']['dashColGroup'] ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentUsers)): ?>
                        <tr>
                            <td colspan="4">
                                <div class="empty" style="padding:24px">
                                    <p><?= $textbotlang['panel']['dashNoUsersYet'] ?></p>
                                </div>
                            </td>
                        </tr>
                    <?php else:
                        foreach ($recentUsers as $u):
                            $agent = $u['agent'] ?? 'f';
                            $isBlocked = ($u['User_Status'] ?? '') === 'block';
                            $name = $u['namecustom'] ?? '';
                            if ($name === 'none')
                                $name = '';
                            $uname = $u['username'] ?? '';
                            if ($uname === 'none')
                                $uname = '';
                            ?>
                            <tr>
                                <td class="cm cf"><?= htmlspecialchars($u['id']) ?></td>
                                <td>
                                    <?php if ($name): ?>
                                        <span class="cs"><?= htmlspecialchars(trunc($name, 14)) ?></span>
                                    <?php elseif ($uname): ?>
                                        <span class="cm" style="color:var(--ac)">@<?= htmlspecialchars(trunc($uname, 12)) ?></span>
                                    <?php else: ?>
                                        <span class="cf">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="cn" style="white-space:nowrap">
                                    <?= number_format((int) ($u['Balance'] ?? 0)) ?> <span class="cf"><?= $textbotlang['panel']['dashTomanShort2'] ?></span>
                                </td>
                                <td>
                                    <?php if ($isBlocked): ?>
                                        <span class="tag tag-no" style="font-size:.65rem"><?= $textbotlang['panel']['dashLabelBlocked'] ?></span>
                                    <?php else: ?>
                                        <span class="tag <?= user_role_tag($agent) ?>" style="font-size:.65rem">
                                            <?= user_role_label($agent) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="js/dashboard.js?v=<?= filemtime(__DIR__ . '/js/dashboard.js') ?>"></script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
