<?php

namespace App\Jobs;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The BROKEN production handler, kept in the codebase to reproduce the incident and to be the
 * "before" in the before/after comparison. Do not fix this class; the fix lives in RefreshProfile.
 *
 * It models the production code described in the incident spec. The incident spec only describes the data bug,
 * so the in-worker sleeping retry (Http::retry with a random delay) is OUR MODEL of the old code:
 * a common pattern, and the thing that pins a worker to one slow account. Everything else follows
 * the incident spec literally: read `likes` from the top level, default a missing value to zero, ignore the
 * HTTP status and the revision, and mark every response as a successful refresh.
 */
class LegacyRefreshProfile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $profileId)
    {
    }

    public function handle(): void
    {
        $profile = Profile::findOrFail($this->profileId);
        $account = $profile->account;

        $base = rtrim((string) config('refresh.upstream_base_url'), '/');
        $url = sprintf('%s/api/%s/profiles/%s', $base, rawurlencode($account->slug), rawurlencode($profile->username));

        // In-worker sleeping retries (our model of the old code). This blocks the worker for
        // random_int(500, 1500) ms between attempts, which is how one busy account starves the rest.
        // The sleep is kept short enough that three timed-out attempts still finish inside the worker
        // supervisor timeout; the point is that the worker is pinned, not the exact duration.
        $response = Http::withToken($account->api_token)
            ->connectTimeout(2)
            ->timeout(5)
            ->retry(3, fn () => random_int(500, 1500), throw: false)
            ->get($url);

        // The data bug, exactly as described: top-level likes, missing -> 0, status ignored.
        $json = $response->json() ?? [];
        $likes = $json['likes'] ?? 0;

        $profile->update([
            'likes' => $likes,
            'last_attempt_at' => now(),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now(),   // every response is treated as a success
        ]);

        // It believed the job succeeded, so that is what it records.
        RefreshAttempt::create([
            'refresh_id' => (string) Str::uuid(),
            'job_uuid' => (string) ($this->job?->uuid() ?? Str::uuid()),
            'profile_id' => $profile->id,
            'account_id' => $account->id,
            'handler' => 'legacy',
            'upstream_attempt' => 1,
            'queue_attempt' => (int) ($this->job?->attempts() ?? 1),
            'started_at' => now(),
            'finished_at' => now(),
            'http_status' => $response->status(),
            'outcome' => 'success',
            'revision_received' => $json['revision'] ?? null,   // received but ignored
            'applied' => true,
        ]);
    }

    /**
     * The in-worker retries rethrow a transport error on the final attempt, so a job whose last try
     * times out fails here with no attempt row written above. Record one terminal row (no data
     * change) so the run's sampler counts the job instead of waiting for it to the duration cap.
     */
    public function failed(?\Throwable $e): void
    {
        $profile = Profile::find($this->profileId);
        if ($profile === null) {
            return;
        }

        RefreshAttempt::create([
            'refresh_id' => (string) Str::uuid(),
            'job_uuid' => (string) ($this->job?->uuid() ?? Str::uuid()),
            'profile_id' => $profile->id,
            'account_id' => $profile->account_id,
            'handler' => 'legacy',
            'upstream_attempt' => 1,
            'queue_attempt' => (int) ($this->job?->attempts() ?? 1),
            'started_at' => now(),
            'finished_at' => now(),
            'outcome' => 'permanent_error',
            'applied' => false,
            'error_detail' => $e?->getMessage(),
        ]);
    }
}
