# ZZ 中转站

基于 **PHP 8.2 + Laravel 12 + Vue 3 + Element Plus** 的 AI 模型 API 中转站，交互与计费口径参考 New API / One API。生产环境推荐使用 **Laravel + Node.js 混合中继**：Laravel 负责站点、控制台、后台、令牌、充值和支付，Node 负责 `/v1/chat/completions` 等高频 SSE 接口。

前端全部本地化（Vue、Element Plus、ECharts、Axios 都在 `server/public/vendor`；扁平发布包在 `public/vendor`），不依赖 CDN，断网也能打开。

> GitHub 发布包已经改为扁平结构：包根目录就是 Laravel 根目录，没有 `server/`，Web 根目录是 `public/`。本文路径默认按源码仓库的 `server/` 结构编写。发布包安装见 [发布包结构](docs/PACKAGE_LAYOUT.md)。

> 共享虚拟主机无法把网站根目录指向 `server/public`，或无法开启 `fileinfo` 时，先看 [共享虚拟主机部署](docs/SHARED_HOSTING.md)。固定根目录的测试包不能直接当生产部署；长回答和公开中转也不建议继续使用共享虚拟主机。

## 访问入口

| 入口 | 地址 | 说明 |
| --- | --- | --- |
| 官网 | <http://127.0.0.1:8000/> | 产品介绍、模型价格、接入文档、注册登录 |
| 模型广场 | <http://127.0.0.1:8000/models> | 访客可见：已上线模型、参数、提供商、历史调用量 |
| 用户控制台 | <http://127.0.0.1:8000/console/> | 所有用户（包括管理员）：仪表盘、模型广场、用量统计、令牌、日志、账单、发票、邀请、公告、兑换、个人中心 |
| 站点后台 | <http://127.0.0.1:8000/_admin/> | 仅管理员：渠道、模型与价格、用户、兑换码、支付、发票、公告、邀请记录、系统设置、全站日志 |
| 网页安装器 | <http://127.0.0.1:8000/install/> | 仅首次部署：不需要 SSH，凭 `storage/app/install.key` 初始化数据库和管理员 |

本地现有数据库默认管理员：`admin` / `admin123456`，登录站点后台后请立刻修改密码。全新部署如果使用 `/install/` 网页安装器，管理员账号和密码由安装表单决定，不会保留这个默认密码。

> `/console/` 永远是用户后台，管理员登录也只多一个「管理员」身份标识和「站点后台」入口，不会出现渠道、用户管理等站点菜单。`/_admin/` 是独立站点后台，不再包含「令牌管理」「接入文档」「个人中心」这类用户功能。旧地址 `/admin/` 会自动跳转到 `/_admin/`。

## 文档

- [源码结构](docs/PROJECT_STRUCTURE.md)：根目录、`server`、`public`、`app`、`config`、`database`、`storage` 等逐项说明。
- [安装与初始化](docs/INSTALL.md)：网页安装器、CLI 初始化、MySQL 建库、404/403 排查。
- [部署说明](docs/DEPLOY.md)：Nginx / Apache、PHP-FPM、Node 混合中继和支付上线检查。
- [Node 中继部署](docs/NODE_RELAY.md)：Laravel + Node 的职责划分、Nginx 分流、systemd、验证和回滚。
- [发布包结构](docs/PACKAGE_LAYOUT.md)：源码仓库 `server/` 与 GitHub 扁平发布包 `public/` 的区别、安装和迁移。
- [共享虚拟主机部署](docs/SHARED_HOSTING.md)：固定运行目录、Nginx / Apache 伪静态、fileinfo 缺失导致的 500 排查与测试绕过。
- [接口文档](docs/API.md)：中转接口和管理 API。

## 功能

- 厂商预设：硅基流动、DeepSeek 官方、OpenAI、Anthropic、Gemini、智谱 BigModel、阿里云百炼/通义千问、Kimi、OpenRouter、自定义
- 渠道配置：选厂商自动填 Base URL 和协议，填 Key 后一次拉取该上游全部模型，多选后批量接入
- 模型与价格：启用 / 停用模型、按倍率计费、按次固定扣费；可配置上下文窗口、最大输出、工具调用、图片输入、思考模式；请求携带 `tools` 但模型未开启工具能力时直接返回 400
- 协议互通：OpenAI 与 Anthropic 双向转换，Gemini 原生协议转换；Anthropic / Gemini 也支持图片输入与工具调用
- 流式转发（SSE），逐字返回，不缓存整段响应
- 混合中继：Node 接管 `/v1/chat/completions`、`/v1/completions`、`/v1/embeddings`、`/v1/models`，Laravel 继续负责其余协议和管理端；两边共用令牌、渠道、价格和日志表
- 上下文压缩：请求超过模型上下文窗口时，保留 system 和最近消息，自动丢弃较早内容
- 思考强度：`reasoning_effort`、`thinking`、`thinking_budget` 等参数按协议透传或转换
- 令牌（API Key）管理：额度上限、模型白名单、IP 白名单、过期时间、RPM / TPM / 并发限制、一键换 Key
- 用户与额度：注册、邮箱验证、找回密码、GitHub / Google OAuth、用户分组、余额、邀请码、管理员调额度、兑换码充值
- 在线充值：彩虹易支付（支付宝），后台可配置网关、PID、密钥、到账比例、单笔限额、已开通支付方式；支持人民币 / 美元两种充值币种，美元按后台汇率折算成人民币提交网关；支持异步回调验签、幂等发货、后台补单到账
- 运营面板：管理员仪表盘展示今日收入、待处理订单、调用成功率、新增用户、API 总余额、最近充值订单和渠道状态；支付、用户、调用日志均可按筛选导出 CSV
- API 余额：侧栏汇总每个上游渠道的剩余余额和到期时间，仪表盘显示总余额；支持余额接口的上游自动查询，取不到时保留上次值并转手动维护，低余额、耗尽或到期前自动发邮件
- 配置迁移：后台一键导出/导入渠道、模型价格、站点信息、账号与登录、OAuth、SMTP 邮件、API 余额预警和支付配置，换服务器后导入同一份文件即可恢复
- 协议扩展：`/v1/responses`、音频（Speech / Transcriptions / Translations）、Rerank、Moderations、Files、Batches、图片编辑 / 变体
- 图片生成：OpenAI 兼容渠道通用转发；Gemini / Imagen 原生图片生成适配
- 账号安全：注册邮箱验证、找回密码、OAuth 登录、管理员操作审计
- 渠道运维：RPM / TPM / 并发限流、渠道健康检查、连续失败自动熔断、上游余额查询
- 调用日志：token 用量、扣费、耗时、渠道、错误信息，支持筛选与分页
- 站点设置：站点名称、开放注册、赠送额度、公告、额度换算（多少额度 = 1 美元）、计费币种（人民币 / 美元 / 用户自选）、SMTP / OAuth 配置、API 余额预警
- 用户仪表盘：余额与今日消耗、近 7 天用量、模型分布、接入速查（Base URL、Chat Completions 地址与复制按钮）、最近调用
- 内置 Playground：直接选择模型对话，展示 Token 用量与耗时；可开启「联网搜索」，服务端先检索 Bing 并补充实时天气，再把结果作为 system 上下文交给模型，回答用 `[1]`、`[2]` 标注来源，消息底部列出可点击的联网来源；天气问题可点击「使用我的位置」申请浏览器定位，按当前位置查询，拒绝授权或未写城市时会要求补充城市；也可开启「工具调用（Harness）」，模型自主选择联网搜索、实时天气、当前时间、列目录、读取文件、写入文件、创建目录、重命名或移动、删除文件或目录共九个工具，由服务端执行并回填结果。每个用户自动拥有 `storage/app/harness-workspace/u{用户ID}` 独立目录（可用 `HARNESS_WORKSPACE` 改根目录），首次访问自动写入说明文件；文件工具只接受当前用户目录内的相对路径，拒绝绝对路径、`..`、符号链接和越界访问，不开放 shell。目录工具卡可展开查看完整参数与全部条目，右侧「浏览目录」面板支持目录树、文件预览、受控重命名和删除，删除目录必须显式递归；工具权限按令牌勾选，Playground 提供「始终询问 / 按需确认 / 全部允许」三档，写入、重命名、删除前可弹窗确认。兼容 SiliconFlow Qwen3-VL 把 `<tool_call>` 放进 `reasoning_content` 的非标准返回，服务端会规整为标准 `tool_calls`，最终答案也不再留空；API 客户端携带的 `tools` 仍由客户端处理。Qwen3-8B 在工具模式自动关闭思考（`enable_thinking=false`），避免长思考导致长时间等待；上游明确不支持 function call 的 `deepseek-ai/DeepSeek-R1-0528-Qwen3-8B` 已取消工具能力标记。
- 模型广场：公开 `/models` 页面和用户控制台同名页面，按类型筛选、搜索、复制模型名；展示上下文窗口、最大输出、能力标签、输入/输出价格、提供商、渠道数、累计与近 7 天调用量
- 用量统计：用户控制台按近 30 天汇总请求数、Token、消耗和成功率，展示每日趋势图和模型分布；数据全部取自当前账号的调用日志
- 账单中心：按日期区间查看消费与充值账单，消费账单含请求数、Token、额度、成功率、每日趋势、模型分布和调用明细，充值账单含实付人民币与到账额度；两类账单均可导出 UTF-8 BOM CSV
- 邀请奖励：每个用户有专属邀请码和注册链接，注册页支持 `?invite=CODE` 预填；管理员可开关邀请奖励，选择按额度或按人民币 / 美元金额设置邀请人 / 被邀请人奖励，金额会按当前兑换比例折算成额度，奖励在注册事务内一次性发放并记录来源
- 公告中心：后台支持通知 / 更新 / 维护三类公告、置顶、发布状态和生效时间窗口；用户控制台按未读 / 全部 / 类型筛选，展开自动标记已读，也可手动标记；有未读公告时侧边栏显示上标
- 待处理事件：后台仪表盘显示待处理事件总数，点击查看待开票发票、待支付订单、渠道余额和未发布公告，并可跳转到对应页面；侧边栏发票管理同步显示待处理数量
- 充值发票：用户可维护多个企业 / 个人发票抬头，对已到账充值订单申请开票；后台可编辑抬头、税号、邮箱、类型和发票号码，上传 PDF / JPG / PNG 电子票据，也可以按订单信息自动生成 PDF 电子收据；用户端可预览和下载电子票据；同一订单只能有一个待处理或已开票申请

## 站点后台里有什么

- **渠道管理**：先选厂商，自动带出 Base URL、协议和申请地址；填 Key 后点「测试并获取模型」，会真实请求上游 `/models`，返回的模型可以多选、全选或按推荐选择，保存时一次性接入并可选同步价格。也支持测试单个模型，显示 HTTP 状态、耗时和回复样例。
- **模型与价格**：模型是否对外可用，由两件事共同决定：渠道的模型列表包含它，并且这里已启用。除了输入/输出倍率、按次固定额度，还可以设置上下文窗口、最大输出，以及工具调用、图片输入、思考模式三个能力标记。
- **用户管理**：点击用户名进入用户详情 dashboard，查看余额、累计用量、近 7 天图表、令牌、充值订单和最近调用；可直接调整余额、封禁/解封、编辑资料或删除账户。
- **仪表盘**：12 个运营指标，含今日收入、待处理订单、近 7 天成功率、今日新增用户、今日活跃用户、可用模型、平均响应、API 总余额；新增站点健康度评级（A-E）、警告和错误三个板块，展示健康分、风险项、近 24 小时错误率和失败调用；另有近 7 天用量图、模型分布、最近充值订单、渠道状态和最近调用。
- **支付管理**：易支付网关、商户 PID、密钥、到账比例、单笔限额、已开通支付方式、异步回调地址、充值订单列表、汇总卡片、订单复制、补单到账和 CSV 导出；可勾选人民币 / 美元充值币种并设置美元折算汇率，订单表同时显示充值币种、原币金额和实付人民币。
- **API 余额**：总余额、低余额、即将到期、已过期四个卡片；每个渠道显示余额、币种、到期时间、最近更新、余额来源（自动获取/手动维护/自动获取失败）；可手动改余额，也可一键刷新支持余额接口的上游。刷新失败会保留上次余额并记录原因。
- **用户管理（列表）**：按用户名/邮箱搜索、按角色筛选、创建用户、设置分组、调整额度（正负均可）、禁用、删除和 CSV 导出。
- **系统设置**：站点名称、开放注册、强制邮箱验证、新用户赠送额度、允许创建令牌、公告、额度换算、邀请奖励开关与奖励形式（额度 / 人民币 / 美元）及双方数值、SMTP 邮件（QQ / 163 / 126 / Gmail / Outlook / 企业邮预设，主机、端口、加密、账号、密码、发件人、测试发信）、API 余额预警、GitHub / Google OAuth，以及整站配置导入导出。
- **内容与增长**：公告管理（新增、编辑、删除、置顶、发布状态、生效时间）、邀请记录（邀请人、被邀请人、双方奖励、注册时间）和发票管理（待处理 / 已开票 / 已驳回、填写发票号码、上传或生成电子票据、预览）。
- **兑换码 / 调用日志 / 审计日志**：生成兑换码、查看全站请求记录和管理员写操作记录；调用日志支持组合筛选、分页和 CSV 导出。

## 账单、发票与币种

- **奇点与内部额度**：用户钱包统一叫「奇点」，`users.quota` 存奇点数；`quota_per_usd` 定义 1 美元对应多少奇点。模型价格以美元基准存储，页面按 `pricing_mode` 和 `usd_cny_rate` 换算成人民币或美元展示，历史日志不因汇率变化重算。
- **充值币种**：后台「支付管理」里的 `payment_currencies` 控制用户可选币种，默认 `CNY,USD`。人民币订单的 `amount` 就是实付人民币；美元订单的 `amount` 是美元金额，系统按 `payment_usd_rate` 折算成 `pay_amount`（人民币）提交现有易支付网关，额度按 `quota_per_usd` 到账。
- **汇率与额度**：默认 `payment_usd_rate=7.2`、`payment_quota_per_cny=70000`、`quota_per_usd=500000`。美元订单的汇率会写进订单的 `exchange_rate`，后续改汇率不会影响历史订单。
- **计费币种**：`pricing_mode` 控制全站计费币种，可选 `CNY`、`USD` 或 `USER`。`CNY` / `USD` 是管理员强制模式，用户顶栏不能切换；`USER` 允许用户自选，默认人民币，用户切换结果保存在浏览器本地。
- **账单显示**：默认按人民币展示余额、扣款、消耗和账单，模型价格按 `usd_cny_rate` 从美元换算；切换到美元模式后全部金额改按美元展示，内部额度仍按 `quota_per_usd` 计算，同一笔历史用量不会因切换币种改变。充值账单同时列出原币金额、实付人民币和到账额度。
- **发票口径**：发票金额按已到账订单的实付人民币 `pay_amount` 记录，所以美元订单也按折算后的人民币金额开票。若业务上需要按美元原币开票，需要另外拆发票币种字段。
- **电子收据**：后台可按订单和开票信息生成 PDF 电子收据，作为充值付款凭证，不替代税务发票。生成依赖服务器中文字体：项目已内置 `server/public/assets/simhei.ttf`；也可在 `server/storage/fonts/simhei.ttf` 放入自己的字体，Linux 还可安装 `fonts-wqy-zenhei`。
- **真实美元收单**：当前只有一个人民币易支付网关，美元订单是“按汇率折算后以人民币收款”，并不是直接向美元卡组织收款。要真正收美元，需要再接入一个支持 USD 的支付渠道，并在订单里记录实际收单币种。

## 余额套餐与三钱包

- **账户余额**：`users.quota`，按人民币 / 美元充值，用于按量扣费，后台可按币种调整。
- **奇点**：`users.points`，注册赠送、活动奖励、单独充值或余额兑换获得；1 奇点抵 1 内部额度，只能单向兑换，不能换回余额。
- **套餐余额**：`plans.token_quota` 是每个周期的主权益，支付成功后写入 `token_grants` 台账；只统计「已开始且未过期」的 grant，按到期日从早到晚消耗，到期作废、不滚存。
- **当前套餐与待生效套餐**：`starts_at` 在未来的订阅是待生效队列，不再当成当前套餐。控制台会同时显示当前套餐和待生效套餐的生效时间；待生效套餐续费只顺延该队列，不会误续当前套餐。
- **升级与续费**：升级立即生效，按当前套餐剩余秒数占比抵扣旧套餐价值；同档续费从当前到期日顺延；已有待生效套餐时，只允许继续购买同档并顺延该套餐。
- **发放对账**：`php artisan subscriptions:reconcile` 按订阅起止时间逐周期补建缺失的 `token_grants`，已存在或已消耗的周期不会重复补满。支付回调与后台续期也会自动执行幂等对账。
- **收银台**：支付成功页会区分「已发放至套餐余额」和「已入账、待生效」，并显示具体生效时间，避免已付款但面板暂时没有可用余额的误解。
- **API 字段**：`/api/me` 的 `subscription` 包含 `active`、`queued_plans`、`next_plan`；钱包包含 `balance`、`points`、`plan_balance`；扣费日志记录 `billing_source`（`plan_balance` / `balance` / `points` / `mixed` / `none`）。

## 目录结构

```
D:\ZhongZhuan
├─ server\                     Laravel 应用（Web 根目录是 server\public）
│  ├─ app\Services\Relay\      中转核心：渠道路由、协议适配、SSE、计费、上下文压缩
│  ├─ app\Services\ProviderProbe.php  厂商模型探测与连通性测试
│  ├─ node-relay\              Node 中继：Chat Completions / Completions / Embeddings / Models
│  ├─ config\providers.php     厂商预设（Base URL、协议、推荐模型）
│  ├─ database\relay.sqlite    SQLite 数据库
│  └─ public\
│     ├─ index.html            官网首页
│     ├─ models\               公开模型广场页面
│     ├─ site\                 官网样式与脚本（含模型广场样式）
│     ├─ console\              用户控制台入口
│     ├─ _admin\               站点后台入口
│     ├─ install\              首次安装向导（无需命令行）
│     ├─ invoices\             用户发票电子票据
│     ├─ assets\               站点 Logo 与电子收据中文字体
│     ├─ admin\                控制台 SPA 与旧入口跳转
│     └─ vendor\               本地化的 Vue / Element Plus / ECharts
├─ deploy\                     Nginx / Apache 配置示例
├─ docs\API.md                 接口文档
└─ start.bat                   启动中转站（默认 8000 端口）
```

## 快速启动

环境要求：PHP 8.2+（需要 `pdo_sqlite`、`curl`、`mbstring`、`openssl`、`fileinfo`），Windows 下可直接用 phpstudy 自带的 PHP 8.2.9。

`start.bat` 默认用 **Node.js 反向代理 + 6 个 PHP 内置 worker** 启动，解决 Windows 下 PHP 内置服务器单线程导致后台一直转圈的问题。生产环境推荐 Nginx 反向代理到 `php-fpm`，并把 `/v1/chat/completions` 等接口分流到 `server/node-relay`；纯 PHP 也能运行，但长回答和公开中转会继续受 PHP-FPM / 网关超时限制。Node 中继的启动方式见 [Node 中继部署](docs/NODE_RELAY.md)。

1. 双击 `start.bat`
2. 打开 <http://127.0.0.1:8000/_admin/>，用 `admin` / `admin123456` 登录
3. 「渠道管理」→ 新建渠道 → 选厂商（例如硅基流动）→ 填 API Key → 点「测试并获取模型」→ 勾选模型 → 保存
4. 「模型与价格」→ 确认模型已启用、倍率/上下文/能力正确；如果显示「无渠道」，回到渠道把模型名加进去
5. 打开 <http://127.0.0.1:8000/console/> 登录用户账号，在「令牌管理」新建令牌，复制 `sk-` 开头的 Key
6. 用下面的命令测试

```bash
curl http://127.0.0.1:8000/v1/chat/completions \
  -H "Authorization: Bearer sk-你的Key" \
  -H "Content-Type: application/json" \
  -d '{"model":"Qwen/Qwen3-8B","messages":[{"role":"user","content":"你好"}],"stream":true}'
```

## 计费规则

- 内部额度单位默认 `500000 额度 = 1 美元`，可在「系统设置 → 额度与计费 → 额度换算」直接改，不用改 `.env`
- `.env` 的 `RELAY_QUOTA_PER_USD` 只是初始默认值
- 模型倍率 1 = `$2 / 100 万 tokens`，与 New API 口径一致
- 单次扣费：`输入 tokens × 输入倍率 + 输出 tokens × 输出倍率`
- 图片等按次计费模型：在「模型与价格」里设置「固定额度」，例如 40000 额度 ≈ $0.08 / 张
- 上游没有返回 usage 时，会按字符数估算并标记为「估算」

## 客户端接入

OpenAI SDK / 任意兼容客户端，把 `base_url` 指向 `http://你的域名/v1`，Key 填令牌即可。控制台「接入文档」页有 cURL、Python、Node.js 三份可直接复制的示例。

如果第三方客户端本身是本地 HTML、直接双击用 `file://` 打开，浏览器会以 `Origin: null` 发起跨域请求。服务端已经对所有 `/v1/*` 的 `OPTIONS` 预检返回 CORS 头，地址可以填：

```text
http://127.0.0.1:8000/v1
```

不要填成 `http://127.0.0.1:8000/v1/chat/completions`；Base URL 只到 `/v1` 这一层。API Key 必须填控制台「令牌管理」里生成的 `sk-` 开头令牌，不能留空。若客户端仍然报跨域，优先确认它请求的是 `http://127.0.0.1:8000` 而不是 `https://`，并强制刷新页面。

Claude Code 使用 Anthropic 协议：

```bash
export ANTHROPIC_BASE_URL=http://127.0.0.1:8000
export ANTHROPIC_AUTH_TOKEN=sk-你的Key
```

注意：`/v1/messages` 现在会优先直连 Anthropic 类型渠道；如果没有 Anthropic 渠道，会自动把 Anthropic 请求转换为 OpenAI Chat 请求，再把响应转换回 Anthropic 格式（流式响应会合成为 Anthropic SSE 事件）。`/v1beta/models/{model}:generateContent` 是 Gemini 原生入口，内部同样会转换为 Chat 请求。

## 模型能力与请求参数

在「站点后台 → 模型与价格」里，每个模型可以单独设置：

| 字段 | 作用 |
| --- | --- |
| `context_window` | 上下文窗口，默认 32768；请求超出时自动压缩较早消息 |
| `max_output` | 最大输出；请求未传 `max_tokens` 时作为默认值 |
| `supports_tools` | 工具调用，OpenAI 兼容渠道原样透传 `tools` / `tool_choice` |
| `supports_vision` | 图片输入，支持 `image_url` 的 base64 data URL 或公网图片地址 |
| `supports_reasoning` | 思考模式，支持 `reasoning_effort`、`thinking`、`thinking_budget` 等参数 |

上下文压缩由 `RELAY_CONTEXT_COMPRESS=true` 控制，默认开启；保留最近 `RELAY_CONTEXT_KEEP_RECENT=8` 条消息，system 消息始终保留。压缩只影响发给上游的请求，不会改动数据库里的对话。

## 生产部署

- 推荐混合部署：Laravel + PHP-FPM 负责站点、控制台、后台、令牌、支付和其余协议；Node 22+ 中继负责 `/v1/chat/completions`、`/v1/completions`、`/v1/embeddings`、`/v1/models`。完整步骤见 [Node 中继部署](docs/NODE_RELAY.md)，配置模板在 `deploy/nginx-node-relay.conf.example` 和 `deploy/zz-relay-node.service.example`。
- 纯 PHP 也能运行：`docs/DEPLOY.md` 里保留了 Nginx/Apache + PHP-FPM 的方式，但公开中转、长回答、R1 reasoning 和图片 base64 仍可能被 PHP-FPM、网关或 WAF 限制。
- Web 根目录：源码仓库指向 `server/public`；GitHub 扁平发布包指向包根目录下的 `public`。不要把 Web 根目录指向项目根目录。
- Node 中继只监听 `127.0.0.1:8787`，由 Nginx 四个精确路径反代；关闭 `proxy_buffering` / `gzip`，`proxy_read_timeout` 建议 3600 秒。PHP 侧仍保留 `fastcgi_read_timeout 600s` 给其余接口。

共享虚拟主机不能把根目录指向 `server/public`（扁平发布包对应 `public`）时，按实际运行目录补伪静态；规则目标都是该目录下的 `index.php`：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

Apache 使用：

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [L]
```

如果面板有“默认文档”，在 `fileinfo` 无法开启的测试环境里按下面顺序填，让静态首页优先，避免首页走 `response()->file()` 触发 500：

```text
index.html
index.php
versions.php
index.htm
default.php
default.htm
default.html
```

Nginx 对应配置是 `index index.html index.php;`。

`index.php` 不能删除，API、安装器和后台路由还要使用它。正式环境开启 `fileinfo` 后，应恢复 `index.php` 优先，或直接把根目录指向 `server/public`（扁平发布包为 `public`）。完整说明见 [共享虚拟主机部署](docs/SHARED_HOSTING.md)。

- PHP 建议关闭 `output_buffering`，`max_execution_time=0`
- 正式环境请把 `.env` 里的 `APP_DEBUG` 改为 `false`，并修改默认账号密码
- 数据库默认 SQLite，适合单机小流量；并发较高时建议切换 MySQL：

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=zz_relay
DB_USERNAME=root
DB_PASSWORD=你的密码
```

切换后执行 `php artisan migrate --seed`（在 `server` 目录，用 PHP 8.2 执行）。

> 当前 `.env` 与网页安装器都用 `DB_JOURNAL_MODE=MEMORY`，避免部分主机对 SQLite journal 文件的写入限制。主机文件锁正常时可以改成 `WAL` 提升并发，或直接切 MySQL。

> 项目自带 `server/storage/cacert.pem`，`config/relay.php` 的 `cacert` 会自动传给所有 PHP cURL 请求。若部署到其他机器，保留这个文件即可；也可以用系统的 `curl.cainfo` 替代。

## 常用命令

在 `server` 目录下执行（把 `php` 换成你的 PHP 8.2 路径）：

```bash
php artisan migrate:fresh --seed   # 重置数据库并写入默认账号、价格、设置
php artisan route:list             # 查看全部路由
php artisan config:clear           # 修改 .env 后清缓存
```

## 已知限制

- **Realtime** 需要上游提供 OpenAI WebSocket 接口。Node 代理已经支持 WebSocket 透传，但当前只识别 `api.openai.com` 类型的 OpenAI 渠道；其他厂商的 Realtime 需要单独适配地址和鉴权头。
- **Files / Batches** 采用上游透传 + 本地资源映射，渠道是否支持取决于上游；硅基流动等只提供 Chat 的渠道会返回上游 404/400，这是上游能力限制，不是中转站报错。
- **Anthropic 图片生成**：Anthropic 官方 API 本身不提供图片生成，无法凭空适配；`/v1/images/generations` 对 Anthropic 渠道会返回明确错误。Gemini / Imagen 图片生成和 Gemini 图片编辑 / 变体已适配；OpenAI 兼容渠道继续走通用透传。
- **OAuth / 邮件**：GitHub / Google OAuth 和 SMTP 发信代码已接入，但需要你填入自己的 OAuth App、Client Secret 和 SMTP 账号；未配置时对应按钮会隐藏或返回 503。
- **易支付**：当前已配置你的商户 PID 和商户密钥，网关为 `https://pay.cyru.cn`；异步回调必须是公网地址，`127.0.0.1` / `localhost` 会自动使用 http，只能本地补单。正式上线前请在支付后台配置公网回调域名，并确认商户通道可用。
- **渠道健康检查**：现有本地 `server/proxy.mjs` 每 10 分钟自动执行一次 `channels:health`，同时刷新支持的上游余额并记录失败原因，连续失败 3 次会自动停用渠道；新的 `server/node-relay` 只负责 API 中转，不替代这个定时任务。纯 PHP 或混合部署都用 cron 执行 `php artisan schedule:run`，也可以在渠道页手动点「健康」或「全部健康检查」。
- **用户分组**：当前用于用户标记和管理筛选，分组差异化倍率尚未实现；需要按分组定价时可在 `BillingService` 里接 `user.group` 做倍率。
- `start.bat` 的自动健康检查依赖 Node 代理；如果回退到单进程 PHP，请手动运行 `php artisan channels:health` 或 `php artisan schedule:work`。

这些都可以在现有结构上继续扩展：协议适配在 `server/app/Services/Relay`，管理接口在 `server/app/Http/Controllers/Api`。
