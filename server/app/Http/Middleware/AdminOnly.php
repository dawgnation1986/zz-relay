<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->attributes->get('auth_user') ?? $request->user();

        if (! $user || ! $user->isAdmin()) {
            return response()->json(['message' => '没有管理员权限'], 403);
        }

        return $next($request);
    }
}
