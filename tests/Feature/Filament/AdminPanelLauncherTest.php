<?php

declare(strict_types=1);

use Coolsam\PanelLauncher\PanelLauncherPlugin;
use Filament\Facades\Filament;

/*
 * coolsam/modules 5.4 requires coolsam/filament-panel-launcher, which attaches itself to every panel and
 * makes the modules plugin hand panel links over to it. With the single admin panel it would show a
 * launcher with one tile, so both stay off and module panel links keep the classic navigation group.
 */

it('does not attach the panel launcher to the admin panel', function (): void {
    expect(config('filament-panel-launcher.auto_register'))->toBeFalse()
        ->and(Filament::getPanel('admin')->hasPlugin(PanelLauncherPlugin::ID))->toBeFalse();
});

it('keeps module panel links in the classic navigation group', function (): void {
    expect(config('filament-modules.panels.launcher'))->toBeFalse();
});
