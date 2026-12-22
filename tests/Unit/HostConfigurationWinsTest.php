<?php

declare(strict_types=1);

use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Module as InstalledModule;

/**
 * The keys of the configuration the modules merge: `config.php` is merged under the module's lowercase name, every
 * other file under its own name.
 *
 * @return list<string>
 */
function module_config_keys(): array
{
    $keys = [];

    foreach (Module::allEnabled() as $module) {
        /** @var InstalledModule $module */
        foreach (glob($module->getPath() . '/config/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            $keys[] = $name === 'config' ? $module->getLowerName() : $name;
        }
    }

    return array_values(array_unique($keys));
}

/**
 * Every value a configuration file sets, by its path of keys: a list or an empty array is one value.
 *
 * @param  array<array-key, mixed>  $values
 * @param  list<string>  $path
 * @return array<string, array{path: list<string>, value: mixed}>
 */
function configuration_leaves(array $values, array $path = []): array
{
    $leaves = [];

    foreach ($values as $key => $value) {
        $key_path = [...$path, (string) $key];

        if (is_array($value) && $value !== [] && ! array_is_list($value)) {
            $leaves += configuration_leaves($value, $key_path);

            continue;
        }

        $leaves[implode(' > ', $key_path)] = ['path' => $key_path, 'value' => $value];
    }

    return $leaves;
}

it('has host configuration files that a module ships too', function (): void {
    $colliding = array_values(array_filter(module_config_keys(), static fn (string $key): bool => is_file(config_path($key . '.php'))));

    expect($colliding)->toContain('app', 'cache', 'logging', 'database');
});

it('keeps every value the host configuration sets', function (): void {
    $overridden = [];

    foreach (module_config_keys() as $key) {
        $file = config_path($key . '.php');

        if (! is_file($file)) {
            continue;
        }

        $booted = config($key);

        foreach (configuration_leaves(require $file) as $label => $leaf) {
            $value = $booted;

            foreach ($leaf['path'] as $segment) {
                $value = is_array($value) && array_key_exists($segment, $value) ? $value[$segment] : new stdClass();
            }

            if ($value !== $leaf['value']) {
                $overridden[] = "{$key}: {$label} is " . var_export($value, true) . ', the host file sets ' . var_export($leaf['value'], true);
            }
        }
    }

    expect($overridden)->toBe([]);
});

it('keeps the loopback default of TRUSTED_PROXIES in the host configuration, which wins over Core', function (): void {
    $saved = ['server' => $_SERVER['TRUSTED_PROXIES'] ?? null, 'env' => $_ENV['TRUSTED_PROXIES'] ?? null, 'putenv' => getenv('TRUSTED_PROXIES')];
    unset($_SERVER['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXIES']);
    putenv('TRUSTED_PROXIES');

    try {
        /** @var array<string, mixed> $host */
        $host = require config_path('app.php');

        /** @var array<string, mixed> $core */
        $core = require base_path('Modules/Core/config/app.php');
    } finally {
        if ($saved['server'] !== null) {
            $_SERVER['TRUSTED_PROXIES'] = $saved['server'];
        }

        if ($saved['env'] !== null) {
            $_ENV['TRUSTED_PROXIES'] = $saved['env'];
        }

        if ($saved['putenv'] !== false) {
            putenv('TRUSTED_PROXIES=' . $saved['putenv']);
        }
    }

    expect($host['trusted_proxies'])->toBe('127.0.0.1,::1')
        ->and($core['trusted_proxies'])->toBeNull()
        ->and(config('app.trusted_proxies'))->toBe(env('TRUSTED_PROXIES', '127.0.0.1,::1'));
});
