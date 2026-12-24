<?php

declare(strict_types=1);

use App\Http\Middleware\DemoAutoAuthMiddleware;
use App\Http\Middleware\DemoRuntimeSettingsMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\View\Middleware\ShareErrorsFromSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            DemoAutoAuthMiddleware::class,
            DemoRuntimeSettingsMiddleware::class,
            HandleInertiaRequests::class,
        ]);

        // Run auto-auth and session runtime overrides after session start/errors
        // and before AuthenticatesRequests (Authenticate), so cold /ocr/* requests
        // authenticate and apply session overrides before auth checks execute.
        $middleware->appendToPriorityList(
            after: ShareErrorsFromSession::class,
            append: DemoAutoAuthMiddleware::class,
        );
        $middleware->appendToPriorityList(
            after: DemoAutoAuthMiddleware::class,
            append: DemoRuntimeSettingsMiddleware::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })
    ->create();
