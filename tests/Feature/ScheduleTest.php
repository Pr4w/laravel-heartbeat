<?php

it('schedules both pings every minute, with nothing to add to routes/console.php', function () {
    $events = $this->heartbeatEvents();

    expect($events)->toHaveKeys(['heartbeat: queue ping', 'heartbeat: scheduler ping'])
        ->and($events['heartbeat: queue ping']->expression)->toBe('* * * * *')
        ->and($events['heartbeat: scheduler ping']->expression)->toBe('* * * * *');
});

it('schedules only the pings whose URL is set', function (?string $queue, ?string $scheduler, array $expected) {
    config()->set('heartbeat.urls', ['queue' => $queue, 'scheduler' => $scheduler]);

    expect(array_keys($this->heartbeatEvents()))->toBe($expected);
})->with([
    'no URL (local, staging)' => [null, null, []],
    'blank env values' => ['', '  ', []],
    'queue URL only' => ['https://hc-ping.test/q', null, ['heartbeat: queue ping']],
    'scheduler URL only' => [null, 'https://hc-ping.test/s', ['heartbeat: scheduler ping']],
]);

it('ships production-only, with the scheduler ping off', function () {
    // The package's own defaults, before TestCase overrides them.
    $config = require __DIR__.'/../../config/heartbeat.php';

    expect($config['environments'])->toBe(['production'])
        ->and($config['urls']['scheduler'])->toBeNull();
});

it('schedules nothing outside the configured environments, even with both URLs set', function (array|string $environments, bool $scheduled) {
    // Testbench runs as "testing". The URLs stand for ones committed in a
    // published config, so present on every environment.
    config()->set('heartbeat.environments', $environments);

    expect($this->heartbeatEvents())->toHaveCount($scheduled ? 2 : 0);
})->with([
    'production only (default), on staging or locally' => [['production'], false],
    'none' => [[], false],
    'this environment listed' => [['production', 'testing'], true],
    'wildcard' => [['*'], true],
    'comma-separated string' => ['production, testing', true],
    'single string' => ['testing', true],
]);
