<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/*
 * scripts/fresh-app/checks.php on an application that cannot boot. Laravel's console handler renders the exception
 * and lets PHP end with status 0, so without its own guard the script would report a broken application as checked.
 */

beforeEach(function (): void {
    $this->application = sys_get_temp_dir() . '/fresh-app-checks-' . bin2hex(random_bytes(6));

    File::ensureDirectoryExists($this->application . '/vendor');
    File::ensureDirectoryExists($this->application . '/bootstrap/cache');
    File::put($this->application . '/vendor/autoload.php', sprintf("<?php\n\nrequire %s;\n", var_export(base_path('vendor/autoload.php'), true)));
    File::put($this->application . '/bootstrap/app.php', <<<'PHP'
        <?php

        use Illuminate\Foundation\Application;
        use Illuminate\Foundation\Configuration\Exceptions;

        return Application::configure(basePath: dirname(__DIR__))
            ->withExceptions(static function (Exceptions $exceptions): void {})
            ->booting(static function (): void {
                throw new RuntimeException('The modules table refused the boot.');
            })
            ->create();
        PHP);
});

afterEach(function (): void {
    File::deleteDirectory($this->application);
});

it('fails when the application does not boot', function (string ...$options): void {
    $process = new Process([PHP_BINARY, base_path('scripts/fresh-app/checks.php'), $this->application, ...$options], base_path());
    $process->run();

    expect($process->getExitCode())->toBe(1, $process->getOutput() . $process->getErrorOutput())
        ->and($process->getOutput())->toContain('FAIL  the application boots')
        ->toContain('RuntimeException: The modules table refused the boot.')
        ->not->toContain('PASS');
})->with([
    'first failure' => [],
    '--all' => ['--all'],
]);

it('refuses a module list it cannot read and a missing snapshot, before it boots the application', function (array $options, string $reason): void {
    $process = new Process([PHP_BINARY, base_path('scripts/fresh-app/checks.php'), $this->application, ...$options], base_path());
    $process->run();

    expect($process->getExitCode())->toBe(2, $process->getOutput() . $process->getErrorOutput())
        ->and($process->getErrorOutput())->toContain($reason)
        ->and($process->getOutput())->not->toContain('the application boots');
})->with([
    'an unknown module' => [['--modules=cms,nope'], '--modules names a module that is not one of Core, AI, CMS, CRM, ERP, MES, SAO, Shop.'],
    'upper case' => [['--modules=CMS'], 'Usage:'],
    'a module twice' => [['--modules=cms,sao,cms'], '--modules names cms more than once.'],
    'a missing snapshot' => [['--existing-db=/nowhere/host-snapshot.json'], 'No snapshot at /nowhere/host-snapshot.json.'],
]);

it('refuses an existing database without the chosen modules, since the default leaves no module to keep off', function (): void {
    $snapshot = $this->application . '/host-snapshot.json';
    File::put($snapshot, '{}');

    $process = new Process([PHP_BINARY, base_path('scripts/fresh-app/checks.php'), $this->application, '--all', '--existing-db=' . $snapshot], base_path());
    $process->run();

    expect($process->getExitCode())->toBe(2, $process->getOutput() . $process->getErrorOutput())
        ->and($process->getErrorOutput())->toContain('--existing-db needs --modules')
        ->and($process->getOutput())->not->toContain('the application boots');
});
