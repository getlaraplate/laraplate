<?php

declare(strict_types=1);

use Coolsam\PanelLauncher\PanelLauncherPlugin;
use Filament\Facades\Filament;

/*
 * coolsam/modules 5.4 requires coolsam/filament-panel-launcher, which attaches itself to every panel and
 * makes the modules plugin hand panel links over to it. Laraplate keeps the package default: the
 * launcher is on, and module panel links leave the classic navigation group.
 */

it('attaches the panel launcher to the admin panel', function (): void {
    expect(Filament::getPanel('admin')->hasPlugin(PanelLauncherPlugin::ID))->toBeTrue();
});

it('lets the panel launcher own the module panel links', function (): void {
    expect(config('filament-modules.panels.launcher'))->toBeTrue();
});
