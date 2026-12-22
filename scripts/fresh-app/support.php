<?php

declare(strict_types=1);

/**
 * fresh-app support: the functions build.sh and checks.php share, kept apart so that the host tests can call them.
 *
 * Nothing here boots an application. Requiring the file only declares the functions.
 */

namespace FreshApp;

use JsonException;
use Laraplate\Core\Install\PhpArraySource;
use PDO;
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
 * What an install on an existing database must leave as it was: the migrations that ran, in order, the rows of the
 * modules table, and the username of every user, by id.
 *
 * @return array{migrations: list<string>, modules: array<string, array{is_active: bool, url: string|null}>, usernames: array<int, string|null>}
 */
function database_snapshot(PDO $pdo): array
{
    $migrations = [];

    foreach ($pdo->query('SELECT migration FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $migration) {
        $migrations[] = (string) $migration;
    }

    $modules = [];

    foreach ($pdo->query('SELECT name, is_active, url FROM ' . MODULES_TABLE . ' ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $modules[(string) $row['name']] = ['is_active' => (bool) $row['is_active'], 'url' => $row['url'] === null ? null : (string) $row['url']];
    }

    $usernames = [];

    foreach ($pdo->query('SELECT id, username FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $usernames[(int) $row['id']] = $row['username'] === null ? null : (string) $row['username'];
    }

    return ['migrations' => $migrations, 'modules' => $modules, 'usernames' => $usernames];
}

/**
 * Every way the second snapshot differs from the first, one sentence each, in a stable order.
 *
 * @param  array{migrations: list<string>, modules: array<string, array{is_active: bool, url: string|null}>, usernames: array<int, string|null>}  $before
 * @param  array{migrations: list<string>, modules: array<string, array{is_active: bool, url: string|null}>, usernames: array<int, string|null>}  $after
 * @return list<string>
 */
function snapshot_differences(array $before, array $after): array
{
    $differences = [];

    foreach (array_values(array_diff($after['migrations'], $before['migrations'])) as $migration) {
        $differences[] = sprintf('The migration %s ran on the existing database.', $migration);
    }

    foreach (array_values(array_diff($before['migrations'], $after['migrations'])) as $migration) {
        $differences[] = sprintf('The migration %s is no longer recorded as run.', $migration);
    }

    foreach ($before['modules'] as $name => $row) {
        if (! array_key_exists($name, $after['modules'])) {
            $differences[] = sprintf('The modules row %s is gone.', $name);

            continue;
        }

        if ($after['modules'][$name]['is_active'] !== $row['is_active']) {
            $differences[] = sprintf('The module %s was %s and is now %s.', $name, $row['is_active'] ? 'on' : 'off', $after['modules'][$name]['is_active'] ? 'on' : 'off');
        }

        if ($after['modules'][$name]['url'] !== $row['url']) {
            $differences[] = sprintf('The url of the module %s changed from %s to %s.', $name, var_export($row['url'], true), var_export($after['modules'][$name]['url'], true));
        }
    }

    foreach (array_keys(array_diff_key($after['modules'], $before['modules'])) as $name) {
        $differences[] = sprintf('The modules row %s is new.', $name);
    }

    foreach ($before['usernames'] as $id => $username) {
        if (! array_key_exists($id, $after['usernames'])) {
            $differences[] = sprintf('The user %d is gone.', $id);
        } elseif ($after['usernames'][$id] !== $username) {
            $differences[] = sprintf('The user %d had the username %s and now has %s.', $id, var_export($username, true), var_export($after['usernames'][$id], true));
        }
    }

    foreach (array_keys(array_diff_key($after['usernames'], $before['usernames'])) as $id) {
        $differences[] = sprintf('The user %d is new.', $id);
    }

    return $differences;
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
