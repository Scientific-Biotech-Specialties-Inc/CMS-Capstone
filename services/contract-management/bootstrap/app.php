<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->alias([
            'auth.internal'   => \App\Http\Middleware\AuthenticateInternal::class,
            'permission'      => \App\Http\Middleware\HasPermission::class,
            'role'            => \App\Http\Middleware\HasRole::class,
            'internal.secret' => \App\Http\Middleware\ValidateInternalSecret::class,
            'prs.auth'        => \App\Http\Middleware\AuthenticatePrsIntegration::class,
        ]);
        $middleware->encryptCookies(except: [
            'session_id',
            'access_token',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(fn (\Illuminate\Http\Request $request, \Throwable $e) => $request->is('api/*') || $request->expectsJson());
    })->create();
