# Node 中继混合部署

这套部署不再尝试适配共享虚拟主机。Laravel 继续负责站点、控制台、后台、令牌、充值、支付、发票和安装器；Node.js 只接管 OpenAI 兼容的高频中转接口，解决 PHP-FPM / 共享主机在长回答、SSE 和大请求体上的限制。

## 分流范围

Nginx 将以下路径转给 Node：

- `POST /v1/chat/completions`
- `POST /v1/completions`
- `POST /v1/embeddings`
- `GET /v1/models`

以下路径继续由 Laravel 处理：

- `POST /v1/messages`、`POST /v1/messages/count_tokens`
- `POST /v1/responses`
- `POST /v1/images/*`
- `POST /v1/audio/*`
- `/v1/files/*`、`/v1/batches/*`
- `/v1beta/*`（Gemini 原生）
- `/console`、`/_admin`、`/api/*`、`/install`

Node 和 Laravel 共用同一个数据库、同一张 `tokens` 表、同一套 `channels` / `model_prices` / `settings` / `relay_logs`。不存在两套用户或两套计费。

## 为什么不让 Node 接管全部 `/v1`

当前 PHP 已经实现了 Anthropic、Gemini、Responses、图片、音频、文件和 batches。Node 这一层先接管最影响体验的聊天补全和模型列表，风险最小；确认稳定后，再逐项迁移其余协议。不要一次性把所有 `/v1/*` 切到 Node。

## 环境要求

- Node.js 22 或更高版本
- Nginx
- MySQL / MariaDB（生产推荐）
- PHP 8.2 + PHP-FPM（Laravel 管理端仍需要）
- 如果继续用 SQLite，Node 会读取 Laravel `.env` 的 `DB_JOURNAL_MODE`（`WAL` / `MEMORY` / `DELETE` 等）；并发高时用 MySQL 或 `WAL`，不要两个进程同时写同一个 `MEMORY` 模式库。
- systemd 示例使用 `User=www-data`，必须保证该用户可以读取 Laravel `.env`；SQLite 模式下还要能写 `database/relay.sqlite` 和 `database/` 目录

## 安装

源码仓库部署时，Node 目录是 `server/node-relay`；GitHub 扁平发布包没有 `server/` 前缀：

```bash
# 源码仓库
cd /var/www/zhongzhuan/server/node-relay
# 扁平发布包改成
# cd /var/www/zhongzhuan/node-relay

npm ci --omit=dev
```

Node 会自动读取上级 Laravel 的 `.env`：

- 源码仓库：`server/.env`
- 扁平发布包：包根目录 `.env`

必须确认以下值和 PHP 侧一致：

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=zz_relay
DB_USERNAME=zz_relay
DB_PASSWORD=change-me

APP_KEY=base64:...
RELAY_TIMEOUT=300
RELAY_MAX_RETRY=3
```

`APP_KEY` 用于解密 `channels.api_key`。修改 `APP_KEY` 后必须同时重启 PHP 和 Node，否则 Node 无法解密渠道密钥。

Node 自己的配置在 `node-relay/.env`，可从 `.env.example` 复制：

```bash
cp .env.example .env
```

至少确认：

```dotenv
NODE_RELAY_HOST=127.0.0.1
NODE_RELAY_PORT=8787
NODE_RELAY_TRUST_PROXY=true
NODE_RELAY_MAX_BODY_BYTES=67108864
NODE_RELAY_IDLE_TIMEOUT=90
```

`NODE_RELAY_IDLE_TIMEOUT` 只约束 SSE 上游响应头返回之后的空闲时间，不会在首 token 前就把长思考请求切断；非流式请求只受总超时 `RELAY_TIMEOUT` 约束。R1 一类长回答建议把 `RELAY_TIMEOUT` 调到 600 秒以上，Nginx 的 `proxy_read_timeout` 要大于它。

不要把 `8787` 暴露到公网；只让 Nginx 访问 `127.0.0.1:8787`。

## 启动

```bash
node src/index.js
```

生产用 systemd：

```bash
sudo cp deploy/zz-relay-node.service.example /etc/systemd/system/zz-relay-node.service
sudo systemctl daemon-reload
sudo systemctl enable --now zz-relay-node
sudo systemctl status zz-relay-node
```

日志：

```bash
journalctl -u zz-relay-node -f
```

## Nginx

参考 `deploy/nginx-node-relay.conf.example`。关键点：

- 四个精确 `location =` 转到 Node；
- 其余 `/v1/` 仍走 Laravel；
- `proxy_buffering off`、`gzip off`；
- `proxy_read_timeout 3600s`、`proxy_send_timeout 3600s`；
- `proxy_http_version 1.1` 且 `Connection ""`；
- `client_max_body_size 64m`。

替换域名、项目路径和 PHP-FPM socket 后：

```bash
sudo nginx -t
sudo systemctl reload nginx
```

如果前面还有宝塔 WAF、Cloudflare 或其他网关，必须确认：

- 不再对 `/v1/chat/completions` 做 512KB 级别的请求体拦截；
- 不缓存 SSE；
- 读超时不低于 Node 的 `RELAY_TIMEOUT`，建议 3600 秒；
- 不把 `Content-Type: text/event-stream` 改写成普通 JSON。

共享虚拟主机通常没有常驻 Node 进程权限，也没有 Nginx 配置权限，这套方案不适用于共享主机。

## 验证

健康检查：

```bash
curl -sS http://127.0.0.1:8787/health
```

模型列表：

```bash
curl -sS https://api.example.com/v1/models \
  -H "Authorization: Bearer sk-你的令牌"
```

非流式：

```bash
curl -sS https://api.example.com/v1/chat/completions \
  -H "Authorization: Bearer sk-你的令牌" \
  -H "Content-Type: application/json" \
  -d '{"model":"你的模型","messages":[{"role":"user","content":"你好"}],"max_tokens":32}'
```

流式：

```bash
curl -N https://api.example.com/v1/chat/completions \
  -H "Authorization: Bearer sk-你的令牌" \
  -H "Content-Type: application/json" \
  -d '{"model":"你的模型","messages":[{"role":"user","content":"你好"}],"stream":true}'
```

应该持续收到 `data: {...}`，最后收到 `data: [DONE]`。

## 行为兼容

Node 侧按现有 Laravel 逻辑实现：

- Bearer / `x-api-key` / `x-goog-api-key` / `?key=` 取 Key
- Key 状态、过期、账号状态、IP 白名单
- 令牌模型白名单
- 用户余额和令牌额度预检
- RPM / TPM / 并发限制
- 渠道优先级、权重、模型映射、启用状态
- OpenAI、Azure OpenAI、Anthropic、Gemini 四种渠道类型
- Chat Completions 支持非流式 JSON 和 SSE；Completions、Embeddings 走非流式 JSON
- 上下文窗口压缩
- 按 `model_prices` 计费，写入 `relay_logs`
- 与 PHP 相同的 CORS 头
- 与 PHP 相同的 OpenAI 错误格式

Node 不写新的业务表，也不改数据库结构。

## 回滚

如果 Node 出问题，删除 Nginx 中四个 `location =` 块并 reload，流量会回到 PHP。数据库不需要回滚，因为 Node 只写原有的 `users`、`tokens`、`relay_logs`。

回滚前先确认 PHP 侧的 `RELAY_TIMEOUT` 和 Nginx 的 `fastcgi_read_timeout` 足够大；否则长回答仍会在 PHP 层被切断。

## 常见问题

**502 Bad Gateway**

Node 没启动、端口不对，或 systemd 启动失败。先看：

```bash
systemctl status zz-relay-node
journalctl -u zz-relay-node -n 100
```

**401 / 403**

Key 不存在、被禁用、过期、账号禁用、IP 白名单不匹配，或令牌不允许该模型。用 `/v1/models` 先确认 Key 能通过鉴权。

**429**

触发了 RPM、TPM 或并发限制。看响应头的 `Retry-After`。

**500 / 渠道密钥解密失败**

Node 的 `APP_KEY` 和 PHP 不一致，或渠道密钥不是 Laravel 加密格式。检查两边 `.env`，改完后重启 Node。

**流式没有实时输出**

检查 Nginx 是否还有 `proxy_buffering on`、`gzip on`，以及 CDN/WAF 是否缓存了 SSE。

**长回答仍被切断**

检查 Nginx `proxy_read_timeout`、上游网关超时、Node `RELAY_TIMEOUT`。Node 默认 300 秒，Nginx 示例给到 3600 秒。
