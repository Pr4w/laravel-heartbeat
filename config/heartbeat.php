<?php

return [

    /*
    | The environments the pings run in, matched like app()->environment(), so
    | '*' wildcards work: ['*'] means everywhere a URL is set.
    |
    | Production only by default, so URLs written straight into this file stay
    | silent on staging and locally. A staging server pinging production's
    | checks would keep them green while production is down.
    |
    | This goes by APP_ENV alone: a staging server with APP_ENV=production
    | pings too. Give staging its own APP_ENV.
    */

    'environments' => ['production'],

    /*
    | One healthchecks.io check per URL. A URL left null is never scheduled.
    |
    | queue:     the one that matters. Pinged by a job that goes through the
    |            queue, so it stops when the workers die, and also when the
    |            cron dies, since the cron is what queues the job. Set it in
    |            the server's .env, or write the URL here in place of env().
    |
    | scheduler: optional, off by default. Pinged directly by `schedule:run`,
    |            so it only stops when the cron dies. Only useful to tell
    |            "workers dead" from "cron dead" when the queue check is down;
    |            costs a second check on healthchecks.io. Put a URL here to
    |            turn it on.
    */

    'urls' => [
        'queue' => env('HEARTBEAT_QUEUE_URL'),
        'scheduler' => null,
    ],

    /*
    | Where the queue ping job goes. Null means the app's defaults: its default
    | connection, and that connection's default queue. Point it at the queue
    | your workers actually listen on, or the check measures nothing.
    */

    'queue' => [
        'connection' => env('HEARTBEAT_QUEUE_CONNECTION'),
        'name' => env('HEARTBEAT_QUEUE_NAME'),
    ],

    /*
    | Seconds before a ping gives up. Kept short: a worker busy waiting on
    | healthchecks.io isn't running the app's jobs, and the scheduler ping,
    | when on, runs inline in `schedule:run`.
    */

    'timeout' => 5,

    /*
    | Seconds the queue job's unique lock lives. While a ping job waits in the
    | queue, no other is queued; if that job never runs (workers dead), the lock
    | still expires after this long. Keep it well under the check's grace time
    | on healthchecks.io (10 minutes), so a lock left behind by a killed worker
    | cannot hold the pings back long enough to raise a false alert.
    */

    'unique_for' => 300,

];
