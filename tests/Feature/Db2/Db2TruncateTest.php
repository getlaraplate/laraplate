<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Support\Db2Drivers;

/*
| Db2 for LUW runs TRUNCATE ... IMMEDIATE only as the first statement of a unit of work (SQL0428N, SQLSTATE 25001):
| after a write in the same transaction it is refused, where the other servers truncate. Bare test case, so the only
| transaction is the one the test opens.
*/
it('refuses a truncate after a write in the same transaction on Db2 LUW', function (): void {
    if (! Db2Drivers::isLuw(DB::connection()->getDriverName())) {
        $this->markTestSkipped('TRUNCATE IMMEDIATE and SQLSTATE 25001 are Db2 for LUW behaviour.');
    }

    $table = 'db2_truncate_probe';
    Schema::dropIfExists($table);
    Schema::create($table, static function (Blueprint $table): void {
        $table->id();
        $table->string('label');
    });

    try {
        $thrown = null;

        try {
            DB::transaction(static function () use ($table): void {
                DB::table($table)->insert(['label' => 'inside']);
                DB::table($table)->truncate();
            });
        } catch (QueryException $exception) {
            $thrown = $exception;
        }

        expect($thrown)->toBeInstanceOf(QueryException::class)
            ->and($thrown?->errorInfo[0] ?? null)->toBe('25001')
            ->and(DB::table($table)->count())->toBe(0);
    } finally {
        Schema::dropIfExists($table);
    }
})->group('db2');
