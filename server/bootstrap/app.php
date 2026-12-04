<?php

use App\Http\Middleware\AdminAudit;
use App\Http\Middleware\AdminOnly;
use App\Http\Middleware\ApiAuth;
use App\Http\Middleware\Cors;
use App\Http\Middleware\RelayAuth;
use App\Http\Middleware\RelayThrottle;
use App\Http\Controllers\Relay\GeminiController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware(['relay.auth', 'relay.throttle'])
                ->prefix('v1')
                ->group(base_path('routes/relay.php'));

            Route::middleware(['relay.auth', 'relay.throttle'])
                ->prefix('v1beta')
                ->group(function () {
                    Route::post('models/{modelAction}', [GeminiController::class, 'generate'])->where('modelAction', '.*');
                });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // 必须在路由匹配之前处理 OPTIONS 预检，否则 Laravel 自动生成的
        // OPTIONS 响应会绕过路由中间件，第三方网页端会报 CORS 错误。
        $middleware->prepend(Cors::class);

        $middleware->alias([
            'api.auth' => ApiAuth::class,
            'admin' => AdminOnly::class,
            'admin.audit' => AdminAudit::class,
            'relay.auth' => RelayAuth::class,
            'relay.throttle' => RelayThrottle::class,
            'cors' => Cors::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
