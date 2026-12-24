<?php

namespace App\Refresh;

use Closure;
use Illuminate\Redis\Limiters\ConcurrencyLimiter;
use Illuminate\Support\Facades\Redis;

/**
 * Per-account concurrency cap, built on Laravel's Redis concurrency limiter (Redis::funnel /
 * ConcurrencyLimiter). At most `limit` workers may run the critical section for one account at a
 * time; the key is namespaced by account id, so filling one account's slots never blocks workers
 * serving other accounts.
 *
 * Each slot lock carries a TTL (releaseAfter, longer than the job timeout) enforced by Redis, so a
 * worker killed mid-call cannot hold a slot forever -- Redis expires it and the account recovers.
 */
class AccountFunnel
{
    /** Returned by run() when no slot was available. */
    public const REFUSED = '__funnel_refused__';

    public function __construct(
        private int $limit = 2,
        private int $releaseAfter = 30,
        private string $prefix = 'refresh',
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            (int) config('refresh.concurrency_per_account', 2),
            (int) config('refresh.funnel_ttl_seconds', 30),
            (string) config('refresh.cache_prefix', 'refresh'),
        );
    }

    /**
     * Run $critical while holding one of the account's slots, then release it. If no slot is free
     * right now (block 0 -- never wait), returns self::REFUSED without running $critical.
     *
     * @return mixed  $critical's return value, or self::REFUSED
     */
    public function run(int $accountId, Closure $critical): mixed
    {
        try {
            return $this->limiter($accountId)->block(0, $critical);
        } catch (\Illuminate\Contracts\Redis\LimiterTimeoutException) {
            return self::REFUSED;
        }
    }

    /**
     * Take a slot and hold it (released only when its TTL lapses). For tests/diagnostics that need
     * to simulate an in-flight or a crashed worker. Returns true if a slot was taken.
     */
    public function hold(int $accountId): bool
    {
        try {
            return (bool) $this->limiter($accountId)->block(0);
        } catch (\Illuminate\Contracts\Redis\LimiterTimeoutException) {
            return false;
        }
    }

    private function limiter(int $accountId): ConcurrencyLimiter
    {
        return new ConcurrencyLimiter(Redis::connection(), $this->key($accountId), $this->limit, $this->releaseAfter);
    }

    private function key(int $accountId): string
    {
        return "{$this->prefix}:funnel:{$accountId}";
    }
}
