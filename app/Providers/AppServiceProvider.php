<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * Trusted proxies are configured here, not in `bootstrap/app.php`, because the
     * middleware callback of the application builder runs before the configuration
     * repository is loaded.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            Event::listen(WorkerStarting::class, $this->warnWhenRetryAfterIsTooLow(...));
        }

        $trusted_proxies = config('app.trusted_proxies');

        if (! is_string($trusted_proxies) || $trusted_proxies === '') {
            return;
        }

        TrustProxies::at($trusted_proxies);

        $this->trustProxiesDuringBoot();
    }

    /**
     * Warns, once per worker start, when the redis `retry_after` is not above the longest Horizon supervisor
     * `timeout`: such a job is handed out a second time while the first run is still going. A `.env` deployed
     * before the default became 1000 keeps its old `REDIS_QUEUE_RETRY_AFTER`, which this makes visible.
     */
    private function warnWhenRetryAfterIsTooLow(WorkerStarting $event): void
    {
        if (config('queue.connections.' . $event->connectionName . '.driver') !== 'redis') {
            return;
        }

        $retry_after = (int) config('queue.connections.' . $event->connectionName . '.retry_after');
        $longest_timeout = $this->longestHorizonTimeout();

        if ($retry_after > $longest_timeout) {
            return;
        }

        Log::warning(sprintf(
            'Queue connection "%s" has retry_after %d, not above the longest Horizon supervisor timeout %d: raise REDIS_QUEUE_RETRY_AFTER or long jobs run twice.',
            $event->connectionName,
            $retry_after,
            $longest_timeout,
        ));
    }

    private function longestHorizonTimeout(): int
    {
        $supervisors = array_merge(
            array_values((array) config('horizon.defaults')),
            ...array_values(array_map(array_values(...), (array) config('horizon.environments'))),
        );

        return (int) max([0, ...array_map(
            static fn (mixed $supervisor): int => is_array($supervisor) && is_numeric($supervisor['timeout'] ?? null) ? (int) $supervisor['timeout'] : 0,
            $supervisors,
        )]);
    }

    /**
     * Apply the trusted proxy headers to the current request while providers boot.
     *
     * The global TrustProxies middleware only runs after every provider has booted, so
     * URLs built during boot (Filament panel assets, for instance) would otherwise keep
     * the proxied scheme, which the browser then blocks as mixed content behind TLS.
     */
    private function trustProxiesDuringBoot(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        $request = $this->app->make('request');

        if (! $request instanceof Request) {
            return;
        }

        (new TrustProxies)->handle($request, static fn (Request $trusted_request): Request => $trusted_request);

        $this->app->make('url')->setRequest($request);
    }
}
