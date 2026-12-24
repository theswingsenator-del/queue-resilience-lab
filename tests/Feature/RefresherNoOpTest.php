<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Refresh\ProfileRefresher;
use App\Upstream\ParsedProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A duplicate or a late (older) response must record the attempt and reschedule the profile, but
 * must not touch the stored data. Before the fix, affected=0 left refresh_queued_at set and
 * next_refresh_at in the past, so schedule-due reclaimed the row every 2 hours forever.
 */
class RefresherNoOpTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function noOpCases(): array
    {
        return [
            'duplicate revision (equal)' => [11, 'duplicate_revision'],
            'stale revision (older)' => [10, 'stale_revision'],
        ];
    }

    #[DataProvider('noOpCases')]
    public function test_no_op_result_reschedules_without_touching_data(int $incomingRevision, string $expectedOutcome): void
    {
        $profile = Profile::factory()->create([
            'likes' => 121000,
            'revision' => 11,
            'data' => ['likes' => 121000, 'revision' => 11],
            'last_success_at' => now()->subDay(),
            'last_attempt_at' => now()->subDay(),
            'last_attempt_outcome' => 'success',
            'consecutive_failures' => 0,
            'next_refresh_at' => now()->subHour(),        // past: it was due
            'refresh_queued_at' => now()->subMinutes(5),  // and claimed by schedule-due
        ]);
        $before = $profile->fresh();

        // The incoming payload carries a DIFFERENT likes (999999) to prove it is ignored.
        $parsed = new ParsedProfile(999999, $incomingRevision, 'Changed Name', 'demo_creator', ['likes' => 999999, 'revision' => $incomingRevision]);
        $outcome = (new ProfileRefresher)->apply($profile, $profile->account, $parsed, 'rid-noop', 'fixed', 200, now());

        $this->assertSame($expectedOutcome, $outcome);

        $after = $profile->fresh();
        // Rescheduled, not stuck.
        $this->assertNull($after->refresh_queued_at, 'refresh_queued_at must be cleared');
        $this->assertNotNull($after->next_refresh_at);
        $this->assertTrue($after->next_refresh_at->isFuture(), 'next_refresh_at must be pushed to the future');
        $this->assertSame($expectedOutcome, $after->last_attempt_outcome, 'the no-op attempt must be recorded on the profile');

        // Stored data untouched.
        $this->assertSame(121000, $after->likes, 'likes must not change');
        $this->assertSame(11, $after->revision, 'revision must not change');
        $this->assertSame([121000, 11], [$after->data['likes'], $after->data['revision']], 'data must not change');
        $this->assertSame(0, $after->consecutive_failures, 'a no-op is not a failure');
        $this->assertSame($before->last_success_at->toDateTimeString(), $after->last_success_at->toDateTimeString(), 'last_success_at must not move');
        $this->assertSame($before->updated_at->toDateTimeString(), $after->updated_at->toDateTimeString(), 'updated_at must not move');

        // A no-op attempt row exists, not applied.
        $attempt = $profile->attempts()->where('outcome', $expectedOutcome)->first();
        $this->assertNotNull($attempt);
        $this->assertFalse((bool) $attempt->applied);
    }
}
