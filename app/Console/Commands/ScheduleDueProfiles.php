<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('profiles:schedule-due')]
#[Description('Dispatch a refresh for each due profile, claiming it so it is never queued twice.')]
class ScheduleDueProfiles extends Command
{
    /** A profile whose claim is older than this is treated as a lost job and re-dispatched. */
    private const STALE_CLAIM_HOURS = 2;

    public function handle(): int
    {
        $dispatched = 0;
        $staleBefore = now()->subHours(self::STALE_CLAIM_HOURS);

        Profile::query()
            // A profile is due when it is past next_refresh_at, OR has never been scheduled
            // (next_refresh_at NULL) -- a brand-new profile must get its first refresh.
            ->where(function ($q) {
                $q->whereNull('next_refresh_at')->orWhere('next_refresh_at', '<=', now());
            })
            ->where(function ($q) use ($staleBefore) {
                $q->whereNull('refresh_queued_at')->orWhere('refresh_queued_at', '<', $staleBefore);
            })
            // A paused account is off: never dispatch its profiles.
            ->whereHas('account', fn ($q) => $q->whereNull('paused_at'))
            ->orderBy('id')
            ->lazyById(200)
            ->each(function (Profile $profile) use (&$dispatched, $staleBefore) {
                // When the profile became due -- captured before we overwrite it with the claim time.
                // This is the job's eligible_at, so wait_ms measures real queue latency.
                $eligibleAt = $profile->next_refresh_at;

                // Claim atomically: only the update that sets refresh_queued_at (exactly one worker)
                // gets to dispatch. This, not application logic, is what prevents double queueing.
                $claimed = Profile::query()
                    ->where('id', $profile->id)
                    ->where(function ($q) use ($staleBefore) {
                        $q->whereNull('refresh_queued_at')->orWhere('refresh_queued_at', '<', $staleBefore);
                    })
                    ->update(['refresh_queued_at' => now(), 'updated_at' => DB::raw('updated_at')]);

                if ($claimed === 1) {
                    try {
                        RefreshProfile::dispatch($profile->id, $eligibleAt?->toIso8601String());
                        $dispatched++;
                    } catch (\Throwable $e) {
                        // Dispatch failed (e.g. the queue backend is down): release the claim so the
                        // profile is retried next tick, not stuck for STALE_CLAIM_HOURS.
                        Profile::query()->where('id', $profile->id)
                            ->update(['refresh_queued_at' => null, 'updated_at' => DB::raw('updated_at')]);
                        $this->warn("dispatch failed for profile {$profile->id}: {$e->getMessage()}");
                    }
                }
            });

        $this->info("Dispatched {$dispatched} refresh job(s).");

        return self::SUCCESS;
    }
}
