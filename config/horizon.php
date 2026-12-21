<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [
    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'admin/health/horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug((string) env('APP_NAME', 'laravel'), '_') . '_horizon:',
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    /*
    |--------------------------------------------------------------------------
    | Silenced Jobs
    |--------------------------------------------------------------------------
    |
    | Silencing a job will instruct Horizon to not place the job in the list
    | of completed jobs within the Horizon dashboard. This setting may be
    | used to fully remove any noisy jobs from the completed jobs list.
    |
    */

    'silenced' => [
        // App\Jobs\ExampleJob::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => env('HORIZON_MEMORY_LIMIT', 64),

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-embeddings' => [
            'connection' => 'redis',
            'queue' => ['embeddings'],
            'balance' => 'simple',
            'processes' => 3,
            'tries' => 3,
        ],
        'supervisor-indexing' => [
            'connection' => 'redis',
            'queue' => ['indexing'],
            'balance' => 'simple',
            'processes' => 5,
            'tries' => 3,
        ],
        // The embedding model switch job (Laraplate\AI SwitchEmbeddingModelJob): one run at a time,
        // a run may take up to 900 s. It writes no document, but its corpus walks, the pgvector
        // index build and the activation's row delete grow with the corpus and are not timed. The
        // redis connection's retry_after (REDIS_QUEUE_RETRY_AFTER) must be at least 1000, above
        // this timeout, or that run is handed out a second time.
        'supervisor-embeddings-switch' => [
            'connection' => 'redis',
            'queue' => ['embeddings-switch'],
            'balance' => 'simple',
            'processes' => 1,
            'tries' => 3,
            'timeout' => 960,
        ],
        // The index chunks of an embedding model switch (Laraplate\AI IndexDocumentsChunkJob): one
        // model and key range of documents, or one range of documentation files, each, up to 240 s. One process, so pgvector index writes
        // are not parallel; raising it is safe for the switch state.
        'supervisor-embeddings-index' => [
            'connection' => 'redis',
            'queue' => ['embeddings-index'],
            'balance' => 'simple',
            'processes' => 1,
            'tries' => 3,
            'timeout' => 300,
        ],
        'supervisor-default' => [
            'connection' => 'redis',
            'queue' => ['default', 'outbox', 'media-library'],
            'balance' => 'simple',
            'processes' => 2,
            'tries' => 3,
        ],
        // Translations and media analysis call external AI providers: a run may take minutes.
        // The redis retry_after (REDIS_QUEUE_RETRY_AFTER) must stay above this timeout.
        'supervisor-ai-long' => [
            'connection' => 'redis',
            'queue' => ['translations', 'media_analysis'],
            'balance' => 'simple',
            'processes' => 2,
            'tries' => 3,
            'timeout' => 330,
        ],
        // One process: the geocoding provider is rate limited.
        'supervisor-geocoding' => [
            'connection' => 'redis',
            'queue' => ['geocoding'],
            'balance' => 'simple',
            'processes' => 1,
            'tries' => 3,
        ],
        'supervisor-mes' => [
            'connection' => 'redis',
            'queue' => ['mes', 'mes-machine'],
            'balance' => 'simple',
            'processes' => 2,
            'tries' => 3,
        ],
        'supervisor-imports' => [
            'connection' => 'redis',
            'queue' => ['imports'],
            'balance' => 'simple',
            'processes' => 1,
            'tries' => 3,
        ],
    ],

    'environments' => [
        'production' => [
            'supervisor-embeddings' => [
                'timeout' => 120,
                'memory' => 512,
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
                'nice' => 0,
            ],
            'supervisor-indexing' => [
                'timeout' => 60,
                'memory' => 256,
                'maxProcesses' => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
                'nice' => 0,
            ],
            'supervisor-embeddings-switch' => [
                'timeout' => 960,
                'memory' => 512,
                'maxProcesses' => 1,
                'nice' => 0,
            ],
            'supervisor-embeddings-index' => [
                'timeout' => 300,
                'memory' => 512,
                'maxProcesses' => 1,
                'nice' => 0,
            ],
            'supervisor-default' => [
                'timeout' => 90,
                'memory' => 256,
                'maxProcesses' => 5,
                'nice' => 0,
            ],
            'supervisor-ai-long' => [
                'timeout' => 330,
                'memory' => 512,
                'maxProcesses' => 4,
                'nice' => 0,
            ],
            'supervisor-geocoding' => [
                'timeout' => 60,
                'memory' => 128,
                'maxProcesses' => 1,
                'nice' => 0,
            ],
            'supervisor-mes' => [
                'timeout' => 120,
                'memory' => 256,
                'maxProcesses' => 5,
                'nice' => 0,
            ],
            'supervisor-imports' => [
                'timeout' => 600,
                'memory' => 512,
                'maxProcesses' => 2,
                'nice' => 0,
            ],
        ],

        'staging' => [
            'supervisor-embeddings' => ['timeout' => 120, 'memory' => 256, 'maxProcesses' => 3],
            'supervisor-indexing' => ['timeout' => 60, 'memory' => 256, 'maxProcesses' => 3],
            'supervisor-embeddings-switch' => ['timeout' => 960, 'memory' => 512, 'maxProcesses' => 1],
            'supervisor-embeddings-index' => ['timeout' => 300, 'memory' => 512, 'maxProcesses' => 1],
            'supervisor-default' => ['timeout' => 90, 'memory' => 256, 'maxProcesses' => 2],
            'supervisor-ai-long' => ['timeout' => 330, 'memory' => 512, 'maxProcesses' => 2],
            'supervisor-geocoding' => ['timeout' => 60, 'memory' => 128, 'maxProcesses' => 1],
            'supervisor-mes' => ['timeout' => 120, 'memory' => 256, 'maxProcesses' => 2],
            'supervisor-imports' => ['timeout' => 600, 'memory' => 512, 'maxProcesses' => 1],
        ],

        'local' => [
            'supervisor-embeddings' => [
                'processes' => 2,
            ],
            'supervisor-indexing' => [
                'processes' => 3,
            ],
            'supervisor-embeddings-switch' => [
                'processes' => 1,
            ],
            'supervisor-embeddings-index' => [
                'processes' => 1,
            ],
            'supervisor-default' => [
                'processes' => 1,
            ],
            'supervisor-ai-long' => [
                'processes' => 1,
            ],
            'supervisor-geocoding' => [
                'processes' => 1,
            ],
            'supervisor-mes' => [
                'processes' => 1,
            ],
            'supervisor-imports' => [
                'processes' => 1,
            ],
        ],
    ],
];
