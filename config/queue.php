<?php

return [
    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => max(
                120,
                (int) env('DB_QUEUE_RETRY_AFTER', max(
                    max(180, (int) env('CAMERA_RECORDING_JOB_TIMEOUT_SECONDS', 240)),
                    max(180, (int) env('CAMERA_REVIEW_ASSET_JOB_TIMEOUT_SECONDS', 240))
                ) + 60)
            ),
            'after_commit' => false,
        ],

        'beanstalkd' => [
            'driver' => 'beanstalkd',
            'host' => env('BEANSTALKD_QUEUE_HOST', 'queue'),
            'queue' => env('BEANSTALKD_QUEUE', 'default'),
            'retry_after' => (int) env('BEANSTALKD_QUEUE_RETRY_AFTER', 90),
            'block_for' => 0,
            'after_commit' => false,
        ],

        'sqs' => [
            'driver' => 'sqs',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'prefix' => env('SQS_PREFIX', 'https://sqs.us-east-1.amazonaws.com/your-account-id'),
            'queue' => env('SQS_QUEUE', 'default'),
            'suffix' => env('SQS_SUFFIX'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
            'after_commit' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 90),
            'block_for' => null,
            'after_commit' => false,
        ],

        'deferred' => [
            'driver' => 'deferred',
        ],

        'background' => [
            'driver' => 'background',
        ],

        'failover' => [
            'driver' => 'failover',
            'connections' => [
                'database',
                'deferred',
            ],
        ],

    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'job_batches',
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'failed_jobs',
        'auto_retry' => [
            'enabled' => filter_var(env('QUEUE_FAILED_AUTO_RETRY_ENABLED', true), FILTER_VALIDATE_BOOL),
            'max_retries' => max(0, (int) env('QUEUE_FAILED_AUTO_RETRY_MAX_RETRIES', 2)),
            'batch_size' => max(1, (int) env('QUEUE_FAILED_AUTO_RETRY_BATCH_SIZE', 5)),
            'cooldown_seconds' => max(0, (int) env('QUEUE_FAILED_AUTO_RETRY_COOLDOWN_SECONDS', 60)),
            'prune_terminal_enabled' => filter_var(env('QUEUE_FAILED_PRUNE_TERMINAL_ENABLED', true), FILTER_VALIDATE_BOOL),
            'terminal_retention_hours' => max(1, (int) env('QUEUE_FAILED_TERMINAL_RETENTION_HOURS', 24)),
        ],
    ],
];
