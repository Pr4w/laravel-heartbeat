<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Pr4w\Heartbeat\Tests\TestCase;

pest()->extend(TestCase::class)->in(__DIR__);

/**
 * Make every ping fail the way healthchecks.io can fail in production.
 */
function failingHealthchecks(string $failure): void
{
    Http::fake(match ($failure) {
        'timeout' => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 5001 milliseconds'),
        'server error' => Http::response('Internal Server Error', 500),
        // healthchecks.io answers 200 to these; only the body says the ping
        // went nowhere.
        'unknown UUID' => Http::response('OK (not found)'),
        'rate limited' => Http::response('OK (rate limited)'),
        'unexpected error' => fn () => throw new RuntimeException('Something else broke'),
    });
}

/** Every way a ping can fail to reach a check. */
const PING_FAILURES = ['timeout', 'server error', 'unknown UUID', 'rate limited', 'unexpected error'];
