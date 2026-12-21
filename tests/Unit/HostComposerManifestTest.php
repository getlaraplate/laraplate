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
