<?php

use App\Exceptions\ProblemRenderer;
use App\Http\Middleware\AddInstanceHeader;
use App\Http\Middleware\AuthenticateJwt;
use App\Http\Middleware\EnsureAdmin;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        // Contract paths have no /api prefix (e.g. /health, /users).
        apiPrefix: '',
    )
    // POST /broadcasting/auth (authorizes the private WebSocket channels). It needs a valid JWT, not a session.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['auth.jwt']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Global: every response says which copy of the EAPI served it (load balancing).
        $middleware->append(AddInstanceHeader::class);

        $middleware->alias([
            'auth.jwt' => AuthenticateJwt::class,
            'admin' => EnsureAdmin::class,
        ]);

        // Do not trim passwords (the camelCase names of the contract are not in Laravel's default list).
        $middleware->trimStrings(except: ['password', 'currentPassword', 'newPassword']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // This service only serves JSON, so errors are always rendered as JSON.
        $exceptions->shouldRenderJsonWhen(fn () => true);

        // Every error is returned as RFC 7807 Problem Details (application/problem+json).
        $exceptions->render(new ProblemRenderer);
    })->create();
