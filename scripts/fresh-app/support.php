<?php

declare(strict_types=1);

/**
 * fresh-app support: the functions build.sh and checks.php share, kept apart so that the host tests can call them.
 *
 * Nothing here boots an application. Requiring the file only declares the functions.
 */

namespace FreshApp;

use Illuminate\Database\Connection;
use JsonException;
use Laraplate\Core\Install\PhpArraySource;
use RuntimeException;

/**
 * The eight Laraplate modules, by the name each `module.json` gives.
 */
const MODULES = ['Core', 'AI', 'CMS', 'CRM', 'ERP', 'MES', 'SAO', 'Shop'];

/**
 * The modules table Core creates.
 */
const MODULES_TABLE = 'core_modules';

/**
 * The root namespace of a module, with a trailing backslash.
 *
 * Written here rather than asked from Core's namespace resolver, so that the checks do not take the value they
 * test from the code under test.
 */
function module_root(string $module): string
{
    return 'Laraplate\\' . $module . '\\';
}

/**
 * The Composer path repository that copies a module directory into `vendor/`, as JSON.
 *
 * @throws JsonException
 */
function path_repository(string $url): string
{
    return json_encode(['type' => 'path', 'url' => $url, 'options' => ['symlink' => false]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/**
 * The tables whose schema an install on an existing database must leave as it was.
 */
const SNAPSHOT_TABLES = ['users', MODULES_TABLE];

/**
 * The keys of the schema builder's columns, indexes and foreign keys a snapshot compares.
 */
const SCHEMA_KEYS = [
    'columns' => ['name', 'type_name', 'type', 'nullable', 'default', 'auto_increment', 'generation'],
    'indexes' => ['name', 'columns', 'type', 'unique', 'primary'],
    'foreign_keys' => ['name', 'columns', 'foreign_schema', 'foreign_table', 'foreign_columns', 'on_update', 'on_delete'],
];

/**
 * What an install on an existing database must leave as it was: the rows of `migrations` (id, name and batch), every
 * row of the modules table with all its columns, the username of every user, and the schema of the users and
 * modules tables. Every cell is a string or null, so that a snapshot written as JSON reads back the same and two
 * snapshots compare whatever types the driver returns.
 *
 * @return array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array{columns: list<array<string, mixed>>, indexes: list<array<string, mixed>>, foreign_keys: list<array<string, mixed>>}>}
 */
function database_snapshot(Connection $connection): array
{
    $migrations = [];

    foreach ($connection->table('migrations')->orderBy('id')->get(['id', 'migration', 'batch']) as $row) {
        $migrations[] = ['id' => (string) cell($row->id), 'migration' => (string) cell($row->migration), 'batch' => (string) cell($row->batch)];
    }

    $modules = [];

    foreach ($connection->table(MODULES_TABLE)->orderBy('name')->get() as $row) {
        $cells = array_map(cell(...), get_object_vars($row));
        ksort($cells);
        $modules[] = $cells;
    }

    $usernames = [];

    foreach ($connection->table('users')->orderBy('id')->get(['id', 'username']) as $row) {
        $usernames[] = ['id' => (string) cell($row->id), 'username' => cell($row->username)];
    }

    $schema = [];
    $builder = $connection->getSchemaBuilder();

    foreach (SNAPSHOT_TABLES as $table) {
        $schema[$table] = [
            'columns' => plain($builder->getColumns($table), SCHEMA_KEYS['columns']),
            'indexes' => plain(sorted_by_name($builder->getIndexes($table)), SCHEMA_KEYS['indexes']),
            'foreign_keys' => plain(sorted_by_name($builder->getForeignKeys($table)), SCHEMA_KEYS['foreign_keys']),
        ];
    }

    return ['migrations' => $migrations, 'modules' => $modules, 'usernames' => $usernames, 'schema' => $schema];
}

/**
 * A database cell as a string: true and false become "1" and "0", null stays null.
 */
function cell(mixed $value): ?string
{
    return match (true) {
        $value === null => null,
        is_bool($value) => $value ? '1' : '0',
        is_scalar($value) => (string) $value,
        default => throw new RuntimeException(sprintf('A database cell of type %s cannot be compared.', get_debug_type($value))),
    };
}

/**
 * The schema rows the builder gives, cut to `$keys` and passed through JSON and back, as a snapshot file holds them.
 *
 * The host and the application can run different releases of Laravel 13, so only the keys every release reports
 * are compared.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  list<string>  $keys
 *
 * @throws JsonException
 *
 * @return list<array<string, mixed>>
 */
function plain(array $rows, array $keys): array
{
    $cut = array_map(static fn (array $row): array => array_intersect_key($row, array_flip($keys)), $rows);

    /** @var list<array<string, mixed>> */
    return json_decode(json_encode($cut, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Indexes and foreign keys in the order of their names, which the schema builder does not promise.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return list<array<string, mixed>>
 */
function sorted_by_name(array $rows): array
{
    usort($rows, static fn (array $first, array $second): int => strcmp((string) cell($first['name'] ?? null), (string) cell($second['name'] ?? null)));

    return $rows;
}

/**
 * The Laraplate modules that must be on after an install asked for `$chosen`: Core, the chosen ones and, on an
 * existing database, those `$before` had on. The others must stay off. In the order of MODULES.
 *
 * @param  list<string>  $chosen
 * @param  array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>}|null  $before
 * @return list<string>
 */
function expected_modules_on(array $chosen, ?array $before = null): array
{
    $wasOn = $before === null ? [] : array_column(array_filter($before['modules'], static fn (array $row): bool => ($row['is_active'] ?? null) === '1'), 'name');

    return array_values(array_filter(MODULES, static fn (string $module): bool => $module === 'Core' || in_array($module, $chosen, true) || in_array($module, $wasOn, true)));
}

/**
 * What makes a snapshot a fair test of an install on a live database, one sentence per thing it lacks. A database
 * that only an install could have written proves nothing: it holds rows the install does not own, a Laraplate row
 * with a url, a Laraplate module switched off, and users that all have a username. Given `$chosen`, the modules the
 * install is asked for, it also needs a chosen module that is off, which the install turns on, and a Laraplate
 * module that is off and not chosen, which must stay off.
 *
 * @param  array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>}  $snapshot
 * @param  list<string>|null  $chosen
 * @return list<string>
 */
function fixture_problems(array $snapshot, ?array $chosen = null): array
{
    $problems = [];
    $laraplate = array_filter($snapshot['modules'], static fn (array $row): bool => in_array($row['name'] ?? null, MODULES, true));

    if ($snapshot['migrations'] === []) {
        $problems[] = 'No migration ran on the database.';
    }

    if (count($laraplate) === count($snapshot['modules'])) {
        $problems[] = 'Every modules row is a Laraplate module: add one the install does not own.';
    }

    if (array_filter($laraplate, static fn (array $row): bool => ($row['url'] ?? null) !== null) === []) {
        $problems[] = 'No Laraplate modules row has a url.';
    }

    if (array_filter($laraplate, static fn (array $row): bool => ($row['is_active'] ?? null) === '0') === []) {
        $problems[] = 'No Laraplate module is off.';
    }

    if ($snapshot['usernames'] === [] || array_filter($snapshot['usernames'], static fn (array $user): bool => $user['username'] === null) !== []) {
        $problems[] = 'The users table should hold users that all have a username.';
    }

    if ($chosen !== null) {
        $off = array_column(array_filter($laraplate, static fn (array $row): bool => ($row['is_active'] ?? null) === '0'), 'name');

        if (array_intersect($off, $chosen) === []) {
            $problems[] = 'No chosen module is off: the install turns none on.';
        }

        if (array_diff($off, $chosen) === []) {
            $problems[] = 'Every Laraplate module that is off is chosen: none has to stay off.';
        }
    }

    return $problems;
}

/**
 * Every way the second snapshot differs from the first, one sentence each, in a stable order.
 *
 * The one change allowed is a module of `$chosen`, the modules the install was asked for, going from off to on: its
 * row may then change in any column.
 *
 * @param  array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>}  $before
 * @param  array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>}  $after
 * @param  list<string>  $chosen
 * @return list<string>
 */
function snapshot_differences(array $before, array $after, array $chosen = []): array
{
    $differences = [];
    $migration = static fn (array $row): string => sprintf('%s (id %s, batch %s)', $row['migration'], $row['id'], $row['batch']);
    $ranBefore = array_map($migration, $before['migrations']);
    $ranAfter = array_map($migration, $after['migrations']);

    foreach (array_values(array_diff($ranAfter, $ranBefore)) as $row) {
        $differences[] = sprintf('The migrations table gained %s.', $row);
    }

    foreach (array_values(array_diff($ranBefore, $ranAfter)) as $row) {
        $differences[] = sprintf('The migrations table lost %s.', $row);
    }

    $modulesBefore = array_column($before['modules'], null, 'name');
    $modulesAfter = array_column($after['modules'], null, 'name');
    $chosenNames = array_map(mb_strtolower(...), $chosen);

    foreach ($modulesBefore as $name => $row) {
        if (! array_key_exists($name, $modulesAfter)) {
            $differences[] = sprintf('The modules row %s is gone.', $name);

            continue;
        }

        $now = $modulesAfter[$name];
        $turnedOn = in_array(mb_strtolower((string) $name), $chosenNames, true) && ($row['is_active'] ?? null) === '0' && ($now['is_active'] ?? null) === '1';

        if ($turnedOn) {
            continue;
        }

        foreach (array_keys($row + $now) as $column) {
            if (($row[$column] ?? null) !== ($now[$column] ?? null)) {
                $differences[] = sprintf('The column %s of the modules row %s changed from %s to %s.', $column, $name, var_export($row[$column] ?? null, true), var_export($now[$column] ?? null, true));
            }
        }
    }

    foreach (array_keys(array_diff_key($modulesAfter, $modulesBefore)) as $name) {
        $differences[] = sprintf('The modules row %s is new.', $name);
    }

    $usernamesBefore = array_column($before['usernames'], 'username', 'id');
    $usernamesAfter = array_column($after['usernames'], 'username', 'id');

    foreach ($usernamesBefore as $id => $username) {
        if (! array_key_exists($id, $usernamesAfter)) {
            $differences[] = sprintf('The user %s is gone.', $id);
        } elseif ($usernamesAfter[$id] !== $username) {
            $differences[] = sprintf('The user %s had the username %s and now has %s.', $id, var_export($username, true), var_export($usernamesAfter[$id], true));
        }
    }

    foreach (array_keys(array_diff_key($usernamesAfter, $usernamesBefore)) as $id) {
        $differences[] = sprintf('The user %s is new.', $id);
    }

    foreach ($before['schema'] as $table => $parts) {
        foreach ($parts as $part => $rows) {
            $now = $after['schema'][$table][$part] ?? null;

            if ($now !== $rows) {
                $differences[] = sprintf("The %s of the table %s changed.\n  before: %s\n  after:  %s", str_replace('_', ' ', $part), $table, json_encode($rows, JSON_UNESCAPED_SLASHES), json_encode($now, JSON_UNESCAPED_SLASHES));
            }
        }
    }

    return $differences;
}

/**
 * Write a snapshot to a file as JSON.
 *
 * @param  array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>}  $snapshot
 *
 * @throws JsonException
 */
function write_snapshot(string $file, array $snapshot): void
{
    if (file_put_contents($file, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") === false) {
        throw new RuntimeException(sprintf('Cannot write the snapshot %s.', $file));
    }
}

/**
 * Read a snapshot write_snapshot() wrote.
 *
 *
 * @throws JsonException
 *
 * @return array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>}
 */
function read_snapshot(string $file): array
{
    $snapshot = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($snapshot) || array_diff(['migrations', 'modules', 'usernames', 'schema'], array_keys($snapshot)) !== []) {
        throw new RuntimeException(sprintf('%s is not a snapshot of a database.', $file));
    }

    /** @var array{migrations: list<array{id: string, migration: string, batch: string}>, modules: list<array<string, string|null>>, usernames: list<array{id: string, username: string|null}>, schema: array<string, array<string, list<array<string, mixed>>>>} $snapshot */
    return $snapshot;
}

/**
 * Declare a connection of Core's `config/database.php` in the application's own file, as the install's notice asks
 * when the application uses it by default: the entry is copied, with its classes fully qualified, at the start of
 * the `connections` array. Returns false when the application already declares the connection.
 *
 * Needs `Laraplate\Core\Install\PhpArraySource`, so the caller loads an autoloader that has Core.
 *
 * @throws RuntimeException when either file has no such `connections` array, or Core does not define the connection
 */
function declare_connection(string $applicationConfig, string $coreConfig, string $name): bool
{
    $application = new PhpArraySource((string) file_get_contents($applicationConfig));

    if ($application->itemRange(['connections', $name]) !== null) {
        return false;
    }

    $entry = new PhpArraySource((string) file_get_contents($coreConfig))->qualifiedItemText(['connections', $name]);
    $connections = $application->itemRange(['connections']);

    if ($entry === null || $connections === null) {
        throw new RuntimeException(sprintf('Cannot copy the connection "%s" from %s into the "connections" array of %s.', $name, $coreConfig, $applicationConfig));
    }

    $open = mb_strpos($application->code, '[', $connections[0], '8bit');

    if ($open === false || $open >= $connections[1]) {
        throw new RuntimeException(sprintf('The "connections" item of %s is not an array.', $applicationConfig));
    }

    // The offsets PhpArraySource gives are in bytes.
    $patched = mb_substr($application->code, 0, $open + 1, '8bit') . "\n        " . $entry . ",\n" . mb_substr($application->code, $open + 1, null, '8bit');
    file_put_contents($applicationConfig, $patched);

    return true;
}
