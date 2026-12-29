<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\EnsureStaffUsesScannerMode;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Daftar Trusted Proxies dikelola terpusat melalui config/security.php & AppServiceProvider (TRUSTED_PROXIES di .env)
        $middleware->web(append: [
            AddSecurityHeaders::class,
        ]);

        $middleware->alias([
            'active'        => EnsureUserIsActive::class,
            'role'          => EnsureUserHasRole::class,
            'scanner.staff' => EnsureStaffUsesScannerMode::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();