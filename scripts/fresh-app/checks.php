<?php

declare(strict_types=1);

/**
 * fresh-app checks: prove that a Laraplate application works with the modules where Composer put them.
 *
 * Usage: php scripts/fresh-app/checks.php <target-dir> [--all] [--own-user] [--panel-disabled] [--modules=<list>] [--existing-db=<snapshot-file>]
 *
 * Boots the application in <target-dir> and runs the checks of the package layout (spec decision 3) in order.
 * It stops at the first failure, prints it and exits 1; `--all` runs every check and exits 1 when any failed.
 * The checks that only a vendor layout can pass come last, so on the development host, where the modules are
 * submodules under `Modules/`, `--all` shows them as the only failures.
 *
 *   --own-user        also check the usernames the install gave the two users build.sh inserted before it, and
 *                     that the application's User, with a cast of its own, now extends Core's and keeps both
 *   --panel-disabled  check only that no Laraplate panel exists, for an application whose `config/laraplate.php`
 *                     sets `panel.enabled` false. The flag is read while Core registers, from the application's
 *                     file, so it cannot be switched from here.
 *   --modules=<list>  the modules build.sh asked the install for, as it was given (default ai,cms,crm,erp,mes,sao,shop).
 *                     Required with --existing-db: the fixture must leave a module off that is not chosen, and the
 *                     default chooses them all.
 *   --existing-db     for an application build.sh installed on a database the development host migrated and seeded:
 *                     <snapshot-file> is what host-database.sh wrote before. Check first that the snapshot is a fair
 *                     test, that the install ran no migration, left every row of the modules table as it was but
 *                     for a chosen module it turned on, kept every username and the schema of the users and modules
 *                     tables, and that `migrate:status` shows nothing pending. The modules the checks expect on are
 *                     then Core, the chosen ones and the ones the database had on; the others must stay off.
 *
 * Commands that a user runs, `route:list`, `module:seed` and `laravel-swagger:generate`, run as child processes
 * of the application's own artisan, so they boot it as a user would. The plan calls the last one
 * `swagger:generate`; Core extends the command of mtrajano/laravel-swagger and keeps its name.
 */

use const FreshApp\MODULES;

use function FreshApp\database_snapshot;
use function FreshApp\expected_modules_on;
use function FreshApp\fixture_problems;
use function FreshApp\module_root;
use function FreshApp\read_snapshot;
use function FreshApp\snapshot_differences;

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Filament\LaraplatePanelProvider;
use Laraplate\Core\Models\Module as ModuleRow;
use Laraplate\Core\Models\User as CoreUser;
use Nwidart\Modules\Facades\Module;
use Symfony\Component\Process\Process;

require __DIR__ . '/support.php';

/**
 * The package of each module under `vendor/getlaraplate`.
 */
const LARAPLATE_PACKAGES = [
    'Core' => 'laracore', 'AI' => 'laraai', 'CMS' => 'laracms', 'CRM' => 'laracrm',
    'ERP' => 'laraerp', 'MES' => 'larames', 'SAO' => 'larasao', 'Shop' => 'larashop',
];

/**
 * The modules route:list must show a route of.
 */
const ROUTED_MODULES = ['Core', 'CMS', 'ERP', 'SAO'];

/**
 * The panel the install enables.
 */
const PANEL_ID = 'admin';

/**
 * The usernames the users migration must give the two users build.sh inserts with `--own-user`, by email.
 */
const OWN_USERS = [
    'ada.one@example.com' => 'ada-lovelace',
    'ada.two@example.com' => 'ada-lovelace-2',
];

/**
 * The cast build.sh adds to the application's `User` with `--own-user`.
 */
const OWN_CAST = 'newsletter_opt_in';

$arguments = array_slice($argv, 1);
$options = array_values(array_filter($arguments, static fn (string $argument): bool => str_starts_with($argument, '--')));
$positional = array_values(array_diff($arguments, $options));
$existingDatabase = null;
$chosenList = 'ai,cms,crm,erp,mes,sao,shop';
$modulesGiven = false;

foreach ($options as $index => $option) {
    if (str_starts_with($option, '--existing-db=')) {
        $existingDatabase = mb_substr($option, mb_strlen('--existing-db='));
        unset($options[$index]);
    } elseif (str_starts_with($option, '--modules=')) {
        $chosenList = mb_substr($option, mb_strlen('--modules='));
        $modulesGiven = true;
        unset($options[$index]);
    }
}

$unknown = array_diff($options, ['--all', '--own-user', '--panel-disabled']);

if (count($positional) !== 1 || $unknown !== [] || $existingDatabase === '' || preg_match('/^[a-z]+(,[a-z]+)*$/', $chosenList) !== 1) {
    fwrite(STDERR, "Usage: php scripts/fresh-app/checks.php <target-dir> [--all] [--own-user] [--panel-disabled] [--modules=<list>] [--existing-db=<snapshot-file>]\n");

    exit(2);
}

$chosenNames = explode(',', $chosenList);

if (count(array_unique($chosenNames)) !== count($chosenNames)) {
    fwrite(STDERR, sprintf("--modules names %s more than once.\n", implode(', ', array_unique(array_diff_assoc($chosenNames, array_unique($chosenNames))))));

    exit(2);
}

$chosen = array_values(array_filter(MODULES, static fn (string $module): bool => in_array(mb_strtolower($module), $chosenNames, true)));

if (count($chosen) !== count($chosenNames)) {
    fwrite(STDERR, sprintf("--modules names a module that is not one of %s.\n", implode(', ', MODULES)));

    exit(2);
}

$before = null;

if ($existingDatabase !== null) {
    if (! is_file($existingDatabase)) {
        fwrite(STDERR, sprintf("No snapshot at %s.\n", $existingDatabase));

        exit(2);
    }

    if (! $modulesGiven) {
        fwrite(STDERR, "--existing-db needs --modules: the default chooses every module, so none could stay off.\n");

        exit(2);
    }

    $before = read_snapshot($existingDatabase);
}

$expectedOn = expected_modules_on($chosen, $before);

$base = realpath($positional[0]);

if ($base === false || ! is_file($base . '/vendor/autoload.php') || ! is_file($base . '/bootstrap/app.php')) {
    fwrite(STDERR, sprintf("Not a Laravel application with its dependencies installed: %s\n", $positional[0]));

    exit(2);
}

$keepGoing = in_array('--all', $options, true);
$panelDisabled = in_array('--panel-disabled', $options, true);
$ownUser = in_array('--own-user', $options, true);

chdir($base);

require $base . '/vendor/autoload.php';

/** @var Application $app */
$app = require $base . '/bootstrap/app.php';

/*
 * An exception out of the boot reaches Laravel's console handler, which renders it and lets PHP end with status 0.
 * An application that does not boot is the first failure, so the script reports it and exits 1 itself.
 */
try {
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable $exception) {
    fwrite(STDOUT, sprintf(
        "FAIL  the application boots\n      %s: %s (%s:%d)\n",
        $exception::class,
        str_replace("\n", "\n      ", $exception->getMessage()),
        $exception->getFile(),
        $exception->getLine(),
    ));

    exit(1);
}

/**
 * Run `php artisan <arguments>` of the application and return the process once it ended.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 */
function artisan(string $base, array $arguments, array $env = []): Process
{
    $process = new Process([PHP_BINARY, $base . '/artisan', ...$arguments, '--no-ansi', '--no-interaction'], $base, $env === [] ? null : $env, null, 900);
    $process->run();

    return $process;
}

/**
 * The output of a failed process, trimmed to its last lines.
 */
function tail(Process $process, int $lines = 15): string
{
    $output = mb_trim($process->getErrorOutput() . "\n" . $process->getOutput());

    return implode("\n", array_slice(explode("\n", $output), -$lines));
}

/**
 * The Filament plugin classes a module ships: one per `*Plugin.php` directly in its Filament folder.
 *
 * @return list<string>
 */
function plugin_classes_of(string $module): array
{
    $found = Module::find($module);

    if ($found === null) {
        return [];
    }

    $classes = [];

    foreach (glob(mb_rtrim($found->getPath(), '/') . '/app/Filament/*Plugin.php') ?: [] as $file) {
        $classes[] = module_root($module) . 'Filament\\' . basename($file, '.php');
    }

    return $classes;
}

/**
 * Every swagger document under `vendor/`, each with its modification time and hash.
 *
 * @return array<string, string>
 */
function vendor_swagger_documents(string $base): array
{
    $documents = [];

    foreach ([...glob($base . '/vendor/*/*/resources/swagger/*') ?: [], ...glob($base . '/vendor/*/*/*swagger*.json') ?: []] as $file) {
        if (is_file($file)) {
            $documents[$file] = filemtime($file) . ':' . md5_file($file);
        }
    }

    return $documents;
}

/**
 * Each check returns null when it passes, or the reason it fails.
 *
 * @var array<string, Closure(): (string|null)> $checks
 */
$checks = [];

if ($panelDisabled) {
    $checks['no Laraplate panel when laraplate.panel.enabled is false'] = static function () use ($app): ?string {
        if (config('laraplate.panel.enabled') !== false) {
            return sprintf('laraplate.panel.enabled is %s: set it false in config/laraplate.php first.', var_export(config('laraplate.panel.enabled'), true));
        }

        if (array_key_exists(PANEL_ID, Filament::getPanels())) {
            return sprintf('Filament still has a panel "%s".', PANEL_ID);
        }

        foreach (array_keys($app->getLoadedProviders()) as $provider) {
            if (is_a($provider, LaraplatePanelProvider::class, true)) {
                return sprintf('%s is registered.', $provider);
            }
        }

        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with((string) $route->getName(), 'filament.' . PANEL_ID . '.')) {
                return sprintf('The route %s of the panel is registered.', $route->getName());
            }
        }

        return null;
    };
} else {
    if ($before !== null) {
        // First, before module:seed and the other checks write to the database.
        $checks['the existing database holds rows the install does not own, a url, a module to turn on, one to leave off, and users'] = static function () use ($before, $chosen, $existingDatabase): ?string {
            $problems = fixture_problems($before, $chosen);

            return $problems === [] ? null : sprintf("%s proves nothing:\n%s", $existingDatabase, implode("\n", $problems));
        };

        $checks['the install ran no migration and kept the modules rows, the usernames and the schema of the existing database'] = static function () use ($before, $chosen): ?string {
            $connection = DB::connection();

            if (! $connection instanceof Connection) {
                return sprintf('The default connection is a %s.', $connection::class);
            }

            $differences = snapshot_differences($before, database_snapshot($connection), $chosen);

            return $differences === [] ? null : implode("\n", $differences);
        };

        $checks['migrate:status shows no pending migration'] = static function () use ($base): ?string {
            $process = artisan($base, ['migrate:status', '--pending=1']);

            return $process->isSuccessful() ? null : sprintf("migrate:status --pending exited %d:\n%s", $process->getExitCode(), tail($process, 40));
        };
    }

    $checks[$expectedOn === MODULES ? 'every module enabled in the modules table' : 'the expected modules on and the others off in the modules table'] = static function () use ($expectedOn): ?string {
        $rows = ModuleRow::query()->pluck('is_active', 'name')->all();

        foreach (MODULES as $module) {
            if (! array_key_exists($module, $rows)) {
                return sprintf('No row for %s in the modules table. Rows: %s.', $module, json_encode($rows));
            }

            if ((bool) $rows[$module] !== in_array($module, $expectedOn, true)) {
                return sprintf('%s is %s in the modules table.', $module, (bool) $rows[$module] ? 'enabled' : 'disabled');
            }
        }

        $enabled = array_values(array_map(static fn (object $module): string => $module->getName(), Module::allEnabled()));
        $laraplateEnabled = array_values(array_intersect(MODULES, $enabled));

        return $laraplateEnabled === $expectedOn ? null : sprintf('The module repository enables %s, expected %s.', implode(', ', $laraplateEnabled), implode(', ', $expectedOn));
    };

    $checks['models() returns a model of every module on'] = static function () use ($expectedOn): ?string {
        $models = models();

        foreach ($expectedOn as $module) {
            $prefix = module_root($module);

            if (array_filter($models, static fn (string $class): bool => str_starts_with($class, $prefix)) === []) {
                return sprintf('models() returns no model under %s (%d models in all).', $prefix, count($models));
            }
        }

        return null;
    };

    $checks['route:list has a route of Core, CMS, ERP and SAO'] = static function () use ($base): ?string {
        $process = artisan($base, ['route:list', '--json']);

        if (! $process->isSuccessful()) {
            return "route:list failed:\n" . tail($process);
        }

        $routes = json_decode($process->getOutput(), true);

        if (! is_array($routes)) {
            return 'route:list --json printed no JSON.';
        }

        foreach (ROUTED_MODULES as $module) {
            $prefix = module_root($module);
            $owned = array_filter($routes, static fn (mixed $route): bool => is_array($route) && is_string($route['action'] ?? null) && str_starts_with($route['action'], $prefix));

            if ($owned === []) {
                return sprintf('route:list shows no route whose action is under %s (%d routes in all).', $prefix, count($routes));
            }
        }

        return null;
    };

    $checks['the admin panel has the plugin and a resource of every module on with a plugin'] = static function () use ($expectedOn): ?string {
        $panel = Filament::getPanels()[PANEL_ID] ?? null;

        if (! $panel instanceof Panel) {
            return sprintf('Filament has no panel "%s". Panels: %s.', PANEL_ID, implode(', ', array_keys(Filament::getPanels())));
        }

        $plugins = array_map(static fn (object $plugin): string => $plugin::class, $panel->getPlugins());
        $resources = $panel->getResources();
        $withPlugin = 0;

        foreach ($expectedOn as $module) {
            $expected = plugin_classes_of($module);

            if ($expected === []) {
                continue;
            }

            $withPlugin++;

            foreach ($expected as $class) {
                if (! in_array($class, $plugins, true)) {
                    return sprintf('The panel lacks the plugin %s of %s. Plugins: %s.', $class, $module, implode(', ', $plugins));
                }
            }

            $prefix = module_root($module);

            if (array_filter($resources, static fn (string $resource): bool => str_starts_with($resource, $prefix)) === []) {
                return sprintf('The panel has no resource under %s (%d resources in all).', $prefix, count($resources));
            }
        }

        return $withPlugin === 0 ? 'No module ships a Filament plugin: the module paths are wrong.' : null;
    };

    if ($ownUser) {
        $checks['the users inserted before the install got their usernames from their names'] = static function (): ?string {
            $usernames = DB::table('users')->whereIn('email', array_keys(OWN_USERS))->pluck('username', 'email')->all();

            foreach (OWN_USERS as $email => $username) {
                if (($usernames[$email] ?? null) !== $username) {
                    return sprintf('%s has the username %s, expected %s.', $email, var_export($usernames[$email] ?? null, true), $username);
                }
            }

            return null;
        };

        $checks['the application User extends Core\'s and keeps its own cast'] = static function (): ?string {
            $model = 'App\\Models\\User';

            if (! is_subclass_of($model, CoreUser::class)) {
                return sprintf('%s extends %s, not %s.', $model, var_export(get_parent_class($model), true), CoreUser::class);
            }

            if ($model !== config('auth.providers.users.model')) {
                return sprintf('auth.providers.users.model is %s, expected %s.', var_export(config('auth.providers.users.model'), true), $model);
            }

            $casts = new $model()->getCasts();

            if (($casts[OWN_CAST] ?? null) !== 'boolean') {
                return sprintf('The cast %s the application gave its User is gone: %s.', OWN_CAST, json_encode($casts));
            }

            $missing = array_diff_key(new CoreUser()->getCasts(), $casts);

            return $missing === [] ? null : sprintf('The application User lost Core\'s casts %s.', implode(', ', array_keys($missing)));
        };
    }

    $checks['module:seed Core exits zero'] = static function () use ($base): ?string {
        $process = artisan($base, ['module:seed', 'Core', '--force']);

        return $process->isSuccessful() ? null : sprintf("module:seed Core exited %d:\n%s", $process->getExitCode(), tail($process));
    };

    $checks['laravel-swagger:generate writes the Core document in the application, nothing under vendor'] = static function () use ($base): ?string {
        $document = $base . '/resources/swagger/Core-swagger.json';
        $vendorBefore = vendor_swagger_documents($base);
        $started = time();

        // The command refuses to overwrite committed documents under the testing environment, a guard of the
        // host suite; a user runs it in their own environment.
        $process = artisan($base, ['laravel-swagger:generate', '--module=Core'], ['APP_ENV' => 'local']);

        if (! $process->isSuccessful()) {
            return sprintf("laravel-swagger:generate exited %d:\n%s", $process->getExitCode(), tail($process));
        }

        clearstatcache();
        $vendorAfter = vendor_swagger_documents($base);

        if ($vendorAfter !== $vendorBefore) {
            $changed = array_keys(array_diff_assoc($vendorAfter, $vendorBefore) + array_diff_key($vendorBefore, $vendorAfter));

            return sprintf('laravel-swagger:generate changed files under vendor/: %s.', implode(', ', $changed));
        }

        if (! is_file($document) || $started > filemtime($document)) {
            return sprintf('laravel-swagger:generate did not write %s. The module document lives at %s.', $document, module_path('Core', 'resources/swagger/Core-swagger.json'));
        }

        $decoded = json_decode((string) file_get_contents($document), true);

        return is_array($decoded) && isset($decoded['paths']) ? null : sprintf('%s is not an OpenAPI document.', $document);
    };

    $checks['every module is a real directory under vendor/getlaraplate'] = static function () use ($base): ?string {
        foreach (LARAPLATE_PACKAGES as $module => $package) {
            $directory = $base . '/vendor/getlaraplate/' . $package;

            if (is_link($directory) || ! is_dir($directory)) {
                return sprintf('%s is %s.', $directory, is_link($directory) ? 'a link' : 'missing');
            }

            $path = realpath((string) Module::find($module)?->getPath());

            if ($path !== realpath($directory)) {
                return sprintf('The module repository loads %s from %s, not from %s.', $module, var_export($path, true), $directory);
            }
        }

        return null;
    };
}

$failed = 0;

foreach ($checks as $name => $check) {
    try {
        $reason = $check();
    } catch (Throwable $exception) {
        $reason = sprintf('%s: %s (%s:%d)', $exception::class, $exception->getMessage(), $exception->getFile(), $exception->getLine());
    }

    if ($reason === null) {
        fwrite(STDOUT, sprintf("PASS  %s\n", $name));

        continue;
    }

    $failed++;
    fwrite(STDOUT, sprintf("FAIL  %s\n      %s\n", $name, str_replace("\n", "\n      ", $reason)));

    if (! $keepGoing) {
        exit(1);
    }
}

fwrite(STDOUT, $failed === 0 ? sprintf("All %d checks passed.\n", count($checks)) : sprintf("%d of %d checks failed.\n", $failed, count($checks)));

exit($failed === 0 ? 0 : 1);
