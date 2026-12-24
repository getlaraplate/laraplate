<?php

declare(strict_types=1);

/**
 * fresh-app snapshot: write what an install on the database of an application must leave as it was.
 *
 * Usage: php scripts/fresh-app/snapshot.php <application-dir> <snapshot-file>
 *
 * Boots the application in <application-dir> and writes the snapshot of its default connection to <snapshot-file>
 * as JSON: the rows of `migrations`, the modules table, the usernames, and the schema of the users and modules
 * tables (see FreshApp\database_snapshot()). host-database.sh takes it on the development host's database, and
 * `checks.php --existing-db=<snapshot-file>` compares the application's database with it after the install. It
 * fails when the database is not a fair test (FreshApp\fixture_problems()).
 */

use function FreshApp\database_snapshot;
use function FreshApp\fixture_problems;
use function FreshApp\write_snapshot;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/support.php';

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/fresh-app/snapshot.php <application-dir> <snapshot-file>\n");

    exit(2);
}

$base = realpath($argv[1]);

if ($base === false || ! is_file($base . '/vendor/autoload.php') || ! is_file($base . '/bootstrap/app.php')) {
    fwrite(STDERR, sprintf("Not a Laravel application with its dependencies installed: %s\n", $argv[1]));

    exit(2);
}

$file = $argv[2];

chdir($base);

require $base . '/vendor/autoload.php';

/** @var Application $app */
$app = require $base . '/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

$connection = DB::connection();

if (! $connection instanceof Connection) {
    fwrite(STDERR, sprintf("The default connection is a %s, not an Illuminate\\Database\\Connection.\n", $connection::class));

    exit(1);
}

$snapshot = database_snapshot($connection);
$problems = fixture_problems($snapshot);

if ($problems !== []) {
    fwrite(STDERR, sprintf("The database of %s is not a fair test of an install on a live database:\n  %s\n", $base, implode("\n  ", $problems)));

    exit(1);
}

write_snapshot($file, $snapshot);

fwrite(STDOUT, sprintf(
    "Wrote %s: %d migrations, %d modules rows, %d users.\n",
    $file,
    count($snapshot['migrations']),
    count($snapshot['modules']),
    count($snapshot['usernames']),
));
