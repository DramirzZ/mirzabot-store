<div align="center">

# 📖 MirzaBot Store — Complete Setup & Quick-Start Guide

[![راهنمای فارسی](https://img.shields.io/badge/guide-فارسی-green.svg)](QUICKSTART.fa.md)
[![Back to README](https://img.shields.io/badge/back-README-blue.svg)](../README.md)

</div>

---

## ⚡ One-Line Automated Install + `mirzastore` CLI (Recommended)
Run a single command on any fresh **Ubuntu 22.04 / 24.04 / 26.04** or **Debian 12 / 13** VPS:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

After installation, run **`mirzastore`** anytime to open the 12-option x-ui-style server control panel (`mirzastore status`, `doctor`, `update`, `backup`, `restore`, `token`, `password`, `cron`, `logs`).

---

## 1. Prerequisites (Manual Setup)
- Linux VPS (**Ubuntu 22.04 / 24.04 / 26.04** or **Debian 12 / 13**), minimum **1 GB RAM**
- Domain or subdomain pointed to your server IP
- Telegram Bot Token from `@BotFather` & Admin numeric Telegram ID

## 2. Install LAMP Stack (PHP 8.4/8.5 + Apache + MariaDB)
```bash
apt update && apt install -y apache2 mariadb-server php libapache2-mod-php \
  php-mysql php-curl php-mbstring php-xml php-gd php-zip php-bcmath git unzip curl openssl

a2enmod rewrite ssl headers
systemctl enable --now mariadb apache2
```

## 3. Clone & Install Dependencies
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/mirzabot-store
cd /var/www/mirzabot-store
curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev
```

## 4. Web Server & SSL Setup
- **If port 443 is free:** Point an Apache VirtualHost (`AllowOverride All`) to `/var/www/mirzabot-store` and run `certbot --apache -d storebot.example.com`.
- **If port 443 is already used (e.g. by Xray):** Run Apache SSL on a free port such as `9443` with a self-signed/origin certificate, proxy the subdomain through Cloudflare (`Full` SSL), and add a Cloudflare **Origin Rule** routing that hostname to origin port `9443`.

## 5. Database, `config.php`, Webhook & Web Admin Login
```bash
mariadb -e "CREATE DATABASE mirzabot_store CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mariadb -e "CREATE USER 'mirzabot'@'localhost' IDENTIFIED BY 'STRONG_PASSWORD';"
mariadb -e "GRANT ALL PRIVILEGES ON mirzabot_store.* TO 'mirzabot'@'localhost'; FLUSH PRIVILEGES;"
```
Fill in `/var/www/mirzabot-store/config.php` (`$dbname`, `$usernamedb`, `$passworddb`, `$APIKEY`, `$adminnumber`, `$domainhosts`, `$usernamebot`), then initialize:
```bash
cd /var/www/mirzabot-store
php table.php
php -r 'require "config.php"; require "shop/schema.php"; shopEnsureSchema($pdo); echo "OK\n";'
rm -rf /var/www/mirzabot-store/install
chown -R www-data:www-data /var/www/mirzabot-store
chmod 640 /var/www/mirzabot-store/config.php
```
Set your Web Admin password (`https://<domain>/panel/`):
```bash
php -r 'require "/var/www/mirzabot-store/config.php"; $h = password_hash("YOUR_NEW_PASSWORD", PASSWORD_BCRYPT); $pdo->prepare("UPDATE admin SET username=?, password=? WHERE id_admin=?")->execute(["admin", $h, $adminnumber]); echo "DONE\n";'
```

## 6. Cron Jobs (`crontab -e`)
```cron
* * * * * php /var/www/mirzabot-store/cronbot/run.php >/dev/null 2>&1
*/5 * * * * php /var/www/mirzabot-store/cronbot/sync_suppliers.php >/dev/null 2>&1
```

## 7. Universal Backup Import & Export (`.sql`, `.sql.gz`, `.zip`, `.json`, `.csv`, `.txt`)
Every import automatically creates a pre-import safety snapshot under `storage/backups/`, upgrades older schemas automatically, and optionally preserves your current web admin login:
- **Web Panel (up to 64 MB):** Open **`Backup & Import`** (`/panel/backup.php`) to upload any backup or download full `.sql.gz` / `.json` backups.
- **Telegram Bot (up to 20 MB):** Admin Panel → `🏪 مدیریت فروشگاه` → `📥 ایمپورت هر نوع بکاپ` and send the file.
- **Server CLI (unlimited size):**
  ```bash
  php /var/www/mirzabot-store/cronbot/import_backup.php /path/to/backup.sql.gz merge
  ```
