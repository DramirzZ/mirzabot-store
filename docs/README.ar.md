<div align="center" dir="rtl">

# 🚀 MirzaBot Store — بوت تيليجرام هجين لبيع VPN والمتجر الرقمي

*نسخة مطوّرة (Fork) من [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — مع دعم لوحة Guard (Erfjab)، بوابة TetraPay v1، متجر المنتجات الرقمية، واجهة برمجية للوكلاء، و5 لغات كاملة*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)

</div>

<div dir="rtl">

---

## ✨ أبرز الإضافات والمميزات

* **🛡️ دعم كامل للوحة Guard (Erfjab):** إنشاء، قراءة، تجديد، زيادة الحجم/الوقت، تصفير الاستهلاك، إلغاء الرابط، التفعيل/التعطيل والحذف تلقائياً عبر `panels/Drivers/Guard.php`.
* **💳 بوابة دفع TetraPay v1:** إنشاء روابط دفع مع تحويل تلقائي للعملة، تحقق من الخادم (`POST /payments/{token}/verify`)، Webhook موقّع بـ `HMAC-SHA256`، ووضع اختبار Sandbox.
* **🛒 متجر رقمي متعدد المنتجات (`shop/`):**
  * **محفظة موحدة:** نفس رصيد المحفظة لشراء VPN والمنتجات الرقمية.
  * **تسليم فوري من المخزون (`stock`):** قفل ذري (`FOR UPDATE`) لمنع البيع المكرر.
  * **طلبات يدوية (`manual`):** إشعار فوري للإدارة مع أزرار تسليم أو إلغاء واسترداد تلقائي للرصيد.
  * **سجل الطلبات واسترداد الطلبات (`Order History` / `Recover Order`).**
  * **مزامنة مزوّدي API الخارجيين:** سحب المنتجات والمخزون وتطبيق هامش ربح نسبي أو ثابت تلقائياً.
* **🔑 واجهة REST API للوكلاء (`shop_api/v1`):** عبر الهيدر `X-API-Key` للمسارات `/me`، `/products`، `/order`، `/orders`، `/order/{code}`، `/stats`.
* **🌍 5 لغات كاملة:** العربية، الفارسية، الإنجليزية، الروسية، الصينية.

## 🚀 التثبيت السريع
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/html/mirzabot
cd /var/www/html/mirzabot
composer install --no-dev
```
1. اضبط إعدادات قاعدة البيانات وتوكن البوت والنطاق في `config.php`.
2. افتح `https://<domain>/table.php` مرة واحدة، ثم اضبط Webhook تيليجرام على `https://<domain>/index.php`.
3. أضف المهام المجدولة (Cron):
   ```cron
   * * * * * php /var/www/html/mirzabot/cronbot/run.php >/dev/null 2>&1
   */5 * * * * php /var/www/html/mirzabot/cronbot/sync_suppliers.php >/dev/null 2>&1
   ```
4. من لوحة الإدارة: أضف لوحة **`Guard (Erfjab)`**، فعّل بوابة **`💳 TetraPay`** (رابط الويب هوك: `/payment/tetrapay_webhook.php`)، وأدر المتجر من **`🏪 مدیریت فروشگاه`**.

## 📄 الرخصة
مبني على [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) ومرخّص بموجب **GPL-3.0**.

</div>
