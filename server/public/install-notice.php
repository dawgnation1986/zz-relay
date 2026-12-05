<?php

declare(strict_types=1);

/**
 * 未安装时的友好提示页。
 * 直接由 public/index.php 引入，不依赖 Laravel，因此不会因为缺少 .env/APP_KEY 返回 500。
 */

http_response_code(200);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$basePath = str_replace('\\', '/', dirname($scriptName));
$basePath = rtrim($basePath, '/.');
if ($basePath === '.') {
    $basePath = '';
}
$installUrl = $basePath.'/install/';

$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>首次安装 - ZZ Relay</title>
<style>
:root{--ink:#0f172a;--muted:#64748b;--line:#dbe6f5;--blue:#2563eb;--bg:#f4f7fb}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:var(--bg);color:var(--ink);font:14px/1.65 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}
.card{width:min(560px,calc(100% - 32px));background:#fff;border:1px solid var(--line);border-radius:18px;padding:32px;box-shadow:0 18px 60px rgba(15,23,42,.08)}
.brand{display:flex;align-items:center;gap:12px;margin-bottom:24px;font-size:18px;font-weight:700}
.mark{width:40px;height:40px;border-radius:12px;background:var(--blue);color:#fff;display:grid;place-items:center;font-size:16px;font-weight:800;overflow:hidden}
.mark img{width:100%;height:100%;object-fit:contain;display:block}
h1{font-size:26px;line-height:1.3;margin:0 0 10px}
p{margin:0 0 12px;color:var(--muted)}
.box{background:#f8fbff;border:1px solid #dbeafe;border-radius:12px;padding:14px 16px;margin:18px 0;color:#1e3a8a}
.btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;padding:0 20px;border-radius:10px;background:var(--blue);color:#fff;text-decoration:none;font-weight:600}
.btn:hover{background:#1d4ed8}
.hint{font-size:12px;color:#94a3b8;margin-top:16px;word-break:break-all}
code{background:#f1f5f9;border-radius:5px;padding:1px 5px;color:#334155}
</style>
</head>
<body>
<main class="card">
    <div class="brand"><span class="mark"><?php if (is_file(__DIR__.'/assets/logo-mark.png')): ?><img src="assets/logo-mark.png" alt="ZZ Relay"><?php else: ?>ZZ<?php endif; ?></span><span>ZZ Relay</span></div>
    <h1>首次安装</h1>
    <p>检测到系统尚未完成初始化，暂时不能打开首页。</p>
    <div class="box">首次使用请执行初始化操作。点击下面的按钮进入安装向导，填写数据库和管理员信息。</div>
    <a class="btn" href="<?= $escape($installUrl) ?>">进入安装向导</a>
    <p class="hint">如果浏览器没有自动跳转，请点击上方按钮，或直接访问 <code><?= $escape($installUrl) ?></code>。</p>
</main>
<script>
window.setTimeout(function () {
    window.location.replace(<?= json_encode($installUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>);
}, 2200);
</script>
</body>
</html>
