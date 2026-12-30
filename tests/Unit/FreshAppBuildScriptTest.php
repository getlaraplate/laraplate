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

it('adds a vcs repository without the GitHub API per module and requires the released majors with --from=vcs', function (): void {
    $this->sandbox->addModule('Shop', 'getlaraplate/larashop', 'v0.3.0');

    [$code, $output] = $this->sandbox->run(['--from=vcs']);

    expect($code)->toBe(0, $output)
        ->and(array_values(array_filter($this->sandbox->callsStartingWith(['composer', 'config']), static fn (array $call): bool => str_starts_with($call[2], 'repositories.'))))->toBe([
            ['composer', 'config', 'repositories.laraai', '{"type":"vcs","url":"https://github.com/getlaraplate/laraai","no-api":true}'],
            ['composer', 'config', 'repositories.laracore', '{"type":"vcs","url":"https://github.com/getlaraplate/laracore","no-api":true}'],
            ['composer', 'config', 'repositories.larashop', '{"type":"vcs","url":"https://github.com/getlaraplate/larashop","no-api":true}'],
        ])
        ->and($this->sandbox->callsStartingWith(['composer', 'require']))
        ->toBe([['composer', 'require', '--no-interaction', '--no-progress', 'getlaraplate/laraai:^5', 'getlaraplate/laracore:^3', 'getlaraplate/larashop:^0.3']])
        ->and($output)->not->toContain('"type":"path"');
});

it('stops --from=vcs at a module that has no released version', function (): void {
    $this->sandbox->addModule('Shop', 'getlaraplate/larashop', null);

    [$code, $output] = $this->sandbox->run(['--from=vcs']);

    expect($code)->not->toBe(0)
        ->and($output)->toContain('getlaraplate/larashop')
        ->and($this->sandbox->callsStartingWith(['composer', 'require']))->toBe([]);
});

it('asks the install for the modules given, requires every module all the same, and leaves the database alone', function (): void {
    $database = $this->sandbox->directory . '/host.sqlite';
    file_put_contents($database, 'host database');

    [$code, $output] = $this->sandbox->run(['--modules=cms,sao'], ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database]);

    expect($code)->toBe(0, $output)
        ->and($this->sandbox->callsStartingWith(['artisan']))
        ->toBe([['artisan', 'laraplate:install', '--no-interaction', '--modules=cms,sao', '--migrate', '--patch-user']])
        ->and($this->sandbox->callsStartingWith(['composer', 'require'])[0])->toContain('getlaraplate/laraai:@dev', 'getlaraplate/laracore:@dev')
        ->and(file_get_contents($database))->toBe('host database');
});

it('refuses a malformed module list and unknown arguments', function (array $arguments): void {
    [$code, $output] = $this->sandbox->run($arguments);

    expect($code)->toBe(2)
        ->and($output)->toContain('Usage:')
        ->and($this->sandbox->calls())->toBe([]);
})->with([
    'an empty list' => [['--modules=']],
    'upper case' => [['--modules=CMS']],
    'a trailing comma' => [['--modules=cms,']],
    'the old existing-db flag' => [['--existing-db=/tmp/host.sqlite']],
    'an unknown flag' => [['--clean']],
    'an unknown source' => [['--from=svn']],
    'an empty source' => [['--from=']],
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
