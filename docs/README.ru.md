<div align="center">

# 🚀 MirzaBot Store

**Гибридный Telegram-бот для автоматической продажи VPN (14 панелей) и цифровых товаров + 5-язычная веб-панель управления**

*Официальный форк [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) — усиленная безопасность, оптимизация производительности, драйверы PasarGuard и Guard, платёжный шлюз TetraPay v1, магазин с API-поставщиками, 30 умных функций, изолированная статус-страница и CLI-панель `mirzastore`.*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)

[![Онлайн-документация](https://img.shields.io/badge/Live%20Docs-GitHub%20Pages-E11D48.svg)](https://dramirzz.github.io/mirzabot-store/)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPLv3-blue.svg)](../LICENSE)

</div>

---

## ⚡ 1. Автоматическая установка в одну строку

Поддерживаемые ОС: **Ubuntu 22.04 / 24.04 / 26.04** и **Debian 12 / 13** (от 1 ГБ RAM, права `root`).

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

### Что делает мастер установки шаг за шагом:
1. **Автообнаружение занятых портов:** проверяет порты `80` и `443` (например, если работает Xray) и предлагает режим **Cloudflare Origin Port (`9443`)** с ограничением только на IP Cloudflare либо **Let's Encrypt (`443`)**.
2. **Проверка токена Telegram:** проверяет токен `@BotFather` через `getMe` и определяет `@username` бота.
3. **Полная настройка стека и БД:** устанавливает Apache2, MariaDB, PHP 8.4/8.5, `php-apcu`, `OPcache` (`pcre.jit=0`) и Composer; создаёт БД, запускает все миграции (`001`–`031`), генерирует `$panel_enc_key` (`AES-256-GCM`) и администратора с паролем `Argon2id`.
4. **Вебхук и Cron:** регистрирует вебхук с заголовком `X-Telegram-Bot-Api-Secret-Token`, настраивает минутный cron и устанавливает команду `mirzastore`.

---

## 🎛 2. Консоль управления сервером (`mirzastore` — в стиле x-ui)

Выполните **`mirzastore`** в терминале сервера для открытия интерактивного меню из 12 пунктов:

```bash
mirzastore
```

- `mirzastore status` — статус Apache, MariaDB, PHP, домена, коммита и RAM.
- `mirzastore doctor` — полная диагностика (PHP Lint всех файлов, HTTPS, `.htaccess` `403`, вебхук и живая проверка VPN-панелей).
- `mirzastore update` — обновление с GitHub без простоя и с сохранением `config.php`.
- `mirzastore token` — безопасная смена токена бота (с сохранением шифрования паролей панелей).
- `mirzastore password` — сброс пароля веб-панели (`Argon2id`).
- `mirzastore backup` / `mirzastore restore` — мгновенный бэкап и восстановление (`.sql`, `.sql.gz`, зашифрованные `.zip` от **DD-Bot Pro**).

---

## 🌟 3. Ключевые возможности

- **14 драйверов VPN-панелей:** `PasarGuard`, `Guard (Erfjab)`, `Marzban`, `Marzneshin`, `3x-ui`, `Hiddify`, `Rebecca`, `Nexora`, `WGDashboard`, `WG-Mate`, `MikroTik`, `IBSng`, `Mirza Agent`, ручная продажа. Поддержка подкатегорий, дробных объёмов (`0.125 GB`), произвольного объёма (цена за 1 ГБ) и изолированных тестовых аккаунтов.
- **Магазин цифровых товаров и API-поставщики:** единый баланс кошелька, атомарная автовыдача со склада (`SELECT ... FOR UPDATE`), онлайн-курс валют, процентная/фиксированная наценка и скрытие названий внешних поставщиков.
- **Умный центр пользователя и приватная статус-страница:** радар сбоев интернета (IODA + OONI), умный подбор тарифа, телеметрия устройств и кнопка экстренного сброса ссылки (`Revoke_sub`), автопродление, слияние аккаунтов по OTP, а также изолированный домен статуса без раскрытия имён панелей и числа онлайн-пользователей.
- **5-язычная веб-панель + 13 GPU-микроанимаций:** `en`, `fa`, `ar`, `ru`, `zh`, визуальный редактор дерева меню (`panel/flow.php`) без перезагрузки страницы, единое 5-страничное меню переключателей в Telegram, синхронизированное с веб-панелью и cron-диспетчером.
- **12 платёжных шлюзов с атомарной доставкой:** защита от повторной выдачи через `payment_report.delivery_status`.

---

## 🔒 4. Безопасность и производительность
- **Двухуровневая защита вебхука:** проверка официальных CIDR Telegram (с поддержкой Cloudflare) + заголовок `X-Telegram-Bot-Api-Secret-Token` до загрузки тяжёлых модулей (`HTTP 403` для поддельных запросов).
- **Шифрование секретов панелей:** `AES-256-GCM` (`mgcm:v1:`) с выделенным ключом `$panel_enc_key` в `config.php`.
- **Изоляция внутренних путей:** `HTTP 403` в `.htaccess` на `/db/`, `/core/`, `/shop/`, `/panels/`, `/cronbot/`, `/storage/`, `/.git/`, `/config.php` и доступ к порту `9443` только с IP Cloudflare.
- **Оптимизация:** `OPcache` (128 МБ) + общий кэш `APCu` (64 МБ) для `config_all()`, 5 составных индексов БД (миграция `031`) и таймауты cURL/сокетов в `cronbot/run.php`.

---

## 📄 Лицензия
Официальный форк [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) под лицензией **AGPL-3.0**. Полная документация: **[https://dramirzz.github.io/mirzabot-store/](https://dramirzz.github.io/mirzabot-store/)**
