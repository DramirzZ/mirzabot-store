<div align="center">

# 🚀 MirzaBot Store — Гибридный Telegram-бот для продажи VPN и цифровых товаров

*Официальный форк [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — с драйвером панели Guard (Erfjab), шлюзом TetraPay v1, магазином цифровых товаров, REST API для реселлеров и поддержкой 5 языков*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)

</div>

---

## ✨ Ключевые возможности

- **🛡️ Панель Guard (Erfjab):** полный драйвер (`panels/Drivers/Guard.php`) — создание, чтение, продление, докупка трафика/времени, сброс трафика, отзыв ссылки, включение/отключение и удаление.
- **💳 Платёжный шлюз TetraPay v1:** `POST /payments`, серверная верификация `POST /payments/{token}/verify`, подпись вебхуков `HMAC-SHA256` и переключение Sandbox / Production.
- **🛒 Магазин цифровых товаров (`shop/`):**
  - Единый кошелёк для VPN и цифровых товаров.
  - **Мгновенная автовыдача (`stock`)** с транзакционной блокировкой (`FOR UPDATE`).
  - **Ручная обработка (`manual`)** с кнопками выдачи и возврата средств для админа.
  - **История и восстановление заказов (`Order History` / `Recover Order`).**
  - **Внешние поставщики API:** синхронизация остатков и цен с курсом валюты и процентной/фиксированной наценкой.
- **🔑 REST API для реселлеров (`shop_api/v1`):** заголовок `X-API-Key` — `/me`, `/products`, `/order`, `/orders`, `/order/{code}`, `/stats`.
- **🌍 5 языков:** Русский, Английский, Персидский, Арабский, Китайский.

## 🚀 Быстрая установка
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/html/mirzabot
cd /var/www/html/mirzabot
composer install --no-dev
```
1. Заполните `config.php` (БД, токен бота, домен, ID администратора).
2. Откройте `https://<domain>/table.php` и установите Telegram webhook на `https://<domain>/index.php`.
3. Добавьте cron-задачи:
   ```cron
   * * * * * php /var/www/html/mirzabot/cronbot/run.php >/dev/null 2>&1
   */5 * * * * php /var/www/html/mirzabot/cronbot/sync_suppliers.php >/dev/null 2>&1
   ```
4. В админ-панели бота добавьте **`Guard (Erfjab)`**, настройте **`💳 TetraPay`** (webhook: `/payment/tetrapay_webhook.php`) и управляйте товарами через **`🏪 مدیریت فروشگاه`**.

## 📄 Лицензия
Основано на [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot), лицензия **GPL-3.0**.
