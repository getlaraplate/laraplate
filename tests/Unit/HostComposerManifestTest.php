<?php

declare(strict_types=1);

it('replaces the eight module packages and drops the module installer', function (): void {
    /** @var array<string, mixed> $manifest */
    $manifest = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    $packages = [
        'getlaraplate/laracore',
        'getlaraplate/laraai',
        'getlaraplate/laracms',
        'getlaraplate/laracrm',
        'getlaraplate/laraerp',
        'getlaraplate/larames',
        'getlaraplate/larasao',
        'getlaraplate/larashop',
    ];

    $replace = $manifest['replace'] ?? [];

    foreach ($packages as $package) {
        expect($replace)->toHaveKey($package);
        expect($replace[$package])->toBe('*');
    }

    expect($manifest['require'])->not->toHaveKey('joshbrw/laravel-module-installer');
    expect($manifest['config']['allow-plugins'])->not->toHaveKey('joshbrw/laravel-module-installer');
    expect($manifest['extra'])->not->toHaveKey('installer-paths');
    expect($manifest['extra']['merge-plugin']['include'])->toContain('Modules/*/composer.json');
});

it('reads the dev queue list from Core', function (): void {
    /** @var array<string, mixed> $manifest */
    $manifest = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
    $dev = implode(' ', $manifest['scripts']['dev']);

    expect($dev)->toContain('--queue=$(php artisan laraplate:queues)')
        ->and($dev)->not->toContain('--queue=default');
});

it('keeps the packages Core registers itself out of discovery', function (): void {
    // Laravel merges the extra.laravel.dont-discover of the root and of every installed package. In the host Core is
    // replaced, not installed, so its list is never read here and the host repeats it.
    /** @var array<string, mixed> $host */
    $host = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    /** @var array<string, mixed> $core */
    $core = json_decode((string) file_get_contents(base_path('Modules/Core/composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($core['extra']['laravel']['dont-discover'])->toContain('easi-power/laravel-db2', 'yajra/laravel-oci8')
        ->and($host['extra']['laravel']['dont-discover'])->toContain(...$core['extra']['laravel']['dont-discover']);
});
