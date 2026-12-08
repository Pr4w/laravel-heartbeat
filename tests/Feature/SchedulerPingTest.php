<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Pr4w\Heartbeat\Heartbeat;
use Pr4w\Heartbeat\Tests\TestCase;

it('pings the scheduler URL straight from the scheduler, without the queue', function () {
    Http::fake(['*' => Http::response('OK')]);
    Queue::fake();

    $event = $this->runScheduled('heartbeat: scheduler ping');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === TestCase::SCHEDULER_URL);
    Queue::assertNothingPushed();
    expect($event->exitCode)->toBe(0);
});

it('never fails the scheduled task, only logs a warning, when healthchecks.io fails', function (string $failure) {
    failingHealthchecks($failure);
    Log::spy();

    $event = $this->runScheduled('heartbeat: scheduler ping');

    expect($event->exitCode)->toBe(0);
    Log::shouldHaveReceived('warning')
        ->once()
        ->withArgs(fn (string $message, array $context) => $context['check'] === 'scheduler');
})->with(PING_FAILURES);

it('gives up after the configured timeout, never waiting forever', function (mixed $configured, int $expected) {
    config()->set('heartbeat.timeout', $configured);
    $options = [];
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response('OK');
    });

    app(Heartbeat::class)->ping(Heartbeat::SCHEDULER);

    expect($options['timeout'])->toBe($expected)
        ->and($options['connect_timeout'])->toBe($expected);
})->with([
    'shipped default' => [5, 5],
    'custom' => [2, 2],
    // Zero means "no timeout" to Guzzle.
    'zero' => [0, 5],
    'blank' => ['', 5],
    'null' => [null, 5],
]);

it('keeps the ping URL out of the logs', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect for '.TestCase::SCHEDULER_URL));
    Log::spy();

    $result = app(Heartbeat::class)->ping(Heartbeat::SCHEDULER);

    expect($result->error)->toBe('cURL error 7: Failed to connect for [scheduler URL]');
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context) => ! str_contains($context['error'], 'scheduler-uuid'));
});

it('survives a broken log channel', function () {
    failingHealthchecks('timeout');
    Log::shouldReceive('warning')->andThrow(new RuntimeException('Log file not writable'));

    $result = app(Heartbeat::class)->ping(Heartbeat::SCHEDULER);

    expect($result->successful())->toBeFalse();
});
