<?php

use App\Actions\Notifications\SendThrowableAlert;
use App\Http\Middleware\EnsureEmailIsVerifiedWhenPresent;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ProtectShowcaseOwner;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use LaravelLang\Routes\Middlewares\LocalizationBySession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: [fn (Request $request): bool => $request->is('api/v1/*')]);
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Accounts without an email address have nothing to verify.
        $middleware->alias(['verified' => EnsureEmailIsVerifiedWhenPresent::class]);

        $middleware->web(append: [
            LocalizationBySession::class,
            ProtectShowcaseOwner::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $throwable): void {
            app(SendThrowableAlert::class)->handle($throwable);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
