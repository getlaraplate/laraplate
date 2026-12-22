<?php

declare(strict_types=1);

use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;

/*
 * The host lists Core's bootstrap provider in bootstrap/providers.php, which registers after the package providers
 * and so after the module repository. Its early hook in bootstrap/app.php registers the database drivers instead.
 */

it('registers the database drivers from the early hook', function (): void {
    $asked = new ArrayObject;

    app()->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static function (string $extension) use ($asked): bool {
        $asked[] = $extension;

        return false;
    });

    app('events')->dispatch('bootstrapping: ' . RegisterProviders::class, [app()]);

    expect($asked->getArrayCopy())->toBe(['oci8', 'pdo_odbc']);
});
