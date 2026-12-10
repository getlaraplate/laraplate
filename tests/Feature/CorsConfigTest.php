<?php

declare(strict_types=1);

use Filament\Facades\Filament;

it('caches CORS preflight responses for two hours', function (): void {
    expect(config('cors.max_age'))->toBe(7200);
});

it('polls database notifications every 60 seconds in the admin panel', function (): void {
    expect(Filament::getPanel('admin')->getDatabaseNotificationsPollingInterval())->toBe('60s');
});
