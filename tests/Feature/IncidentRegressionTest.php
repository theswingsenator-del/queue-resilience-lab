<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Regression tests for the correct behaviour required by the incident spec. They run against whichever
 * handler config/refresh.php selects. Against the LEGACY handler they FAIL on purpose (RED), each
 * by an assertion, demonstrating the bug; against the fixed handler these same tests must pass,
 * unchanged.
 *
 * A profile starts from its last valid value: likes 120000, revision 10 (the numbers in the incident spec).
 */
class IncidentRegressionTest extends TestCase
{
    use RefreshDatabase;

    private Account $account;

    private Profile $profile;

    private string $originalSuccessAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->account = Account::factory()->create(['slug' => 'busy-agency', 'api_token' => 'secret-token']);
        $this->profile = Profile::factory()->for($this->account)->withValidData(120000, 10)->create([
            'username' => 'demo_creator',
            'last_success_at' => now()->subDay(),
        ]);
        // The last successful refresh before this run; a failure or duplicate must leave it untouched.
        $this->originalSuccessAt = $this->profile->last_success_at->toDateTimeString();
    }

    private function fixture(string $file): string
    {
        return (string) file_get_contents(__DIR__.'/../Fixtures/upstream/'.$file);
    }

    private function fakeOnce(mixed $response): void
    {
        Http::fake(['*' => $response]);
    }

    // --- The response-format bug: the new shape must be accepted ------------------------------

    public function test_new_response_format_is_accepted_and_stored(): void
    {
        $this->fakeOnce(Http::response($this->fixture('new_format_rev11.json'), 200));

        $this->runConfiguredRefresh($this->profile->id);

        $this->profile->refresh();
        $this->assertSame(121000, $this->profile->likes, 'new-format likes must be read from profile.likes, not defaulted to 0');
        $this->assertSame(11, $this->profile->revision, 'revision must advance to 11');
        $this->assertTrue($this->profile->last_success_at?->isToday() ?? false, 'a real success must set last_success_at');
    }

    // --- Failed or malformed requests must not erase data or count as success -----------------

    public static function failingResponses(): array
    {
        return [
            // Note: a timeout is covered by test_timeout_is_recorded_as_a_failed_attempt, not here.
            // The legacy handler throws before writing, so it happens to PRESERVE the data on a
            // timeout; the real defect there is that it records no failed attempt at all.
            '429 without Retry-After' => ['status_429'],
            '500 empty body' => ['status_500'],
            'malformed body' => ['malformed'],
            'missing likes' => ['missing_likes'],
        ];
    }

    #[DataProvider('failingResponses')]
    public function test_failed_request_keeps_last_value_and_is_not_a_success(string $kind): void
    {
        $this->fakeOnce(match ($kind) {
            'status_429' => Http::response('', 429),
            'status_500' => Http::response('', 500),
            'timeout' => fn () => throw new ConnectionException('Connection timed out'),
            'malformed' => Http::response($this->fixture('malformed.txt'), 200),
            'missing_likes' => Http::response($this->fixture('missing_likes_new.json'), 200),
        });

        $this->runConfiguredRefresh($this->profile->id);

        $this->profile->refresh();
        $this->assertSame(120000, $this->profile->likes, 'a failed/invalid response must not change the last valid likes');
        $this->assertSame(10, $this->profile->revision, 'a failed/invalid response must not change the revision');
        $this->assertSame(
            $this->originalSuccessAt,
            $this->profile->last_success_at?->toDateTimeString(),
            'a failed/invalid response must NOT move last_success_at',
        );
        $this->assertFalse(
            RefreshAttempt::where('profile_id', $this->profile->id)->where('outcome', 'success')->exists(),
            'a failed/invalid response must not leave a success attempt row',
        );
    }

    public function test_timeout_is_recorded_as_a_failed_attempt(): void
    {
        $this->fakeOnce(fn () => throw new ConnectionException('Connection timed out'));

        $this->runConfiguredRefresh($this->profile->id);

        $this->profile->refresh();
        // The data must be preserved...
        $this->assertSame(120000, $this->profile->likes, 'a timeout must not change the last valid likes');
        $this->assertSame(10, $this->profile->revision, 'a timeout must not change the revision');
        $this->assertSame(
            $this->originalSuccessAt,
            $this->profile->last_success_at?->toDateTimeString(),
            'a timeout must NOT move last_success_at',
        );
        // ...and the timeout must be visible as a failed attempt, not silently swallowed or counted
        // as a success. The old handler throws and records no attempt; the outcome shown is the seeded value.
        $this->assertNotNull($this->profile->last_attempt_at, 'the attempt must be recorded');
        $this->assertContains(
            $this->profile->last_attempt_outcome,
            ['timeout', 'server_error'],
            'a timeout must be classified as a failure outcome, got: '.var_export($this->profile->last_attempt_outcome, true),
        );
    }

    // --- Duplicate execution: one profile, one data change ------------------------------------

    public function test_duplicate_execution_changes_data_once(): void
    {
        Http::fake(['*' => Http::response($this->fixture('new_format_rev11.json'), 200)]);

        $this->runConfiguredRefresh($this->profile->id);      // first delivery applies rev 11
        $afterFirst = $this->profile->fresh();

        $this->runConfiguredRefresh($this->profile->id);      // identical second delivery
        $this->profile->refresh();

        // Exactly one profile, and the value reflects a single application of rev 11.
        $this->assertSame(121000, $this->profile->likes, 'the value must reflect one correct application of rev 11');
        $this->assertSame(11, $this->profile->revision, 'revision must be 11');
        $this->assertSame(
            1,
            Profile::where('account_id', $this->account->id)->where('username', 'demo_creator')->count(),
            'a duplicate execution must not create a second profile',
        );

        // Two attempts recorded; exactly one actually applied data; the second is a no-op duplicate.
        $attempts = RefreshAttempt::where('profile_id', $this->profile->id)->orderBy('id')->get();
        $this->assertCount(2, $attempts, 'both executions must be recorded as attempts');
        $this->assertSame(1, $attempts->where('applied', true)->count(), 'exactly one attempt may apply data');
        $this->assertSame('success', $attempts->first()->outcome, 'first delivery: success');
        $this->assertTrue((bool) $attempts->first()->applied, 'first delivery must be applied');
        $this->assertSame('duplicate_revision', $attempts->last()->outcome, 'second identical delivery: duplicate_revision');
        $this->assertFalse((bool) $attempts->last()->applied, 'second delivery must NOT apply data');

        // The second run must not move updated_at or last_success_at: nothing changed.
        $this->assertSame(
            $afterFirst->updated_at->toDateTimeString(),
            $this->profile->updated_at->toDateTimeString(),
            'updated_at must not move on a duplicate run',
        );
        $this->assertSame(
            $afterFirst->last_success_at->toDateTimeString(),
            $this->profile->last_success_at->toDateTimeString(),
            'last_success_at must not move on a duplicate run',
        );
    }

    // --- An older revision arriving last must not overwrite newer data ------------------------

    public function test_older_revision_arriving_last_does_not_overwrite(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->fixture('new_format_rev11.json'), 200)        // rev 11, likes 121000
            ->push($this->fixture('new_format_rev10_late.json'), 200)]); // rev 10 (late), likes 120000

        $this->runConfiguredRefresh($this->profile->id);   // applies rev 11
        $this->runConfiguredRefresh($this->profile->id);   // late rev 10 arrives

        $this->profile->refresh();
        $this->assertSame(121000, $this->profile->likes, 'a late older revision must not overwrite 121000');
        $this->assertSame(11, $this->profile->revision, 'revision must stay at 11');
        $this->assertTrue(
            RefreshAttempt::where('profile_id', $this->profile->id)->where('outcome', 'stale_revision')->exists(),
            'the late older response must be recorded as stale_revision',
        );
    }
}
