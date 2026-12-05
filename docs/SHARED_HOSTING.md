# 共享虚拟主机部署与 fileinfo 兼容

本文针对一类常见的共享虚拟主机场景：

- 面板不允许把网站根目录指向 `server/public`，只能选择 `/`、`/server` 等一级目录。
- 面板不允许自行安装 PHP 扩展，尤其是 `fileinfo`。
- 首页可以打开，或者只有静态页面能打开，但 `/api/auth/login`、`/api/auth/register` 返回 404 / 500。
- 模型广场、控制台、后台等静态页面正常，容易被误判为“程序没有问题”。

本文把“目录入口”“伪静态”“fileinfo 缺失”三个问题分开说明，并给出正式方案和仅用于测试的绕过方案。

## 一、先判断问题属于哪一层

按下面的顺序检查，不要一开始就改伪静态。

### 1. 标准部署的目录关系

标准结构：

```text
项目根/
└─ server/
   ├─ app/
   ├─ config/
   ├─ public/          Web 根目录
   │  ├─ index.php
   │  ├─ index.html
   │  ├─ models/
   │  ├─ console/
   │  └─ _admin/
   ├─ storage/
   └─ vendor/
```

标准 Web 根目录必须是：

```text
server/public
```

如果面板只能选到 `server`，访问 `/` 时实际执行的是 `server/index.php`；访问 `/public/` 时执行的是 `server/public/index.php`。这两种情况都不是标准入口，需要额外的入口转发或目录调整。

### 2. 三种典型现象

| 现象 | 常见原因 |
| --- | --- |
| `/`、`/console/`、`/_admin/` 能打开，`/api/...` 404 | Web 服务器没有把 `/api` 转发到 `index.php`，即伪静态未生效 |
| `/api/auth/settings` 返回 200，但 `/` 或 `/public/` 返回 500 | PHP 缺少 `fileinfo`，首页的 `response()->file()` 在猜 MIME 时抛异常 |
| `/models/`、`/console/` 能打开，但 `/` 500 | 静态文件被 Web 服务器直接返回，没有经过 PHP；首页经过 PHP 后触发了应用异常 |

`/models/` 正常不代表 Laravel 正常。它通常只是 Nginx 直接返回了 `models/index.html`，根本没有进入 PHP。

### 3. 最快的一组验证地址

把域名替换成自己的测试域名：

```text
https://你的域名/api/auth/settings
https://你的域名/index.php/api/auth/settings
https://你的域名/
https://你的域名/index.html
https://你的域名/models/
```

判断方式：

- `/api/auth/settings` 返回 JSON，说明伪静态和 PHP 都正常。
- `/index.php/api/auth/settings` 返回 JSON，但 `/api/auth/settings` 返回 404，说明只缺前端控制器转发。
- `/api/auth/settings` 返回 JSON，但 `/` 返回 500，说明不是伪静态问题，而是首页路由或 PHP 扩展问题。
- `/index.html` 返回 200，`/` 返回 500，通常是默认文档顺序把 `index.php` 放在了 `index.html` 前面。

## 二、伪静态：解决 404，不解决 500

Laravel 的所有非静态请求都需要交给 `index.php`。Nginx 和 Apache 的配置方式不同。

### 1. Nginx

在站点配置的 `server { }` 中加入：

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

如果面板的“伪静态”输入框已经自动包了一层 `location /`，只填：

```nginx
try_files $uri $uri/ /index.php?$query_string;
```

不要重复写 `location /`，否则可能出现配置嵌套错误。

### 2. Apache

项目已经在 `server/public/.htaccess` 提供规则：

```apache
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^ index.php [L]
</IfModule>
```

Apache 下需要确保虚拟主机允许 `.htaccess`：

```apache
AllowOverride All
```

如果面板不允许 `.htaccess`，即使文件存在也不会生效，需要在面板的伪静态设置中写入同样的规则，或者让主机商调整 `AllowOverride`。

### 3. 判断伪静态是否真的生效

访问：

```text
https://你的域名/api/auth/settings
```

返回 JSON 即正常。返回 404 时，再访问：

```text
https://你的域名/index.php/api/auth/settings
```

如果后者返回 JSON，说明应用正常，问题只在 Web 服务器转发。

## 三、fileinfo 缺失：首页 500 的真正原因

### 1. 典型异常

Laravel 日志中会出现：

```text
Unable to guess the MIME type as no guessers are available
(have you enabled the php_fileinfo extension?)
```

调用栈通常包含：

```text
Symfony\Component\Mime\MimeTypes->guessMimeType()
Symfony\Component\HttpFoundation\File\File->getMimeType()
Symfony\Component\HttpFoundation\BinaryFileResponse->prepare()
Illuminate\Routing\Router->toResponse()
```

项目的 `routes/web.php` 使用 `response()->file()` 返回静态 HTML：

```php
Route::get('/', fn () => response()->file(public_path('index.html')));
Route::get('/models', fn () => response()->file(public_path('models/index.html')));
Route::get('/console/', fn () => response()->file(public_path('console/index.html')));
Route::get('/_admin/', fn () => response()->file(public_path('_admin/index.html')));
```

`response()->file()` 会创建 `BinaryFileResponse`。在准备响应时，如果响应头没有明确的 `Content-Type`，Symfony 会调用 `File::getMimeType()`，而 MIME 猜测依赖 `fileinfo`。扩展不存在时就会抛异常，最终表现为 500。

API 返回 JSON，不经过 `BinaryFileResponse`，所以 API 仍然可以是 200。`/models/` 等页面如果被 Nginx 直接当作静态文件返回，也不会进入 PHP，因此看起来正常。

### 2. 为什么“能选 public”也不一定能解决

把 Web 根目录指向 `server/public` 只解决入口路径。只要首页仍然由 `index.php` 处理，并且 `fileinfo` 没有开启，`response()->file()` 仍然会 500。

所以不要把“目录选择”和“扩展安装”混为一件事：

- 目录选择：决定请求从哪个 `index.php` 进入。
- 伪静态：决定 `/api/...` 是否交给 `index.php`。
- `fileinfo`：决定 PHP 能否处理文件响应和上传文件的 MIME。

三个问题相互独立。

## 四、正式解决方案

按优先级从高到低。

### 方案 A：标准根目录 + 开启 fileinfo（推荐）

1. 把网站运行目录指向 `server/public`。
2. 在 PHP 设置中开启 `fileinfo`。
3. Nginx 加 `try_files`，或 Apache 确保 `.htaccess` 生效。
4. 重新访问 `/` 和 `/api/auth/settings`。

这是唯一完整支持上传、发票附件、图片中转、电子收据等功能的方案。

### 方案 B：根目录固定为 server，使用入口转发

如果面板只能选到 `/server`，可以在 `server` 下放一个入口文件：

```php
<?php
require __DIR__.'/public/index.php';
```

Web 根目录仍然是 `server`，但 `/` 会转发到 `server/public/index.php`。

如果面板只能选到账号根目录 `/`，则在账号根目录放：

```php
<?php
require __DIR__.'/server/public/index.php';
```

同时需要把 `server/public` 下的静态资源复制到实际 Web 根目录，否则 `/assets`、`/vendor`、`/models` 等路径会 404。

这种方案只适合测试或临时过渡，必须配合 Web 服务器的目录访问限制，否则 `server/.env`、`server/storage`、`server/vendor` 可能被公网访问。

### 方案 C：根目录固定且不能改，使用测试专用包

测试包可以预置入口文件和静态资源，但仍然依赖 Web 服务器的伪静态：

- Nginx 必须配置 `try_files`。
- Apache 必须允许 `.htaccess`。

如果 Nginx 完全不支持伪静态，也没有权限改站点配置，应用层无法凭空让 `/api/...` 进入 `index.php`。这种情况下只能：

- 让主机商添加 `try_files`；
- 换支持自定义根目录或伪静态的主机；
- 使用子域名并把根目录指向 `server/public`。

## 五、fileinfo 不能开启时的测试绕过

以下方案只用于测试登录、注册、令牌复制等文字功能，不是生产方案。

### 方案 1：调整默认文档顺序，让静态首页优先

这是不改 PHP 代码、成本最低的测试绕过。

在面板的“默认文档”中，把 `index.html` 放到 `index.php` 前面：

```text
index.html
index.php
versions.php
index.htm
default.php
default.htm
default.html
```

提交后：

- `/` 和 `/public/` 会优先返回静态 `index.html`，不再触发 `response()->file()`。
- `/api/...` 仍然由伪静态转到 `index.php`，API 不受影响。
- `/install/` 目录没有 `index.html`，会继续使用 `index.php`。
- `index.php` 不能删除，否则 API 和安装入口都会失效。

对应的服务器配置：

Nginx：

```nginx
index index.html index.php;
```

Apache：

```apache
DirectoryIndex index.html index.php
```

这个方案只绕过“首页文件响应”，不会让上传、附件、图片中转恢复。依赖 `fileinfo` 的功能仍然会失败。

### 方案 2：测试包内临时替换文件响应

如果面板连默认文档顺序也不能改，可以在测试包副本中把 `response()->file()` 改为显式 `Content-Type` 的普通响应。例如：

```php
return response()->make(
    file_get_contents(public_path('index.html')),
    200,
    ['Content-Type' => 'text/html; charset=UTF-8']
);
```

对 `/models`、`/console/`、`/_admin/` 的同类路由做相同处理。

注意：

- 只改测试包副本，不要直接改生产源码。
- 这会让 PHP 直接读取整个 HTML 文件，失去 `BinaryFileResponse` 的 Range、缓存和 Last-Modified 处理。
- 不能解决上传文件、发票附件等运行时的 `fileinfo` 依赖。

### 方案 3：只测试 API，不打开首页

如果只需要验证登录、注册、令牌和 API，可以直接访问：

```text
https://你的域名/index.html
https://你的域名/api/auth/settings
```

登录页是静态 HTML，API 是 JSON，两者都不依赖 `fileinfo`。但正式用户入口仍然不可用。

## 六、固定根目录镜像包的结构注意事项

手工把 `server/public` 的内容复制到 `server` 根目录时，有一个容易踩的坑：`public/vendor` 和 Composer 的 `server/vendor` 同名。

- `server/vendor` 是 Composer 依赖，包含 `autoload.php`、Laravel、Symfony 等。
- `server/public/vendor` 是前端静态资源，包含 Vue、Element Plus、ECharts、Axios。

如果直接把 `public/*` 复制进 `server`，两个 `vendor` 会混在一起：

- Composer 自动加载可能仍能工作，但目录职责混乱。
- Web 服务器如果为了安全禁止访问 `/vendor`，前端静态资源也会 404。
- 如果放开 `/vendor`，又可能暴露 Composer 依赖和 PHP 文件。

测试包采用的做法是：

1. 把前端静态资源复制到 `server/assets/vendor`。
2. 把后台页面中的 `/vendor/...` 改成 `/assets/vendor/...`。
3. 继续禁止 Web 访问 `server/vendor`。

如果使用标准根目录 `server/public`，不存在这个冲突，优先使用标准结构。

## 七、Nginx 下的安全限制

Nginx 不读取 `.htaccess`。如果 Web 根目录是 `server` 或账号根目录，必须显式禁止访问应用内部目录。

例如根目录为 `server` 时，至少禁止：

```nginx
location ^~ /storage/ { deny all; }
location ^~ /vendor/ { deny all; }
location ^~ /public/ { deny all; }
```

如果根目录是账号根目录，还要禁止：

```nginx
location ^~ /server/ { deny all; }
```

需要特别检查以下地址是否能直接下载：

```text
/storage/logs/laravel.log
/.env
/vendor/autoload.php
```

日志可以公开下载时，会暴露服务器绝对路径、异常堆栈和业务信息，属于必须修复的安全问题。

另外，安装完成后建议删除或重命名 `server/public/install/`，避免安装入口长期暴露。

## 八、排查清单

按顺序执行，通常能在几分钟内定位问题。

1. 确认面板“运行目录”到底是 `/`、`/server` 还是 `server/public`。
2. 确认该目录下是否存在 `index.php`。
3. 访问 `/index.php/api/auth/settings`：
   - 200：PHP 和应用正常，继续第 4 步。
   - 404/500：入口文件、`.env`、数据库或 PHP 扩展有问题。
4. 访问 `/api/auth/settings`：
   - 200：伪静态正常。
   - 404：补 Nginx `try_files` 或 Apache `.htaccess`。
5. 访问 `/`：
   - 200：入口正常。
   - 500：查看 `server/storage/logs/laravel.log`，重点搜索 `fileinfo`、`MIME`、`BinaryFileResponse`。
6. 如果日志报 `fileinfo`，优先开启扩展；不能开启时，测试阶段把 `index.html` 放到默认文档第一位。
7. 检查 `/storage/logs/laravel.log`、`/.env`、`/vendor/autoload.php` 是否可以从公网访问，能访问就立即在 Web 服务器禁止。
8. 测试完成后再决定是否保留入口转发包；生产环境回到标准 `server/public`。

## 九、常见误区

- “`/models/` 能打开，所以 Laravel 没问题”：静态文件可以直接由 Nginx 返回，不能证明 PHP 路由正常。
- “`/api` 404，所以数据库坏了”：404 多数是伪静态没有转发，数据库问题通常表现为 500 或 JSON 错误。
- “首页 500，再加一条伪静态就好”：如果 `/api/auth/settings` 已经是 200，伪静态已经生效，500 更可能是 `fileinfo` 或应用异常。
- “能选 `server/public` 就不会 500”：目录只决定入口，不解决 PHP 扩展缺失。
- “`.htaccess` 放到目录里就一定生效”：Nginx 不读取 `.htaccess`，Apache 还需要 `AllowOverride`。
- “把 `index.php` 删掉，只留 `index.html` 就能用”：API、安装器和后台路由都会失效。

## 十、结论

- 标准、长期可用的部署：Web 根目录指向 `server/public`，开启 `fileinfo`，Nginx 配置 `try_files`，Apache 允许 `.htaccess`。
- 根目录固定：需要入口转发和静态资源复制，Nginx 还必须配置伪静态；Apache 依赖 `.htaccess`。
- 不能开启 `fileinfo`：正式功能不完整。测试阶段可以用“`index.html` 优先”的默认文档顺序绕过首页 500，或用测试包临时替换文件响应；上传、附件、图片中转仍不可用。
- 不要把测试绕过方案当成生产方案，也不要把 `storage`、`.env`、Composer `vendor` 暴露到公网。
