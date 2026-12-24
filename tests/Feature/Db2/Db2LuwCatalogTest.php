<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Support\Db2Drivers;
use Tests\Support\Db2TestDatabase;

/*
| What migrate:fresh leaves in the Db2 for LUW catalog. Dropping a table leaves its triggers in SYSCAT.TRIGGERS as
| inoperative (VALID = 'X') instead of dropping them, so a fresh run must find none; and every table of the schema
| must be one the migrations created, so a table left over from an earlier run or a test is dropped too. It rebuilds
| the schema itself, so it runs under the bare application test case, like Db2MigrateFreshTest.
*/
it('leaves only valid triggers and migrated tables in the Db2 LUW catalog after migrate:fresh', function (): void {
    $connection = DB::connection();

    if (! Db2Drivers::isLuw($connection->getDriverName())) {
        $this->markTestSkipped('Reads the Db2 for LUW SYSCAT catalog.');
    }

    $stray = 'db2_catalog_stray_probe';
    Schema::dropIfExists($stray);
    Schema::create($stray, static function (Blueprint $table): void {
        $table->id();
    });

    /** @var list<string> $created */
    $created = [];
    Event::listen(QueryExecuted::class, static function (QueryExecuted $query) use (&$created): void {
        if (preg_match('/^\s*create\s+table\s+(?:"?\w+"?\.)?"?(\w+)"?/i', $query->sql, $match) === 1) {
            $created[] = mb_strtoupper($match[1]);
        }
    });

    RefreshDatabaseState::$migrated = true;

    try {
        $exit_code = Artisan::call('migrate:fresh', ['--force' => true, '--no-interaction' => true]);
    } finally {
        Db2TestDatabase::forgetRefreshedDatabase();
    }

    $schema = mb_strtoupper((string) $connection->getConfig('schema'));
    $invalid_triggers = (int) $connection->scalar('select count(*) from syscat.triggers where trigschema = ? and valid <> ?', [$schema, 'Y']);
    $tables = array_map(
        static fn (object $row): string => mb_trim((string) $row->tabname),
        $connection->select('select tabname from syscat.tables where tabschema = ? and type = ?', [$schema, 'T']),
    );

    expect($exit_code)->toBe(0)
        ->and($invalid_triggers)->toBe(0)
        ->and($tables)->not->toContain(mb_strtoupper($stray))
        ->and(array_values(array_diff($tables, $created)))->toBe([]);
})->group('db2');
