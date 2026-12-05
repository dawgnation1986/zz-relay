# 云服务器部署

> 目录布局说明：源码仓库的 Laravel 根目录是 `server/`；GitHub 发布包已经改为扁平结构，包根目录就是 Laravel 根目录，Web 根目录是 `public/`。本文以源码仓库路径为例，发布包把开头的 `server/` 去掉即可。发布包安装步骤见 [发布包结构](PACKAGE_LAYOUT.md)。

项目支持两种首次初始化方式：共享虚拟主机优先用网页安装器（源码仓库是 `server/public/install/`，扁平发布包是 `public/install/`，不需要 SSH 或 Composer 命令），有 SSH 的服务器也可以用 CLI。网页安装器只在没有 `storage/app/install.lock` 时可用，安装完成后自动锁定。更完整的步骤和 404/403 排查见 [INSTALL.md](INSTALL.md)，目录职责见 [PROJECT_STRUCTURE.md](PROJECT_STRUCTURE.md)。

## 一、环境

- PHP 8.2+：`pdo_sqlite` 或 `pdo_mysql`、`curl`、`mbstring`、`openssl`、`fileinfo`、`session`、`json`
- GD 图像库：可选；后台“自动生成电子收据”需要
- Node.js 22+：生产环境推荐用于 Node 中继层（`/v1/chat/completions` 等）；`start.bat` 的本地 PHP 代理仍可用 Node 18+
- Nginx 或 Apache（推荐 Nginx）
- 可写目录：源码仓库为 `server/storage`、`server/bootstrap/cache`、`server/database`、`server/public/invoices`；扁平发布包去掉 `server/` 前缀
- 部署包内置 `vendor`；源码包需要自行执行 `composer install`

## 二、上传与初始化（二选一）

把整个项目上传到服务器，例如 `/var/www/zhongzhuan`，并确保网站根目录指向 `server/public`。

### 方式 A：网页安装器（共享虚拟主机，推荐）

1. 浏览器打开 `https://你的域名/install/`。Apache 会读取目录内的 `.htaccess`；Nginx 需要 `index index.php;`，并保证 `/install/` 能正常执行 PHP。
2. 部署包不预置安装密钥。用主机文件管理器新建 `server/storage/app/install.key`，内容填一段随机字符串；源码包同样按这个方式创建。
3. 填写站点名称、站点地址、数据库类型和管理员账号：
   - SQLite：自动使用 `server/database/relay.sqlite`，适合单机或小流量。
   - MySQL / MariaDB：填主机、端口、空数据库名、用户名和密码；安装器会先测试连接，库里有表会拒绝覆盖。
4. 提交后安装器在当前 PHP 进程内执行 `migrate --force --seed`，创建管理员，写入站点名称，并生成 `server/storage/app/install.lock`。
5. 安装成功后进入 `/_admin/` 后台；安装密钥会失效并尝试自动删除。

安装器的安全限制：

- `server/.env` 已存在且没有 `server/storage/app/install.in-progress` 时返回 403，避免覆盖已有站点。
- 目标数据库已有表且不是上一次未完成安装时，拒绝覆盖。
- 安装失败会保留 `install.in-progress`，可以刷新页面继续重试；成功后不要删除 `install.lock`，否则安装器会重新暴露。
- 部分主机不允许 PHP 删除文件，页面会提示手动删除 `install.key` 和 `install.in-progress`；`install.key` 即使残留也已被覆盖失效。
- 安装完成后可以删除整个 `server/public/install/` 目录，进一步减少入口；以后要重装再从部署包恢复。

### 方式 B：CLI（有 SSH 的服务器）

```bash
cd /var/www/zhongzhuan/server
composer install --no-dev --optimize-autoloader   # 部署包已有 vendor，可跳过
cp .env.example .env
php artisan key:generate
```

编辑 `.env`：

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://你的域名

DB_CONNECTION=sqlite
DB_DATABASE=/var/www/zhongzhuan/server/database/relay.sqlite
DB_JOURNAL_MODE=MEMORY
DB_SYNCHRONOUS=NORMAL

MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=465
MAIL_USERNAME=你的邮箱
MAIL_PASSWORD=你的授权码
MAIL_ENCRYPTION=ssl
MAIL_FROM_ADDRESS=你的邮箱
MAIL_FROM_NAME=ZZ中转站
```

后台「系统设置 → SMTP 邮件」保存后会覆盖 `.env` 的 `MAIL_*` 配置；SMTP 主机留空时继续使用 `.env`。修改后可在同一面板发送测试邮件。

SMTP 面板提供服务商预设：QQ、163、126、Gmail、Outlook、腾讯企业邮、阿里企业邮。选 QQ 只需填 QQ 号和授权码，主机、465 端口和 SSL 会自动填好，保存时自动补 `@qq.com`。

同一页下方可开启「API 余额预警」，侧栏「API 余额」页可查看每个上游渠道余额、手动改余额和立即检查。支持余额接口的上游会自动刷新；接口不可用时保留上次余额并记录失败原因，转手动维护。纯 PHP 也能执行全部业务逻辑；但生产环境的长回答和 SSE 建议使用方式 C 的 Node 中继，Laravel 继续负责管理端、支付和其余协议。用 Nginx + PHP-FPM 部署时，cron 仍需执行 `php artisan schedule:run`，或常驻 `php artisan schedule:work`。

创建数据库并初始化：

```bash
touch database/relay.sqlite
php artisan migrate --force --seed
php artisan config:clear
php artisan route:clear
chown -R www-data:www-data storage bootstrap/cache database
chmod -R ug+rw storage bootstrap/cache database
```

CLI 初始化后的默认管理员是 `admin / admin123456`，登录后立刻修改。网页安装器则使用你在安装表单里填写的管理员账号，不会保留默认密码。

## 三、启动方式

### 方式 A：纯 PHP + PHP-FPM（可运行，不推荐长回答生产）

Nginx 和 Apache 二选一即可，业务代码不需要改，两套配置示例都在 `deploy/`。PHP-FPM 本身支持并发，普通 HTTP 中转和 SSE 流式输出也能跑；但公开中转、长回答、R1 reasoning、图片 base64 这类场景会继续受 PHP-FPM、网关和 WAF 的请求体/超时限制。生产建议继续看下面的方式 C。

Nginx 关键配置：

```nginx
server {
    listen 443 ssl http2;
    server_name 你的域名;

    root /var/www/zhongzhuan/server/public;
    index index.php;

    client_max_body_size 50m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_read_timeout 600;
        fastcgi_buffering off;
    }

    # 可选：只有启用 Realtime 才需要，并需要另起 Node 代理
    location ^~ /v1/realtime {
        proxy_pass http://127.0.0.1:8000;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_read_timeout 600;
    }
}
```

不需要 Realtime 时删掉 `/v1/realtime` 这段即可，其他 `/v1/*` 请求会直接进入 PHP-FPM。Apache 配置见 `deploy/apache-vhost.conf.example`，同样不需要 Node。

小皮面板、宝塔等面板会自己生成站点配置。如果面板的 `location /` 里 include 了 `public/nginx.htaccess`，确认该文件不是空的；仓库已预置：

```nginx
try_files $uri $uri/ /index.php?$query_string;
```

否则静态首页和控制台能打开，但 `/api/auth/login`、`/api/auth/register` 会由 Nginx 直接返回 404。判断方法和完整排查见 [INSTALL.md](INSTALL.md)。

### 方式 B：Node 代理 + PHP worker（和本机一致）

适合单机小流量，Node 同时处理 HTTP 并发和 WebSocket：

```bash
cd /var/www/zhongzhuan/server
PHP_BIN=/usr/bin/php PORT=8000 PHP_WORKERS=6 node proxy.mjs
```

前面再用 Nginx 反向代理到 `127.0.0.1:8000`，并转发 WebSocket Upgrade。

systemd 示例：

```ini
[Unit]
Description=ZZ Relay
After=network.target

[Service]
WorkingDirectory=/var/www/zhongzhuan/server
Environment=PHP_BIN=/usr/bin/php
Environment=PORT=8000
Environment=PHP_WORKERS=6
ExecStart=/usr/bin/node proxy.mjs
Restart=always
User=www-data

[Install]
WantedBy=multi-user.target
```

### 方式 C：Node 中继 + Laravel 管理端（推荐生产）

这是当前推荐的混合架构：

- Laravel + PHP-FPM：站点、控制台、后台、令牌、充值、支付、发票、安装器，以及 `messages`、`responses`、图片、音频、files、batches。
- Node.js：只接管 `POST /v1/chat/completions`、`POST /v1/completions`、`POST /v1/embeddings`、`GET /v1/models`，负责长连接、SSE 和长耗时上游。
- 两边共用同一个数据库和同一张 `tokens` / `channels` / `model_prices` / `relay_logs` 表。

完整步骤见 [Node 中继部署](NODE_RELAY.md)，配置模板：

- `deploy/nginx-node-relay.conf.example`
- `deploy/zz-relay-node.service.example`

最短流程：

```bash
cd /var/www/zhongzhuan/server/node-relay
# 扁平发布包：cd /var/www/zhongzhuan/node-relay
npm ci --omit=dev
node src/index.js
```

```bash
sudo cp deploy/zz-relay-node.service.example /etc/systemd/system/zz-relay-node.service
sudo systemctl daemon-reload
sudo systemctl enable --now zz-relay-node
```

Nginx 只把四个精确路径反代到 `127.0.0.1:8787`，其余 `/v1/*` 继续走 PHP-FPM。必须关闭代理缓冲、压缩和缓存，并把 `proxy_read_timeout` 调到 3600 秒。

### 方式 D：共享虚拟主机（不推荐正式运营）

Laravel 本身可以跑在 Apache + PHP 的共享虚拟主机上，网页安装器也已经覆盖“没有 SSH/Composer”的初始化场景。但这类主机通常缺少 cron 和自定义缓冲配置，API 中转站会遇到明显限制。至少要同时满足：

- 能把网站根目录指向 `server/public`，不能把 `.env`、`server/storage` 暴露到公网
- PHP 8.2+，并启用 `pdo_sqlite` 或 `pdo_mysql`、`curl`、`mbstring`、`openssl`、`fileinfo` 等扩展
- 支持 `mod_rewrite`，`server/public/.htaccess` 已自带 Laravel 伪静态
- `server/storage`、`server/bootstrap/cache`、`server/database`、`server/public/invoices` 可写
- 用网页安装器完成初始化，或上传本地 `vendor` 后执行 `php artisan migrate --force`
- 有 cron，至少能定时执行 `php artisan schedule:run` 或 `php artisan channels:health`
- 支持关闭 FastCGI/PHP 输出缓冲；否则 SSE 流式输出会变成一次性返回
- 普通共享主机通常不支持 WebSocket，`/v1/realtime` 不可用；不接 Realtime 时不影响普通文本/图片中转
- SQLite 在共享主机上并发和文件锁不稳定，正式使用建议切换 MySQL

如果主机不能设置 `server/public` 为根目录，或者没有 cron，建议直接换轻量云服务器/VPS，不要用共享虚拟主机硬部署。

## 四、从旧服务器迁移

1. 旧服务器后台「系统设置 → 配置导入导出」点击「导出全部配置」。
2. 新服务器通过 `/install/` 网页安装器或 CLI 完成环境、`.env` 和数据库初始化。
3. 新服务器后台导入刚才的 JSON，渠道、模型价格、站点信息、账号与登录、OAuth、SMTP 邮件和支付配置会一起恢复。
4. 到「支付管理」把异步回调地址改成 `https://你的域名/api/pay/notify`，同步返回地址改成 `https://你的域名/pay/return`。
5. 用测试金额下一个订单，确认能打开收银台；支付回调必须在公网可访问。

导出文件包含上游 API Key 和支付密钥，不要提交到 Git，也不要放在公开目录。

## 五、支付上线检查

- `APP_URL` 必须是公网 HTTPS 域名。
- 易支付后台的商户 PID / 密钥必须和「支付管理」一致。
- 易支付商户后台如果只开通支付宝，后台「已开通支付方式」只勾选支付宝。
- 回调地址必须是 `https://你的域名/api/pay/notify`，不能用 `127.0.0.1`。
- 回调被 Cloudflare / WAF 拦截时，给 `/api/pay/notify` 加白名单或关闭 Bot Fight Mode。
- 用户已付款但回调丢失时，管理员可在充值订单里点「补单到账」，该操作会写审计日志。

## 六、常见问题

- **`/install/` 返回 404**：确认网站根目录指向 `server/public`，目录 `server/public/install/index.php` 存在；Nginx 的 `index` 要包含 `index.php`，Apache 要允许 `.htaccess`。
- **`/install/` 返回 403 或提示安装器已锁定**：服务器上已有 `server/.env`，且没有 `install.in-progress`。全新部署请先备份并重命名 `.env`；已安装站点请直接进后台。
- **安装提示数据库已经有表**：换一个空库，或先备份并清空目标库；安装器不会覆盖已有业务数据。
- **安装成功但 `install.key` 还在**：部分主机不允许 PHP 删除文件。密钥内容已经被覆盖为 `installed`，不会再被接受；按页面提示手动删除即可。
- **后台一直转圈**：确认没有用单进程 `php -S`；本地用 `start.bat` 的 Node 代理 + 多 PHP worker，生产用 PHP-FPM。Node 中继只负责 `/v1/*` 接口，不参与后台页面。
- **收银台提示商户不存在**：PID 填错，或密钥不是该商户的「用户密钥」。
- **支付成功不到账**：先看 `server/storage/logs/payment.log` 的 `notify` 记录，再检查签名、金额和回调地址是否公网可达。
- **本地回调变成 https**：本地地址会自动规范成 `http://127.0.0.1`；不要在本地使用 HTTPS 回调，正式环境再换域名。
