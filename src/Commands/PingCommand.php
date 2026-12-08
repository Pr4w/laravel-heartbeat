<?php

namespace Pr4w\Heartbeat\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Pr4w\Heartbeat\Heartbeat;
use Pr4w\Heartbeat\PingResult;
use Symfony\Component\Console\Formatter\OutputFormatter;

class PingCommand extends Command
{
    protected $signature = 'heartbeat:ping
                            {--force : Ping even outside the environments listed in heartbeat.environments}';

    protected $description = 'Ping the healthchecks.io URLs now and show what each one answered';

    /** What to say about a check with no URL. */
    private const UNSET = [
        Heartbeat::QUEUE => 'not configured: set HEARTBEAT_QUEUE_URL, or urls.queue in config/heartbeat.php',
        Heartbeat::SCHEDULER => 'off (optional: urls.scheduler in config/heartbeat.php)',
    ];

    public function handle(Heartbeat $heartbeat): int
    {
        // With the URLs committed in a published config, a test run on a dev
        // machine would ping production's checks. Make that a deliberate act.
        if (! $heartbeat->enabled() && ! $this->option('force')) {
            $this->components->error(sprintf(
                'Heartbeat is off in this environment [%s]: pings only run in [%s]. Use --force to ping anyway.',
                $heartbeat->currentEnvironment(),
                implode(', ', $heartbeat->environments()),
            ));

            return self::FAILURE;
        }

        $configured = array_filter(
            Heartbeat::CHECKS,
            fn (string $check) => $heartbeat->url($check) !== null,
        );

        if ($configured === []) {
            $this->components->error('No heartbeat URL configured. Set HEARTBEAT_QUEUE_URL, or urls.queue in config/heartbeat.php.');

            return self::FAILURE;
        }

        $failed = false;

        foreach (Heartbeat::CHECKS as $check) {
            $url = $heartbeat->url($check);

            if ($url === null) {
                $this->components->twoColumnDetail(
                    "<fg=gray>{$check}</>",
                    '<fg=gray>'.self::UNSET[$check].'</>',
                );

                continue;
            }

            $result = $heartbeat->ping($check);
            $failed = $failed || ! $result->successful();

            $this->components->twoColumnDetail(
                "{$check} <fg=gray>".OutputFormatter::escape($url).'</>',
                $this->describe($result),
            );
        }

        if (in_array(Heartbeat::QUEUE, $configured, true)) {
            $this->newLine();
            $this->components->info(
                'The queue URL was pinged from here, not through the queue: this checks the URL, not the workers.'
                .($heartbeat->enabled()
                    ? ' The scheduled job pings it from a worker every minute.'
                    : ' Nothing pings it on a schedule in this environment.')
            );
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function describe(PingResult $result): string
    {
        if ($result->status === null) {
            return '<fg=red>'.$this->oneLine($result->error).'</>';
        }

        $colour = $result->successful() ? 'green' : 'red';
        $body = $this->oneLine($result->body);

        return "<fg={$colour}>{$result->status}</>".($body === '' ? '' : ' '.$body);
    }

    private function oneLine(?string $text): string
    {
        // Escaped: a response body or error message must not be read as
        // console style tags.
        return OutputFormatter::escape(Str::limit(Str::squish((string) $text), 120));
    }
}
