<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * A copy of scripts/fresh-app/build.sh in a throwaway checkout, run with a fake `composer` first on the PATH.
 *
 * The checkout's directory name holds a double quote and a space, and its `Modules/` holds two modules. The fake
 * composer records every call and, for `create-project`, makes an application with an `artisan` that records its
 * calls too, the framework's `config/database.php`, and a `vendor/` that loads the host's autoloader and holds
 * Core's `config/database.php`. Nothing is downloaded and nothing is installed.
 */
final readonly class FreshAppBuildSandbox
{
    private function __construct(public string $directory) {}

    public static function create(): self
    {
        $directory = sys_get_temp_dir() . '/fresh-app-build-' . bin2hex(random_bytes(6));
        $sandbox = new self($directory);

        File::ensureDirectoryExists($sandbox->checkout() . '/scripts/fresh-app');
        File::ensureDirectoryExists($directory . '/bin');

        foreach (['build.sh', 'support.php'] as $script) {
            copy(base_path('scripts/fresh-app/' . $script), $sandbox->checkout() . '/scripts/fresh-app/' . $script);
        }

        copy(base_path('composer.json'), $sandbox->checkout() . '/composer.json');

        $sandbox->addModule('Core', 'getlaraplate/laracore', 'v3.2.0');
        $sandbox->addModule('AI', 'getlaraplate/laraai', 'v5.0.0');

        $sandbox->writeFakeComposer();

        return $sandbox;
    }

    /**
     * Puts a module in the checkout's `Modules/`; a null version leaves the `version` field out of its `composer.json`.
     */
    public function addModule(string $directory, string $package, ?string $version): void
    {
        File::ensureDirectoryExists($this->checkout() . '/Modules/' . $directory);
        file_put_contents($this->checkout() . '/Modules/' . $directory . '/composer.json', json_encode(array_filter(['name' => $package, 'version' => $version])));
    }

    /**
     * The checkout the copied build.sh treats as the development host.
     */
    public function checkout(): string
    {
        return $this->directory . '/la"ra plate';
    }

    /**
     * Where build.sh is told to create the application.
     */
    public function application(): string
    {
        return $this->directory . '/app';
    }

    /**
     * Runs the copied build.sh with the arguments after the target directory, and returns its exit code and output.
     *
     * The database variables the test process carries are dropped, then `$env` is applied.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string|false>  $env
     * @return array{0: int, 1: string}
     */
    public function run(array $arguments = [], array $env = []): array
    {
        $process = new Process(
            ['bash', $this->checkout() . '/scripts/fresh-app/build.sh', $this->application(), ...$arguments],
            $this->directory,
            [
                'PATH' => $this->directory . '/bin:' . getenv('PATH'),
                'FRESH_APP_LOG' => $this->log(),
                'FRESH_APP_HOST_AUTOLOAD' => base_path('vendor/autoload.php'),
                'FRESH_APP_FRAMEWORK_DATABASE' => base_path('vendor/laravel/framework/config/database.php'),
                'FRESH_APP_CORE_DATABASE' => base_path('Modules/Core/config/database.php'),
                'DB_CONNECTION' => false,
                'DB_DATABASE' => false,
                'DB_URL' => false,
                ...$env,
            ],
            null,
            120,
        );
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * Every call of the fake composer and of the application's artisan, in order: the program, then its arguments.
     *
     * @return list<list<string>>
     */
    public function calls(): array
    {
        if (! is_file($this->log())) {
            return [];
        }

        $calls = [];

        foreach (file($this->log(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var list<string> $call */
            $call = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $calls[] = $call;
        }

        return $calls;
    }

    /**
     * The calls whose first arguments are the given ones.
     *
     * @param  list<string>  $prefix
     * @return list<list<string>>
     */
    public function callsStartingWith(array $prefix): array
    {
        return array_values(array_filter($this->calls(), static fn (array $call): bool => $prefix === array_slice($call, 0, count($prefix))));
    }

    public function remove(): void
    {
        File::deleteDirectory($this->directory);
    }

    private function log(): string
    {
        return $this->directory . '/calls.jsonl';
    }

    private function writeFakeComposer(): void
    {
        $record = 'php -r \'file_put_contents(getenv("FRESH_APP_LOG"), json_encode(array_slice($argv, 1), JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND);\' --';

        file_put_contents($this->directory . '/bin/composer', <<<BASH
            #!/usr/bin/env bash
            set -euo pipefail
            {$record} composer "\$@"
            if [[ \$1 == create-project ]]; then
                app=\${*: -1}
                mkdir -p "\$app/database" "\$app/config" "\$app/vendor/getlaraplate/laracore/config"
                cp "\$FRESH_APP_FRAMEWORK_DATABASE" "\$app/config/database.php"
                cp "\$FRESH_APP_CORE_DATABASE" "\$app/vendor/getlaraplate/laracore/config/database.php"
                printf '<?php require getenv("FRESH_APP_HOST_AUTOLOAD");\n' > "\$app/vendor/autoload.php"
                printf 'stock database\n' > "\$app/database/database.sqlite"
                printf '<?php file_put_contents(getenv("FRESH_APP_LOG"), json_encode(["artisan", ...array_slice(\$argv, 1)], JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND);\n' > "\$app/artisan"
            fi
            BASH);
        chmod($this->directory . '/bin/composer', 0o755);
    }
}
