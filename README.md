<div align="center">

# 🚀 MirzaBot Store

**Hybrid Automated VPN (14 Panels) & Multi-Product Digital Store Telegram Bot + 5-Language Web Admin Panel**

*Official community fork of [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — hardened, optimized, and extended with Guard & PasarGuard drivers, TetraPay v1, Digital Store & Supplier API Sync, 30-Feature Smart Commerce OS, Privacy-Hardened Status Page, Visual Flowchart Studio, and `mirzastore` CLI Manager.*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](docs/README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](docs/README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](docs/README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](docs/README.zh.md)

[![Live Docs](https://img.shields.io/badge/Live%20Docs-GitHub%20Pages-E11D48.svg)](https://dramirzz.github.io/mirzabot-store/)
[![QuickStart EN](https://img.shields.io/badge/QuickStart-EN-0F172A.svg)](docs/QUICKSTART.en.md)
[![راهنمای نصب فارسی](https://img.shields.io/badge/QuickStart-فارسی-0F172A.svg)](docs/QUICKSTART.fa.md)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPLv3-blue.svg)](LICENSE)

</div>

---

## ⚡ 1. One-Line Automated Installation

Supported OS: **Ubuntu 22.04 / 24.04 / 26.04** and **Debian 12 / 13** (minimum 1 GB RAM, root access).

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

### What the Interactive Wizard Does Step-by-Step
1. **Port Conflict Detection:** Checks whether ports `80` or `443` are already used (e.g., by Xray/VPN panels). Automatically recommends **Cloudflare Proxied + Origin Port `9443`** (with Cloudflare-only IP allowlist) or direct **Let's Encrypt SSL on Port `443`**.
2. **Domain & Optional Isolated Status Page:** Prompts for your main bot/panel domain (e.g. `storebot.example.com`) and an optional isolated public status domain (e.g. `status.example.com` where `/panel/*` returns `404`).
3. **Live Bot Token Verification:** Validates your `@BotFather` token directly against Telegram's `getMe` API and auto-detects `@your_bot`.
4. **Full Stack & Database Setup:** Installs Apache2, MariaDB, PHP 8.4/8.5, `php-apcu`, `OPcache` tuning (`pcre.jit=0`), and Composer; creates the database, runs all migrations (`001`–`037`), generates a dedicated `$panel_enc_key` for `AES-256-GCM`, and creates your Argon2id web admin account.
5. **Webhook & Cron:** Registers the Telegram webhook with the official `X-Telegram-Bot-Api-Secret-Token` header (never exposed in URLs/logs), installs the 1-minute cron dispatcher, and links `/usr/local/bin/mirzastore`.

---

## 🎛 2. Server Control Panel (`mirzastore` CLI — x-ui Style)

Run **`mirzastore`** anywhere on your server to open the interactive 12-option management console:

```bash
mirzastore
```

| Menu / Subcommand | Command | Description |
|---|---|---|
| `[1]` Install / Re-configure | `mirzastore install` | Run the full step-by-step setup wizard |
| `[2]` Zero-Downtime Update | `mirzastore update` | Pull latest GitHub `main`, run migrations, preserve `config.php` |
| `[3]` Health Check & Doctor | `mirzastore doctor` | PHP lint (all files), HTTPS, `.htaccess` `403`, webhook & live VPN panel probe |
| `[4]` Restart Services | `mirzastore restart` | Cleanly restart MariaDB & Apache2 |
| `[5]` Reset Panel Password | `mirzastore password` | Set or auto-generate a strong `Argon2id` admin password |
| `[6]` Change Bot Token | `mirzastore token` | Safe bot switchover (pins `$panel_enc_key`, updates `config.php` & webhook) |
| `[7]` Instant Backup | `mirzastore backup` | Create gzipped MariaDB dump + `config.php` backup in `/root/mirzastore-backups` |
| `[8]` Restore Backup | `mirzastore restore` | Import `.sql`, `.sql.gz`, or encrypted **DD-Bot Pro `.zip`** backups |
| `[9]` Cron Runner & Status | `mirzastore cron` | Execute `cronbot/run.php` immediately and show per-job `duration_ms` |
| `[10]` Live Logs | `mirzastore logs` | Tail Apache error/access logs or PHP bot `error_log` |
| `[11]` Security Hardening | `mirzastore harden` | Re-apply PHP/APCu tuning, Cloudflare allowlist & webhook `secret_token` |
| `[12]` Uninstall | `mirzastore uninstall` | Cleanly remove app files, vhosts & cron (preserves DB for safety) |

---

## 🌟 3. Complete Feature Overview

### 🛡 VPN Automation (14 Panel Drivers)
`PasarGuard` · `Guard (Erfjab)` · `Marzban` · `Marzneshin` · `3x-ui (Sanaei)` · `Hiddify` · `Rebecca` · `Nexora` · `WGDashboard` · `WG-Mate` · `MikroTik` · `IBSng` · `Mirza Agent` · `Manual Sale`

- Supports **subcategories** (`parent_id`), **automatic multi-duration picker** (1/2/3/6-month selector before volume), **fractional volumes** (e.g. `0.125 GB`), **custom-volume GB plans**, **per-category sales modes** (`active`, `renew_only`, `new_users_only`, `paused` with parent inheritance), **per-category change-location toggle**, **cross-panel renewal**, and **generic multi-category free test sub-menus** (automatically shown for any panel that has parent categories with subcategories) + **per-panel / per-category test quotas** (`core/TestQuotaManager.php`).
- **Full Service-to-Service Converter (`core/ServiceConverter.php`):** Lets users convert remaining pro-rata value of any active service to another panel/plan with admin-configurable conversion fee (`convert_fee_pct`, default `5%`), per-day time pricing (`convert_day_price`, default `500 Toman/day`), exact fractional GB calculation, and atomic create-before-delete safety.
- **Node Health Guard:** Auto-pauses a VPN panel after 3 consecutive health-check failures and auto-resumes when recovered.

### 🎁 9 Creative Customer Experience & Growth Features (5 Languages: `fa/en/ar/ru/zh`)
- **Weighted No-Lose Reward Box (`core/CustomerDelightService.php`):** Automatically awarded after paid orders; rolls weighted prizes across discount codes (`5%–25%` auto-created in `discountsell`), bonus GB (`+1..+5 GB`), and wallet credit — all configurable via bot & web admin panels and logged to a dedicated `rewardreport` forum topic.
- **Smart Volume Depletion Forecast & Monthly Recap:** Tracks usage velocity (`service_usage_samples`) to estimate days remaining and generate 1-tap monthly recaps.
- **Live ISP Speed Pulse & Per-Service SLA Guarantee Certificates (`core/SlaGuarantee.php`):** Users submit 1-tap ISP speed ratings tied directly to their panel/service, feeding live per-panel & per-service SLA transparency certificates + outage-linked SLA credit evaluation (`cronbot/sla_guard.php`).
- **1-Tap Error & Link Scanner, Ready-to-Forward Gift Card, Travel Freeze, 2-Person Group Buy & Family Pool:** Instant connection diagnostics, shareable gift/beginner cards, temporary subscription freeze/auto-unfreeze, 2-person cashback group links, and shared family sub-accounts.
- **Active Multi-Stage Conversion & Win-Back Engine (`core/ConversionEngine.php`):** Runs every 10 minutes during daytime/evening hours (`10:00–23:30 IRST`) in all 5 user languages across abandoned checkouts, 2-stage test-to-paid follow-ups (`1.5h` + `24h`), 2-stage expired-customer win-back (`1d` + `5d`, with live panel expiry verification to prevent false nudges), unused wallet reminders, and post-purchase ISP micro-surveys — with automatic blocked-user queue unblocking (`403` safe) and nightly ROI attribution reports (including renewals).
- **Reusable Promo Deep-Link Campaigns (`?start=promo_<CODE>`) & Automated Channel Retention (`cronbot/channel_retention.php`):** Launch trackable promo links with auto-expiry, nightly channel gift-code drops, weekly random channel giveaways, configurable welcome join gift (`initial_join_gift`), and fixed or percentage referral commissions.

### 🛒 Multi-Product Digital Store & External Supplier API
- Shared unified wallet (`user.Balance`) between VPN and Digital Store.
- **Instant Stock Auto-Delivery** (`SELECT ... FOR UPDATE` atomic locking) + **Manual Fulfillment** (admin approve/refund) + **Order Recovery** (`SHP-...`).
- **Generic External Supplier Sync:** Connect external `/api/v1/*` digital suppliers with live online USD/USDT exchange rate sync (with fallback alert to admin), `%` or fixed profit markup, masked supplier names, and automatic user refund if upstream ordering fails.

### 🧠 Smart User Hub & Privacy-Hardened Status Page
- **User Tools Hub (`📡 Network Radar & Tools`):** Live Country Internet Outage Radar (IODA v2 telemetry for 4 major operators + affected provinces + 3-step recovery guide + 1-tap Support), 3-question offline **Smart Plan Concierge**, **Account Merge OTP** (`/merge`), **Gift Subscriptions**, and Payment Support.
- **Per-Subscription UX & Security:** Color-coded My Services list (🟢 active first, 🔴 expired/out-of-data), live panel device telemetry (`sub_last_user_agent`, `online_at`, `sub_updated_at`), `🚨 Not My Device (Emergency Reset)`, `🔄 Auto-Renew`, and `🔄 Convert Service`.
- **Channel Post Builder (`core/ChannelPostBuilder.php`):** Compose text/photo/video channel posts with Telegram Bot API 9.4 colored inline buttons (`success`/`primary`/`danger`) and deep links (`?start=usertest`, `?start=buy`, `?start=help`) directly from the admin bot menu.
- **Isolated Status Domain (`status.example.com`):** Displays qualitative connectivity bands only (🟢 Stable / 🟡 Fluctuating / 🔴 Disrupted) with **zero** panel names, server types, online user counts, percentages, or latency numbers; `/panel/*` returns `404`.

### 🎨 5-Language Web Admin Panel & Visual Flowchart Studio
- Full **5-language support** (`en`, `fa`, `ar`, `ru`, `zh`) with RTL/LTR layouts, Obsidian & Crimson theme, zero external CDNs, and **13 GPU-composited micro-animations** (`motion.css` + `motion.js`: button press, sliding tab pill, KPI counters, expanding cards, magnetic buttons, mouse spotlight, icon morphing, expanding pills, slide direction, FLIP table sorting, drag & drop, interruptible WAAPI, and animated undo toast).
- **Visual Flowchart Studio (`panel/flow.php`):** Zero-reload interactive tree diagram of your entire bot & shop — live edit labels, Telegram button colors, visibility toggles, create/delete categories, subcategories, VPN plans, and digital products in place.
- **Unified 5-Page Feature Toggles:** All 16 new smart/automation switches and 8 new crons are synchronized 1:1 across the Telegram Admin Menu (`1/5`–`5/5`), Web Panel (`panel/bot_control.php`), bot runtime, and `cronbot/run.php`.

### 💳 12 Payment Gateways & Atomic Delivery
`TetraPay v1` · `Zarinpal` · `Aqayepardakht` · `IranPay` · `Variza` · `AbanGateway` · `Card-to-Card` · `NOWPayments` · `Plisio` · `CubePay` · `Offline Crypto` · `Telegram Stars`
- `payment_report.delivery_status` (`pending` → `claiming` → `queued` → `done`/`refunded`) guarantees **zero double-deliveries** and includes an **Automatic Panel-Outage Delivery Queue** (`cronbot/retry_delivery.php`): if a VPN panel is temporarily unreachable after payment, orders are queued for up to 30 smart-backoff retries (with automatic full wallet refund if still unreachable and status logs in a dedicated `delivery_queue` topic).
- **AI Vision OCR Anti-Fraud + Automagen SMS Relay Auto-Approval (`api/sms_relay.php` + `core/ReceiptAutoMatcher.php`):** Optional Gemini Vision receipt OCR with duplicate tracking-code fraud detection and bank SMS cross-verification, 1-click import for `automagen-ab/sms-relay`, collision-free micro-offset (`+100..+800 Toman`), TetraPay v1 automatic min/max range sync, and expandable `ℹ️ More Info` group receipt inspection (edits receipt cards in-place on late SMS auto-approval).
- **Bulk Plan Editor (`panel/product.php`):** Migrate or clone plans between panels and adjust prices by `%`, `±delta`, or fixed amount with rounding & live preview.

---

## 🔒 4. Security & Performance Architecture

| Layer | Implementation |
|---|---|
| **Webhook Auth** | Two-layer fail-fast guard in `index.php`: official Telegram IP CIDR check (Cloudflare-aware) + `X-Telegram-Bot-Api-Secret-Token` (`hash_equals`) before loading heavy modules. |
| **At-Rest Secrets** | `marzban_panel.password_panel` encrypted with `AES-256-GCM` (`mgcm:v1:`) using a dedicated `$panel_enc_key` in `config.php` (`chmod 640`). |
| **Origin Isolation** | Apache port `9443` restricted to Cloudflare IPv4/IPv6 CIDRs only (no conflict with Xray on `80/443`). |
| **Web Hardening** | Argon2id admin passwords, per-IP login rate limiting, `HttpOnly + SameSite=Lax` sessions, `_csrf` on all POST forms, SSRF private-IP blocking, `.htaccess` `HTTP 403` on `/db/`, `/core/`, `/shop/`, `/panels/`, `/cronbot/`, `/storage/`, `/vendor/`, `/config.php`, `/.git/`. |
| **Performance** | `OPcache` (128 MB) + `APCu` shared-memory cache (64 MB) for `config_all()` with instant invalidation on `config_set()`, 5 composite DB indexes (Migration `031`), and 10s cURL / 15s socket timeout caps in `cronbot/run.php`. |

---

## 🔄 5. Zero-Downtime Migration from DD-Bot Pro

1. Install MirzaBot Store on your server using a temporary test bot and verify panels/products.
2. Export a fresh encrypted backup `.zip` from DD-Bot Pro and import it via `mirzastore restore` (or `panel/backup.php`).
3. Re-enter plaintext panel passwords once in `panel/panels.php` (DD-Bot exports them encrypted with its own private `enc:` key — our drivers automatically block `enc:` to prevent failed login lockouts, and encrypt your real passwords with `AES-256-GCM`).
4. In `@BotFather`, run **Revoke current token** on your main bot, then run `mirzastore token` and paste the new token — all users stay on the exact same `@username` with zero downtime.

---

## 🔌 6. Reseller REST API (`shop_api/v1.php`)

Authenticate with `X-API-Key: <YOUR_KEY>` (stored as `sha256:` in DB; supports `Idempotency-Key` header):

| Endpoint | Purpose |
|---|---|
| `GET /shop_api/v1.php/me` | Account profile, reseller tier & wallet balance |
| `GET /shop_api/v1.php/products` | Active products, prices & live stock |
| `POST /shop_api/v1.php/order` | Place order (supports `coupon_code` & `Idempotency-Key`) |
| `GET /shop_api/v1.php/orders` / `/order/{id}` | Order history & delivered payload |
| `POST /shop_api/v1.php/voucher/redeem` | Redeem wallet gift voucher |
| `GET /shop_api/v1.php/stats` | Reseller sales statistics |

---

## 📄 License & Credits
- Official fork of [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot), released under **AGPL-3.0**.
- Full bilingual documentation: **[https://dramirzz.github.io/mirzabot-store/](https://dramirzz.github.io/mirzabot-store/)**
