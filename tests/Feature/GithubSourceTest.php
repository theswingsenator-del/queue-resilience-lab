<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GithubSourceTest extends TestCase
{
    use RefreshDatabase;

    private function profile(): Profile
    {
        $account = Account::create(['slug' => 'github', 'name' => 'GitHub', 'api_token' => 'unused']);

        return Profile::create(['account_id' => $account->id, 'username' => 'octocat', 'likes' => 10, 'revision' => 1]);
    }

    private function run_job(Profile $profile): RefreshProfile
    {
        $job = new RefreshProfile($profile->id);
        app()->call([$job, 'handle']);

        return $job;
    }

    public function test_followers_are_stored_as_likes(): void
    {
        $profile = $this->profile();
        Http::fake(['api.github.com/users/octocat' => Http::response(
            ['login' => 'octocat', 'name' => 'The Octocat', 'followers' => 42, 'public_repos' => 8],
            200,
            ['Date' => 'Thu, 24 Dec 2026 10:00:00 GMT'],
        )]);

        $this->assertSame('success', $this->run_job($profile)->lastOutcome);
        $this->assertSame(42, $profile->refresh()->likes);
        $this->assertSame(strtotime('Thu, 24 Dec 2026 10:00:00 GMT'), $profile->revision);
    }

    public function test_a_github_403_rate_limit_is_retried_and_keeps_the_data(): void
    {
        $profile = $this->profile();
        Http::fake(['*' => Http::response('', 403, ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => (string) (time() + 30)])]);

        $this->assertSame('rate_limited', $this->run_job($profile)->lastOutcome);
        $this->assertSame(10, $profile->refresh()->likes);
    }

    public function test_a_response_without_followers_is_rejected(): void
    {
        $profile = $this->profile();
        Http::fake(['*' => Http::response(['login' => 'octocat'], 200)]);

        $this->assertSame('invalid_response', $this->run_job($profile)->lastOutcome);
        $this->assertSame(10, $profile->refresh()->likes);
    }
}
