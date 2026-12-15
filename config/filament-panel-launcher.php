<?php

declare(strict_types=1);

/*
 * coolsam/modules requires coolsam/filament-panel-launcher, which attaches an applications launcher
 * to every Filament panel. Laraplate has a single panel, so the launcher would offer one tile: it
 * stays off until there is a second panel to switch to. The keys left out keep the package default.
 */
return [
    'auto_register' => false,
];
