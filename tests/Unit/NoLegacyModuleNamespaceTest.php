<?php

declare(strict_types=1);

/*
 * No living file of the host or of its modules still names a Laraplate module under the old root.
 *
 * The rules are the rename script's own: the test runs it in dry-run mode over the project root, so the files it
 * walks, the files it skips (dated records, changelogs, the lock file, vendor, the skip-file marker) and the pattern
 * it matches cannot drift from the script. It must find nothing left to rewrite; --list makes a failure name each
 * file it would change.
 */
it('leaves no Laraplate module under the old namespace root', function (): void {
    $output = [];
    $code = 0;
    exec(sprintf(
        '%s %s --dry-run --list %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(base_path('scripts/rename-module-namespace.php')),
        escapeshellarg(base_path()),
    ), $output, $code);

    expect(implode("\n", $output))->toBe('0 files changed, 0 replacements')
        ->and($code)->toBe(0);
});
