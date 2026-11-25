<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RedirectToFirstRunSetup;
use App\Http\Middleware\RequireLaunchCookie;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Desktop\Desktop;
use App\Support\Desktop\FirstRunSetup;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        // Portable launcher only (no-op elsewhere): 403 unless the request carries the per-launch cookie.
        $middleware->prepend(RequireLaunchCookie::class);
        // That cookie is set before the web group runs, so it is not encrypted.
        $middleware->encryptCookies(except: [Desktop::LAUNCH_COOKIE]);
        $middleware->web(append: [SecurityHeaders::class, EnsureUserIsActive::class, RedirectToFirstRunSetup::class]);
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
        // Desktop: until the first administrator exists, guests go to the first-run setup screen.
        $middleware->redirectGuestsTo(fn () => route(FirstRunSetup::required() ? 'setup' : 'login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation']);
    })->create();

// Portable launcher only (no-op elsewhere): its APP_*_CACHE variables are C:\... paths.
Desktop::allowDriveLetterCachePaths($app);

return $app;
