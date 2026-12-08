<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Pr4w\Heartbeat\Tests\TestCase;

beforeEach(fn () => Queue::fake());

it('pings both URLs directly and shows what each one answered', function () {
    Http::fake(['*' => Http::response('OK')]);

    $exitCode = Artisan::call('heartbeat:ping');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('queue '.TestCase::QUEUE_URL)
        ->and($output)->toContain('scheduler '.TestCase::SCHEDULER_URL)
        ->and(substr_count($output, '200 OK'))->toBe(2)
        ->and($output)->toContain('not through the queue');
    Http::assertSentCount(2);
    Queue::assertNothingPushed();
});

it('fails and shows the reason when a ping fails', function () {
    Http::fake([
        'hc-ping.test/queue-uuid' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        // What healthchecks.io answers for a mistyped UUID.
        'hc-ping.test/scheduler-uuid' => Http::response('OK (not found)'),
    ]);

    $exitCode = Artisan::call('heartbeat:ping');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('cURL error 28: Operation timed out')
        ->and($output)->toContain('200 OK (not found)');
});

it('says which URL is not configured', function () {
    config()->set('heartbeat.urls.queue', null);
    Http::fake(['*' => Http::response('OK')]);

    $exitCode = Artisan::call('heartbeat:ping');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('not configured: set HEARTBEAT_QUEUE_URL')
        ->and($output)->not->toContain('not through the queue');
    Http::assertSentCount(1);
});

it('shows the scheduler ping as off in the usual setup, queue URL only', function () {
    config()->set('heartbeat.urls.scheduler', null);
    Http::fake(['*' => Http::response('OK')]);

    $exitCode = Artisan::call('heartbeat:ping');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('200 OK')
        ->and($output)->toContain('off (optional: urls.scheduler in config/heartbeat.php)');
    Http::assertSentCount(1);
});

it('fails when no URL is configured at all', function () {
    config()->set('heartbeat.urls', ['queue' => null, 'scheduler' => null]);
    Http::fake();

    $exitCode = Artisan::call('heartbeat:ping');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('No heartbeat URL configured');
    Http::assertNothingSent();
});

it('refuses to ping outside the configured environments', function () {
    // e.g. testing a published config, with production's URLs, on a laptop.
    config()->set('heartbeat.environments', ['production']);
    Http::fake();

    $exitCode = Artisan::call('heartbeat:ping');

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Heartbeat is off in this environment [testing]: pings only run in [production]. Use --force');
    Http::assertNothingSent();
});

it('pings anyway with --force', function () {
    config()->set('heartbeat.environments', ['production']);
    Http::fake(['*' => Http::response('OK')]);

    $exitCode = Artisan::call('heartbeat:ping', ['--force' => true]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('Nothing pings it on a schedule in this environment.');
    Http::assertSentCount(2);
});

it('shows a response body as text, never as console markup', function () {
    Http::fake(['*' => Http::response('<error>boom</error>', 500)]);

    Artisan::call('heartbeat:ping');

    expect(Artisan::output())->toContain('500 <error>boom</error>');
});
