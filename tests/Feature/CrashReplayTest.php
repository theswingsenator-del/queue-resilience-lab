<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Crash replay, part 1 (the deterministic test; part 2 is the real SIGKILL demo driven by the
 * Makefile). A job that commits and is then redelivered (same payload, same refresh_id) must change
 * the data exactly once: the first delivery applies rev 11, the identical redelivery is a no-op
 * duplicate_revision. This is what makes at-least-once delivery safe.
 */
class CrashReplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_redelivering_the_same_payload_changes_data_once(): void
    {
        $account = Account::factory()->create(['slug' => 'crash-agency', 'api_token' => 'secret']);
        $profile = Profile::factory()->for($account)->withValidData(120000, 10)->create([
            'username' => 'victim',
            'last_success_at' => now()->subDay(),
            'refresh_queued_at' => now(),
        ]);

        Http::fake(['*' => Http::response($this->upstreamBody('new_format_rev11.json', $profile->username), 200)]);

        // The SAME job instance (same refresh_id) handled twice == a commit followed by a redelivery.
        $job = new RefreshProfile($profile->id);
        app()->call([$job, 'handle']);
        $first = $job->lastOutcome;

        app()->call([$job, 'handle']);
        $second = $job->lastOutcome;

        $this->assertSame('success', $first, 'first delivery applies rev 11');
        $this->assertSame('duplicate_revision', $second, 'the identical redelivery is a no-op');

        $profile->refresh();
        $this->assertSame(121000, $profile->likes, 'data reflects exactly one application of rev 11');
        $this->assertSame(11, $profile->revision);
        $this->assertSame(1, Profile::where('account_id', $account->id)->where('username', 'victim')->count(), 'no duplicate profile');

        $attempts = RefreshAttempt::where('profile_id', $profile->id)->orderBy('id')->get();
        $this->assertSame(1, $attempts->where('applied', true)->count(), 'exactly one attempt applied data');
        $this->assertSame('success', $attempts->first()->outcome);
        $this->assertSame('duplicate_revision', $attempts->last()->outcome);
    }
}
