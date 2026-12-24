<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('supervises every queue a job is dispatched to', function (): void {
    $directories = array_merge([base_path('app')], glob(base_path('Modules/*/app'), GLOB_ONLYDIR) ?: []);
    $sources = collect($directories)
        ->filter(fn (string $directory): bool => is_dir($directory))
        ->flatMap(fn (string $directory): array => File::allFiles($directory))
        ->filter(fn (SplFileInfo $file): bool => $file->getExtension() === 'php');

    $literal = $sources->flatMap(fn (SplFileInfo $file): array => Str::matchAll(
        "/onQueue\\(['\"]([a-z_-]+)['\"]\\)/",
        (string) file_get_contents($file->getPathname()),
    )->all());

    $configured = collect([
        config('scout.queue.queue'),
        config('mes.queue.name'),
        config('mes.machine.queue'),
        config('ai.features.moderation.queue', 'default'),
        config('media-library.queue_name'),
        'default',
    ])->filter(fn (mixed $queue): bool => is_string($queue));

    $supervised = collect(config('horizon.defaults'))
        ->flatMap(fn (array $supervisor): array => (array) $supervisor['queue']);

    expect($literal->merge($configured)->unique()->diff($supervised)->values()->all())->toBe([]);
    expect(collect(config('horizon.defaults'))->pluck('connection')->unique()->values()->all())->toBe(['redis']);

    $mesConfig = file_get_contents(base_path('Modules/MES/config/config.php'));
    expect(preg_match("/env\\(\\s*'MES_QUEUE_CONNECTION'\\s*,\\s*'([^']*)'\\s*\\)/", (string) $mesConfig, $matches))->toBe(1);
    expect($matches[1])->toBe('redis');

    foreach (['production', 'staging', 'local'] as $environment) {
        expect(array_keys(config("horizon.environments.{$environment}")))
            ->toEqualCanonicalizing(array_keys(config('horizon.defaults')));
    }

    $timeouts = collect(config('horizon.environments'))
        ->flatMap(fn (array $supervisors): array => array_column($supervisors, 'timeout'))
        ->merge(collect(config('horizon.defaults'))->pluck('timeout'))
        ->filter();
    expect($timeouts->max())->toBeLessThan(1000);
});
