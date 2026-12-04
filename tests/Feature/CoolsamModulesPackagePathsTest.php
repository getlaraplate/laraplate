<?php

declare(strict_types=1);

use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/*
 * The package's Spatie provider derives the package directory by reflecting on the class it is
 * declared in, so a subclass of it declared in the application answered `<root>/app` and pulled
 * every package path into the application: `vendor:publish` copied the application views and
 * translations into resources/{views,lang}/vendor/modules, the `modules::` view namespace resolved
 * to application files, and the package config was merged from the published copy instead of the
 * package default. coolsam/modules now registers itself, so the directory is its own again. These
 * tests keep every package path inside the package.
 */

/**
 * @return array<string, array<string, string>>
 */
function coolsam_publish_groups(): array
{
    return array_filter(
        ServiceProvider::$publishGroups,
        static fn (string $group): bool => str_starts_with($group, 'modules-'),
        ARRAY_FILTER_USE_KEY,
    );
}

it('publishes the coolsam package files from inside the package', function (): void {
    $package_path = base_path('vendor/coolsam/modules');
    $groups = coolsam_publish_groups();

    expect($groups)->not->toBeEmpty();

    foreach ($groups as $group => $paths) {
        foreach (array_keys($paths) as $source) {
            expect(realpath($source))
                ->not->toBeFalse("The source of [{$group}] does not exist: {$source}")
                ->toStartWith($package_path);
        }
    }
});

it('does not expose the application resources under the package namespaces', function (): void {
    foreach (coolsam_publish_groups() as $group => $paths) {
        foreach (array_keys($paths) as $source) {
            expect(realpath($source))
                ->not->toBe(realpath(resource_path('views')), "The group [{$group}] publishes the application views.")
                ->not->toBe(realpath(resource_path('lang')), "The group [{$group}] publishes the application translations.")
                ->not->toBe(realpath(config_path('filament-modules.php')), "The group [{$group}] publishes the application config onto itself.");
        }
    }

    foreach (View::getFinder()->getHints()['modules'] ?? [] as $hint) {
        expect(realpath($hint))->toStartWith(base_path('vendor/coolsam/modules'));
    }
});
