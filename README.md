# 聚统计（JuTongJi） · 看得清爬虫和 AI 的极简私有统计

一套可以完整装进你自己服务器的网站访问统计：**PHP 8 + SQLite，零第三方依赖，单文件数据库**。加一行 JS 就能采集 PV、UV、会话、来源与停留时长；每个访问当场分类，把真人、搜索引擎、AI 爬虫、扫描器**分开统计**——不再把爬虫流量当成"增长"。

> 项目定位不是"轻量版 Matomo"，而是解决一个具体痛点：**2026 年流量里到底有多少是真人、多少是 GPTBot / BytesSpider / 各种扫描器**。别人做极简，我们做"看得清"。

> 🚀 想直接部署？先看 [部署前必改.md](部署前必改.md)（3 处占位符，改完就能跑）。

## 仓库地址

- **GitHub**：https://github.com/sumendala/jutongji
- **Gitee（国内下载更快）**：https://gitee.com/xblockchain/jutongji

> 两个平台内容一致，任选其一。

---

## 为什么做这个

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
| 数据自主 | SQLite 单文件，备份迁移就是一个文件；90 天默认留存，到期自动清理 |
| 导出 | CSV 导出，接口无外部依赖 |

## 它不能做什么（诚实边界）

- **不能识别伪装成真人的刷量**。分类靠 UA / URL 自报家门 + 客户端辅助信号；刷量脚本把 UA 改成普通 Chrome 就能混过去。系统不做 PTR 反查、IP 信誉库、referrer 垃圾过滤。
- **识别 ≠ 拦截**。默认不过滤、全展示带标识，只是让你看清构成，不把爬虫从数据里剔除。
- **不做**热力图、会话回放、电商转化、A/B 测试、在线支付、自助注册。需要这些请去看 Matomo / Plausible。
- **对外服务以自用为主**，不开放公开注册；账号由管理员开通。

## 快速开始

要求：**PHP 8.1+**（含 pdo_sqlite）、**nginx**（或任意能跑 PHP 的 web 服务器）、1 核 1G 即可。

```bash
# 1. 放到你的 web 根目录
git clone https://github.com/sumendala/jutongji.git ./your-domain
cd ./your-domain

# 2. 一次性初始化（生成管理员、空库、密钥）
bash deploy/install.sh

# 3. 配置 web 服务器（示例见 deploy/nginx.conf.example，把域名/IP换成你自己的）
#    - root 指向项目根目录
#    - 所有路径重写到 index.php 的规则按你的实际情况调整

# 4. 浏览器打开 https://你的域名/login.html，用 install.sh 输出的管理员账号登录
```

初始化会做三件事：
- 生成采集密钥盐，写到 webroot 之外的 `secret.key`（权限 600）
- 创建 SQLite 数据库（默认在项目 `data/` 下，生产建议移到 webroot 外）
- 创建管理员账号（初始随机密码，只在控制台打印一次）

**安全提醒**：`secret.key` 必须属主为 web 运行用户（如 `www:www`）、权限 600，否则 PHP 读不到会在JSON 前吐 Warning。这个值参与 IP/访客哈希，**部署后不要换**，换了历史 UV/IP 去重口径会断档。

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
tools/       import_logs.py 日志导入（保留），其余运维脚本见"私有 ops"说明
deploy/      install.sh、nginx vhost 示例、证书脚本
```

## 技术栈与许可

- 后端：PHP 8.1+（原生，无 Composer 依赖）
- 存储：SQLite（WAL 模式）
- 前端：原生 JS + SVG，无框架、无 CDN
- 地域：ip2region v4 离线库（需自行下载 xdb 数据文件放到 webroot 外）
- 许可：**GPL-3.0** —— 可自由使用、修改、私有部署；若分发修改版须同样开源。GPL 不禁止你提供收费的部署与维护服务。

## 说在最后

这是自用起步的项目，功能以"够用、看得清、数据自主"为准，不追求大而全。欢迎提 issue 说清场景，但请理解这是业余维护、随缘响应——**不承诺 SLA、不做企业定制**。
