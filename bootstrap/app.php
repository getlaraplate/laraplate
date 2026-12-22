<?php

declare(strict_types=1);

use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Session\Middleware\AuthenticateSession;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Named limiters count in Redis, except under the test runner: there they count in the cache store of the
        // test environment, so no test reads or writes the developer's Redis. This callback runs when the HTTP
        // kernel is resolved; under the test runner that happens after the application is bootstrapped, so
        // runningUnitTests() is true there. Everywhere else it stays false, so production keeps the Redis limiter.
        if (! app()->runningUnitTests()) {
            $middleware->throttleWithRedis();
        }

        // $middleware->alias([
        //     // 'auth' => \App\Http\Middleware\Authenticate::class,
        //     // 'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        //     // 'auth.session' => AuthenticateSession::class,
        //     // 'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        //     // 'can' => \Illuminate\Auth\Middleware\Authorize::class,
        //     // // 'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        //     // 'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        //     // 'precognitive' => \Illuminate\Foundation\Http\Middleware\HHandlePrecognitiveRequests::class,
        //     // 'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        //     // 'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        //     // 'hierarchical_permissions' => \Junges\ACL\Middlewares\HierarchicalPermissionsMiddleware::class
        //     // 'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
        //     // 'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
        //     // 'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
        //     // 'verified' => EnsureEmailIsVerified::class,
        // ]);

        $middleware->web(
            append: [
                'auth.session',
            ],
            remove: [],
        );

        // $middleware->api([
        //     'throttle:api',
        // ]);
    })
    ->withExceptions()
    ->create();

$app->beforeBootstrapping(RegisterProviders::class, static function (Illuminate\Contracts\Foundation\Application $application): void {
    $early_providers = [
        Illuminate\Redis\RedisServiceProvider::class,
        Illuminate\Cache\CacheServiceProvider::class,
        Illuminate\Filesystem\FilesystemServiceProvider::class,
        Illuminate\Translation\TranslationServiceProvider::class,
    ];

    foreach ($early_providers as $provider) {
        $application->register($provider);
    }

    // The module activator opens the default connection while the module repository registers: a Db2 or Oracle
    // default needs its driver before that. Core's bootstrap provider is listed in bootstrap/providers.php, which
    // registers after the package providers, so the host registers the drivers here.
    Laraplate\Core\Install\LaraplateBootstrapServiceProvider::registerDatabaseDrivers($application);
});

return $app;
