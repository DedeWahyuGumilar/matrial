<?php

use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

/*
|--------------------------------------------------------------------------
| cPanel Separated Public Directory Support
|--------------------------------------------------------------------------
| Automatically point public_path() to sibling ../public_html when present,
| while remaining compatible with standard public/ fallback if absent.
*/
$cpanelPublicHtml = env('LARAVEL_PUBLIC_PATH') ?: dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'public_html';
if (is_dir($cpanelPublicHtml)) {
    $app->usePublicPath($cpanelPublicHtml);
}

return $app;
