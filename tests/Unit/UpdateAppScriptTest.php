<?php

declare(strict_types=1);

use Tests\Support\UpdateAppSandbox;

/*
 * scripts/update_app.sh, the update of the development host, run on real git repositories in a temporary directory
 * with fake composer, npm, php and supervisorctl.
 */

beforeEach(function (): void {
    $this->sandbox = UpdateAppSandbox::create();
});

afterEach(function (): void {
    $this->sandbox->remove();
});

it('pulls the host before the modules, initialises a new module and puts every module on its branch', function (): void {
    $this->sandbox->commitTo('host.git', 'host.txt', 'host v2');
    $this->sandbox->commitTo('core.git', 'README.md', 'core v2');

    [$code, $output] = $this->sandbox->run();

    expect($code)->toBe(0, $output)
        ->and(file_get_contents($this->sandbox->checkout() . '/host.txt'))->toBe('host v2')
        ->and(file_get_contents($this->sandbox->checkout() . '/Modules/Core/README.md'))->toBe('core v2')
        ->and(file_get_contents($this->sandbox->checkout() . '/Modules/CMS/README.md'))->toBe('cms v1')
        ->and($this->sandbox->gitIn('Modules/Core', ['symbolic-ref', '--short', 'HEAD']))->toBe('master')
        ->and($this->sandbox->gitIn('Modules/CMS', ['symbolic-ref', '--short', 'HEAD']))->toBe('master')
        ->and(mb_strpos($output, 'Updating the host'))->toBeLessThan(mb_strpos($output, 'Initialising Modules/'))
        ->and($this->sandbox->commands())->toBe([
            'composer install --ignore-platform-req=ext-oci8',
            'npm install',
            'php artisan optimize:clear',
            'php artisan migrate',
            'php artisan db:seed',
            'supervisorctl reload',
            'php artisan horizon:restart',
        ]);
});

it('updates the dependencies beyond the lock files only when asked', function (): void {
    [$code, $output] = $this->sandbox->run("y\n");

    expect($code)->toBe(0, $output)
        ->and(array_slice($this->sandbox->commands(), 0, 2))->toBe(['composer update --ignore-platform-req=ext-oci8', 'npm update']);
});

it('keeps the plugins of Composer on when it runs as root', function (): void {
    [$code, $output] = $this->sandbox->run();

    $composer = array_values(array_filter($this->sandbox->calls(), static fn (array $call): bool => $call[1] === 'composer'));

    expect($code)->toBe(0, $output)
        ->and($composer)->toHaveCount(1)
        ->and($composer[0][0])->toBe(posix_geteuid() === 0 ? '1' : '');
});

it('removes a cached configuration, events and routes before artisan boots', function (): void {
    foreach (['config.php', 'events.php', 'routes-v7.php'] as $cache) {
        file_put_contents($this->sandbox->checkout() . '/bootstrap/cache/' . $cache, '<?php return [];');
    }

    [$code, $output] = $this->sandbox->run();

    expect($code)->toBe(0, $output)
        ->and(glob($this->sandbox->checkout() . '/bootstrap/cache/*.php'))->toBe([]);
});

it('stops before the modules and the dependencies when the host has uncommitted changes', function (): void {
    file_put_contents($this->sandbox->checkout() . '/.gitmodules', "# edited\n", FILE_APPEND);

    [$code, $output] = $this->sandbox->run();

    expect($code)->toBe(1)
        ->and($output)->toContain('the host has uncommitted changes')
        ->and($this->sandbox->calls())->toBe([])
        ->and(is_file($this->sandbox->checkout() . '/Modules/CMS/README.md'))->toBeFalse();
});

it('stops before the modules and the dependencies when the host cannot fast-forward', function (): void {
    $this->sandbox->commitTo('host.git', 'host.txt', 'upstream');
    file_put_contents($this->sandbox->checkout() . '/local.txt', 'local');
    $this->sandbox->gitIn('', ['add', 'local.txt']);
    $this->sandbox->gitIn('', ['commit', '--quiet', '-m', 'a local commit']);

    [$code, $output] = $this->sandbox->run();

    expect($code)->toBe(1)
        ->and($output)->toContain('git pull of the host failed')
        ->and($this->sandbox->calls())->toBe([])
        ->and(is_file($this->sandbox->checkout() . '/Modules/CMS/README.md'))->toBeFalse();
});
