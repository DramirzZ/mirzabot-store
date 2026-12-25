<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();

// Ensure custom-volume columns exist on existing installs
try {
  $colCheck = $pdo->query("SHOW COLUMNS FROM product LIKE 'is_custom_volume'")->fetch();
  if (!$colCheck) {
    $pdo->exec("ALTER TABLE product ADD COLUMN is_custom_volume TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN min_volume DECIMAL(12,4) NOT NULL DEFAULT 0, ADD COLUMN max_volume DECIMAL(12,4) NOT NULL DEFAULT 0");
  }
} catch (Throwable $e) {
}

$parseDecimalVol = static function ($raw): string {
  $s = strtr(trim((string) $raw), [
    '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
    '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
    '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ',' => '.', '/' => '.', '٫' => '.',
  ]);
  if ($s === '' || !is_numeric($s) || (float) $s <= 0) {
    return '0';
  }
  $clean = rtrim(rtrim(sprintf('%.4f', round((float) $s, 4)), '0'), '.');
  return $clean === '' ? '0' : $clean;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
  csrf_check_post();
  $name = trim($_POST['name_product'] ?? '');
  if ($name === '') {
    flash('error', $textbotlang['panel']['productNameRequired']);
    header('Location: product.php');
    exit;
  }
  if (db_count($pdo, "SELECT COUNT(*) FROM product WHERE name_product = ?", [$name])) {
    flash('error', $textbotlang['panel']['productNameExists']);
    header('Location: product.php');
    exit;
  }
  $isCustom = !empty($_POST['is_custom_volume']) ? 1 : 0;
  $minVolStr = $parseDecimalVol($_POST['min_volume'] ?? '0');
  $maxVolStr = $parseDecimalVol($_POST['max_volume'] ?? '0');
  if ($isCustom) {
    if ((float) $minVolStr <= 0 || (float) $maxVolStr < (float) $minVolStr) {
      flash('error', $panelLang === 'fa' ? 'در حالت حجم دلخواه، حداقل و حداکثر حجم را به درستی وارد کنید (حداکثر >= حداقل > 0).' : 'In custom-volume mode, enter valid min and max volumes (max >= min > 0).');
      header('Location: product.php');
      exit;
    }
    $volStr = $minVolStr;
  } else {
    $volStr = $parseDecimalVol($_POST['volume_product'] ?? '0');
  }
  $code = bin2hex(random_bytes(2));
  try {
    db_query(
      $pdo,
      "INSERT INTO product (name_product,code_product,price_product,Volume_constraint,Service_time,Location,agent,data_limit_reset,note,category,hide_panel,one_buy_status) VALUES (?,?,?,?,?,?,?,'no_reset',?,?,'{}','0')",
      [$name, $code, (int) ($_POST['price_product'] ?? 0), $volStr, (int) ($_POST['time_product'] ?? 0), $_POST['namepanel'] ?? '', $_POST['agent_product'] ?? '', $_POST['note_product'] ?? '', $_POST['category_product'] ?? '']
    );
    db_query($pdo, "UPDATE product SET display_order = id, limit_ip = ?, is_custom_volume = ?, min_volume = ?, max_volume = ? WHERE id = ?", [max(0, (int) ($_POST['limit_ip'] ?? 0)), $isCustom, $minVolStr, $maxVolStr, $pdo->lastInsertId()]);
    flash('success', $textbotlang['panel']['productAddedPrefix'] . $name . $textbotlang['panel']['productAddedSuffix']);
  } catch (Exception $e) {
    flash('error', $textbotlang['panel']['productDbError'] . $e->getMessage());
  }
  header('Location: product.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
  csrf_check_post();
  $bt = $textbotlang['panel'];
  $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
  $op = (string) ($_POST['op'] ?? '');
  $valRaw = trim((string) ($_POST['value'] ?? ''));
  $valNorm = strtr($valRaw, [
    '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
    '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
    '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    '−' => '-', '–' => '-', ',' => '', '٬' => '',
  ]);
  $roundStep = (int) ($_POST['round_step'] ?? 0);
  if (!in_array($roundStep, [0, 1000, 5000, 10000], true)) {
    $roundStep = 0;
  }
  $roundPrice = static function (float $amount) use ($roundStep): int {
    $p = max(0, (int) round($amount));
    if ($roundStep > 0 && $p > 0) {
      $p = (int) (round($p / $roundStep) * $roundStep);
    }
    return max(0, $p);
  };
  $textOps = ['category' => 'category', 'agent' => 'agent', 'location' => 'Location'];
  $fail = function ($msg) {
    flash('error', $msg);
    header('Location: product.php');
    exit;
  };
  try {
    if ($op === 'migrate_panel') {
      $srcPanel = trim((string) ($_POST['source_panel'] ?? ''));
      if ($srcPanel === '' || $valRaw === '') {
        $fail($panelLang === 'fa' ? 'لطفاً پنل مبدأ و پنل مقصد را انتخاب کنید.' : 'Please select both source and destination panels.');
      }
      if ($srcPanel === $valRaw) {
        $fail($panelLang === 'fa' ? 'پنل مبدأ و پنل مقصد نمی‌توانند یکسان باشند.' : 'Source and destination panels cannot be identical.');
      }
      $stmt = $pdo->prepare("UPDATE product SET Location = ? WHERE Location = ?");
      $stmt->execute([$valRaw, $srcPanel]);
      $affected = $stmt->rowCount();
      if (function_exists('clearSelectCache')) {
        clearSelectCache('product');
      }
      flash('success', $panelLang === 'fa'
        ? "انتقال کامل شد: {$affected} پلن از «{$srcPanel}» به «{$valRaw}» منتقل شد."
        : "Migration complete: {$affected} plans moved from \"{$srcPanel}\" to \"{$valRaw}\".");
      header('Location: product.php');
      exit;
    }

    if (!$ids) {
      $fail($bt['bulkErrNone']);
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $affected = count($ids);

    if (isset($textOps[$op])) {
      if ($op === 'agent' && !in_array($valRaw, ['f', 'n', 'n2'], true)) {
        $fail($bt['bulkErrAgent']);
      }
      db_query($pdo, "UPDATE product SET {$textOps[$op]} = ? WHERE id IN ($in)", array_merge([$valRaw], $ids));
    } elseif ($op === 'status') {
      db_query($pdo, "UPDATE product SET status_product = ? WHERE id IN ($in)", array_merge([$valRaw === 'disable' ? 'disable' : 'active'], $ids));
    } elseif ($op === 'price_percent') {
      if (!preg_match('/^[+-]?\d{1,4}(\.\d+)?$/', $valNorm) || (float) $valNorm <= -100 || (float) $valNorm > 1000) {
        $fail($bt['bulkErrPercent']);
      }
      $pct = (float) $valNorm;
      $sel = $pdo->prepare("SELECT id, price_product FROM product WHERE id IN ($in)");
      $sel->execute($ids);
      $upd = $pdo->prepare("UPDATE product SET price_product = ? WHERE id = ?");
      $pdo->beginTransaction();
      foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $priceRow) {
        $newPrice = $roundPrice(floatval($priceRow['price_product']) * (1 + $pct / 100));
        $upd->execute([(string) $newPrice, $priceRow['id']]);
      }
      $pdo->commit();
    } elseif ($op === 'price_delta') {
      if (!preg_match('/^[+-]?\d+$/', $valNorm)) {
        $fail($panelLang === 'fa' ? 'مبلغ تغییر قیمت نامعتبر است (مثلاً 10000 یا -5000).' : 'Invalid price delta amount (e.g. 10000 or -5000).');
      }
      $delta = (int) $valNorm;
      $sel = $pdo->prepare("SELECT id, price_product FROM product WHERE id IN ($in)");
      $sel->execute($ids);
      $upd = $pdo->prepare("UPDATE product SET price_product = ? WHERE id = ?");
      $pdo->beginTransaction();
      foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $priceRow) {
        $newPrice = $roundPrice(floatval($priceRow['price_product']) + $delta);
        $upd->execute([(string) $newPrice, $priceRow['id']]);
      }
      $pdo->commit();
    } elseif ($op === 'price_set') {
      if (!preg_match('/^\d+$/', $valNorm)) {
        $fail($panelLang === 'fa' ? 'قیمت ثابت باید عدد صحیح غیرمنفی باشد.' : 'Fixed price must be a non-negative integer.');
      }
      db_query($pdo, "UPDATE product SET price_product = ? WHERE id IN ($in)", array_merge([(string) max(0, (int) $valNorm)], $ids));
    } elseif ($op === 'volume_set') {
      $volStr = $parseDecimalVol($valRaw);
      db_query($pdo, "UPDATE product SET Volume_constraint = ?, is_custom_volume = 0 WHERE id IN ($in)", array_merge([$volStr], $ids));
    } elseif ($op === 'time_set') {
      if (!preg_match('/^\d+$/', $valNorm)) {
        $fail($panelLang === 'fa' ? 'مدت زمان باید عدد صحیح غیرمنفی (برحسب روز) باشد.' : 'Duration must be a non-negative integer (in days).');
      }
      db_query($pdo, "UPDATE product SET Service_time = ? WHERE id IN ($in)", array_merge([(int) $valNorm], $ids));
    } elseif ($op === 'clone_to_panel') {
      if ($valRaw === '') {
        $fail($panelLang === 'fa' ? 'لطفاً پنل مقصد را انتخاب کنید.' : 'Please select a destination panel.');
      }
      $suffix = trim((string) ($_POST['clone_suffix'] ?? ''));
      $sel = $pdo->prepare("SELECT * FROM product WHERE id IN ($in) ORDER BY display_order, id");
      $sel->execute($ids);
      $rowsToClone = $sel->fetchAll(PDO::FETCH_ASSOC);
      $ins = $pdo->prepare(
        "INSERT INTO product (name_product,code_product,price_product,Volume_constraint,Service_time,Location,agent,note,data_limit_reset,one_buy_status,inbounds,proxies,category,hide_panel,status_product,calendar_reset_day,limit_ip,is_custom_volume,min_volume,max_volume)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
      );
      $updOrd = $pdo->prepare("UPDATE product SET display_order = ? WHERE id = ?");
      $pdo->beginTransaction();
      $cloned = 0;
      foreach ($rowsToClone as $row) {
        $newCode = bin2hex(random_bytes(3));
        $newName = trim((string) $row['name_product'] . ($suffix !== '' ? ' ' . $suffix : ''));
        $ins->execute([
          $newName,
          $newCode,
          $row['price_product'],
          $row['Volume_constraint'],
          $row['Service_time'],
          $valRaw,
          $row['agent'],
          $row['note'],
          $row['data_limit_reset'] ?? 'no_reset',
          $row['one_buy_status'] ?? '0',
          $row['inbounds'] ?? null,
          $row['proxies'] ?? null,
          $row['category'] ?? '',
          $row['hide_panel'] ?? '{}',
          $row['status_product'] ?? 'active',
          $row['calendar_reset_day'] ?? 0,
          (int) ($row['limit_ip'] ?? 0),
          (int) ($row['is_custom_volume'] ?? 0),
          $row['min_volume'] ?? '0',
          $row['max_volume'] ?? '0',
        ]);
        $newId = (int) $pdo->lastInsertId();
        $updOrd->execute([$newId, $newId]);
        $cloned++;
      }
      $pdo->commit();
      $affected = $cloned;
    } elseif ($op === 'delete') {
      db_query($pdo, "DELETE FROM product WHERE id IN ($in)", $ids);
    } else {
      $fail($bt['bulkErrOp']);
    }
    if (function_exists('clearSelectCache')) {
      clearSelectCache('product');
    }
    flash('success', sprintf($bt['bulkDone'], $affected));
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    flash('error', $bt['bulkErrPrefix'] . $e->getMessage());
  }
  header('Location: product.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
  csrf_check_post();
  $pid = (int) ($_POST['edit_id'] ?? 0);
  $name = trim($_POST['name_product'] ?? '');
  if ($pid && $name !== '') {
    $isCustom = !empty($_POST['is_custom_volume']) ? 1 : 0;
    $minVolStr = $parseDecimalVol($_POST['min_volume'] ?? '0');
    $maxVolStr = $parseDecimalVol($_POST['max_volume'] ?? '0');
    if ($isCustom) {
      if ((float) $minVolStr <= 0 || (float) $maxVolStr < (float) $minVolStr) {
        flash('error', $panelLang === 'fa' ? 'در حالت حجم دلخواه، حداقل و حداکثر حجم را به درستی وارد کنید (حداکثر >= حداقل > 0).' : 'In custom-volume mode, enter valid min and max volumes (max >= min > 0).');
        header('Location: product.php');
        exit;
      }
      $volStr = $minVolStr;
    } else {
      $volStr = $parseDecimalVol($_POST['volume_product'] ?? '0');
    }
    try {
      $pdo->beginTransaction();
      db_query(
        $pdo,
        "UPDATE product SET name_product=?,price_product=?,Volume_constraint=?,Service_time=?,Location=?,agent=?,note=?,category=?,limit_ip=?,is_custom_volume=?,min_volume=?,max_volume=? WHERE id=?",
        [$name, (int) ($_POST['price_product'] ?? 0), $volStr, (int) ($_POST['time_product'] ?? 0), $_POST['namepanel'] ?? '', $_POST['agent_product'] ?? '', $_POST['note_product'] ?? '', $_POST['category_product'] ?? '', max(0, (int) ($_POST['limit_ip'] ?? 0)), $isCustom, $minVolStr, $maxVolStr, $pid]
      );
      if (isset($_POST['position'])) {
        move_display_order($pdo, 'product', $pid, (int) $_POST['position']);
      }
      $pdo->commit();
      flash('success', $textbotlang['panel']['productEdited']);
    } catch (Exception $e) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      flash('error', $textbotlang['panel']['productErrorPrefix'] . $e->getMessage());
    }
  }
  header('Location: product.php');
  exit;
}

if (isset($_GET['delete'])) {
  csrf_check_get();
  db_query($pdo, "DELETE FROM product WHERE id = ?", [(int) $_GET['delete']]);
  flash('success', $textbotlang['panel']['productDeleted']);
  header('Location: product.php');
  exit;
}

$panels = [];
$categories = [];
try {
  $panels = db_fetchAll($pdo, "SELECT * FROM marzban_panel ORDER BY display_order, id");
  $categories = db_fetchAll($pdo, "SELECT * FROM category ORDER BY display_order, id");
} catch (Exception $e) {
}
$products = db_fetchAll($pdo, "SELECT * FROM product ORDER BY display_order, id");

$pageTitle = $textbotlang['panel']['productsTitle'];
$pageLede = $textbotlang['panel']['productsSubtitle'];
$activeNav = 'product';
include __DIR__ . '/inc/layout_head.php';
?>

<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:18px" class="fade-up">
  <div style="font-size:.85rem;color:var(--mute)"><?= count($products) ?> <?= $textbotlang['panel']['productsHeading'] ?></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if (!empty($products)): ?>
      <button type="button" class="btn btn-ghost" id="bulkToggleBtn"><?= icon('edit', 14) ?> <?= $panelLang === 'fa' ? 'ویرایش دسته‌جمعی پلن‌ها' : 'Bulk Edit Plans' ?></button>
    <?php endif; ?>
    <button class="btn btn-primary" onclick="openModal('addModal')"><?= icon('plus', 14) ?> <?= $textbotlang['panel']['productAddProductBtn'] ?></button>
  </div>
</div>

<form method="POST" id="bulkForm" class="card fade-up" style="margin-bottom:14px;display:none"
  data-confirm-apply="<?= htmlspecialchars($textbotlang['panel']['bulkConfirmApply']) ?>"
  data-confirm-delete="<?= htmlspecialchars($textbotlang['panel']['bulkConfirmDelete']) ?>"
  data-confirm-migrate="<?= $panelLang === 'fa' ? 'همه پلن‌های پنل مبدأ به پنل مقصد منتقل شوند؟' : 'Migrate all plans from source panel to destination panel?' ?>">
  <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
  <input type="hidden" name="action" value="bulk">
  <div class="card-body" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <div style="display:flex;align-items:center;gap:8px;align-self:center;min-width:150px">
      <b><span id="selCount">0</span> <?= $textbotlang['panel']['bulkSelectedSuffix'] ?></b>
      <button type="button" class="btn btn-ghost btn-sm" id="bulkSelectVisible"><?= $panelLang === 'fa' ? 'انتخاب همه' : 'Select All' ?></button>
    </div>
    <div class="field" style="margin:0">
      <label><?= $textbotlang['panel']['bulkActionLabel'] ?></label>
      <select name="op" id="bulkOp" class="select" style="min-width:255px">
        <optgroup label="<?= $panelLang === 'fa' ? '💰 تغییر قیمت گروهی' : '💰 Bulk Price Change' ?>">
          <option value="price_percent"><?= $panelLang === 'fa' ? 'افزایش / کاهش درصدی قیمت (٪)' : 'Price % Increase / Decrease' ?></option>
          <option value="price_delta"><?= $panelLang === 'fa' ? 'افزایش / کاهش مبلغ ثابت (تومان)' : 'Price Fixed Delta (Toman)' ?></option>
          <option value="price_set"><?= $panelLang === 'fa' ? 'تنظیم قیمت ثابت (تومان)' : 'Set Fixed Price (Toman)' ?></option>
        </optgroup>
        <optgroup label="<?= $panelLang === 'fa' ? '🖥 انتقال و کپی پنل' : '🖥 Panel Migration & Cloning' ?>">
          <option value="location"><?= $panelLang === 'fa' ? 'انتقال پلن‌های انتخاب‌شده به پنل جدید' : 'Move Selected Plans to Panel' ?></option>
          <option value="migrate_panel"><?= $panelLang === 'fa' ? 'انتقال همه پلن‌های یک پنل به پنل جدید' : 'Migrate All Plans from Panel' ?></option>
          <option value="clone_to_panel"><?= $panelLang === 'fa' ? 'کپی پلن‌های انتخاب‌شده به پنل جدید' : 'Clone Selected Plans to Panel' ?></option>
        </optgroup>
        <optgroup label="<?= $panelLang === 'fa' ? '⚙️ سایر ویرایش‌های گروهی' : '⚙️ Other Bulk Edits' ?>">
          <option value="category"><?= $textbotlang['panel']['bulkOpCategory'] ?></option>
          <option value="volume_set"><?= $panelLang === 'fa' ? 'تنظیم حجم گروهی (GB)' : 'Set Bulk Volume (GB)' ?></option>
          <option value="time_set"><?= $panelLang === 'fa' ? 'تنظیم مدت زمان گروهی (روز)' : 'Set Bulk Duration (Days)' ?></option>
          <option value="agent"><?= $textbotlang['panel']['bulkOpAgent'] ?></option>
          <option value="status"><?= $textbotlang['panel']['bulkOpStatus'] ?></option>
          <option value="delete"><?= $textbotlang['panel']['bulkOpDelete'] ?></option>
        </optgroup>
      </select>
    </div>

    <div class="field bulk-val" data-op="price_percent" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'درصد تغییر (+ افزایش / - کاهش)' : 'Percent Change (+ / -)' ?></label>
      <input type="number" step="any" name="value" class="input" style="max-width:170px" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 15 یا -10' : 'e.g. 15 or -10' ?>" disabled>
    </div>
    <div class="field bulk-val" data-op="price_delta" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'مبلغ تغییر (+ افزایش / - کاهش)' : 'Delta Amount (+ / -)' ?></label>
      <input type="number" step="1" name="value" class="input" style="max-width:190px" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 10000 یا -5000' : 'e.g. 10000 or -5000' ?>" disabled>
    </div>
    <div class="field bulk-val" data-op="price_set" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'قیمت جدید (تومان)' : 'New Price (Toman)' ?></label>
      <input type="number" step="1" min="0" name="value" class="input" style="max-width:180px" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 75000' : 'e.g. 75000' ?>" disabled>
    </div>
    <div class="field bulk-val bulk-round-wrap" data-op="price_percent price_delta" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'گرد کردن قیمت' : 'Round Price' ?></label>
      <select name="round_step" id="bulkRound" class="select" style="min-width:140px" disabled>
        <option value="0"><?= $panelLang === 'fa' ? 'بدون گرد کردن' : 'No Rounding' ?></option>
        <option value="1000"><?= $panelLang === 'fa' ? 'رند ۱,۰۰۰ تومانی' : 'Nearest 1,000 Toman' ?></option>
        <option value="5000"><?= $panelLang === 'fa' ? 'رند ۵,۰۰۰ تومانی' : 'Nearest 5,000 Toman' ?></option>
        <option value="10000"><?= $panelLang === 'fa' ? 'رند ۱۰,۰۰۰ تومانی' : 'Nearest 10,000 Toman' ?></option>
      </select>
    </div>

    <div class="field bulk-val" data-op="migrate_panel" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'پنل مبدأ (فعلی)' : 'Source Panel (Current)' ?></label>
      <select name="source_panel" id="bulkSrcPanel" class="select" disabled>
        <option value=""><?= $panelLang === 'fa' ? 'انتخاب پنل مبدأ...' : 'Select source panel...' ?></option>
        <?php
          $panelPool = array_values(array_unique(array_filter(array_merge(
            array_map(fn($pl) => (string) ($pl['name_panel'] ?? ''), $panels),
            array_map(fn($pr) => (string) ($pr['Location'] ?? ''), $products)
          ))));
          foreach ($panelPool as $pName):
        ?>
          <option value="<?= htmlspecialchars($pName) ?>"><?= htmlspecialchars($pName === '/all' ? $textbotlang['panel']['bulkAllPanels'] : $pName) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field bulk-val" data-op="location migrate_panel clone_to_panel" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'پنل مقصد (جدید)' : 'Destination Panel (New)' ?></label>
      <select name="value" id="bulkDstPanel" class="select" disabled>
        <option value="/all"><?= $textbotlang['panel']['bulkAllPanels'] ?></option>
        <?php foreach ($panels as $pl): ?>
          <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>"><?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field bulk-val" data-op="clone_to_panel" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'پسوند نام کپی (اختیاری)' : 'Clone Name Suffix (optional)' ?></label>
      <input type="text" name="clone_suffix" class="input" style="max-width:170px" placeholder="<?= $panelLang === 'fa' ? 'مثلاً VIP' : 'e.g. VIP' ?>" disabled>
    </div>

    <div class="field bulk-val" data-op="category" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'دسته‌بندی جدید' : 'New Category' ?></label>
      <select name="value" class="select" disabled>
        <option value=""><?= $textbotlang['panel']['bulkNoCategory'] ?></option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= htmlspecialchars($cat['remark'] ?? '') ?>"><?= htmlspecialchars($cat['remark'] ?? '') ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field bulk-val" data-op="volume_set" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'حجم جدید (GB — صفر = نامحدود)' : 'New Volume (GB — 0 = unlimited)' ?></label>
      <input type="number" step="any" min="0" name="value" class="input" style="max-width:170px" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 50 یا 0' : 'e.g. 50 or 0' ?>" disabled>
    </div>
    <div class="field bulk-val" data-op="time_set" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'مدت جدید (روز)' : 'New Duration (Days)' ?></label>
      <input type="number" step="1" min="0" name="value" class="input" style="max-width:150px" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 30' : 'e.g. 30' ?>" disabled>
    </div>
    <div class="field bulk-val" data-op="agent" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'نوع کاربر' : 'User Type' ?></label>
      <select name="value" class="select" disabled>
        <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
        <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
        <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
      </select>
    </div>
    <div class="field bulk-val" data-op="status" style="margin:0;display:none">
      <label><?= $panelLang === 'fa' ? 'وضعیت جدید' : 'New Status' ?></label>
      <select name="value" class="select" disabled>
        <option value="active"><?= $textbotlang['panel']['bulkStatusActive'] ?></option>
        <option value="disable"><?= $textbotlang['panel']['bulkStatusDisable'] ?></option>
      </select>
    </div>

    <button class="btn btn-primary btn-sm" type="submit"><?= $textbotlang['panel']['bulkApplyBtn'] ?></button>
    <button class="btn btn-sm" type="button" id="bulkClear"><?= $textbotlang['panel']['bulkClearBtn'] ?></button>
  </div>
  <div class="card-body" id="bulkHint" style="padding-top:0;font-size:.82rem;color:var(--mute)"
    data-price_percent="<?= $panelLang === 'fa' ? 'عدد مثبت برای افزایش و منفی برای کاهش وارد کنید (مثلاً 20 برای +20% یا -15 برای -15%).' : 'Enter positive number to increase or negative to decrease (e.g. 20 for +20% or -15 for -15%).' ?>"
    data-price_delta="<?= $panelLang === 'fa' ? 'مبلغ ثابت به تومان وارد کنید (مثلاً 10000 برای افزایش یا -5000 برای کاهش؛ قیمت زیر صفر نمی‌رود).' : 'Enter fixed amount in Toman (e.g. 10000 or -5000; price never drops below 0).' ?>"
    data-price_set="<?= $panelLang === 'fa' ? 'قیمت همه پلن‌های انتخاب‌شده روی این مبلغ ثابت تنظیم می‌شود.' : 'All selected plans will be set to this fixed price.' ?>"
    data-location="<?= $panelLang === 'fa' ? 'پنل همه پلن‌های تیک‌خورده به پنل مقصد تغییر می‌کند.' : 'All checked plans will be moved to the destination panel.' ?>"
    data-migrate_panel="<?= $panelLang === 'fa' ? 'بدون نیاز به تیک زدن، تمام پلن‌های پنل مبدأ به‌صورت یکجا به پنل مقصد منتقل می‌شوند.' : 'Without checking rows, all plans from the source panel move to the destination panel.' ?>"
    data-clone_to_panel="<?= $panelLang === 'fa' ? 'از پلن‌های انتخاب‌شده کپی جدید با کد محصول مستقل روی پنل مقصد ساخته می‌شود.' : 'Selected plans will be cloned with new product codes onto the destination panel.' ?>"
    data-volume_set="<?= $panelLang === 'fa' ? 'حجم ثابت پلن‌های انتخاب‌شده تغییر می‌کند (0 به معنی نامحدود).' : 'Fixed volume of selected plans will change (0 = unlimited).' ?>"
    data-time_set="<?= $panelLang === 'fa' ? 'مدت زمان پلن‌های انتخاب‌شده برحسب روز تغییر می‌کند.' : 'Service duration (days) of selected plans will change.' ?>"
    data-delete="<?= htmlspecialchars($textbotlang['panel']['bulkHintDelete']) ?>"></div>
  <div class="card-body" id="bulkPreview" style="padding-top:0;font-size:.82rem;color:var(--accent);display:none"></div>
</form>

<div class="card fade-up d1">
  <?php if (empty($products)): ?>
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
      <p><?= $textbotlang['panel']['productColName'] ?></p>
      <button class="btn btn-primary" style="margin-top:14px" onclick="openModal('addModal')"><?= icon('plus', 14) ?>
        <?= $textbotlang['panel']['productColVolume'] ?></button>
    </div>
  <?php else: ?>
    <div class="toolbar">
      <div class="toolbar-title"><?= $textbotlang['panel']['productColTime'] ?> <small>(<?= count($products) ?>)</small></div>
      <div class="search-box" style="min-width:220px">
        <?= icon('search', 14) ?>
        <input type="text" placeholder="<?= htmlspecialchars($textbotlang['panel']['productSearchPlaceholder']) ?>" data-filter="prodTbl">
        <button type="button" class="search-clear">✕</button>
      </div>
    </div>
    <?php
      $usedLocs = array_values(array_unique(array_map(fn($x) => (string) ($x['Location'] ?? ''), $products)));
      $usedCats = array_values(array_unique(array_map(fn($x) => (string) ($x['category'] ?? ''), $products)));
      sort($usedLocs);
      sort($usedCats);
    ?>
    <div id="prodFilters" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;padding:0 16px 12px">
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterPanel'] ?></label>
        <select class="select" data-pf="loc">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <?php foreach ($usedLocs as $loc): ?>
            <option value="<?= htmlspecialchars($loc === '' ? '__none' : $loc) ?>"><?= htmlspecialchars($loc === '/all' ? $textbotlang['panel']['bulkAllPanels'] : ($loc === '' ? '—' : $loc)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterCategory'] ?></label>
        <select class="select" data-pf="cat">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <?php foreach ($usedCats as $cat): ?>
            <option value="<?= htmlspecialchars($cat === '' ? '__none' : $cat) ?>"><?= htmlspecialchars($cat === '' ? $textbotlang['panel']['bulkNoCategory'] : $cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterAgent'] ?></label>
        <select class="select" data-pf="agent">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
          <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
          <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
        </select>
      </div>
      <div class="field" style="margin:0">
        <label><?= $textbotlang['panel']['filterStatus'] ?></label>
        <select class="select" data-pf="status">
          <option value=""><?= $textbotlang['panel']['filterAll'] ?></option>
          <option value="active"><?= $textbotlang['panel']['bulkStatusActive'] ?></option>
          <option value="disable"><?= $textbotlang['panel']['bulkStatusDisable'] ?></option>
        </select>
      </div>
      <button type="button" class="btn btn-sm" id="pfReset"><?= $textbotlang['panel']['filterReset'] ?></button>
      <span id="pfCount" class="cf" style="align-self:center" data-label="<?= htmlspecialchars($textbotlang['panel']['filterShown']) ?>" data-total="<?= count($products) ?>"></span>
    </div>
    <style>.pf-hide{display:none !important}</style>
    <div class="tbl-wrap">
      <table id="prodTbl" class="tbl-xl">
        <thead>
          <tr>
            <th><input type="checkbox" id="selAll" title="<?= htmlspecialchars($textbotlang['panel']['bulkSelectAll']) ?>"></th>
            <th>#</th>
            <th><?= $textbotlang['panel']['productColPrice'] ?></th>
            <th><?= $textbotlang['panel']['productColActions'] ?></th>
            <th><?= $textbotlang['panel']['productNoProductFound'] ?></th>
            <th><?= $textbotlang['panel']['productNoProductYet'] ?></th>
            <th><?= $textbotlang['panel']['productAddProductTitle'] ?></th>
            <th><?= $textbotlang['panel']['productEditProductTitle'] ?></th>
            <th><?= $textbotlang['panel']['productFieldProductName'] ?></th>
            <th><?= $textbotlang['panel']['productFieldVolumeGb'] ?></th>
          </tr>
        </thead>
        <tbody>
          <?php $i = 1;
          foreach ($products as $p): ?>
            <tr data-loc="<?= htmlspecialchars((string) (($p['Location'] ?? '') !== '' ? $p['Location'] : '__none')) ?>" data-cat="<?= htmlspecialchars((string) (($p['category'] ?? '') !== '' ? $p['category'] : '__none')) ?>" data-agent="<?= htmlspecialchars((string) ($p['agent'] ?? '')) ?>" data-status="<?= (($p['status_product'] ?? 'active') === 'disable') ? 'disable' : 'active' ?>" data-price="<?= (int) ($p['price_product'] ?? 0) ?>" data-name="<?= htmlspecialchars((string) ($p['name_product'] ?? ''), ENT_QUOTES) ?>">
              <td><input type="checkbox" class="selRow" value="<?= (int) $p['id'] ?>"></td>
              <td class="cf"><?= $i++ ?></td>
              <td class="cs"><?= htmlspecialchars($p['name_product'] ?? '') ?></td>
              <td class="cn cs"><?= number_format((int) ($p['price_product'] ?? 0)) ?> <span class="cf"><?= $textbotlang['panel']['productFieldServiceDays'] ?><?= !empty($p['is_custom_volume']) ? ' / GB' : '' ?></span></td>
              <td class="cn">
                <?php if (!empty($p['is_custom_volume'])):
                  $minV = rtrim(rtrim(number_format((float) ($p['min_volume'] ?? 0), 4, '.', ''), '0'), '.') ?: '0';
                  $maxV = rtrim(rtrim(number_format((float) ($p['max_volume'] ?? 0), 4, '.', ''), '0'), '.') ?: '0';
                ?>
                  <span class="tag tag-warn"><?= $panelLang === 'fa' ? 'دلخواه:' : 'Custom:' ?> <?= htmlspecialchars($minV) ?>–<?= htmlspecialchars($maxV) ?> GB</span>
                <?php else:
                  $vf = (float) ($p['Volume_constraint'] ?? 0);
                  if ($vf <= 0): ?>
                    <span class="cf"><?= $panelLang === 'fa' ? 'نامحدود' : 'Unlimited' ?></span>
                  <?php elseif ($vf < 1): ?>
                    <?= round($vf * 1024, 2) ?> <span class="cf">MB (<?= rtrim(rtrim(number_format($vf, 4, '.', ''), '0'), '.') ?> GB)</span>
                  <?php else: ?>
                    <?= rtrim(rtrim(number_format($vf, 4, '.', ''), '0'), '.') ?> <span class="cf">GB</span>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
              <td class="cn"><?= htmlspecialchars($p['Service_time'] ?? '—') ?> <span class="cf"><?= $textbotlang['panel']['productFieldPriceToman'] ?></span></td>
              <td class="cf"><?= htmlspecialchars(trunc($p['Location'] ?? '—', 16)) ?></td>
              <td><?php if (!empty($p['category'])): ?><span
                    class="tag tag-info"><?= htmlspecialchars($p['category']) ?></span><?php else: ?><span
                    class="cf">—</span><?php endif; ?></td>
              <td class="cm" style="font-size:.72rem"><?= htmlspecialchars($p['code_product'] ?? '') ?></td>
              <td>
                <div style="display:flex;gap:5px">
                  <button class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productEditBtn']) ?>"
                    onclick="openEditModal(<?= htmlspecialchars(json_encode($p + ['position' => $i - 1]), ENT_QUOTES) ?>)">
                    <?= icon('edit', 13) ?>
                  </button>
                  <a href="product.php?delete=<?= (int) $p['id'] ?>&_csrf=<?= csrf_token() ?>"
                    class="btn btn-no btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productDeleteBtn']) ?>"
                    data-confirm="<?= htmlspecialchars(sprintf($textbotlang['panel']['productConfirmDeleteProduct'], $p['name_product'])) ?>">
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
      <h3><?= $textbotlang['panel']['productFieldProductType'] ?></h3>
      <button class="modal-x" onclick="closeModal('addModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="add">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['productFieldDescription'] ?></label>
            <input type="text" name="name_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productNameExample']) ?>" required>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productSaveBtn'] ?> <span id="add_price_hint" class="cf" style="display:none">(<?= $panelLang === 'fa' ? 'به ازای هر 1 GB' : 'per 1 GB' ?>)</span></label>
            <input type="number" name="price_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productZeroValue']) ?>" min="0">
          </div>
          <div class="field" id="add_fixed_vol_wrap">
            <label><?= $textbotlang['panel']['productVolumeGbSuffix'] ?> <span class="cf">(<?= $panelLang === 'fa' ? 'مثلاً 0.125 = 128 MB' : 'e.g. 0.125 = 128 MB' ?>)</span></label>
            <input type="number" step="any" name="volume_product" id="add_volume" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 0.125 یا 50' : 'e.g. 0.125 or 50' ?>" min="0">
          </div>
          <div class="field full">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
              <input type="checkbox" name="is_custom_volume" id="add_is_custom" value="1" onchange="toggleCustomVolFields('add', this.checked)">
              <span><?= $panelLang === 'fa' ? 'محصول حجم دلخواه (کاربر بین حداقل تا حداکثر دلخواه انتخاب می‌کند و قیمت بالا به ازای هر گیگ محاسبه می‌شود)' : 'Custom-volume product (user chooses between min and max GB; price above is per GB)' ?></span>
            </label>
          </div>
          <div class="field" id="add_min_vol_wrap" style="display:none">
            <label><?= $panelLang === 'fa' ? 'حداقل حجم مجاز (GB)' : 'Minimum Allowed Volume (GB)' ?></label>
            <input type="number" step="any" min="0.001" name="min_volume" id="add_min_volume" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 60' : 'e.g. 60' ?>">
          </div>
          <div class="field" id="add_max_vol_wrap" style="display:none">
            <label><?= $panelLang === 'fa' ? 'حداکثر حجم مجاز (GB)' : 'Maximum Allowed Volume (GB)' ?></label>
            <input type="number" step="any" min="0.001" name="max_volume" id="add_max_volume" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 500' : 'e.g. 500' ?>">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productCancelBtn'] ?></label>
            <input type="number" name="time_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productThirtyValue']) ?>" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldLocation'] ?></label>
            <select name="category_product" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= htmlspecialchars($cat['remark'] ?? '') ?>">
                  <?= htmlspecialchars($cat['remark'] ?? '') ?>
                 </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldCategory'] ?></label>
            <select name="namepanel" class="select">
              <option value=""><?= $textbotlang['panel']['productFieldNote'] ?></option>
              <?php foreach ($panels as $pl): ?>
                <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>">
                  <?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>
                </option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productColId'] ?></label>
            <select name="agent_product" class="select">
              <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
              <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
              <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productLimitIp'] ?></label>
            <input type="number" min="0" name="limit_ip" class="input" value="0">
          </div>
          <div class="field full">
            <label><?= $textbotlang['panel']['productColDescription'] ?></label>
            <input type="text" name="note_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productDescriptionOptional']) ?>">
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('plus', 13) ?> <?= $textbotlang['panel']['productColNote'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('addModal')"><?= $textbotlang['panel']['productColCreatedAt'] ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal-veil" id="editModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['productDetailTitle'] ?></h3>
      <button class="modal-x" onclick="closeModal('editModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="edit">
        <input type="hidden" name="edit_id" id="edit_id">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['productDetailName'] ?></label>
            <input type="text" name="name_product" id="edit_name" class="input" required>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailVolume'] ?> <span id="edit_price_hint" class="cf" style="display:none">(<?= $panelLang === 'fa' ? 'به ازای هر 1 GB' : 'per 1 GB' ?>)</span></label>
            <input type="number" name="price_product" id="edit_price" class="input" min="0">
          </div>
          <div class="field" id="edit_fixed_vol_wrap">
            <label><?= $textbotlang['panel']['productVolumeGbSuffix'] ?> <span class="cf">(<?= $panelLang === 'fa' ? 'مثلاً 0.125 = 128 MB' : 'e.g. 0.125 = 128 MB' ?>)</span></label>
            <input type="number" step="any" name="volume_product" id="edit_volume" class="input" min="0">
          </div>
          <div class="field full">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
              <input type="checkbox" name="is_custom_volume" id="edit_is_custom" value="1" onchange="toggleCustomVolFields('edit', this.checked)">
              <span><?= $panelLang === 'fa' ? 'محصول حجم دلخواه (کاربر بین حداقل تا حداکثر دلخواه انتخاب می‌کند و قیمت بالا به ازای هر گیگ محاسبه می‌شود)' : 'Custom-volume product (user chooses between min and max GB; price above is per GB)' ?></span>
            </label>
          </div>
          <div class="field" id="edit_min_vol_wrap" style="display:none">
            <label><?= $panelLang === 'fa' ? 'حداقل حجم مجاز (GB)' : 'Minimum Allowed Volume (GB)' ?></label>
            <input type="number" step="any" min="0.001" name="min_volume" id="edit_min_volume" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 60' : 'e.g. 60' ?>">
          </div>
          <div class="field" id="edit_max_vol_wrap" style="display:none">
            <label><?= $panelLang === 'fa' ? 'حداکثر حجم مجاز (GB)' : 'Maximum Allowed Volume (GB)' ?></label>
            <input type="number" step="any" min="0.001" name="max_volume" id="edit_max_volume" class="input" placeholder="<?= $panelLang === 'fa' ? 'مثلاً 500' : 'e.g. 500' ?>">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailTime'] ?></label>
            <input type="number" name="time_product" id="edit_time" class="input" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldPosition'] ?></label>
            <input type="number" name="position" id="edit_position" class="input" min="1" max="<?= count($products) ?>" required>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailPrice'] ?></label>
            <select name="category_product" id="edit_cat" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= htmlspecialchars($cat['remark'] ?? '') ?>">
                  <?= htmlspecialchars($cat['remark'] ?? '') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailType'] ?></label>
            <select name="namepanel" id="edit_panel" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($panels as $pl): ?>
                <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>">
                  <?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>
                </option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailCategory'] ?></label>
            <select name="agent_product" id="edit_agent" class="select">
              <option value="f"><?= $textbotlang['panel']['productDetailDescription'] ?></option>
              <option value="n"><?= $textbotlang['panel']['productDetailNote'] ?></option>
              <option value="n2"><?= $textbotlang['panel']['productCloseBtn'] ?></option>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productLimitIp'] ?></label>
            <input type="number" min="0" name="limit_ip" id="edit_limit_ip" class="input" value="0">
          </div>
          <div class="field full">
            <label><?= $textbotlang['panel']['productUnlimitedLabel'] ?></label>
            <input type="text" name="note_product" id="edit_note" class="input">
          </div>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= $textbotlang['panel']['productDayUnit'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('editModal')"><?= $textbotlang['panel']['productTomanUnit'] ?></button>
      </div>
    </form>
  </div>
</div>

<script src="js/product.js?v=<?= filemtime(__DIR__ . '/js/product.js') ?>"></script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>