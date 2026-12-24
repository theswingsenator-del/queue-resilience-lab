<?php

namespace App\Refresh;

use Illuminate\Support\Facades\Redis;

/**
 * Jitter for retry and release delays (backoff, the 429 cooldown spread, and deferrals).
 *
 * A seed is only set during a workload run: WorkloadRun publishes it in Redis under workload:meta, so
 * the jitter VALUES these delays use are reproducible across reruns at the same seed. Overall run
 * wall-clock still varies, because worker scheduling is not seeded. The 24h/72h reschedule jitter in
 * ProfileRefresher::nextRefreshAt uses plain random_int and is not routed through here: it does not
 * affect a sub-minute workload run. In production no seed is set and this returns random_int. The
 * seed is resolved once per instance (one instance per job run) and cached; after a seeded draw the
 * global RNG is reseeded from entropy so nothing else is predictable.
 */
class Jitter
{
    /** false = not resolved yet; null = no seed (true randomness); int = the workload seed. */
    private int|false|null $seed = false;

    /** Jitter in [min, max]. Deterministic from (seed, salt) during a workload run, else random. */
    public function between(int $min, int $max, string $salt): int
    {
        if ($min >= $max) {
            return $max;
        }
        if ($this->seed === false) {
            $this->seed = null;
            try {
                $s = Redis::hget('workload:meta', 'seed');
                if (is_numeric($s)) {
                    $this->seed = (int) $s;
                }
            } catch (\Throwable) {
                // No Redis / no workload: fall back to true randomness.
            }
        }
        if ($this->seed === null) {
            return random_int($min, $max);
        }
        mt_srand($this->seed ^ crc32($salt));
        $value = $min + (mt_rand() % ($max - $min + 1));
        mt_srand();

        return $value;
    }
}
