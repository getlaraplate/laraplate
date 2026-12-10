<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Sanctum's stateful middleware assembles its own cookie and session stack. Running it on top of the groups
 * that already encrypt cookies and start the session started the session twice per request: the id rotated
 * and every stateful request left an orphan session behind.
 */
it('keeps the session id and one stored session on a stateful request', function (): void {
    $directory = sys_get_temp_dir() . '/laraplate-sessions-' . Str::random(8);
    File::ensureDirectoryExists($directory);
    config()->set(['session.driver' => 'file', 'session.files' => $directory]);

    Route::middleware('web')->get('/_probe', fn (): string => session()->getId());

    $referer = 'https://' . explode(',', (string) config('sanctum.stateful')[0])[0] . '/app';

    try {
        $first = $this->withHeader('Referer', $referer)->get('/_probe');
        $cookie = $first->getCookie((string) config('session.cookie'), false)->getValue();

        $second = $this->withHeader('Referer', $referer)
            ->withUnencryptedCookie((string) config('session.cookie'), $cookie)
            ->get('/_probe');

        expect($second->getContent())->toBe($first->getContent())
            ->and(count(File::files($directory)))->toBe(1);
    } finally {
        File::deleteDirectory($directory);
    }
});
