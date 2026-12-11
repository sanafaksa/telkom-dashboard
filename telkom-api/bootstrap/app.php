<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
->withRouting(
    web: __DIR__.'/../routes/web.php',
    api: __DIR__.'/../routes/api.php',
    commands: __DIR__.'/../routes/console.php',
    health: '/up',
)

->withMiddleware(function (Middleware $middleware): void {
    // Alur: klien → Cloudflare → Nginx/CloudPanel (loopback) → Laravel.
    // Hanya loopback dan rentang IP Cloudflare yang dipercaya untuk X-Forwarded-For,
    // sehingga $request->ip() membaca IP asli klien, bukan IP proxy.
    // Sumber rentang: https://www.cloudflare.com/ips/ (perbarui bila Cloudflare mengubahnya).
    $middleware->trustProxies(at: [
        '127.0.0.1',
        '::1',
        // IPv4
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        // IPv6
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ]);

    $middleware->alias([
        'role'       => \App\Http\Middleware\EnsureRole::class,
        'permission' => \App\Http\Middleware\EnsurePermission::class,
        'active'     => \App\Http\Middleware\EnsureActive::class,
        'session'    => \App\Http\Middleware\EnsureSessionToken::class,
    ]);
})

->withExceptions(function (Exceptions $exceptions): void {
    $exceptions->shouldRenderJsonWhen(
        fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
    );
})->create();
