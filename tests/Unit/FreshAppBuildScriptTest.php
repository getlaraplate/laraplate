<?php

declare(strict_types=1);

use Tests\Support\FreshAppBuildSandbox;

/*
 * scripts/fresh-app/build.sh, run against a fake composer: which repositories and packages it asks for, where the
 * existing database goes, and how it prepares the drivers and connections of Oracle and Db2. The real build runs in
 * .github/workflows/fresh-app.yml and engines.yml.
 */

beforeEach(function (): void {
    $this->sandbox = FreshAppBuildSandbox::create();
});

afterEach(function (): void {
    $this->sandbox->remove();
});

it('adds a path repository per module that keeps a directory name with a quote and a space', function (): void {
    [$code, $output] = $this->sandbox->run();

    expect($code)->toBe(0, $output);

    $repositories = $this->sandbox->callsStartingWith(['composer', 'config', 'repositories.laracore']);

    expect($repositories)->toHaveCount(1)
        ->and(json_decode($repositories[0][3], true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['type' => 'path', 'url' => $this->sandbox->checkout() . '/Modules/Core', 'options' => ['symlink' => false]])
        ->and($this->sandbox->callsStartingWith(['composer', 'require']))
        ->toBe([['composer', 'require', '--no-interaction', '--no-progress', 'getlaraplate/laraai:@dev', 'getlaraplate/laracore:@dev']])
        ->and($this->sandbox->callsStartingWith(['artisan']))
        ->toBe([['artisan', 'laraplate:install', '--no-interaction', '--modules=ai,cms,crm,erp,mes,sao,shop', '--migrate', '--patch-user']]);
});

it('installs on a copy of the existing database and leaves the original alone', function (): void {
    $original = $this->sandbox->directory . '/host.sqlite';
    file_put_contents($original, 'host database');

    [$code, $output] = $this->sandbox->run(['--existing-db=' . $original], ['DB_CONNECTION' => 'sqlite']);

    expect($code)->toBe(0, $output)
        ->and(file_get_contents($this->sandbox->application() . '/database/database.sqlite'))->toBe('host database')
        ->and(file_get_contents($original))->toBe('host database')
        ->and($this->sandbox->callsStartingWith(['artisan']))->toHaveCount(1);
});

it('refuses an existing database the environment would not use', function (array $env, string $reason): void {
    $original = $this->sandbox->directory . '/host.sqlite';
    file_put_contents($original, 'host database');

    [$code, $output] = $this->sandbox->run(['--existing-db=' . $original], $env);

    expect($code)->toBe(2)
        ->and($output)->toContain($reason)
        ->and($this->sandbox->calls())->toBe([]);
})->with([
    'another engine' => [['DB_CONNECTION' => 'pgsql'], 'use DB_CONNECTION=sqlite'],
    'a database file named' => [['DB_DATABASE' => '/tmp/other.sqlite'], 'unset DB_DATABASE and DB_URL'],
    'a database url' => [['DB_URL' => 'sqlite:///tmp/other.sqlite'], 'unset DB_DATABASE and DB_URL'],
]);

it('refuses a missing existing database and unknown arguments', function (array $arguments, string $reason): void {
    [$code, $output] = $this->sandbox->run($arguments);

    expect($code)->toBe(2)
        ->and($output)->toContain($reason)
        ->and($this->sandbox->calls())->toBe([]);
})->with([
    'no such file' => [['--existing-db=/nowhere/host.sqlite'], 'No database at /nowhere/host.sqlite.'],
    'an empty path' => [['--existing-db='], 'Usage:'],
    'an unknown flag' => [['--clean'], 'Usage:'],
]);

it('requires the Oracle driver of the host and declares the oracle connection in the application', function (): void {
    [$code, $output] = $this->sandbox->run([], ['DB_CONNECTION' => 'oracle']);

    expect($code)->toBe(0, $output)
        ->and($this->sandbox->callsStartingWith(['composer', 'require'])[0])
        ->toContain('yajra/laravel-oci8:' . json_decode((string) file_get_contents(base_path('composer.json')), true)['require']['yajra/laravel-oci8'])
        ->and(array_keys((require $this->sandbox->application() . '/config/database.php')['connections']))->toContain('oracle', 'sqlite');
});

it('adds the Db2 fork of the host and declares the db2_luw connection in the application', function (): void {
    [$code, $output] = $this->sandbox->run([], ['DB_CONNECTION' => 'db2_luw']);

    expect($code)->toBe(0, $output);

    $repository = $this->sandbox->callsStartingWith(['composer', 'config', 'repositories.laravel-db2']);

    expect($repository)->toHaveCount(1)
        ->and(json_decode($repository[0][3], true, 512, JSON_THROW_ON_ERROR))->toBe(['type' => 'vcs', 'url' => 'https://github.com/swolley/laravel-db2.git', 'no-api' => true])
        ->and($this->sandbox->callsStartingWith(['composer', 'require'])[0])->toContain('easi-power/laravel-db2:dev-laraplate')
        ->and(array_keys((require $this->sandbox->application() . '/config/database.php')['connections']))->toContain('db2_luw');
});

it('leaves the drivers and the connections alone on the engines the framework declares', function (): void {
    $stock = (string) file_get_contents(base_path('vendor/laravel/framework/config/database.php'));

    [$code, $output] = $this->sandbox->run([], ['DB_CONNECTION' => 'pgsql']);

    expect($code)->toBe(0, $output)
        ->and(file_get_contents($this->sandbox->application() . '/config/database.php'))->toBe($stock)
        ->and(implode(' ', $this->sandbox->callsStartingWith(['composer', 'require'])[0]))->not->toContain('oci8')
        ->and($this->sandbox->callsStartingWith(['composer', 'config', 'repositories.laravel-db2']))->toBe([]);
});
