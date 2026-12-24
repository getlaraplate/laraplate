<?php

declare(strict_types=1);

namespace Tests\Support;

use JsonException;

/**
 * Reads the module.json and composer.json of every module checked out under `Modules/`.
 */
final class ModuleManifests
{
    /**
     * @throws JsonException
     *
     * @return array<string, array{name: string, composer: array<string, mixed>, module: array<string, mixed>, path: string}>
     */
    public static function all(): array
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
    public static function require(array $composer): array
    {
        /** @var array<string, string> */
        return $composer['require'] ?? [];
    }
}
