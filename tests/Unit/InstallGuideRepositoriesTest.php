<?php

declare(strict_types=1);

use Tests\Support\ModuleManifests;

/**
 * The install guide tells an application which repositories to add before it requires Laraplate: the modules are
 * not on Packagist, and Composer reads `repositories` only from the root project.
 */
beforeEach(function (): void {
    $this->guide = (string) file_get_contents(base_path('Modules/Core/docs/INSTALLING_LARAPLATE.md'));
    $this->packages = array_values(array_map(static fn (array $module): string => (string) $module['composer']['name'], ModuleManifests::all()));
    sort($this->packages);
});

it('gives the composer config line of every module repository and of the Db2 fork', function (): void {
    expect($this->packages)->toHaveCount(8);

    foreach ($this->packages as $package) {
        $short = mb_substr($package, mb_strlen('getlaraplate/'));

        expect($this->guide)->toContain(sprintf('composer config repositories.%s \'{"type":"vcs","url":"https://github.com/%s","no-api":true}\'', $short, $package));
    }

    expect($this->guide)->toContain('https://github.com/swolley/laravel-db2');
});

it('says for each module which repositories it needs, as the manifests require them', function (): void {
    $requires = [];

    foreach (ModuleManifests::all() as $module) {
        $requires[(string) $module['composer']['name']] = array_values(array_filter(
            array_keys(ModuleManifests::require($module['composer'])),
            static fn (string $name): bool => str_starts_with($name, 'getlaraplate/'),
        ));
    }

    $closure = static function (string $package) use (&$closure, $requires): array {
        $all = [$package];

        foreach ($requires[$package] as $required) {
            $all = [...$all, ...$closure($required)];
        }

        return array_values(array_unique($all));
    };

    $section = mb_substr($this->guide, (int) mb_strpos($this->guide, '### The repositories to add'));
    $section = mb_substr($section, 0, (int) mb_strpos($section, "\n## ", 1) ?: null);

    foreach ($this->packages as $package) {
        $expected = array_map(static fn (string $name): string => mb_substr($name, mb_strlen('getlaraplate/')), $closure($package));
        sort($expected);

        preg_match('/^\| `' . preg_quote($package, '/') . '` \| (.+) \|$/m', $section, $row);
        expect($row)->not->toBeEmpty("The repositories table has no row for {$package}");

        preg_match_all('/`([a-z]+)`/', $row[1], $names);
        $listed = $names[1];
        sort($listed);

        expect($listed)->toBe($expected, "Wrong repositories for {$package}");
    }
});

it('says which stability the application keeps and that the list goes away on Packagist', function (): void {
    expect($this->guide)->toContain('`minimum-stability` stays `stable`')
        ->and($this->guide)->toContain('Once the packages are on Packagist');
});
