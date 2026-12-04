<?php

namespace App\Http\Middleware;

use App\Models\Token;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RelayAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken()
            ?: $request->header('x-api-key')
            ?: $request->header('x-goog-api-key')
            ?: $request->query('key');

        if (! $plain || ! str_starts_with($plain, 'sk-')) {
            return $this->error('缺少有效的 API Key，请在 Authorization: Bearer sk-xxx 中传入', 'invalid_api_key', 401);
        }

        $token = Token::query()->with('user')->where('key', $plain)->first();

        if (! $token) {
            return $this->error('API Key 不存在', 'invalid_api_key', 401);
        }

        if (! $token->status) {
            return $this->error('该 API Key 已被禁用', 'api_key_disabled', 403);
        }

        if ($token->isExpired()) {
            return $this->error('该 API Key 已过期', 'api_key_expired', 403);
        }

        if (! $token->user || ! $token->user->status) {
            return $this->error('账号已被禁用', 'user_disabled', 403);
        }

        if (! $token->allowsIp((string) $request->ip())) {
            return $this->error('当前 IP 不在该 API Key 的白名单内', 'ip_not_allowed', 403);
        }

        $request->attributes->set('relay_token', $token);
        $request->attributes->set('relay_user', $token->user);

        $token->forceFill(['last_used_at' => now()])->save();

        return $next($request);
    }

    private function error(string $message, string $type, int $status): Response
    {
        return response()->json([
            'error' => [
                'message' => $message,
                'type' => $type,
                'code' => $type,
            ],
        ], $status);
    }
}
