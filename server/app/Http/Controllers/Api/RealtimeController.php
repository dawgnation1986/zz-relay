<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\Token;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 仅供本机 Node 代理在 WebSocket upgrade 前调用，返回真实上游 Realtime 地址。
 */
class RealtimeController extends Controller
{
    public function resolve(Request $request): JsonResponse
    {
        $secret = (string) config('relay.proxy_secret', 'zz-local-realtime');

        if (! hash_equals($secret, (string) $request->header('x-proxy-secret'))) {
            return response()->json(['message' => 'forbidden'], 403);
        }

        $plain = $request->bearerToken()
            ?: $request->header('x-api-key')
            ?: $request->query('api-key')
            ?: $request->query('key');

        if (! $plain) {
            return response()->json(['message' => 'missing api key'], 401);
        }

        $token = Token::query()->with('user')->where('key', $plain)->first();
        if (! $token || ! $token->status || ! $token->user || ! $token->user->status) {
            return response()->json(['message' => 'invalid api key'], 401);
        }

        $model = (string) ($request->query('model') ?? '');
        if ($model === '') {
            return response()->json(['message' => 'missing model'], 400);
        }

        if (! $token->allowsModel($model)) {
            return response()->json(['message' => 'model not allowed'], 403);
        }

        $channel = Channel::query()
            ->where('status', true)
            ->get()
            ->first(fn (Channel $item) => in_array($item->type, ['openai', 'openai_compatible'], true)
                && $item->supportsModel($model)
                && str_contains((string) $item->base_url, 'api.openai.com'));

        if (! $channel) {
            return response()->json([
                'message' => '当前没有支持 OpenAI Realtime 的渠道；Realtime 需要上游提供 WebSocket 接口（目前仅识别 api.openai.com）。',
            ], 503);
        }

        $base = rtrim((string) $channel->base_url, '/');
        $wsBase = preg_replace('#^https?://#', 'wss://', $base);
        $path = str_ends_with($wsBase, '/v1') ? '/realtime' : '/v1/realtime';
        $url = $wsBase.$path.'?model='.rawurlencode($channel->upstreamModel($model));

        return response()->json([
            'url' => $url,
            'headers' => [
                'Authorization: Bearer '.$channel->api_key,
                'OpenAI-Beta: realtime=v1',
            ],
        ]);
    }
}
