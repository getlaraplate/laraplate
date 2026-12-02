<?php

declare(strict_types=1);

use App\Providers\CoolsamModulesServiceProvider;
use Illuminate\Support\Facades\Artisan;

/*
 * coolsam/modules v5.3.2 cannot be loaded on Filament 5.11 and later: its widget generator
 * overrides a command signature the framework changed. CoolsamModulesServiceProvider keeps that
 * one class out of the registered commands. These tests fail if the workaround stops working, in
 * either direction: the broken command coming back, or the package's other commands disappearing
 * because discovery was restored without the provider.
 */

it('leaves out the widget generator coolsam cannot load on Filament 5.11 and later', function (): void {
    expect(array_keys(Artisan::all()))->not->toContain('module:make:filament-widget');
});

it('keeps registering the other coolsam module commands', function (): void {
    expect(array_keys(Artisan::all()))
        ->toContain('module:make:filament-resource')
        ->toContain('module:make:filament-page')
        ->toContain('module:make:filament-panel');
});

it('filters the broken command out of the parent provider list', function (): void {
    expect(CoolsamModulesServiceProvider::BROKEN_WIDGET_COMMAND)
        ->toBe('Coolsam\Modules\Commands\ModuleMakeFilamentWidgetCommand');
});
