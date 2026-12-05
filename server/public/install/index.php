<?php

declare(strict_types=1);

@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
@ini_set('memory_limit', '256M');
@set_time_limit(300);
error_reporting(E_ALL);

if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$serverRoot = dirname(__DIR__, 2);
$publicRoot = dirname(__DIR__);
$envPath = $serverRoot.'/.env';
$lockPath = $serverRoot.'/storage/app/install.lock';
$markerPath = $serverRoot.'/storage/app/install.in-progress';
$keyPath = $serverRoot.'/storage/app/install.key';

foreach ([
    'storage/app',
    'storage/framework/cache/data',
    'storage/framework/sessions',
    'storage/framework/views',
    'storage/logs',
    'bootstrap/cache',
    'database',
    'public/invoices',
] as $directory) {
    @mkdir($serverRoot.'/'.$directory, 0775, true);
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function post(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;

    return is_string($value) ? trim($value) : $default;
}

function isHttps(): bool
{
    if (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }

    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function suggestedUrl(): string
{
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/install/index.php'));
    $basePath = preg_replace('#/install(?:/index\.php)?$#', '', $script) ?: '';

    return (isHttps() ? 'https' : 'http').'://'.$host.$basePath;
}

function envEscape(string $value): string
{
    if ($value === '') {
        return '';
    }

    if (preg_match('/^[A-Za-z0-9._:\/@-]+$/', $value)) {
        return $value;
    }

    return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
}

function setEnvValue(string $content, string $key, string $value): string
{
    $line = $key.'='.envEscape($value);
    $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

    if (preg_match($pattern, $content)) {
        return (string) preg_replace($pattern, $line, $content, 1);
    }

    return rtrim($content, "\r\n").PHP_EOL.$line.PHP_EOL;
}

function installChecks(string $serverRoot): array
{
    $paths = [
        'server/.env 可写' => is_file($serverRoot.'/.env') ? is_writable($serverRoot.'/.env') : is_writable($serverRoot),
        'server/storage 可写' => is_writable($serverRoot.'/storage'),
        'server/storage/app 可写' => is_writable($serverRoot.'/storage/app'),
        'server/storage/framework 可写' => is_writable($serverRoot.'/storage/framework'),
        'server/storage/logs 可写' => is_writable($serverRoot.'/storage/logs'),
        'server/bootstrap/cache 可写' => is_writable($serverRoot.'/bootstrap/cache'),
        'server/database 可写' => is_writable($serverRoot.'/database'),
        'server/public/invoices 可写' => is_writable($serverRoot.'/public/invoices'),
    ];

    $checks = [
        ['label' => 'PHP 版本', 'value' => PHP_VERSION, 'ok' => version_compare(PHP_VERSION, '8.2.0', '>='), 'required' => true],
        ['label' => 'Composer 依赖', 'value' => is_file($serverRoot.'/vendor/autoload.php') ? 'vendor/autoload.php 已存在' : '缺少 server/vendor', 'ok' => is_file($serverRoot.'/vendor/autoload.php'), 'required' => true],
    ];

    foreach (['pdo', 'mbstring', 'curl', 'openssl', 'fileinfo', 'session', 'json'] as $extension) {
        $checks[] = [
            'label' => '扩展 '.$extension,
            'value' => extension_loaded($extension) ? '已启用' : '未启用',
            'ok' => extension_loaded($extension),
            'required' => true,
        ];
    }

    foreach (['pdo_sqlite' => 'SQLite', 'pdo_mysql' => 'MySQL'] as $extension => $label) {
        $checks[] = [
            'label' => '数据库驱动 '.$label,
            'value' => extension_loaded($extension) ? '可用' : '不可用',
            'ok' => extension_loaded($extension),
            'required' => false,
        ];
    }

    $checks[] = [
        'label' => 'GD 图像库',
        'value' => extension_loaded('gd') ? '已启用，可生成电子收据' : '未启用，电子收据生成会失败',
        'ok' => extension_loaded('gd'),
        'required' => false,
    ];

    foreach ($paths as $label => $ok) {
        $checks[] = ['label' => $label, 'value' => $ok ? '可写' : '不可写', 'ok' => $ok, 'required' => true];
    }

    return $checks;
}

function renderHeader(string $title): void
{
    ?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= e($title) ?> - ZZ Relay</title>
<style>
:root{--ink:#0f172a;--muted:#64748b;--line:#dbe6f5;--blue:#2563eb;--bg:#f4f7fb;--green:#15803d;--red:#b91c1c}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.65 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}
a{color:var(--blue);text-decoration:none}
a:hover{text-decoration:underline}
.top{background:#0f172a;color:#fff;padding:30px 24px}
.top-inner{max-width:980px;margin:0 auto;display:flex;align-items:center;justify-content:space-between;gap:20px}
.brand{display:flex;align-items:center;gap:12px;font-weight:700;font-size:18px;letter-spacing:.02em}
.mark{width:38px;height:38px;border-radius:11px;background:#2563eb;display:grid;place-items:center;font-weight:800;font-size:17px;color:#fff;overflow:hidden}
.mark img{width:100%;height:100%;object-fit:contain;display:block}
.top small{display:block;color:#94a3b8;font-size:12px;font-weight:400;margin-top:1px}
.top-meta{color:#94a3b8;font-size:12px;text-align:right}
.wrap{max-width:980px;margin:24px auto 48px;padding:0 18px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:24px;margin-bottom:16px;box-shadow:0 8px 30px rgba(15,23,42,.04)}
h1{font-size:25px;line-height:1.3;margin:0 0 6px}
h2{font-size:17px;margin:0 0 14px}
p{margin:8px 0}
.muted{color:var(--muted)}
.grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 20px}
.check{display:flex;align-items:flex-start;gap:9px;padding:7px 0;border-bottom:1px solid #f1f5f9}
.check:last-child{border-bottom:0}
.dot{width:18px;height:18px;border-radius:50%;flex:0 0 18px;margin-top:2px;display:grid;place-items:center;font-size:11px;font-weight:700;color:#fff}
.ok{background:#16a34a}.bad{background:#dc2626}
.check b{font-weight:600}
.check span{display:block;color:var(--muted);font-size:12px;margin-top:1px}
.alert{border-radius:10px;padding:11px 13px;margin:12px 0;font-size:13px}
.alert-error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.alert-warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e}
.alert-ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
.alert-info{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af}
.form-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 16px}
.field{display:flex;flex-direction:column;gap:5px}
.field.full{grid-column:1/-1}
label{font-size:13px;font-weight:600;color:#334155}
input,select{width:100%;border:1px solid #cbd5e1;border-radius:9px;padding:10px 11px;font:inherit;color:var(--ink);background:#fff;outline:none}
input:focus,select:focus{border-color:var(--blue);box-shadow:0 0 0 3px rgba(37,99,235,.12)}
.hint{color:var(--muted);font-size:12px}
.divider{height:1px;background:#eef2f7;margin:20px 0}
.btn{display:inline-flex;align-items:center;justify-content:center;border:0;border-radius:9px;padding:11px 18px;font:inherit;font-weight:600;cursor:pointer;background:var(--blue);color:#fff}
.btn:hover{background:#1d4ed8}
.btn:disabled{opacity:.55;cursor:not-allowed}
.btn-light{background:#fff;color:#334155;border:1px solid #cbd5e1}
.btn-light:hover{background:#f8fafc}
.actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:18px}
.footer{text-align:center;color:#94a3b8;font-size:12px;padding:0 16px 30px}
code{background:#f1f5f9;border:1px solid #e2e8f0;border-radius:5px;padding:1px 5px;font-size:12px}
pre{background:#0f172a;color:#dbeafe;padding:14px;border-radius:10px;overflow:auto;font-size:12px;line-height:1.55}
.kv{display:grid;grid-template-columns:150px minmax(0,1fr);gap:7px 12px;font-size:13px}
.kv dt{color:var(--muted)}.kv dd{margin:0;word-break:break-all}
@media(max-width:720px){.grid,.form-grid{grid-template-columns:1fr}.field.full{grid-column:auto}.top-inner{align-items:flex-start}.top-meta{display:none}.card{padding:18px}.kv{grid-template-columns:1fr}.kv dt{margin-top:7px}}
</style>
</head>
<body>
<div class="top">
  <div class="top-inner">
    <div class="brand"><span class="mark"><?php if (is_file(dirname(__DIR__).'/assets/logo-mark.png')): ?><img src="../assets/logo-mark.png" alt="ZZ Relay"><?php else: ?>Z<?php endif; ?></span><span>ZZ Relay<small>首次安装向导</small></span></div>
    <div class="top-meta">不需要命令行<br>安装完成后自动锁定</div>
  </div>
</div>
<div class="wrap">
<?php
}

function renderFooter(): void
{
    ?>
</div>
<div class="footer">ZZ Relay 安装向导 · 安装完成后请删除或保留锁定文件，不要重复运行</div>
</body>
</html>
<?php
}

function renderChecks(array $checks): void
{
    ?>
    <div class="grid">
        <?php foreach ($checks as $check): ?>
            <div class="check">
                <span class="dot <?= $check['ok'] ? 'ok' : 'bad' ?>"><?= $check['ok'] ? '✓' : '!' ?></span>
                <div><b><?= e($check['label']) ?></b><span><?= e($check['value']) ?></span></div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php
}

$csrf = (string) ($_SESSION['install_csrf'] ?? '');
if ($csrf === '') {
    $csrf = bin2hex(random_bytes(24));
    $_SESSION['install_csrf'] = $csrf;
}

if (is_file($lockPath)) {
    http_response_code(404);
    renderHeader('安装已完成');
    ?>
    <div class="card">
        <h1>安装已完成</h1>
        <p class="muted">这个站点已经完成初始化，安装向导已自动锁定。</p>
        <div class="actions"><a class="btn" href="/_admin/">进入后台</a><a class="btn btn-light" href="/">返回首页</a></div>
    </div>
    <?php
    renderFooter();
    exit;
}

$markerExists = is_file($markerPath);
if (is_file($envPath) && ! $markerExists) {
    http_response_code(403);
    renderHeader('安装器已锁定');
    ?>
    <div class="card">
        <h1>安装器已锁定</h1>
        <div class="alert alert-error">检测到 server/.env 已存在。为避免覆盖已有配置，网页安装器不会继续执行。</div>
        <p class="muted">如果这是全新部署但 .env 是误上传的，请先备份并重命名 server/.env，再刷新本页。若站点已经安装，请直接访问后台。</p>
        <div class="actions"><a class="btn" href="/_admin/">进入后台</a><a class="btn btn-light" href="/">返回首页</a></div>
    </div>
    <?php
    renderFooter();
    exit;
}

$expectedKey = is_file($keyPath) ? trim((string) file_get_contents($keyPath)) : '';
if ($expectedKey === '') {
    renderHeader('需要安装密钥');
    ?>
    <div class="card">
        <h1>先创建安装密钥</h1>
        <div class="alert alert-info">为了防止陌生人在你之前打开安装器，首次安装需要一份只放在服务器上的密钥。</div>
        <p>请用主机文件管理器在下面位置新建文件：</p>
        <p><code>server/storage/app/install.key</code></p>
        <p>文件内容填任意一段随机字符串，保存后刷新本页。部署包内已经预置了这个文件，可以直接打开复制其中的内容。</p>
        <p class="muted">如果使用纯源码包，需要手动创建；安装成功后安装器会自动删除这个密钥文件。</p>
    </div>
    <?php
    renderFooter();
    exit;
}

$checks = installChecks($serverRoot);
$blocking = array_filter($checks, fn (array $check) => $check['required'] && ! $check['ok']);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$errors = [];
$success = null;

$old = [
    'install_key' => '',
    'site_name' => post('site_name', 'ZZ 中转站'),
    'site_url' => post('site_url', suggestedUrl()),
    'db_driver' => post('db_driver', 'sqlite'),
    'db_host' => post('db_host', '127.0.0.1'),
    'db_port' => post('db_port', '3306'),
    'db_name' => post('db_name', ''),
    'db_user' => post('db_user', ''),
    'db_password' => '',
    'admin_username' => post('admin_username', 'admin'),
    'admin_email' => post('admin_email', 'admin@example.com'),
];

if ($isPost) {
    $old['install_key'] = post('install_key');
    $old['site_name'] = post('site_name');
    $old['site_url'] = post('site_url');
    $old['db_driver'] = post('db_driver');
    $old['db_host'] = post('db_host');
    $old['db_port'] = post('db_port');
    $old['db_name'] = post('db_name');
    $old['db_user'] = post('db_user');
    $old['admin_username'] = post('admin_username');
    $old['admin_email'] = post('admin_email');

    if (! hash_equals($csrf, post('_token'))) {
        $errors[] = '页面已过期，请刷新后重新提交。';
    }
    if (! hash_equals($expectedKey, $old['install_key'])) {
        $errors[] = '安装密钥不正确。';
    }
    if ($old['site_name'] === '' || mb_strlen($old['site_name']) > 60) {
        $errors[] = '站点名称不能为空，且不能超过 60 个字符。';
    }
    if (! filter_var($old['site_url'], FILTER_VALIDATE_URL) || ! in_array(parse_url($old['site_url'], PHP_URL_SCHEME), ['http', 'https'], true)) {
        $errors[] = '站点地址必须是完整的 http:// 或 https:// 地址。';
    }
    if (! in_array($old['db_driver'], ['sqlite', 'mysql'], true)) {
        $errors[] = '数据库类型不支持。';
    }
    if ($old['db_driver'] === 'mysql') {
        if ($old['db_host'] === '' || $old['db_name'] === '' || $old['db_user'] === '') {
            $errors[] = 'MySQL 的主机、数据库名和用户名不能为空。';
        }
        if (! ctype_digit($old['db_port']) || (int) $old['db_port'] < 1 || (int) $old['db_port'] > 65535) {
            $errors[] = 'MySQL 端口不正确。';
        }
    }
    if (! preg_match('/^[A-Za-z0-9_-]{3,32}$/', $old['admin_username'])) {
        $errors[] = '管理员用户名只能使用 3-32 位字母、数字、下划线或短横线。';
    }
    if (! filter_var($old['admin_email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = '管理员邮箱格式不正确。';
    }
    $password = post('admin_password');
    if (strlen($password) < 8) {
        $errors[] = '管理员密码至少 8 位。';
    } elseif ($password !== post('admin_password_confirmation')) {
        $errors[] = '两次输入的管理员密码不一致。';
    }
    if ($old['db_driver'] === 'mysql' && ! extension_loaded('pdo_mysql')) {
        $errors[] = '服务器没有启用 pdo_mysql，不能使用 MySQL。';
    }
    if ($old['db_driver'] === 'sqlite' && ! extension_loaded('pdo_sqlite')) {
        $errors[] = '服务器没有启用 pdo_sqlite，不能使用 SQLite。';
    }
    if ($blocking !== []) {
        $errors[] = '环境检查还有未通过项，请先处理标红项。';
    }

    if ($errors === []) {
        $resume = $markerExists;
        try {
            $dbPath = $serverRoot.'/database/relay.sqlite';
            $pdo = null;
            $tables = [];

            if ($old['db_driver'] === 'sqlite') {
                if (! is_dir(dirname($dbPath)) && ! mkdir(dirname($dbPath), 0775, true)) {
                    throw new RuntimeException('无法创建 database 目录。');
                }
                if (! is_file($dbPath) && ! touch($dbPath)) {
                    throw new RuntimeException('无法创建 SQLite 数据库文件。');
                }
                $pdo = new PDO('sqlite:'.$dbPath);
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->query('SELECT 1');
                $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $dsn = 'mysql:host='.$old['db_host'].';port='.(int) $old['db_port'].';dbname='.$old['db_name'].';charset=utf8mb4';
                $pdo = new PDO($dsn, $old['db_user'], post('db_password'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            }

            if (! $resume && $tables !== []) {
                throw new RuntimeException('目标数据库已经有表，安装器不会覆盖现有数据。请先备份并换一个空数据库。');
            }

            $marker = json_encode(['started_at' => date('c'), 'site_url' => $old['site_url']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (file_put_contents($markerPath, $marker, LOCK_EX) === false) {
                throw new RuntimeException('无法写入安装进行标记，请检查 storage/app 权限。');
            }

            $template = @file_get_contents($serverRoot.'/.env.example');
            if ($template === false) {
                throw new RuntimeException('缺少 server/.env.example，无法生成配置文件。');
            }

            $env = $template;
            $env = setEnvValue($env, 'APP_NAME', $old['site_name']);
            $env = setEnvValue($env, 'APP_ENV', 'production');
            $env = setEnvValue($env, 'APP_KEY', 'base64:'.base64_encode(random_bytes(32)));
            $env = setEnvValue($env, 'APP_DEBUG', 'false');
            $env = setEnvValue($env, 'APP_URL', rtrim($old['site_url'], '/'));

            if ($old['db_driver'] === 'sqlite') {
                $env = setEnvValue($env, 'DB_CONNECTION', 'sqlite');
                $env = setEnvValue($env, 'DB_DATABASE', $dbPath);
                // 共享主机上 SQLite 日志文件常受目录权限限制，使用 MEMORY 日志更稳妥。
                $env = setEnvValue($env, 'DB_JOURNAL_MODE', 'MEMORY');
                $env = setEnvValue($env, 'DB_SYNCHRONOUS', 'NORMAL');
            } else {
                $env = setEnvValue($env, 'DB_CONNECTION', 'mysql');
                $env = setEnvValue($env, 'DB_HOST', $old['db_host']);
                $env = setEnvValue($env, 'DB_PORT', (string) (int) $old['db_port']);
                $env = setEnvValue($env, 'DB_DATABASE', $old['db_name']);
                $env = setEnvValue($env, 'DB_USERNAME', $old['db_user']);
                $env = setEnvValue($env, 'DB_PASSWORD', post('db_password'));
            }

            if (file_put_contents($envPath, $env, LOCK_EX) === false) {
                throw new RuntimeException('无法写入 server/.env，请检查目录权限。');
            }
            @chmod($envPath, 0640);

            // 清除可能随压缩包带进来的缓存文件，保证 Laravel 读取新 .env。
            @unlink($serverRoot.'/bootstrap/cache/config.php');
            @unlink($serverRoot.'/bootstrap/cache/routes-v7.php');

            require_once $serverRoot.'/vendor/autoload.php';
            $app = require $serverRoot.'/bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
            $status = $kernel->call('migrate', ['--force' => true, '--seed' => true]);
            $migrateOutput = trim((string) $kernel->output());

            if ($status !== 0) {
                throw new RuntimeException('数据库迁移失败：'.strip_tags($migrateOutput));
            }

            $admin = App\Models\User::query()->where('role', 'admin')->orderBy('id')->first();
            $adminPayload = [
                'username' => $old['admin_username'],
                'email' => $old['admin_email'],
                'password' => $password,
                'role' => 'admin',
                'status' => true,
            ];

            if ($admin) {
                $admin->update($adminPayload);
            } else {
                App\Models\User::query()->create($adminPayload + [
                    'quota' => 50000000,
                    'invite_code' => 'ADMIN'.strtoupper(bin2hex(random_bytes(3))),
                ]);
            }

            App\Models\Setting::set('site_name', $old['site_name']);

            foreach (['config:clear', 'route:clear', 'view:clear'] as $command) {
                try {
                    $kernel->call($command);
                } catch (Throwable $e) {
                    // 清理缓存失败不影响安装结果。
                }
            }

            $lock = json_encode([
                'installed_at' => date('c'),
                'app_url' => rtrim($old['site_url'], '/'),
                'admin' => $old['admin_username'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

            if (file_put_contents($lockPath, $lock, LOCK_EX) === false) {
                throw new RuntimeException('安装完成但无法写入锁文件，请检查 storage/app 权限。');
            }

            @unlink($markerPath);
            $markerCleanupFailed = is_file($markerPath);
            $keyCleanupFailed = false;
            if (is_file($keyPath)) {
                // 某些主机不允许删除文件，先覆盖密钥内容，确保旧密钥立即失效。
                @file_put_contents($keyPath, 'installed');
                @unlink($keyPath);
                $keyCleanupFailed = is_file($keyPath);
            }

            $success = [
                'admin' => $old['admin_username'],
                'url' => rtrim($old['site_url'], '/'),
                'driver' => $old['db_driver'],
                'key_cleanup_failed' => $keyCleanupFailed,
                'marker_cleanup_failed' => $markerCleanupFailed,
            ];
        } catch (Throwable $exception) {
            $errors[] = '安装失败：'.$exception->getMessage();
            error_log('[ZZ Relay installer] '.$exception->getMessage());
        }
    }
}

renderHeader($success ? '安装完成' : '首次安装');
?>

<?php if ($success): ?>
    <div class="card">
        <h1>安装完成</h1>
        <div class="alert alert-ok">数据库、管理员和基础设置已经初始化，安装向导已锁定。</div>
        <dl class="kv">
            <dt>站点地址</dt><dd><?= e($success['url']) ?></dd>
            <dt>管理员账号</dt><dd><?= e($success['admin']) ?></dd>
            <dt>数据库</dt><dd><?= e($success['driver'] === 'sqlite' ? 'SQLite' : 'MySQL') ?></dd>
        </dl>
        <p class="muted">管理员密码就是你刚才设置的密码。安装密钥文件已失效。</p>
        <?php if (! empty($success['key_cleanup_failed']) || ! empty($success['marker_cleanup_failed'])): ?>
            <div class="alert alert-warn">
                当前主机不允许安装器自动删除文件，请用文件管理器手动删除：
                <?php if (! empty($success['key_cleanup_failed'])): ?><code>server/storage/app/install.key</code><?php endif; ?>
                <?php if (! empty($success['key_cleanup_failed']) && ! empty($success['marker_cleanup_failed'])): ?> 和 <?php endif; ?>
                <?php if (! empty($success['marker_cleanup_failed'])): ?><code>server/storage/app/install.in-progress</code><?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="actions"><a class="btn" href="/_admin/">进入后台</a><a class="btn btn-light" href="/console/">进入用户控制台</a></div>
    </div>
<?php else: ?>
    <div class="card">
        <h1>首次安装</h1>
        <p class="muted">不需要 SSH 或 Composer 命令。填写站点、数据库和管理员信息后，安装器会在当前 PHP 进程中执行迁移和初始化。</p>
        <?php if ($markerExists): ?>
            <div class="alert alert-info">检测到上一次安装没有完成，可以继续重试。已存在的数据库不会被当作全新库拦截。</div>
        <?php endif; ?>
        <?php if ($errors !== []): ?>
            <div class="alert alert-error"><?= implode('<br>', array_map('e', $errors)) ?></div>
        <?php endif; ?>
        <h2 style="margin-top:20px">环境检查</h2>
        <?php renderChecks($checks); ?>
        <?php if ($blocking !== []): ?>
            <div class="alert alert-error">有必检项未通过。请先在主机面板开启对应 PHP 扩展或调整目录权限。</div>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>站点信息</h2>
        <form method="post" action="" autocomplete="off">
            <input type="hidden" name="_token" value="<?= e($csrf) ?>">
            <div class="form-grid">
                <div class="field full">
                    <label for="install_key">安装密钥</label>
                    <input id="install_key" name="install_key" type="password" value="" placeholder="复制 server/storage/app/install.key 的内容" required>
                    <span class="hint">密钥只用于本次安装，成功后会自动删除。</span>
                </div>
                <div class="field">
                    <label for="site_name">站点名称</label>
                    <input id="site_name" name="site_name" value="<?= e($old['site_name']) ?>" maxlength="60" required>
                </div>
                <div class="field">
                    <label for="site_url">站点地址</label>
                    <input id="site_url" name="site_url" type="url" value="<?= e($old['site_url']) ?>" placeholder="https://你的域名" required>
                    <span class="hint">必须是公网可访问的完整地址，不要带末尾斜杠。</span>
                </div>
            </div>

            <div class="divider"></div>
            <h2>数据库</h2>
            <div class="form-grid">
                <div class="field">
                    <label for="db_driver">数据库类型</label>
                    <select id="db_driver" name="db_driver">
                        <option value="sqlite" <?= $old['db_driver'] === 'sqlite' ? 'selected' : '' ?>>SQLite（免配置，适合单机）</option>
                        <option value="mysql" <?= $old['db_driver'] === 'mysql' ? 'selected' : '' ?>>MySQL / MariaDB</option>
                    </select>
                </div>
                <div class="field">
                    <label>SQLite 文件</label>
                    <input value="server/database/relay.sqlite" readonly>
                </div>
                <div class="field mysql-field">
                    <label for="db_host">MySQL 主机</label>
                    <input id="db_host" name="db_host" value="<?= e($old['db_host']) ?>" placeholder="127.0.0.1">
                </div>
                <div class="field mysql-field">
                    <label for="db_port">MySQL 端口</label>
                    <input id="db_port" name="db_port" value="<?= e($old['db_port']) ?>" inputmode="numeric" placeholder="3306">
                </div>
                <div class="field mysql-field">
                    <label for="db_name">数据库名</label>
                    <input id="db_name" name="db_name" value="<?= e($old['db_name']) ?>">
                </div>
                <div class="field mysql-field">
                    <label for="db_user">数据库用户名</label>
                    <input id="db_user" name="db_user" value="<?= e($old['db_user']) ?>">
                </div>
                <div class="field mysql-field">
                    <label for="db_password">数据库密码</label>
                    <input id="db_password" name="db_password" type="password" value="">
                </div>
            </div>

            <div class="divider"></div>
            <h2>管理员账号</h2>
            <div class="form-grid">
                <div class="field">
                    <label for="admin_username">管理员用户名</label>
                    <input id="admin_username" name="admin_username" value="<?= e($old['admin_username']) ?>" pattern="[A-Za-z0-9_-]{3,32}" required>
                </div>
                <div class="field">
                    <label for="admin_email">管理员邮箱</label>
                    <input id="admin_email" name="admin_email" type="email" value="<?= e($old['admin_email']) ?>" required>
                </div>
                <div class="field">
                    <label for="admin_password">管理员密码</label>
                    <input id="admin_password" name="admin_password" type="password" minlength="8" required>
                </div>
                <div class="field">
                    <label for="admin_password_confirmation">确认密码</label>
                    <input id="admin_password_confirmation" name="admin_password_confirmation" type="password" minlength="8" required>
                </div>
            </div>

            <div class="actions">
                <button class="btn" type="submit" <?= $blocking !== [] ? 'disabled' : '' ?>>开始安装</button>
                <span class="muted">安装会写入数据库，请在空库上执行。</span>
            </div>
        </form>
    </div>

    <script>
    (function () {
        const driver = document.getElementById('db_driver');
        const mysqlFields = document.querySelectorAll('.mysql-field input');
        function sync() {
            const mysql = driver && driver.value === 'mysql';
            mysqlFields.forEach(function (input) { input.disabled = !mysql; });
        }
        if (driver) { driver.addEventListener('change', sync); sync(); }
    })();
    </script>
<?php endif; ?>

<?php renderFooter(); ?>
