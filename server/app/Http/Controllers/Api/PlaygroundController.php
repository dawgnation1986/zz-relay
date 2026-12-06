<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Harness\ToolRegistry;
use App\Services\WebSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

class PlaygroundController extends Controller
{
    public function webSearch(Request $request, WebSearchService $search): JsonResponse
    {
        $data = $request->validate([
            'query' => ['required', 'string', 'min:1', 'max:200'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ]);

        $latitude = isset($data['latitude']) ? (float) $data['latitude'] : null;
        $longitude = isset($data['longitude']) ? (float) $data['longitude'] : null;

        try {
            $results = $search->search($data['query'], 5, $latitude, $longitude);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => '联网搜索暂时不可用，请稍后再试。',
                'error' => $e->getMessage(),
            ], 502);
        }

        return response()->json([
            'data' => $results,
            'provider' => 'bing',
            'query' => $data['query'],
        ]);
    }

    public function preflight(Request $request, ToolRegistry $toolRegistry): JsonResponse
    {
        $checks = [];
        $push = function (string $key, string $label, string $status, string $message) use (&$checks): void {
            $checks[] = compact('key', 'label', 'status', 'message');
        };

        $missing = array_values(array_filter(
            ['pdo', 'curl', 'dom', 'mbstring', 'openssl', 'fileinfo', 'json'],
            fn (string $extension): bool => ! extension_loaded($extension)
        ));
        $runtimeOk = version_compare(PHP_VERSION, '8.2.0', '>=') && $missing === [];
        $push(
            'runtime',
            'PHP 运行环境',
            $runtimeOk ? 'pass' : 'fail',
            $runtimeOk
                ? 'PHP '.PHP_VERSION.'，扩展齐全'
                : 'PHP '.PHP_VERSION.($missing !== [] ? '，缺少：'.implode(', ', $missing) : '，版本过低')
        );

        $directories = [
            '缓存目录' => storage_path('framework/cache'),
            '日志目录' => storage_path('logs'),
            '应用存储' => storage_path('app'),
            '框架缓存' => base_path('bootstrap/cache'),
        ];
        $blocked = [];
        foreach ($directories as $label => $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                $blocked[] = $label;
            }
        }

        $free = @disk_free_space(storage_path());
        $freeText = is_float($free) || is_int($free)
            ? '剩余 '.number_format($free / 1024 / 1024 / 1024, 1).' GB'
            : '剩余空间未知';
        $storageStatus = $blocked !== [] || ($free !== false && $free < 100 * 1024 * 1024)
            ? 'fail'
            : (($free !== false && $free < 500 * 1024 * 1024) ? 'warn' : 'pass');
        $push(
            'storage',
            '存储与磁盘',
            $storageStatus,
            $blocked !== []
                ? '不可写：'.implode('、', $blocked).'；'.$freeText
                : '4 个目录可写；'.$freeText
        );

        try {
            DB::select('select 1');
            $migrations = Schema::hasTable('migrations') ? DB::table('migrations')->count() : 0;
            $push('database', '数据库', 'pass', '连接正常；迁移 '.$migrations.' 条');
        } catch (\Throwable) {
            $push('database', '数据库', 'fail', '数据库连接失败');
        }

        try {
            $cacheKey = 'preflight:'.($request->user()?->id ?? 'guest');
            Cache::put($cacheKey, 'ok', 10);
            $cacheOk = Cache::get($cacheKey) === 'ok';
            Cache::forget($cacheKey);
            $push('cache', '缓存', $cacheOk ? 'pass' : 'fail', $cacheOk ? '读写正常' : '缓存读写异常');
        } catch (\Throwable) {
            $push('cache', '缓存', 'fail', '缓存驱动不可用');
        }

        try {
            $models = DB::table('model_prices')
                ->where('enabled', 1)
                ->where('type', 'chat')
                ->selectRaw('count(*) as total, sum(case when supports_tools = 1 then 1 else 0 end) as tools')
                ->first();
            $total = (int) ($models->total ?? 0);
            $tools = (int) ($models->tools ?? 0);
            $push(
                'models',
                '模型与工具能力',
                $total > 0 ? ($tools > 0 ? 'pass' : 'warn') : 'fail',
                $total > 0
                    ? $total.' 个聊天模型；'.$tools.' 个支持工具调用'
                    : '没有启用的聊天模型'
            );
        } catch (\Throwable) {
            $push('models', '模型与工具能力', 'fail', '无法读取模型配置');
        }

        $toolDefinitions = $toolRegistry->describe();
        $push(
            'harness',
            'Harness 工具',
            $toolDefinitions !== [] ? 'pass' : 'warn',
            $toolDefinitions !== []
                ? count($toolDefinitions).' 个工具；文件操作限制在工作目录，不开放 shell'
                : '没有注册内置工具'
        );

        try {
            $channels = DB::table('channels')->where('status', 1)->count();
            $push(
                'channels',
                '上游渠道',
                $channels > 0 ? 'pass' : 'fail',
                $channels > 0 ? $channels.' 个启用渠道' : '没有启用的上游渠道'
            );
        } catch (\Throwable) {
            $push('channels', '上游渠道', 'fail', '无法读取渠道配置');
        }

        $hosts = ['cn.bing.com', 'wttr.in'];
        $unresolved = array_values(array_filter(
            $hosts,
            fn (string $host): bool => gethostbyname($host) === $host
        ));
        $push(
            'network',
            '外网解析',
            $unresolved === [] ? 'pass' : 'warn',
            $unresolved === [] ? 'Bing、wttr.in 可解析' : '无法解析：'.implode('、', $unresolved)
        );

        $nodePort = (int) env('NODE_RELAY_PORT', 0);
        if ($nodePort > 0) {
            try {
                $health = Http::timeout(2)->get('http://127.0.0.1:'.$nodePort.'/health');
                $push(
                    'node_relay',
                    'Node 中继',
                    $health->successful() ? 'pass' : 'warn',
                    $health->successful() ? '健康检查通过（'.$nodePort.'）' : '健康检查返回 HTTP '.$health->status()
                );
            } catch (\Throwable) {
                $push('node_relay', 'Node 中继', 'warn', '未检测到 Node 中继（'.$nodePort.'）');
            }
        }

        $summary = ['pass' => 0, 'warn' => 0, 'fail' => 0];
        foreach ($checks as $check) {
            $summary[$check['status']] = ($summary[$check['status']] ?? 0) + 1;
        }
        $critical = $summary['fail'] > 0;

        return response()->json([
            'data' => [
                'ok' => ! $critical,
                'critical' => $critical,
                'checks' => $checks,
                'summary' => $summary,
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }
}
