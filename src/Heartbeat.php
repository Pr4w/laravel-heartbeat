<?php

namespace Pr4w\Heartbeat;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class Heartbeat
{
    /** Pinged by a job that goes through the queue: stops when the workers die. */
    public const QUEUE = 'queue';

    /** Pinged directly by `schedule:run`: stops when the cron dies. */
    public const SCHEDULER = 'scheduler';

    public const CHECKS = [self::QUEUE, self::SCHEDULER];

    private const DEFAULT_TIMEOUT = 5;

    private const DEFAULT_UNIQUE_FOR = 300;

    public function __construct(
        private readonly Repository $config,
        private readonly Application $app,
    ) {}

    /**
     * Whether the pings run in the current environment, as APP_ENV names it.
     * Production only by default, so URLs committed in a published config do
     * not make a staging server ping production's checks, as long as staging
     * does not also call itself "production".
     */
    public function enabled(): bool
    {
        return $this->app->environment($this->environments());
    }

    /**
     * Accepts an array or a comma-separated string, so a hand-edited
     * 'production,staging' means what it says rather than nothing.
     *
     * @return list<string>
     */
    public function environments(): array
    {
        $environments = $this->config->get('heartbeat.environments', ['production']);

        if (is_string($environments)) {
            $environments = explode(',', $environments);
        }

        return array_values(array_filter(
            array_map(fn ($environment) => trim((string) $environment), (array) $environments),
            fn (string $environment) => $environment !== '',
        ));
    }

    public function currentEnvironment(): string
    {
        return $this->app->environment();
    }

    /**
     * The ping URL for a check, or null when the app has not set one. A blank
     * env value counts as unset, so `HEARTBEAT_QUEUE_URL=` turns a ping off.
     */
    public function url(string $check): ?string
    {
        $url = $this->config->get("heartbeat.urls.{$check}");

        return is_string($url) && trim($url) !== '' ? trim($url) : null;
    }

    /**
     * Seconds per ping. Zero would mean no timeout at all to Guzzle, so
     * anything that isn't a positive number falls back to the default.
     */
    public function timeout(): int
    {
        return $this->positive($this->config->get('heartbeat.timeout'), self::DEFAULT_TIMEOUT);
    }

    /**
     * Seconds the queue job's unique lock may outlive a job that never ran.
     * Zero would mean a lock that never expires, which one lost job would turn
     * into a permanent silence, so it falls back to the default too.
     */
    public function uniqueFor(): int
    {
        return $this->positive($this->config->get('heartbeat.unique_for'), self::DEFAULT_UNIQUE_FOR);
    }

    /**
     * Ping the check's URL. Never throws: a monitoring ping that fails must not
     * fail the job or the scheduled task that sent it. A failure is logged as a
     * warning and returned, so `heartbeat:ping` can show it.
     *
     * Returns null when the check has no URL.
     */
    public function ping(string $check): ?PingResult
    {
        $url = $this->url($check);

        if ($url === null) {
            return null;
        }

        try {
            $response = Http::timeout($this->timeout())
                ->connectTimeout($this->timeout())
                ->get($url);

            $result = PingResult::response($response->status(), $response->body());
        } catch (Throwable $e) {
            // Guzzle ends its messages with "for <url>". The URL is the only
            // secret here, so keep it out of the logs.
            $result = PingResult::failure(str_replace($url, "[{$check} URL]", $e->getMessage()));
        }

        if (! $result->successful()) {
            $this->warn($check, $result);
        }

        return $result;
    }

    private function warn(string $check, PingResult $result): void
    {
        try {
            Log::warning('Heartbeat ping to healthchecks.io failed', [
                'check' => $check,
                'status' => $result->status,
                'error' => $result->error ?? $result->body,
            ]);
        } catch (Throwable) {
            // A broken log channel must not turn a failed ping into a failed job.
        }
    }

    private function positive(mixed $value, int $default): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
