<?php

return [
    'default' => env('QUEUE_CONNECTION', 'redis'),

    'connections' => [
        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            // Default queue if none specified. Priority queues are named explicitly
            // per-dispatch (critical/high/normal/low) — see App\Jobs\ProcessTaskJob.
            'queue' => env('DB_QUEUE', 'normal'),
            'retry_after' => env('DB_QUEUE_RETRY_AFTER', 90),
            'after_commit' => true,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'queue'),
            'queue' => env('REDIS_QUEUE', 'normal'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Priority queue ordering
    |--------------------------------------------------------------------------
    |
    | Laravel workers consume queues strictly in the order listed on the
    | `--queue` flag, draining a queue completely before checking the next.
    | We start a worker with:
    |
    |   php artisan queue:work redis --queue=critical,high,normal,low
    |
    | so a task dispatched with priority=critical is always picked up before
    | any normal/low priority task that is already waiting.
    |
    */
    'priority_queues' => ['critical', 'high', 'normal', 'low'],

    'batching' => [
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'job_batches',
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => 'failed_jobs',
    ],
];
