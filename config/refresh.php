<?php

return [
    /*
    | The job class the regression tests dispatch to. Only tests/TestCase.php (runConfiguredRefresh)
    | reads REFRESH_HANDLER, so this seam only points the 8 regression tests at a handler: they run
    | red against the legacy one and green against the fix. The scheduler always dispatches the fixed
    | RefreshProfile, and the load runs choose with `workload:run --handler`; a queued job's class is
    | fixed when it is dispatched.
    */
    'handler' => env('REFRESH_HANDLER', \App\Jobs\RefreshProfile::class),

    // Where the upstream lives. Overridden in the upstream container / tests use Http::fake.
    'upstream_base_url' => env('UPSTREAM_BASE_URL', 'http://upstream:8081'),

    /*
    | Queue-behaviour knobs. Backoff and cooldown are expressed in seconds.
    */

    // Cache key namespace for the per-account cooldown and funnel (Redis in production).
    'cache_prefix' => env('REFRESH_CACHE_PREFIX', 'refresh'),

    // Full-jitter exponential backoff for retryable failures (5xx, timeout).
    'backoff_base_seconds' => (int) env('REFRESH_BACKOFF_BASE', 5),
    'backoff_cap_seconds' => (int) env('REFRESH_BACKOFF_CAP', 60),

    // Per-account rate-limit cooldown (429). Exponential per account, bounded by the cap.
    'cooldown_base_seconds' => (int) env('REFRESH_COOLDOWN_BASE', 5),
    'cooldown_cap_seconds' => (int) env('REFRESH_COOLDOWN_CAP', 60),
    // Cap the SELF-escalation (base*2^(step-1)) at roughly the upstream's own rate-limit window,
    // so an account recovers quickly once the window ends. A server-sent Retry-After may still
    // park it up to cooldown_cap_seconds.
    'cooldown_max_backoff_seconds' => (int) env('REFRESH_COOLDOWN_MAX_BACKOFF', 20),

    // Per-account concurrency cap: at most this many workers call one account's upstream at once.
    'concurrency_per_account' => (int) env('REFRESH_CONCURRENCY_PER_ACCOUNT', 2),
    // Slot TTL: longer than the job timeout (20s) so a worker killed mid-call cannot leave a slot
    // held forever -- the count self-heals once the TTL lapses.
    'funnel_ttl_seconds' => (int) env('REFRESH_FUNNEL_TTL', 30),

    // Retry horizon: no attempt past this many minutes after the first dispatch (overrides $tries).
    'retry_until_minutes' => (int) env('REFRESH_RETRY_UNTIL_MINUTES', 30),

    // Hard budget: never make more than this many real upstream calls for one refresh_id.
    'max_upstream_calls' => (int) env('REFRESH_MAX_UPSTREAM_CALLS', 5),

    // Crash-replay harness only: when true the job SIGKILLs itself right after the commit, before the
    // queue ack, so redelivery can be observed. The Makefile passes it as an env override to one
    // worker, so do NOT config:cache this stack (a cached config freezes env() at build time; see
    // the README note). Never on in production.
    'crash_after_commit' => (bool) env('CRASH_AFTER_COMMIT', false),

    // Real upstream for the "github" account. The token is optional (60 requests/hour without it).
    'github_url' => env('GITHUB_API_URL', 'https://api.github.com'),
    'github_token' => env('GITHUB_TOKEN'),
];
