# 发布包结构与安装

项目现在有两种目录布局：

| 场景 | Laravel 根目录 | Web 根目录 |
| --- | --- | --- |
| 源码仓库 / 本地开发 | `server/` | `server/public/` |
| GitHub 发布包 | 解压后的包根目录 | `public/` |

源码仓库保留 `server/` 是为了把 Laravel 应用和 `docs/`、`deploy/`、`mock/`、启动脚本分开。GitHub 发布包已经改为扁平布局，适合虚拟主机面板直接选择 `public`。

## 一、发布包目录

解压发布包后，根目录应当直接看到：

```text
包根目录/
├─ app/
├─ bootstrap/
├─ config/
├─ database/
├─ public/              Web 根目录
├─ resources/
├─ routes/
├─ storage/
├─ node-relay/          Node 中继（可选生产组件，不影响纯 PHP 启动）
├─ vendor/              部署包内置；源码包需要 composer install
├─ artisan
├─ composer.json
└─ .env.example
```

同一个根目录下还可能保留：

```text
deploy/                  Nginx / Apache 配置示例
docs/                    项目文档
mock/                    本地模拟服务
README.md
```

`deploy/`、`docs/`、`mock/` 必须位于 `public/` 之外，不能通过网站直接访问。

`node-relay/` 也是独立目录，位于 `public/` 之外；生产使用它时需要安装 Node 22+ 并在 `node-relay` 下执行 `npm ci --omit=dev`。不启用 Node 中继时，可以保留目录不运行，Laravel 仍可独立工作。

## 二、虚拟主机安装步骤

### 1. 上传

把压缩包里的内容解压到网站账号根目录。解压后确认根目录下直接存在 `public`，而不是：

```text
zz-relay/server/public
```

如果压缩包被面板自动解压到一个子目录，需要把子目录里的内容移动到网站根目录，让 `public` 成为一级目录。

### 2. 设置运行目录

面板的“运行目录”选择：

```text
/public
```

如果面板只能选一级目录，扁平包正好可以让 `public` 出现在下拉框里。

### 3. 配置伪静态

Nginx：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

Apache 确保 `public/.htaccess` 生效，或使用：

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [L]
```

### 4. 默认文档

`public/` 下同时有 `index.php` 和 `index.html`。正式环境推荐 `index.php` 优先，让 Laravel 处理路由和首页：

```text
index.php
index.html
versions.php
index.htm
default.php
default.htm
default.html
```

如果主机没有开启 `fileinfo`，首页的 `response()->file()` 会返回 500；测试阶段可以临时把 `index.html` 放到第一位，让静态首页绕过 PHP：

```text
index.html
index.php
versions.php
index.htm
default.php
default.htm
default.html
```

这不是正式修复。正式环境应开启 `fileinfo`，恢复 `index.php` 优先。Nginx 对应配置：

```nginx
index index.php index.html;
```

Apache 对应 `DirectoryIndex index.php index.html`。`index.php` 不能删除，API、安装器和后台路由都依赖它。

### 5. PHP 扩展

至少启用：

- `pdo`
- `pdo_sqlite` 或 `pdo_mysql`
- `mbstring`
- `curl`
- `openssl`
- `fileinfo`
- `session`
- `json`

`fileinfo` 不能关闭。没有它时，首页的 `response()->file()` 会在猜 MIME 时返回 500，API 仍可能是 200。测试阶段的绕过方式见 [共享虚拟主机部署](SHARED_HOSTING.md)。

### 6. 安装

浏览器打开：

```text
https://你的域名/install/
```

安装密钥在：

```text
storage/app/install.key
```

安装器会把配置写到根目录的 `.env`，把 SQLite 文件写到 `database/relay.sqlite`，把锁文件写到 `storage/app/install.lock`。

### 7. 命令

在包根目录执行，不要再进入 `server`：

```bash
php artisan migrate --force --seed
php artisan config:clear
php artisan route:clear

chown -R www-data:www-data storage bootstrap/cache database
chmod -R ug+rw storage bootstrap/cache database
```

## 三、从旧包迁移

旧包的 Laravel 根目录是 `server/`，新包是包根目录。迁移时注意：

1. 备份旧站点的 `.env`、`database/`、`storage/`。
2. 新包解压后，把旧 `.env` 放到新包根目录。
3. 如果 `.env` 里的 `DB_DATABASE` 是绝对路径，改成新包根目录下的 `database/relay.sqlite`。
4. 把旧 `server/storage/app/install.lock` 迁移到新包 `storage/app/install.lock`，避免安装器重新暴露。
5. 删除 `bootstrap/cache/config.php`、`bootstrap/cache/routes-v7.php`，重新生成缓存。
6. 确认 `public/invoices`、`storage`、`bootstrap/cache`、`database` 可写。

如果只是测试站，直接按新包重新安装更简单。

## 四、常见错误

### 访问首页 500，API 正常

检查 PHP 是否启用 `fileinfo`。日志中出现下面内容就是这个原因：

```text
Unable to guess the MIME type as no guessers are available
```

### `/api/auth/settings` 404

伪静态没有把请求转发到 `index.php`。检查 Nginx `try_files`，或 Apache 是否允许 `.htaccess`。

### 解压后找不到 `public`

压缩包被解压到了子目录。把子目录内容上移到网站根目录，确保根目录直接有 `public`。

### 网站根目录选不到 `public`

确认扁平包已经解压到账号根目录，而不是保留 `zz-relay` 或 `server` 外壳。面板的运行目录列表只显示一级目录。

### 页面能开但登录接口 500

查看 `storage/logs/laravel.log`，优先检查 `fileinfo`、数据库连接和 `.env` 的 `APP_KEY`。

## 五、发布包和源码仓库的区别

- 源码仓库：开发结构，Laravel 在 `server/`；适合本地开发和有 SSH 的部署。
- 发布包：扁平结构，包根目录就是 Laravel 根；适合虚拟主机直接选 `public`。
- 两套结构的 `public/index.php`、`artisan`、`.env`、`storage` 相对路径都遵循 Laravel 默认约定，不需要改代码。
- 不要为了统一结构直接改源码仓库；发布时在打包阶段做扁平化。

## 六、以后怎么打扁平包

1. 以 `server/` 作为 Laravel 根，准备一个空的包根目录。
2. 把 `server/` 下的 `app`、`bootstrap`、`config`、`database`、`public`、`resources`、`routes`、`storage`、`tests`、`artisan`、`composer.json`、`composer.lock`、`.env.example`、`server.php`、`proxy.mjs` 等复制到包根目录；`server/README.md` 和 `server/.gitignore` 不复制，保留项目根的同名文件。
3. 部署包复制 `server/vendor`；源码包不要复制 `vendor`，让用户执行 `composer install`。
4. 项目根目录的 `deploy/`、`docs/`、`mock/`、`start.bat`、`start-mock.bat` 继续放在包根目录，不能放进 `public/`。
5. 修改包内 `start.bat` 的工作目录为 `cd /d "%~dp0"`，并把部署示例里的 `server/public` 改成 `public`。
6. 压缩时让 `public`、`app` 等目录直接位于 zip 根目录，不要再套 `zz-relay/` 或 `server/`。
7. 检查包根目录存在 `public/index.php`、`artisan`、`composer.json`，并且不存在顶层 `server/`。
8. 在 Release 里同时更新 `README.txt`、`sha256.txt` 和包内 `docs/PACKAGE_LAYOUT.md`。
