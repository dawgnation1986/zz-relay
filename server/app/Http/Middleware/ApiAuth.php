<?php

namespace App\Http\Middleware;

use App\Models\AuthToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        $row = AuthToken::resolve($plain);

        if (! $row || ! $row->user || ! $row->user->status) {
            return response()->json(['message' => '登录已失效，请重新登录'], 401);
        }

        $row->forceFill(['last_used_at' => now()])->save();

        $request->attributes->set('auth_user', $row->user);
        $request->attributes->set('auth_token_row', $row);
        $request->setUserResolver(fn () => $row->user);

        return $next($request);
    }
}
