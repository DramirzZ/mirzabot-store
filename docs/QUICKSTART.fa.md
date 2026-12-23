<div align="center" dir="rtl">

# 📖 راهنمای جامع راه‌اندازی و استارت ربات (MirzaBot Store)

[![English Quick-Start](https://img.shields.io/badge/guide-English-blue.svg)](QUICKSTART.en.md)
[![بازگشت به README فارسی](https://img.shields.io/badge/back-README.fa-green.svg)](README.fa.md)

</div>

<div dir="rtl">

این راهنما تمام مراحل نصب، راه‌اندازی، اتصال پنل‌ها، درگاه تتراپی، فروشگاه محصولات دیجیتال، ایمپورت بکاپ و رفع خطاهای رایج را از صفر تا اجرای کامل پوشش می‌دهد.

---

## ⚡ نصب خودکار تک‌خطی + منوی مدیریت `mirzastore` (پیشنهادی)
روی هر سرور **Ubuntu 22.04 / 24.04 / 26.04** یا **Debian 12 / 13** فقط دستور زیر را اجرا کنید:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

ویزارد به‌صورت مرحله‌به‌مرحله دامنه، حالت پورت (Cloudflare `9443` یا Let's Encrypt `443`)، توکن ربات و آیدی ادمین را می‌گیرد و همه سرویس‌ها، دیتابیس، مایگریشن‌ها (`001`–`031`)، کش `APCu`، رمزنگاری `AES-256-GCM`، وب‌هوک با `secret_token` و کران را خودکار راه‌اندازی می‌کند.

پس از نصب، هر زمان در سرور دستور **`mirzastore`** را بزنید منوی مدیریت ۱۲ بخشی (مشابه `x-ui`) برای آپدیت، تست سلامت (`doctor`)، بکاپ/ریستور، تعویض امن توکن و مشاهده لاگ باز می‌شود.

---

## ۱. پیش‌نیازهای سرور و دامنه (روش نصب دستی)
1. یک سرور مجازی لینوکس (**Ubuntu 22.04 / 24.04 / 26.04** یا **Debian 12 / 13**) با حداقل **۱ گیگ رم**
2. یک دامنه یا ساب‌دامنه (مثلاً `storebot.example.com`) متصل به IP سرور در کلودفلر یا DNS
3. توکن ربات تلگرام از `@BotFather` و آیدی عددی تلگرام ادمین (قابل دریافت از `@userinfobot`)

---

## ۲. نصب پکیج‌های سرور (Apache + PHP 8.4/8.5 + MariaDB)
به سرور با SSH وصل شوید و دستور زیر را اجرا کنید:

```bash
apt update && apt install -y apache2 mariadb-server php libapache2-mod-php \
  php-mysql php-curl php-mbstring php-xml php-gd php-zip php-bcmath git unzip curl openssl

a2enmod rewrite ssl headers
systemctl enable --now mariadb apache2
```

---

## ۳. کلون کردن پروژه و نصب وابستگی‌ها
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/mirzabot-store
cd /var/www/mirzabot-store

# نصب Composer (در صورت نبودن) و پکیج‌ها
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev
```

---

## ۴. تنظیم وب‌سرور و SSL
### حالت الف: پورت ۴۴۳ روی سرور آزاد است
یک VirtualHost استاندارد Apache روی `/var/www/mirzabot-store` بسازید (با `AllowOverride All`) و با `certbot --apache -d storebot.example.com` گواهی SSL بگیرید.

### حالت ب: پورت ۴۴۳ (یا ۸۴۴۳) توسط Xray / سرویس دیگری اشغال است
1. در **کلودفلر**: رکورد `A` ساب‌دامنه را با حالت **Proxied (ابر نارنجی)** روی IP سرور بسازید و در بخش **Rules → Origin Rules** یک قانون بسازید که ترافیک این هاست را به پورت آزاد سرور (مثلاً `9443`) هدایت کند (و SSL کلودفلر روی `Full` باشد).
2. در **سرور**: گواهی Origin/Self-Signed بسازید و Apache را روی پورت `9443` تنظیم کنید:
```bash
mkdir -p /etc/ssl/mirzabot
openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
  -keyout /etc/ssl/mirzabot/storebot.key \
  -out /etc/ssl/mirzabot/storebot.crt \
  -subj "/CN=storebot.example.com"
```
و در `/etc/apache2/sites-available/mirzabot-store.conf` بخش `<Directory /var/www/mirzabot-store>` حتماً `AllowOverride All` داشته باشد.

---

## ۵. ساخت دیتابیس، تنظیم `config.php` و استارت اولیه
```bash
mariadb -e "CREATE DATABASE mirzabot_store CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mariadb -e "CREATE USER 'mirzabot'@'localhost' IDENTIFIED BY 'STRONG_PASSWORD';"
mariadb -e "GRANT ALL PRIVILEGES ON mirzabot_store.* TO 'mirzabot'@'localhost'; FLUSH PRIVILEGES;"
```

سپس فایل `/var/www/mirzabot-store/config.php` را با اطلاعات دیتابیس، توکن ربات (`$APIKEY`)، آیدی ادمین (`$adminnumber`)، دامنه (`$domainhosts` بدون `https://`) و یوزرنیم ربات (`$usernamebot`) تکمیل کنید.

### اجرای ساخت جداول و ثبت خودکار وبهوک امن (CLI):
```bash
cd /var/www/mirzabot-store
php table.php
php -r 'require "config.php"; require "shop/schema.php"; shopEnsureSchema($pdo); echo "OK\n";'

# حذف پوشه install جهت فعال شدن دسترسی پنل و ربات
rm -rf /var/www/mirzabot-store/install
chown -R www-data:www-data /var/www/mirzabot-store
chmod 640 /var/www/mirzabot-store/config.php
```

### تنظیم رمز ورود پنل وب (`https://<domain>/panel/`):
```bash
php -r 'require "/var/www/mirzabot-store/config.php"; $h = password_hash("YOUR_NEW_PASSWORD", PASSWORD_BCRYPT); $pdo->prepare("UPDATE admin SET username=?, password=? WHERE id_admin=?")->execute(["admin", $h, $adminnumber]); echo "DONE\n";'
```

---

## ۶. راه‌اندازی کرون‌جاب‌ها (`crontab -e`)
```cron
* * * * * php /var/www/mirzabot-store/cronbot/run.php >/dev/null 2>&1
*/5 * * * * php /var/www/mirzabot-store/cronbot/sync_suppliers.php >/dev/null 2>&1
```

---

## ۷. پیکربندی امکانات داخل ربات
1. **افزودن پنل گارد (Guard / Erfjab):**
   پنل ادمین ربات ← **افزودن پنل** ← **`Guard (Erfjab)`** ← آدرس پنل، نام کاربری و رمز ادمین گارد را وارد کنید.
2. **فعال‌سازی درگاه تتراپی (TetraPay v1):**
   پنل ادمین ربات ← **درگاه‌های پرداخت** ← **`💳 TetraPay`** ← کلید API (Bearer) و `Webhook Secret` را ثبت و درگاه را روشن کنید.
   در پنل تتراپی آدرس وبهوک را روی `https://<domain>/payment/tetrapay_webhook.php` تنظیم کنید.
3. **راه‌اندازی فروشگاه محصولات دیجیتال (`🏪 مدیریت فروشگاه`):**
   * ابتدا یک دسته‌بندی بسازید (`➕ افزودن دسته‌بندی`).
   * محصول انباری (`stock`) یا دستی (`manual`) اضافه کنید و در صورت انباری بودن، کدها/اکانت‌ها را خط‌به‌خط شارژ کنید.
   * برای اتصال تأمین‌کننده API خارجی، گزینه `🔗 افزودن تأمین‌کننده API خارجی` را بزنید و نرخ تبدیل ارز + سود درصدی (`percent`) یا مقداری (`fixed`) را ثبت کنید.

---

## ۸. ایمپورت هر نوع بکاپ (مهاجرت از ربات‌های قبلی)
این سیستم ۳ روش برای ایمپورت انواع فایل‌های بکاپ (`.sql`، `.sql.gz`، `.zip`، `.json`، `.csv`، `.txt`) دارد و **قبل از هر ایمپورت یک اسنپ‌شات امنیتی خودکار می‌گیرد** و پس از ایمپورت جداول قدیمی را خودکار به آخرین نسخه ارتقا می‌دهد:
1. **از پنل وب (تا ۶۴ مگابایت):** منوی **بکاپ و ایمپورت** (`https://<domain>/panel/backup.php`) ← آپلود فایل و انتخاب حالت *ادغام امن (Merge)* یا *جایگزینی کامل (Replace)*.
2. **مستقیم داخل ربات تلگرام (تا ۲۰ مگابایت):** پنل ادمین ← `🏪 مدیریت فروشگاه` ← `📥 ایمپورت هر نوع بکاپ` ← ارسال فایل.
3. **از طریق ترمینال سرور (بدون محدودیت حجم):**
   ```bash
   php /var/www/mirzabot-store/cronbot/import_backup.php /path/to/backup.sql.gz merge
   ```

---

## ۹. عیب‌یابی سریع
* **خطای 403 روی پنل وب:** مطمئن شوید پوشه `/var/www/mirzabot-store/install` حذف شده و در تنظیمات Apache گزینه `AllowOverride All` فعال است.
* **ربات پاسخ نمی‌دهد:** با دستور زیر وضعیت وبهوک را چک کنید:
  ```bash
  curl "https://api.telegram.org/bot<BOT_TOKEN>/getWebhookInfo"
  ```
* **بررسی لاگ خطاها:**
  ```bash
  tail -n 50 /var/log/apache2/mirzabot-error.log
  ```

</div>
