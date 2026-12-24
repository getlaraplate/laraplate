<?php

declare(strict_types=1);

use Laraplate\Core\Support\LegacyClassAutoloader;
use Tests\Support\LegacyAutoloaders;

/*
 * The helper that takes Core's legacy loaders off the autoload stack puts back exactly the loaders it took, in the
 * same order, however many there are.
 */

it('puts back exactly the legacy loaders it took off, in order, when several are registered', function (): void {
    $original = LegacyAutoloaders::registered();
    $first = app(LegacyClassAutoloader::class);
    $second = clone $first;
    spl_autoload_register([$second, 'load']);

    try {
        $before = LegacyAutoloaders::registered();
        $removed = LegacyAutoloaders::takeOff();
        $during = LegacyAutoloaders::registered();
        LegacyAutoloaders::putBack($removed);

        expect($before)->toHaveCount(count($original) + 1)
            ->and(array_column($removed, 0))->toBe($before)
            ->and($during)->toBe([])
            ->and(LegacyAutoloaders::registered())->toBe($before);
    } finally {
        spl_autoload_unregister([$second, 'load']);
    }
});
