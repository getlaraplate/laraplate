<?php

declare(strict_types=1);

use Composer\Semver\Semver;
use Tests\Support\ModuleManifests;

it('gives every module the library type', function (): void {
    $modules = ModuleManifests::all();
    expect($modules)->not->toBeEmpty();

    foreach ($modules as $module) {
        expect($module['composer']['type'] ?? null)->toBe('library', "{$module['name']} must be a library");
    }
});

it('mirrors every module.json requirement as a composer requirement', function (): void {
    $modules = ModuleManifests::all();

    foreach ($modules as $module) {
        /** @var list<string> $requires */
        $requires = $module['module']['requires'] ?? [];

        foreach ($requires as $required_name) {
            expect($modules)->toHaveKey($required_name);

            $package = (string) $modules[$required_name]['composer']['name'];

            expect(array_key_exists($package, ModuleManifests::require($module['composer'])))
                ->toBeTrue("{$module['name']} must require {$package}");
        }
    }
});

it('constrains each module requirement to the version checked out beside it', function (): void {
    $modules = ModuleManifests::all();

    foreach ($modules as $module) {
        /** @var list<string> $requires */
        $requires = $module['module']['requires'] ?? [];

        foreach ($requires as $required_name) {
            $required = $modules[$required_name]['composer'];
            $constraint = ModuleManifests::require($module['composer'])[(string) $required['name']] ?? '';
            $version = mb_ltrim((string) $required['version'], 'v');

            expect(Semver::satisfies($version, $constraint))
                ->toBeTrue("{$module['name']} requires {$required['name']} {$constraint}, checked out is {$version}");
        }
    }
});

it('lists every optional module in core suggest and nothing else', function (): void {
    $modules = ModuleManifests::all();

    $expected = [];

    foreach ($modules as $name => $module) {
        if ($name !== 'Core') {
            $expected[] = (string) $module['composer']['name'];
        }
    }

    /** @var array<string, mixed> $suggest */
    $suggest = $modules['Core']['composer']['suggest'] ?? [];

    $suggested = array_values(array_filter(
        array_keys($suggest),
        static fn (string $package): bool => str_starts_with($package, 'getlaraplate/'),
    ));

    sort($expected);
    sort($suggested);

    expect($suggested)->toBe($expected);

    foreach ($suggest as $package => $reason) {
        expect($reason)->toBeString()->not->toBeEmpty();
        expect(str_contains((string) $reason, "\n"))->toBeFalse("{$package} reason must be one line");
    }

    expect($suggest)->toHaveKeys(['yajra/laravel-oci8', 'easi-power/laravel-db2']);
});

it('declares every vendor namespace a module uses in its own require', function (): void {
    $namespaces = [
        'Nwidart\\Modules\\' => 'nwidart/laravel-modules',
        'Coolsam\\Modules\\' => 'coolsam/modules',
        'Filament\\' => 'filament/filament',
        'Laravel\\Sanctum\\' => 'laravel/sanctum',
        'Laravel\\Scout\\' => 'laravel/scout',
        'Spatie\\Permission\\' => 'spatie/laravel-permission',
        'Livewire\\' => 'livewire/livewire',
        'Symfony\\Component\\Yaml\\' => 'symfony/yaml',
        'League\\Csv\\' => 'league/csv',
        'OpenSpout\\' => 'openspout/openspout',
        'PhpParser\\' => 'nikic/php-parser',
        'Symfony\\Component\\Process\\' => 'symfony/process',
        'Laravel\\Prompts\\' => 'laravel/prompts',
        'Composer\\InstalledVersions' => 'composer-runtime-api',
    ];

    $modules = ModuleManifests::all();

    foreach ($modules as $module) {
        $used = [];

        // The code a module ships and runs in an application: seeders and migrations, routes and config too.
        foreach (['app', 'database', 'routes', 'config'] as $directory) {
            if (! is_dir($module['path'] . '/' . $directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module['path'] . '/' . $directory, FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                // Imported names, and fully qualified names written in the code itself.
                preg_match_all('/^use\s+(?:function\s+|const\s+)?\\\\?([A-Za-z0-9_\\\\]+)/m', $source, $imports);
                preg_match_all('/(?<![A-Za-z0-9_\\\\])\\\\([A-Z][A-Za-z0-9_]*(?:\\\\[A-Za-z0-9_]+)+)/', $source, $qualified);

                foreach ([...$imports[1], ...$qualified[1]] as $name) {
                    foreach ($namespaces as $prefix => $package) {
                        if (str_starts_with($name, $prefix)) {
                            $used[$package] = true;
                        }
                    }
                }
            }
        }

        $available = array_keys(ModuleManifests::require($module['composer']));

        foreach (array_keys($used) as $package) {
            expect(in_array($package, $available, true))->toBeTrue("{$module['name']} uses {$package} without requiring it");
        }
    }
});
