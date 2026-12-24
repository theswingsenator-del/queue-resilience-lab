<?php

namespace Tests\Unit;

use App\Refresh\Jitter;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class JitterTest extends TestCase
{
    /**
     * Pinned outputs of the seeded branch at seed 42, computed with the algorithm as it stood before
     * it was extracted into App\Refresh\Jitter. They guard that the extraction did not change the
     * delays a workload run produces. One instance, mirroring one job run (the seed is cached once).
     */
    public function test_seeded_jitter_values_are_pinned(): void
    {
        Redis::hset('workload:meta', 'seed', '42');

        $jitter = new Jitter;

        $this->assertSame(1, $jitter->between(0, 3, 'cooldown:1:0'));
        $this->assertSame(31, $jitter->between(1, 60, 'backoff:7:2'));
        $this->assertSame(2, $jitter->between(0, 3, 'defer:5:1'));

        Redis::del('workload:meta');
    }
}
