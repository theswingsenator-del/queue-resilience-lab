<?php

namespace App\Refresh;

use Illuminate\Support\Facades\Cache;

/**
 * Per-account rate-limit cooldown, backed by the cache store (Redis in production). When one
 * account is rate limited (HTTP 429), that account is parked for a short, growing window. The
 * key is namespaced by account id, so a 429 on one account never delays jobs for any other
 * account -- that is the mechanism that keeps one noisy account from starving the queue.
 *
 * The self-escalation grows exponentially per account (base * 2^(step-1)) but is capped at
 * maxBackoffSeconds (roughly the upstream's own rate-limit window), so an account recovers
 * quickly once the window ends instead of sitting out a 40s+ park. A server-sent Retry-After is
 * honoured when present and may go higher, but is always bounded by capSeconds so a hostile
 * upstream cannot park an account indefinitely.
 */
class AccountCooldown
{
    public function __construct(
        private int $baseSeconds = 5,
        private int $capSeconds = 60,
        private string $prefix = 'refresh',
        private int $maxBackoffSeconds = 20,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            (int) config('refresh.cooldown_base_seconds', 5),
            (int) config('refresh.cooldown_cap_seconds', 60),
            (string) config('refresh.cache_prefix', 'refresh'),
            (int) config('refresh.cooldown_max_backoff_seconds', 20),
        );
    }

    /** Seconds still remaining on the cooldown, or null if the account is clear. */
    public function secondsRemaining(int $accountId): ?int
    {
        $until = Cache::get($this->untilKey($accountId));

        if ($until === null) {
            return null;
        }

        $remaining = (int) ceil(((float) $until) - microtime(true));

        return $remaining > 0 ? $remaining : null;
    }

    /**
     * Record a 429 for this account and return the cooldown length in seconds. The returned value
     * is the base backoff only; the caller adds a small random spread before releasing the job.
     */
    public function recordRateLimit(int $accountId, ?int $retryAfter = null): int
    {
        // Atomic increment, so two 429s landing at once both count toward the escalation instead of
        // reading the same step and clobbering each other.
        $step = (int) Cache::increment($this->stepKey($accountId));
        if ($step < 1) {
            $step = 1;
        }
        // Keep the step counter alive well past the cooldown so repeated 429s keep escalating.
        Cache::put($this->stepKey($accountId), $step, now()->addSeconds($this->capSeconds * 4));

        $computed = min($this->maxBackoffSeconds, $this->baseSeconds * (2 ** ($step - 1)));
        $delay = $retryAfter !== null
            ? max(1, min($retryAfter, $this->capSeconds))
            : $computed;

        $now = microtime(true);
        // Remember WHEN this cooldown was set, so a late success whose request started before this
        // 429 cannot clear a cooldown it never saw (see clearIfStartedAfter).
        Cache::put($this->setAtKey($accountId), $now, now()->addSeconds($this->capSeconds * 4));
        Cache::put($this->untilKey($accountId), $now + $delay, now()->addSeconds($delay + 1));

        return $delay;
    }

    /** A clean success clears the cooldown so the account recovers immediately. */
    public function clear(int $accountId): void
    {
        Cache::forget($this->untilKey($accountId));
        Cache::forget($this->stepKey($accountId));
        Cache::forget($this->setAtKey($accountId));
    }

    /**
     * Clear the cooldown only if the successful request started AFTER the cooldown was last set.
     * With 2 calls in flight, a request sent before the limit can return 200 after another got 429;
     * clearing then would wipe a fresh cooldown and restart the escalation. A success that started
     * before the cooldown was set is stale news about the pre-limit state, so leave the cooldown.
     */
    public function clearIfStartedAfter(int $accountId, float $requestStartedAt): void
    {
        $setAt = Cache::get($this->setAtKey($accountId));
        if ($setAt !== null && $requestStartedAt < (float) $setAt) {
            return;
        }
        $this->clear($accountId);
    }

    private function untilKey(int $accountId): string
    {
        return "{$this->prefix}:cooldown:until:{$accountId}";
    }

    private function stepKey(int $accountId): string
    {
        return "{$this->prefix}:cooldown:step:{$accountId}";
    }

    private function setAtKey(int $accountId): string
    {
        return "{$this->prefix}:cooldown:setat:{$accountId}";
    }
}
