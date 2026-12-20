<?php

declare(strict_types=1);

use Database\Seeders\DevDatabaseSeeder;
use Tests\Support\LegacyAutoloaders;

/*
 * The dev seeder finds each module's Dev*.php seeders under the namespace root the module declares, so it does not
 * depend on the legacy loader that aliases the old root.
 */

it('resolves the dev seeders of the Laraplate modules under their declared root without the legacy loader', function (): void {
    $legacy_loaders = LegacyAutoloaders::takeOff();

    try {
        $remaining = LegacyAutoloaders::registered();
        $classes = new DevDatabaseSeeder()->seederClasses();
    } finally {
        LegacyAutoloaders::putBack($legacy_loaders);
    }

    expect($legacy_loaders)->not->toBeEmpty()
        ->and($remaining)->toBe([])
        ->and($classes)->toContain('Laraplate\\CMS\\Database\\Seeders\\DevCMSDatabaseSeeder')
        ->and($classes)->toContain('Laraplate\\Core\\Database\\Seeders\\DevCoreDatabaseSeeder')
        ->and(array_filter($classes, static fn (string $class): bool => ! str_starts_with($class, 'Laraplate\\')))->toBe([]);
});
