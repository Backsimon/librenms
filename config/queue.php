<?php

/**
 * Queue configuration.
 *
 * This file did not exist. app/Console/Commands/DevicePoll.php:88 already reads
 * config('queue.default') to warn when work would run inline, and
 * app/Jobs/PollDevice.php is already a ShouldQueue job -- the queue-based poller
 * was half-built but had nothing to configure it, so it fell back to whatever
 * the framework defaults to.
 *
 * Why this matters for short intervals: the python dispatcher runs one poll as
 * one `lnms device:poll <id>` process (LibreNMS/queuemanager.py), which pays a
 * full Laravel bootstrap per device per cycle. Going from a 300s to a 10s
 * interval multiplies that spawn rate by 30. Dispatching PollDevice onto a queue
 * consumed by resident `queue:work` processes pays the bootstrap once per
 * worker instead of once per poll.
 *
 * Default is 'sync' on purpose: it preserves today's behaviour exactly for
 * anyone who applies this without setting QUEUE_CONNECTION, rather than
 * silently rerouting polling through a queue that has no workers running.
 */

return [

    'default' => env('QUEUE_CONNECTION', 'sync'),

    'connections' => [

        // Runs the job inline, in the calling process. Same behaviour as
        // before this file existed.
        'sync' => [
            'driver' => 'sync',
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => env('REDIS_QUEUE_CONNECTION', 'default'),
            'queue' => env('REDIS_QUEUE', 'default'),

            // How long a reserved job may run before the queue assumes the
            // worker died and hands it to another one.
            //
            // Must stay LONGER than the slowest poll. If a poll outlives this,
            // a second worker picks up the same device while the first is still
            // running -- which is the overlapping-poller situation that causes
            // doubled traffic. The monotonic CAS on poll_time and in
            // metric_latest is the backstop, but the right fix is not to let it
            // happen: keep this above your worst observed poll duration.
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 900),
            'block_for' => null,
            'after_commit' => false,
        ],

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            'table' => env('DB_QUEUE_TABLE', 'jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 900),
            'after_commit' => false,
        ],

    ],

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
