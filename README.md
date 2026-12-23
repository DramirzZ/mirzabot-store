<div align="center">

# 🚀 MirzaBot Store

**Hybrid Automated VPN & Multi-Product Digital Store Telegram Bot**

*Official community fork of [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — extended with Guard (Erfjab) Panel, TetraPay v1 Gateway, Multi-Product Digital Shop, Reseller REST API, External Supplier Sync, and Full 5-Language Support.*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](docs/README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](docs/README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](docs/README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](docs/README.zh.md)
[![Quick-Start EN](https://img.shields.io/badge/QuickStart-EN-crimson.svg)](docs/QUICKSTART.en.md)
[![راهنمای نصب فارسی](https://img.shields.io/badge/QuickStart-فارسی-crimson.svg)](docs/QUICKSTART.fa.md)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPLv3-blue.svg)](LICENSE)

</div>

---

## ⚡ One-Line Installation & CLI Control Panel (`mirzastore`)

Install on any fresh **Ubuntu 22.04 / 24.04 / 26.04** or **Debian 12 / 13** server with a single command:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

The interactive wizard automatically:
- Detects occupied ports `80`/`443` (e.g. Xray/VPN nodes) and supports **Cloudflare Origin Port (`9443`)** with Cloudflare-only IP restriction or direct **Let's Encrypt (`443`)**.
- Installs **Apache2, MariaDB, PHP + APCu + OPcache tuning, Composer**, creates the database, runs all migrations (`001`–`031`), and encrypts panel secrets with `AES-256-GCM`.
- Validates your Telegram bot token live, registers the webhook with `X-Telegram-Bot-Api-Secret-Token`, and configures the cron dispatcher.

### 🎛 Manage Anytime with `mirzastore` (x-ui style CLI)

After installation, run **`mirzastore`** anywhere on your server to open the interactive control panel:

```bash
mirzastore
```

Direct subcommands are also supported:
`mirzastore status` · `mirzastore doctor` · `mirzastore update` · `mirzastore backup` · `mirzastore restore` · `mirzastore token` · `mirzastore password` · `mirzastore cron` · `mirzastore logs`

---

## ✨ What's New in MirzaBot Store

MirzaBot Store keeps 100% of [MirzaBot](https://github.com/mahdiMGF2/mirzabot)'s battle-tested VPN automation, Web Admin Panel, Telegram Mini App, Reseller/Agent system, Cashback, Referrals, and Discount Codes — and adds:

| Module | Highlights |
|---|---|
| **🛡️ Guard (Erfjab) VPN Driver** | Full native driver (`panels/Drivers/Guard.php` + `panels/Api/guard.php`) supporting token auth with auto-refresh, create/read/modify/extend/extra-volume/extra-time/reset/revoke/enable/disable/delete, and automatic service ID assignment. |
| **💳 TetraPay v1 Gateway** | Complete `POST /payments` link creation (automatic Toman → Rial conversion), server-side `POST /payments/{token}/verify`, HMAC-SHA256 signed webhooks (`X-TetraPay-Signature` + 5-min replay check), Telegram bot pay button, and Sandbox/Production toggle. |
| **🛒 Multi-Product Digital Store** | Unified wallet (`user.Balance`) shared between VPN and Store. Supports **Instant Stock Auto-Delivery** (`SELECT ... FOR UPDATE` atomic locking), **Manual Fulfillment** (admin approve/refund), **Order History**, and **Recover Order** (`SHP-...`). |
| **🔗 External Supplier Sync** | Connect external `/api/v1/*` digital suppliers, set custom **currency exchange rate**, apply **percentage (`%`) or fixed markup**, sync live prices & stock via cron, and auto-refund users if an upstream order fails. |
| **🔑 Reseller REST API (`shop_api/v1`)** | Every user can generate/revoke an `X-API-Key` inside Telegram to check balance, list products/stock, place orders, recover orders, and query stats programmatically. |
| **🌍 5 Full Languages** | **English (`en`)**, **Persian (`fa`)**, **Arabic (`ar`)**, **Russian (`ru`)**, and **Chinese (`zh`)** across both the bot and the shop module. |

---

## 🧩 Supported VPN Panels (14) & Payment Gateways (12)

### VPN Panels
`Guard (Erfjab)` · `Marzban` · `Marzneshin` · `Pasarguard` · `3x-ui (Sanaei)` · `Hiddify` · `Rebecca` · `Nexora` · `WGDashboard` · `WG-Mate` · `MikroTik` · `IBSng` · `Mirza Agent` · `Manual Sale`

### Payment Gateways
`TetraPay v1` · `Zarinpal` · `Aqayepardakht` · `IranPay` · `Variza` · `AbanGateway` · `Card-to-Card` · `NOWPayments` · `Plisio` · `CubePay` · `Offline Crypto` · `Telegram Stars`

---

## 📁 Project Architecture (Custom Modules)

```text
mirzabot-store/
├── panels/
│   ├── Api/guard.php              # Guard (Erfjab) REST API client & token cache
│   ├── Drivers/Guard.php          # GuardPanelDriver extending BasePanelDriver
│   └── PanelRegistry.php          # Registers 'guard' => 'Guard'
├── payment/
│   ├── tetrapay_client.php        # TetraPay v1 client & HMAC-SHA256 verifier
│   ├── tetrapay.php               # Return callback URL + authoritative verify
│   └── tetrapay_webhook.php       # Signed webhook receiver (payment.paid)
├── shop/
│   ├── schema.php                 # Auto-creates shop_* MySQL tables
│   ├── i18n.php                   # 5-language dictionary (fa/en/ar/ru/zh)
│   ├── supplier_client.php        # External supplier sync & auto-ordering
│   ├── service.php                # Atomic purchases, refunds, recovery, API keys
│   └── bot_handler.php            # User Shop & Admin Shop Telegram handlers
├── shop_api/
│   ├── v1.php                     # Reseller REST API (X-API-Key)
│   └── .htaccess                  # Apache rewrite for /shop_api/v1/*
├── cronbot/
│   └── sync_suppliers.php         # Periodic supplier stock & price sync
├── lang/
│   └── ar.php                     # Arabic language pack
└── docs/
    ├── README.fa.md               # Persian documentation
    ├── README.ar.md               # Arabic documentation
    ├── README.ru.md               # Russian documentation
    └── README.zh.md               # Chinese documentation
```

---

## 🚀 Installation Guide

### Requirements
- **OS:** Ubuntu 22.04 / 24.04 or Debian 12 / 13
- **Runtime:** PHP 8.4+ / 8.5+ with `curl`, `pdo_mysql`, `mbstring`, `json`, `gd`
- **Database:** MySQL 8.0+ or MariaDB 10.6+
- **Web Server:** Apache (with `mod_rewrite` + `AllowOverride All`) or Nginx + HTTPS (SSL)

### Step 1: Clone & Install Dependencies
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/html/mirzabot
cd /var/www/html/mirzabot
composer install --no-dev
```

### Step 2: Configure `config.php`
Edit `config.php` and set your MySQL credentials (`dbname`, `usernamedb`, `passworddb`), Telegram `APIKEY` (bot token), `adminnumber` (admin Telegram ID), and `domainhosts` (your domain without `https://`).

### Step 3: Initialize Database & Webhook
1. Visit `https://<your-domain>/table.php` once to initialize MirzaBot tables (all `shop_*` tables are auto-created automatically on first request).
2. Set your Telegram webhook:
   ```bash
   curl "https://api.telegram.org/bot<BOT_TOKEN>/setWebhook?url=https://<your-domain>/index.php"
   ```

### Step 4: Nginx Security & Rewrite Rules (Only if using Nginx instead of Apache)
Because `.htaccess` files are ignored by Nginx, add these rules inside your `server {}` block if deploying on Nginx:
```nginx
# Block sensitive directories and files
location ~ ^/(install|storage|db|lang|vendor)/ { deny all; return 403; }
location ~ ^/cronbot/(?!run\.php$).*\.php$ { deny all; return 403; }
location = /api/utils.php { deny all; return 403; }
location ~* \.(json|sql|zip|txt|sh|lock|log)$ { deny all; return 403; }
location ~ /\.git { deny all; return 404; }

# Rewrite Reseller REST API routes
location /shop_api/v1/ {
    rewrite ^/shop_api/v1/(.*)$ /shop_api/v1.php?route=$1 last;
}
```

### Step 5: Cron Jobs
Add MirzaBot's standard cron plus the supplier sync job (`crontab -e`):
```cron
* * * * * php /var/www/html/mirzabot/cronbot/run.php >/dev/null 2>&1
*/5 * * * * php /var/www/html/mirzabot/cronbot/sync_suppliers.php >/dev/null 2>&1
```

---

## ⚙️ Configuration Walkthrough

### 1. Adding Guard (Erfjab) Panel
1. Open Admin Panel → **Add Panel** → choose **`Guard (Erfjab)`**.
2. Enter your panel URL (e.g., `https://core.example.com`), admin username, and admin password.
3. Optional: Use **Set Protocol / Inbound** with an existing Guard username to bind specific Guard `services` IDs to the panel (otherwise all panel services are assigned automatically).

### 2. Setting Up TetraPay v1 Gateway
1. Open Admin Panel → **Payment Gateways** → **`💳 TetraPay`**.
2. Set **TetraPay API Key** (Bearer token) and **Webhook Secret** (`whsec_...`).
3. In your TetraPay dashboard, set the webhook URL to:
   ```text
   https://<your-domain>/payment/tetrapay_webhook.php
   ```
4. Configure **Min/Max Amount** (in Toman — automatically converted to Rials ×10 for TetraPay API), **Cashback %**, and toggle **Sandbox** for testing before going live.

### 3. Managing the Multi-Product Shop
Open **`🏪 مدیریت فروشگاه`** in the Admin Panel:
- **➕ Add Category:** Create product categories.
- **📦 Add Product:** Format: `category_id | Name | Price (Toman) | stock or manual | Description`
- **📥 Bulk Charge Stock:** Line 1 = `product_id`, followed by one account/key/license per line.
- **⏳ Manual Orders:** View pending manual orders and click **✅ Fulfill & Deliver** (sends your message to buyer) or **❌ Cancel & Refund** (refunds buyer's wallet automatically).
- **🔗 Add External Supplier:** Format: `Name | Base URL | API Key | Exchange Rate | percent or fixed | Markup Value`

---

## 🔌 Reseller REST API (`shop_api/v1`)

All endpoints require the header:
```http
X-API-Key: SHOP_<user_api_key>
```

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/shop_api/v1/me` | Account ID, username, and current wallet balance |
| `GET` | `/shop_api/v1/products` | Active products with live prices and stock counts |
| `POST` | `/shop_api/v1/order` | Place an order and receive instant delivery |
| `GET` | `/shop_api/v1/orders` | List last 50 orders |
| `GET` | `/shop_api/v1/order/{code}` | Fetch/recover a specific order by code (`SHP-...`) |
| `GET` | `/shop_api/v1/stats` | Total orders, completed orders, and total spent |

### Example Requests
```bash
# 1. Check balance
curl -H "X-API-Key: SHOP_xxxx" https://<your-domain>/shop_api/v1/me

# 2. List products
curl -H "X-API-Key: SHOP_xxxx" https://<your-domain>/shop_api/v1/products

# 3. Place an order
curl -X POST https://<your-domain>/shop_api/v1/order \
  -H "X-API-Key: SHOP_xxxx" \
  -H "Content-Type: application/json" \
  -d '{"product_id": 1, "quantity": 1}'
```

**Example `POST /shop_api/v1/order` Response (`201 Created`):**
```json
{
  "order_id": "SHP-9F3A21C0",
  "product_name": "Premium Digital Key",
  "quantity": 1,
  "total_price": 150000,
  "status": "completed",
  "delivery": "XXXX-YYYY-ZZZZ"
}
```

---

## 🙏 Credits & License

- Built upon the open-source [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) project. Full credit to the original MirzaBot authors and contributors.
- Released under the **GNU Affero General Public License v3.0 (AGPL-3.0)** — see [LICENSE](LICENSE).
