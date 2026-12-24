<?php

namespace App\Refresh;

use App\Models\Account;
use App\Models\Profile;
use App\Upstream\ParsedProfile;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes a refresh result to the database. The data write is a compare-and-set on the revision, so
 * even if two workers run the same refresh, or a job is replayed after a crash, stored data only
 * ever moves forward and an older response can never overwrite a newer one.
 *
 * Three distinct questions, three distinct sets of columns:
 *   last attempt  (any outcome)         -> last_attempt_at / last_attempt_outcome
 *   last success  (only a real success) -> last_success_at, likes, revision, data
 *   last failure  (reason + detail)     -> last_failure_at / last_failure_reason / last_failure_detail
 */
class ProfileRefresher
{
    /** 100000 exactly belongs to the 72h group. */
    public function intervalSecondsFor(int $likes): int
    {
        return $likes > 100000 ? 24 * 3600 : 72 * 3600;
    }

    /**
     * Apply a validated profile. Returns success | duplicate_revision | stale_revision.
     * The attempt row is written in the same transaction as the data change.
     *
     * @param  array<string, mixed>  $ctx  jobUuid, eligibleAt, waitMs, upstreamAttempt, queueAttempt
     */
    public function apply(
        Profile $profile,
        Account $account,
        ParsedProfile $parsed,
        string $refreshId,
        string $handler,
        ?int $httpStatus,
        CarbonInterface $startedAt,
        array $ctx = [],
    ): string {
        return DB::transaction(function () use ($profile, $account, $parsed, $refreshId, $handler, $httpStatus, $startedAt, $ctx) {
            $current = DB::table('profiles')->where('id', $profile->id)->lockForUpdate()->first();
            $storedBefore = $current->revision !== null ? (int) $current->revision : null;

            $now = now();

            // Only overwrite display_name when the response actually carried a (string) name; a
            // response with the field missing or non-string must not erase a good stored name.
            $columns = [
                'likes' => $parsed->likes,
                'revision' => $parsed->revision,
                'data' => json_encode($parsed->data),
                'last_attempt_at' => $now,
                'last_attempt_outcome' => 'success',
                'last_success_at' => $now,
                'consecutive_failures' => 0,
                'next_refresh_at' => $this->nextRefreshAt($parsed->likes),
                'refresh_queued_at' => null,
                'updated_at' => $now,
            ];
            if ($parsed->displayName !== null) {
                $columns['display_name'] = $parsed->displayName;
            }

            $affected = DB::table('profiles')
                ->where('id', $profile->id)
                ->where(function ($q) use ($parsed) {
                    $q->whereNull('revision')->orWhere('revision', '<', $parsed->revision);
                })
                ->update($columns);

            if ($affected === 1) {
                $outcome = 'success';
                $applied = true;
            } else {
                // Nothing written to the stored data. Record the attempt and reschedule, touching ONLY
                // last_attempt_* / refresh_queued_at / next_refresh_at -- never updated_at,
                // last_success_at, likes, revision, data or consecutive_failures.
                $outcome = $storedBefore === $parsed->revision ? 'duplicate_revision' : 'stale_revision';
                $applied = false;

                DB::table('profiles')->where('id', $profile->id)->update([
                    'last_attempt_at' => $now,
                    'last_attempt_outcome' => $outcome,
                    'refresh_queued_at' => null,
                    'next_refresh_at' => $this->nextRefreshAt((int) ($current->likes ?? 0)),
                ]);
            }

            $this->writeAttempt($profile, $account, $refreshId, $handler, $outcome, $applied, $startedAt, $ctx, [
                'http_status' => $httpStatus,
                'revision_received' => $parsed->revision,
                'revision_stored_before' => $storedBefore,
            ]);

            return $outcome;
        });
    }

    /**
     * A failed-but-retryable attempt (rate_limited, server_error, timeout). Records the attempt and
     * stamps last_attempt_* on the profile. Does NOT touch likes/revision/data/last_success_at, does
     * NOT mark a final failure, and leaves refresh_queued_at set (the same job will be retried).
     *
     * @param  array<string, mixed>  $ctx
     */
    public function recordRetryable(
        Profile $profile,
        Account $account,
        string $outcome,
        ?string $detail,
        ?int $httpStatus,
        string $refreshId,
        string $handler,
        CarbonInterface $startedAt,
        array $ctx = [],
    ): void {
        DB::transaction(function () use ($profile, $account, $outcome, $detail, $httpStatus, $refreshId, $handler, $startedAt, $ctx) {
            DB::table('profiles')->where('id', $profile->id)->update([
                'last_attempt_at' => now(),
                'last_attempt_outcome' => $outcome,
            ]);

            $this->writeAttempt($profile, $account, $refreshId, $handler, $outcome, false, $startedAt, $ctx, [
                'http_status' => $httpStatus,
                'error_detail' => $this->trim($detail),
            ]);
        });
    }

    /**
     * A deferral: we never called upstream (account cooling down, or the per-account funnel is full).
     * Records the attempt row only; the profile is left completely untouched, and this does NOT count
     * toward the upstream budget.
     *
     * @param  array<string, mixed>  $ctx
     */
    public function recordDeferral(
        Profile $profile,
        Account $account,
        string $refreshId,
        string $handler,
        CarbonInterface $startedAt,
        array $ctx = [],
    ): void {
        $this->writeAttempt($profile, $account, $refreshId, $handler, 'deferred_cooldown', false, $startedAt, $ctx, []);
    }

    /**
     * A final, non-retryable failure (permanent error, invalid response, budget exhausted). Sets the
     * failure fields, bumps consecutive_failures, clears the pending marker and reschedules. Never
     * touches likes/revision/data/last_success_at.
     *
     * By default the next attempt is a 30-minute stopgap. Pass $rescheduleInSeconds to use a
     * specific interval instead: a gone 404/410 profile reschedules at the normal 24h/72h cadence,
     * not in 30 minutes, because it may reappear and there is no point polling it hard.
     *
     * @param  array<string, mixed>  $ctx
     */
    public function recordFinalFailure(
        Profile $profile,
        Account $account,
        string $outcome,
        string $reason,
        ?string $detail,
        ?int $httpStatus,
        string $refreshId,
        string $handler,
        CarbonInterface $startedAt,
        array $ctx = [],
        ?int $rescheduleInSeconds = null,
    ): void {
        DB::transaction(function () use ($profile, $account, $outcome, $reason, $detail, $httpStatus, $refreshId, $handler, $startedAt, $ctx, $rescheduleInSeconds) {
            $now = now();
            $nextRefreshAt = $rescheduleInSeconds !== null
                ? $now->copy()->addSeconds($rescheduleInSeconds)
                : $now->copy()->addMinutes(30);
            DB::table('profiles')->where('id', $profile->id)->update([
                'last_attempt_at' => $now,
                'last_attempt_outcome' => $outcome,
                'last_failure_at' => $now,
                'last_failure_reason' => $reason,
                'last_failure_detail' => $this->trim($detail),
                'consecutive_failures' => DB::raw('consecutive_failures + 1'),
                'refresh_queued_at' => null,
                'next_refresh_at' => $nextRefreshAt,
                'updated_at' => $now,
            ]);

            $this->writeAttempt($profile, $account, $refreshId, $handler, $outcome, false, $startedAt, $ctx, [
                'http_status' => $httpStatus,
                'error_detail' => $this->trim($detail),
            ]);
        });
    }

    private function nextRefreshAt(int $likes): CarbonImmutable
    {
        $base = $this->intervalSecondsFor($likes);
        $jitter = random_int(0, intdiv($base, 20));   // up to 5% early

        return now()->toImmutable()->addSeconds($base - $jitter);
    }

    private function trim(?string $detail): ?string
    {
        return $detail === null ? null : Str::limit($detail, 250, '');
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $extra
     */
    private function writeAttempt(Profile $profile, Account $account, string $refreshId, string $handler, string $outcome, bool $applied, CarbonInterface $startedAt, array $ctx, array $extra): void
    {
        $now = now();
        $eligibleAt = $ctx['eligibleAt'] ?? $startedAt;

        DB::table('refresh_attempts')->insert([
            'refresh_id' => $refreshId,
            'job_uuid' => $ctx['jobUuid'] ?? (string) Str::uuid(),
            'profile_id' => $profile->id,
            'account_id' => $account->id,
            'handler' => $handler,
            'upstream_attempt' => $ctx['upstreamAttempt'] ?? 1,
            'queue_attempt' => $ctx['queueAttempt'] ?? 1,
            'eligible_at' => $eligibleAt,
            'started_at' => $startedAt,
            'finished_at' => $now,
            'wait_ms' => $ctx['waitMs'] ?? 0,
            'duration_ms' => max(0, (int) round(((float) $now->format('U.u') - (float) $startedAt->format('U.u')) * 1000)),
            'http_status' => $extra['http_status'] ?? null,
            'outcome' => $outcome,
            'revision_received' => $extra['revision_received'] ?? null,
            'revision_stored_before' => $extra['revision_stored_before'] ?? null,
            'applied' => $applied,
            'error_detail' => $extra['error_detail'] ?? null,
        ]);
    }
}
