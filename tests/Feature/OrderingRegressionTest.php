<?php

namespace Tests\Feature;

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The out-of-order bug on its own: an older revision delivered AFTER a newer one.
 *
 * This uses the OLD (top-level likes) response shape on purpose. The old handler parses both values
 * correctly, so the only thing that can go wrong is ordering: it applies rev 11 (121000) and then
 * overwrites it with the late rev 10 (120000). The fix keeps 121000 and records the late response as
 * stale_revision. IncidentRegressionTest covers the late revision through the new response shape;
 * this isolates the ordering guarantee with a shape the old handler reads cleanly.
 */
class OrderingRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/upstream/'.$name));
    }

    private function seedProfile(): Profile
    {
        $account = Account::create(['slug' => 'ord-agency', 'name' => 'Ord Agency', 'api_token' => 'ord-token']);

        return Profile::create([
            'account_id' => $account->id,
            'username' => 'demo_creator',
            'likes' => 120000,
            'revision' => 10,
            'last_success_at' => now()->subDay(),
        ]);
    }

    public function test_old_handler_ends_on_the_older_revision(): void
    {
        $profile = $this->seedProfile();
        Http::fake(['*' => Http::sequence()
            ->push($this->fixture('old_format_rev11.json'), 200)    // likes 121000, rev 11
            ->push($this->fixture('old_format_rev10.json'), 200)]); // likes 120000, rev 10 (late)

        dispatch_sync(new LegacyRefreshProfile($profile->id));
        $profile->refresh();
        $this->assertSame(121000, $profile->likes, 'legacy applies the newer revision first');

        dispatch_sync(new LegacyRefreshProfile($profile->id));
        $profile->refresh();
        $this->assertSame(120000, $profile->likes, 'legacy then overwrites with the older revision: the ordering bug');
    }

    public function test_fix_keeps_the_newer_revision(): void
    {
        config(['refresh.handler' => RefreshProfile::class]);
        $profile = $this->seedProfile();
        Http::fake(['*' => Http::sequence()
            ->push($this->fixture('old_format_rev11.json'), 200)
            ->push($this->fixture('old_format_rev10.json'), 200)]);

        $this->runConfiguredRefresh($profile->id);   // applies rev 11
        $this->runConfiguredRefresh($profile->id);   // late rev 10 arrives

        $profile->refresh();
        $this->assertSame(121000, $profile->likes, 'the fix keeps the newer revision');
        $this->assertSame(11, $profile->revision, 'revision stays at 11');
        $this->assertTrue(
            RefreshAttempt::where('profile_id', $profile->id)->where('outcome', 'stale_revision')->exists(),
            'the late older response is recorded as stale_revision',
        );
    }
}
