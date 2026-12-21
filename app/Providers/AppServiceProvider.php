<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Application-level providers of the development host. What Laraplate needs to run (middleware groups, validation
 * context, queue warning, trusted proxies) lives in `ApplicationIntegrationServiceProvider` of Core.
 */
final class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void {}
}
