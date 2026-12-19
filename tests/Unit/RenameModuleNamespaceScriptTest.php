<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

/**
 * The script rewrites the root namespace of the eight Laraplate modules and nothing else. Every
 * case builds a temporary tree, runs the real script against it and reads the files back.
 */
function renameScriptRun(string $arguments, string $phpOptions = ''): array
{
    $output = [];
    $code = 0;
    exec(sprintf('%s %s %s %s 2>&1', escapeshellarg(PHP_BINARY), $phpOptions, escapeshellarg(base_path('scripts/rename-module-namespace.php')), $arguments), $output, $code);

    return [$code, implode("\n", $output)];
}

function renameScriptTree(array $files): string
{
    $root = sys_get_temp_dir() . '/rename-ns-' . uniqid('', true);

    foreach ($files as $path => $content) {
        if (! is_dir(dirname($root . '/' . $path))) {
            mkdir(dirname($root . '/' . $path), 0777, true);
        }

        file_put_contents($root . '/' . $path, $content);
    }

    return $root;
}

function renameScriptRemove(string $directory): void
{
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        is_dir($directory . '/' . $entry)
            ? renameScriptRemove($directory . '/' . $entry)
            : unlink($directory . '/' . $entry);
    }

    rmdir($directory);
}

/**
 * @return array<string, string>
 */
function renameScriptUntouched(): array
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

it('rewrites the namespace root of the eight modules and leaves everything else alone', function (): void {
    $files = renameScriptUntouched() + [
        'app/User.php' => "<?php\nuse Modules\\Core\\Models\\User;\nuse Modules\\SAO\\A;\r\n",
        'composer.json' => '{"autoload": {"psr-4": {"Modules\\\\CMS\\\\": "app/"}}}',
        'phpstan.neon' => "a: Modules\\\\ERP\\\\X\n",
        'docs/guide.md' => "See Modules\\AI\\Foo.\n",
        '.cursor/rules/a.mdc' => "Modules\\MES\\X\nModules\\Shop\\Y\nModules\\CRM\\Z",
    ];
    $root = renameScriptTree($files);

    try {
        [$code, $out] = renameScriptRun(escapeshellarg($root));

        expect($code)->toBe(0)
            ->and($out)->toBe('5 files changed, 8 replacements')
            ->and(file_get_contents($root . '/app/User.php'))->toBe("<?php\nuse Laraplate\\Core\\Models\\User;\nuse Laraplate\\SAO\\A;\r\n")
            ->and(file_get_contents($root . '/composer.json'))->toBe('{"autoload": {"psr-4": {"Laraplate\\\\CMS\\\\": "app/"}}}')
            ->and(file_get_contents($root . '/phpstan.neon'))->toBe("a: Laraplate\\\\ERP\\\\X\n")
            ->and(file_get_contents($root . '/docs/guide.md'))->toBe("See Laraplate\\AI\\Foo.\n")
            ->and(file_get_contents($root . '/.cursor/rules/a.mdc'))->toBe("Laraplate\\MES\\X\nLaraplate\\Shop\\Y\nLaraplate\\CRM\\Z");

        foreach (renameScriptUntouched() as $path => $content) {
            expect(file_get_contents($root . '/' . $path))->toBe($content, $path);
        }
    } finally {
        renameScriptRemove($root);
    }
});

it('skips dated records nested under a module whether given the host root or the module itself', function (): void {
    $root = renameScriptTree([
        'Modules/Core/docs/superpowers/plans/x.md' => "Modules\\Core\\X\n",
        'Modules/Core/docs/plans/x.md' => "Modules\\Core\\X\n",
        'Modules/Core/app/A.php' => "<?php\nuse Modules\\Core\\B;\n",
    ]);

    try {
        [, $fromHost] = renameScriptRun(escapeshellarg($root) . ' --dry-run');
        [, $fromModule] = renameScriptRun(escapeshellarg($root . '/Modules/Core') . ' --dry-run');

        expect($fromHost)->toBe('1 files changed, 1 replacements')
            ->and($fromModule)->toBe('1 files changed, 1 replacements');
    } finally {
        renameScriptRemove($root);
    }
});

it('reports the same counts on --dry-run and writes nothing', function (): void {
    $root = renameScriptTree(['app/A.php' => "<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n"]);

    try {
        [$code, $out] = renameScriptRun('--dry-run ' . escapeshellarg($root));

        expect($code)->toBe(0)
            ->and($out)->toBe('1 files changed, 2 replacements')
            ->and(file_get_contents($root . '/app/A.php'))->toBe("<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n");
    } finally {
        renameScriptRemove($root);
    }
});

it('names every file it would change, with its count, when asked to list', function (): void {
    $root = renameScriptTree([
        'app/A.php' => "<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n",
        'config/b.php' => "<?php\nuse Modules\\ERP\\C;\n",
        'app/Clean.php' => "<?php\nuse App\\D;\n",
    ]);

    try {
        [$code, $out] = renameScriptRun('--dry-run --list ' . escapeshellarg($root));

        expect($code)->toBe(0)
            ->and(explode("\n", $out))->toBe([
                $root . '/app/A.php: 2',
                $root . '/config/b.php: 1',
                '2 files changed, 3 replacements',
            ])
            ->and(file_get_contents($root . '/app/A.php'))->toBe("<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n");
    } finally {
        renameScriptRemove($root);
    }
});

it('changes nothing on a second run', function (): void {
    $root = renameScriptTree(['app/A.php' => "<?php\nuse Modules\\Core\\A;\n"]);

    try {
        renameScriptRun(escapeshellarg($root));
        [$code, $out] = renameScriptRun(escapeshellarg($root));

        expect($code)->toBe(0)->and($out)->toBe('0 files changed, 0 replacements');
    } finally {
        renameScriptRemove($root);
    }
});

it('accepts several directories and fails on one that does not exist', function (): void {
    $first = renameScriptTree(['A.php' => "<?php\nuse Modules\\Core\\A;\n"]);
    $second = renameScriptTree(['B.php' => "<?php\nuse Modules\\CRM\\B;\n"]);

    try {
        [$code, $out] = renameScriptRun(escapeshellarg($first) . ' ' . escapeshellarg($second));
        [$missingCode, $missingOut] = renameScriptRun(escapeshellarg($first . '-missing'));

        expect($code)->toBe(0)
            ->and($out)->toBe('2 files changed, 2 replacements')
            ->and($missingCode)->not->toBe(0)
            ->and($missingOut)->toContain('not a directory');
    } finally {
        renameScriptRemove($first);
        renameScriptRemove($second);
    }
});

it('rewrites generator stubs', function (): void {
    $root = renameScriptTree(['stubs/provider.stub' => "<?php\nuse Modules\\Core\\Providers\\P;\n"]);

    try {
        [$code, $out] = renameScriptRun(escapeshellarg($root));

        expect($code)->toBe(0)
            ->and($out)->toBe('1 files changed, 1 replacements')
            ->and(file_get_contents($root . '/stubs/provider.stub'))->toBe("<?php\nuse Laraplate\\Core\\Providers\\P;\n");
    } finally {
        renameScriptRemove($root);
    }
});

it('warns about an unreadable file, processes the rest and exits non-zero', function (): void {
    $root = renameScriptTree([
        'a/Locked.php' => "<?php\nuse Modules\\Core\\A;\n",
        'b/Fine.php' => "<?php\nuse Modules\\Core\\B;\n",
    ]);
    chmod($root . '/a/Locked.php', 0000);

    try {
        [$code, $out] = renameScriptRun(escapeshellarg($root));

        expect($code)->toBe(1)
            ->and($out)->toContain('warning: cannot read ' . $root . '/a/Locked.php')
            ->and($out)->toContain('1 files changed, 1 replacements')
            ->and(file_get_contents($root . '/b/Fine.php'))->toBe("<?php\nuse Laraplate\\Core\\B;\n");
    } finally {
        chmod($root . '/a/Locked.php', 0644);
        renameScriptRemove($root);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'root can read any file, so the file stays readable');

it('warns when the regular expression engine fails on a file, processes the rest and exits non-zero', function (): void {
    $root = renameScriptTree([
        'a/Big.php' => "<?php\n" . str_repeat("use Modules\\Core\\X;\n", 50),
        'b/Small.php' => "<?php\nuse Modules\\Core\\Y;\n",
    ]);

    try {
        [$code, $out] = renameScriptRun(escapeshellarg($root), '-d pcre.backtrack_limit=1 -d pcre.jit=0');

        expect($code)->toBe(1)
            ->and($out)->toContain('warning: cannot rewrite ' . $root . '/a/Big.php')
            ->and($out)->toContain('files changed');
    } finally {
        renameScriptRemove($root);
    }
});

it('warns when a file cannot be written, processes the rest and prints the summary', function (): void {
    $root = renameScriptTree([
        'a/Locked.php' => "<?php\nuse Modules\\Core\\A;\n",
        'b/Fine.php' => "<?php\nuse Modules\\Core\\B;\n",
    ]);
    chmod($root . '/a/Locked.php', 0444);

    try {
        [$code, $out] = renameScriptRun(escapeshellarg($root));

        expect($code)->toBe(1)
            ->and($out)->toContain('warning: cannot write ' . $root . '/a/Locked.php')
            ->and($out)->toContain('1 files changed, 1 replacements')
            ->and(file_get_contents($root . '/b/Fine.php'))->toBe("<?php\nuse Laraplate\\Core\\B;\n");
    } finally {
        renameScriptRemove($root);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'root can write any file, so the write never fails');
