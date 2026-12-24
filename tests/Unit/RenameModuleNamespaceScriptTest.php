<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Tests\Support\RenameScriptSandbox;

/*
 * The script rewrites the root namespace of the eight Laraplate modules and nothing else. Every
 * case builds a temporary tree, runs the real script against it and reads the files back.
 */

it('rewrites the namespace root of the eight modules and leaves everything else alone', function (): void {
    $files = RenameScriptSandbox::untouched() + [
        'app/User.php' => "<?php\nuse Modules\\Core\\Models\\User;\nuse Modules\\SAO\\A;\r\n",
        'composer.json' => '{"autoload": {"psr-4": {"Modules\\\\CMS\\\\": "app/"}}}',
        'phpstan.neon' => "a: Modules\\\\ERP\\\\X\n",
        'docs/guide.md' => "See Modules\\AI\\Foo.\n",
        '.cursor/rules/a.mdc' => "Modules\\MES\\X\nModules\\Shop\\Y\nModules\\CRM\\Z",
    ];
    $root = RenameScriptSandbox::tree($files);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root));

        expect($code)->toBe(0)
            ->and($out)->toBe('5 files changed, 8 replacements')
            ->and(file_get_contents($root . '/app/User.php'))->toBe("<?php\nuse Laraplate\\Core\\Models\\User;\nuse Laraplate\\SAO\\A;\r\n")
            ->and(file_get_contents($root . '/composer.json'))->toBe('{"autoload": {"psr-4": {"Laraplate\\\\CMS\\\\": "app/"}}}')
            ->and(file_get_contents($root . '/phpstan.neon'))->toBe("a: Laraplate\\\\ERP\\\\X\n")
            ->and(file_get_contents($root . '/docs/guide.md'))->toBe("See Laraplate\\AI\\Foo.\n")
            ->and(file_get_contents($root . '/.cursor/rules/a.mdc'))->toBe("Laraplate\\MES\\X\nLaraplate\\Shop\\Y\nLaraplate\\CRM\\Z");

        foreach (RenameScriptSandbox::untouched() as $path => $content) {
            expect(file_get_contents($root . '/' . $path))->toBe($content, $path);
        }
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('skips dated records nested under a module whether given the host root or the module itself', function (): void {
    $root = RenameScriptSandbox::tree([
        'Modules/Core/docs/superpowers/plans/x.md' => "Modules\\Core\\X\n",
        'Modules/Core/docs/plans/x.md' => "Modules\\Core\\X\n",
        'Modules/Core/app/A.php' => "<?php\nuse Modules\\Core\\B;\n",
    ]);

    try {
        [, $fromHost] = RenameScriptSandbox::run(escapeshellarg($root) . ' --dry-run');
        [, $fromModule] = RenameScriptSandbox::run(escapeshellarg($root . '/Modules/Core') . ' --dry-run');

        expect($fromHost)->toBe('1 files changed, 1 replacements')
            ->and($fromModule)->toBe('1 files changed, 1 replacements');
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('reports the same counts on --dry-run and writes nothing', function (): void {
    $root = RenameScriptSandbox::tree(['app/A.php' => "<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n"]);

    try {
        [$code, $out] = RenameScriptSandbox::run('--dry-run ' . escapeshellarg($root));

        expect($code)->toBe(0)
            ->and($out)->toBe('1 files changed, 2 replacements')
            ->and(file_get_contents($root . '/app/A.php'))->toBe("<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n");
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('names every file it would change, with its count, when asked to list', function (): void {
    $root = RenameScriptSandbox::tree([
        'app/A.php' => "<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n",
        'config/b.php' => "<?php\nuse Modules\\ERP\\C;\n",
        'app/Clean.php' => "<?php\nuse App\\D;\n",
    ]);

    try {
        [$code, $out] = RenameScriptSandbox::run('--dry-run --list ' . escapeshellarg($root));

        expect($code)->toBe(0)
            ->and(explode("\n", $out))->toBe([
                $root . '/app/A.php: 2',
                $root . '/config/b.php: 1',
                '2 files changed, 3 replacements',
            ])
            ->and(file_get_contents($root . '/app/A.php'))->toBe("<?php\nuse Modules\\Core\\A;\nuse Modules\\CMS\\B;\n");
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('changes nothing on a second run', function (): void {
    $root = RenameScriptSandbox::tree(['app/A.php' => "<?php\nuse Modules\\Core\\A;\n"]);

    try {
        RenameScriptSandbox::run(escapeshellarg($root));
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root));

        expect($code)->toBe(0)->and($out)->toBe('0 files changed, 0 replacements');
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('accepts several directories and fails on one that does not exist', function (): void {
    $first = RenameScriptSandbox::tree(['A.php' => "<?php\nuse Modules\\Core\\A;\n"]);
    $second = RenameScriptSandbox::tree(['B.php' => "<?php\nuse Modules\\CRM\\B;\n"]);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($first) . ' ' . escapeshellarg($second));
        [$missingCode, $missingOut] = RenameScriptSandbox::run(escapeshellarg($first . '-missing'));

        expect($code)->toBe(0)
            ->and($out)->toBe('2 files changed, 2 replacements')
            ->and($missingCode)->not->toBe(0)
            ->and($missingOut)->toContain('not a directory');
    } finally {
        RenameScriptSandbox::remove($first);
        RenameScriptSandbox::remove($second);
    }
});

it('rewrites generator stubs', function (): void {
    $root = RenameScriptSandbox::tree(['stubs/provider.stub' => "<?php\nuse Modules\\Core\\Providers\\P;\n"]);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root));

        expect($code)->toBe(0)
            ->and($out)->toBe('1 files changed, 1 replacements')
            ->and(file_get_contents($root . '/stubs/provider.stub'))->toBe("<?php\nuse Laraplate\\Core\\Providers\\P;\n");
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('warns about an unreadable file, processes the rest and exits non-zero', function (): void {
    $root = RenameScriptSandbox::tree([
        'a/Locked.php' => "<?php\nuse Modules\\Core\\A;\n",
        'b/Fine.php' => "<?php\nuse Modules\\Core\\B;\n",
    ]);
    chmod($root . '/a/Locked.php', 0000);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root));

        expect($code)->toBe(1)
            ->and($out)->toContain('warning: cannot read ' . $root . '/a/Locked.php')
            ->and($out)->toContain('1 files changed, 1 replacements')
            ->and(file_get_contents($root . '/b/Fine.php'))->toBe("<?php\nuse Laraplate\\Core\\B;\n");
    } finally {
        chmod($root . '/a/Locked.php', 0644);
        RenameScriptSandbox::remove($root);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'root can read any file, so the file stays readable');

it('warns when the regular expression engine fails on a file, processes the rest and exits non-zero', function (): void {
    $root = RenameScriptSandbox::tree([
        'a/Big.php' => "<?php\n" . str_repeat("use Modules\\Core\\X;\n", 50),
        'b/Small.php' => "<?php\nuse Modules\\Core\\Y;\n",
    ]);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root), '-d pcre.backtrack_limit=1 -d pcre.jit=0');

        expect($code)->toBe(1)
            ->and($out)->toContain('warning: cannot rewrite ' . $root . '/a/Big.php')
            ->and($out)->toContain('files changed');
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('warns when a file cannot be written, processes the rest and prints the summary', function (): void {
    $root = RenameScriptSandbox::tree([
        'a/Locked.php' => "<?php\nuse Modules\\Core\\A;\n",
        'b/Fine.php' => "<?php\nuse Modules\\Core\\B;\n",
    ]);
    chmod($root . '/a/Locked.php', 0444);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root));

        expect($code)->toBe(1)
            ->and($out)->toContain('warning: cannot write ' . $root . '/a/Locked.php')
            ->and($out)->toContain('1 files changed, 1 replacements')
            ->and(file_get_contents($root . '/b/Fine.php'))->toBe("<?php\nuse Laraplate\\Core\\B;\n");
    } finally {
        RenameScriptSandbox::remove($root);
    }
})->skip(fn (): bool => posix_geteuid() === 0, 'root can write any file, so the write never fails');

it('honours the skip-file marker only in the header of a file', function (): void {
    $body = "use Modules\\Core\\Models\\User;\n";
    $root = RenameScriptSandbox::tree([
        'app/Top.php' => "<?php\n\ndeclare(strict_types=1);\n\n// rename-module-namespace: skip-file\n" . $body,
        'app/LastHeaderLine.php' => "<?php\n" . str_repeat("//\n", 18) . "// rename-module-namespace: skip-file\n" . $body,
        'app/Mentioned.php' => "<?php\n" . str_repeat("//\n", 19) . $body . "\$doc = 'a file with rename-module-namespace: skip-file is skipped';\n",
        'docs/guide.md' => "<!-- rename-module-namespace: skip-file -->\n\nModules\\Core\\X\n",
    ]);

    try {
        [$code, $out] = RenameScriptSandbox::run('--list ' . escapeshellarg($root));

        expect($code)->toBe(0)
            ->and(explode("\n", $out))->toBe([$root . '/app/Mentioned.php: 1', '1 files changed, 1 replacements'])
            ->and(file_get_contents($root . '/app/Top.php'))->toContain('Modules\\Core')
            ->and(file_get_contents($root . '/app/LastHeaderLine.php'))->toContain('Modules\\Core')
            ->and(file_get_contents($root . '/docs/guide.md'))->toContain('Modules\\Core');
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('rewrites the quadruple backslash form of JSON nested in JSON', function (): void {
    $root = RenameScriptSandbox::tree(['config/nested.json' => '{"filters": "{\\"morph\\": \\"Modules\\\\\\\\Core\\\\\\\\Models\\\\\\\\User\\"}"}']);

    try {
        [$code, $out] = RenameScriptSandbox::run(escapeshellarg($root));
        $rewritten = (string) file_get_contents($root . '/config/nested.json');

        expect($code)->toBe(0)
            ->and($out)->toBe('1 files changed, 1 replacements')
            ->and($rewritten)->toBe('{"filters": "{\\"morph\\": \\"Laraplate\\\\\\\\Core\\\\\\\\Models\\\\\\\\User\\"}"}')
            ->and(json_decode((string) json_decode($rewritten, true)['filters'], true)['morph'])->toBe('Laraplate\\Core\\Models\\User');
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('skips vendor, node_modules and storage only at a scanned root and at a module root', function (): void {
    $file = "<?php\nuse Modules\\Core\\A;\n";
    $root = RenameScriptSandbox::tree([
        'vendor/a/A.php' => $file,
        'node_modules/a/A.php' => $file,
        'storage/a/A.php' => $file,
        'Modules/Core/vendor/a/A.php' => $file,
        'Modules/Core/node_modules/a/A.php' => $file,
        'Modules/Core/storage/a/A.php' => $file,
        'app/Storage/A.php' => $file,
        'app/storage/A.php' => $file,
        'app/Vendor/A.php' => $file,
        'Modules/Core/app/vendor/A.php' => $file,
        'resources/node_modules/A.php' => $file,
    ]);

    try {
        [$fromHost] = [RenameScriptSandbox::run('--dry-run --list ' . escapeshellarg($root))[1]];
        [$fromModule] = [RenameScriptSandbox::run('--dry-run --list ' . escapeshellarg($root . '/Modules/Core'))[1]];

        expect(explode("\n", $fromHost))->toBe([
            $root . '/Modules/Core/app/vendor/A.php: 1',
            $root . '/app/Storage/A.php: 1',
            $root . '/app/Vendor/A.php: 1',
            $root . '/app/storage/A.php: 1',
            $root . '/resources/node_modules/A.php: 1',
            '5 files changed, 5 replacements',
        ])
            ->and(explode("\n", $fromModule))->toBe([
                $root . '/Modules/Core/app/vendor/A.php: 1',
                '1 files changed, 1 replacements',
            ]);
    } finally {
        RenameScriptSandbox::remove($root);
    }
});

it('reads a directory whose name is not valid UTF-8, given with a trailing slash', function (): void {
    $root = RenameScriptSandbox::tree(["dir-\xff\xfe/A.php" => "<?php\nuse Modules\\Core\\A;\n"]);

    try {
        [$code, $out] = RenameScriptSandbox::run('--dry-run ' . RenameScriptSandbox::shellArgument($root . "/dir-\xff\xfe/"));

        expect($code)->toBe(0)->and($out)->toBe('1 files changed, 1 replacements');
    } finally {
        RenameScriptSandbox::remove($root);
    }
});
