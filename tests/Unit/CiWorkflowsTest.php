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

    expect($engines['proof'])->toBe(['engines-group', 'fresh-app'])
        ->and(ci_workflows()['db2-luw.yml']['jobs']['db2-luw']['strategy']['matrix']['proof'])->toBe(['db2-group', 'fresh-app'])
        // Db2 for IBM i has no container image: only the connection settings are tested, in tests/Unit.
        ->and(array_values(array_diff($connections, $covered)))->toBe(['db2'])
        ->and(array_values(array_diff($covered, $connections)))->toBe([]);

    foreach ($engines['include'] as $engine) {
        expect($engine)->toHaveKeys(['image', 'port', 'username', 'password', 'extension', 'health']);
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
    $scenarios = array_column($workflow['jobs']['fresh-app']['strategy']['matrix']['include'], 'flags', 'scenario');

    expect($scenarios)->toBe(['clean' => '', 'own-user' => '--own-user', 'existing-db' => '--existing-db=$HOST_DATABASE'])
        ->and(implode("\n", array_column(ci_steps($workflow), 'run')))->toContain('scripts/fresh-app/host-database.sh "$HOST_DATABASE"');
});

it('checks the disabled panel even when the checks before it failed', function (): void {
    $steps = array_values(array_filter(
        ci_steps(ci_workflows()['fresh-app.yml']),
        static fn (array $step): bool => str_contains((string) ($step['run'] ?? ''), '--panel-disabled'),
    ));

    expect($steps)->toHaveCount(1)
        ->and($steps[0]['if'])->toBe("\${{ !cancelled() && matrix.scenario == 'clean' }}");
});
