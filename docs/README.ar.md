<div align="center" dir="rtl">

# 🚀 MirzaBot Store

**بوت تيليجرام هجين لبيع اشتراكات VPN تلقائياً (14 لوحة) ومتجر منتجات رقمية + لوحة إدارة ويب بـ 5 لغات**

*فرع مجتمعي رسمي من [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — محصّن أمنياً، محسّن للأداء، ومدعوم بمشغلات PasarGuard و Guard وبوابة TetraPay v1 ومزامنة الموردين الخارجيين و 30 ميزة ذكية وأداة التحكم `mirzastore`.*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)

[![التوثيق المباشر](https://img.shields.io/badge/Live%20Docs-GitHub%20Pages-E11D48.svg)](https://dramirzz.github.io/mirzabot-store/)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPLv3-blue.svg)](../LICENSE)

</div>

---

<div dir="rtl">

## ⚡ 1. التثبيت التلقائي بسطر واحد

الأنظمة المدعومة: **Ubuntu 22.04 / 24.04 / 26.04** و **Debian 12 / 13** (ذاكرة 1 جيجابايت كحد أدنى، صلاحية `root`).

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

### ما يقوم به المعالج التفاعلي خطوة بخطوة:
1. **اكتشاف تعارض المنافذ تلقائياً:** يفحص ما إذا كان المنفذان `80` أو `443` مشغولين (مثل Xray)، ويقترح وضع **Cloudflare Origin Port (`9443`)** المحصور بعناوين Cloudflare أو **Let's Encrypt (`443`)**.
2. **التحقق المباشر من التوكن:** يتحقق من توكن `@BotFather` عبر `getMe` ويستخرج معرف البوت تلقائياً.
3. **تهيئة كاملة للخادم وقاعدة البيانات:** يثبّت Apache2 و MariaDB و PHP + `APCu` + `OPcache` و Composer، ويشغّل جميع الترحيلات (`001`–`031`)، وينشئ مفتاح التشفير `$panel_enc_key` (`AES-256-GCM`) وحساب مدير بكلمة مرور `Argon2id`.
4. **ربط الويبهوك والمهام المجدولة:** يسجّل الويبهوك بترويسة `X-Telegram-Bot-Api-Secret-Token` الآمنة ويثبّت أداة التحكم `mirzastore`.

---

## 🎛 2. لوحة التحكم عبر سطر الأوامر (`mirzastore` — بأسلوب x-ui)

شغّل الأمر **`mirzastore`** في أي وقت لفتح قائمة الإدارة المكونة من 12 خياراً:

```bash
mirzastore
```

- `mirzastore status` — عرض حالة Apache و MariaDB و PHP والذاكرة والنطاق.
- `mirzastore doctor` — فحص شامل (PHP Lint لجميع الملفات، HTTPS، حماية `.htaccess`، الويبهوك، واختبار اتصال لوحات VPN).
- `mirzastore update` — تحديث فوري من GitHub مع الحفاظ على `config.php` وتشغيل الترحيلات.
- `mirzastore token` — تبديل آمن لتوكن البوت دون فقدان تشفير كلمات مرور اللوحات.
- `mirzastore password` — إعادة تعيين كلمة مرور لوحة الويب (`Argon2id`).
- `mirzastore backup` / `mirzastore restore` — نسخ احتياطي واستعادة فورية (يدعم ملفات `.sql` و `.gz` ونسخ **DD-Bot Pro `.zip`** المشفرة).

---

## 🌟 3. الميزات الرئيسية

- **14 مشغّل لوحة VPN:** `PasarGuard`، `Guard (Erfjab)`، `Marzban`، `Marzneshin`، `3x-ui`، `Hiddify`، `Rebecca`، `Nexora`، `WGDashboard`، `WG-Mate`، `MikroTik`، `IBSng`، `Mirza Agent`، والبيع اليدوي؛ مع دعم الفئات الفرعية والأحجام الكسرية (`0.125 GB`) وباقات الحجم المخصص وحسابات التجربة المعزولة.
- **متجر المنتجات الرقمية ومزامنة الموردين:** محفظة موحدة، تسليم فوري ذري من المخزون (`SELECT ... FOR UPDATE`)، مزامنة أسعار الصرف تلقائياً، هامش ربح نسبي أو ثابت، وإخفاء اسم المورد الخارجي عن المستخدمين.
- **مركز الأدوات الذكي وصفحة الحالة المعزولة:** رادار انقطاع الإنترنت (IODA + OONI)، مستشار الباقات الذكي، الأجهزة المتصلة وزر الطوارئ لإعادة تعيين الرابط (`Revoke_sub`)، التجديد التلقائي، دمج الحساب بـ OTP، وصفحة حالة عامة معزولة لا تكشف أسماء اللوحات أو أعداد المتصلين.
- **لوحة إدارة ويب بـ 5 لغات + 13 حركة تفاعلية (GPU):** دعم كامل للعربية والفارسية والإنجليزية والروسية والصينية، محرر فلوچارت شجري مباشر بدون إعادة تحميل (`panel/flow.php`)، وقائمة مفاتيح تحكم موحدة من 5 صفحات متزامنة مع البوت والمهام المجدولة.
- **12 بوابة دفع مع تسليم ذري:** حماية كاملة ضد التسليم المكرر عبر `payment_report.delivery_status`.

---

## 🔒 4. الأمان والأداء
- **ويبهوك محصّن بطبقتين:** التحقق من نطاقات IP الرسمية لتيليجرام (متوافق مع Cloudflare) + ترويسة `X-Telegram-Bot-Api-Secret-Token` قبل تحميل الملفات الثقيلة.
- **تشفير كلمات مرور اللوحات:** `AES-256-GCM` (`mgcm:v1:`) مع مفتاح مستقل `$panel_enc_key`.
- **حجب المسارات الداخلية:** إرجاع `HTTP 403` لجميع المجلدات الداخلية (`db/`, `core/`, `shop/`, `panels/`, `cronbot/`, `storage/`, `.git/`, `config.php`) وحصر منفذ `9443` بنطاقات Cloudflare فقط.
- **أداء عالٍ:** `OPcache` (128MB) + ذاكرة تخزين مؤقت مشتركة `APCu` (64MB) + 5 فهارس مركبة لقاعدة البيانات (`031`).

---

## 📄 الترخيص
فرع رسمي من [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) برخصة **AGPL-3.0**. التوثيق الكامل: **[https://dramirzz.github.io/mirzabot-store/](https://dramirzz.github.io/mirzabot-store/)**

</div>
