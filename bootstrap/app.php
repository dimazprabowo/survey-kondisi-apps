<?php

use App\Http\Middleware\CheckRegistrationOpen;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifySsoSecret;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Trust forwarded headers (X-Forwarded-Proto/Host) from reverse proxies
        // like Cloudflare Tunnel so requests are detected as HTTPS.
        $middleware->trustProxies(at: '*');

        // Must run after TrustProxies so $request->secure() reflects the
        // forwarded scheme — prepending it would cause a redirect loop.
        $middleware->append(ForceHttps::class);
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'sso.secret' => VerifySsoSecret::class,
            'registration.open' => CheckRegistrationOpen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
