<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/features.php';
require_once __DIR__ . '/../panels/OutageRadar.php';
require_auth();

radar_ensure_schema($pdo);
shopEnsureFeatureSchema($pdo);
$adminUser = (string) ($_SESSION['admin_user'] ?? $_SESSION['panel_user'] ?? 'admin');
$flashMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'refresh_radar') {
    csrf_check_post();
    $snap = radar_refresh_all($pdo, 'IR', 15);
    panel_audit_log($pdo, $adminUser, 'radar_refresh', 'outage_radar', 'IR', [
        'overall_status' => $snap['overall_status'],
        'score' => $snap['score'],
    ]);
    $flashMsg = panelShopT('rd_flash_refreshed');
} else {
    $snap = radar_get_snapshot($pdo, 'IR', true);
}

/**
 * Pure inline SVG sparkline helper (zero external chart libraries).
 */
function radar_svg_sparkline(array $points, string $stroke = '#22C55E', float $maxHint = 0): string
{
    $vals = array_values(array_filter($points, static fn($v) => $v !== null && is_numeric($v)));
    if (count($vals) < 2) {
        return '<div class="radar-empty-chart">' . htmlspecialchars(panelShopT('rd_no_chart_data'), ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $w = 320;
    $h = 72;
    $pad = 6;
    $min = min($vals);
    $max = $maxHint > 0 ? max($maxHint, max($vals)) : max($vals);
    $span = max(1e-6, $max - $min);
    $coords = [];
    $n = count($vals);
    foreach ($vals as $i => $v) {
        $x = round($pad + ($i / ($n - 1)) * ($w - $pad * 2), 1);
        $y = round(($h - $pad) - ((($v - $min) / $span) * ($h - $pad * 2)), 1);
        $coords[] = "{$x},{$y}";
    }
    $poly = implode(' ', $coords);
    $fill = "{$pad}," . ($h - $pad) . " {$poly} " . ($w - $pad) . "," . ($h - $pad);
    return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="radar-spark" role="img" aria-label="signal timeline">'
        . '<line x1="' . $pad . '" y1="' . ($h / 2) . '" x2="' . ($w - $pad) . '" y2="' . ($h / 2) . '" stroke="currentColor" stroke-opacity="0.14" stroke-dasharray="3 3"/>'
        . '<polygon points="' . $fill . '" fill="' . htmlspecialchars($stroke, ENT_QUOTES, 'UTF-8') . '" fill-opacity="0.14"/>'
        . '<polyline points="' . $poly . '" fill="none" stroke="' . htmlspecialchars($stroke, ENT_QUOTES, 'UTF-8') . '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'
        . '</svg>';
}

$statusColor = match ($snap['overall_status']) {
    'normal' => '#22C55E',
    'degraded' => '#F59E0B',
    'major_outage' => '#FB375F',
    default => '#3B82F6',
};

$pageTitle = panelShopT('rd_title');
$pageLede = panelShopT('rd_lede');
$activeNav = 'outage_radar';
include __DIR__ . '/inc/layout_head.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="card diag-card-pad fade-up" style="border-inline-start:3px solid var(--ok, #22C55E)">
        <?= htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8') ?>
    </div>
<?php endif; ?>

<section class="radar-hero card fade-up" style="--radar-color: <?= htmlspecialchars($statusColor, ENT_QUOTES, 'UTF-8') ?>">
    <div class="radar-hero-left">
        <div class="radar-dish" aria-hidden="true">
            <svg viewBox="0 0 120 120" class="radar-svg">
                <circle cx="60" cy="60" r="52" class="radar-ring"/>
                <circle cx="60" cy="60" r="34" class="radar-ring"/>
                <circle cx="60" cy="60" r="16" class="radar-ring"/>
                <line x1="8" y1="60" x2="112" y2="60" class="radar-axis"/>
                <line x1="60" y1="8" x2="60" y2="112" class="radar-axis"/>
                <g class="radar-sweep">
                    <path d="M60 60 L60 8 A52 52 0 0 1 106 34 Z" fill="var(--radar-color)" fill-opacity="0.22"/>
                    <line x1="60" y1="60" x2="106" y2="34" stroke="var(--radar-color)" stroke-width="2"/>
                </g>
                <circle cx="60" cy="60" r="5" fill="var(--radar-color)" class="radar-core"/>
            </svg>
        </div>
        <div>
            <div class="radar-eyebrow"><span class="pulse-dot" style="--dot-color:<?= htmlspecialchars($statusColor, ENT_QUOTES, 'UTF-8') ?>"></span> <?= htmlspecialchars(panelShopT('rd_country_ir'), ENT_QUOTES, 'UTF-8') ?></div>
            <h2 class="radar-title"><?= htmlspecialchars(radar_status_label((string) $snap['overall_status'], $panelLang), ENT_QUOTES, 'UTF-8') ?></h2>
            <div class="radar-meta mono">
                <?= htmlspecialchars(panelShopT('rd_composite_score'), ENT_QUOTES, 'UTF-8') ?>: <strong><?= $snap['score'] !== null ? (int) $snap['score'] . '/100' : '—' ?></strong>
                · <?= htmlspecialchars(panelShopT('rd_last_update'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars(radar_format_tehran($snap['fetched_at'], $panelLang), ENT_QUOTES, 'UTF-8') ?>
            </div>
        </div>
    </div>
    <div class="radar-hero-actions">
        <form method="POST" style="margin:0">
            <input type="hidden" name="_csrf" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="refresh_radar">
            <button type="submit" class="btn btn-primary"><?= htmlspecialchars(panelShopT('rd_btn_refresh'), ENT_QUOTES, 'UTF-8') ?></button>
        </form>
        <a href="user_diagnostics.php" class="btn btn-ghost"><?= htmlspecialchars(panelShopT('nav_user_diagnostics'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>
</section>

<div class="radar-grid">
    <?php
    $sourceOrder = ['ioda', 'ooni', 'cloudflare', 'custom_feed'];
    foreach ($sourceOrder as $idx => $key):
        $s = $snap['sources'][$key] ?? null;
        if (!$s) {
            continue;
        }
        $st = (string) $s['status'];
        $sColor = match ($st) {
            'normal' => '#22C55E',
            'degraded' => '#F59E0B',
            'major_outage' => '#FB375F',
            'token_required', 'reference_only' => '#3B82F6',
            default => '#94A3B8',
        };
        $stLabel = radar_status_label($st, $panelLang);
        $detailText = radar_localized_detail($key, is_array($s['summary']) ? $s['summary'] : [], $panelLang);
    ?>
        <article class="card radar-card fade-up" style="animation-delay: <?= (int) ($idx * 55) ?>ms;--card-signal:<?= htmlspecialchars($sColor, ENT_QUOTES, 'UTF-8') ?>">
            <div class="radar-card-head">
                <div>
                    <div class="radar-source-name"><?= htmlspecialchars((string) ($s['summary']['label'] ?? $key), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="radar-source-time mono"><?= htmlspecialchars(radar_format_tehran($s['fetched_at'], $panelLang), ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <span class="radar-pill" style="color:<?= htmlspecialchars($sColor, ENT_QUOTES, 'UTF-8') ?>;border-color:<?= htmlspecialchars($sColor, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($stLabel, ENT_QUOTES, 'UTF-8') ?><?= $s['score'] !== null ? ' · ' . (int) $s['score'] : '' ?>
                </span>
            </div>

            <p class="radar-detail"><?= htmlspecialchars($detailText, ENT_QUOTES, 'UTF-8') ?></p>

            <?php if ($key === 'ioda' && !empty($s['series'])): ?>
                <?= radar_svg_sparkline(array_column($s['series'], 'v'), $sColor) ?>
            <?php elseif ($key === 'ooni' && !empty($s['series'])): ?>
                <?= radar_svg_sparkline(array_column($s['series'], 'bad_pct'), $sColor, 100) ?>
                <div class="radar-caption"><?= htmlspecialchars(panelShopT('rd_ooni_caption'), ENT_QUOTES, 'UTF-8') ?></div>
            <?php elseif ($key === 'cloudflare' && !empty($s['series'])): ?>
                <ul class="radar-event-list">
                    <?php foreach (array_slice($s['series'], 0, 4) as $ev): ?>
                        <li>
                            <span class="mono"><?= htmlspecialchars(substr((string) ($ev['start'] ?? ''), 0, 16), ENT_QUOTES, 'UTF-8') ?></span>
                            — <?= htmlspecialchars((string) ($ev['scope'] ?? 'IR'), ENT_QUOTES, 'UTF-8') ?>
                            (<?= htmlspecialchars((string) ($ev['cause'] ?: $ev['type'] ?: 'anomaly'), ENT_QUOTES, 'UTF-8') ?>)
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php elseif ($key === 'custom_feed' && !empty($s['summary']['links'])): ?>
                <div class="radar-ref-links">
                    <?php foreach ($s['summary']['links'] as $lnk): ?>
                        <a href="<?= htmlspecialchars((string) $lnk['url'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer" class="btn btn-ghost" style="font-size:.82rem">
                            <?= htmlspecialchars((string) $lnk['name'], ENT_QUOTES, 'UTF-8') ?> ↗
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($s['error_msg'])): ?>
                <div class="radar-err mono"><?= htmlspecialchars(panelShopT('rd_err_details'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) $s['error_msg'], ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
</div>

<div class="card diag-card-pad fade-up" style="margin-top:16px">
    <h3 style="margin:0 0 8px 0;font-size:.95rem"><?= htmlspecialchars(panelShopT('rd_guide_title'), ENT_QUOTES, 'UTF-8') ?></h3>
    <ul style="margin:0;padding-inline-start:18px;font-size:.86rem;line-height:1.75;color:var(--text2,inherit)">
        <li><?= htmlspecialchars(panelShopT('rd_guide_1'), ENT_QUOTES, 'UTF-8') ?></li>
        <li><?= htmlspecialchars(panelShopT('rd_guide_2'), ENT_QUOTES, 'UTF-8') ?></li>
        <li><?= htmlspecialchars(panelShopT('rd_guide_3'), ENT_QUOTES, 'UTF-8') ?></li>
        <li><?= htmlspecialchars(panelShopT('rd_guide_4'), ENT_QUOTES, 'UTF-8') ?></li>
    </ul>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
