<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminAudit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }

        try {
            $user = $request->attributes->get('auth_user');
            $payload = collect($request->except([
                'password', 'old_password', 'new_password', 'api_key', 'key',
                'secret', 'token', 'client_secret', 'payment_key',
            ]))->reject(function ($value, $key) {
                return is_string($key) && preg_match('/(password|secret|token|api_key|(^|_)key$)/i', $key) === 1;
            })->all();

            if (str_ends_with($request->path(), 'admin/config/import')) {
                $payload = ['note' => '配置文件内容已省略，避免审计日志保存上游密钥'];
            }

            AuditLog::query()->create([
                'user_id' => $user?->id,
                'action' => strtoupper($request->method()).' /'.$request->path(),
                'target_type' => null,
                'target_id' => null,
                'detail' => [
                    'status' => $response->getStatusCode(),
                    'input' => $payload,
                ],
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // 审计失败不能影响业务响应。
        }

        return $response;
    }
}
