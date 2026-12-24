<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Refresh\ProfileRefresher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SchedulingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function tiers(): array
    {
        return [
            'below 100k -> 72h' => [99999, 72 * 3600],
            '100k exactly -> 72h' => [100000, 72 * 3600],
            'above 100k -> 24h' => [100001, 24 * 3600],
        ];
    }

    #[DataProvider('tiers')]
    public function test_refresh_interval_tier_boundaries(int $likes, int $expectedSeconds): void
    {
        $this->assertSame($expectedSeconds, (new ProfileRefresher)->intervalSecondsFor($likes));
    }

    public function test_apply_sets_next_refresh_within_the_tier_window(): void
    {
        $this->freezeTime();
        $refresher = new ProfileRefresher;

        foreach ([[100001, 24 * 3600], [100000, 72 * 3600]] as [$likes, $base]) {
            $profile = Profile::factory()->create(['revision' => null]);
            $parsed = new \App\Upstream\ParsedProfile($likes, 5, 'N', 'u', ['likes' => $likes, 'revision' => 5]);

            $refresher->apply($profile, $profile->account, $parsed, 'rid-'.$likes, 'fixed', 200, now());

            $profile->refresh();
            $this->assertNotNull($profile->next_refresh_at);
            $seconds = now()->diffInSeconds($profile->next_refresh_at, false);
            $this->assertGreaterThanOrEqual($base - intdiv($base, 20), $seconds, "tier floor (-5% jitter) for likes {$likes}");
            $this->assertLessThanOrEqual($base, $seconds, "tier ceiling for likes {$likes}");
        }
    }

    public function test_schedule_due_dispatches_each_due_profile_once(): void
    {
        Queue::fake();

        $due = Profile::factory()->create(['next_refresh_at' => now()->subMinute(), 'refresh_queued_at' => null]);
        Profile::factory()->create(['next_refresh_at' => now()->addDay()]);       // not due
        $never = Profile::factory()->create(['next_refresh_at' => null]);          // never fetched -> due

        $this->artisan('profiles:schedule-due')->assertSuccessful();
        $this->artisan('profiles:schedule-due')->assertSuccessful();   // a second pass must not re-dispatch

        // The overdue profile and the never-fetched one (NULL next_refresh_at) both dispatch once.
        Queue::assertPushed(RefreshProfile::class, 2);
        Queue::assertPushed(RefreshProfile::class, fn (RefreshProfile $job) => $job->profileId === $due->id);
        Queue::assertPushed(RefreshProfile::class, fn (RefreshProfile $job) => $job->profileId === $never->id);
        Queue::assertPushedOn('refresh', RefreshProfile::class);

        $this->assertNotNull($due->fresh()->refresh_queued_at, 'the due profile must be claimed');
        $this->assertNotNull($never->fresh()->refresh_queued_at, 'the never-fetched profile must be claimed');
    }

    public function test_schedule_due_reclaims_a_stale_claim(): void
    {
        Queue::fake();

        // Claimed over 2 hours ago and still due: the previous job was lost, so re-dispatch.
        $stale = Profile::factory()->create([
            'next_refresh_at' => now()->subHours(5),
            'refresh_queued_at' => now()->subHours(3),
        ]);
        // Claimed just now: still in flight, must NOT be re-dispatched.
        Profile::factory()->create([
            'next_refresh_at' => now()->subHours(5),
            'refresh_queued_at' => now()->subMinutes(5),
        ]);

        $this->artisan('profiles:schedule-due')->assertSuccessful();

        Queue::assertPushed(RefreshProfile::class, 1);
        Queue::assertPushed(RefreshProfile::class, fn (RefreshProfile $job) => $job->profileId === $stale->id);
    }

    public function test_schedule_due_skips_profiles_of_paused_accounts(): void
    {
        Queue::fake();

        $pausedAccount = Account::factory()->create(['paused_at' => now()]);
        $pausedDue = Profile::factory()->for($pausedAccount)->create([
            'next_refresh_at' => now()->subMinute(),
            'refresh_queued_at' => null,
        ]);

        $activeAccount = Account::factory()->create(['paused_at' => null]);
        $activeDue = Profile::factory()->for($activeAccount)->create([
            'next_refresh_at' => now()->subMinute(),
            'refresh_queued_at' => null,
        ]);

        $this->artisan('profiles:schedule-due')->assertSuccessful();

        // Only the active account's profile is dispatched; the paused one is skipped and left unclaimed.
        Queue::assertPushed(RefreshProfile::class, 1);
        Queue::assertPushed(RefreshProfile::class, fn (RefreshProfile $job) => $job->profileId === $activeDue->id);
        $this->assertNull($pausedDue->fresh()->refresh_queued_at, 'a paused account profile must not be claimed');
    }
}
