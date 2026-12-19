<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/features.php';
require_auth();
shopEnsureFeatureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $keyId = (int) ($_POST['key_id'] ?? 0);
    $active = (int) ($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
    if ($keyId > 0) {
        try {
            db_query($pdo, "UPDATE shop_api_keys SET is_active = ? WHERE id = ?", [$active, $keyId]);
            panel_audit_log($pdo, (string) ($_SESSION['admin_user'] ?? 'admin'), $active === 1 ? 'apikey_activate' : 'apikey_revoke', 'shop_api_key', (string) $keyId);
            flash('success', $active === 1 ? panelShopT('enable') : panelShopT('ak_revoked'));
        } catch (Throwable $e) {
            error_log('panel shop_keys error: ' . $e->getMessage());
            flash('error', panelShopT('op_failed'));
        }
    }
    header('Location: shop_keys.php');
    exit;
}

$keys = db_fetchAll($pdo, "
    SELECT k.id, k.user_id, k.is_active, k.created_at, k.last_used_at,
           LEFT(k.api_key, 11) AS key_prefix,
           u.username, u.Balance
    FROM shop_api_keys k
    LEFT JOIN user u ON u.id = k.user_id
    ORDER BY k.is_active DESC, k.id DESC
    LIMIT 200
");

$pageTitle = panelShopT('ak_title');
$pageLede = panelShopT('ak_lede');
$activeNav = 'shop_keys';
$csrf = csrf_token();
include __DIR__ . '/inc/layout_head.php';
?>

<div class="card fade-up">
    <div class="tbl-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th><?= htmlspecialchars(panelShopT('ak_user'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('ak_balance'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('ak_format'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('status'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('ak_last_used'), ENT_QUOTES, 'UTF-8') ?></th>
                    <th><?= htmlspecialchars(panelShopT('action'), ENT_QUOTES, 'UTF-8') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($keys)): ?>
                    <tr><td colspan="7"><div class="empty" style="padding:24px"><p><?= htmlspecialchars(panelShopT('ak_empty'), ENT_QUOTES, 'UTF-8') ?></p></div></td></tr>
                <?php else: foreach ($keys as $k):
                    $isHashed = str_starts_with((string) ($k['key_prefix'] ?? ''), 'sha256:');
                ?>
                    <tr>
                        <td class="cm cf"><?= (int) $k['id'] ?></td>
                        <td>
                            <span class="cm"><?= htmlspecialchars((string) $k['user_id'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php if (!empty($k['username']) && $k['username'] !== 'none'): ?>
                                <span class="cf"> · @<?= htmlspecialchars((string) $k['username'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="cn"><?= number_format((int) ($k['Balance'] ?? 0)) ?></td>
                        <td><span class="tag <?= $isHashed ? 'tag-ok' : 'tag-warn' ?>"><?= $isHashed ? 'SHA-256' : 'Legacy' ?></span></td>
                        <td><span class="tag <?= (int) $k['is_active'] === 1 ? 'tag-ok' : 'tag-no' ?>"><?= (int) $k['is_active'] === 1 ? htmlspecialchars(panelShopT('active'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('ak_revoked'), ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td class="cf"><?= htmlspecialchars((string) ($k['last_used_at'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <form method="post" style="display:inline">
                                <input type="hidden" name="_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="key_id" value="<?= (int) $k['id'] ?>">
                                <input type="hidden" name="is_active" value="<?= (int) $k['is_active'] === 1 ? 0 : 1 ?>">
                                <button class="ui-btn-sm <?= (int) $k['is_active'] === 1 ? 'danger' : '' ?>" type="submit"><?= (int) $k['is_active'] === 1 ? htmlspecialchars(panelShopT('ak_btn_revoke'), ENT_QUOTES, 'UTF-8') : htmlspecialchars(panelShopT('enable'), ENT_QUOTES, 'UTF-8') ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
