<?php

declare(strict_types=1);

use Database\Seeders\DevDatabaseSeeder;
use Laraplate\Core\Support\LegacyClassAutoloader;

/*
 * The dev seeder finds each module's Dev*.php seeders under the namespace root the module declares, so it does not
 * depend on the legacy loader that aliases the old root.
 */

/**
 * Takes the legacy loaders off the autoload stack and returns them, so a test can put them back.
 *
 * @return list<LegacyClassAutoloader>
 */
function dev_seeder_unregister_legacy_loaders(): array
{
    $loaders = [];

    foreach (spl_autoload_functions() as $loader) {
        if (is_array($loader) && $loader[0] instanceof LegacyClassAutoloader) {
            spl_autoload_unregister($loader);
            $loaders[] = $loader[0];
        }
    }

    return $loaders;
}

it('resolves the dev seeders of the Laraplate modules under their declared root without the legacy loader', function (): void {
    $legacy_loaders = dev_seeder_unregister_legacy_loaders();

    try {
        $classes = new DevDatabaseSeeder()->seederClasses();
    } finally {
        foreach ($legacy_loaders as $loader) {
            $loader->register();
        }
    }

    expect($classes)->toContain('Laraplate\\CMS\\Database\\Seeders\\DevCMSDatabaseSeeder')
        ->and($classes)->toContain('Laraplate\\Core\\Database\\Seeders\\DevCoreDatabaseSeeder')
        ->and(array_filter($classes, static fn (string $class): bool => ! str_starts_with($class, 'Laraplate\\')))->toBe([]);
});
