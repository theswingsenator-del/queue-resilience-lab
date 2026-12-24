<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Seed the demo_creator demo: an account whose token the fake upstream accepts, and the profile
 * demo_creator with no likes yet, then point the fake at a clean (error-free) scenario. `make demo`
 * runs this, then `profiles:fetch`, so the fetch pulls the fixture numbers through Horizon.
 */
class DemoSeed extends Command
{
    protected $signature = 'demo:seed';

    protected $description = 'Seed the demo account + demo_creator profile and set the fake upstream to serve cleanly.';

    public function handle(): int
    {
        $account = Account::updateOrCreate(
            ['slug' => 'demo-agency'],
            ['name' => 'Demo Agency', 'api_token' => 'fake-token-demo-agency'],
        );

        $profile = Profile::updateOrCreate(
            ['account_id' => $account->id, 'username' => 'demo_creator'],
            ['display_name' => 'demo_creator', 'likes' => null, 'revision' => null, 'data' => null,
                'last_success_at' => null, 'next_refresh_at' => null, 'refresh_queued_at' => null],
        );

        Http::post(rtrim((string) config('refresh.upstream_base_url'), '/').'/_fake/run', [
            'seed' => 42,
            'defaults' => ['fixture' => 'new_format_rev11', 'error_500_percent' => 0, 'slow_percent' => 0],
        ])->throw();

        $this->info("Seeded {$account->slug}/{$profile->username} (likes: none yet) and set the fake to serve cleanly.");

        return self::SUCCESS;
    }
}
