<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

/*
 * coolsam/modules comes from the swolley/filament-modules fork until upstream releases the fix for
 * https://github.com/coolsam726/filament-modules/issues/192: its widget generator overrode a command
 * signature that Filament 5.11 changed, and PHP fataled on loading it. With the fork every module
 * generator loads, the widget one included.
 */

it('registers every coolsam module generator, the widget one included', function (): void {
    expect(array_keys(Artisan::all()))
        ->toContain('module:make:filament-widget')
        ->toContain('module:make:filament-resource')
        ->toContain('module:make:filament-page')
        ->toContain('module:make:filament-panel');
});
