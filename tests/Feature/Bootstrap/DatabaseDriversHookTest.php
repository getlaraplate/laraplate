<?php

declare(strict_types=1);

use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;
use Symfony\Component\Process\Process;
use Yajra\Oci8\Validation\Oci8DatabasePresenceVerifier;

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

it('keeps the Oracle presence verifier when the host boots with oci8', function (): void {
    // A fresh process, so the boot order is the real one and the drivers' static resolvers stay out of this one.
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->instance(Laraplate\Core\Install\LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static fn (string $extension): bool => $extension === 'oci8');
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        echo $app->make('validation.presence')::class, PHP_EOL;
        echo $app->make('validator')->make([], [])->getPresenceVerifier()::class, PHP_EOL;
        PHP;

    $process = new Process([PHP_BINARY, '-r', $script], base_path());
    $process->mustRun();

    expect(explode(PHP_EOL, mb_trim($process->getOutput())))->toBe([Oci8DatabasePresenceVerifier::class, Oci8DatabasePresenceVerifier::class]);
});
