<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_once __DIR__ . '/../shop/i18n.php';
require_once __DIR__ . '/../shop/menu_styles.php';
require_auth();

$allowedStyles = ['', 'primary', 'success', 'danger'];

// Save JSON API handler
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $payload = json_decode((string) file_get_contents('php://input'), true);
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($payload['_csrf'] ?? ''));
    if (!csrf_check_value($csrf) || !is_array($payload)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF or payload']);
        exit;
    }

    $action = (string) ($payload['action'] ?? 'save');

    if ($action === 'reset_main') {
        config_set('setting', 'keyboardmain', json_encode(['keyboard' => menuDefaultMainKeyboard()]));
        $styles = menuStylesLoad();
        unset($styles['main']);
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'reset_section') {
        $sec = (string) ($payload['section'] ?? '');
        if (in_array($sec, ['shop', 'wallet', 'payment'], true)) {
            $styles = menuStylesLoad();
            unset($styles[$sec]);
            menuStylesSave($styles);
            echo json_encode(['ok' => true]);
            exit;
        }
    }

    if ($action === 'save_main') {
        $rows = $payload['rows'] ?? null;
        $labels = is_array($payload['labels'] ?? null) ? $payload['labels'] : [];
        if (!is_array($rows) || empty($rows)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'At least one row is required']);
            exit;
        }
        $cleanRows = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cleanRow = [];
            foreach ($row as $btn) {
                if (!is_array($btn) || empty($btn['text']) || !is_string($btn['text'])) {
                    continue;
                }
                $entry = ['text' => trim($btn['text'])];
                $st = menuStyleNormalize($btn['style'] ?? '');
                if ($st !== '') {
                    $entry['style'] = $st;
                }
                $cleanRow[] = $entry;
            }
            if (!empty($cleanRow)) {
                $cleanRows[] = $cleanRow;
            }
        }
        if (empty($cleanRows)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Keyboard cannot be empty']);
            exit;
        }
        config_set('setting', 'keyboardmain', json_encode(['keyboard' => $cleanRows], JSON_UNESCAPED_UNICODE));

        $styles = menuStylesLoad();
        $styles['main'] = [];
        foreach ($labels as $k => $v) {
            if (is_string($k) && is_string($v) && trim($v) !== '') {
                $styles['main'][$k] = ['label' => trim($v)];
            }
        }
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    if ($action === 'save_section') {
        $sec = (string) ($payload['section'] ?? '');
        $items = $payload['items'] ?? null;
        if (!in_array($sec, ['shop', 'wallet', 'payment'], true) || !is_array($items)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Invalid section']);
            exit;
        }
        $styles = menuStylesLoad();
        $styles[$sec] = [];
        foreach ($items as $k => $item) {
            if (!is_string($k) || !is_array($item)) {
                continue;
            }
            $styles[$sec][$k] = [
                'label' => trim((string) ($item['label'] ?? '')),
                'style' => menuStyleNormalize($item['style'] ?? ''),
            ];
        }
        menuStylesSave($styles);
        echo json_encode(['ok' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    exit;
}

// Prepare live data synced 100% with bot lang & config
$botLang = languagechange(null, $panelLang);
$fakeUser = ['lang' => $panelLang];
$allStyles = menuStylesLoad();

$mainCatalog = [
    'text_shop' => shopT('btn_shop', $fakeUser),
    'text_shop_orders' => shopT('btn_orders', $fakeUser),
    'text_sell' => customEmojiLabelText($botLang['textbot']['sell'] ?? '🔐 خرید اشتراک'),
    'text_extend' => customEmojiLabelText($botLang['textbot']['extend'] ?? '♻️ تمدید سرویس'),
    'text_usertest' => customEmojiLabelText($botLang['textbot']['userTest'] ?? '🔑 اکانت تست'),
    'text_wheel_luck' => customEmojiLabelText($botLang['textbot']['wheelLuck'] ?? '🎲 گردونه شانس'),
    'text_Purchased_services' => customEmojiLabelText($botLang['textbot']['purchasedServices'] ?? '🛍 سرویس‌های من'),
    'accountwallet' => customEmojiLabelText($botLang['textbot']['accountWallet'] ?? '🏦 کیف پول + شارژ'),
    'text_affiliates' => customEmojiLabelText($botLang['textbot']['affiliates'] ?? '👥 زیرمجموعه‌گیری'),
    'text_Tariff_list' => customEmojiLabelText($botLang['textbot']['tariffList'] ?? '💵 تعرفه اشتراک‌ها'),
    'text_support' => customEmojiLabelText($botLang['textbot']['support'] ?? '☎️ پشتیبانی'),
    'text_help' => customEmojiLabelText($botLang['textbot']['help'] ?? '📚 آموزش'),
    'text_agentpanel' => customEmojiLabelText($botLang['textbot']['agentPanel'] ?? '🧑‍💼 پنل نمایندگی'),
    'text_requestagent' => customEmojiLabelText($botLang['textbot']['requestAgent'] ?? '📝 درخواست نمایندگی'),
];

$mainLabels = [];
foreach ($mainCatalog as $k => $def) {
    $mainLabels[$k] = !empty($allStyles['main'][$k]['label']) ? (string) $allStyles['main'][$k]['label'] : $def;
}

$kbRaw = json_decode((string) (config_get('setting', 'keyboardmain') ?? ''), true);
$mainRows = (is_array($kbRaw) && !empty($kbRaw['keyboard']) && is_array($kbRaw['keyboard']))
    ? $kbRaw['keyboard']
    : menuDefaultMainKeyboard();

// Sub-menus configuration
$subMenus = [
    'shop' => [
        'title' => $panelLang === 'fa' ? '🛒 منوی فروشگاه محصولات' : '🛒 Digital Shop Menu',
        'items' => [
            'btn_shop' => ['default' => shopT('btn_shop', $fakeUser), 'defaultStyle' => 'primary'],
            'btn_orders' => ['default' => shopT('btn_orders', $fakeUser), 'defaultStyle' => ''],
            'btn_recover' => ['default' => shopT('btn_recover', $fakeUser), 'defaultStyle' => ''],
            'btn_apikey' => ['default' => shopT('btn_apikey', $fakeUser), 'defaultStyle' => ''],
            'btn_buy' => ['default' => shopT('btn_buy', $fakeUser), 'defaultStyle' => 'success'],
            'btn_revoke_key' => ['default' => shopT('btn_revoke_key', $fakeUser), 'defaultStyle' => 'danger'],
            'btn_back' => ['default' => shopT('btn_back', $fakeUser), 'defaultStyle' => ''],
        ],
    ],
    'wallet' => [
        'title' => $panelLang === 'fa' ? '🏦 منوی کیف پول و حساب' : '🏦 Wallet & Account Menu',
        'items' => [
            'discount' => ['default' => customEmojiLabelText($botLang['textbot']['discount'] ?? '🎁 کد هدیه'), 'defaultStyle' => ''],
            'addBalance' => ['default' => customEmojiLabelText($botLang['textbot']['addBalance'] ?? '💳 شارژ حساب'), 'defaultStyle' => 'success'],
            'changeButton' => ['default' => customEmojiLabelText($botLang['language']['changeButton'] ?? '🌏 تغییر زبان'), 'defaultStyle' => 'primary'],
            'backbtn' => ['default' => customEmojiLabelText($botLang['users']['backbtn'] ?? '🔙 بازگشت'), 'defaultStyle' => ''],
        ],
    ],
    'payment' => [
        'title' => $panelLang === 'fa' ? '💳 منوی درگاه‌های پرداخت' : '💳 Payment Gateways Menu',
        'items' => [
            'tetrapay' => ['default' => $botLang['textbot']['tetrapay'] ?? '💳 درگاه تتراپی (TetraPay)', 'defaultStyle' => 'primary'],
            'zarinPal' => ['default' => customEmojiLabelText($botLang['textbot']['zarinPal'] ?? '💳 زرین‌پال'), 'defaultStyle' => ''],
            'variza' => ['default' => customEmojiLabelText($botLang['textbot']['variza'] ?? '💳 واریزا'), 'defaultStyle' => ''],
            'starTelegram' => ['default' => customEmojiLabelText($botLang['textbot']['starTelegram'] ?? '⭐ Telegram Stars'), 'defaultStyle' => 'success'],
        ],
    ],
];

$subMenusData = [];
foreach ($subMenus as $sec => $meta) {
    $subMenusData[$sec] = [];
    foreach ($meta['items'] as $k => $info) {
        $cfg = menuBtnConfig($sec, $k, $info['default'], $info['defaultStyle']);
        $subMenusData[$sec][$k] = ['label' => $cfg['text'], 'style' => $cfg['style'], 'default' => $info['default']];
    }
}

$pageTitle = $panelLang === 'fa' ? 'مدیریت دکمه‌ها و رنگ منوها' : 'Menus & Button Colors Editor';
$pageLede = $panelLang === 'fa'
    ? 'روی هر دکمه به صورت جداگانه کلیک کنید تا متن، رنگ و جایگاه آن را در تمام منوهای ربات ویرایش کنید.'
    : 'Click any individual button to customize its label, Telegram color, and position across all bot menus.';
$activeNav = 'keyboard';
include __DIR__ . '/inc/layout_head.php';
?>

<style>
.ke-tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:18px;background:var(--sf);border:1px solid var(--bd);border-radius:12px;padding:6px}
.ke-tab{padding:8px 14px;border-radius:8px;border:0;background:transparent;color:var(--mute);font-size:.82rem;font-weight:600;transition:all .16s}
.ke-tab:hover{color:var(--text);background:var(--sf2)}
.ke-tab.active{background:var(--grad);color:#fff;box-shadow:0 4px 14px var(--acg)}
.ke-grid{display:grid;grid-template-columns:1.2fr .9fr;gap:18px;align-items:start}
@media(max-width:960px){.ke-grid{grid-template-columns:1fr}}
.tg-phone{background:#0B0D12;border:1px solid var(--bd);border-radius:14px;padding:16px}
.tg-row{display:flex;gap:8px;margin-bottom:8px;align-items:center}
.tg-row-ctrl{display:flex;flex-direction:column;gap:3px}
.tg-row-ctrl button{width:24px;height:20px;border:1px solid var(--bd);background:var(--sf2);color:var(--mute);border-radius:5px;font-size:10px;display:grid;place-items:center}
.tg-row-ctrl button:hover{border-color:var(--ac);color:var(--text)}
.tg-btns{display:flex;gap:8px;flex:1}
.tg-btn{flex:1;padding:11px 12px;border-radius:10px;border:1.5px solid #2A2D39;background:#1A1D26;color:#F8FAFC;font-size:.83rem;font-weight:600;text-align:center;cursor:pointer;transition:transform .14s,box-shadow .16s,border-color .16s;user-select:none}
.tg-btn:hover{transform:translateY(-1px);border-color:#4B5166}
.tg-btn.st-primary{background:#1F6FEB;border-color:#388BFD;color:#fff}
.tg-btn.st-success{background:#1F883D;border-color:#2DA44E;color:#fff}
.tg-btn.st-danger{background:#CF222E;border-color:#F85149;color:#fff}
.tg-btn.selected{outline:2px solid #FB375F;outline-offset:2px;box-shadow:0 0 18px rgba(225,29,72,.45)}
.color-pills{display:grid;grid-template-columns:repeat(4,1fr);gap:8px}
.cpill{padding:10px 6px;border-radius:9px;border:1.5px solid var(--bd);background:var(--sf2);color:var(--text2);font-size:.76rem;font-weight:600;display:flex;flex-direction:column;align-items:center;gap:6px;transition:all .15s}
.cpill .sw{width:22px;height:22px;border-radius:50%;border:2px solid rgba(255,255,255,.15)}
.cpill.active{border-color:var(--ac);background:var(--acs);color:#fff}
.pool-chip{display:inline-flex;align-items:center;gap:6px;padding:7px 11px;border-radius:8px;border:1px dashed var(--bds);background:var(--sf2);color:var(--text2);font-size:.78rem;margin:4px}
.pool-chip:hover{border-color:var(--ac);color:#fff}
</style>

<div class="ke-tabs fade-up">
    <button class="ke-tab active" data-tab="main" onclick="switchTab('main')">🏠 منوی اصلی ربات</button>
    <button class="ke-tab" data-tab="shop" onclick="switchTab('shop')">🛒 منوی فروشگاه</button>
    <button class="ke-tab" data-tab="wallet" onclick="switchTab('wallet')">🏦 منوی کیف پول و حساب</button>
    <button class="ke-tab" data-tab="payment" onclick="switchTab('payment')">💳 منوی درگاه‌های پرداخت</button>
</div>

<div id="pane-main" class="ke-grid fade-up">
    <div class="card">
        <div class="card-head">
            <div>
                <div class="card-title">پیش‌نمایش زنده منوی اصلی تلگرام</div>
                <div class="card-subtitle">روی هر دکمه (تک‌به‌تک) کلیک کنید تا متن، رنگ و جایگاهش را تغییر دهید</div>
            </div>
            <div style="display:flex;gap:8px">
                <button class="btn btn-ghost btn-sm" onclick="resetMain()">♻️ پیش‌فرض</button>
                <button class="btn btn-primary btn-sm" onclick="saveMain()">💾 ذخیره تغییرات</button>
            </div>
        </div>
        <div class="card-body">
            <div class="tg-phone" id="mainPreview"></div>
            <div style="margin-top:14px">
                <div style="font-size:.76rem;color:var(--mute);margin-bottom:6px">دکمه‌های مخفی (برای اضافه کردن به منو کلیک کنید):</div>
                <div id="mainPool"></div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <div class="card-title">🎨 ویرایشگر دکمه انتخاب‌شده</div>
        </div>
        <div class="card-body" id="mainInspector">
            <div style="color:var(--dim);font-size:.84rem;padding:20px 0;text-align:center">
                روی یکی از دکمه‌های سمت راست/چپ کلیک کنید تا تنظیماتش باز شود.
            </div>
        </div>
    </div>
</div>

<?php foreach (['shop', 'wallet', 'payment'] as $sec): ?>
<div id="pane-<?= $sec ?>" class="card fade-up" style="display:none">
    <div class="card-head">
        <div>
            <div class="card-title"><?= htmlspecialchars($subMenus[$sec]['title']) ?></div>
            <div class="card-subtitle">ویرایش متن و رنگ تلگرامی تک‌تک دکمه‌های این منو</div>
        </div>
        <div style="display:flex;gap:8px">
            <button class="btn btn-ghost btn-sm" onclick="resetSection('<?= $sec ?>')">♻️ پیش‌فرض</button>
            <button class="btn btn-primary btn-sm" onclick="saveSection('<?= $sec ?>')">💾 ذخیره تغییرات</button>
        </div>
    </div>
    <div class="card-body" id="sec-body-<?= $sec ?>"></div>
</div>
<?php endforeach; ?>

<script>
const CSRF = <?= json_encode(csrf_token()) ?>;
const MAIN_CATALOG = <?= json_encode($mainCatalog, JSON_UNESCAPED_UNICODE) ?>;
let mainRows = <?= json_encode($mainRows, JSON_UNESCAPED_UNICODE) ?>;
let mainLabels = <?= json_encode($mainLabels, JSON_UNESCAPED_UNICODE) ?>;
let subMenus = <?= json_encode($subMenusData, JSON_UNESCAPED_UNICODE) ?>;
let sel = null; // {r, c}

const COLOR_OPTS = [
  { val: '',        label: 'پیش‌فرض', sw: '#2A2D39' },
  { val: 'primary', label: 'آبی',     sw: '#1F6FEB' },
  { val: 'success', label: 'سبز',     sw: '#1F883D' },
  { val: 'danger',  label: 'قرمز',    sw: '#CF222E' },
];

function switchTab(t) {
  document.querySelectorAll('.ke-tab').forEach(b => b.classList.toggle('active', b.dataset.tab === t));
  document.getElementById('pane-main').style.display = (t === 'main') ? '' : 'none';
  ['shop','wallet','payment'].forEach(s => {
    document.getElementById('pane-' + s).style.display = (t === s) ? '' : 'none';
  });
}

function renderMain() {
  const wrap = document.getElementById('mainPreview');
  wrap.innerHTML = '';
  const used = new Set();
  mainRows.forEach((row, r) => {
    const rowEl = document.createElement('div');
    rowEl.className = 'tg-row';

    const ctrl = document.createElement('div');
    ctrl.className = 'tg-row-ctrl';
    ctrl.innerHTML = `<button title="ردیف بالا" onclick="moveRow(${r},-1)">▲</button><button title="ردیف پایین" onclick="moveRow(${r},1)">▼</button>`;
    rowEl.appendChild(ctrl);

    const btns = document.createElement('div');
    btns.className = 'tg-btns';
    row.forEach((btn, c) => {
      used.add(btn.text);
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'tg-btn' + (btn.style ? ' st-' + btn.style : '') + (sel && sel.r === r && sel.c === c ? ' selected' : '');
      b.textContent = mainLabels[btn.text] || MAIN_CATALOG[btn.text] || btn.text;
      b.onclick = () => { sel = { r, c }; renderMain(); renderInspector(); };
      btns.appendChild(b);
    });
    rowEl.appendChild(btns);
    wrap.appendChild(rowEl);
  });

  const pool = document.getElementById('mainPool');
  pool.innerHTML = '';
  Object.keys(MAIN_CATALOG).forEach(k => {
    if (!used.has(k)) {
      const chip = document.createElement('button');
      chip.type = 'button';
      chip.className = 'pool-chip';
      chip.textContent = '+ ' + (mainLabels[k] || MAIN_CATALOG[k]);
      chip.onclick = () => {
        mainRows.push([{ text: k }]);
        sel = { r: mainRows.length - 1, c: 0 };
        renderMain(); renderInspector();
      };
      pool.appendChild(chip);
    }
  });
  if (!pool.children.length) {
    pool.innerHTML = '<span style="font-size:.76rem;color:var(--dim)">همه دکمه‌ها در منو فعال هستند.</span>';
  }
}

function renderInspector() {
  const box = document.getElementById('mainInspector');
  if (!sel || !mainRows[sel.r] || !mainRows[sel.r][sel.c]) {
    box.innerHTML = '<div style="color:var(--dim);font-size:.84rem;padding:20px 0;text-align:center">روی یک دکمه کلیک کنید.</div>';
    return;
  }
  const btn = mainRows[sel.r][sel.c];
  const curLabel = mainLabels[btn.text] || MAIN_CATALOG[btn.text] || btn.text;
  const curStyle = btn.style || '';

  box.innerHTML = `
    <div style="display:flex;flex-direction:column;gap:14px">
      <div class="field">
        <label>شناسه دکمه: <code style="color:var(--ac)">${btn.text}</code></label>
        <input type="text" class="input" id="inspLabel" value="${curLabel.replace(/"/g,'&quot;')}" placeholder="متن دکمه...">
      </div>
      <div class="field">
        <label>رنگ دکمه در تلگرام</label>
        <div class="color-pills">
          ${COLOR_OPTS.map(o => `
            <button type="button" class="cpill ${curStyle === o.val ? 'active' : ''}" onclick="setBtnColor('${o.val}')">
              <span class="sw" style="background:${o.sw}"></span>
              <span>${o.label}</span>
            </button>
          `).join('')}
        </div>
      </div>
      <div class="field">
        <label>چیدمان این دکمه</label>
        <div style="display:flex;flex-wrap:wrap;gap:6px">
          <button type="button" class="btn btn-ghost btn-sm" onclick="moveBtnHorizontal(-1)">➡️ جابجایی</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="splitToNewRow()">⤵️ انتقال به ردیف جدا</button>
          <button type="button" class="btn btn-ghost btn-sm" onclick="mergeWithPrevRow()">⤴️ ادغام با ردیف بالا</button>
          <button type="button" class="btn btn-no btn-sm" onclick="removeSelectedBtn()">🗑 حذف از منو</button>
        </div>
      </div>
    </div>
  `;
  document.getElementById('inspLabel').addEventListener('input', (e) => {
    mainLabels[btn.text] = e.target.value;
    renderMain();
  });
}

function setBtnColor(val) {
  if (!sel) return;
  if (val) mainRows[sel.r][sel.c].style = val;
  else delete mainRows[sel.r][sel.c].style;
  renderMain(); renderInspector();
}

function moveRow(r, dir) {
  const nr = r + dir;
  if (nr < 0 || nr >= mainRows.length) return;
  const tmp = mainRows[r]; mainRows[r] = mainRows[nr]; mainRows[nr] = tmp;
  if (sel && sel.r === r) sel.r = nr;
  else if (sel && sel.r === nr) sel.r = r;
  renderMain(); renderInspector();
}

function moveBtnHorizontal(dir) {
  if (!sel) return;
  const row = mainRows[sel.r];
  if (row.length < 2) return;
  const nc = (sel.c + 1) % row.length;
  const tmp = row[sel.c]; row[sel.c] = row[nc]; row[nc] = tmp;
  sel.c = nc;
  renderMain(); renderInspector();
}

function splitToNewRow() {
  if (!sel) return;
  const row = mainRows[sel.r];
  if (row.length <= 1) return;
  const [item] = row.splice(sel.c, 1);
  mainRows.splice(sel.r + 1, 0, [item]);
  sel = { r: sel.r + 1, c: 0 };
  renderMain(); renderInspector();
}

function mergeWithPrevRow() {
  if (!sel || sel.r === 0) return;
  if (mainRows[sel.r - 1].length >= 3) { toast('حداکثر ۳ دکمه در هر ردیف مجاز است', 'warn'); return; }
  const [item] = mainRows[sel.r].splice(sel.c, 1);
  if (mainRows[sel.r].length === 0) mainRows.splice(sel.r, 1);
  mainRows[sel.r - 1].push(item);
  sel = { r: sel.r - 1, c: mainRows[sel.r - 1].length - 1 };
  renderMain(); renderInspector();
}

function removeSelectedBtn() {
  if (!sel) return;
  mainRows[sel.r].splice(sel.c, 1);
  if (mainRows[sel.r].length === 0) mainRows.splice(sel.r, 1);
  sel = null;
  renderMain(); renderInspector();
}

async function apiPost(body) {
  const res = await fetch('keyboard.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
    body: JSON.stringify(body),
  });
  return res.json();
}

async function saveMain() {
  const out = await apiPost({ action: 'save_main', rows: mainRows, labels: mainLabels });
  toast(out.ok ? '✅ منوی اصلی با موفقیت ذخیره شد!' : ('❌ ' + (out.error || 'خطا')), out.ok ? 'ok' : 'no');
}

async function resetMain() {
  const out = await apiPost({ action: 'reset_main' });
  if (out.ok) location.reload();
}

function renderSubMenus() {
  ['shop','wallet','payment'].forEach(sec => {
    const body = document.getElementById('sec-body-' + sec);
    body.innerHTML = '';
    const items = subMenus[sec] || {};
    Object.keys(items).forEach(k => {
      const it = items[k];
      const row = document.createElement('div');
      row.style.cssText = 'display:grid;grid-template-columns:1fr 220px 140px;gap:12px;align-items:center;padding:12px 0;border-bottom:1px solid var(--hl)';
      row.innerHTML = `
        <div class="field">
          <label><code>${k}</code></label>
          <input type="text" class="input" value="${(it.label || '').replace(/"/g,'&quot;')}" oninput="subMenus['${sec}']['${k}'].label=this.value;updateSecPreview('${sec}','${k}')">
        </div>
        <div class="color-pills">
          ${COLOR_OPTS.map(o => `
            <button type="button" class="cpill ${(it.style||'')===o.val?'active':''}" onclick="subMenus['${sec}']['${k}'].style='${o.val}';renderSubMenus()">
              <span class="sw" style="background:${o.sw}"></span>
            </button>
          `).join('')}
        </div>
        <div>
          <div id="prev-${sec}-${k}" class="tg-btn ${it.style?'st-'+it.style:''}" style="pointer-events:none;font-size:.76rem;padding:8px">${it.label}</div>
        </div>
      `;
      body.appendChild(row);
    });
  });
}

function updateSecPreview(sec, k) {
  const el = document.getElementById('prev-' + sec + '-' + k);
  if (el) el.textContent = subMenus[sec][k].label;
}

async function saveSection(sec) {
  const out = await apiPost({ action: 'save_section', section: sec, items: subMenus[sec] });
  toast(out.ok ? '✅ تنظیمات منو ذخیره شد!' : ('❌ ' + (out.error || 'خطا')), out.ok ? 'ok' : 'no');
}

async function resetSection(sec) {
  const out = await apiPost({ action: 'reset_section', section: sec });
  if (out.ok) location.reload();
}

renderMain();
renderSubMenus();
</script>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>
