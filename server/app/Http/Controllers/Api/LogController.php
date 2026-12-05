<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RelayLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class LogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->attributes->get('auth_user');

        return $this->respond($request, RelayLog::query()->where('user_id', $user->id));
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $query = RelayLog::query();

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->query('user_id'));
        }

        if ($username = $request->query('username')) {
            $query->whereHas('user', fn ($q) => $q->where('username', 'like', '%'.$username.'%'));
        }

        return $this->respond($request, $query);
    }

    public function adminExport(Request $request)
    {
        $query = RelayLog::query();

        if ($request->filled('user_id')) {
            $query->where('user_id', (int) $request->query('user_id'));
        }

        if ($username = $request->query('username')) {
            $query->whereHas('user', fn ($q) => $q->where('username', 'like', '%'.$username.'%'));
        }

        if ($model = $request->query('model')) {
            $query->where('model', 'like', '%'.$model.'%');
        }

        if ($request->filled('status')) {
            $status = $request->query('status');
            if ($status === 'success') {
                $query->where('status', '<', 400);
            } elseif ($status === 'failed') {
                $query->where('status', '>=', 400);
            }
        }

        if ($request->filled('channel_id')) {
            $query->where('channel_id', (int) $request->query('channel_id'));
        }

        if ($request->filled('start')) {
            $query->where('created_at', '>=', Carbon::parse($request->query('start'))->startOfDay());
        }

        if ($request->filled('end')) {
            $query->where('created_at', '<=', Carbon::parse($request->query('end'))->endOfDay());
        }

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['时间', '用户', '模型', '渠道', '令牌', '上下文 Token', '输入 Token', '缓存命中 Token', '缓存写入 Token', '输出 Token', '总 Token', '套餐 Token 消耗', '扣费来源', '调用价值 (奇点)', '实扣奇点', '耗时 ms', '状态', '流式', '错误']);
            $query->with(['user', 'channel', 'token'])->orderByDesc('id')->chunk(300, function ($logs) use ($out) {
                foreach ($logs as $log) {
                    fputcsv($out, [
                        $log->created_at?->toDateTimeString(),
                        $log->user?->username,
                        $log->model,
                        $log->channel?->name,
                        $log->token?->name,
                        $log->context_tokens,
                        $log->prompt_tokens,
                        $log->cached_tokens,
                        $log->cache_creation_tokens,
                        $log->completion_tokens,
                        $log->total_tokens,
                        $log->token_quota,
                        $log->billing_source,
                        $log->quota,
                        $log->quota_charged,
                        $log->latency_ms,
                        $log->status < 400 ? '成功' : '失败',
                        $log->is_stream ? 'SSE' : '否',
                        $log->error,
                    ]);
                }
            });
            fclose($out);
        }, 'zz-relay-logs-'.date('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function respond(Request $request, $query): JsonResponse
    {
        if ($model = $request->query('model')) {
            $query->where('model', 'like', '%'.$model.'%');
        }

        if ($request->filled('status')) {
            $status = $request->query('status');

            if ($status === 'success') {
                $query->where('status', '<', 400);
            } elseif ($status === 'failed') {
                $query->where('status', '>=', 400);
            }
        }

        if ($request->filled('channel_id')) {
            $query->where('channel_id', (int) $request->query('channel_id'));
        }

        if ($request->filled('start')) {
            $query->where('created_at', '>=', Carbon::parse($request->query('start'))->startOfDay());
        }

        if ($request->filled('end')) {
            $query->where('created_at', '<=', Carbon::parse($request->query('end'))->endOfDay());
        }

        $paginator = $query->with(['user', 'channel', 'token'])
            ->orderByDesc('id')
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($paginator->items())->map->toApiArray(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ]);
    }
}
