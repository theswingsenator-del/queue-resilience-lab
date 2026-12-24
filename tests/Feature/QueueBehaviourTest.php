<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Refresh\AccountCooldown;
use App\Refresh\AccountFunnel;
use App\Upstream\UpstreamClient;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Queue behaviour and fairness. These run the job's handle() directly (so release()/fail()
 * are observed as decisions, not as a real re-queue) and assert on the recorded attempt, the stored
 * data, the per-account cooldown, and the chosen release delay.
 */
class QueueBehaviourTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $slug, string $token = 'secret-token'): Account
    {
        return Account::factory()->create(['slug' => $slug, 'api_token' => $token]);
    }

    private function profile(Account $account, string $username = 'alice'): Profile
    {
        return Profile::factory()->for($account)->withValidData(120000, 10)->create([
            'username' => $username,
            'last_success_at' => now()->subDay(),
            'refresh_queued_at' => now()->subMinute(),
        ]);
    }

    /** Run the fixed job's handle() in-process, returning the instance for assertions. */
    private function runJob(RefreshProfile $job): RefreshProfile
    {
        app()->call([$job, 'handle']);

        return $job;
    }

    private function assertDataUntouched(Profile $profile): void
    {
        $fresh = $profile->fresh();
        $this->assertSame(120000, $fresh->likes, 'likes must survive the failure');
        $this->assertSame(10, $fresh->revision, 'revision must survive the failure');
        $this->assertSame(
            $profile->last_success_at->toDateTimeString(),
            $fresh->last_success_at->toDateTimeString(),
            'last_success_at must not move on a failure',
        );
    }

    // --- 429: rate limit sets a per-account cooldown and releases with a jittered delay ---------

    public function test_rate_limit_sets_cooldown_and_releases_within_range(): void
    {
        $account = $this->account('acct-429');
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response('', 429)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('rate_limited', $job->lastOutcome);
        // base 5s + jitter 0..3
        $this->assertNotNull($job->lastReleaseDelay);
        $this->assertGreaterThanOrEqual(5, $job->lastReleaseDelay);
        $this->assertLessThanOrEqual(8, $job->lastReleaseDelay);

        $this->assertNotNull(
            AccountCooldown::fromConfig()->secondsRemaining($account->id),
            'the account must be parked on a cooldown',
        );
        $this->assertDataUntouched($profile);

        $attempt = RefreshAttempt::where('profile_id', $profile->id)->latest('id')->first();
        $this->assertSame('rate_limited', $attempt->outcome);
        $this->assertSame(429, $attempt->http_status);
    }

    // --- Fairness: a cooling-down account defers without upstream and without spending budget ----

    public function test_cooldown_deferral_does_not_call_upstream_or_spend_budget(): void
    {
        $account = $this->account('acct-cool');
        $profile = $this->profile($account);
        AccountCooldown::fromConfig()->recordRateLimit($account->id);   // already parked
        Http::fake();                                                   // nothing should be sent

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('deferred_cooldown', $job->lastOutcome);
        $this->assertNotNull($job->lastReleaseDelay, 'a deferral must re-queue with a delay');
        Http::assertNothingSent();

        // The deferral is recorded but does NOT count as an upstream attempt (budget preserved).
        $this->assertSame(1, RefreshAttempt::where('profile_id', $profile->id)->where('outcome', 'deferred_cooldown')->count());
        $this->assertSame(0, RefreshAttempt::where('profile_id', $profile->id)->whereNotIn('outcome', ['deferred_cooldown', 'budget_exhausted'])->count());
        $this->assertDataUntouched($profile);
    }

    // --- Fairness headline: one account's 429 never blocks a different account ------------------

    public function test_a_busy_accounts_cooldown_does_not_block_a_different_account(): void
    {
        $busy = $this->account('busy-agency', 'tok-busy');
        $quiet = $this->account('quiet-agency', 'tok-quiet');
        $busyProfile = $this->profile($busy, 'busy_creator');
        $quietProfile = $this->profile($quiet, 'jordan');

        AccountCooldown::fromConfig()->recordRateLimit($busy->id);      // busy account is parked

        // The quiet account's upstream is healthy; the busy account's would 429 again if hit.
        Http::fake([
            '*quiet-agency*' => Http::response($this->upstreamBody('new_format_rev11.json', $quietProfile->username), 200),
            '*busy-agency*' => Http::response('', 429),
        ]);

        $busyJob = $this->runJob(new RefreshProfile($busyProfile->id));
        $quietJob = $this->runJob(new RefreshProfile($quietProfile->id));

        // Busy account: deferred cheaply, upstream never touched, data intact.
        $this->assertSame('deferred_cooldown', $busyJob->lastOutcome);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), 'busy-agency'));
        $this->assertSame(120000, $busyProfile->fresh()->likes);

        // Quiet account: flows through to a real success, unaffected by the busy account's limit.
        $this->assertSame('success', $quietJob->lastOutcome);
        $this->assertSame(121000, $quietProfile->fresh()->likes);
        $this->assertSame(11, $quietProfile->fresh()->revision);
    }

    // --- A 429 does not block via a blocking sleep: the worker returns fast ---------------------

    public function test_rate_limit_does_not_block_the_worker_with_a_sleep(): void
    {
        $account = $this->account('acct-nosleep');
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response('', 429)]);

        $start = microtime(true);
        $this->runJob(new RefreshProfile($profile->id));
        $elapsed = microtime(true) - $start;

        // A naive sleep(backoff) would take >=5s; the job must record and return in well under that.
        $this->assertLessThan(2.0, $elapsed, 'the worker must not sleep for the backoff');
    }

    // --- 5xx is retryable with full-jitter backoff ---------------------------------------------

    public function test_server_error_is_retryable_with_backoff(): void
    {
        $account = $this->account('acct-500');
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response('', 500)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('server_error', $job->lastOutcome);
        $this->assertGreaterThanOrEqual(1, $job->lastReleaseDelay);
        $this->assertLessThanOrEqual(5, $job->lastReleaseDelay);   // first attempt: [1, min(60, 5*2^0)]
        $this->assertDataUntouched($profile);
        $this->assertSame('server_error', RefreshAttempt::where('profile_id', $profile->id)->latest('id')->first()->outcome);
    }

    // --- Connection timeout is classified as a failure and retried ------------------------------

    public function test_timeout_is_classified_and_retried(): void
    {
        $account = $this->account('acct-timeout');
        $profile = $this->profile($account);
        Http::fake(['*' => fn () => throw new ConnectionException('Connection timed out')]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('timeout', $job->lastOutcome);
        $this->assertGreaterThanOrEqual(1, $job->lastReleaseDelay);
        $this->assertDataUntouched($profile);
        $this->assertSame('timeout', $profile->fresh()->last_attempt_outcome);
    }

    // --- 404: permanent, no retry --------------------------------------------------------------

    public function test_not_found_is_permanent_and_not_retried(): void
    {
        $account = $this->account('acct-404');
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response('', 404)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('permanent_error', $job->lastOutcome);
        $this->assertNull($job->lastReleaseDelay, 'a permanent error must NOT be released for retry');
        $this->assertDataUntouched($profile);

        $fresh = $profile->fresh();
        $this->assertNull($fresh->refresh_queued_at, 'the pending marker must be cleared');
        $this->assertSame(1, $fresh->consecutive_failures);
        $this->assertSame('permanent_error', $fresh->last_attempt_outcome);
    }

    // --- 404/410 reschedules at the normal 24h/72h cadence, not the 30-minute failure stopgap ----

    public function test_not_found_reschedules_at_the_normal_interval(): void
    {
        $this->freezeTime();
        $account = $this->account('acct-410-reschedule');
        $profile = $this->profile($account);   // likes 120000 -> 24h tier
        Http::fake(['*' => Http::response('', 410)]);

        $this->runJob(new RefreshProfile($profile->id));

        $seconds = now()->diffInSeconds($profile->fresh()->next_refresh_at, false);
        // ~24h minus up to 5% jitter -- never the 30-minute (1800s) stopgap other failures use.
        $this->assertGreaterThan(22 * 3600, $seconds, 'a gone profile reschedules at ~24h, not in 30 minutes');
        $this->assertLessThanOrEqual(24 * 3600, $seconds);
    }

    // --- 401: bad credentials pause the whole account -------------------------------------------

    public function test_auth_failure_pauses_the_account(): void
    {
        $account = $this->account('acct-401');
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response('', 401)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('permanent_error', $job->lastOutcome);
        $this->assertNull($job->lastReleaseDelay);
        $this->assertNotNull($account->fresh()->paused_at, 'an auth failure must pause the account');
        $this->assertDataUntouched($profile);
    }

    // --- An oversized 2xx body is rejected while reading, before it fills memory -----------------

    public function test_oversized_response_is_rejected_before_it_fills_memory(): void
    {
        $account = $this->account('acct-big');
        $profile = $this->profile($account);

        // A 2xx body just over the 1 MB ceiling. readBounded() stops at the ceiling and throws, so
        // the body is never fully parsed; the attempt is invalid_response / response_too_large and
        // the stored data is left intact.
        $tooBig = str_repeat('a', UpstreamClient::MAX_BODY_BYTES + 1);
        Http::fake(['*' => Http::response($tooBig, 200)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('invalid_response', $job->lastOutcome);
        $this->assertNull($job->lastReleaseDelay, 'an oversized response is permanent, not retried');
        $this->assertDataUntouched($profile);

        $fresh = $profile->fresh();
        $this->assertSame('response_too_large', $fresh->last_failure_reason);

        $attempt = RefreshAttempt::where('profile_id', $profile->id)->latest('id')->first();
        $this->assertSame('invalid_response', $attempt->outcome);
        $this->assertSame(200, $attempt->http_status);
    }

    // --- A well-formed 200 for the WRONG username is rejected, data untouched --------------------

    public function test_username_mismatch_is_rejected_and_data_untouched(): void
    {
        $account = $this->account('acct-mismatch');
        $profile = $this->profile($account, 'alice');   // we asked about "alice"
        // A well-formed 200 (likes 121000, revision 11) that describes someone else.
        Http::fake(['*' => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/username_mismatch.json'), 200)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('invalid_response', $job->lastOutcome);
        $this->assertNull($job->lastReleaseDelay, 'a mismatched record is permanent, not retried');
        $this->assertDataUntouched($profile);

        $fresh = $profile->fresh();
        $this->assertSame('username_mismatch', $fresh->last_failure_reason);

        $attempt = RefreshAttempt::where('profile_id', $profile->id)->latest('id')->first();
        $this->assertSame('invalid_response', $attempt->outcome);
        $this->assertSame(200, $attempt->http_status);
    }

    // --- Budget: at most N real upstream calls per refresh_id -----------------------------------

    public function test_budget_is_exhausted_after_five_upstream_attempts(): void
    {
        $account = $this->account('acct-budget');
        $profile = $this->profile($account);

        // Five prior real upstream attempts already recorded for this refresh_id.
        RefreshAttempt::factory()->count(5)->create([
            'refresh_id' => 'rid-budget',
            'profile_id' => $profile->id,
            'account_id' => $account->id,
            'outcome' => 'server_error',
            'applied' => false,
        ]);

        Http::fake();   // must not be hit

        $job = new RefreshProfile($profile->id);
        $job->refreshId = 'rid-budget';
        $this->runJob($job);

        $this->assertSame('budget_exhausted', $job->lastOutcome);
        Http::assertNothingSent();
        $this->assertTrue(
            RefreshAttempt::where('refresh_id', 'rid-budget')->where('outcome', 'budget_exhausted')->exists(),
            'the budget-exhausted terminal attempt must be recorded',
        );
        $this->assertNull($profile->fresh()->refresh_queued_at);
    }

    // --- self-escalating cooldown is capped so a rate-limited account recovers fast -------------

    public function test_self_escalating_cooldown_is_capped_for_fast_recovery(): void
    {
        $cooldown = new AccountCooldown(5, 60, 'refresh', 20);

        $delays = [];
        for ($i = 0; $i < 6; $i++) {
            $delays[] = $cooldown->recordRateLimit(42);   // repeated 429s, no Retry-After
        }
        // base 5 -> 5, 10, then capped at the 20s window instead of climbing to 40/80.
        $this->assertSame([5, 10, 20, 20, 20, 20], $delays,
            'self-escalation must cap at the window length so recovery is fast');

        // A real server Retry-After is still honoured above the self-cap, bounded by the hard cap.
        $this->assertSame(45, $cooldown->recordRateLimit(99, 45), 'a real Retry-After is honoured');
        $this->assertSame(60, $cooldown->recordRateLimit(99, 120), 'Retry-After is bounded by the hard cap');
    }

    // --- eligible_at / wait_ms are real (the fairness metrics depend on them) -------------------

    public function test_eligible_at_and_wait_ms_reflect_real_queue_latency(): void
    {
        $account = $this->account('acct-wait');
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response($this->upstreamBody('new_format_rev11.json', $profile->username), 200)]);

        $becameDue = now()->subSeconds(10);
        $job = new RefreshProfile($profile->id, $becameDue->toIso8601String());
        $this->runJob($job);

        $attempt = RefreshAttempt::where('refresh_id', $job->refreshId)->first();
        $this->assertNotNull($attempt);
        $this->assertGreaterThanOrEqual(9000, $attempt->wait_ms, 'wait_ms must measure time from eligible to start');
        $this->assertLessThan(20000, $attempt->wait_ms);
        $this->assertSame($becameDue->toDateTimeString(), $attempt->eligible_at->toDateTimeString());
        $this->assertNotNull($attempt->job_uuid);
    }

    // --- The API token never appears in the refresh log ----------------------------------------

    public function test_api_token_never_appears_in_the_refresh_log(): void
    {
        $token = 'super-secret-token-SHOULD-NOT-LEAK';
        $account = $this->account('acct-log', $token);
        $profile = $this->profile($account);
        Http::fake(['*' => Http::response($this->upstreamBody('new_format_rev11.json', $profile->username), 200)]);

        $logPath = storage_path('logs/refresh-testing.log');
        @unlink($logPath);

        $this->runJob(new RefreshProfile($profile->id));

        $this->assertFileExists($logPath, 'the refresh channel must write a line');
        $contents = (string) file_get_contents($logPath);
        $this->assertStringNotContainsString($token, $contents, 'the API token must never be logged');
        $this->assertStringNotContainsString('Authorization', $contents, 'the Authorization header must never be logged');
        $this->assertStringContainsString('"outcome":"success"', $contents, 'the success decision must be logged as JSON');
        $this->assertStringContainsString($account->slug, $contents, 'the log identifies the account by slug');
    }

    // --- A paused account's job stops: one permanent_error, no release, data untouched -----------

    public function test_paused_account_job_stops_without_retry(): void
    {
        $account = $this->account('acct-paused');
        $account->forceFill(['paused_at' => now()])->save();
        $profile = $this->profile($account);
        Http::fake();   // must never be called

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('permanent_error', $job->lastOutcome);
        $this->assertNull($job->lastReleaseDelay, 'a paused account must NOT be released for retry');
        Http::assertNothingSent();

        $fresh = $profile->fresh();
        $this->assertNull($fresh->refresh_queued_at, 'the pending marker must be cleared');
        $this->assertSame('permanent_error', $fresh->last_attempt_outcome);
        $this->assertSame('account_paused', $fresh->last_failure_reason);
        $this->assertDataUntouched($profile);

        // Exactly one attempt row, and it is the permanent_error (no deferral, no second row).
        $attempts = RefreshAttempt::where('profile_id', $profile->id)->get();
        $this->assertCount(1, $attempts);
        $this->assertSame('permanent_error', $attempts->first()->outcome);
    }

    // --- A funnel slot frees itself after its TTL even if never released ------------------------

    public function test_funnel_slot_frees_itself_after_its_ttl(): void
    {
        // Small TTL so the test can prove self-heal with a real sleep. The ConcurrencyLimiter uses
        // real-clock Redis key expiries, so Carbon time-travel cannot free a slot here. A unique
        // prefix isolates these Redis keys from any other run.
        $funnel = new AccountFunnel(limit: 2, releaseAfter: 2, prefix: 'ftest_'.uniqid());
        $accountId = 4242;

        // Fill both slots and leave them held (simulate workers killed mid-call, never releasing).
        $this->assertTrue($funnel->hold($accountId));
        $this->assertTrue($funnel->hold($accountId));
        $this->assertFalse($funnel->hold($accountId), 'the account is at its concurrency cap');

        // Past the TTL, the leaked slots expire on their own and the account is usable again.
        sleep(3);
        $this->assertTrue($funnel->hold($accountId), 'the TTL must free a slot a dead worker never released');
    }

    // --- A third concurrent acquire on the same account is refused (cap is 2) -------------------

    public function test_third_concurrent_acquire_is_refused(): void
    {
        // Long TTL so nothing self-expires during the test; unique prefix keeps keys isolated.
        $funnel = new AccountFunnel(limit: 2, releaseAfter: 30, prefix: 'ftest_'.uniqid());
        $accountId = 4343;

        $this->assertTrue($funnel->hold($accountId), 'first slot acquired');
        $this->assertTrue($funnel->hold($accountId), 'second slot acquired');
        $this->assertFalse($funnel->hold($accountId), 'third concurrent acquire refused: at most 2 per account');

        // run() on a saturated account returns the REFUSED sentinel and never enters the critical section.
        $ran = false;
        $result = $funnel->run($accountId, function () use (&$ran) {
            $ran = true;

            return 'done';
        });
        $this->assertSame(AccountFunnel::REFUSED, $result, 'run() must defer when no slot is free');
        $this->assertFalse($ran, 'the critical section must not run while the account is at its cap');
    }

    // --- WithoutOverlapping is on RefreshProfile itself, keyed by profile ------------------------

    public function test_refresh_profile_blocks_two_workers_on_the_same_profile(): void
    {
        $job = new RefreshProfile(4242);

        $overlap = collect($job->middleware())->first(fn ($m) => $m instanceof WithoutOverlapping);
        $this->assertNotNull($overlap, 'RefreshProfile must carry WithoutOverlapping middleware');

        // Keyed by the profile id, and the lock must outlive the job timeout so a dead worker frees it.
        $this->assertSame('4242', $this->middlewareProp($overlap, 'key'));
        $this->assertGreaterThan(
            $job->timeout,
            (int) $this->middlewareProp($overlap, 'expiresAfter'),
            'the overlap lock must expire later than the job timeout'
        );
        $this->assertSame(10, (int) $this->middlewareProp($overlap, 'releaseAfter'));

        // ShouldBeUnique only stops a *second dispatch*; it does not stop two workers from running a
        // job that is already queued. WithoutOverlapping is what does that.
        $this->assertInstanceOf(ShouldBeUnique::class, $job);
        $this->assertSame('4242', $job->uniqueId());
    }

    // --- A non-timeout transport failure is classified as connection_error, still retryable -------

    public function test_connection_refused_is_classified_as_connection_error(): void
    {
        $account = $this->account('acct-refused');
        $profile = $this->profile($account);
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect to host port 8081: Connection refused')]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('connection_error', $job->lastOutcome, 'a refused connection is not a timeout');
        $this->assertNotNull($job->lastReleaseDelay, 'a connection error is retried with backoff');
        $this->assertDataUntouched($profile);
        $this->assertSame('connection_error', RefreshAttempt::where('profile_id', $profile->id)->latest('id')->first()->outcome);
    }

    // --- Retry-After as an HTTP date is honoured, not just whole seconds ------------------------

    public function test_retry_after_http_date_is_honoured(): void
    {
        $account = $this->account('acct-retry-date');
        $profile = $this->profile($account);
        $when = now()->addSeconds(30)->toRfc7231String();   // an HTTP-date, ~30s out
        Http::fake(['*' => Http::response('', 429, ['Retry-After' => $when])]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('rate_limited', $job->lastOutcome);
        // ~30s from the date (allow a little clock movement) plus up to 3s of jitter.
        $this->assertGreaterThanOrEqual(28, $job->lastReleaseDelay);
        $this->assertLessThanOrEqual(33, $job->lastReleaseDelay);
        $this->assertNotNull(AccountCooldown::fromConfig()->secondsRemaining($account->id));
    }

    // --- Usernames compare case-insensitively (creator handles are not case-sensitive) ---------

    public function test_username_comparison_is_case_insensitive(): void
    {
        $account = $this->account('acct-case');
        $profile = $this->profile($account, 'probeuser');   // stored lowercase
        // A well-formed rev-11 body whose username is the SAME handle in a different case.
        $body = $this->upstreamBody('new_format_rev11.json', 'ProbeUser');
        Http::fake(['*' => Http::response($body, 200)]);

        $job = $this->runJob(new RefreshProfile($profile->id));

        $this->assertSame('success', $job->lastOutcome, 'a case-different handle is the same profile, not a mismatch');
        $this->assertSame(121000, $profile->fresh()->likes);
    }

    private function middlewareProp(object $middleware, string $name): mixed
    {
        $property = new \ReflectionProperty($middleware, $name);
        $property->setAccessible(true);

        return $property->getValue($middleware);
    }
}
