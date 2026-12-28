<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A throwaway development host for scripts/update_app.sh: a bare `host.git` with two module submodules, `core.git`
 * and `cms.git`, each with a branch `master`, and a clone of the host in `checkout/` with only Core initialised, as a
 * host looks after a new module was added upstream. The script is copied into the clone, hidden from git status.
 *
 * Fake `composer`, `npm`, `php` and `supervisorctl` come first on the PATH and record every call, each with the
 * value of COMPOSER_ALLOW_SUPERUSER, so nothing is installed and no database is touched.
 */
final readonly class UpdateAppSandbox
{
    private function __construct(public string $directory) {}

    public static function create(): self
    {
        $sandbox = new self(sys_get_temp_dir() . '/update-app-' . bin2hex(random_bytes(6)));

        File::ensureDirectoryExists($sandbox->directory . '/bin');
        $sandbox->writeFakes();

        foreach (['core', 'cms'] as $module) {
            $sandbox->git(['init', '--quiet', '--bare', '--initial-branch=master', "{$module}.git"]);
            $sandbox->commitTo("{$module}.git", 'README.md', "{$module} v1");
        }

        $sandbox->git(['init', '--quiet', '--bare', '--initial-branch=master', 'host.git']);
        $sandbox->git(['clone', '--quiet', 'host.git', 'seed']);
        $sandbox->git(['-C', 'seed', 'submodule', 'add', '--quiet', '-b', 'master', $sandbox->directory . '/core.git', 'Modules/Core']);
        $sandbox->git(['-C', 'seed', 'submodule', 'add', '--quiet', '-b', 'master', $sandbox->directory . '/cms.git', 'Modules/CMS']);
        $sandbox->git(['-C', 'seed', 'commit', '--quiet', '-m', 'add the modules']);
        $sandbox->git(['-C', 'seed', 'push', '--quiet', 'origin', 'master']);

        $sandbox->git(['clone', '--quiet', 'host.git', 'checkout']);
        $sandbox->git(['-C', 'checkout', 'submodule', 'update', '--quiet', '--init', '--', 'Modules/Core']);

        File::ensureDirectoryExists($sandbox->checkout() . '/scripts');
        File::ensureDirectoryExists($sandbox->checkout() . '/bootstrap/cache');
        copy(base_path('scripts/update_app.sh'), $sandbox->checkout() . '/scripts/update_app.sh');
        file_put_contents($sandbox->checkout() . '/.git/info/exclude', "scripts/\nbootstrap/\n", FILE_APPEND);

        return $sandbox;
    }

    /**
     * The clone of the host the script updates.
     */
    public function checkout(): string
    {
        return $this->directory . '/checkout';
    }

    /**
     * Adds a commit that writes `$contents` to `$file` on the branch master of the bare repository `$bare`.
     */
    public function commitTo(string $bare, string $file, string $contents): void
    {
        $work = $this->directory . '/work-' . bin2hex(random_bytes(4));
        $this->git(['clone', '--quiet', $this->directory . '/' . $bare, $work]);
        file_put_contents($work . '/' . $file, $contents);
        $this->git(['-C', $work, 'add', $file]);
        $this->git(['-C', $work, 'commit', '--quiet', '-m', "write {$file}"]);
        $this->git(['-C', $work, 'push', '--quiet', 'origin', 'HEAD:master']);
        File::deleteDirectory($work);
    }

    /**
     * Runs the copied script with `$input` on its standard input, and returns its exit code and output.
     *
     * @return array{0: int, 1: string}
     */
    public function run(string $input = "\n"): array
    {
        $process = new Process(['bash', $this->checkout() . '/scripts/update_app.sh'], $this->checkout(), [...$this->environment(), 'PATH' => $this->directory . '/bin:' . getenv('PATH')], $input, 120);
        $process->run();

        return [(int) $process->getExitCode(), $process->getOutput() . $process->getErrorOutput()];
    }

    /**
     * Every call of the fakes, in order: the value of COMPOSER_ALLOW_SUPERUSER, the program, then its arguments.
     *
     * @return list<list<string>>
     */
    public function calls(): array
    {
        if (! is_file($this->log())) {
            return [];
        }

        return array_map(static fn (string $line): array => explode("\t", $line), file($this->log(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    /**
     * The calls without the COMPOSER_ALLOW_SUPERUSER column, joined with spaces.
     *
     * @return list<string>
     */
    public function commands(): array
    {
        return array_map(static fn (array $call): string => implode(' ', array_slice($call, 1)), $this->calls());
    }

    /**
     * The output of `git $arguments` run in the checkout.
     *
     * @param  list<string>  $arguments
     */
    public function gitIn(string $path, array $arguments): string
    {
        return mb_trim($this->git(['-C', $this->checkout() . ($path === '' ? '' : '/' . $path), ...$arguments]));
    }

    public function remove(): void
    {
        File::deleteDirectory($this->directory);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): string
    {
        $process = new Process(['git', ...$arguments], $this->directory, $this->environment(), null, 60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $process->getErrorOutput());
        }

        return $process->getOutput();
    }

    /**
     * Git needs an identity to commit, and newer versions refuse file submodules unless allowed.
     *
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        return [
            'HOME' => $this->directory,
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Sandbox',
            'GIT_AUTHOR_EMAIL' => 'sandbox@example.test',
            'GIT_COMMITTER_NAME' => 'Sandbox',
            'GIT_COMMITTER_EMAIL' => 'sandbox@example.test',
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'protocol.file.allow',
            'GIT_CONFIG_VALUE_0' => 'always',
            'UPDATE_APP_LOG' => $this->log(),
            'COMPOSER_ALLOW_SUPERUSER' => false,
        ];
    }

    private function log(): string
    {
        return $this->directory . '/calls.tsv';
    }

    private function writeFakes(): void
    {
        foreach (['composer', 'npm', 'php', 'supervisorctl'] as $program) {
            $path = $this->directory . '/bin/' . $program;
            file_put_contents($path, <<<BASH
                #!/usr/bin/env bash
                ( IFS=\$'\\t'; printf '%s\\t%s\\t%s\\n' "\${COMPOSER_ALLOW_SUPERUSER:-}" {$program} "\$*" ) >> "\$UPDATE_APP_LOG"
                BASH);
            chmod($path, 0o755);
        }
    }
}
