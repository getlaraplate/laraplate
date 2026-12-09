<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;

it('keeps the redis retry_after above every job and supervisor timeout', function (): void {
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

            return is_subclass_of($class, Modules\Core\Search\Jobs\CommonSearchJob::class) ? $scoutTimeout : 60;
        });

    $supervisorTimeouts = collect(config('horizon.environments'))
        ->flatMap(fn (array $supervisors): array => array_column($supervisors, 'timeout'))
        ->merge(collect(config('horizon.defaults'))->pluck('timeout'))
        ->filter();

    expect($jobTimeouts)->not->toBeEmpty();

    $longest = max($jobTimeouts->max(), $supervisorTimeouts->max(), $scoutTimeout);

    expect((int) config('queue.connections.redis.retry_after'))->toBeGreaterThan($longest);
});
