<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Name
    |--------------------------------------------------------------------------
    |
    | This name appears in notifications and in the Horizon UI. Unique names
    | can be useful while running multiple instances of Horizon within an
    | application, allowing you to identify the Horizon you're viewing.
    |
    */

    'name' => env('HORIZON_NAME'),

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

    'path' => env('HORIZON_PATH', 'horizon'),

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
        'fapost:'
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

    // OnlyOnPlatformHosts first: in `host` tenancy mode Horizon answers on the base domain and platform
    // subdomains only, never on a tenant's host. It opens through `viewHorizon`, which asks the operator
    // access contract (Core's answer: `single` mode only; see HorizonServiceProvider).
    'middleware' => [App\Http\Middleware\OnlyOnPlatformHosts::class, 'web'],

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
        'recent'        => 60,
        'pending'       => 60,
        'completed'     => 60,
        'recent_failed' => 10080,
        'failed'        => 10080,
        'monitored'     => 10080,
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

    'silenced_tags' => [
        // 'notifications',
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
            'job'   => 24,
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
    | configuring these limits on your workers, see the next section. The
    | master loads every installed package (an overlay such as the SaaS shell
    | brings Filament, Pulse and Telescope), and 64 MB no longer holds it.
    |
    */

    'memory_limit' => 128,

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
        'high' => [
            'connection'          => 'redis',
            'queue'               => ['flow.execution', 'messaging.transactional'],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses'        => 1,
            'maxProcesses'        => 2,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 128,
            'tries'               => 3,
            'timeout'             => 60,
            'nice'                => 0,
        ],
        'medium' => [
            'connection'          => 'redis',
            'queue'               => ['sync.external', 'scheduled.triggers'],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses'        => 1,
            'maxProcesses'        => 2,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 128,
            'tries'               => 3,
            'timeout'             => 120,
            'nice'                => 0,
        ],
        // Automation runs (flow sessions started by a trigger, not a message): their starts and execution segments.
        // Apart from `sync.external` and the conversation path. The job timeout (60 s) stays below the `redis`
        // connection's `retry_after` (90 s), so a running segment is never reserved twice; a segment stops after at
        // most 30 s (platform setting `flow.automation.segment_seconds`), leaving room for the slowest node.
        'automations' => [
            'connection'          => 'redis',
            'queue'               => ['flow.automations'],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses'        => 1,
            'maxProcesses'        => 2,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 128,
            'tries'               => 3,
            'timeout'             => 60,
            'nice'                => 0,
        ],
        'low' => [
            'connection'          => 'redis',
            'queue'               => ['messaging.broadcast', 'messaging.system', 'messaging.logging', 'data.erasure'],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses'        => 1,
            'maxProcesses'        => 2,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 128,
            'tries'               => 3,
            'timeout'             => 60,
            'nice'                => 5,
        ],
        // Solution jobs: one queue per installed Solution (`solution-jobs.<id>`), filled in at boot from the catalog
        // (App\Infrastructure\Solution\SolutionQueues); removed when no Solution is installed. Balanced between the
        // queues so one Solution cannot hold the others back.
        'solution-jobs' => [
            'connection'          => 'redis-long',
            'queue'               => [],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'size',
            'minProcesses'        => 1,
            'maxProcesses'        => 2,
            'balanceMaxShift'     => 1,
            'balanceCooldown'     => 3,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 256,
            'tries'               => 3,
            'timeout'             => 1500,
            'nice'                => 0,
        ],
        // Preparing a Solution's tables in a tenant schema: a flow step waits for it, so it never queues behind a removal.
        'solutions' => [
            'connection'   => 'redis-long',
            'queue'        => ['solutions.migrate'],
            'balance'      => 'simple',
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime'      => 0,
            'maxJobs'      => 0,
            'memory'       => 256,
            'tries'        => 5,
            'timeout'      => 600,
            'nice'         => 0,
        ],
        // Removing a tenant: slow, rare, one at a time. Its own connection, whose `retry_after` is above the timeout.
        'removal' => [
            'connection'   => 'redis-long',
            'queue'        => ['tenancy.decommission'],
            'balance'      => 'simple',
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime'      => 0,
            'maxJobs'      => 0,
            'memory'       => 256,
            'tries'        => 5,
            'timeout'      => 1500,
            'nice'         => 5,
        ],
        // Building a workspace's data export: one long pass per export, rare, one at a time. Its own connection, whose
        // `retry_after` is above the timeout; the staging directory is local, so a build never moves between workers.
        'exports' => [
            'connection'   => 'redis-long',
            'queue'        => ['data.export'],
            'balance'      => 'simple',
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime'      => 0,
            'maxJobs'      => 0,
            'memory'       => 256,
            'tries'        => 1,
            'timeout'      => 1500,
            'nice'         => 10,
        ],
        'default' => [
            'connection'          => 'redis',
            'queue'               => ['default'],
            'balance'             => 'auto',
            'autoScalingStrategy' => 'time',
            'maxProcesses'        => 1,
            'maxTime'             => 0,
            'maxJobs'             => 0,
            'memory'              => 128,
            'tries'               => 1,
            'timeout'             => 60,
            'nice'                => 0,
        ],
    ],

    'environments' => [
        'production' => [
            'high' => [
                'minProcesses'    => 3,
                'maxProcesses'    => 10,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'medium' => [
                'minProcesses'    => 2,
                'maxProcesses'    => 5,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'automations' => [
                'minProcesses'    => 1,
                'maxProcesses'    => 3,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'low' => [
                'minProcesses'    => 1,
                'maxProcesses'    => 3,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            'solutions' => [
                'maxProcesses' => 1,
            ],
            'solution-jobs' => [
                'maxProcesses' => 2,
            ],
            'removal' => [
                'maxProcesses' => 1,
            ],
            'exports' => [
                'maxProcesses' => 1,
            ],
            'default' => [
                'maxProcesses'    => 3,
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
        ],

        'local' => [
            'high' => [
                'minProcesses' => 1,
                'maxProcesses' => 2,
            ],
            'medium' => [
                'minProcesses' => 1,
                'maxProcesses' => 1,
            ],
            'automations' => [
                'minProcesses' => 1,
                'maxProcesses' => 1,
            ],
            'low' => [
                'minProcesses' => 1,
                'maxProcesses' => 1,
            ],
            'solutions' => [
                'maxProcesses' => 1,
            ],
            'solution-jobs' => [
                'maxProcesses' => 2,
            ],
            'removal' => [
                'maxProcesses' => 1,
            ],
            'exports' => [
                'maxProcesses' => 1,
            ],
            'default' => [
                'maxProcesses' => 1,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | File Watcher Configuration
    |--------------------------------------------------------------------------
    |
    | The following list of directories and files will be watched when using
    | the `horizon:listen` command. Whenever any directories or files are
    | changed, Horizon will automatically restart to apply all changes.
    |
    */

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'public/**/*.php',
        'resources/**/*.php',
        'routes',
        'composer.lock',
        'composer.json',
        '.env',
    ],
];
