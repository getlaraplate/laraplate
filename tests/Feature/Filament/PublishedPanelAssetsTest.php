<?php

declare(strict_types=1);

use Filament\Support\Assets\Asset;
use Filament\Support\Facades\FilamentAsset;

/*
 * The host commits the copies `filament:assets` publishes from Core's `resources/dist`. A change to Core's panel
 * assets without a new `php artisan filament:assets` leaves the backoffice serving the old file.
 */

beforeEach(function (): void {
    $assets = [
        ...FilamentAsset::getStyles(['getlaraplate/laracore']),
        ...FilamentAsset::getScripts(['getlaraplate/laracore'], withCore: false),
    ];

    $this->local_assets = array_values(array_filter($assets, static fn (Asset $asset): bool => ! $asset->isRemote()));
});

it('commits a public copy equal to every local panel asset of Core', function (): void {
    expect($this->local_assets)->not->toBeEmpty();

    foreach ($this->local_assets as $asset) {
        expect($asset->getPublicPath())->toBeFile()
            ->and(file_get_contents($asset->getPublicPath()))->toBe(file_get_contents((string) $asset->getPath()), $asset->getId() . ' differs from Core: run php artisan filament:assets');
    }
});

it('commits no public copy of a panel asset Core no longer registers', function (): void {
    $published = array_map(static fn (Asset $asset): string => $asset->getPublicPath(), $this->local_assets);
    $committed = [
        ...glob(public_path('css/getlaraplate/laracore/*')) ?: [],
        ...glob(public_path('js/getlaraplate/laracore/*')) ?: [],
    ];

    expect($committed)->toEqualCanonicalizing($published);
});
