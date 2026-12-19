<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

/**
 * rename-module-namespace: moves the root namespace of the eight Laraplate modules from the
 * application author's root to `Laraplate`. Only the root changes: module names, tables, config
 * keys and paths stay.
 *
 * Usage: php scripts/rename-module-namespace.php [--dry-run] [--list] <directory>...
 *
 * It prints `<files> files changed, <replacements> replacements` and exits 0. With --list it first prints one
 * `<path>: <replacements>` line per file it changes (or would change, with --dry-run). A directory that
 * does not exist is an error. Running it twice changes nothing the second time.
 *
 * Skipped by relative path, under every directory given and under any module nested in it:
 * vendor, node_modules, .git, storage, bootstrap/cache, tests/.pest and .superpowers directories; composer.lock;
 * every CHANGELOG.md; Markdown under docs/superpowers, docs/plans, .cursor/plans and .kiro/specs
 * (dated records stay as written); any file carrying the skip-file marker above.
 *
 * Extensions: php, json, neon, md, mdc, stub (generator templates emit code).
 *
 * A file that cannot be read or rewritten is reported on stderr, the rest is still processed and
 * the exit code is 1.
 *
 * Files are read and written as raw bytes, and only when their content changed.
 */
const RENAME_PATTERN = '/Modules(\\\\+)(Core|CMS|AI|ERP|MES|SAO|Shop|CRM)(?![A-Za-z0-9_])/';

const RENAME_MARKER = 'rename-module-namespace: skip-file';

const RENAME_EXTENSIONS = ['php', 'json', 'neon', 'md', 'mdc', 'stub'];

const RENAME_SKIPPED_DIRECTORIES = ['vendor', 'node_modules', '.git', 'storage', '.superpowers'];

/**
 * tests/.pest holds Pest's shard timings, keyed by test class names Pest derives from file paths, which stay
 * under Modules/.
 */
const RENAME_SKIPPED_PATHS = ['bootstrap/cache', 'tests/.pest'];

const RENAME_RECORD_DIRECTORIES = ['docs/superpowers', 'docs/plans', '.cursor/plans', '.kiro/specs'];

/**
 * Whether a directory, given by its path relative to the directory argument, is not entered.
 */
function rename_is_skipped_directory(string $relative): bool
{
    $padded = '/' . $relative . '/';

    foreach (RENAME_SKIPPED_DIRECTORIES as $name) {
        if (str_contains($padded, '/' . $name . '/')) {
            return true;
        }
    }

    foreach (RENAME_SKIPPED_PATHS as $path) {
        if (str_contains($padded, '/' . $path . '/')) {
            return true;
        }
    }

    return false;
}

/**
 * Whether a file, given by its path relative to the directory argument, is a dated record.
 */
function rename_is_skipped_file(string $relative): bool
{
    $name = basename($relative);

    if ($name === 'composer.lock' || $name === 'CHANGELOG.md') {
        return true;
    }

    if (! in_array(pathinfo($name, PATHINFO_EXTENSION), RENAME_EXTENSIONS, true)) {
        return true;
    }

    if (in_array(pathinfo($name, PATHINFO_EXTENSION), ['md', 'mdc'], true)) {
        foreach (RENAME_RECORD_DIRECTORIES as $record) {
            if (str_contains('/' . dirname($relative) . '/', '/' . $record . '/')) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Rewrites one file. Returns the number of replacements, 0 when the file is untouched, -1 when it
 * cannot be processed (a warning naming the file goes to stderr).
 */
function rename_file(string $path, bool $dryRun): int
{
    $content = @file_get_contents($path);

    if ($content === false) {
        fwrite(STDERR, "warning: cannot read {$path}\n");

        return -1;
    }

    if (str_contains($content, RENAME_MARKER)) {
        return 0;
    }

    $count = 0;
    $result = preg_replace(RENAME_PATTERN, 'Laraplate$1$2', $content, -1, $count);

    if ($result === null) {
        fwrite(STDERR, "warning: cannot rewrite {$path}\n");

        return -1;
    }

    if ($count === 0) {
        return 0;
    }

    if (! $dryRun && @file_put_contents($path, $result) === false) {
        fwrite(STDERR, "warning: cannot write {$path}\n");

        return -1;
    }

    return $count;
}

/**
 * Walks a directory depth-first, without following symbolic links.
 *
 * @return array{files: int, replacements: int, failures: int}
 */
function rename_walk(string $root, string $relative, bool $dryRun, bool $list = false): array
{
    $totals = ['files' => 0, 'replacements' => 0, 'failures' => 0];
    $entries = scandir($relative === '' ? $root : $root . '/' . $relative) ?: [];

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $entryRelative = $relative === '' ? $entry : $relative . '/' . $entry;
        $path = $root . '/' . $entryRelative;

        if (is_link($path)) {
            continue;
        }

        if (is_dir($path)) {
            if (rename_is_skipped_directory($entryRelative)) {
                continue;
            }

            $nested = rename_walk($root, $entryRelative, $dryRun, $list);
            $totals['files'] += $nested['files'];
            $totals['replacements'] += $nested['replacements'];
            $totals['failures'] += $nested['failures'];

            continue;
        }

        if (rename_is_skipped_file($entryRelative)) {
            continue;
        }

        $replacements = rename_file($path, $dryRun);

        if ($replacements < 0) {
            $totals['failures']++;
        } elseif ($replacements > 0) {
            if ($list) {
                echo "{$path}: {$replacements}\n";
            }

            $totals['files']++;
            $totals['replacements'] += $replacements;
        }
    }

    return $totals;
}

/**
 * @param  list<string>  $argv
 */
function rename_main(array $argv): int
{
    $dryRun = false;
    $list = false;
    $directories = [];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--dry-run') {
            $dryRun = true;
        } elseif ($argument === '--list') {
            $list = true;
        } else {
            $directories[] = $argument;
        }
    }

    if ($directories === []) {
        fwrite(STDERR, "Usage: php scripts/rename-module-namespace.php [--dry-run] [--list] <directory>...\n");

        return 2;
    }

    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            fwrite(STDERR, "not a directory: {$directory}\n");

            return 1;
        }
    }

    $files = 0;
    $replacements = 0;
    $failures = 0;

    foreach ($directories as $directory) {
        $totals = rename_walk(mb_rtrim($directory, '/') === '' ? '/' : mb_rtrim($directory, '/'), '', $dryRun, $list);
        $files += $totals['files'];
        $replacements += $totals['replacements'];
        $failures += $totals['failures'];
    }

    echo "{$files} files changed, {$replacements} replacements\n";

    return $failures > 0 ? 1 : 0;
}

exit(rename_main($argv));
