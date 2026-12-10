<?php

declare(strict_types=1);

use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Log;

it('warns when the redis retry_after is not above the longest Horizon supervisor timeout', function (): void {
    config(['queue.connections.redis.retry_after' => 180]);
    Log::spy();

    event(new WorkerStarting('redis', 'default', new WorkerOptions));

    Log::shouldHaveReceived('warning')->once()->withArgs(
        static fn (string $message): bool => str_contains($message, 'retry_after 180') && str_contains($message, 'REDIS_QUEUE_RETRY_AFTER'),
    );
});

it('stays silent when the redis retry_after is above every supervisor timeout', function (): void {
    config(['queue.connections.redis.retry_after' => 1000]);
    Log::spy();

    event(new WorkerStarting('redis', 'default', new WorkerOptions));

    Log::shouldNotHaveReceived('warning');
});

it('stays silent for a connection that is not redis', function (): void {
    config(['queue.connections.database.retry_after' => 10]);
    Log::spy();

    event(new WorkerStarting('database', 'default', new WorkerOptions));

    Log::shouldNotHaveReceived('warning');
});
