<?php

declare(strict_types=1);

namespace App\Providers;

use Coolsam\Modules\ModulesServiceProvider;
use Override;
use ReflectionClass;
use RuntimeException;

/**
 * Registers coolsam/modules without its Filament widget generator.
 *
 * Filament 5.11 changed `Filament\Widgets\Commands\MakeWidgetCommand::handle()` to take a
 * `Filesystem`, while coolsam/modules v5.3.2 still overrides it as `handle(): int`. PHP checks
 * that signature when it loads the class, so every artisan call, `package:discover` included,
 * died with a fatal error as soon as filament/widgets reached 5.11. Upstream bug:
 * https://github.com/coolsam726/filament-modules/issues/192 — open, no release carries the fix.
 *
 * Dropping the one broken command from the registered list means PHP never loads that class,
 * which costs us `module:make:filament-widget` and nothing else: the package's other commands,
 * its plugin, its `Resource` base class and its module panel discovery all keep working. The
 * alternative was holding the whole Filament line at 5.10 behind a `conflict` on
 * filament/widgets, which also blocked every other dependency update.
 *
 * Remove this provider, restore package discovery for coolsam/modules in composer.json's
 * `extra.laravel.dont-discover`, and delete `ModuleMakeFilamentWidgetCommandIsNotRegisteredTest`
 * once a coolsam/modules release fixes the signature.
 */
final class CoolsamModulesServiceProvider extends ModulesServiceProvider
{
    /**
     * The command coolsam/modules cannot load on Filament 5.11 and later.
     */
    public const string BROKEN_WIDGET_COMMAND = 'Coolsam\Modules\Commands\ModuleMakeFilamentWidgetCommand';

    /**
     * The directory the package itself lives in.
     *
     * The parent reflects on `get_class($this)` and, for a provider under a `Providers` folder,
     * moves one level up: from this subclass it answered `<root>/app`, so every
     * `$package->basePath('/../x')` of the package landed inside the application. Its publish
     * groups then copied the application's own `resources/views` and `resources/lang` onto
     * themselves, the `modules::` namespaces resolved to application files, and the package's
     * config was merged from the published copy instead of the package default. Reflecting on the
     * package's own provider gives the directory the parent computes when the package registers
     * itself.
     */
    #[Override]
    protected function getPackageBaseDir(): string
    {
        $file = (new ReflectionClass(ModulesServiceProvider::class))->getFileName();

        if ($file === false) {
            throw new RuntimeException('Cannot locate the coolsam/modules service provider on disk.');
        }

        return dirname($file);
    }

    /**
     * @return array<int, string>
     */
    #[Override]
    protected function getCommands(): array
    {
        return array_values(array_filter(
            parent::getCommands(),
            static fn (string $command): bool => $command !== self::BROKEN_WIDGET_COMMAND,
        ));
    }
}
