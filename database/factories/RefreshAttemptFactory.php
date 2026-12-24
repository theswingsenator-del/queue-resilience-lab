<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<RefreshAttempt> */
class RefreshAttemptFactory extends Factory
{
    protected $model = RefreshAttempt::class;

    public function definition(): array
    {
        return [
            'refresh_id' => (string) Str::uuid(),
            'job_uuid' => (string) Str::uuid(),
            'profile_id' => Profile::factory(),
            'account_id' => fn (array $attrs) => Profile::find($attrs['profile_id'])->account_id,
            'handler' => 'fixed',
            'upstream_attempt' => 1,
            'queue_attempt' => 1,
            'eligible_at' => now(),
            'started_at' => now(),
            'finished_at' => now(),
            'wait_ms' => 0,
            'duration_ms' => 0,
            'http_status' => 200,
            'outcome' => 'success',
            'applied' => true,
        ];
    }
}
