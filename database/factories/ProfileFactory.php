<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Profile> */
class ProfileFactory extends Factory
{
    protected $model = Profile::class;

    /** A profile that has never been refreshed: likes and revision are NULL, not 0. */
    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'username' => fake()->unique()->userName(),
            'display_name' => fake()->name(),
            'likes' => null,
            'revision' => null,
            'data' => null,
            'consecutive_failures' => 0,
            'next_refresh_at' => null,
            'refresh_queued_at' => null,
        ];
    }

    /** A profile holding a last valid value (defaults match the incident spec: 120000 likes, revision 10). */
    public function withValidData(int $likes = 120000, int $revision = 10): static
    {
        return $this->state(fn () => [
            'likes' => $likes,
            'revision' => $revision,
            'data' => ['likes' => $likes],
            'last_attempt_at' => now(),
            'last_attempt_outcome' => 'success',
            'last_success_at' => now(),
        ]);
    }
}
