<?php

declare(strict_types=1);

use const FreshApp\MODULES;

use function FreshApp\database_snapshot;
use function FreshApp\declare_connection;
use function FreshApp\expected_modules_on;
use function FreshApp\fixture_problems;
use function FreshApp\module_root;
use function FreshApp\path_repository;
use function FreshApp\read_snapshot;
use function FreshApp\snapshot_differences;
use function FreshApp\write_snapshot;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\File;

/*
 * The functions scripts/fresh-app/build.sh and checks.php share. The checks prove a fresh application against
 * these values, so they must hold on their own: the module roots are literals, the path repository survives any
 * directory name, and the existing-database comparison names every change.
 */

require_once dirname(__DIR__, 2) . '/scripts/fresh-app/support.php';

/**
 * A SQLite database with the tables the snapshot reads, filled with the given rows.
 *
 * @param  list<array{0: string, 1: int}>  $migrations  name and batch, in the order they ran
 * @param  array<string, array{0: bool, 1: string|null}>  $modules  is_active and url, by name
 * @param  array<int, string|null>  $usernames  by id
 */
function fresh_app_support_database(array $migrations, array $modules, array $usernames, ?Closure $users = null): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $schema = $connection->getSchemaBuilder();

    $schema->create('migrations', static function (Blueprint $table): void {
        $table->increments('id');
        $table->string('migration');
        $table->integer('batch');
    });
    $schema->create('core_modules', static function (Blueprint $table): void {
        $table->id();
        $table->string('name')->unique();
        $table->boolean('is_active');
        $table->string('url')->nullable();
        $table->timestamps();
    });
    $schema->create('users', $users ?? static function (Blueprint $table): void {
        $table->id();
        $table->string('username')->nullable()->unique();
    });

    foreach ($migrations as [$migration, $batch]) {
        $connection->table('migrations')->insert(['migration' => $migration, 'batch' => $batch]);
    }

    foreach ($modules as $name => [$active, $url]) {
        $connection->table('core_modules')->insert(['name' => $name, 'is_active' => $active, 'url' => $url, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    foreach ($usernames as $id => $username) {
        $connection->table('users')->insert(['id' => $id, 'username' => $username]);
    }

    return $connection;
}

/**
 * The modules rows of a live database: the eight Laraplate modules, one with a url, two off, and one of the
 * application's own.
 *
 * @return array<string, array{0: bool, 1: string|null}>
 */
function fresh_app_support_live_modules(): array
{
    return [
        'Core' => [true, null], 'AI' => [true, null], 'CMS' => [true, 'https://cms.test'], 'CRM' => [true, null],
        'ERP' => [true, null], 'MES' => [true, null], 'SAO' => [false, null], 'Shop' => [false, null],
        'Acme' => [true, 'https://acme.test'],
    ];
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

it('reads the migrations, every column of the modules rows, the usernames and the schema of a database', function (): void {
    $snapshot = database_snapshot(fresh_app_support_database([['0001_users', 1], ['0002_modules', 2]], ['Core' => [true, null], 'Shop' => [false, 'https://shop.test']], [1 => 'ada', 3 => null]));

    expect($snapshot['migrations'])->toBe([
        ['id' => '1', 'migration' => '0001_users', 'batch' => '1'],
        ['id' => '2', 'migration' => '0002_modules', 'batch' => '2'],
    ])
        ->and($snapshot['modules'])->toBe([
            ['created_at' => '2026-01-01 00:00:00', 'id' => '1', 'is_active' => '1', 'name' => 'Core', 'updated_at' => '2026-01-01 00:00:00', 'url' => null],
            ['created_at' => '2026-01-01 00:00:00', 'id' => '2', 'is_active' => '0', 'name' => 'Shop', 'updated_at' => '2026-01-01 00:00:00', 'url' => 'https://shop.test'],
        ])
        ->and($snapshot['usernames'])->toBe([['id' => '1', 'username' => 'ada'], ['id' => '3', 'username' => null]])
        ->and(array_keys($snapshot['schema']))->toBe(['users', 'core_modules'])
        ->and(array_column($snapshot['schema']['users']['columns'], 'name'))->toBe(['id', 'username'])
        ->and(array_column($snapshot['schema']['core_modules']['indexes'], 'name'))->toContain('core_modules_name_unique')
        ->and(array_keys($snapshot['schema']['users']['columns'][0]))->each->toBeIn(['name', 'type_name', 'type', 'nullable', 'default', 'auto_increment', 'generation']);
});

it('finds no difference between a snapshot and the same snapshot read back from its file', function (): void {
    $snapshot = database_snapshot(fresh_app_support_database([['0001_users', 1]], fresh_app_support_live_modules(), [1 => 'ada']));
    $file = tempnam(sys_get_temp_dir(), 'fresh-app-snapshot-');

    write_snapshot($file, $snapshot);
    $read = read_snapshot($file);
    unlink($file);

    expect(snapshot_differences($snapshot, $snapshot))->toBe([])
        ->and(snapshot_differences($read, $snapshot))->toBe([])
        ->and($read)->toBe($snapshot);
});

it('names every change an install made to an existing database', function (): void {
    $before = database_snapshot(fresh_app_support_database(
        [['0001_users', 1], ['0002_gone', 1], ['0003_rerun', 2]],
        ['Core' => [true, null], 'SAO' => [false, null], 'Shop' => [false, null], 'CRM' => [true, 'https://crm.test'], 'Old' => [true, null]],
        [1 => 'ada', 2 => 'grace', 4 => 'linus'],
    ));
    $after = database_snapshot(fresh_app_support_database(
        [['0001_users', 1], ['0003_rerun', 3], ['0004_new', 3]],
        ['Core' => [true, null], 'SAO' => [true, null], 'Shop' => [true, null], 'CRM' => [true, null], 'MES' => [true, null]],
        [1 => 'ada', 2 => 'grace-2', 5 => 'new'],
        static function (Blueprint $table): void {
            $table->id();
            $table->string('username');
        },
    ));

    // SAO was asked for, so it may go from off to on, and its row with it; Shop was not.
    $differences = snapshot_differences($before, $after, ['SAO']);

    expect(array_slice($differences, 0, 10))->toBe([
        'The migrations table gained 0003_rerun (id 2, batch 3).',
        'The migrations table gained 0004_new (id 3, batch 3).',
        'The migrations table lost 0002_gone (id 2, batch 1).',
        'The migrations table lost 0003_rerun (id 3, batch 2).',
        'The column url of the modules row CRM changed from \'https://crm.test\' to NULL.',
        'The modules row Old is gone.',
        'The column is_active of the modules row Shop changed from \'0\' to \'1\'.',
        'The modules row MES is new.',
        'The user 2 had the username \'grace\' and now has \'grace-2\'.',
        'The user 4 is gone.',
    ])
        ->and($differences[10])->toBe('The user 5 is new.')
        ->and($differences[11])->toStartWith("The columns of the table users changed.\n  before: ")
        ->and($differences[12])->toStartWith("The indexes of the table users changed.\n  before: ")
        ->and($differences)->toHaveCount(13);
});

it('lets no row change when no module was asked for', function (): void {
    $before = database_snapshot(fresh_app_support_database([['0001_users', 1]], ['SAO' => [false, null]], [1 => 'ada']));
    $after = database_snapshot(fresh_app_support_database([['0001_users', 1]], ['SAO' => [true, null]], [1 => 'ada']));

    expect(snapshot_differences($before, $after))->toBe(['The column is_active of the modules row SAO changed from \'0\' to \'1\'.'])
        ->and(snapshot_differences($after, $before, ['SAO']))->toBe(['The column is_active of the modules row SAO changed from \'1\' to \'0\'.']);
});

it('refuses a database an install could have written from scratch as a test of an existing one', function (): void {
    $uniform = array_fill_keys(MODULES, [true, null]);

    expect(fixture_problems(database_snapshot(fresh_app_support_database([], $uniform, []))))->toBe([
        'No migration ran on the database.',
        'Every modules row is a Laraplate module: add one the install does not own.',
        'No Laraplate modules row has a url.',
        'No Laraplate module is off.',
        'The users table should hold users that all have a username.',
    ])
        ->and(fixture_problems(database_snapshot(fresh_app_support_database([['0001_users', 1]], fresh_app_support_live_modules(), [1 => 'ada', 2 => null]))))
        ->toBe(['The users table should hold users that all have a username.'])
        ->and(fixture_problems(database_snapshot(fresh_app_support_database([['0001_users', 1]], fresh_app_support_live_modules(), [1 => 'ada']))))
        ->toBe([]);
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

it('needs a chosen module that is off and an off module that is not chosen, when it knows what was chosen', function (array $chosen, array $problems): void {
    $snapshot = database_snapshot(fresh_app_support_database([['0001_users', 1]], fresh_app_support_live_modules(), [1 => 'ada']));

    expect(fixture_problems($snapshot, $chosen))->toBe($problems);
})->with([
    'SAO turned on, Shop left off' => [['CMS', 'SAO'], []],
    'both turned on' => [['CMS', 'SAO', 'Shop'], ['Every Laraplate module that is off is chosen: none has to stay off.']],
    'none turned on' => [['CMS'], ['No chosen module is off: the install turns none on.']],
]);

it('expects Core and the chosen modules on, and on an existing database those it had on', function (): void {
    $before = database_snapshot(fresh_app_support_database([['0001_users', 1]], fresh_app_support_live_modules(), [1 => 'ada']));

    expect(expected_modules_on(['CMS']))->toBe(['Core', 'CMS'])
        ->and(expected_modules_on(array_values(array_diff(MODULES, ['Core']))))->toBe(MODULES)
        ->and(expected_modules_on(['CMS', 'SAO'], $before))->toBe(['Core', 'AI', 'CMS', 'CRM', 'ERP', 'MES', 'SAO']);
});
