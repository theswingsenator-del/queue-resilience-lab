<?php

/*
|--------------------------------------------------------------------------
| Fake upstream (local stand-in for the profile API)
|--------------------------------------------------------------------------
| Only served when FAKE_UPSTREAM=true (the "upstream" container and the tests). It never calls
| the real service: it serves fixtures from tests/Fixtures/upstream, driven by the scenario below
| and by per-run state in Redis. Every random decision is a pure function of
| (seed, kind, account, username, nth request for that username), so the same seed gives the same
| responses even when requests arrive concurrently.
*/

return [
    'redis_prefix' => env('FAKE_UPSTREAM_PREFIX', 'fake_upstream'),

    'fixtures_path' => base_path('tests/Fixtures/upstream'),

    'seed' => 42,

    // Dev-only bearer tokens of the fake accounts. Not real credentials.
    'tokens' => [
        'busy-agency' => 'fake-token-busy-agency',
        'quiet-agency' => 'fake-token-quiet-agency',
        'demo-agency' => 'fake-token-demo-agency',
    ],

    // Behaviour of an account unless a run overrides it (POST /_fake/run).
    'defaults' => [
        // Fixture served for a normal request (file name without extension).
        'fixture' => 'new_format_rev11',
        // 429 for the first N seconds after the run starts. 0 = off.
        'rate_limit_for_seconds' => 0,
        // Optional Retry-After header value on those 429s. null = header absent.
        'retry_after' => null,
        // Percent (0-100) of requests answered with HTTP 500 and an empty body.
        'error_500_percent' => 0,
        // Percent of successful responses delayed by slow_seconds (longer than the client timeout).
        'slow_percent' => 0,
        'slow_seconds' => 6,
        // Usernames that get an out-of-order sequence: request 1 -> late_sequence[0], 2 -> [1], ...
        // then back to "fixture". Default sequence: rev 11, then a late rev 10.
        'late_usernames' => [],
        'late_sequence' => ['new_format_rev11', 'new_format_rev10_late'],
        // Delay (ms) applied to every sequence response after the first (the "late" ones).
        'late_delay_ms' => 0,
        // Delay (ms) between the headers and the body (a trickling body). 0 = off.
        'body_delay_ms' => 0,
    ],

    // Per-account overrides of "defaults" that are always on (a run can override them again).
    'accounts' => [],
];
