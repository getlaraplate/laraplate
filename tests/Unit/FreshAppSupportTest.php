<?php

declare(strict_types=1);

use function FreshApp\database_snapshot;
use function FreshApp\declare_connection;
use function FreshApp\module_root;
use function FreshApp\path_repository;
use function FreshApp\snapshot_differences;

use Illuminate\Support\Facades\File;

/*
 * The functions scripts/fresh-app/build.sh and checks.php share. The checks prove a fresh application against
 * these values, so they must hold on their own: the module roots are literals, the path repository survives any
 * directory name, and the existing-database comparison names every change.
 */

require_once dirname(__DIR__, 2) . '/scripts/fresh-app/support.php';

/**
 * A database with the three tables the snapshot reads, filled with the given rows.
 *
 * @param  list<string>  $migrations
 * @param  array<string, array{0: bool, 1: string|null}>  $modules
 * @param  array<int, string|null>  $usernames
 */
function fresh_app_support_database(array $migrations, array $modules, array $usernames): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE migrations (id INTEGER PRIMARY KEY AUTOINCREMENT, migration TEXT NOT NULL, batch INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE core_modules (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, is_active INTEGER NOT NULL, url TEXT NULL)');
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT NULL)');

    foreach ($migrations as $migration) {
        $pdo->prepare('INSERT INTO migrations (migration, batch) VALUES (?, 1)')->execute([$migration]);
    }

    foreach ($modules as $name => [$active, $url]) {
        $pdo->prepare('INSERT INTO core_modules (name, is_active, url) VALUES (?, ?, ?)')->execute([$name, (int) $active, $url]);
    }

    foreach ($usernames as $id => $username) {
        $pdo->prepare('INSERT INTO users (id, username) VALUES (?, ?)')->execute([$id, $username]);
    }

    return $pdo;
}

it('writes each module root as a literal under the Laraplate vendor namespace', function (string $module, string $root): void {
    expect(module_root($module))->toBe($root);
})->with([
    ['Core', 'Laraplate\\Core\\'],
    ['AI', 'Laraplate\\AI\\'],
    ['Shop', 'Laraplate\\Shop\\'],
]);

it('keeps the checks off the namespace resolver they test', function (): void {
    $checks = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/fresh-app/checks.php');

    expect($checks)->not->toContain('IModuleNamespaceResolver')
        ->and($checks)->toContain('module_root(');
});

it('builds a path repository that decodes to the directory whatever its name holds', function (string $directory): void {
    expect(json_decode(path_repository($directory), true, 512, JSON_THROW_ON_ERROR))
        ->toBe(['type' => 'path', 'url' => $directory, 'options' => ['symlink' => false]]);
})->with([
    'plain' => ['/home/ci/laraplate/Modules/Core'],
    'a space' => ['/home/ci/my laraplate/Modules/Core'],
    'a double quote' => ['/tmp/a"b/Modules/Core'],
    'a backslash' => ['/tmp/a\\b/Modules/Core'],
]);

it('reads the migrations, the modules rows and the usernames of a database', function (): void {
    $pdo = fresh_app_support_database(['0001_users', '0002_modules'], ['Core' => [true, null], 'Shop' => [false, 'https://shop.test']], [1 => 'ada', 3 => null]);

    expect(database_snapshot($pdo))->toBe([
        'migrations' => ['0001_users', '0002_modules'],
        'modules' => ['Core' => ['is_active' => true, 'url' => null], 'Shop' => ['is_active' => false, 'url' => 'https://shop.test']],
        'usernames' => [1 => 'ada', 3 => null],
    ]);
});

it('finds no difference between two equal snapshots', function (): void {
    $snapshot = database_snapshot(fresh_app_support_database(['0001_users'], ['Core' => [true, null]], [1 => 'ada']));

    expect(snapshot_differences($snapshot, $snapshot))->toBe([]);
});

it('names every change an install made to an existing database', function (): void {
    $before = database_snapshot(fresh_app_support_database(
        ['0001_users', '0002_gone'],
        ['Core' => [true, null], 'Shop' => [false, null], 'CRM' => [true, 'https://crm.test'], 'Old' => [true, null]],
        [1 => 'ada', 2 => 'grace', 4 => 'linus'],
    ));
    $after = database_snapshot(fresh_app_support_database(
        ['0001_users', '0003_new'],
        ['Core' => [true, null], 'Shop' => [true, null], 'CRM' => [true, null], 'MES' => [true, null]],
        [1 => 'ada', 2 => 'grace-2', 5 => 'new'],
    ));

    expect(snapshot_differences($before, $after))->toBe([
        'The migration 0003_new ran on the existing database.',
        'The migration 0002_gone is no longer recorded as run.',
        'The url of the module CRM changed from \'https://crm.test\' to NULL.',
        'The modules row Old is gone.',
        'The module Shop was off and is now on.',
        'The modules row MES is new.',
        'The user 2 had the username \'grace\' and now has \'grace-2\'.',
        'The user 4 is gone.',
        'The user 5 is new.',
    ]);
});

it('copies a connection of Core into the application config once', function (): void {
    $directory = sys_get_temp_dir() . '/fresh-app-support-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $config = $directory . '/database.php';
    copy(base_path('vendor/laravel/framework/config/database.php'), $config);
    $core = base_path('Modules/Core/config/database.php');

    try {
        expect(declare_connection($config, $core, 'oracle'))->toBeTrue();

        $declared = require $config;

        expect(array_key_first($declared['connections']))->toBe('oracle')
            ->and($declared['connections']['oracle'])->toBe((require $core)['connections']['oracle'])
            ->and(array_keys($declared['connections']))->toContain('sqlite', 'mysql', 'pgsql', 'sqlsrv');

        $once = (string) file_get_contents($config);

        expect(declare_connection($config, $core, 'oracle'))->toBeFalse()
            ->and(file_get_contents($config))->toBe($once);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('copies an entry that uses an imported class with the class qualified, after multibyte text', function (): void {
    $directory = sys_get_temp_dir() . '/fresh-app-support-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $config = $directory . '/database.php';
    $core = $directory . '/core-database.php';
    // The comment holds multibyte characters before the array, where byte and character offsets part.
    file_put_contents($config, "<?php\n\n// Connessioni è più così.\nreturn [\n    'connections' => [\n        'sqlite' => ['driver' => 'sqlite'],\n    ],\n];\n");
    file_put_contents($core, "<?php\n\nuse Illuminate\\Support\\Str;\n\nreturn [\n    'connections' => [\n        'db2_luw' => ['driver' => 'db2_expressc_odbc', 'prefix' => Str::lower('X')],\n    ],\n];\n");

    try {
        expect(declare_connection($config, $core, 'db2_luw'))->toBeTrue()
            ->and((string) file_get_contents($config))->toContain("'db2_luw' => ['driver' => 'db2_expressc_odbc', 'prefix' => \\Illuminate\\Support\\Str::lower('X')],")
            ->and((require $config)['connections'])->toBe(['db2_luw' => ['driver' => 'db2_expressc_odbc', 'prefix' => 'x'], 'sqlite' => ['driver' => 'sqlite']]);
    } finally {
        File::deleteDirectory($directory);
    }
});

it('refuses a connection Core does not define', function (): void {
    $directory = sys_get_temp_dir() . '/fresh-app-support-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory);
    $config = $directory . '/database.php';
    copy(base_path('vendor/laravel/framework/config/database.php'), $config);

    try {
        declare_connection($config, base_path('Modules/Core/config/database.php'), 'nowhere');
    } finally {
        File::deleteDirectory($directory);
    }
})->throws(RuntimeException::class, 'Cannot copy the connection "nowhere"');
