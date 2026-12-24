<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 401 pauses the whole account (bad credentials); `accounts:resume` un-pauses it. 403 is per-profile
 * (blocked or private), so it fails just that profile and must not pause the account.
 */
class AccountResumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_resume_clears_paused_at(): void
    {
        $account = Account::factory()->create(['slug' => 'paused-co', 'paused_at' => now()]);

        $this->artisan('accounts:resume', ['slug' => 'paused-co'])->assertSuccessful();

        $this->assertNull($account->fresh()->paused_at);
    }

    public function test_resume_reports_an_unknown_slug(): void
    {
        $this->artisan('accounts:resume', ['slug' => 'nope'])->assertFailed();
    }

    public function test_forbidden_fails_only_the_profile_and_does_not_pause_the_account(): void
    {
        $account = Account::factory()->create(['slug' => 'acct-403', 'api_token' => 'tok']);
        $profile = Profile::factory()->for($account)->withValidData(120000, 10)->create([
            'username' => 'alice',
            'last_success_at' => now()->subDay(),
            'refresh_queued_at' => now()->subMinute(),
        ]);
        Http::fake(['*' => Http::response('', 403)]);

        $job = new RefreshProfile($profile->id);
        app()->call([$job, 'handle']);

        $this->assertSame('permanent_error', $job->lastOutcome);
        $this->assertNull($account->fresh()->paused_at, 'a 403 must not pause the whole account');

        $fresh = $profile->fresh();
        $this->assertSame(120000, $fresh->likes, 'data is untouched');
        $this->assertSame('http_403_forbidden', $fresh->last_failure_reason);
    }
}
