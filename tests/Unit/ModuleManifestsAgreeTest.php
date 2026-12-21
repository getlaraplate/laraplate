<?php

declare(strict_types=1);

use Composer\Semver\Semver;

/**
 * @return array<string, array{name: string, composer: array<string, mixed>, module: array<string, mixed>, path: string}>
 */
function manifest_modules(): array
{
    $modules = [];

    foreach (glob(base_path('Modules/*/module.json')) ?: [] as $module_file) {
        $path = dirname($module_file);

        /** @var array<string, mixed> $module */
        $module = json_decode((string) file_get_contents($module_file), true, 512, JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents($path . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $name = (string) $module['name'];
        $modules[$name] = ['name' => $name, 'composer' => $composer, 'module' => $module, 'path' => $path];
    }

    return $modules;
}

/**
 * @param  array<string, mixed>  $composer
 * @return array<string, string>
 */
function manifest_require(array $composer): array
{
    /** @var array<string, string> */
    return $composer['require'] ?? [];
}

it('gives every module the library type', function (): void {
    $modules = manifest_modules();
    expect($modules)->not->toBeEmpty();

    foreach ($modules as $module) {
        expect($module['composer']['type'] ?? null)->toBe('library', "{$module['name']} must be a library");
    }
});

it('mirrors every module.json requirement as a composer requirement', function (): void {
    $modules = manifest_modules();

    foreach ($modules as $module) {
        /** @var list<string> $requires */
        $requires = $module['module']['requires'] ?? [];

        foreach ($requires as $required_name) {
            expect($modules)->toHaveKey($required_name);

            $package = (string) $modules[$required_name]['composer']['name'];

            expect(array_key_exists($package, manifest_require($module['composer'])))
                ->toBeTrue("{$module['name']} must require {$package}");
        }
    }
});

it('constrains each module requirement to the version checked out beside it', function (): void {
    $modules = manifest_modules();

    foreach ($modules as $module) {
        /** @var list<string> $requires */
        $requires = $module['module']['requires'] ?? [];

        foreach ($requires as $required_name) {
            $required = $modules[$required_name]['composer'];
            $constraint = manifest_require($module['composer'])[(string) $required['name']] ?? '';
            $version = mb_ltrim((string) $required['version'], 'v');

            expect(Semver::satisfies($version, $constraint))
                ->toBeTrue("{$module['name']} requires {$required['name']} {$constraint}, checked out is {$version}");
        }
    }
});

it('lists every optional module in core suggest and nothing else', function (): void {
    $modules = manifest_modules();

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

it('declares every vendor namespace a module imports', function (): void {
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
    ];

    $modules = manifest_modules();
    $by_package = [];

    foreach ($modules as $module) {
        $by_package[(string) $module['composer']['name']] = $module;
    }

    /**
     * Packages a module declares itself or through the modules it requires.
     *
     * @param  list<string>  $seen
     * @return list<string>
     */
    $declared = static function (array $module, array $seen = []) use (&$declared, $by_package): array {
        $packages = array_keys(manifest_require($module['composer']));
        $seen[] = (string) $module['composer']['name'];

        foreach ($packages as $package) {
            if (isset($by_package[$package]) && ! in_array($package, $seen, true)) {
                $packages = array_merge($packages, $declared($by_package[$package], $seen));
            }
        }

        return array_values(array_unique($packages));
    };

    foreach ($modules as $module) {
        $used = [];

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($module['path'] . '/app', FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            preg_match_all('/^use\s+(?:function\s+|const\s+)?\\\\?([A-Za-z0-9_\\\\]+)/m', (string) file_get_contents($file->getPathname()), $matches);

            foreach ($matches[1] as $imported) {
                foreach ($namespaces as $prefix => $package) {
                    if (str_starts_with($imported . '\\', $prefix) || str_starts_with($imported, $prefix)) {
                        $used[$package] = true;
                    }
                }
            }
        }

        $available = $declared($module);

        foreach (array_keys($used) as $package) {
            expect(in_array($package, $available, true))->toBeTrue("{$module['name']} imports {$package} without requiring it");
        }
    }
});
