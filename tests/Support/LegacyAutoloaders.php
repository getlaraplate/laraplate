<?php

declare(strict_types=1);

namespace Tests\Support;

use Laraplate\Core\Support\LegacyClassAutoloader;

/**
 * Takes Core's legacy class loaders off the autoload stack for the length of a test, and puts back exactly those.
 */
final readonly class LegacyAutoloaders
{
    /**
     * Unregisters every legacy loader and returns their callables, in stack order.
     *
     * @return list<array{0: LegacyClassAutoloader, 1: string}>
     */
    public static function takeOff(): array
    {
        $removed = [];

        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof LegacyClassAutoloader && is_string($loader[1])) {
                spl_autoload_unregister($loader);
                $removed[] = [$loader[0], $loader[1]];
            }
        }

        return $removed;
    }

    /**
     * Appends the given loaders again, in order. A loader's own register() would not do: it drops the others.
     *
     * @param  list<array{0: LegacyClassAutoloader, 1: string}>  $loaders
     */
    public static function putBack(array $loaders): void
    {
        foreach ($loaders as $loader) {
            spl_autoload_register($loader);
        }
    }

    /**
     * The legacy loaders on the autoload stack, in stack order.
     *
     * @return list<LegacyClassAutoloader>
     */
    public static function registered(): array
    {
        $loaders = [];

        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof LegacyClassAutoloader) {
                $loaders[] = $loader[0];
            }
        }

        return $loaders;
    }
}
