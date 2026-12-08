# laravel-heartbeat

Laravel package. Pings [healthchecks.io](https://healthchecks.io) every minute from each app; when the
pings stop, healthchecks.io sends an email.

On 2026-12-08 at 06:23 UTC an automatic MySQL upgrade crashed the queue workers. Supervisor restarted
them while MySQL was still down, then gave up. The queue stayed stopped for five hours and nobody knew,
because the cron kept running. This package exists so that the next time takes at most ~11 minutes to
notice.

## What it watches

The queue. Every minute the scheduler queues a small job, and a worker runs it and pings the queue
URL. If the workers die, the pings stop. If the cron dies, nothing queues the job, and the pings stop
too. Either way, healthchecks.io emails you. One check per app.

On 2026-12-08, the cron would have kept queuing the job and no worker would have run it: the email
would have arrived about 11 minutes after the crash.

Pings only run in **production** by default (`environments`, see [Config](#config)): staging and local
schedule nothing, even with the URL set.

### Optional: the scheduler ping

Off by default. Put a second URL in `urls.scheduler` and `schedule:run` also pings it directly, without
the queue, so that check only goes down when the cron dies. When the queue check alerts, it tells you
which one to fix:

| Queue check | Scheduler check | Meaning |
| --- | --- | --- |
| down | up | Workers dead or stuck. Restart them. |
| down | down | Cron dead, the whole server, or `schedule:run` itself crashing. |

The last case includes Laravel 13 with its cache in MySQL: `schedule:run` reads the cache (to know
whether the schedule is paused) before running anything, so with MySQL down it crashes and the
scheduler ping stops too. It costs a second check per app on healthchecks.io.

## Installing it in an app

It's not on Packagist, so point Composer at the GitHub repo:

```bash
composer config repositories.laravel-heartbeat vcs https://github.com/Pr4w/laravel-heartbeat
```

Then require it. Use a tagged version, not `dev-main`, so deploys are reproducible:

```bash
composer require pr4w/laravel-heartbeat:^1.0
```

Commit the resulting `composer.json` and `composer.lock`. Nothing else is needed: no token, no
`auth.json`, no change to the deploy command.

> **The repo is public on purpose**, for the same reason as `laravel-telemetry`: Composer fetches a
> VCS package as a zip from `api.github.com`, and on a private repo that needs a GitHub API token on
> every deploy server (an SSH deploy key does not authenticate to the API). Nothing here is
> sensitive. The ping URLs are the only secrets, and they live in each app (its `.env` or its
> config), never in this package.

Then give it the ping URL from healthchecks.io (see below). Either in the app's production `.env`:

```env
HEARTBEAT_QUEUE_URL=https://hc-ping.com/<uuid of "notionscheduler: queue">
```

**Or, with nothing in `.env`**, publish the config and write the URL straight into it:

```bash
php artisan vendor:publish --tag=heartbeat-config
```

```php
// config/heartbeat.php
'urls' => [
    'queue' => 'https://hc-ping.com/<uuid of "notionscheduler: queue">',
    'scheduler' => null,
],
```

The file is committed, so the URL reaches every environment. That's safe because the pings only run in
production: a staging server pinging production's checks would keep them green while production is
down. Leave `environments` at `['production']` unless you know why.

"Production" means `APP_ENV=production`, nothing more. **A staging server whose `.env` also says
`APP_ENV=production` will ping production's check** and hide a production outage. Give staging its own
`APP_ENV` (`staging`), or keep the URL in each server's `.env` instead.

The ping URL ends up in git, where anyone with access to the repo could send fake pings; fine for a
private repo.

That's the whole install. The schedule registers itself, so there is **nothing to add to
`routes/console.php`**. Check it on the production server:

```bash
php artisan heartbeat:ping     # pings the URL now and shows what healthchecks.io answered
php artisan schedule:list      # shows "heartbeat: queue ping"
```

Outside the configured environments, `heartbeat:ping` refuses and says why; `--force` pings anyway,
which on a laptop means pinging production's checks.

`heartbeat:ping` pings the queue URL directly, not through the queue: it checks the URL, not the
workers. healthchecks.io answers `200` even to a mistyped UUID, with `OK (not found)` in the body, so
the command only counts a plain `OK` as success and shows anything else in red. The scheduled job
checks the workers within the next minute; the check on healthchecks.io should then show pings
arriving every minute.

The one prerequisite is the standard Laravel cron entry on the server, which you already have:

```bash
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

### Releasing a new version

```bash
git tag v1.0.1 && git push --tags
```

Then in each app, `composer update pr4w/laravel-heartbeat`. Nothing auto-updates.

## Setting up healthchecks.io

One check **per app**: 4 for NotionScheduler, Abrège, LaRédac and Cherche Mission (8 if you also turn
on the scheduler ping, which needs its own check: never give both pings the same URL). The free
Hobbyist plan covers 20.

For each check:

1. **Add Check**, named after the app, e.g. `notionscheduler: queue`.
2. **Schedule**: *Simple*, **period 1 minute**, **grace time 10 minutes**.
3. **Integrations**: make sure **Email** is ticked for the check.
4. Copy the ping URL (`https://hc-ping.com/<uuid>`) into the app's `.env` or published config.

A new check doesn't alert until it has received its first ping, so creating the checks before
deploying is safe.

With a 1-minute period and 10 minutes of grace, an alert arrives about 11 minutes after the last ping.
The grace absorbs a slow deploy, a worker restart, or a short backlog in the queue. It does not absorb
a longer maintenance window: `php artisan down` stops both the scheduled tasks and the workers, so
more than ~10 minutes of it raises an alert.

## How it works

Every minute, the scheduler **dispatches `PingQueueHeartbeat`**, which pings the queue URL when a
worker runs it. If the scheduler ping is on, the scheduler also pings that URL itself, inline.

The job is **`ShouldBeUnique`**: while one ping job waits in the queue, the following minutes queue
nothing. Its lock is released as soon as the job has run, or has failed, including when a worker
picks up a job that a killed worker left half-done. It is deliberately *not*
`ShouldBeUniqueUntilProcessing`, which keeps its lock when the job fails before it starts.

The lock also expires on its own after **`unique_for`, 5 minutes**, for a job that never runs to
release it: the queue was cleared, Redis restarted without persistence, or (on Laravel 12 only) the
job couldn't be queued because the queue's store was down. That's below the 10-minute grace on
purpose: a lock left behind delays the next ping by 5 to 6 minutes, never long enough to raise a false
alarm. If you lower the grace time on healthchecks.io, lower `unique_for` with it.

The lock can't tell a job that is still waiting from one that is gone, so it expires after 5 minutes
either way: **a stuck queue gains one ping job every 5 to 6 minutes**, not one a minute. When the
workers come back they run them all back to back, but **only the first one pings**: the job sends at
most one ping every 30 seconds. healthchecks.io rate-limits a check pinged more than 5 times a minute,
and may block the server's IP in extreme cases.

The ping itself:

- `GET`, **5-second timeout**, connect included;
- the job has **`$tries = 1`**: a missed ping isn't worth retrying, the next one is a minute away;
- **only a plain `OK` counts.** healthchecks.io answers `200` to everything; `OK (not found)` (no such
  check) and `OK (rate limited)` (ping ignored) are failures too;
- **never throws**. A timeout, a DNS failure, a 500 or one of those answers logs one warning
  (`Heartbeat ping to healthchecks.io failed`) and that's it: the job doesn't fail and the scheduled
  task doesn't either. The ping URL is kept out of the warning.

### Things to know

- **The job must go where the workers listen.** By default it uses the app's default connection and
  that connection's default queue. If the workers only process named queues, set
  `HEARTBEAT_QUEUE_NAME` (and `HEARTBEAT_QUEUE_CONNECTION` if needed) to one of them.
- **A long backlog delays the ping too.** If the queue is more than ~10 minutes behind, the queue
  check goes down even though the workers are running. That's worth knowing about as well.
- **Uniqueness needs a cache that supports locks and is shared by the scheduler and the workers**:
  `database`, `redis`, `memcached`, `dynamodb`, or `file` on a single server. With `array` or `null`
  there is no uniqueness at all. With `apc`, which has no locks, the job can't be queued at all and the
  check stays down.
- **A queue or cache in MySQL goes down with MySQL.** The job then can't even be queued, and the
  pings stop all the same: you still get the email.
- **A queue connection that runs jobs without a worker makes the check meaningless**: `sync`,
  `deferred`, `background`, or a `failover` connection that falls back to one of them. The job would
  run inside the scheduler.
- **Several servers running the scheduler** queue only one job between them, with a shared cache.

## Config

Publish it to write the URL in it or to change a default:

```bash
php artisan vendor:publish --tag=heartbeat-config
```

| Key | Default | |
| --- | --- | --- |
| `environments` | `['production']` | Where the pings run, matched against `APP_ENV` like `app()->environment()`. `['*']` for everywhere. A comma-separated string works too. |
| `urls.queue` | — | `HEARTBEAT_QUEUE_URL`. Not set: the queue ping isn't scheduled. |
| `urls.scheduler` | `null` | Off. A URL here (its own check) turns on the optional scheduler ping. |
| `queue.connection` | app default | `HEARTBEAT_QUEUE_CONNECTION`. |
| `queue.name` | connection's default | `HEARTBEAT_QUEUE_NAME`. |
| `timeout` | `5` | Seconds, per ping. Anything not positive falls back to 5 (0 would mean no timeout). |
| `unique_for` | `300` | Seconds a ping job's lock can outlive a job that never ran. Keep it under the grace time. Anything not positive falls back to 300 (0 would mean a lock that never expires). |

## Development

Laravel 12 (PHP 8.2+) and 13 (PHP 8.3+).

```bash
composer install
composer test
```
