<?php

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Pr4w\Heartbeat\Jobs\PingQueueHeartbeat;
use Pr4w\Heartbeat\Tests\TestCase;

/**
 * healthchecks.io answering as it does when all is well. Not a beforeEach:
 * Http::fake() stubs stack, and the first match would hide a failing one.
 */
function healthyHealthchecks(): void
{
    Http::fake(['*' => Http::response('OK')]);
}

it('only queues the job from the scheduler; the worker sends the ping', function () {
    healthyHealthchecks();
    Queue::fake();

    $this->runScheduled('heartbeat: queue ping');

    Queue::assertPushed(PingQueueHeartbeat::class, 1);
    Http::assertNothingSent();
});

it('pings the queue URL when a worker runs the job', function () {
    healthyHealthchecks();
    config()->set('queue.default', 'sync');

    $this->runScheduled('heartbeat: queue ping');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === TestCase::QUEUE_URL);
});

it('uses the app\'s default connection and queue unless told otherwise', function () {
    healthyHealthchecks();
    Queue::fake();

    $this->runScheduled('heartbeat: queue ping');

    Queue::assertPushed(PingQueueHeartbeat::class, fn (PingQueueHeartbeat $job) => $job->connection === null && $job->queue === null);
});

it('goes to the configured connection and queue', function () {
    healthyHealthchecks();
    config()->set('heartbeat.queue', ['connection' => 'redis', 'name' => 'heartbeat']);
    Queue::fake();

    $this->runScheduled('heartbeat: queue ping');

    Queue::assertPushedOn('heartbeat', PingQueueHeartbeat::class);
    Queue::assertPushed(PingQueueHeartbeat::class, fn (PingQueueHeartbeat $job) => $job->connection === 'redis');
});

it('does not queue a second ping while the first one is still waiting', function () {
    healthyHealthchecks();
    Queue::fake();

    // Workers dead: the scheduler keeps firing every minute, nothing runs.
    foreach (range(1, 4) as $minute) {
        $this->runScheduled('heartbeat: queue ping');
        $this->travel(1)->minute();
    }

    Queue::assertPushed(PingQueueHeartbeat::class, 1);
});

it('queues the next ping once the previous one has run', function () {
    healthyHealthchecks();
    config()->set('queue.default', 'sync');

    $this->runScheduled('heartbeat: queue ping');
    $this->travel(1)->minute();
    $this->runScheduled('heartbeat: queue ping');

    Http::assertSentCount(2);
});

it('lets a lock left behind by a job that never ran expire before healthchecks.io alerts', function () {
    healthyHealthchecks();
    Queue::fake();

    $this->runScheduled('heartbeat: queue ping');
    $this->travel(config('heartbeat.unique_for') + 1)->seconds();
    $this->runScheduled('heartbeat: queue ping');

    Queue::assertPushed(PingQueueHeartbeat::class, 2);
    // Grace time recommended in the README.
    expect(config('heartbeat.unique_for'))->toBeLessThan(10 * 60);
});

it('is ShouldBeUnique, not ShouldBeUniqueUntilProcessing, and tried once', function () {
    // ShouldBeUniqueUntilProcessing keeps its lock when the job fails before
    // starting, which would pause the pings for nothing.
    expect(new PingQueueHeartbeat)
        ->toBeInstanceOf(ShouldBeUnique::class)
        ->not->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and((new PingQueueHeartbeat)->tries)->toBe(1);
});

it('reads its lock lifetime from the config, ignoring values that would never expire', function (mixed $configured, int $expected) {
    config()->set('heartbeat.unique_for', $configured);

    expect((new PingQueueHeartbeat)->uniqueFor())->toBe($expected);
})->with([
    'shipped default' => [300, 300],
    'custom' => [120, 120],
    'zero' => [0, 300],
    'negative' => [-5, 300],
    'blank' => ['', 300],
    'null' => [null, 300],
]);

it('sends a single ping when the workers catch up on a backlog of ping jobs', function () {
    healthyHealthchecks();

    // Workers back after an outage, running the jobs that piled up.
    foreach (range(1, 5) as $job) {
        app()->call([new PingQueueHeartbeat, 'handle']);
    }

    Http::assertSentCount(1);

    $this->travel(PingQueueHeartbeat::MIN_SECONDS_BETWEEN_PINGS + 1)->seconds();
    app()->call([new PingQueueHeartbeat, 'handle']);

    Http::assertSentCount(2);
});

it('still pings when the cache is unavailable', function () {
    healthyHealthchecks();
    Cache::shouldReceive('add')->andThrow(new RuntimeException('MySQL is down'));

    app()->call([new PingQueueHeartbeat, 'handle']);

    Http::assertSentCount(1);
});

it('never fails, only logs a warning, when healthchecks.io fails', function (string $failure) {
    failingHealthchecks($failure);
    config()->set('queue.default', 'sync');
    Log::spy();
    Event::listen(JobFailed::class, fn () => throw new RuntimeException('The ping job failed.'));

    // The sync queue rethrows anything the job throws, so this would fail.
    $this->runScheduled('heartbeat: queue ping');

    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['check'] === 'queue');
})->with(PING_FAILURES);

it('logs nothing when the ping succeeds', function () {
    healthyHealthchecks();
    config()->set('queue.default', 'sync');
    Log::spy();

    $this->runScheduled('heartbeat: queue ping');

    Log::shouldNotHaveReceived('warning');
});
