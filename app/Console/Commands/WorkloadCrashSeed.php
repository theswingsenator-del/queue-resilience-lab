<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/**
 * Seeds a single profile and dispatches one fixed job for the real crash-replay demo. The kill
 * itself is done by a queue worker launched with CRASH_AFTER_COMMIT=1 (see the Makefile target):
 * the worker SIGKILLs itself right after the commit, Redis redelivers the reserved job after
 * retry_after, and the replay completes as duplicate_revision.
 */
class WorkloadCrashSeed extends Command
{
    protected $signature = 'workload:crash-seed {--seed=42}';

    protected $description = 'Reset to one profile and dispatch one fixed job for the crash-replay demo.';

    public function handle(): int
    {
        DB::table('refresh_attempts')->delete();
        Profile::query()->delete();
        Account::query()->delete();
        Redis::del('refresh:crash_done', RefreshProfile::ELIGIBLE_KEY);
        // Cooldown lives in the cache store; the funnel on the default Redis connection.
        Cache::flush();
        foreach (Redis::keys('refresh:funnel:*') as $k) {
            $prefix = (string) config('database.redis.options.prefix');
            Redis::del($prefix !== '' && str_starts_with($k, $prefix) ? substr($k, strlen($prefix)) : $k);
        }

        // A healthy upstream: a plain rev-11 success, so the first run commits cleanly before the crash.
        Http::delete(rtrim((string) config('refresh.upstream_base_url'), '/').'/_fake/run')->throw();
        Http::post(rtrim((string) config('refresh.upstream_base_url'), '/').'/_fake/run', [
            'seed' => (int) $this->option('seed'),
            'defaults' => ['fixture' => 'new_format_rev11'],
        ])->throw();

        $account = Account::forceCreate(['name' => 'Demo Agency', 'slug' => 'demo-agency', 'api_token' => 'fake-token-demo-agency']);
        $profile = Profile::forceCreate([
            'account_id' => $account->id,
            'username' => 'crash-victim',
            'display_name' => 'Crash Victim',
            'likes' => 120000,
            'revision' => 10,
            'data' => ['likes' => 120000, 'revision' => 10],
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
            'refresh_queued_at' => now(),
        ]);

        RefreshProfile::dispatch($profile->id, now()->toIso8601String())->onQueue('refresh');

        $this->info("Seeded profile {$profile->id} (demo-agency/crash-victim) and dispatched one fixed job.");
        $this->info('Now run a worker with CRASH_AFTER_COMMIT=1 to kill it after commit, then a second worker.');

        return self::SUCCESS;
    }
}
