# 聚统计（JuTongJi） · 看得清爬虫和 AI 的极简私有统计

一套可以完整装进你自己服务器的网站访问统计：**PHP 8 + SQLite，零第三方依赖，单文件数据库**。加一行 JS 就能采集 PV、UV、会话、来源与停留时长；每个访问当场分类，把真人、搜索引擎、AI 爬虫、扫描器**分开统计**——不再把爬虫流量当成"增长"。

> 项目定位不是"轻量版 Matomo"，而是解决一个具体痛点：**2026 年流量里到底有多少是真人、多少是 GPTBot / BytesSpider / 各种扫描器**。别人做极简，我们做"看得清"。

> 🚀 想直接部署？先看 [部署前必改.md](部署前必改.md)（4 处占位符，改完就能跑）。

## 仓库地址

- **GitHub**：https://github.com/sumendala/jutongji
- **Gitee（国内下载更快）**：https://gitee.com/xblockchain/jutongji

> 两个平台代码一致，任选其一。

## 在线看效果

- **官网 / 公开演示**：https://jutongji.com/?utm_source=github&utm_medium=readme&utm_campaign=oss

想先看界面再决定要不要自己装，可以去官网看公开看板；安装问题直接提 issue，也可以发邮件到 **963@aliyun.com**。

---

## 为什么做这个

最近用 AI 做了十多个网站，发出来想知道流量怎么样。用第三方统计用下来，有三个一直别扭的地方：

- **多站要看**：有些统计站需要挨个切换，就算有汇总功能，要么得先配上规则，要么看到的是一个加总数字，想看单站明细还是得来回切。
- **流量不准**：访问日志里全是 GPTBot、BytesSpider、各种扫描器，第三方统计基本是把它们过滤掉让数字好看，想知道今天涨的是人是机器、各占多少，不给分开。
- **数据不在自己手里**：脚本挂在别人域名下，流量数据也存在别人服务器上，统计代码被动手脚的事站长圈担心不是一天两天了。

所以自己做了一个：**聚统计**——装在自己服务器上的网站访问统计，十几个站一个后台全看；每次访问当场分类，真人 / 搜索引擎 / AI 爬虫 / 扫描器分开算；脚本和数据库都在自己机器，数据不出内网。开发过程中拿 nginx 日志和 JS 埋点对拍了一周，口径对得上才开源。

设计上坚持三点：

- **私有化优先**：不注册平台账号，服务端整套部署到你自己的机器。采集、存储、看板全走你的网络。
- **离线可审计**：分类规则是源码里一个纯文本 JSON，本地匹配，不联网、不调第三方、不需要 AI。
- **诚实口径**：日志侧没有的指标显示「—」，不用 0 或 100% 冒充；日志与埋点两套数据默认不相加，只在"全部"视图里对拍。

## 功能一览

| 能力 | 说明 |
|---|---|
| 基础指标 | PV / UV / IP / 会话 / 停留时长 / 跳出率 / 实时在线 |
| 维度 | 来源、设备、地域（国家/省份/城市，离线 IP 库推断）、页面路径 |
| **访客类型分类** | **6 类：真人 / 搜索引擎 / AI / 扫描器 / 工具 / 其他，采集当场分类，默认只看真人** |
| 双数据源 | JS 埋点为主 + nginx 日志导入补齐历史，可分别查看与对拍 |
| 多站点 | 一个后台管理多个站点，总览 + 单站下钻 |
| 隐私 | 明文 IP 不落盘（只写哈希与离线库推断的地域）；无第三方 SDK / CDN |
| 数据自主 | SQLite 单文件，备份迁移就是一个文件；留存窗口默认 90 天按站点可配，到期清理由 `tools/maintenance.py` 完成（开源版未内置该脚本，见下方说明） |
| 导出 | CSV 导出，接口无外部依赖 |

## 它不能做什么（诚实边界）

- **不能识别伪装成真人的刷量**。分类靠 UA / URL 自报家门 + 客户端辅助信号；刷量脚本把 UA 改成普通 Chrome 就能混过去。系统不做 PTR 反查、IP 信誉库、referrer 垃圾过滤。
- **识别 ≠ 拦截**。默认不过滤、全展示带标识，只是让你看清构成，不把爬虫从数据里剔除。
- **不做**热力图、会话回放、电商转化、A/B 测试、在线支付、自助注册。需要这些请去看 Matomo / Plausible。
- **对外服务以自用为主**，不开放公开注册；账号由管理员开通。

## 快速开始

环境要求（需自备，脚本不会替你安装）：

- **PHP 8.1+**，装好 `pdo_sqlite`、`mbstring` 扩展，同时有 **php-fpm**（Web 用）和 **php-cli**（命令行用）
- **`openssl` 命令**（`install.sh` 用它生成随机密钥）
- **nginx**（或任意能跑 PHP 的 Web 服务器）
- 1 核 1G 即可，SQLite 单文件无需单独数据库服务

```bash
# 1. 放到你的 web 根目录
git clone https://github.com/sumendala/jutongji.git ./your-domain
cd ./your-domain

# 2. 改 4 处占位符（域名 / site_key / 数据目录 / IP 库路径），见「部署前必改.md」

# 3. 一次性初始化（生成密钥、建空库、创建管理员；不安装 PHP/nginx）
bash deploy/install.sh
#    CentOS/宝塔若 web 用户是 www：WEB_USER=www bash deploy/install.sh

# 4. 配置 nginx：参考 deploy/nginx.conf.example 改成你自己的域名、root 和 fastcgi_pass
#    本项目是静态页面 + PHP API，不需要 rewrite 到 index.php

# 5. 浏览器打开 https://你的域名/login.html，用 install.sh 输出的管理员账号登录
```

`install.sh` 做三件事（**只初始化，不装 PHP/nginx**）：
- 生成采集密钥盐，写到 webroot 之外的 `secret`（权限 600）
- 创建 SQLite 空库
- 创建管理员账号（初始随机密码，只在控制台打印一次），Web 服务器、扩展、nginx 需你自己装好

**安全提醒**：密钥文件 `secret` 必须属主为 web 运行用户（Debian/Ubuntu 是 `www-data`、CentOS/宝塔是 `www`）、权限 600，否则 PHP 读不到会在 JSON 前吐 Warning。这个值参与 IP/访客哈希，**部署后不要换**，换了历史 UV/IP 去重口径会断档。

## 接入你的网站

在每个页面 `</head>` 前加一行：

```html
<script async src="https://你的统计域名/jutongji.js"
        data-site-key="你的site_key"
        data-endpoint="https://你的统计域名"></script>
```

- `site_key` 在后台"站点管理"里创建站点时生成。
- `data-*` 属性优先级最高，可覆盖脚本内嵌配置。
- 脚本用 `sendBeacon` + `text/plain;charset=UTF-8` 上报，避免 CORS 预检；带 `event_id` 幂等与失败重试队列。
- nginx 也可以用 `sub_filter` 在 `</head>` 批量注入，无需改每个页面——注意 **gzip 必须 off**，否则 sub_filter 不生效。

## 分类规则怎么工作

- 单一规则源：`lib/traffic_rules.json`（133 条小写子串，无正则）。
- 采集当场用 UA + URL + 客户端辅助信号 `sig` 做 `strpos` 匹配，命中写入 `visits.traffic_type` 与 `is_bot` 两列，后台直接按列聚合，不现算。
- "扫描器"一类同时看 URL 路径（`/admin`、`.env`、`.git/`、`wp-login`），UA 伪装也能识别。
- `exempt_ua` 豁免列表防止真人 UA 里带 bot 字样被误杀。
- 规则文件缺失时降级到内置最小规则，**绝不影响 PV 采集**。
- 日志导入侧读同一个规则文件，口径一致。

想加规则就编辑 `traffic_rules.json`，无需改代码。

## 目录结构

```
index.html / login.html / data.html / account.html   前台与后台页面
api/         采集、鉴权、统计查询、验证码、邮件接口
lib/         公共库：traffic 分类、traffic_rules.json、region 地域、xdb IP 库客户端
assets/      前端 CSS/JS/logo
import_logs.py   nginx 日志导入脚本（命令行运行）
deploy/      install.sh 初始化脚本、nginx.conf.example 配置示例
```

> 注：双机冷备、校准、巡检、自动清理等运维脚本属自用私有工具，**未随开源发布**；数据目录、密钥、IP 库数据文件也都不在仓库里。

## 技术栈与许可

- 后端：PHP 8.1+（原生，无 Composer 依赖）
- 存储：SQLite（WAL 模式）
- 前端：原生 JS + SVG，无框架、无 CDN
- 地域：ip2region v4 离线库。客户端 `lib/xdb/Searcher.class.php` 已随源码提供，但 **xdb 数据文件不在仓库里**（约 11MB），需自行下载 `ip2region_v4.xdb` 放到 webroot 外，并把路径填进 `lib/region.php:21` 的 `UT_REGION_XDB`；不装不影响采集，只是地域显示「未知」。数据源：https://github.com/lionsoul2014/ip2region/tree/master/data/xdb
- 留存清理：项目默认 90 天窗口，但自动清理脚本 `tools/maintenance.py`（双库对账/孤儿清理）属私有运维、**未随开源发布**。开源版需自行按 `retention_days` 写定时清理，否则数据不会自动删除。
- 许可：**GPL-3.0** —— 可自由使用、修改、私有部署；若分发修改版须同样开源。GPL 不禁止你提供收费的部署与维护服务。

## 说在最后

这是自用起步的项目，功能以"够用、看得清、数据自主"为准，不追求大而全。欢迎提 issue 说清场景，但请理解这是业余维护、随缘响应——**不承诺 SLA、不做企业定制**。
