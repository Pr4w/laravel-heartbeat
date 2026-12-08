<?php

namespace Pr4w\Heartbeat;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Pr4w\Heartbeat\Commands\PingCommand;
use Pr4w\Heartbeat\Jobs\PingQueueHeartbeat;

class HeartbeatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/heartbeat.php', 'heartbeat');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/heartbeat.php' => $this->app->configPath('heartbeat.php'),
            ], 'heartbeat-config');

            $this->commands([PingCommand::class]);
        }

        $this->registerSchedule();
    }

    /**
     * Registering the schedule here keeps onboarding to `composer require` plus
     * env vars, with nothing to remember in routes/console.php.
     *
     * Each ping is only scheduled when its URL is set, and only in the
     * environments listed in heartbeat.environments (production by default),
     * so local and staging schedule nothing even with the URLs committed. The URLs are read when the schedule
     * is built rather than at boot, so the decision always follows the config
     * the scheduler actually runs with.
     */
    private function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule, Application $app): void {
            $heartbeat = $app->make(Heartbeat::class);
            $config = $app['config'];

            if (! $heartbeat->enabled()) {
                return;
            }

            // Dispatched first so a slow scheduler ping cannot delay it. The
            // job is ShouldBeUnique, and Schedule::job() honours that: while a
            // ping waits in a stuck queue, the next minutes queue nothing.
            if ($heartbeat->url(Heartbeat::QUEUE) !== null) {
                $schedule->job(
                    PingQueueHeartbeat::class,
                    $this->blankToNull($config->get('heartbeat.queue.name')),
                    $this->blankToNull($config->get('heartbeat.queue.connection')),
                )
                    ->everyMinute()
                    ->name('heartbeat: queue ping');
            }

            // Inline in `schedule:run`, no queue involved: this one only stops
            // when the cron itself stops.
            if ($heartbeat->url(Heartbeat::SCHEDULER) !== null) {
                $schedule->call(function (Heartbeat $heartbeat): void {
                    $heartbeat->ping(Heartbeat::SCHEDULER);
                })
                    ->everyMinute()
                    ->name('heartbeat: scheduler ping');
            }
        });
    }

    private function blankToNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
