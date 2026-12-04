# 云服务器部署

当前项目没有网页安装器。首次访问只会打开官网，不会自动创建数据库或管理员；部署需要在服务器上执行一次初始化命令。这样避免把写 `.env`、建库、建管理员这种高权限操作暴露在公网。

## 一、环境

- PHP 8.2+：`pdo_sqlite`、`curl`、`mbstring`、`openssl`、`fileinfo`
- Node.js 18+：仅 `start.bat` 本地并发启动和 Realtime WebSocket 转发需要；生产环境普通 HTTP 中转可以不用
- Nginx 或 Apache（推荐 Nginx）
- 可写目录：`server/storage`、`server/bootstrap/cache`、`server/database`

## 二、上传与初始化

把整个项目上传到服务器，例如 `/var/www/zhongzhuan`。

```bash
cd /var/www/zhongzhuan/server
composer install --no-dev --optimize-autoloader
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
DB_JOURNAL_MODE=WAL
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

同一页下方可开启「API 余额预警」，侧栏「API 余额」页可查看每个上游渠道余额、手动改余额和立即检查。支持余额接口的上游会自动刷新；接口不可用时保留上次余额并记录失败原因，转手动维护。业务代码全部由 PHP 执行，Node 不是必需依赖；本地 Node 代理每 10 分钟执行一次 `channels:health`，会顺带刷新余额并检查预警邮件。用 Nginx + PHP-FPM 部署时不需要 Node，只需用 cron 执行 `php artisan schedule:run`，或常驻 `php artisan schedule:work`。

创建数据库并初始化：

```bash
touch database/relay.sqlite
php artisan migrate --force --seed
php artisan config:clear
php artisan route:clear
chown -R www-data:www-data storage bootstrap/cache database
chmod -R ug+rw storage bootstrap/cache database
```

默认管理员是 `admin / admin123456`，登录后立刻修改。

## 三、启动方式

### 方式 A：Nginx + PHP-FPM（推荐）

Web 根目录必须指向 `server/public`。PHP-FPM 本身支持并发，不需要 Node 代理也能解决后台转圈；但 Realtime WebSocket 需要 Node 代理。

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

    location /v1/ {
        proxy_pass http://127.0.0.1:8000;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_buffering off;
        proxy_read_timeout 600;
    }

    location /v1/realtime {
        proxy_pass http://127.0.0.1:8000;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_read_timeout 600;
    }
}
```

如果只做普通文本/图片中转、不需要 Realtime，可以只保留 PHP-FPM，不启动 Node。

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

### 方式 C：共享虚拟主机（不推荐正式运营）

Laravel 本身可以跑在 Apache + PHP 的共享虚拟主机上，但这类主机通常缺少 SSH、Composer、cron 和自定义缓冲配置，API 中转站会遇到明显限制。至少要同时满足：

- 能把网站根目录指向 `server/public`，不能把 `.env`、`server/storage` 暴露到公网
- PHP 8.2+，并启用 `pdo_sqlite`、`curl`、`mbstring`、`openssl`、`fileinfo` 等扩展
- 支持 `mod_rewrite`，`server/public/.htaccess` 已自带 Laravel 伪静态
- `server/storage`、`server/bootstrap/cache`、`server/database` 可写
- 有 SSH/Composer，或把本地 `vendor` 一起上传；能执行 `php artisan migrate --force`
- 有 cron，至少能定时执行 `php artisan schedule:run` 或 `php artisan channels:health`
- 支持关闭 FastCGI/PHP 输出缓冲；否则 SSE 流式输出会变成一次性返回
- 普通共享主机通常不支持 WebSocket，`/v1/realtime` 不可用；不接 Realtime 时不影响普通文本/图片中转
- SQLite 在共享主机上并发和文件锁不稳定，正式使用建议切换 MySQL

如果主机不能设置 `server/public` 为根目录，或者没有 CLI/cron，建议直接换轻量云服务器/VPS，不要用共享虚拟主机硬部署。

## 四、从旧服务器迁移

1. 旧服务器后台「系统设置 → 配置导入导出」点击「导出全部配置」。
2. 新服务器完成上面的环境、`.env`、`migrate` 初始化。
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

- **后台一直转圈**：确认没有用单进程 `php -S`；生产用 PHP-FPM，或按方式 B 启动 Node 代理。
- **收银台提示商户不存在**：PID 填错，或密钥不是该商户的「用户密钥」。
- **支付成功不到账**：先看 `server/storage/logs/payment.log` 的 `notify` 记录，再检查签名、金额和回调地址是否公网可达。
- **本地回调变成 https**：本地地址会自动规范成 `http://127.0.0.1`；不要在本地使用 HTTPS 回调，正式环境再换域名。
