<?php

namespace Pr4w\Heartbeat\Tests;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Orchestra\Testbench\TestCase as Orchestra;
use Pr4w\Heartbeat\HeartbeatServiceProvider;

abstract class TestCase extends Orchestra
{
    public const QUEUE_URL = 'https://hc-ping.test/queue-uuid';

    public const SCHEDULER_URL = 'https://hc-ping.test/scheduler-uuid';

    protected function getPackageProviders($app): array
    {
        return [HeartbeatServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];

        // Unique-job locks need a lock-capable store that keeps its state for
        // the whole test, and honours travel() for expiry.
        $config->set('cache.default', 'array');

        // Testbench runs as "testing"; the package default is production only.
        $config->set('heartbeat.environments', ['testing']);
        $config->set('heartbeat.urls.queue', self::QUEUE_URL);
        $config->set('heartbeat.urls.scheduler', self::SCHEDULER_URL);
    }

    /**
     * The heartbeat events, keyed by name, from a schedule built the way
     * `schedule:run` builds it: freshly, with the config as it is now.
     *
     * @return array<string, Event>
     */
    protected function heartbeatEvents(): array
    {
        $this->app->forgetInstance(Schedule::class);

        return collect($this->app->make(Schedule::class)->events())
            ->filter(fn (Event $event) => str_starts_with((string) $event->description, 'heartbeat:'))
            ->keyBy('description')
            ->all();
    }

    /**
     * Run one heartbeat event as `schedule:run` would. Exceptions from the
     * event are rethrown, so a test fails if a ping ever throws.
     */
    protected function runScheduled(string $name): Event
    {
        $event = $this->heartbeatEvents()[$name]
            ?? throw new \RuntimeException("[{$name}] is not scheduled.");

        $event->run($this->app);

        return $event;
    }
}
