<div align="center">

# 🚀 MirzaBot Store

**混合自动化 VPN（14 种面板）与多品类数字商品 Telegram 机器人 + 5 语言 Web 管理面板**

*[mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) 的官方社区分支 — 全面安全加固与性能优化，集成 PasarGuard 与 Guard 驱动、TetraPay v1 网关、数字商店与外部供应商 API 同步、30 项智能商业功能、隐私隔离状态页及 `mirzastore` 命令行管理面板。*

[![English](https://img.shields.io/badge/lang-English-blue.svg)](../README.md)
[![فارسی](https://img.shields.io/badge/lang-فارسی-green.svg)](README.fa.md)
[![العربية](https://img.shields.io/badge/lang-العربية-brightgreen.svg)](README.ar.md)
[![Русский](https://img.shields.io/badge/lang-Русский-red.svg)](README.ru.md)
[![中文](https://img.shields.io/badge/lang-中文-yellow.svg)](README.zh.md)

[![在线文档](https://img.shields.io/badge/Live%20Docs-GitHub%20Pages-E11D48.svg)](https://dramirzz.github.io/mirzabot-store/)
[![License: AGPL v3](https://img.shields.io/badge/License-AGPLv3-blue.svg)](../LICENSE)

</div>

---

## ⚡ 1. 一键自动化安装

支持系统：**Ubuntu 22.04 / 24.04 / 26.04** 与 **Debian 12 / 13**（最低 1 GB 内存，`root` 权限）。

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
```

### 交互式向导自动完成以下步骤：
1. **自动端口冲突检测：** 自动检测 `80` / `443` 是否被占用（如 Xray 节点），智能推荐 **Cloudflare 回源端口 `9443`**（仅放行 Cloudflare IP）或直接 **Let's Encrypt (`443`)**。
2. **实时验证机器人 Token：** 直接通过 Telegram `getMe` 接口校验 `@BotFather` Token 并获取机器人用户名。
3. **全栈环境与数据库初始化：** 自动安装 Apache2、MariaDB、PHP 8.4/8.5、`php-apcu`、`OPcache` 调优（`pcre.jit=0`）与 Composer，执行全部迁移（`001`–`037`），生成独立加密密钥 `$panel_enc_key`（`AES-256-GCM`）及 `Argon2id` 强密码管理员账号。
4. **安全 Webhook 与定时任务：** 使用官方 `X-Telegram-Bot-Api-Secret-Token` 请求头注册 Webhook，配置分钟级定时任务，并安装全局命令 `mirzastore`。

---

## 🎛 2. 服务器命令行管理面板（`mirzastore` — 类 x-ui 风格）

在服务器任意位置输入 **`mirzastore`** 即可呼出 12 项交互式管理菜单：

```bash
mirzastore
```

- `mirzastore status` — 查看 Apache、MariaDB、PHP、域名、Git 版本与内存占用。
- `mirzastore doctor` — 一键全面体检（全仓 PHP Lint、HTTPS、`.htaccess` `403` 防护、Webhook 与 VPN 面板实时连通性）。
- `mirzastore update` — 零停机从 GitHub 拉取更新并自动执行迁移（完整保留 `config.php`）。
- `mirzastore token` — 安全切换机器人 Token（保持面板加密密钥不受影响并重设 Webhook）。
- `mirzastore password` — 重置 Web 面板管理员密码（`Argon2id`）。
- `mirzastore backup` / `mirzastore restore` — 一键备份与恢复（支持 `.sql`、`.sql.gz` 及加密的 **DD-Bot Pro `.zip`** 备份）。

---

## 🌟 3. 核心功能一览

- **14 种 VPN 面板驱动：** `PasarGuard`、`Guard (Erfjab)`、`Marzban`、`Marzneshin`、`3x-ui`、`Hiddify`、`Rebecca`、`Nexora`、`WGDashboard`、`WG-Mate`、`MikroTik`、`IBSng`、`Mirza Agent`、手动发货。支持二级分类、跨面板续费、套餐互转（`core/ServiceConverter.php`）、小数流量（`0.125 GB`）、自定义按 GB 计费套餐、多分类面板自动测试子菜单及分面板/分分类测试配额管理（`core/TestQuotaManager.php`）。
- **9 大创意客户体验功能（全 5 语言）：** 购后必中加权奖励盲盒（`discountsell` 折扣码、赠送 GB 或钱包余额）、智能流量耗尽预测与月度总结、按面板/服务细分的实时 SLA 保障证书与运营商测速投票、1 秒故障与链接诊断、一键转发新手/礼品卡、旅行临时冻结（Travel Freeze）、双人拼团返现（Group Buy）及家庭共享池（`Family Pool`）。
- **多阶段 5 语言转化与老客召回引擎（`core/ConversionEngine.php`）：** 白天时段（`10:00–23:30`）每 10 分钟按用户语言自动触达 — 未完成订单提醒、测试用户 2 阶段转化跟进（`1.5h` + `24h`）、过期老客 2 阶段召回（`1天` + `5天`，含面板实时状态核验防误发）、钱包余额提醒及拉黑用户（`403`）自动防阻塞。支持可复用深链优惠活动（`?start=promo_<CODE>`）、频道每晚礼品码与每周抽奖、新用户欢迎礼及固定/比例邀请返佣。
- **数字商品商店与供应商 API 同步：** 与 VPN 共用统一钱包，支持原子锁自动发卡（`SELECT ... FOR UPDATE`）、实时汇率同步、百分比/固定利润加价、隐藏上游供应商名称及失败自动退款。
- **用户智能工具中心与隐私隔离状态页：** 国家断网雷达（IODA v2）、3 步智能套餐推荐、带彩色按钮的频道发帖编辑器、最近连接设备与「非本人设备一键重置」（`Revoke_sub`）、自动续费、OTP 账号合并，以及独立状态域名（仅展示定性状态，不暴露面板名称、在线人数或延迟）。
- **5 语言 Web 管理面板 + 13 项 GPU 微交互动画：** 完整支持中/英/波斯/阿/俄 5 种语言，无刷新可视化树状流程图编辑器（`panel/flow.php`），Telegram 5 页统一功能开关与 Web 面板及定时任务 1:1 同步。
- **12 种支付网关、断网自动补发队列与 AI 反欺诈 OCR：** 通过 `payment_report.delivery_status` 杜绝重复发货，面板临时离线时自动进入补发队列（最多 30 次智能退避重试，超时自动全额退回钱包）；支持 Gemini Vision 凭据 OCR 与重复流水号防欺诈、Automagen SMS Relay 银行短信自动核销及 TetraPay v1 限额自动同步。

---

## 🔒 4. 安全与性能架构
- **双层 Webhook 鉴权：** 在加载重型模块前先校验 Telegram 官方 IP 段（兼容 Cloudflare）与 `X-Telegram-Bot-Api-Secret-Token` 请求头，伪造请求直接返回 `HTTP 403`。
- **面板凭据静态加密：** 使用 `AES-256-GCM`（`mgcm:v1:`）与独立 `$panel_enc_key` 加密存储 `marzban_panel.password_panel`。
- **内部目录拦截与回源限制：** `.htaccess` 对 `/db/`、`/core/`、`/shop/`、`/panels/`、`/cronbot/`、`/storage/`、`/.git/`、`/config.php` 返回 `403`；Apache `9443` 端口仅允许 Cloudflare IPv4/IPv6 访问。
- **高性能缓存与索引：** `OPcache`（128 MB）+ `APCu` 共享内存缓存（64 MB）+ 5 组数据库复合索引（迁移 `031`）+ 定时任务超时保护。

---

## 📄 开源协议
基于 [mahdiMGF2/mirzabot](https://github.com/mahdiMGF2/mirzabot) 开发，采用 **AGPL-3.0** 协议开源。完整在线文档：**[https://dramirzz.github.io/mirzabot-store/](https://dramirzz.github.io/mirzabot-store/)**
