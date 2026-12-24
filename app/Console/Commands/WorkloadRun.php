<?php

namespace App\Console\Commands;

use App\Jobs\LegacyRefreshProfile;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/**
 * The before/after load run. Resets everything, seeds a fixed, seeded population, points the fake upstream
 * at a reproducible failure scenario, dispatches one job per profile to the "refresh" queue (run on
 * Horizon, 4 processes), then samples queue depth and the age of the oldest ready job every second
 * until the queue drains. The same --seed makes legacy and fixed directly comparable.
 */
class WorkloadRun extends Command
{
    protected $signature = 'workload:run {--handler=fixed : legacy|fixed} {--seed=42} {--duration=240 : max seconds to sample}';

    protected $description = 'Reset, seed, drive the fake upstream, dispatch all jobs, and sample until drained.';

    // A job is done for this cycle once it reaches any of these: it applied data, or got a definitive
    // non-newer answer (duplicate/stale), or failed permanently. None of these are retried.
    private const TERMINAL = ['success', 'duplicate_revision', 'stale_revision', 'permanent_error', 'invalid_response', 'budget_exhausted'];

    public function handle(): int
    {
        $handler = $this->option('handler');
        if (! in_array($handler, ['legacy', 'fixed'], true)) {
            $this->error("handler must be legacy or fixed");

            return self::FAILURE;
        }
        $seed = (int) $this->option('seed');

        $this->resetState();
        [$byAccount, $ids] = $this->seed();
        $this->configureFake($seed);

        $runStart = (float) now()->format('U.u');
        Redis::hmset('workload:meta', [
            'handler' => $handler,
            'seed' => (string) $seed,
            'run_start' => (string) $runStart,
            'total' => (string) count($ids),
        ]);
        // Every profile is eligible from t=0; the fixed job updates its own entry on each release.
        foreach ($ids as $pid) {
            Redis::hset(RefreshProfile::ELIGIBLE_KEY, (string) $pid, (string) $runStart);
        }

        $this->dispatchAll($handler, $byAccount);
        $this->info("Dispatched ".count($ids)." {$handler} jobs to queue 'refresh' (seed {$seed}).");

        $this->sampleUntilDrained($ids, $byAccount, $runStart, (int) $this->option('duration'));

        // Out-of-order protection: for the fixed handler, refresh the 3 late-revision profiles a
        // second time. Their first served 2xx was the fresh rev 11 (success); the fake now serves the
        // late, older rev 10, which must be refused (stale_revision) and must not touch stored data.
        if ($handler === 'fixed') {
            $this->secondRoundLateRevision($byAccount);
        }

        return self::SUCCESS;
    }

    /**
     * Re-dispatch the 3 late-revision profiles and wait until each records a fresh terminal outcome.
     * With the 429 window long past, the fake serves each its late rev 10 on this second served call.
     *
     * @param  array<string, list<int>>  $byAccount
     */
    private function secondRoundLateRevision(array $byAccount): void
    {
        $latePids = array_slice($byAccount['busy-agency'] ?? [], 0, 3);
        if ($latePids === []) {
            return;
        }
        $this->info('Second round: re-fetching the 3 late-revision profiles to serve the stale rev 10...');

        $mark = now();
        $nowIso = $mark->toIso8601String();
        foreach ($latePids as $pid) {
            Redis::hset(RefreshProfile::ELIGIBLE_KEY, (string) $pid, (string) now()->format('U.u'));
            RefreshProfile::dispatch($pid, $nowIso)->onQueue('refresh');
        }

        $deadline = microtime(true) + 90;
        while (microtime(true) < $deadline) {
            $done = DB::table('refresh_attempts')
                ->whereIn('profile_id', $latePids)
                ->whereIn('outcome', self::TERMINAL)
                ->where('started_at', '>=', $mark->format('Y-m-d H:i:s'))
                ->distinct('profile_id')->count('profile_id');
            if ($done >= count($latePids)) {
                $this->info('Second round complete.');

                return;
            }
            usleep(1_000_000);
        }
        $this->warn('Second round timed out before all late profiles concluded.');
    }

    private function resetState(): void
    {
        DB::table('refresh_attempts')->delete();
        Profile::query()->delete();
        Account::query()->delete();

        Redis::del('workload:meta', 'workload:samples', RefreshProfile::ELIGIBLE_KEY, 'refresh:crash_done');
        // The per-account cooldown lives in the cache store (its own Redis db + prefix), not the
        // default connection, so flush the cache to clear it. Accounts are recreated with fresh ids
        // each run anyway, but this stops any stale key lingering.
        Cache::flush();
        // The funnel lives on the default Redis connection (ConcurrencyLimiter); clear its keys.
        foreach (Redis::keys('refresh:funnel:*') as $k) {
            Redis::del($this->stripPrefix($k));
        }
        // Flush any leftover jobs on the refresh queue (pending, delayed, reserved) so a previous
        // run's released/delayed jobs cannot bleed into this one and stall the drain.
        foreach (Redis::keys('*queues:refresh*') as $k) {
            Redis::del($this->stripPrefix($k));
        }
        // The fake's reset is DELETE /_fake/run (there is no /_fake/reset route); throw if it fails.
        Http::delete($this->fake('/_fake/run'))->throw();
    }

    /**
     * @return array{0: array<string, list<int>>, 1: list<int>}
     */
    private function seed(): array
    {
        $plan = [
            ['slug' => 'busy-agency', 'token' => 'fake-token-busy-agency', 'count' => 40, 'likes' => 120000],
            ['slug' => 'quiet-agency', 'token' => 'fake-token-quiet-agency', 'count' => 10, 'likes' => 120000],
            ['slug' => 'demo-agency', 'token' => 'fake-token-demo-agency', 'count' => 5, 'likes' => 50000],
        ];

        $byAccount = [];
        $ids = [];
        foreach ($plan as $p) {
            $account = Account::forceCreate([
                'name' => ucwords(str_replace('-', ' ', $p['slug'])),
                'slug' => $p['slug'],
                'api_token' => $p['token'],
            ]);
            $byAccount[$p['slug']] = [];
            for ($i = 0; $i < $p['count']; $i++) {
                $profile = Profile::forceCreate([
                    'account_id' => $account->id,
                    'username' => "{$p['slug']}-{$i}",
                    'display_name' => "{$p['slug']} {$i}",
                    'likes' => $p['likes'],
                    'revision' => 10,
                    'data' => ['likes' => $p['likes'], 'revision' => 10],
                    'last_success_at' => now()->subDays(2),
                    'next_refresh_at' => now()->subMinute(),
                    'refresh_queued_at' => now(),   // claimed, so the scheduler won't double-dispatch
                ]);
                $byAccount[$p['slug']][] = $profile->id;
                $ids[] = $profile->id;
            }
        }

        return [$byAccount, $ids];
    }

    private function configureFake(int $seed): void
    {
        // busy-agency: a 20s 429 window (no Retry-After) + general server churn. 3 of its profiles
        // get a late older revision on their second fetch. quiet/demo stay healthy-ish.
        $late = ['busy-agency-0', 'busy-agency-1', 'busy-agency-2'];

        Http::post($this->fake('/_fake/run'), [
            'seed' => $seed,
            'defaults' => [
                'fixture' => 'new_format_rev11',
                'error_500_percent' => 10,
                'slow_percent' => 5,
                'slow_seconds' => 6,
            ],
            'accounts' => [
                'busy-agency' => [
                    'rate_limit_for_seconds' => 20,
                    'retry_after' => null,
                    'late_usernames' => $late,
                    'late_delay_ms' => 200,
                ],
            ],
        ])->throw();
    }

    /**
     * @param  array<string, list<int>>  $byAccount
     */
    private function dispatchAll(string $handler, array $byAccount): void
    {
        $nowIso = now()->toIso8601String();
        foreach ($byAccount as $ids) {
            foreach ($ids as $pid) {
                if ($handler === 'legacy') {
                    LegacyRefreshProfile::dispatch($pid)->onQueue('refresh');
                } else {
                    RefreshProfile::dispatch($pid, $nowIso)->onQueue('refresh');
                }
            }
        }
    }

    /**
     * Sample once a second until the queue drains. The wait signal is the age of the oldest *ready*
     * job (eligible_at <= now) taken from the queue's own eligibility hash, computed overall and
     * per account. eligible_at is set at dispatch and moved forward by the fixed handler on each
     * release, so this is the same measurement for both handlers and the report's wait columns come
     * from here for both.
     *
     * @param  list<int>                 $ids
     * @param  array<string, list<int>>  $byAccount
     */
    private function sampleUntilDrained(array $ids, array $byAccount, float $runStart, int $maxSeconds): void
    {
        $this->info('Sampling every 1s until the queue drains...');
        $deadline = microtime(true) + $maxSeconds;

        // pid => account slug, so each tick can bucket the oldest ready age per account.
        $slugOf = [];
        foreach ($byAccount as $slug => $pids) {
            foreach ($pids as $pid) {
                $slugOf[$pid] = $slug;
            }
        }

        while (true) {
            $now = (float) now()->format('U.u');
            $pending = Profile::whereIn('id', $ids)
                ->whereDoesntHave('attempts', function ($q) use ($runStart) {
                    $q->whereIn('outcome', self::TERMINAL)
                        ->where('started_at', '>=', date('Y-m-d H:i:s', (int) $runStart));
                })->pluck('id')->all();

            $oldest = 0.0;
            $ready = 0;
            $perAccount = array_fill_keys(array_keys($byAccount), 0.0);
            if ($pending !== []) {
                $elig = Redis::hmget(RefreshProfile::ELIGIBLE_KEY, array_map('strval', $pending));
                foreach ($pending as $i => $pid) {
                    $e = isset($elig[$i]) && $elig[$i] !== null && $elig[$i] !== false ? (float) $elig[$i] : $runStart;
                    if ($e <= $now) {
                        $ready++;
                        $age = $now - $e;
                        $oldest = max($oldest, $age);
                        $slug = $slugOf[$pid] ?? null;
                        if ($slug !== null) {
                            $perAccount[$slug] = max($perAccount[$slug], $age);
                        }
                    }
                }
            }

            $t = round($now - $runStart, 1);
            Redis::rpush('workload:samples', json_encode([
                't' => $t,
                'pending' => count($pending),
                'ready' => $ready,
                'oldest_ready_age' => round($oldest, 2),
                'accounts' => array_map(fn ($v) => round($v, 2), $perAccount),
            ]));
            $this->line(sprintf('t=%6.1fs  pending=%3d  ready=%3d  oldest_ready=%6.2fs', $t, count($pending), $ready, $oldest));

            if ($pending === []) {
                $this->info('Queue drained.');
                break;
            }
            if (microtime(true) >= $deadline) {
                $this->warn("Max duration reached with ".count($pending)." still pending.");
                break;
            }
            usleep(1_000_000);
        }
    }

    private function fake(string $path): string
    {
        return rtrim((string) config('refresh.upstream_base_url'), '/').$path;
    }

    private function stripPrefix(string $key): string
    {
        $prefix = (string) config('database.redis.options.prefix');

        return $prefix !== '' && str_starts_with($key, $prefix) ? substr($key, strlen($prefix)) : $key;
    }
}
