<?php

namespace Pr4w\Heartbeat\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Pr4w\Heartbeat\Heartbeat;
use Throwable;

/**
 * Pings the queue check from a worker. If the workers die, this job stops
 * running and healthchecks.io raises the alert.
 *
 * ShouldBeUnique, so while one ping waits in a stuck queue the next minutes
 * queue nothing, until uniqueFor() lets the lock go. Deliberately not
 * ShouldBeUniqueUntilProcessing: that variant keeps its lock when the job
 * fails before it starts, which would pause the pings for up to uniqueFor()
 * for no reason other than the lock.
 */
class PingQueueHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** At most one ping per this many seconds, whatever the number of jobs. */
    public const MIN_SECONDS_BETWEEN_PINGS = 30;

    /** A ping is only worth sending now; the next one is a minute away. */
    public int $tries = 1;

    /**
     * How long the unique lock lives if the job never runs to release it.
     * Kept under the check's grace time on healthchecks.io, so a lock left by
     * a lost job cannot cause a false alert on its own.
     */
    public function uniqueFor(): int
    {
        return Container::getInstance()->make(Heartbeat::class)->uniqueFor();
    }

    public function handle(Heartbeat $heartbeat): void
    {
        if ($this->claimPingSlot()) {
            $heartbeat->ping(Heartbeat::QUEUE);
        }
    }

    /**
     * A stuck queue still gains a ping job each time the unique lock expires,
     * and when the workers come back they run them all back to back.
     * healthchecks.io rate-limits a check pinged more than 5 times a minute,
     * and may block the server's IP in extreme cases. So only the first of
     * them pings; the scheduler queues one a minute, so in normal times every
     * job gets its slot.
     */
    private function claimPingSlot(): bool
    {
        try {
            return Cache::add('heartbeat:queue-ping-sent', true, self::MIN_SECONDS_BETWEEN_PINGS);
        } catch (Throwable) {
            // No cache to ask: pinging is better than going silent.
            return true;
        }
    }
}
