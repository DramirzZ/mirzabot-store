<div align="center" dir="rtl">

# 🚀 MirzaBot Store — ربات فروشگاهی ترکیبی VPN و محصولات دیجیتال

*فورک رسمی از [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — توسعه‌یافته با درایور پنل گارد (Erfjab)، درگاه تتراپی v1، فروشگاه چندمحصولی، REST API فروشندگان، همگام‌سازی تأمین‌کننده خارجی و پشتیبانی ۵ زبان*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)
[![راهنمای گام‌به‌گام نصب](https://img.shields.io/badge/راهنمای_نصب-QuickStart-crimson.svg)](QUICKSTART.fa.md)

</div>

<div dir="rtl">

---

## ✨ امکانات جدید در MirzaBot Store

**MirzaBot Store** ضمن حفظ کامل تمام امکانات هسته اصلی [MirzaBot](https://github.com/mahdiMGF2/mirzabot) (نمایندگی، کد تخفیف، کیف پول، رفرال، کش‌بک، پنل وب و مینی‌اپ)، ماژول‌های زیر را اضافه می‌کند:

| ماژول | توضیح قابلیت‌ها |
|---|---|
| **🛡️ پنل گارد (Guard / Erfjab)** | درایور کامل و بومی (`panels/Drivers/Guard.php`) با احراز هویت توکنی خودکار، ساخت/خواندن/تمدید/حجم اضافه/زمان اضافه/ریست مصرف/لغو لینک/فعال و غیرفعال‌سازی و حذف اشتراک. |
| **💳 درگاه تتراپی (TetraPay v1)** | ساخت لینک پرداخت (`POST /payments`) با تبدیل خودکار تومان به ریال، تأیید سرور-به-سرور (`POST /payments/{token}/verify`)، وبهوک امضاشده با `HMAC-SHA256`، دکمه پرداخت تلگرامی و حالت **Sandbox / Production**. |
| **🛒 فروشگاه چندمحصولی (`shop/`)** | متصل به **کیف پول واحد میرزا**؛ دارای **انبارداری و تحویل آنی خودکار** (با قفل دیتابیس `FOR UPDATE` برای جلوگیری از فروش تکراری)، **سفارش دستی** (تأیید/استرداد با یک کلیک توسط ادمین)، **تاریخچه سفارش‌ها** و **بازیابی سفارش (`Recover Order`)**. |
| **🔗 اتصال به تأمین‌کننده API خارجی** | دریافت خودکار لیست محصولات و موجودی از تأمین‌کننده‌های `/api/v1/*`، تبدیل ارز، اعمال **سود درصدی یا مقداری**، همگام‌سازی خودکار با کرون‌جاب و برگشت خودکار وجه در صورت خطای تأمین‌کننده. |
| **🔑 وب‌سرویس فروشندگان (`shop_api/v1`)** | هر کاربر می‌تواند از داخل ربات کلید `X-API-Key` بسازد/باطل کند و از طریق API موجودی بگیرد، محصولات را ببیند و سفارش ثبت کند. |
| **🌍 پشتیبانی ۵ زبان کامل** | **فارسی (`fa`)**، **انگلیسی (`en`)**، **عربی (`ar`)**، **روسی (`ru`)** و **چینی (`zh`)**. |

---

## 🧩 پنل‌ها و درگاه‌های پشتیبانی‌شده

* **۱۴ پنل VPN:** `Guard (Erfjab)` · `Marzban` · `Marzneshin` · `Pasarguard` · `3x-ui (سنایی)` · `Hiddify` · `Rebecca` · `Nexora` · `WGDashboard` · `WG-Mate` · `MikroTik` · `IBSng` · `Mirza Agent` · `فروش دستی`
* **۱۲ درگاه پرداخت:** `TetraPay v1` · `زرین‌پال` · `آقای‌پرداخت` · `ایران‌پی` · `واریزا` · `آبان‌گیت‌وی` · `کارت‌به‌کارت` · `NOWPayments` · `Plisio` · `CubePay` · `ارز دیجیتال آفلاین` · `Telegram Stars`

---

## 🚀 راهنمای نصب گام‌به‌گام

### پیش‌نیازها
* سرور لینوکس **Ubuntu 22.04 / 24.04** یا **Debian 12 / 13**
* **PHP 8.4/8.5+** (به همراه افزونه‌های `curl`, `pdo_mysql`, `mbstring`, `json`, `gd`)
* **MySQL 8.0+** یا **MariaDB**، وب‌سرور **Apache** (با `mod_rewrite`) یا **Nginx** و گواهی **SSL**

### ۱. کلون و نصب پکیج‌ها
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/html/mirzabot
cd /var/www/html/mirzabot
composer install --no-dev
```

### ۲. تنظیم `config.php`
نام دیتابیس، یوزر/پسورد دیتابیس، توکن ربات (`APIKEY`)، آیدی عددی ادمین (`adminnumber`) و دامنه (`domainhosts` بدون `https://`) را در `config.php` وارد کنید.

### ۳. ساخت جداول و تنظیم وبهوک
1. یک بار آدرس `https://<domain>/table.php` را در مرورگر باز کنید *(جداول فروشگاه `shop_*` به صورت خودکار ساخته می‌شوند)*.
2. وبهوک تلگرام را ثبت کنید:
   ```bash
   curl "https://api.telegram.org/bot<BOT_TOKEN>/setWebhook?url=https://<domain>/index.php"
   ```

### ۴. تنظیم Nginx (فقط در صورت استفاده از Nginx به جای Apache)
```nginx
location /shop_api/v1/ {
    rewrite ^/shop_api/v1/(.*)$ /shop_api/v1.php?route=$1 last;
}
```

### ۵. کرون‌جاب‌ها (`crontab -e`)
```cron
* * * * * php /var/www/html/mirzabot/cronbot/run.php >/dev/null 2>&1
*/5 * * * * php /var/www/html/mirzabot/cronbot/sync_suppliers.php >/dev/null 2>&1
```

---

## ⚙️ راهنمای پیکربندی داخل ربات

### ۱. افزودن پنل گارد (Erfjab)
* پنل ادمین ← **افزودن پنل** ← **`Guard (Erfjab)`** ← وارد کردن آدرس پنل، نام کاربری و رمز ادمین.

### ۲. راه‌اندازی درگاه تتراپی (TetraPay v1)
* پنل ادمین ← **درگاه‌های پرداخت** ← **`💳 TetraPay`** ← ثبت کلید API و `Webhook Secret` (`whsec_...`).
* آدرس وبهوک برای ثبت در پنل تتراپی:
  ```text
  https://<domain>/payment/tetrapay_webhook.php
  ```
* مبالغ در ربات به **تومان** تنظیم می‌شوند و هنگام ارسال به تتراپی خودکار به **ریال** تبدیل می‌گردند.

### ۳. مدیریت فروشگاه محصولات (`🏪 مدیریت فروشگاه`)
* **افزودن محصول:** `category_id | نام محصول | قیمت به تومان | stock یا manual | توضیحات`
* **شارژ انبار:** خط اول شناسه محصول، خطوط بعدی هر اکانت/کد در یک خط جدا.
* **افزودن تأمین‌کننده API:** `نام | Base URL | API Key | نرخ تبدیل ارز | percent یا fixed | مقدار سود`

---

## 🔌 مستندات REST API فروشندگان (`shop_api/v1`)

تمام درخواست‌ها باید هدر `X-API-Key: SHOP_<key>` را ارسال کنند:

| متد | مسیر | توضیح |
|---|---|---|
| `GET` | `/shop_api/v1/me` | موجودی کیف پول و مشخصات حساب |
| `GET` | `/shop_api/v1/products` | لیست محصولات فعال همراه با قیمت و موجودی لحظه‌ای |
| `POST` | `/shop_api/v1/order` | ثبت سفارش و دریافت آنی |
| `GET` | `/shop_api/v1/orders` | لیست ۵۰ سفارش اخیر |
| `GET` | `/shop_api/v1/order/{code}` | جزئیات و بازیابی سفارش با کد `SHP-...` |
| `GET` | `/shop_api/v1/stats` | آمار کل سفارش‌ها و مجموع خرید |

```bash
curl -X POST https://<domain>/shop_api/v1/order \
  -H "X-API-Key: SHOP_xxxx" \
  -H "Content-Type: application/json" \
  -d '{"product_id": 1, "quantity": 1}'
```

---

## 🙏 قدردانی و لایسنس
این پروژه بر پایه مخزن متن‌باز [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) توسعه یافته و تحت لایسنس **GPL-3.0** منتشر شده است.

</div>
