# 安装与初始化

> 目录布局说明：源码仓库的 Laravel 根目录是 `server/`；GitHub 发布包已经改为扁平结构，解压后的包根目录就是 Laravel 根目录，Web 根目录是 `public/`。本文命令和路径以源码仓库为例，发布包把开头的 `server/` 去掉即可。发布包安装步骤见 [发布包结构](PACKAGE_LAYOUT.md)。

项目支持两种初始化方式，二选一：

- 网页安装器 `/install/`：适合共享虚拟主机，不需要 SSH、Composer 或 `php artisan`。
- CLI：适合有 SSH 的云服务器，使用 `php artisan migrate --force --seed`。

不要在同一套代码上同时跑两种方式。网页安装器要求是干净的 `.env` 和空数据库；CLI 则要求先复制 `.env`。已有正式站点不要直接重装，先在独立目录或新域名下测试。

## 一、先准备环境

### 1. Web 根目录

源码仓库的 Web 根目录是：

```text
D:\ZhongZhuan\server\public
```

Linux 示例：

```text
/var/www/zhongzhuan/server/public
```

GitHub 扁平发布包的 Web 根目录是包根目录下的：

```text
public
```

不要把 Web 根目录指向项目根目录或 Laravel 根目录，否则 `.env`、`storage`、`vendor` 可能被公网访问，Laravel 路由也不会正常工作。

如果共享虚拟主机面板不允许把根目录指向 `server/public`，或者无法开启 `fileinfo`，先阅读 [共享虚拟主机部署](SHARED_HOSTING.md)。不要把固定根目录的测试包直接当成生产部署。扁平发布包的目录和安装步骤见 [发布包结构](PACKAGE_LAYOUT.md)。

Nginx 站点还必须配置 Laravel 的前端控制器回退。源码仓库预置：

```text
server/public/nginx.htaccess
```

扁平发布包对应：

```text
public/nginx.htaccess
```

内容为：

```nginx
try_files $uri $uri/ /index.php?$query_string;
```

小皮面板生成的站点配置会 `include` 这个文件。如果它是空的，首页、控制台和安装页可能仍能打开，但 `/api/auth/login`、`/api/auth/register` 会被 Nginx 直接返回 404，登录和注册都会失败。

快速判断：访问 `http://你的域名/index.php/api/auth/settings` 返回 200，而访问 `http://你的域名/api/auth/settings` 返回 Nginx 的 404，就是缺少这条规则。补上后重载 Nginx 或重启站点。

### 2. PHP 与扩展

PHP 8.2+，至少启用：

- `pdo`
- `pdo_sqlite` 或 `pdo_mysql`
- `mbstring`
- `curl`
- `openssl`
- `fileinfo`
- `session`
- `json`

后台自动生成电子收据还需要 GD。没有 GD 不影响安装和普通中转，但“自动生成电子收据”会失败。

### 3. 可写目录

```text
server/storage
server/storage/app
server/storage/framework
server/storage/logs
server/bootstrap/cache
server/database
server/public/invoices
```

Linux 常用权限：

```bash
chown -R www-data:www-data storage bootstrap/cache database public/invoices
chmod -R ug+rw storage bootstrap/cache database public/invoices
```

### 4. 数据库

网页安装器不会创建 MySQL 数据库本身，只会在你提供的空库上建表。先通过主机面板或 SQL 创建：

```sql
CREATE DATABASE zz_relay CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'zz_relay'@'localhost' IDENTIFIED BY '换成强密码';
GRANT ALL PRIVILEGES ON zz_relay.* TO 'zz_relay'@'localhost';
FLUSH PRIVILEGES;
```

共享虚拟主机通常在面板里填数据库名、用户名和密码，不需要执行上面的 SQL。记下主机、端口、库名、用户名、密码。

## 二、网页安装器（共享虚拟主机，推荐）

### 1. 首次打开首页

如果 `server/.env` 不存在，或者存在 `server/storage/app/install.in-progress`，`public/index.php` 会先显示“首次安装”引导页，不会直接抛 500；页面会在约 2.2 秒后自动跳转 `/install/`，也可以点击“进入安装向导”。

安装成功后写入 `server/storage/app/install.lock`，首页恢复为正常站点。若仍然看到 500，先确认服务器实际使用的是最新的 `public/index.php`，再重启 PHP 或清理 OPcache 后强制刷新。

### 2. 上传并解压

上传 `zz-relay-deploy-20261205.zip` 或源码包，解压后确认存在：

```text
server/public/install/index.php
server/public/install/.htaccess
server/vendor/autoload.php
server/.env.example
```

部署包已经带 `vendor`，不需要 Composer。

### 3. 创建安装密钥

用主机文件管理器新建：

```text
server/storage/app/install.key
```

文件内容填一段随机字符串，例如 32 位以上字母数字。不要把这个文件放到 `public` 目录，也不要把密钥写进前端页面。

安装器需要这个文件，是为了防止陌生人在站长之前打开安装器。源码包和部署包都不预置密钥，必须手动创建。

### 4. 确认是干净安装

首次安装时应该满足：

- `server/.env` 不存在；只有 `.env.example`。
- `server/storage/app/install.lock` 不存在。
- `server/storage/app/install.in-progress` 不存在。
- MySQL 目标库是空库；SQLite 则不需要提前建库。

如果 `.env` 已存在且没有 `install.in-progress`，安装器会返回 403，避免覆盖已有配置。如果 `install.lock` 存在，安装器会返回 404 锁定页。

### 5. 打开安装页面

生产环境：

```text
https://你的域名/install/
```

本地 `start.bat`：

```text
http://127.0.0.1:8000/install/
```

建议带末尾斜杠。当前版本也修复了本地 `/install` 不带斜杠的 404：`server/server.php` 现在会把目录请求交给目录内的 `index.php`。如果浏览器仍显示旧的 404，强制刷新或重启 `start.bat`。

### 6. 填写表单

- 安装密钥：粘贴 `server/storage/app/install.key` 的内容。
- 站点名称：显示在官网、控制台和邮件里的名称。
- 站点地址：完整 `http://` 或 `https://` 地址，不要带末尾斜杠。本地填 `http://127.0.0.1:8000`。
- 数据库类型：
  - SQLite：自动使用 `server/database/relay.sqlite`。
  - MySQL / MariaDB：填主机、端口、空数据库名、用户名、密码。
- 管理员用户名：3-32 位字母、数字、下划线或短横线。
- 管理员邮箱：用于登录和邮件。
- 管理员密码：至少 8 位，两次输入一致。

提交后安装器会做环境检查、数据库连接检查、空库检查，然后执行迁移和种子，创建管理员，写入站点名称，最后生成 `server/storage/app/install.lock`。

### 7. 安装成功之后

1. 打开 `/_admin/`，用刚才填写的管理员账号登录。
2. 打开 `/console/`，确认用户控制台正常。
3. 按页面提示处理 `install.key` 和 `install.in-progress`。正常 Linux 主机会自动删除；部分主机不允许 PHP 删除文件时，需要手动删除。
4. 确认 `server/storage/app/install.lock` 存在，不要删它，否则安装器会重新暴露。
5. 可选：删除 `server/public/install/` 整个目录，进一步减少入口；以后要重装再从部署包恢复。
6. 到后台配置 SMTP、支付、渠道和模型价格。

### 8. 本机 D 盘的已知现象

本机测试环境对 PHP 删除文件有拦截，安装成功页面可能提示：

```text
当前主机不允许安装器自动删除文件，请手动删除：
server/storage/app/install.key
server/storage/app/install.in-progress
```

此时 `install.key` 的内容已经被覆盖成 `installed`，旧密钥不会再被接受。按提示手动删除即可。正常 Linux 共享主机一般不会出现这个提示。

## 三、本地用 MySQL 试装

### 1. 不要直接拿当前正式项目试

当前 `D:\ZhongZhuan` 已有 `server/.env` 和 `server/database/relay.sqlite`，直接访问 `/install/` 会返回 403，这是保护逻辑，不是安装器坏了。

要试装，另建一份干净目录，例如：

```text
D:\ZhongZhuan-install-test
```

把 `dist\zz-relay-deploy-20261205.zip` 解压到该目录，得到：

```text
D:\ZhongZhuan-install-test\zz-relay\server
```

### 2. 创建空 MySQL 库

在 phpStudy 或其他 MySQL 工具里创建：

```sql
CREATE DATABASE zz_relay_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

本地常见连接信息：

```text
主机：127.0.0.1
端口：3306
库名：zz_relay_test
用户名：root
密码：你的 MySQL 密码
```

如果 3306 被占用，以实际端口为准。

### 3. 创建安装密钥并启动本地站点

```powershell
$server = 'D:\ZhongZhuan-install-test\zz-relay\server'
Set-Content -LiteralPath "$server\storage\app\install.key" -Value '本地测试随机密钥-请换成自己的' -Encoding ascii -NoNewline
```

启动独立端口，避免和当前 8000 站点冲突：

```powershell
D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe -d output_buffering=0 -d max_execution_time=0 -S 127.0.0.1:8010 -t "$server\public" "$server\server.php"
```

浏览器打开：

```text
http://127.0.0.1:8010/install/
```

填写 MySQL 信息和新的管理员账号，提交即可。

### 4. 安装后验证

```powershell
$body = @{ username = '你填的管理员'; password = '你填的密码' } | ConvertTo-Json
Invoke-RestMethod -Uri 'http://127.0.0.1:8010/api/auth/login' -Method Post -ContentType 'application/json' -Body $body
```

能返回 `token` 和 `user.role=admin` 就说明安装成功。

## 四、CLI 初始化（有 SSH 的服务器）

### 1. 进入 server 目录

```bash
cd /var/www/zhongzhuan/server
```

Windows 示例：

```powershell
cd D:\ZhongZhuan\server
```

### 2. 安装依赖

部署包已有 `vendor`，可以跳过：

```bash
composer install --no-dev --optimize-autoloader
```

源码包必须执行这一步。

### 3. 复制并编辑 .env

```bash
cp .env.example .env
php artisan key:generate
```

Windows PowerShell：

```powershell
Copy-Item .env.example .env
D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe artisan key:generate
```

编辑 `server/.env`：

```dotenv
APP_NAME="ZZ Relay"
APP_ENV=production
APP_DEBUG=false
APP_KEY=保持 key:generate 生成的值
APP_URL=https://你的域名
APP_TIMEZONE=Asia/Shanghai
```

SQLite 配置：

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/var/www/zhongzhuan/server/database/relay.sqlite
DB_JOURNAL_MODE=MEMORY
DB_SYNCHRONOUS=NORMAL
```

MySQL 配置：

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=zz_relay
DB_USERNAME=zz_relay
DB_PASSWORD=你的数据库密码
```

### 4. 执行迁移和种子

SQLite 先建空文件：

```bash
touch database/relay.sqlite
```

MySQL 先确保库是空的。

然后执行：

```bash
php artisan migrate --force --seed
php artisan config:clear
php artisan route:clear
php artisan view:clear
```

Windows：

```powershell
D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe artisan migrate --force --seed
D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe artisan config:clear
D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe artisan route:clear
D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe artisan view:clear
```

### 5. 权限和后台

```bash
chown -R www-data:www-data storage bootstrap/cache database public/invoices
chmod -R ug+rw storage bootstrap/cache database public/invoices
```

CLI 初始化后的默认管理员是：

```text
admin / admin123456
```

登录 `/_admin/` 后立即修改密码。网页安装器不会保留这个默认密码，它使用你表单里填写的管理员账号。

## 五、404 / 403 / 数据库报错排查

| 现象 | 常见原因 | 处理 |
| --- | --- | --- |
| `/install` 或 `/install/` 返回 404 | Web 根目录没有指向 `server/public`；`install/index.php` 不存在；本地 `server.php` 是旧版本 | 确认路径；更新到含 `server/server.php` 修复的版本；重启 `start.bat`；用 `/install/index.php` 测试 |
| `/api/auth/login` 或 `/api/auth/register` 返回 Nginx 404 | Nginx 没有把 `/api/*` 回退到 `index.php`；`public/nginx.htaccess` 为空或未 include | 写入 `try_files $uri $uri/ /index.php?$query_string;`，重载 Nginx；用 `/index.php/api/auth/settings` 对照验证 |
| 本地 `127.0.0.1:8000/install` 404 | 旧版 `server.php` 只为目录找 `index.html`，不找 `index.php` | 已修复，目录内有 `index.php` 会交给安装器；重启本地服务并强制刷新 |
| 返回 403 | 已有 `server/.env`，且没有 `install.in-progress` | 新站点先备份并重命名 `.env`；正式站点不要重装 |
| 返回 404 且提示安装已完成 | `server/storage/app/install.lock` 存在 | 已安装站点正常锁定；重装需先备份并移走 lock |
| 提示数据库已经有表 | 目标库不是空库 | 换空库；或备份后清空表；安装器不会覆盖 |
| `1071 Specified key was too long; max key length is 1000 bytes` | MySQL 默认表引擎是 MyISAM，或老版本 InnoDB；`utf8mb4` 下 `varchar(255)` 索引需要 1020 字节，超过 1000 字节 | 已修复：`password_reset_tokens`、`sessions`、`cache`、`jobs` 等默认迁移改用 120/191 长度，并增加 `Schema::hasTable` 判断，失败后可以直接重试 |
| MySQL 连接失败 | 主机/端口/库名/用户名/密码错误，或用户没有权限 | 用面板或 `mysql` 客户端先验证连接；确认库已创建 |
| 安装后登录失败 | 用了默认 `admin/admin123456`，但网页安装器已改成你填的账号 | 用安装表单里的管理员账号；忘记密码走找回或重建测试库 |
| 页面 500 | PHP 扩展缺失、目录不可写、日志有错 | 看 `server/storage/logs/laravel.log` 和 PHP 错误日志；检查 storage 权限 |

### 关于本次 404 的根因

本地 `start.bat` 使用 `server/server.php` 作为 PHP 内置服务器路由。旧版只处理目录下的 `index.html`，`/install` 和 `/install/` 都会落到 Laravel 前端控制器，而 Laravel 没有 `/install` 路由，所以显示 404。

现在 `server.php` 已补上：

```php
$indexPhp = rtrim($file, '/').'/index.php';
if (is_file($indexPhp)) {
    require $indexPhp;
    return true;
}
```

所以本地 `/install`、`/install/` 都会进入安装器。当前正式项目因为已有 `.env`，访问会变成 403，这是正常的“已有配置保护”，不是 404。

## 六、安装完成检查清单

- [ ] 网站根目录是 `server/public`
- [ ] `APP_URL` 是实际域名，没有末尾斜杠
- [ ] `APP_ENV=production`、`APP_DEBUG=false`
- [ ] 管理员密码已修改
- [ ] `install.lock` 存在，安装器已锁定
- [ ] `install.key` 已删除或已失效，`install.in-progress` 已清理
- [ ] `server/storage`、`bootstrap/cache`、`database`、`public/invoices` 可写
- [ ] 后台 SMTP、支付、渠道、模型价格已配置
- [ ] 易支付异步回调改为 `https://你的域名/api/pay/notify`
- [ ] 需要定时任务时配置 `php artisan schedule:run` 或 `schedule:work`
- [ ] 生产环境已备份 `.env` 和数据库
