# ZZ 中转站源码结构

> 本文讲源码仓库结构：Laravel 在 `server/`。GitHub 发布包已经改为扁平结构，包根目录就是 Laravel 根目录，没有 `server/`，Web 根目录是 `public/`。发布包说明见 [PACKAGE_LAYOUT.md](PACKAGE_LAYOUT.md)。

本文按目录说明每个部分负责什么，以及一个请求从入口到业务代码的走向。路径以当前 Windows 工作区 `D:\ZhongZhuan` 为准，部署到 Linux 时把盘符和反斜杠换掉即可。

## 一、先看整体

```text
D:\ZhongZhuan
├─ server\                     Laravel 应用，真正的业务代码
│  └─ node-relay\              Node 中继：Chat / Completions / Embeddings / Models
├─ deploy\                     Nginx / Apache 配置示例
├─ docs\                       接口、部署、安装和结构文档
├─ dist\                       打包后的交付物，不是源代码
├─ mock\                       本地模拟上游，仅开发联调用
├─ .runtime\                   本机测试、构建、截图等临时文件
├─ start.bat                   本地启动脚本
├─ README.md                   项目总览
└─ .gitignore                  Git 忽略规则
```

### 根目录各项的作用

| 路径 | 作用 | 是否部署 |
| --- | --- | --- |
| `server/` | Laravel 12 后端、管理 API、中转核心、前端静态文件都在这里 | 是 |
| `server/node-relay/` | Node 中继，接管 `/v1/chat/completions` 等四个接口；和 Laravel 共用数据库 | 是 |
| `deploy/` | `nginx.conf.example`、`nginx-node-relay.conf.example`、`apache-vhost.conf.example`，生产 Web 服务器参考配置 | 可参考，不必上传到 Web 根目录 |
| `docs/` | `API.md`、`DEPLOY.md`、`INSTALL.md`、`PROJECT_STRUCTURE.md` 和截图 | 可随包保留 |
| `dist/` | 生成的部署包、源码包、README 和 SHA256 | 不进入源码包；部署时用里面的 zip |
| `mock/` | `upstream.php`，模拟 OpenAI 上游，测试转发、SSE、计费时使用 | 否 |
| `.runtime/` | 本机安装测试、临时数据库、构建目录、截图 | 否 |
| `start.bat` | Windows 本地开发启动器，Node 反向代理 + 多个 PHP worker | 否，生产用 PHP-FPM 或 Node 代理 |
| `README.md` | 功能、入口、常用命令总览 | 可保留 |
| `.gitignore` | 忽略运行数据库、日志、vendor、dist、.runtime 等 | 开发用 |

根目录下如果出现 `sqlite_project_test.sqlite`、`sqlite-root-test.sqlite`、`*.sqlite-journal`，那是本机 SQLite 测试残留，不属于业务代码；确认不需要后可以清理。不要误删 `server/database/relay.sqlite`，那是当前正式数据库。

## 二、server 目录

```text
server\
├─ app\                        PHP 业务代码
├─ bootstrap\                  Laravel 启动与缓存
├─ config\                     配置文件
├─ database\                   迁移、种子、SQLite 数据库
├─ public\                     Web 根目录
├─ resources\                  Laravel 默认资源目录
├─ routes\                     路由定义
├─ storage\                    日志、缓存、会话、上传文件
├─ tests\                      PHPUnit 测试
├─ vendor\                     Composer 依赖
├─ .env                        当前环境配置，不能提交、不能公开
├─ .env.example                环境配置模板
├─ artisan                     Laravel 命令行入口
├─ composer.json / lock        后端依赖定义和锁定版本
├─ package.json / vite.config.js  Laravel 默认前端构建骨架
├─ phpunit.xml                 PHPUnit 配置
├─ proxy.mjs                   本地 Node 反向代理与 WebSocket 转发
├─ node-relay\                 Node 中继：共享 Laravel 数据库的 OpenAI 兼容接口
├─ server.php                  PHP 内置服务器路由脚本，只用于本地
└─ README.md                   Laravel 子目录说明
```

### Node 中继目录

`server/node-relay/` 不是 Laravel 的一部分，而是独立的 Node HTTP 服务：

```text
node-relay/
├─ src/
│  ├─ index.js                 HTTP 入口、CORS、健康检查、路由
│  ├─ auth.js                  令牌、IP、过期、账号状态
│  ├─ rate-limit.js            RPM / TPM / 并发，共用 rate_limit_counters
│  ├─ channels.js              渠道筛选、权重、模型映射
│  ├─ adapters.js              OpenAI / Anthropic / Gemini 请求与 SSE 转换
│  ├─ relay.js                 选渠道、重试、流式/非流式、计费、日志
│  ├─ billing.js               扣费和 relay_logs
│  ├─ crypto.js                解密 Laravel channels.api_key
│  ├─ db.js                    SQLite / MySQL 适配
│  └─ config.js / env.js       读取 Laravel .env 与 Node 配置
├─ test/relay.test.js          临时 SQLite + mock 上游的集成测试
├─ package.json
├─ package-lock.json
└─ .env.example
```

Nginx 只把四个精确路径反代到它，其余 `/v1/*` 仍进入 Laravel。它不写新表，只写 `users`、`tokens`、`relay_logs` 和 `rate_limit_counters`。

### 1. app 目录

`app` 是业务核心，按职责分为控制器、模型、中间件、服务和命令。

```text
app\
├─ Console\Commands\CheckChannels.php
├─ Exceptions\RateLimitException.php
├─ Http\
│  ├─ Controllers\
│  │  ├─ Api\                  用户端、管理端 REST API
│  │  └─ Relay\                OpenAI / Anthropic / Gemini 协议入口
│  └─ Middleware\              登录、管理员、限流、CORS、审计
├─ Models\                     数据库模型
├─ Providers\AppServiceProvider.php
└─ Services\                   计费、支付、健康检查、票据等业务服务
```

#### Controllers/Api

这些控制器对应 `/api/*` 接口，按业务分组：

- `AuthController.php`：注册、登录、退出、当前用户、改密码、邮箱验证、找回密码。
- `OAuthController.php`：GitHub / Google OAuth 跳转和回调。
- `UserController.php`：管理员用户列表、详情、创建、修改、删除、调整额度、CSV 导出。
- `TokenController.php`：用户 API Key（令牌）列表、创建、修改、删除。
- `ChannelController.php`：上游渠道增删改查、厂商预设、模型探测、单渠道/全渠道健康检查。
- `ModelController.php`：用户可见模型列表、模型启用状态。
- `PriceController.php`：模型价格、倍率、固定额度、公开价格页。
- `ModelCatalogController.php`：公开模型广场的数据接口。
- `PaymentController.php`：易支付下单、异步回调、同步返回、充值订单、后台补单和支付设置。
- `BillingController.php`：用户账单汇总、充值账单、消费账单和 CSV 导出。
- `UsageController.php`：用户近 30 天请求、Token、消耗、成功率统计。
- `LogController.php`：用户调用日志、管理员全站日志、日志导出。
- `DashboardController.php`：用户仪表盘和管理员运营仪表盘。
- `SettingController.php`：站点设置、SMTP 测试、公开设置。
- `ConfigTransferController.php`：整站配置导出 / 导入。
- `AnnouncementController.php`：公告列表、已读、后台公告管理。
- `InviteController.php`：邀请码、邀请奖励汇总、后台邀请记录。
- `InvoiceController.php`：发票抬头、开票申请、后台审核、电子票据上传和自动生成。
- `CodeController.php`：兑换码生成、兑换、后台列表。
- `BalanceController.php`：上游渠道余额查询、手动维护、余额预警设置。
- `AuditController.php`：管理员操作审计日志。
- `RealtimeController.php`：给本地 Node 代理解析 Realtime 上游地址。

#### Controllers/Relay

这些控制器对应 `/v1/*` 和 `/v1beta/*`，是真正给客户端调用的中转入口：

- `RelayController.php`：`/v1/chat/completions`、`/v1/completions`、`/v1/embeddings`、`/v1/images/generations`、`/v1/models`。
- `ResponsesController.php`：`/v1/responses`。
- `AnthropicController.php`：`/v1/messages`、`/v1/messages/count_tokens`。
- `GeminiController.php`：`/v1beta/models/{model}:generateContent` 等 Gemini 原生入口。
- `ProtocolController.php`：图片编辑 / 变体、音频、Rerank、Moderations、Files、Batches 等协议扩展。

#### Middleware

- `ApiAuth.php`：解析用户 Bearer Token，把当前用户注入请求。
- `RelayAuth.php`：校验 `sk-` 开头的 API 令牌、额度、模型白名单、IP 白名单、过期时间。
- `RelayThrottle.php`：按令牌执行 RPM、TPM、并发限制。
- `AdminOnly.php`：只允许 `role=admin`。
- `AdminAudit.php`：记录管理员写操作。
- `Cors.php`：处理 `/v1/*` 的跨域和 OPTIONS 预检。

#### Models

- `User.php`：用户、余额、角色、分组、邀请码、邮箱验证。
- `Token.php`：API Key、额度上限、模型/IP 白名单、RPM/TPM/并发、过期时间。
- `Channel.php`：上游渠道、协议、Base URL、Key、余额、健康状态。
- `ModelPrice.php`：模型价格、倍率、上下文、能力标签。
- `RelayLog.php`：每次中转请求的 token、扣费、耗时、状态。
- `PaymentOrder.php`：充值订单、支付方式、金额、汇率、回调状态。
- `RedemptionCode.php`：兑换码及使用状态。
- `Setting.php`：键值型站点设置。
- `Announcement.php` / `AnnouncementRead.php`：公告和用户已读记录。
- `InviteReward.php`：邀请人与被邀请人的奖励记录。
- `InvoiceProfile.php` / `InvoiceRequest.php`：发票抬头和开票申请。
- `AuditLog.php`：管理员操作审计。
- `AuthToken.php`：登录令牌（不是用户 API Key）。
- `RelayResource.php`：Files / Batches 等中转资源映射。

#### Services

- `Relay/RelayEngine.php`：中转总引擎，负责选渠道、构造上游请求、处理流式/非流式响应、计费和日志。
- `Relay/ChannelSelector.php`：按模型、分组、权重、健康状态选择渠道。
- `Relay/UpstreamRequest.php`：统一上游 HTTP 请求、超时、重试、CA 证书。
- `Relay/ProtocolService.php`：OpenAI / Anthropic / Gemini 协议转换。
- `Relay/AnthropicAdapter.php`、`GeminiAdapter.php`：各协议适配。
- `Relay/TokenCounter.php`：token 估算与 usage 处理。
- `Relay/GeminiImageService.php`：Gemini / Imagen 图片生成和图片编辑。
- `BillingService.php`：额度、倍率、按次计费、扣费和账单口径。
- `RateLimitService.php`：RPM / TPM / 并发计数器。
- `PaymentService.php`：易支付签名、下单、验签、回调发货。
- `ProviderProbe.php`：厂商模型探测和连通性测试。
- `ChannelHealthService.php`：渠道健康检查、连续失败熔断。
- `BalanceAlertService.php`：上游余额刷新、低余额/到期邮件预警。
- `SiteHealthService.php`：站点健康度、错误率、风险项。
- `InviteService.php`：邀请码、奖励发放。
- `InvoiceReceiptService.php`：GD 渲染电子收据 JPEG，再封装 A4 PDF。
- `MailConfigService.php`：把后台 SMTP 设置写回 `.env` 并测试发信。
- `ConfigTransferService.php`：整站配置导入导出。

#### Console

`CheckChannels.php` 对应 `php artisan channels:health`，用于定时检查渠道并刷新支持的上游余额。`routes/console.php` 已把它排进每 10 分钟一次的调度。

### 2. bootstrap 目录

- `bootstrap/app.php`：Laravel 12 应用入口，注册 `web.php`、`api.php`、`console.php`，并把 `/v1`、`/v1beta` 挂到中转路由；同时注册 `api.auth`、`admin`、`relay.auth`、`relay.throttle`、`cors` 等中间件别名。
- `bootstrap/providers.php`：服务提供者列表。
- `bootstrap/cache/`：Laravel 生成的包、服务、配置、路由缓存。部署包不应带本机 `config.php`、`routes-v7.php`，安装器会主动清理。

### 3. config 目录

- `app.php`：应用名称、环境、时区、密钥。
- `database.php`：SQLite / MySQL 连接，读取 `.env` 的 `DB_*`。
- `auth.php`：登录 Guard、密码重置。
- `cache.php`、`session.php`、`queue.php`、`filesystems.php`：缓存、会话、队列、文件系统。
- `mail.php`：SMTP 邮件。
- `logging.php`：日志通道。
- `services.php`：第三方服务配置。
- `providers.php`：厂商预设，包含硅基流动、DeepSeek、OpenAI、Anthropic、Gemini、智谱、阿里云百炼、Kimi、OpenRouter 等 Base URL、协议和推荐模型。
- `relay.php`：中转额度比例、超时、重试、上下文压缩、`cacert.pem` 路径、Realtime 代理密钥。

### 4. database 目录

```text
database\
├─ migrations\          数据库结构迁移，按时间顺序执行
├─ seeders\DatabaseSeeder.php  默认管理员和默认站点设置
├─ factories\           测试工厂
├─ relay.sqlite         当前 SQLite 数据库（运行数据，不进源码包）
└─ .gitignore
```

迁移大致覆盖：用户/缓存/队列基础表、中转核心表、厂商与模型元数据、支付订单、限流与账号字段、渠道健康、Files/Batches 资源、余额字段、公告/邀请/发票、订单币种、发票文件与邀请奖励单位。部署时由 `migrate` 自动建表，不需要手工导入 SQL。

`DatabaseSeeder` 只在没有管理员时创建默认管理员 `admin / admin123456` 和默认设置；网页安装器随后会把第一个管理员改成你填写的账号和密码。它已经做成幂等，重复执行不会因为 `invite_code` 冲突而失败。

### 5. public 目录

`public` 是 Web 根目录，必须让 Nginx/Apache 指向它，而不是项目根目录。

```text
public\
├─ index.html              官网首页
├─ index.php               Laravel 前端控制器；未安装时先显示安装引导，避免 500
├─ install-notice.php      未安装时的“首次安装”提示页，自动跳转 /install/
├─ .htaccess               Apache 伪静态和 Authorization 头处理
├─ nginx.htaccess           Nginx 前端控制器回退，供小皮/宝塔等面板 include
├─ robots.txt              禁止抓取 /install/
├─ favicon.ico
├─ site\                   官网 CSS / JS
├─ models\                 公开模型广场页面
├─ console\                用户控制台 SPA 外壳
├─ _admin\                 站点后台 SPA 外壳
├─ admin\                  两套 SPA 共用的 app.js、style.css，旧入口跳转
├─ assets\                 Logo 和电子收据中文字体
├─ invoices\               生成的电子票据 PDF/JPG
├─ install\                网页安装器
└─ vendor\                 本地化的 Vue、Element Plus、ECharts、Axios
```

具体入口：

- `/`：正常安装后为 `public/index.html`，官网介绍、价格、接入文档入口；未安装或存在 `install.in-progress` 时由 `public/index.php` 显示首次安装引导页。
- `/models`：`public/models/index.html`，公开模型广场。
- `/console/`：`public/console/index.html`，用户控制台，加载 `/admin/app.js`，通过 `window.ZZ_MODE='console'` 切换菜单。
- `/_admin/`：`public/_admin/index.html`，站点后台，加载同一个 `/admin/app.js`，通过 `window.ZZ_MODE='admin'` 切换菜单。
- `/admin/`：旧地址，`public/admin/index.html` 会跳转到 `/_admin/`。
- `/install/`：`public/install/index.php`，独立安装向导，不经过 Laravel 路由。
- `/assets/simhei.ttf`：电子收据生成时的中文字体兜底，字体查找顺序是 `storage/fonts/simhei.ttf`、`public/assets/simhei.ttf`、系统字体。
- `/invoices/`：后台生成或上传的电子票据文件，`.gitignore` 只保留目录。
- `/vendor/`：Vue、Element Plus、ECharts、Axios 等本地 JS/CSS，不依赖 CDN。

`public/_shot.html`、`public/_sleep.php` 是本机调试残留，不属于正式页面，部署包不会包含。

### 6. routes 目录

- `web.php`：官网、模型广场、用户控制台、站点后台的 HTML 入口，以及支付同步返回页。
- `api.php`：用户端和管理端 REST API；公开价格/模型/公告、支付回调、登录注册、用户功能、管理员功能。
- `relay.php`：`/v1/*` 的 OpenAI 兼容中转路由。
- `console.php`：Artisan 命令和每 10 分钟一次的渠道健康检查调度。

一个请求的典型走向：

```text
浏览器 / SDK
  -> public/index.php
  -> bootstrap/app.php
  -> routes/web.php 或 routes/api.php 或 routes/relay.php
  -> app/Http/Controllers/...
  -> app/Services/...
  -> app/Models/... 或上游渠道
  -> JSON / SSE / HTML 返回
```

### 7. storage 目录

- `storage/app/`：应用私有文件、安装锁、安装密钥、进行中标记。
- `storage/app/public/`：需要公开的文件（如果以后做软链接）。
- `storage/framework/cache/`、`sessions/`、`views/`：Laravel 运行缓存。
- `storage/logs/`：`laravel.log`、支付日志等。
- `storage/cacert.pem`：HTTPS 上游请求使用的 CA 证书包，不要删。

`storage`、`bootstrap/cache`、`database`、`public/invoices` 必须可写。日志和数据库不要提交、不要放进部署包。

### 8. vendor 目录

`vendor` 是 Composer 依赖，不是业务代码。当前约 64MB，包含 Laravel 框架、Symfony、Carbon、Guzzle、Composer 等运行库，也包含 PHPUnit、Faker、Mockery、Pint、Sail、Pail、Collision、Whoops 等开发/测试依赖。

- 部署包带完整 `vendor`，上传后不需要 Composer。
- 源码包不带 `vendor`，需要 `composer install --no-dev --optimize-autoloader`。
- 不要手改 `vendor` 里的文件；升级依赖用 Composer。

### 9. 其他目录

- `resources/`：Laravel 默认 CSS/JS/Blade 目录，当前项目前端主要直接放在 `public/`，生产部署不需要 `npm run build`。
- `tests/`：PHPUnit Feature/Unit 测试。
- `deploy/nginx.conf.example`：Nginx 站点配置，包含 PHP-FPM、流式输出、Realtime 可选代理。
- `deploy/apache-vhost.conf.example`：Apache 虚拟主机示例。
- `mock/upstream.php`：本地模拟上游，启动后可作为渠道 Base URL，测试流式转发和计费；不要部署到生产。
- `dist/`：最终交付包和 SHA256，不会被 Git 跟踪。

## 三、哪些东西不能公开

- `server/.env`：包含 `APP_KEY`、数据库密码、支付密钥、SMTP 密码。
- `server/database/relay.sqlite`：包含用户、订单、令牌等业务数据。
- `server/storage/logs/*`：可能包含请求和密钥片段。
- `server/storage/app/install.key`：安装密钥，安装完成后必须失效/删除。
- `.git/`、`.runtime/`、`dist/`：开发或交付产物，不是 Web 内容。
- `vendor/`：不是秘密，但不应作为可直接访问的 Web 路径暴露；它在 `server/` 下，不在 `public/` 内。

## 四、最小部署路径

只需要把 `server/` 上传到服务器，并把 Web 根目录指向 `server/public`；`deploy/`、`docs/`、`mock/`、`start.bat` 不是运行时必需。用部署包时按 `dist/README.txt` 和 `docs/INSTALL.md` 操作即可。
