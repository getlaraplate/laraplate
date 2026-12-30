<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/*
 * The CI the repository runs, read from .github/workflows. GitHub is the only place these files run, and a mistake
 * there shows only after a push, so the shape the maintainer asked for is held here: every workflow runs on every
 * branch with a read-only token, every database connection Core configures has a server in CI with both proofs, and
 * the follow-up fixes of bootstrap Task 17 stay in place.
 */

/**
 * The workflows this repository owns. cla.yml calls the organisation's shared workflow, which needs write access to
 * comment on pull requests, and runs on its own events.
 *
 * @return array<string, array<string, mixed>>
 */
function ci_workflows(): array
{
    $workflows = [];

    foreach (glob(base_path('.github/workflows/*.yml')) ?: [] as $file) {
        if (basename($file) !== 'cla.yml') {
            $workflows[basename($file)] = Yaml::parseFile($file);
        }
    }

    ksort($workflows);

    return $workflows;
}

/**
 * Every step of every job of a workflow.
 *
 * @param  array<string, mixed>  $workflow
 * @return list<array<string, mixed>>
 */
function ci_steps(array $workflow): array
{
    $steps = [];

    foreach ($workflow['jobs'] as $job) {
        foreach ($job['steps'] as $step) {
            $steps[] = $step;
        }
    }

    return $steps;
}

it('reads the four workflows of the repository', function (): void {
    expect(array_keys(ci_workflows()))->toBe(['db2-luw.yml', 'engines.yml', 'fresh-app.yml', 'laravel.yml']);
});

it('runs every workflow on a push to any branch and on every pull request', function (): void {
    foreach (ci_workflows() as $name => $workflow) {
        expect(array_keys($workflow['on']))->toBe(['push', 'pull_request'], $name)
            ->and($workflow['on']['push'])->toBeNull($name)
            ->and($workflow['on']['pull_request'])->toBeNull($name);
    }
});

it('gives every workflow a token that can only read the repository', function (): void {
    foreach (ci_workflows() as $name => $workflow) {
        expect($workflow['permissions'] ?? null)->toBe(['contents' => 'read'], $name);
    }
});

it('pins every third-party action by commit and setup-php to one commit everywhere', function (): void {
    $setupPhp = [];

    foreach (ci_workflows() as $name => $workflow) {
        foreach (ci_steps($workflow) as $step) {
            $uses = $step['uses'] ?? null;

            if (! is_string($uses) || str_starts_with($uses, 'actions/')) {
                continue;
            }

            expect($uses)->toMatch('/@[0-9a-f]{40}$/', $name . ': ' . $uses);

            if (str_starts_with($uses, 'shivammathur/setup-php@')) {
                $setupPhp[] = $uses;
            }
        }
    }

    expect(array_values(array_unique($setupPhp)))->toHaveCount(1);
});

it('caches the Composer downloads before every install', function (): void {
    foreach (ci_workflows() as $name => $workflow) {
        foreach ($workflow['jobs'] as $id => $job) {
            $cached = false;

            foreach ($job['steps'] as $step) {
                if (str_starts_with((string) ($step['uses'] ?? ''), 'actions/cache@')) {
                    expect($step['with']['path'])->toBe('${{ steps.composer-cache.outputs.dir }}', "{$name} {$id}");
                    $cached = true;
                }

                if (preg_match('/composer (install|require)|fresh-app\/build\.sh/', (string) ($step['run'] ?? '')) === 1) {
                    expect($cached)->toBeTrue("{$name} {$id}: \"" . ($step['name'] ?? '') . '" runs Composer before the cache is restored.');
                }
            }
        }
    }
});

it('maps each service port on the runner to the same port, in two parts', function (): void {
    foreach (ci_workflows() as $name => $workflow) {
        foreach ($workflow['jobs'] as $id => $job) {
            foreach ($job['services'] ?? [] as $service) {
                foreach ($service['ports'] ?? [] as $port) {
                    expect($port)->toBe('${{ matrix.port }}:${{ matrix.port }}', "{$name} {$id}");
                }

                expect($service['options'] ?? '')->toContain('--health-cmd');
            }
        }
    }
});

it('runs both proofs on a server for every database connection the host and Core configure', function (): void {
    $connections = array_keys(config('database.connections'));
    $engines = ci_workflows()['engines.yml']['jobs']['engines']['strategy']['matrix'];
    $covered = [
        ...$engines['engine'],
        // The host suite and the fresh applications run on SQLite in laravel.yml and fresh-app.yml.
        'sqlite',
        ci_workflows()['db2-luw.yml']['jobs']['db2-luw']['env']['DB_CONNECTION'],
    ];

    expect($engines['proof'])->toBe(['engines-group', 'fresh-app', 'existing-db'])
        ->and(ci_workflows()['db2-luw.yml']['jobs']['db2-luw']['strategy']['matrix']['proof'])->toBe(['db2-group', 'engines-group', 'fresh-app'])
        // Db2 for IBM i has no container image: only the connection settings are tested, in tests/Unit.
        ->and(array_values(array_diff($connections, $covered)))->toBe(['db2'])
        ->and(array_values(array_diff($covered, $connections)))->toBe([]);

    foreach (array_filter($engines['include'], static fn (array $entry): bool => isset($entry['engine'])) as $engine) {
        expect($engine)->toHaveKeys(['image', 'port', 'username', 'password', 'extension', 'health']);
    }
});

it('installs on an existing database on every server, with some of the modules', function (): void {
    $workflow = ci_workflows()['engines.yml'];
    $matrix = $workflow['jobs']['engines']['strategy']['matrix'];
    $runs = implode("\n", array_column(ci_steps($workflow), 'run'));

    expect($matrix)->not->toHaveKey('exclude')
        ->and(array_values(array_filter($matrix['include'], static fn (array $entry): bool => ! isset($entry['engine']))))
        ->toBe([['proof' => 'existing-db', 'build_flags' => '--modules=cms,sao', 'check_flags' => '--existing-db=$HOST_SNAPSHOT --modules=cms,sao']])
        ->and($runs)->toContain('bash scripts/fresh-app/host-database.sh "$HOST_SNAPSHOT"')
        ->toContain('bash scripts/fresh-app/build.sh "$FRESH_APP" ${{ matrix.build_flags }}')
        ->toContain('php scripts/fresh-app/checks.php "$FRESH_APP" --all ${{ matrix.check_flags }}');
});

it('keys the Composer cache of the engines on the engine', function (): void {
    foreach (ci_steps(ci_workflows()['engines.yml']) as $step) {
        if (str_starts_with((string) ($step['uses'] ?? ''), 'actions/cache@')) {
            expect($step['with']['key'])->toStartWith('${{ runner.os }}-composer-${{ matrix.engine }}-${{ matrix.proof }}-');
        }
    }
});

it('runs Oracle on the image that has Oracle Text', function (): void {
    $oracle = array_values(array_filter(
        ci_workflows()['engines.yml']['jobs']['engines']['strategy']['matrix']['include'],
        static fn (array $entry): bool => ($entry['engine'] ?? null) === 'oracle',
    ));

    expect($oracle[0]['image'])->toBe('gvenzl/oracle-free:23-faststart');
});

it('checks the PostgreSQL service over TCP, not through the socket the init-time server answers on', function (): void {
    $pgsql = array_values(array_filter(
        ci_workflows()['engines.yml']['jobs']['engines']['strategy']['matrix']['include'],
        static fn (array $entry): bool => ($entry['engine'] ?? null) === 'pgsql',
    ));

    expect($pgsql[0]['health'])->toBe('pg_isready -h 127.0.0.1 -U laraplate -d laraplate');
});

it('cancels the older run of a workflow on the same branch, never a run of master, and bounds every job in time', function (): void {
    foreach (ci_workflows() as $name => $workflow) {
        expect($workflow['concurrency'] ?? null)->toBe(['group' => '${{ github.workflow }}-${{ github.ref }}', 'cancel-in-progress' => "\${{ github.ref != 'refs/heads/master' }}"], $name);

        foreach ($workflow['jobs'] as $id => $job) {
            expect(array_key_exists('timeout-minutes', $job))->toBeTrue("{$name} {$id} has no timeout-minutes.");
        }
    }

    expect(ci_workflows()['db2-luw.yml']['jobs']['db2-luw']['timeout-minutes'])->toBe("\${{ matrix.proof == 'engines-group' && 300 || 120 }}");
});

it('uses the current major of checkout and cache', function (): void {
    foreach (ci_workflows() as $name => $workflow) {
        foreach (ci_steps($workflow) as $step) {
            $uses = (string) ($step['uses'] ?? '');

            if (str_starts_with($uses, 'actions/checkout@')) {
                expect($uses)->toBe('actions/checkout@v7', $name);
            }

            if (str_starts_with($uses, 'actions/cache@')) {
                expect($uses)->toBe('actions/cache@v6', $name);
            }
        }
    }
});

it('runs the engines group of the host suite on every server', function (): void {
    $runs = static fn (string $workflow): array => array_values(array_filter(
        ci_steps(ci_workflows()[$workflow]),
        static fn (array $step): bool => str_contains((string) ($step['run'] ?? ''), '--group=engines'),
    ));

    expect($runs('engines.yml'))->toHaveCount(1)
        ->and($runs('engines.yml')[0]['run'])->toBe('vendor/bin/pest -c phpunit.engines.xml --group=engines')
        ->and($runs('db2-luw.yml'))->toHaveCount(1)
        ->and($runs('db2-luw.yml')[0]['run'])->toBe('vendor/bin/pest -c phpunit.db2.xml --group=engines');
});

it('builds the fresh application on SQLite in three scenarios, one on a database the host migrated', function (): void {
    $workflow = ci_workflows()['fresh-app.yml'];
    $include = $workflow['jobs']['fresh-app']['strategy']['matrix']['include'];
    $runs = implode("\n", array_column(ci_steps($workflow), 'run'));

    expect(array_column($include, 'build_flags', 'scenario'))->toBe(['clean' => '', 'own-user' => '--own-user', 'existing-db' => '--modules=cms,sao'])
        ->and(array_column($include, 'check_flags', 'scenario'))->toBe(['clean' => '', 'own-user' => '--own-user', 'existing-db' => '--existing-db=$HOST_SNAPSHOT --modules=cms,sao'])
        ->and($runs)->toContain('scripts/fresh-app/host-database.sh "$HOST_SNAPSHOT"')
        ->toContain('echo "DB_DATABASE=$RUNNER_TEMP/host.sqlite" >> "$GITHUB_ENV"');
});

it('installs from GitHub on a push to master and never on a pull request', function (): void {
    $workflow = ci_workflows()['fresh-app.yml'];
    $job = $workflow['jobs']['fresh-app-vcs'];
    $runs = implode("\n", array_column($job['steps'], 'run'));

    expect($job['if'])->toBe("\${{ github.event_name == 'push' && github.ref == 'refs/heads/master' }}")
        ->and($runs)->toContain('bash scripts/fresh-app/build.sh "$FRESH_APP" --from=vcs')
        ->toContain('php scripts/fresh-app/checks.php "$FRESH_APP" --all')
        ->and(array_keys($workflow['on']))->toBe(['push', 'pull_request']);
});

it('checks the disabled panel even when the checks before it failed', function (): void {
    $steps = array_values(array_filter(
        ci_steps(ci_workflows()['fresh-app.yml']),
        static fn (array $step): bool => str_contains((string) ($step['run'] ?? ''), '--panel-disabled'),
    ));

    expect($steps)->toHaveCount(1)
        ->and($steps[0]['if'])->toBe("\${{ !cancelled() && matrix.scenario == 'clean' }}");
});

it('runs the rewrite of the stored class names of the namespace upgrade in the engines group', function (): void {
    foreach ([
        'Modules/Core/tests/Integration/Database/StoredClassNameRewriterTest.php',
        'Modules/Core/tests/Integration/Migrations/RenameStoredCoreClassNamesMigrationTest.php',
        'Modules/CMS/tests/Integration/Migrations/RenameStoredCmsClassNamesMigrationTest.php',
        'Modules/ERP/tests/Integration/Migrations/RenameStoredErpClassNamesMigrationTest.php',
    ] as $file) {
        expect((string) file_get_contents(base_path($file)))->toMatch("/^uses\\([^;]*\\)->group\\([^)]*'engines'/m", $file);
    }
});
