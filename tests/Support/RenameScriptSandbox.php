<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

namespace Tests\Support;

/**
 * Throwaway directory trees for the tests of scripts/rename-module-namespace.php, and a way to run the real script
 * against them.
 *
 * Carries the skip-file marker: the untouched tree holds old module names on purpose.
 */
final readonly class RenameScriptSandbox
{
    /**
     * Runs the script with the given shell-escaped arguments and returns its exit code and its combined output.
     *
     * @return array{0: int, 1: string}
     */
    public static function run(string $arguments, string $phpOptions = ''): array
    {
        $output = [];
        $code = 0;
        exec(sprintf('%s %s %s %s 2>&1', escapeshellarg(PHP_BINARY), $phpOptions, escapeshellarg(base_path('scripts/rename-module-namespace.php')), $arguments), $output, $code);

        return [$code, implode("\n", $output)];
    }

    /**
     * A path as one shell argument, byte for byte: escapeshellarg() drops bytes that are not valid in the locale's
     * encoding.
     */
    public static function shellArgument(string $path): string
    {
        return "'" . str_replace("'", "'\\''", $path) . "'";
    }

    /**
     * Writes the files, keyed by path relative to a new temporary directory, and returns that directory.
     *
     * @param  array<string, string>  $files
     */
    public static function tree(array $files): string
    {
        $root = sys_get_temp_dir() . '/rename-ns-' . uniqid('', true);

        foreach ($files as $path => $content) {
            if (! is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o777, true);
            }

            file_put_contents($root . '/' . $path, $content);
        }

        return $root;
    }

    /**
     * Deletes a directory and everything in it.
     */
    public static function remove(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            is_dir($directory . '/' . $entry)
                ? self::remove($directory . '/' . $entry)
                : unlink($directory . '/' . $entry);
        }

        rmdir($directory);
    }

    /**
     * Files the script must leave as they are, keyed by path relative to the tree.
     *
     * @return array<string, string>
     */
    public static function untouched(): array
    {
        return [
            'app/Other.php' => "<?php\nuse Modules\\Blog\\X;\nuse Modules\\CoreExtra\\X;\n\$p = 'Modules/Core/app';\n\$c = ['namespace' => 'Modules'];\n",
            'vendor/pkg/File.php' => "<?php\nuse Modules\\Core\\Models\\User;\n",
            'node_modules/pkg/index.json' => '{"a": "Modules\\\\Core\\\\X"}',
            'storage/framework/cache.php' => "<?php\nuse Modules\\Core\\Models\\User;\n",
            'bootstrap/cache/services.php' => "<?php\nuse Modules\\Core\\Models\\User;\n",
            'tests/.pest/shards.json' => '{"timings": {"Modules\\\\Core\\\\tests\\\\Unit\\\\ATest": 1.5}}',
            'Modules/Core/tests/.pest/shards.json' => '{"timings": {"Modules\\\\Core\\\\tests\\\\Unit\\\\ATest": 1.5}}',
            '.superpowers/note.md' => "Modules\\Core\\X\n",
            'composer.lock' => '{"a": "Modules\\\\Core\\\\X"}',
            'CHANGELOG.md' => "- Modules\\Core\\X\n",
            'Modules/Core/CHANGELOG.md' => "- Modules\\Core\\X\n",
            'docs/superpowers/plans/x.md' => "Modules\\Core\\X\n",
            'docs/plans/x.md' => "Modules\\Core\\X\n",
            '.cursor/plans/x.md' => "Modules\\Core\\X\n",
            '.kiro/specs/x.md' => "Modules\\Core\\X\n",
            'Modules/Core/docs/superpowers/plans/x.md' => "Modules\\Core\\X\n",
            'app/Marked.php' => "<?php\n// rename-module-namespace: skip-file\nuse Modules\\Core\\Models\\User;\n",
            'app/image.png' => 'Modules\\Core\\X',
        ];
    }
}
