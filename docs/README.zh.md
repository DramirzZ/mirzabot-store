<div align="center">

# 🚀 MirzaBot Store — 混合型 VPN 与数字商品 Telegram 商城机器人

*基于 [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) 的官方 Fork — 扩展 Guard (Erfjab) 面板驱动、TetraPay v1 支付网关、多品类数字商城、分销商 REST API、外部供应商同步及 5 国语言支持*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)

</div>

---

## ✨ 核心特性

- **🛡️ Guard (Erfjab) 面板驱动：** 原生驱动 (`panels/Drivers/Guard.php`)，支持自动 Token 刷新、创建/查询/续费/加流量/延时长/重置流量/重置订阅/启停及删除。
- **💳 TetraPay v1 支付网关：** 支持下单、服务端权威校验 (`POST /payments/{token}/verify`)、`HMAC-SHA256` 签名 Webhook 以及 Sandbox / Production 切换。
- **🛒 多品类数字商品商城 (`shop/`)：**
  - 与 VPN 共享同一钱包余额。
  - **库存自动秒发 (`stock`)：** 数据库行锁 (`FOR UPDATE`) 防止超卖。
  - **人工发货 (`manual`)：** 管理员一键交付或自动退款。
  - **订单记录与找回 (`Order History` / `Recover Order`)。**
  - **外部供应商 API 同步：** 支持汇率换算与百分比/固定加价，失败自动退款。
- **🔑 分销商 REST API (`shop_api/v1`)：** 通过 `X-API-Key` 调用 `/me`、`/products`、`/order`、`/orders`、`/order/{code}`、`/stats`。
- **🌍 5 种语言：** 中文、英语、波斯语、阿拉伯语、俄语。

## 🚀 快速部署
```bash
git clone https://github.com/DramirzZ/mirzabot-store.git /var/www/html/mirzabot
cd /var/www/html/mirzabot
composer install --no-dev
```
1. 在 `config.php` 中配置数据库、机器人 Token、域名与管理员 ID。
2. 访问 `https://<domain>/table.php` 初始化数据库表，并将 Telegram Webhook 设置为 `https://<domain>/index.php`。
3. 添加定时任务：
   ```cron
   * * * * * php /var/www/html/mirzabot/cronbot/run.php >/dev/null 2>&1
   */5 * * * * php /var/www/html/mirzabot/cronbot/sync_suppliers.php >/dev/null 2>&1
   ```
4. 在后台管理中添加 **`Guard (Erfjab)`** 面板、配置 **`💳 TetraPay`**（Webhook 地址：`/payment/tetrapay_webhook.php`），并在 **`🏪 مدیریت فروشگاه`** 管理商品。

## 📄 开源协议
基于 [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot)，遵循 **GPL-3.0** 协议开源。
