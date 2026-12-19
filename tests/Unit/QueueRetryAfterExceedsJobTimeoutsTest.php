<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;

$longestTimeout = function (): int {
    $directories = array_merge([base_path('app')], glob(base_path('Modules/*/app'), GLOB_ONLYDIR) ?: []);
    $scoutTimeout = (int) config('scout.queue.timeout', 120);

    $jobTimeouts = collect($directories)
        ->filter(fn (string $directory): bool => is_dir($directory))
        ->flatMap(fn (string $directory): array => File::allFiles($directory))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php')
        ->map(function (SplFileInfo $file): ?string {
            $source = (string) file_get_contents($file->getPathname());

            if (! str_contains($source, 'ShouldQueue')
                || preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1
                || preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $class) !== 1) {
                return null;
            }

            return $namespace[1] . '\\' . $class[1];
        })
        ->filter(fn (?string $class): bool => $class !== null && class_exists($class) && is_subclass_of($class, ShouldQueue::class))
        ->map(function (string $class) use ($scoutTimeout): int {
            $defaults = new ReflectionClass($class)->getDefaultProperties();
            $timeout = $defaults['timeout'] ?? null;

            if (is_int($timeout)) {
                return $timeout;
            }

            return is_subclass_of($class, Laraplate\Core\Search\Jobs\CommonSearchJob::class) ? $scoutTimeout : 60;
        });

    $supervisorTimeouts = collect(config('horizon.environments'))
        ->flatMap(fn (array $supervisors): array => array_column($supervisors, 'timeout'))
        ->merge(collect(config('horizon.defaults'))->pluck('timeout'))
        ->filter();

    expect($jobTimeouts)->not->toBeEmpty();

    return (int) max($jobTimeouts->max(), $supervisorTimeouts->max(), $scoutTimeout);
};

it('ships a config/queue.php retry_after default above every job and supervisor timeout', function () use ($longestTimeout): void {
    $source = (string) file_get_contents(config_path('queue.php'));

    expect(preg_match("/'retry_after' => \\(int\\) env\\('REDIS_QUEUE_RETRY_AFTER', (\\d+)\\)/", $source, $match))->toBe(1);
    expect((int) $match[1])->toBeGreaterThan($longestTimeout());
});

it('ships a .env.example REDIS_QUEUE_RETRY_AFTER above every job and supervisor timeout', function () use ($longestTimeout): void {
    $source = (string) file_get_contents(base_path('.env.example'));

    expect(preg_match('/^REDIS_QUEUE_RETRY_AFTER=(\\d+)/m', $source, $match))->toBe(1);
    expect((int) $match[1])->toBeGreaterThan($longestTimeout());
});

it('ships a config/queue.php retry_after default above every job and supervisor timeout for the database and beanstalkd connections', function (string $variable) use ($longestTimeout): void {
    $source = (string) file_get_contents(config_path('queue.php'));

    expect(preg_match("/'retry_after' => \\(int\\) env\\('" . $variable . "', (\\d+)\\)/", $source, $match))->toBe(1);
    expect((int) $match[1])->toBeGreaterThan($longestTimeout());
})->with(['DB_QUEUE_RETRY_AFTER', 'BEANSTALKD_QUEUE_RETRY_AFTER']);
