<?php

namespace App\Jobs;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\AccountCooldown;
use App\Refresh\AccountFunnel;
use App\Refresh\Jitter;
use App\Refresh\ProfileRefresher;
use App\Upstream\InvalidUpstreamResponse;
use App\Upstream\ProfileResponseParser;
use App\Upstream\UpstreamClient;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * The fixed profile-refresh handler.
 *
 * Correctness is owned by the parser (validate before trust) and the refresher (compare-and-set on
 * revision). This job owns the *queue behaviour*: it decides, per outcome, whether to retry with a
 * jittered backoff, defer, or stop -- and it makes sure one rate-limited or slow account cannot
 * delay or starve the others.
 *
 * How one account's 429 is kept from delaying the others:
 *   1. No in-worker sleeping. A worker never blocks on a slow/limited account; it records the
 *      outcome and release()s the job back to the queue with a delay, freeing the worker at once.
 *   2. Per-account cooldown (AccountCooldown), keyed by account id. A 429 parks only that account;
 *      its queued jobs defer cheaply (no upstream call, no budget spent) while every other account
 *      keeps flowing.
 *   3. Per-account concurrency funnel (AccountFunnel), keyed by account id. At most N workers touch
 *      one account's upstream at a time; the rest are turned away cheaply, so a single account can
 *      never occupy the whole worker pool.
 */
class RefreshProfile implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const HANDLER = 'fixed';

    /** Redis hash {profileId => epoch when this profile next becomes eligible}. Observability: it
     *  lets a sampler measure the age of the oldest ready job even after jobs have been released
     *  (Horizon's pushedAt keeps the original dispatch time, which is wrong for a released job). */
    public const ELIGIBLE_KEY = 'refresh:eligible_at';

    /** Not consulted: while retryUntil() is set, the worker checks the time horizon instead of $tries. */
    public int $tries = 50;

    /** Hard wall-clock ceiling for a single run; below the Horizon supervisor timeout (25s). */
    public int $timeout = 20;

    /** Stop after this many *uncaught* exceptions, independent of the time horizon. */
    public int $maxExceptions = 3;

    /**
     * Backoff (seconds) between automatic retries of an UNCAUGHT exception. The normal retryable
     * paths (timeout, 5xx, 429, deferral) release the job themselves with their own computed delay;
     * this only governs a future unexpected throw, so one bug cannot spin in a tight retry loop.
     *
     * @var list<int>
     */
    public array $backoff = [5, 15, 30];

    /** The job is unique (not re-dispatched) for up to an hour while one is pending/running. */
    public int $uniqueFor = 3600;

    public string $refreshId;

    /** ISO-8601 of the very first dispatch; retryUntil() is measured from here. */
    public string $firstDispatchAtIso;

    /** ISO-8601 of when this profile became due (set by the scheduler), updated on each release. */
    public string $eligibleAtIso;

    /** Exposed for assertions in tests; not part of the contract. */
    public ?float $lastReleaseDelay = null;

    public ?string $lastOutcome = null;

    /** The jitter service for retry/release delays (seeded only during a workload run). */
    private Jitter $jitterSvc;

    public function __construct(public int $profileId, ?string $eligibleAtIso = null)
    {
        $this->refreshId = (string) Str::uuid();
        $this->firstDispatchAtIso = CarbonImmutable::now()->toIso8601String();
        $this->eligibleAtIso = $eligibleAtIso ?? $this->firstDispatchAtIso;
        // Horizon only works the 'refresh' queue. Pin every dispatch to it (the scheduler
        // dispatches with no explicit queue), so no refresh can land on an unwatched queue.
        $this->onQueue('refresh');
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    /** Only one in-flight refresh per profile; expires so a dead worker cannot wedge a profile. */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping((string) $this->profileId))
                ->expireAfter(30)
                ->releaseAfter(10),
        ];
    }

    /** Retry horizon. Overrides $tries: no attempt is made past this instant. */
    public function retryUntil(): \DateTimeInterface
    {
        return Carbon::parse($this->firstDispatchAtIso)
            ->addMinutes((int) config('refresh.retry_until_minutes', 30));
    }

    public function handle(
        UpstreamClient $client,
        ProfileResponseParser $parser,
        ProfileRefresher $refresher,
        AccountCooldown $cooldown,
        AccountFunnel $funnel,
        Jitter $jitter,
    ): void {
        $this->jitterSvc = $jitter;
        // Reset the process peak so memory_peak_mb in the log is this job's peak, not the worker's
        // lifetime peak across every job it has run.
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $profile = Profile::find($this->profileId);
        if (! $profile) {
            return;
        }
        /** @var Account $account */
        $account = $profile->account;

        $startedAt = now();
        $eligibleAt = CarbonImmutable::parse($this->eligibleAtIso);
        $startUnix = (float) $startedAt->format('U.u');
        $dispatchUnix = (float) $eligibleAt->format('U.u');

        // Two DIFFERENT quantities, logged under distinct names so they are never confused:
        //  - age_since_dispatch_ms  = start - the ORIGINAL dispatch/eligible time. It grows across
        //    releases, because a released job is re-queued from its original payload: the in-memory
        //    change to $this->eligibleAtIso does not survive the round trip, so here it is always the
        //    first dispatch.
        //  - wait_since_eligible_ms = start - the LATEST eligible time, advanced on every release and
        //    kept in Redis (ELIGIBLE_KEY). This is what the workload report's wait columns measure.
        $ageSinceDispatchMs = (int) max(0, round(($startUnix - $dispatchUnix) * 1000));
        $latestEligibleUnix = $dispatchUnix;
        try {
            $v = Redis::hget(self::ELIGIBLE_KEY, (string) $this->profileId);
            if (is_numeric($v)) {
                $latestEligibleUnix = (float) $v;
            }
        } catch (\Throwable) {
            // Observability only; fall back to the dispatch eligible.
        }
        $waitSinceEligibleMs = (int) max(0, round(($startUnix - $latestEligibleUnix) * 1000));

        Context::add('refresh_id', $this->refreshId);

        // Prior real upstream attempts for this refresh (deferrals and the terminal budget row excluded).
        $spent = RefreshAttempt::where('refresh_id', $this->refreshId)
            ->whereNotIn('outcome', ['deferred_cooldown', 'budget_exhausted'])
            ->count();

        $ctx = [
            'jobUuid' => $this->job?->uuid(),
            'eligibleAt' => $eligibleAt,
            'waitMs' => $ageSinceDispatchMs,
            'waitSinceEligibleMs' => $waitSinceEligibleMs,
            'ageSinceDispatchMs' => $ageSinceDispatchMs,
            'queueAttempt' => (int) ($this->job?->attempts() ?? 1),
            'upstreamAttempt' => $spent + 1,
        ];

        // --- Budget: never make more than N real upstream calls for one refresh_id. ---
        $budget = (int) config('refresh.max_upstream_calls', 5);
        if ($spent >= $budget) {
            $refresher->recordFinalFailure($profile, $account, 'budget_exhausted', 'budget_exhausted',
                "no success after {$spent} upstream attempts", null, $this->refreshId, self::HANDLER, $startedAt, $ctx);
            $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'budget_exhausted', 'upstream_attempt' => $spent]);
            $this->lastOutcome = 'budget_exhausted';
            $this->fail(new \RuntimeException("refresh budget exhausted for profile {$profile->id}"));

            return;
        }

        // --- Paused account: a paused account is off, not throttled. Record one permanent_error
        // (account_paused), clear the pending marker, leave data untouched, and end the job WITHOUT
        // releasing it. The scheduler also skips paused accounts, so this is the backstop for a job
        // already queued when the pause landed. ---
        if ($account->paused_at !== null) {
            $refresher->recordFinalFailure($profile, $account, 'permanent_error', 'account_paused',
                null, null, $this->refreshId, self::HANDLER, $startedAt, $ctx);
            $this->lastOutcome = 'permanent_error';
            $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'permanent_error', 'reason' => 'account_paused']);

            return;
        }

        // --- Cooldown gate: this account was rate limited recently. Defer cheaply, no upstream call. ---
        if (($remaining = $cooldown->secondsRemaining($account->id)) !== null) {
            $refresher->recordDeferral($profile, $account, $this->refreshId, self::HANDLER, $startedAt, $ctx);
            $this->lastOutcome = 'deferred_cooldown';
            $delay = $remaining + $this->jitterSvc->between(0, 3, "cooldowngate:{$this->profileId}:{$ctx['queueAttempt']}");
            $this->logLine('release', $profile, $account, $ctx, ['outcome' => 'deferred_cooldown', 'reason' => 'account_cooldown', 'release_delay_s' => $delay]);
            $this->releaseFor($delay, $startedAt);

            return;
        }

        // --- Concurrency funnel: run the upstream call under a per-account slot (at most N in
        // flight). Each slot self-expires after a TTL longer than the job timeout, so a worker
        // killed mid-call cannot wedge the account. If no slot is free, defer cheaply without
        // touching upstream. ---
        $result = $funnel->run($account->id, function () use ($client, $parser, $refresher, $cooldown, $profile, $account, $startedAt, $spent, $ctx) {
            $fetchStartedAt = microtime(true);
            try {
                $response = $client->fetch($account, $profile->username);
            } catch (ConnectionException $e) {
                // A transport failure before/while connecting: a real timeout, or a refused/dead-host
                // connection. Both are retryable with full-jitter backoff and leave data untouched,
                // but they are recorded under distinct outcomes so a refused host is not mislabelled.
                $outcome = $this->classifyTransport($e);
                $refresher->recordRetryable($profile, $account, $outcome, $e->getMessage(), null,
                    $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->lastOutcome = $outcome;
                $delay = $this->jitteredBackoff($spent);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => $outcome, 'release_delay_s' => $delay]);
                $this->releaseFor($delay, $startedAt);

                return;
            }

            // Classify on the STATUS first; the body is read only for a 2xx. A non-2xx response
            // (429/5xx/404/...) is decided on its status alone and its body is never pulled into
            // memory, so a huge error page costs nothing.
            $status = $response->status();

            // --- 429: rate limited. Park the account, record, release with jitter. ---
            if ($status === 429) {
                $retryAfter = $this->retryAfterSeconds($response->header('Retry-After'));
                $base = $cooldown->recordRateLimit($account->id, $retryAfter);
                $delay = $base + $this->jitterSvc->between(0, 3, "cooldown:{$this->profileId}:{$spent}");
                $refresher->recordRetryable($profile, $account, 'rate_limited', null, $status,
                    $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->lastOutcome = 'rate_limited';
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'rate_limited', 'http_status' => 429, 'release_delay_s' => $delay]);
                $this->releaseFor($delay, $startedAt);

                return;
            }

            // --- 5xx (incl. empty 500): transient server error. Retry with full-jitter backoff. ---
            if ($status >= 500) {
                $refresher->recordRetryable($profile, $account, 'server_error', 'http_'.$status, $status,
                    $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->lastOutcome = 'server_error';
                $delay = $this->jitteredBackoff($spent);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'server_error', 'http_status' => $status, 'release_delay_s' => $delay]);
                $this->releaseFor($delay, $startedAt);

                return;
            }

            // --- 404 / 410: the profile is gone. Permanent, no retry. It may reappear, so reschedule
            // at the normal 24h/72h cadence (from the stored likes) rather than the 30-minute failure
            // stopgap -- there is no point polling a gone profile hard. ---
            if ($status === 404 || $status === 410) {
                $refresher->recordFinalFailure($profile, $account, 'permanent_error', 'http_'.$status,
                    null, $status, $this->refreshId, self::HANDLER, $startedAt, $ctx,
                    $refresher->intervalSecondsFor((int) ($profile->likes ?? 0)));
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'permanent_error', 'http_status' => $status]);
                $this->lastOutcome = 'permanent_error';
                $this->fail(new \RuntimeException("profile gone ({$status}) for profile {$profile->id}"));

                return;
            }

            // --- 401: our credentials are bad for the whole account. Pause it, permanent, no retry.
            // Resume with `accounts:resume {slug}` once the token is fixed. ---
            if ($status === 401) {
                $account->forceFill(['paused_at' => now()])->save();
                $refresher->recordFinalFailure($profile, $account, 'permanent_error', 'http_401_auth',
                    'account paused on auth failure', $status, $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'permanent_error', 'http_status' => $status, 'reason' => 'account_paused']);
                $this->lastOutcome = 'permanent_error';
                $this->fail(new \RuntimeException("auth failed (401); account {$account->id} paused"));

                return;
            }

            // --- 403: forbidden for THIS profile (blocked or private), not the whole account. Fail
            // just this profile permanently; do not pause the account, so its other profiles keep
            // refreshing. ---
            if ($status === 403) {
                $refresher->recordFinalFailure($profile, $account, 'permanent_error', 'http_403_forbidden',
                    'profile forbidden (blocked or private)', $status, $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'permanent_error', 'http_status' => $status, 'reason' => 'profile_forbidden']);
                $this->lastOutcome = 'permanent_error';
                $this->fail(new \RuntimeException("profile forbidden (403) for profile {$profile->id}"));

                return;
            }

            // --- Any other non-2xx: treat as permanent rather than hammer upstream. ---
            if ($status < 200 || $status >= 300) {
                $refresher->recordFinalFailure($profile, $account, 'permanent_error', 'http_'.$status,
                    null, $status, $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'permanent_error', 'http_status' => $status]);
                $this->lastOutcome = 'permanent_error';
                $this->fail(new \RuntimeException("unexpected status {$status} for profile {$profile->id}"));

                return;
            }

            // --- 2xx: read the body under a hard size cap (streamed, stopping at the ceiling so an
            // oversized body never fully enters memory), then validate before trusting it. An
            // oversized or malformed body is permanent (invalid_response), not retryable. ---
            try {
                $body = $client->readBounded($response);
                $parsed = $parser->parse($status, $body);
            } catch (ConnectionException|\GuzzleHttp\Exception\GuzzleException|\GuzzleHttp\Psr7\Exception\TimeoutException $e) {
                // Headers arrived but the body stalled or the connection dropped mid-read. Retryable,
                // data left untouched -- the same path as a connect/response transport failure.
                $outcome = $this->classifyTransport($e);
                $refresher->recordRetryable($profile, $account, $outcome, $e->getMessage(), $status,
                    $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->lastOutcome = $outcome;
                $delay = $this->jitteredBackoff($spent);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => $outcome, 'http_status' => $status, 'release_delay_s' => $delay]);
                $this->releaseFor($delay, $startedAt);

                return;
            } catch (InvalidUpstreamResponse $e) {
                $refresher->recordFinalFailure($profile, $account, 'invalid_response', $e->reason,
                    $e->getMessage(), $status, $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'invalid_response', 'http_status' => $status, 'reason' => $e->reason]);
                $this->lastOutcome = 'invalid_response';
                $this->fail(new \RuntimeException("invalid upstream response ({$e->reason}) for profile {$profile->id}"));

                return;
            }

            // Guard: the upstream must describe the profile we asked about. A mismatched username
            // means a wrong or swapped record; reject it as invalid and never apply it.
            // Usernames are compared case-insensitively: creator handles are not case-sensitive, so
            // "ProbeUser" and "probeuser" are the same profile, not a swapped record.
            if ($parsed->username !== null && strcasecmp($parsed->username, $profile->username) !== 0) {
                $refresher->recordFinalFailure($profile, $account, 'invalid_response', 'username_mismatch',
                    "upstream returned '{$parsed->username}' for '{$profile->username}'", $status,
                    $this->refreshId, self::HANDLER, $startedAt, $ctx);
                $this->logLine('attempt', $profile, $account, $ctx, ['outcome' => 'invalid_response', 'http_status' => $status, 'reason' => 'username_mismatch']);
                $this->lastOutcome = 'invalid_response';
                $this->fail(new \RuntimeException("username mismatch for profile {$profile->id}"));

                return;
            }

            // Clean read: clear any lingering cooldown (but only if this request started after the
            // cooldown was set, so a late pre-limit 200 can't wipe a fresh cooldown) and apply via
            // compare-and-set.
            $cooldown->clearIfStartedAfter($account->id, $fetchStartedAt);
            $outcome = $refresher->apply($profile, $account, $parsed, $this->refreshId, self::HANDLER, $status, $startedAt, $ctx);
            $this->lastOutcome = $outcome;
            $this->logLine('attempt', $profile, $account, $ctx, [
                'outcome' => $outcome,
                'http_status' => $status,
                'revision_received' => $parsed->revision,
                'body_bytes' => strlen($body),
            ]);

            // Crash-replay harness only (CRASH_AFTER_COMMIT): the data + attempt row are now committed.
            // SIGKILL this worker once, so the queue must redeliver the reserved job; the replay then
            // completes as duplicate_revision. Guarded by a one-shot Redis flag. Inert unless armed.
            if ($outcome === 'success') {
                $this->maybeCrashAfterCommit();
            }
        });

        // No slot was free: defer without calling upstream, so one hot account cannot starve others.
        if ($result === AccountFunnel::REFUSED) {
            $refresher->recordDeferral($profile, $account, $this->refreshId, self::HANDLER, $startedAt, $ctx);
            $this->lastOutcome = 'deferred_cooldown';
            $delay = 1 + $this->jitterSvc->between(0, 3, "defer:{$this->profileId}:{$ctx['queueAttempt']}");
            $this->logLine('release', $profile, $account, $ctx, ['outcome' => 'deferred_cooldown', 'reason' => 'account_funnel_full', 'release_delay_s' => $delay]);
            $this->releaseFor($delay, $startedAt);
        }
    }

    /**
     * The worker calls this once a job is finally dead: it exhausted the retry horizon on transient
     * failures, or threw an uncaught exception. Terminal outcomes already recorded by handle()
     * (permanent_error, invalid_response, budget_exhausted) are left as-is; this only records a
     * final failure for the "gave up after retrying" path, and always clears the pending marker.
     * Idempotent: it never writes a second terminal row for a refresh already concluded in handle().
     */
    public function failed(?\Throwable $e): void
    {
        $profile = Profile::find($this->profileId);
        if (! $profile) {
            return;
        }

        $alreadyConcluded = RefreshAttempt::where('refresh_id', $this->refreshId)
            ->whereIn('outcome', ['success', 'permanent_error', 'invalid_response', 'budget_exhausted'])
            ->exists();

        if ($alreadyConcluded) {
            // Belt-and-braces: make sure the profile is not left stuck as queued.
            Profile::where('id', $this->profileId)->whereNotNull('refresh_queued_at')
                ->update(['refresh_queued_at' => null]);

            return;
        }

        app(ProfileRefresher::class)->recordFinalFailure(
            $profile, $profile->account, 'permanent_error', 'retries_exhausted',
            $e?->getMessage(), null, $this->refreshId, self::HANDLER, now(), [
                'jobUuid' => $this->job?->uuid(),
                'eligibleAt' => CarbonImmutable::parse($this->eligibleAtIso),
            ],
        );

        Log::channel('refresh')->error('failed', [
            'event' => 'failed',
            'account_id' => $profile->account_id,
            'profile_id' => $this->profileId,
            'refresh_id' => $this->refreshId,
            'job_uuid' => $this->job?->uuid(),
            'error' => $e?->getMessage(),
        ]);
    }

    /** Full-jitter exponential backoff: random in [1, min(cap, base * 2^attempt)]. Base 5s, cap 60s. */
    private function jitteredBackoff(int $priorAttempts): int
    {
        $base = (int) config('refresh.backoff_base_seconds', 5);
        $cap = (int) config('refresh.backoff_cap_seconds', 60);
        $ceiling = min($cap, $base * (2 ** $priorAttempts));

        return $this->jitterSvc->between(1, max(1, $ceiling), "backoff:{$this->profileId}:{$priorAttempts}");
    }

    /** Record the chosen delay (for tests), advance eligible_at, and release without blocking. */
    private function releaseFor(int $delay, \DateTimeInterface $startedAt): void
    {
        $this->lastReleaseDelay = $delay;
        $eligibleAt = CarbonImmutable::now()->addSeconds($delay);
        // The next run's wait is measured from now + delay (when it becomes eligible again).
        $this->eligibleAtIso = $eligibleAt->toIso8601String();
        // Publish the new eligibility so a sampler sees the real wait, not the stale dispatch time.
        try {
            Redis::hset(self::ELIGIBLE_KEY, (string) $this->profileId, (string) $eligibleAt->format('U.u'));
        } catch (\Throwable) {
            // Observability only; never let it affect the release.
        }
        $this->release($delay);
    }

    /** Crash-replay harness: hard-kill this worker once, after a committed success. */
    private function maybeCrashAfterCommit(): void
    {
        if (! config('refresh.crash_after_commit')) {
            return;
        }
        if (Redis::get('refresh:crash_done')) {
            return;
        }
        Redis::set('refresh:crash_done', '1');
        Log::channel('refresh')->warning('crash_after_commit', [
            'event' => 'crash_after_commit',
            'profile_id' => $this->profileId,
            'refresh_id' => $this->refreshId,
            'pid' => getmypid(),
        ]);
        if (function_exists('posix_kill')) {
            posix_kill((int) getmypid(), SIGKILL);
        }
        exit(137);
    }

    private function retryAfterSeconds(?string $header): ?int
    {
        if ($header === null || $header === '') {
            return null;
        }
        if (is_numeric($header)) {
            return (int) $header;
        }

        // Retry-After may also be an HTTP date. Parse it and take the seconds from now; the caller
        // still bounds this by the hard cap (cooldown_cap_seconds).
        try {
            $seconds = (int) ceil(now()->diffInSeconds(Carbon::parse($header), false));

            return $seconds > 0 ? $seconds : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Classify a transport failure: a genuine cURL timeout (errno 28) stays `timeout`; anything else
     * (connection refused, DNS failure, a redirect to a dead host) is `connection_error`. When no
     * cURL errno is available (e.g. a hand-thrown exception in a test) fall back to the message.
     */
    private function classifyTransport(\Throwable $e): string
    {
        $errno = null;
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof \GuzzleHttp\Exception\ConnectException && method_exists($cur, 'getHandlerContext')) {
                $context = $cur->getHandlerContext();
                if (isset($context['errno'])) {
                    $errno = (int) $context['errno'];
                    break;
                }
            }
        }
        if ($errno === 28) {
            return 'timeout';   // CURLE_OPERATION_TIMEDOUT
        }
        if ($errno !== null) {
            return 'connection_error';
        }

        return Str::contains(Str::lower($e->getMessage()), ['timed out', 'timeout'])
            ? 'timeout'
            : 'connection_error';
    }

    /**
     * One structured log line per decision. Never logs the API token, Authorization header or raw body.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $fields
     */
    private function logLine(string $event, Profile $profile, Account $account, array $ctx, array $fields): void
    {
        Log::channel('refresh')->info($event, array_merge([
            'event' => $event,
            'account_id' => $account->id,
            'account_slug' => $account->slug,
            'profile_id' => $profile->id,
            'username' => $profile->username,
            'refresh_id' => $this->refreshId,
            'job_uuid' => $ctx['jobUuid'] ?? null,
            'queue_attempt' => $ctx['queueAttempt'] ?? 1,
            'upstream_attempt' => $ctx['upstreamAttempt'] ?? 1,
            'wait_since_eligible_ms' => $ctx['waitSinceEligibleMs'] ?? 0,
            'age_since_dispatch_ms' => $ctx['ageSinceDispatchMs'] ?? 0,
            'memory_peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
        ], $fields));
    }
}
