<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

try {
  $col = $pdo->query("SHOW COLUMNS FROM category LIKE 'parent_id'")->fetch();
  if (!$col) {
    $pdo->exec("ALTER TABLE category ADD COLUMN parent_id INT NOT NULL DEFAULT 0 AFTER remark");
  }
} catch (Throwable $e) {
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
  csrf_check_post();
  $remark = trim($_POST['remark'] ?? '');
  $parentId = max(0, (int) ($_POST['parent_id'] ?? 0));
  $salesStatus = in_array((string) ($_POST['sales_status'] ?? 'active'), ['active', 'renew_only', 'new_users_only', 'paused'], true) ? (string) $_POST['sales_status'] : 'active';
  $pauseMsg = trim((string) ($_POST['pause_message'] ?? ''));
  $hideInBuy = !empty($_POST['hide_in_buy']) ? 1 : 0;
  $allowDiscount = !empty($_POST['allow_discount']) ? 1 : 0;
  $allowChangeLoc = !empty($_POST['allow_change_location']) ? 1 : 0;
  $maxBuy = max(0, (int) ($_POST['max_buy_per_user'] ?? 0));
  if ($remark === '') {
    flash('error', $textbotlang['panel']['categoryNameRequired']);
    header('Location: category.php');
    exit;
  }
  if (db_count($pdo, "SELECT COUNT(*) FROM category WHERE remark = ?", [$remark])) {
    flash('error', $textbotlang['panel']['categoryNameExists']);
    header('Location: category.php');
    exit;
  }
  try {
    db_query($pdo, "INSERT INTO category (remark, parent_id, sales_status, pause_message, hide_in_buy, allow_discount, allow_change_location, max_buy_per_user) VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [$remark, $parentId, $salesStatus, $pauseMsg !== '' ? $pauseMsg : null, $hideInBuy, $allowDiscount, $allowChangeLoc, $maxBuy]);
    db_query($pdo, "UPDATE category SET display_order = id WHERE id = ?", [$pdo->lastInsertId()]);
    flash('success', $textbotlang['panel']['categoryAdded']);
  } catch (Exception $e) {
    flash('error', $textbotlang['panel']['productDbError'] . $e->getMessage());
  }
  header('Location: category.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
  csrf_check_post();
  $cid = (int) ($_POST['edit_id'] ?? 0);
  $remark = trim($_POST['remark'] ?? '');
  $parentId = max(0, (int) ($_POST['parent_id'] ?? 0));
  $salesStatus = in_array((string) ($_POST['sales_status'] ?? 'active'), ['active', 'renew_only', 'new_users_only', 'paused'], true) ? (string) $_POST['sales_status'] : 'active';
  $pauseMsg = trim((string) ($_POST['pause_message'] ?? ''));
  $hideInBuy = !empty($_POST['hide_in_buy']) ? 1 : 0;
  $allowDiscount = !empty($_POST['allow_discount']) ? 1 : 0;
  $allowChangeLoc = !empty($_POST['allow_change_location']) ? 1 : 0;
  $maxBuy = max(0, (int) ($_POST['max_buy_per_user'] ?? 0));
  if ($parentId === $cid) {
    $parentId = 0;
  }
  if ($cid && $remark !== '') {
    try {
      $pdo->beginTransaction();
      update("category", "remark", $remark, "id", $cid);
      db_query($pdo, "UPDATE category SET parent_id = ?, sales_status = ?, pause_message = ?, hide_in_buy = ?, allow_discount = ?, allow_change_location = ?, max_buy_per_user = ? WHERE id = ?", [$parentId, $salesStatus, $pauseMsg !== '' ? $pauseMsg : null, $hideInBuy, $allowDiscount, $allowChangeLoc, $maxBuy, $cid]);
      if (isset($_POST['position'])) {
        move_display_order($pdo, 'category', $cid, (int) $_POST['position']);
      }
      $pdo->commit();
      flash('success', $textbotlang['panel']['categoryEdited']);
    } catch (Exception $e) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      flash('error', $textbotlang['panel']['productErrorPrefix'] . $e->getMessage());
    }
  }
  header('Location: category.php');
  exit;
}

if (isset($_GET['delete'])) {
  csrf_check_get();
  db_query($pdo, "DELETE FROM category WHERE id = ?", [(int) $_GET['delete']]);
  flash('success', $textbotlang['panel']['categoryDeleted']);
  header('Location: category.php');
  exit;
}

$categories = db_fetchAll($pdo, "SELECT * FROM category ORDER BY display_order, id");
$catById = [];
foreach ($categories as $cRow) {
  $catById[(int) $cRow['id']] = $cRow;
}
$orderedCategories = [];
$emitCatTree = function (int $parentId, int $depth) use (&$emitCatTree, &$categories, &$orderedCategories) {
  foreach ($categories as $cRow) {
    if ((int) ($cRow['parent_id'] ?? 0) === $parentId) {
      $cRow['_depth'] = $depth;
      $orderedCategories[] = $cRow;
      if ($depth < 4) {
        $emitCatTree((int) $cRow['id'], $depth + 1);
      }
    }
  }
};
$emitCatTree(0, 0);
// Include any orphaned rows if a parent was deleted
if (count($orderedCategories) < count($categories)) {
  $seen = array_column($orderedCategories, 'id');
  foreach ($categories as $cRow) {
    if (!in_array($cRow['id'], $seen, true)) {
      $cRow['_depth'] = 0;
      $orderedCategories[] = $cRow;
    }
  }
}

$pageTitle = $textbotlang['panel']['categoryPageTitle'];
$pageLede = $textbotlang['panel']['categoryPageLede'];
$activeNav = 'category';
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:18px" class="fade-up">
  <div style="font-size:.85rem;color:var(--mute)"><?= count($categories) ?> <?= $textbotlang['panel']['categoryCount'] ?></div>
  <button class="btn btn-primary" onclick="openModal('addModal')"><?= icon('plus', 14) ?> <?= $textbotlang['panel']['categoryCreateBtn'] ?></button>
</div>

<div class="card fade-up d1">
  <?php if (empty($categories)): ?>
    <div class="empty" style="padding:60px 20px">
      <svg class="ill" viewBox="0 0 200 160" fill="none" xmlns="http://www.w3.org/2000/svg">
        <rect x="40" y="30" width="120" height="100" rx="12" fill="var(--surface-3)" />
        <rect x="56" y="50" width="88" height="12" rx="6" fill="var(--border-strong)" />
        <rect x="56" y="72" width="60" height="8" rx="4" fill="var(--border)" />
        <rect x="56" y="90" width="72" height="8" rx="4" fill="var(--border)" />
        <rect x="56" y="108" width="44" height="8" rx="4" fill="var(--border)" />
        <circle cx="155" cy="125" r="22" fill="var(--accent-s)" stroke="var(--accent)" stroke-width="2" />
        <path d="M147 125h16M155 117v16" stroke="var(--accent)" stroke-width="2.5" stroke-linecap="round" />
      </svg>
      <p><?= $textbotlang['panel']['categoryEmpty'] ?></p>
      <button class="btn btn-primary" style="margin-top:14px" onclick="openModal('addModal')"><?= icon('plus', 14) ?>
        <?= $textbotlang['panel']['categoryCreateBtn'] ?></button>
    </div>
  <?php else: ?>
    <div class="toolbar">
      <div class="toolbar-title"><?= $textbotlang['panel']['categoryPageTitle'] ?> <small>(<?= count($categories) ?>)</small></div>
      <div class="search-box" style="min-width:220px">
        <?= icon('search', 14) ?>
        <input type="text" placeholder="<?= htmlspecialchars($textbotlang['panel']['categorySearchPlaceholder']) ?>" data-filter="catTbl">
        <button type="button" class="search-clear">✕</button>
      </div>
    </div>
    <div class="tbl-wrap">
      <table id="catTbl" class="tbl-xl">
        <thead>
          <tr>
            <th style="width:70px">#</th>
            <th><?= $textbotlang['panel']['categoryColName'] ?></th>
            <th><?= $panelLang === 'fa' ? 'وضعیت و قوانین فروش' : 'Sales Status & Rules' ?></th>
            <th style="width:110px;text-align:left"><?= $textbotlang['panel']['categoryColActions'] ?></th>
          </tr>
        </thead>
        <tbody>
          <?php $i = 1;
          foreach ($orderedCategories as $c):
            $pid = (int) ($c['parent_id'] ?? 0);
            $parentName = $pid > 0 && isset($catById[$pid]) ? $catById[$pid]['remark'] : '';
          ?>
            <tr>
              <td class="cf"><?= $i++ ?></td>
              <td class="cs">
                <?php if (!empty($c['_depth'])): ?>
                  <span class="cf" style="margin-inline-end:6px"><?= str_repeat('↳ ', (int) $c['_depth']) ?></span>
                <?php endif; ?>
                <?= htmlspecialchars($c['remark'] ?? '') ?>
                <?php if ($parentName !== ''): ?>
                  <span class="tag tag-info" style="margin-inline-start:6px"><?= $panelLang === 'fa' ? 'زیرمجموعه:' : 'Subcategory of:' ?> <?= htmlspecialchars($parentName) ?></span>
                <?php endif; ?>
              </td>
              <td>
                <?php
                  $cSt = (string) ($c['sales_status'] ?? 'active');
                  $stTag = match ($cSt) {
                    'paused'         => ['tag-no', $panelLang === 'fa' ? '⏸ فروش و تمدید متوقف' : '⏸ Sales & Renew Paused'],
                    'renew_only'     => ['tag-warn', $panelLang === 'fa' ? '🔄 فقط تمدید' : '🔄 Renew Only'],
                    'new_users_only' => ['tag-info', $panelLang === 'fa' ? '🆕 فقط کاربران جدید' : '🆕 New Users Only'],
                    default          => ['tag-ok', $panelLang === 'fa' ? '🟢 فعال (خرید و تمدید)' : '🟢 Active (Buy & Renew)'],
                  };
                ?>
                <span class="tag <?= $stTag[0] ?>"><?= $stTag[1] ?></span>
                <?php if (!empty($c['hide_in_buy'])): ?>
                  <span class="tag tag-plain"><?= $panelLang === 'fa' ? 'مخفی در خرید' : 'Hidden in Buy' ?></span>
                <?php endif; ?>
                <?php if (isset($c['allow_discount']) && (int) $c['allow_discount'] === 0): ?>
                  <span class="tag tag-plain"><?= $panelLang === 'fa' ? 'بدون تخفیف' : 'No Discount' ?></span>
                <?php endif; ?>
                <?php if (!empty($c['allow_change_location'])): ?>
                  <span class="tag tag-ok"><?= $panelLang === 'fa' ? '🌍 تغییر لوکیشن' : '🌍 Change Location' ?></span>
                <?php endif; ?>
                <?php if (!empty($c['max_buy_per_user'])): ?>
                  <span class="tag tag-info"><?= $panelLang === 'fa' ? 'سقف:' : 'Limit:' ?> <?= (int) $c['max_buy_per_user'] ?></span>
                <?php endif; ?>
              </td>
              <td>
                <div style="display:flex;gap:5px;justify-content:flex-end">
                  <button class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productEditBtn']) ?>"
                    onclick="openEditModal(<?= htmlspecialchars(json_encode($c + ['position' => $i - 1]), ENT_QUOTES) ?>)">
                    <?= icon('edit', 13) ?>
                  </button>
                  <a href="category.php?delete=<?= (int) $c['id'] ?>&_csrf=<?= csrf_token() ?>"
                    class="btn btn-no btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productDeleteBtn']) ?>"
                    data-confirm="<?= htmlspecialchars($textbotlang['panel']['categoryDeleteConfirm']) ?>">
                    <?= icon('trash', 13) ?>
                  </a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="modal-veil" id="addModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['categoryCreateTitle'] ?></h3>
      <button class="modal-x" onclick="closeModal('addModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['categoryNameLabel'] ?></label>
            <input type="text" name="remark" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['categoryNamePlaceholder']) ?>" required>
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'دسته والد (اختیاری — برای ساخت زیردسته انتخاب کنید)' : 'Parent Category (optional — select to create subcategory)' ?></label>
            <select name="parent_id" class="select">
              <option value="0"><?= $panelLang === 'fa' ? '— دسته اصلی (سطح اول) —' : '— Root Category (Top Level) —' ?></option>
              <?php foreach ($orderedCategories as $optC): ?>
                <option value="<?= (int) $optC['id'] ?>"><?= str_repeat('↳ ', (int) $optC['_depth']) . htmlspecialchars($optC['remark'] ?? '') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'وضعیت فروش دسته‌بندی' : 'Category Sales Status' ?></label>
            <select name="sales_status" class="select">
              <option value="active"><?= $panelLang === 'fa' ? '🟢 فعال (فروش جدید + تمدید)' : '🟢 Active (New Sales + Renew)' ?></option>
              <option value="renew_only"><?= $panelLang === 'fa' ? '🔄 فقط تمدید (خرید جدید بسته)' : '🔄 Renew Only (New Sales Closed)' ?></option>
              <option value="new_users_only"><?= $panelLang === 'fa' ? '🆕 فقط کاربران جدید (خرید اول)' : '🆕 New Users Only (First Purchase)' ?></option>
              <option value="paused"><?= $panelLang === 'fa' ? '⏸ متوقف کامل (فروش و تمدید بسته)' : '⏸ Fully Paused (Sales & Renew Closed)' ?></option>
            </select>
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'پیام اختصاصی هنگام توقف / فقط تمدید (اختیاری)' : 'Custom Message When Paused / Renew-Only (optional)' ?></label>
            <input type="text" name="pause_message" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً: ظرفیت این دسته تکمیل شده و فقط تمدید باز است' : 'e.g. Category capacity is full; renewals only' ?>">
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'سقف خرید هر کاربر از این دسته (۰ = نامحدود)' : 'Max Purchases Per User (0 = unlimited)' ?></label>
            <input type="number" min="0" name="max_buy_per_user" class="input mono" dir="ltr" value="0">
          </div>
          <div class="field full" style="display:flex;gap:16px;flex-wrap:wrap">
            <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="hide_in_buy" value="1"> <?= $panelLang === 'fa' ? 'مخفی در لیست خرید جدید' : 'Hide in New Purchase List' ?></label>
            <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="allow_discount" value="1" checked> <?= $panelLang === 'fa' ? 'اجازه اعمال کد تخفیف' : 'Allow Discount Codes' ?></label>
            <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="allow_change_location" value="1"> <?= $panelLang === 'fa' ? '🌍 اجازه تغییر لوکیشن' : '🌍 Allow Change Location' ?></label>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('plus', 13) ?> <?= $textbotlang['panel']['categorySaveBtn'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('addModal')"><?= $textbotlang['panel']['categoryCancelBtn'] ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal-veil" id="editModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['categoryEditTitle'] ?></h3>
      <button class="modal-x" onclick="closeModal('editModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="edit_id" id="edit_id">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['categoryNameLabel'] ?></label>
            <input type="text" name="remark" id="edit_remark" class="input" required>
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'دسته والد (اختیاری)' : 'Parent Category (optional)' ?></label>
            <select name="parent_id" id="edit_parent_id" class="select">
              <option value="0"><?= $panelLang === 'fa' ? '— دسته اصلی (سطح اول) —' : '— Root Category (Top Level) —' ?></option>
              <?php foreach ($orderedCategories as $optC): ?>
                <option value="<?= (int) $optC['id'] ?>"><?= str_repeat('↳ ', (int) $optC['_depth']) . htmlspecialchars($optC['remark'] ?? '') ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field full">
            <label><?= $textbotlang['panel']['categoryFieldPosition'] ?></label>
            <input type="number" name="position" id="edit_position" class="input" min="1" max="<?= count($categories) ?>" required>
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'وضعیت فروش دسته‌بندی' : 'Category Sales Status' ?></label>
            <select name="sales_status" id="edit_sales_status" class="select">
              <option value="active"><?= $panelLang === 'fa' ? '🟢 فعال (فروش جدید + تمدید)' : '🟢 Active (New Sales + Renew)' ?></option>
              <option value="renew_only"><?= $panelLang === 'fa' ? '🔄 فقط تمدید (خرید جدید بسته)' : '🔄 Renew Only (New Sales Closed)' ?></option>
              <option value="new_users_only"><?= $panelLang === 'fa' ? '🆕 فقط کاربران جدید (خرید اول)' : '🆕 New Users Only (First Purchase)' ?></option>
              <option value="paused"><?= $panelLang === 'fa' ? '⏸ متوقف کامل (فروش و تمدید بسته)' : '⏸ Fully Paused (Sales & Renew Closed)' ?></option>
            </select>
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'پیام اختصاصی هنگام توقف / فقط تمدید (اختیاری)' : 'Custom Message When Paused / Renew-Only (optional)' ?></label>
            <input type="text" name="pause_message" id="edit_pause_message" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً: ظرفیت این دسته تکمیل شده و فقط تمدید باز است' : 'e.g. Category capacity is full; renewals only' ?>">
          </div>
          <div class="field full">
            <label><?= $panelLang === 'fa' ? 'سقف خرید هر کاربر از این دسته (۰ = نامحدود)' : 'Max Purchases Per User (0 = unlimited)' ?></label>
            <input type="number" min="0" name="max_buy_per_user" id="edit_max_buy_per_user" class="input mono" dir="ltr" value="0">
          </div>
          <div class="field full" style="display:flex;gap:16px;flex-wrap:wrap">
            <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="hide_in_buy" id="edit_hide_in_buy" value="1"> <?= $panelLang === 'fa' ? 'مخفی در لیست خرید جدید' : 'Hide in New Purchase List' ?></label>
            <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="allow_discount" id="edit_allow_discount" value="1"> <?= $panelLang === 'fa' ? 'اجازه اعمال کد تخفیف' : 'Allow Discount Codes' ?></label>
            <label style="display:flex;align-items:center;gap:6px;font-size:.82rem"><input type="checkbox" name="allow_change_location" id="edit_allow_change_location" value="1"> <?= $panelLang === 'fa' ? '🌍 اجازه تغییر لوکیشن' : '🌍 Allow Change Location' ?></label>
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= $textbotlang['panel']['categorySaveChangeBtn'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('editModal')"><?= $textbotlang['panel']['categoryCancelBtn'] ?></button>
      </div>
    </form>
  </div>
</div>

<script>
window.openEditModal = function(c) {
  document.getElementById('edit_id').value = c.id || '';
  document.getElementById('edit_remark').value = c.remark || '';
  document.getElementById('edit_position').value = c.position || '';
  document.getElementById('edit_sales_status').value = c.sales_status || 'active';
  document.getElementById('edit_pause_message').value = c.pause_message || '';
  document.getElementById('edit_max_buy_per_user').value = c.max_buy_per_user || 0;
  document.getElementById('edit_hide_in_buy').checked = String(c.hide_in_buy || '0') === '1';
  document.getElementById('edit_allow_discount').checked = String(c.allow_discount ?? '1') !== '0';
  document.getElementById('edit_allow_change_location').checked = String(c.allow_change_location || '0') === '1';
  var pSel = document.getElementById('edit_parent_id');
  if (pSel) {
    pSel.value = String(c.parent_id || 0);
    for (var i = 0; i < pSel.options.length; i++) {
      pSel.options[i].disabled = (pSel.options[i].value === String(c.id || ''));
    }
  }
  openModal('editModal');
};
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
