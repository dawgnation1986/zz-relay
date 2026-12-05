# API 说明

Base URL：`http://127.0.0.1:8000`

> 生产环境混合部署时，`/v1/chat/completions`、`/v1/completions`、`/v1/embeddings`、`/v1/models` 由 `node-relay` 接管，其余 `/v1/*` 仍由 Laravel 处理。对客户端来说协议和鉴权方式不变。部署见 [Node 中继部署](NODE_RELAY.md)。

所有 `/v1/*` 接口都支持浏览器跨域：`OPTIONS` 预检返回 `204` 和 CORS 头，`Origin: null` 的本地 `file://` 页面也可以直接请求。第三方客户端填 `http://127.0.0.1:8000/v1`，不要带 `/chat/completions`，API Key 填 `sk-` 开头的令牌。

## 一、中转接口

所有接口使用令牌鉴权，支持以下任意一种：

```
Authorization: Bearer sk-xxxxxxxx
x-api-key: sk-xxxxxxxx
x-goog-api-key: sk-xxxxxxxx
```

Gemini 原生接口还可以用查询参数 `?key=sk-xxxxxxxx`。

### 1. 对话（OpenAI 格式）

`POST /v1/chat/completions`

```json
{
  "model": "Qwen/Qwen3-8B",
  "messages": [
    {"role": "system", "content": "你是一个助手"},
    {"role": "user", "content": "你好"}
  ],
  "stream": true,
  "temperature": 0.7,
  "reasoning_effort": "medium"
}
```

- 支持 `stream: true`，返回标准 SSE：`data: {...}` / `data: [DONE]`
- 上游是 Anthropic 或 Gemini 渠道时，系统会自动做请求与响应转换
- 上游未返回 usage 时，会在最后一个 chunk 补上估算的 usage
- `max_tokens` 未传时按「模型与价格 → 最大输出」补默认值；超过上下文窗口会自动压缩较早消息
- OpenAI 兼容渠道的 `tools` / `tool_choice` / `image_url` / `reasoning_effort` / `thinking` 会原样透传

工具调用示例：

```json
{
  "model": "Qwen/Qwen3-8B",
  "messages": [{"role": "user", "content": "北京天气如何？"}],
  "tools": [{
    "type": "function",
    "function": {
      "name": "get_weather",
      "description": "查询城市天气",
      "parameters": {"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]}
    }
  }]
}
```

图片输入示例（`image_url` 支持公网 URL 或 `data:image/png;base64,...`）：

```json
{
  "model": "Qwen/Qwen3-VL-8B-Instruct",
  "messages": [{
    "role": "user",
    "content": [
      {"type": "text", "text": "描述这张图"},
      {"type": "image_url", "image_url": {"url": "data:image/png;base64,..."}}
    ]
  }]
}
```

### 2. 对话（Anthropic 格式）

`POST /v1/messages`

```json
{
  "model": "claude-sonnet-4-20250514",
  "max_tokens": 1024,
  "system": "你是一个助手",
  "messages": [{"role": "user", "content": "你好"}],
  "stream": false
}
```

只路由到类型为 Anthropic 的渠道时原样透传；没有 Anthropic 渠道时，会自动转换为 OpenAI Chat 请求，再把响应转换回 Anthropic 格式。`stream: true` 时会合成 Anthropic SSE 事件。

`POST /v1/messages/count_tokens` 返回估算的 `input_tokens`。

### 3. Responses（OpenAI 新协议）

`POST /v1/responses`

```json
{
  "model": "Qwen/Qwen3-8B",
  "input": "用一句话解释什么是 API 中转站",
  "max_output_tokens": 200,
  "stream": false
}
```

返回 `object: response`、`output[].content[].type=output_text`、`output_text` 和 `usage.input_tokens/output_tokens`。内部会转换为 Chat Completions；`stream: true` 时返回 `response.created` / `response.output_text.delta` / `response.completed` 事件。

### 4. 向量

`POST /v1/embeddings`

```json
{"model": "text-embedding-3-small", "input": "hello world"}
```

### 5. 图片

`POST /v1/images/generations`

```json
{"model": "dall-e-3", "prompt": "a cat", "n": 1, "size": "1024x1024"}
```

OpenAI 兼容渠道原样转发；Gemini / Imagen 渠道会自动转换为 `generateContent` 或 `predict` 并返回 `b64_json`。按「模型与价格」里的固定额度扣费。Anthropic 官方 API 不支持图片生成，会返回明确错误。

`POST /v1/images/edits`（multipart，字段 `image`、`prompt`、`model`、`n`、`size`）和 `POST /v1/images/variations`（`image`、`n`、`size`）优先走 Gemini 图像模型的原生编辑；没有 Gemini 渠道时走 OpenAI 兼容渠道透传。

### 6. 音频

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| POST | `/v1/audio/speech` | 文本转语音，返回音频二进制 |
| POST | `/v1/audio/transcriptions` | 语音转文字，multipart |
| POST | `/v1/audio/translations` | 语音翻译，multipart |

请求体按 OpenAI 音频接口原样转发，`model` 会映射为渠道的上游模型名。

### 7. Rerank / Moderations

`POST /v1/rerank` 与 `POST /v1/moderations`，JSON 透传到 OpenAI 兼容渠道的 `/v1/rerank`、`/v1/moderations`。上游是否支持取决于渠道能力。

### 8. Files / Batches

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| GET/POST | `/v1/files` | 列表 / 上传（multipart） |
| GET/DELETE | `/v1/files/{id}` | 查询 / 删除 |
| GET | `/v1/files/{id}/content` | 下载文件内容 |
| GET/POST | `/v1/batches` | 列表 / 创建批处理 |
| GET | `/v1/batches/{id}` | 查询批处理 |
| POST | `/v1/batches/{id}/cancel` | 取消批处理 |

资源 ID 会记录在 `relay_resources` 表，后续查询会优先回到创建它的渠道；上游不支持时返回上游原始错误。

### 9. Gemini 原生接口

`POST /v1beta/models/{model}:generateContent`

```json
{"contents": [{"role": "user", "parts": [{"text": "你好"}]}]}
```

`POST /v1beta/models/{model}:streamGenerateContent` 返回 Gemini SSE。鉴权支持 `Authorization: Bearer sk-xxx`、`x-goog-api-key: sk-xxx` 或 `?key=sk-xxx`。

### 10. Realtime（WebSocket）

`ws://127.0.0.1:8000/v1/realtime?model=gpt-4o-realtime-preview`

本地 `server/proxy.mjs` 在 WebSocket upgrade 时调用内部解析接口，找到支持 OpenAI Realtime 的渠道并透传。当前只识别 `api.openai.com` 的 OpenAI 渠道；没有可用渠道时握手返回 `503`。生产环境的 `node-relay` 不处理 WebSocket，Realtime 仍走 Laravel 或本地代理。

### 11. 模型列表

`GET /v1/models` 返回当前已启用、已配置价格且至少有一个启用渠道包含的模型。

一个模型要真正可用，需要同时满足：`模型与价格` 里已启用、至少一个启用渠道的模型列表包含它。管理端模型列表里的「已接入 N / 无渠道」就是这条规则的直观提示。

### 错误格式

```json
{
  "error": {
    "message": "账户额度不足，请先充值或兑换兑换码",
    "type": "insufficient_quota",
    "code": "insufficient_quota"
  }
}
```

常见状态码：`401` Key 无效、`402` 额度不足、`403` Key 被禁用或模型不允许、`404` 模型未配置价格、`429` 触发 RPM/TPM/并发限制、`503` 无可用渠道、`502` 上游异常。`429` 会带 `Retry-After`。

### 限流与健康检查

- 令牌支持 `rpm_limit`、`tpm_limit`、`concurrency_limit`，`0` 表示不限制；计数在 `rate_limit_counters` 表里原子累加，跨 PHP worker 生效。
- `POST /api/admin/channels/{id}/health` 手动检查单个渠道并刷新余额；`POST /api/admin/channels/health/all` 检查全部。
- `php artisan channels:health` 可在命令行执行；本地 `server/proxy.mjs` 每 10 分钟自动执行一次，连续失败 3 次自动停用渠道，并顺带检查 API 余额预警。生产混合部署请用 cron 或 `schedule:work` 跑同一个命令，`node-relay` 本身不负责健康检查。
- 渠道表新增 `fail_count`、`last_error`、`auto_disabled`、`balance`、`balance_currency`、`balance_expires_at`、`balance_updated_at`、`balance_source`、`balance_error`、`balance_alert_at`、`balance_alert_type` 字段，后台渠道页会显示失败次数、余额和余额来源。
- 支持余额接口的上游自动查询；接口不可用或未提供接口时保留上次余额并标记 `balance_error`，管理员可在后台手动维护余额和到期时间。

## 二、控制台接口

除登录、注册、公开设置、公开价格和公开模型目录外，都需要 `Authorization: Bearer at_xxx`（登录返回的会话令牌，不是 sk- 开头的 API Key）。

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| POST | `/api/auth/login` | 登录，返回 token 与用户信息 |
| POST | `/api/auth/register` | 注册（需站点开启注册） |
| POST | `/api/auth/forgot-password` | 发送重置密码邮件 |
| POST | `/api/auth/reset-password` | 用邮件 token 重置密码 |
| GET | `/api/auth/verify-email` | 邮箱验证链接 |
| POST | `/api/auth/email/resend` | 重新发送验证邮件（需登录） |
| GET | `/api/auth/oauth/{provider}` | GitHub / Google OAuth 跳转 |
| GET | `/api/auth/oauth/{provider}/callback` | OAuth 回调 |
| GET | `/api/auth/settings` | 站点公开设置（含 `pricing_mode` 计费币种策略） |
| GET | `/api/public/pricing` | 公开价格表（无需登录，供官网使用） |
| GET | `/api/public/models` | 公开模型目录（无需登录）：已上线模型、参数、提供商、累计与近 7 天调用量 |
| GET | `/api/public/announcements` | 公开公告列表（无需登录）：只返回已发布且在生效时间内的公告 |
| GET | `/api/announcements` | 当前用户可见公告，支持 `status=all\|unread\|type` 和 `type=notice\|update\|maintenance` |
| POST | `/api/announcements/{announcement}/read` | 标记公告已读 |
| GET | `/api/invite` | 我的邀请码、链接、邀请人数、奖励形式（额度 / CNY / USD）、双方奖励和邀请记录 |
| GET | `/api/billing/summary` | 账单汇总：请求数、Token、额度、成功率、每日趋势、模型分布和调用明细，`start/end` 可选 |
| GET | `/api/billing/recharges` | 充值账单：已到账订单、原币金额、实付人民币和到账额度 |
| GET | `/api/billing/export` | 导出账单 CSV，`type=usage\|recharge`，其余筛选同汇总接口 |
| GET/POST | `/api/invoice/profiles` | 发票抬头列表 / 新增企业或个人抬头 |
| PUT/DELETE | `/api/invoice/profiles/{profile}` | 修改 / 删除自己的发票抬头 |
| GET/POST | `/api/invoices` | 我的发票申请 / 对已到账订单申请开票；开票记录含 `invoice_file_url`、`invoice_file_name` |
| GET/POST/PUT/DELETE | `/api/admin/announcements` | 后台公告管理，支持 `status` 与 `type` 筛选 |
| GET | `/api/admin/invites` | 邀请记录：邀请人、被邀请人、双方奖励、注册时间 |
| GET | `/api/admin/invoices` | 后台发票申请列表，支持 `status`、`search` 筛选 |
| POST | `/api/admin/invoices/{invoice}/file` | 上传或替换电子票据（multipart `file`，支持 PDF/JPG/PNG，最大 10MB） |
| POST | `/api/admin/invoices/{invoice}/generate` | 按订单与开票信息生成 PDF 电子收据，需先填写 `invoice_no`；生成文件会替换已有票据 |
| PUT | `/api/admin/invoices/{invoice}` | 编辑发票抬头、税号、邮箱、类型，标记已开票（`invoice_no`）或驳回（`status=rejected`、`remark`） |
| GET | `/api/me` | 当前用户；额外返回公告未读数 `announcement_unread` 和后台待处理发票数 `pending_invoices` |
| POST | `/api/logout` | 退出登录 |
| POST | `/api/password` | 修改密码 |
| GET | `/api/dashboard` | 用户仪表盘数据 |
| GET | `/api/usage` | 当前账号近 30 天用量：汇总、每日趋势、模型分布 |
| GET | `/api/models` | 可用模型与价格 |
| GET/POST/PUT/DELETE | `/api/tokens` | 令牌管理 |
| GET | `/api/logs` | 自己的调用日志 |
| POST | `/api/redeem` | 兑换码充值 |
| GET | `/api/recharge/options` | 在线充值金额选项、支付方式、可选币种 `currencies`、默认币种和美元汇率 |
| GET/POST | `/api/recharge/orders` | 我的充值订单 / 创建支付订单；body 增加 `currency=CNY\|USD`，返回 `amount`、`pay_amount`、`quota`、`exchange_rate` |
| GET/PUT | `/api/admin/payment/settings` | 易支付配置、充值币种 `currencies` 和美元折算汇率 `usd_rate` |
| GET | `/api/admin/payment/orders` | 充值订单列表，返回格式化时间和用户名 |
| GET | `/api/admin/payment/orders/export` | 按当前筛选导出充值订单 CSV |
| GET | `/api/admin/payment/summary` | 充值汇总：今日收入、待支付、累计收入与订单数 |
| POST | `/api/admin/payment/orders/{order}/simulate` | 补单到账（未支付/已关闭订单也可用） |
| GET | `/api/admin/config/export` | 导出全部配置 JSON |
| POST | `/api/admin/config/import` | 导入配置 JSON |
| GET | `/api/admin/dashboard` | 管理员仪表盘，含今日收入、可用模型、平均响应、待处理订单、待处理事件 `pending_events`、成功率、健康评级、警告、错误、最近充值订单、渠道健康 |
| GET/POST/PUT/DELETE | `/api/admin/users` | 用户管理，支持 `search`、`role` 筛选 |
| GET | `/api/admin/users/{id}` | 用户详情 dashboard：余额、用量、近 7 天、令牌、订单、最近调用 |
| GET | `/api/admin/users/export` | 按当前筛选导出用户 CSV |
| POST | `/api/admin/users/{id}/quota` | 调整额度（`delta` 正负均可） |
| GET/POST/PUT/DELETE | `/api/admin/channels` | 渠道管理 |
| GET | `/api/admin/balances` | API 余额汇总与每个渠道余额明细 |
| POST | `/api/admin/balances/refresh` | 刷新支持余额接口的渠道余额，失败时返回原因并保留上次值 |
| PUT | `/api/admin/balances/channels/{channel}` | 手动修改渠道余额、币种和到期时间 |
| GET/PUT | `/api/admin/balances/settings` | API 余额预警开关、阈值、提前天数和收件邮箱 |
| POST | `/api/admin/balances/check-alerts` | 立即检查余额并发送预警邮件 |
| GET | `/api/admin/providers` | 厂商预设（Base URL、协议、推荐模型） |
| POST | `/api/admin/channels/probe` | 用 `type/base_url/api_key` 拉取上游模型，可带 `model` 顺带测试 |
| POST | `/api/admin/channels/probe/test` | 用 `type/base_url/api_key/model` 测试单个模型 |
| POST | `/api/admin/channels/{id}/test` | 测试已保存渠道连通性 |
| GET/POST/PUT/DELETE | `/api/admin/prices` | 模型与价格，列表含 `channel_count` |
| GET/POST/DELETE | `/api/admin/codes` | 兑换码 |
| GET/PUT | `/api/admin/settings` | 站点设置，含 SMTP 邮件及服务商预设、API 余额预警、账号与登录、OAuth、`quota_per_usd`（多少额度 = 1 美元）、`pricing_mode`（`CNY` / `USD` / `USER`）和邀请奖励 `invite_reward_*`（含 `invite_reward_unit=quota\|CNY\|USD`） |
| POST | `/api/admin/settings/test-mail` | 使用当前 SMTP 配置发送测试邮件，body `{"email":"..."}` |
| GET | `/api/admin/logs` | 全站调用日志 |
| GET | `/api/admin/logs/export` | 按当前筛选导出调用日志 CSV |
| GET | `/api/admin/audit-logs` | 管理员操作审计日志 |
| POST | `/api/admin/channels/{id}/health` | 渠道健康检查 |
| POST | `/api/admin/channels/health/all` | 全部渠道健康检查 |

### 充值币种（CNY / USD）

- `payment_currencies` 控制可选币种，只接受 `CNY` 和 `USD`，默认两者都开；`payment_usd_rate` 是 1 美元折合人民币的汇率，默认 `7.2`。
- `POST /api/recharge/orders` 传 `currency=CNY` 时，`amount` 是人民币金额，`pay_amount=amount`，额度按 `payment_quota_per_cny` 计算；传 `currency=USD` 时，`amount` 是美元金额，`pay_amount=amount*payment_usd_rate`，额度按 `quota_per_usd` 计算。
- 返回字段：`currency`、`amount`、`pay_amount`、`exchange_rate`、`quota`。`pay_amount` 是提交给易支付网关的人民币实付金额，支付回调按它验签，不再直接比较原币 `amount`。
- 后台 `PUT /api/admin/payment/settings` 的 body 支持 `currencies: ["CNY","USD"]` 和 `usd_rate: 7.2`；订单导出和收入汇总使用 `pay_amount`。
- 当前没有独立的美元收单通道，USD 订单只是按汇率折算成人民币后走易支付；要直接收美元需要再接一个支持 USD 的网关。

### 公告、邀请、账单与发票

- 公告：后台 `POST/PUT /api/admin/announcements` 支持 `title`、`content`、`type`（`notice/update/maintenance`）、`pinned`、`status`、`starts_at`、`ends_at`。用户端 `GET /api/announcements?status=unread` 只看未读，`POST /api/announcements/{id}/read` 写入已读表；公开接口只返回已发布且在时间窗口内的公告。
- 邀请：注册 body 增加可选 `invite_code`；注册成功后由 `InviteService` 在同一事务里给邀请人和被邀请人加额度，并写 `invite_rewards`。`invite_reward_enabled` 关闭时只记录邀请关系，不发奖励；同一被邀请人只发一次。`invite_reward_unit` 为 `quota` 时按额度发放，为 `CNY` / `USD` 时按金额换算成额度到账（人民币按 `payment_quota_per_cny`，美元按 `quota_per_usd`），记录同时保存 `reward_unit`、`inviter_amount`、`invitee_amount`。
- 账单：`GET /api/billing/summary` 返回 `summary`、`series`、`models`、`logs`；`GET /api/billing/recharges` 返回已到账订单和 `pay_amount`。导出接口的 `type=usage` 是调用明细，`type=recharge` 是充值订单，均为 UTF-8 BOM CSV。
- 发票：`GET /api/invoices` 返回可开票订单和申请记录；`POST /api/invoices` body `{"order_id": 1, "profile_id": 2}`，也可以不传 `profile_id` 而直接传 `title`、`tax_no`、`email`、`type`。后台 `PUT /api/admin/invoices/{id}` body `{"status":"issued","invoice_no":"..."}` 或 `{"status":"rejected","remark":"..."}`；已开票和待处理状态不能重复申请同一订单。后台还可以用 `POST /api/admin/invoices/{id}/file` 上传 PDF/JPG/PNG 电子票据，记录返回 `invoice_file_url` 供用户预览和下载；`POST /api/admin/invoices/{id}/generate` 可生成带订单金额、抬头和发票号的 PDF 电子收据（付款凭证，不替代税务发票）；`PUT` 同时支持修改 `title`、`tax_no`、`email`、`type`。

### 易支付说明

- 后台「支付管理」可配置 `payment_enabled`、网关、商户 PID、密钥、已开通支付方式 `methods`、默认支付方式、1 元到账额度、单笔限额和商品名。
- 用户充值页只显示 `methods` 中已开通的支付方式；例如只开通支付宝时不会出现微信、QQ、网银。
- 创建订单：`POST /api/recharge/orders`，body `{"amount": 10, "pay_type": "alipay", "currency": "CNY"}`，返回 `order_no`、`pay_url`、`pay_amount` 和 `quota`。
- 订单列表：`GET /api/recharge/orders` 每条订单也带回 `pay_url`；前端只对 `pending` 订单显示「去付款」，点击直接回到收银台。
- 收银台：`GET /pay/checkout/{orderNo}?token=...` 自动提交到易支付网关。
- 异步回调：`POST /api/pay/notify`，按 ksort + MD5 验签，校验金额和订单状态，幂等发货。
- 同步返回：`GET /pay/return` 在 `trade_status=TRADE_SUCCESS` 且签名有效时也会补一次入账；本地收不到异步回调时不会一直停在“等待确认”。
- 本地地址会自动规范成 `http://127.0.0.1`；正式环境请使用公网 HTTPS 域名。
- 用户已付款但回调丢失时，后台订单列表可以「补单到账」；该操作绕过网关但仍然是幂等的，并写入审计日志。

### 运营面板

- 管理员仪表盘新增今日收入、今日到账订单数、待处理订单、今日新增用户、近 7 天调用成功率，并展示最近充值订单、渠道状态和渠道健康检查结果。
- 新增站点健康度、警告、错误三个板块：健康度按渠道可用性、7 天成功率、余额状态、24 小时错误率计算 A-E 评级；警告汇总余额、渠道、订单和 SMTP 风险；错误展示近 24 小时失败调用和服务端错误数。
- 支付管理页展示今日收入、待处理订单、累计收入、订单总数；订单表支持筛选、复制订单号和导出 CSV。
- 用户管理支持按角色筛选、导出 CSV；调用日志支持按模型、状态、用户名、日期筛选并导出 CSV。
- 导出文件均为 UTF-8 BOM 的 CSV，可直接用 Excel 打开；金额和额度均为原始数值，不包含公式。
- 用户仪表盘增加“接入速查”，直接显示当前站点的 `/v1` Base URL、Chat Completions 地址和复制按钮。

### 模型广场与用量统计

- `GET /api/public/models` 无需登录，返回所有启用且至少有一个启用渠道支持的模型。每个模型带 `providers`、`channels`、`channel_count`、`calls_total`、`calls_7d`、`last_called_at`，以及 `context_window`、`max_output`、`supports_tools`、`supports_vision`、`supports_reasoning`、价格字段。顶层 `summary` 返回 `model_count`、`provider_count`、`calls_total`。
- `GET /api/usage` 需要登录，返回当前账号的 `summary`、`series` 和 `models`。`summary` 包含总请求、总 Token、总消耗、今日/近 7 天/近 30 天数据、30 天成功率和令牌数；`series` 是 30 天逐日数据；`models` 按模型聚合请求数、Token、消耗和最近调用时间。
- 两个接口只读取元数据，不包含请求正文或响应正文。

### API 余额与预警

- 侧栏「API 余额」页汇总所有渠道的账户余额；仪表盘显示 API 总余额卡片，点击进入明细。
- 每个渠道记录 `balance`、`balance_currency`、`balance_expires_at`、`balance_updated_at`、`balance_source`、`balance_error`；支持余额接口的上游自动刷新，失败后保留上次值并转手动维护。
- 预警设置：`balance_alert_enabled`、`balance_alert_threshold`、`balance_expiry_warning_days`、`balance_alert_emails`。
- 任一渠道低于阈值、余额耗尽、已过期或将在设定天数内到期时，`channels:health` 每 10 分钟检查并发送一封汇总邮件；同一渠道同一类预警 24 小时内不会重复发送。
- 收件邮箱留空时自动发给管理员邮箱；SMTP 使用「系统设置 → SMTP 邮件」中的配置。
- SMTP 预设包含 QQ、163、126、Gmail、Outlook、腾讯企业邮、阿里企业邮；QQ 只需填 QQ 号和授权码，保存时自动补 `@qq.com` 并填好主机、端口和 SSL。

### 配置导入导出

- `GET /api/admin/config/export` 返回带 `Content-Disposition` 的 JSON 文件，包含 `settings`、`secrets`、`channels`、`prices`。
- `settings` 覆盖站点信息、额度计费、账号与登录、OAuth、SMTP 邮件（`mail_*`）、API 余额预警（`balance_alert_*`、`balance_expiry_warning_days`）、支付接口（`payment_*`）等全部站点设置；没有保存过的字段也会导出默认值。
- 渠道导出包含 `balance`、`balance_currency`、`balance_expires_at`、`balance_source`、`balance_error`，换服务器后余额、来源和到期时间一起恢复。
- `POST /api/admin/config/import` 接收同一份 JSON，覆盖同名渠道/模型/设置，并重新加密支付密钥、OAuth Secret 和 SMTP 密码。
- `settings` 不包含密钥；密钥单独放在 `secrets` 中（`payment_key`、`oauth_*_client_secret`、`mail_password`），导入时用新服务器的 `APP_KEY` 重新加密，所以换服务器也能用。
- 导出文件包含上游 API Key、支付密钥和 SMTP 密码，只能保存在安全位置。

### 渠道预设与探测

`GET /api/admin/providers` 返回内置厂商，每项包含 `id/name/type/base_url/key_url/note/suggested_models`。

```json
{
  "type": "openai_compatible",
  "base_url": "https://api.siliconflow.cn/v1",
  "api_key": "sk-xxx"
}
```

`POST /api/admin/channels/probe` 返回：

```json
{
  "ok": true,
  "models": [{"id": "Qwen/Qwen3-8B", "owned_by": "", "context_window": null, "max_output": null}],
  "total": 92,
  "test": null
}
```

创建渠道时可带 `provider` 和 `sync_prices=true`，系统会为渠道里尚未配置的模型自动创建价格记录。

### 模型价格字段

`POST/PUT /api/admin/prices` 支持：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `model` | string | 模型名，必须与渠道模型列表一致 |
| `type` | string | `chat` / `embedding` / `image` |
| `prompt_ratio` / `completion_ratio` | number | 输入/输出倍率，1 = $2 / 100 万 tokens |
| `fixed_quota` | integer | 按次固定额度，适合图片 |
| `context_window` | integer | 上下文窗口，默认 32768 |
| `max_output` | integer | 最大输出，默认 4096 |
| `supports_tools` | boolean | 工具调用 |
| `supports_vision` | boolean | 图片输入 |
| `supports_reasoning` | boolean | 思考模式 |
| `enabled` | boolean | 是否对外可用 |

分页接口统一返回：

```json
{"data": [], "total": 0, "page": 1, "last_page": 1}
```
