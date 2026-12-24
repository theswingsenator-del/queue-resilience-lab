<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Upstream\UpstreamClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Both URL path segments (slug and username) are percent-encoded, so a value with a slash or a query
 * character cannot escape the path or inject a query string. Usernames are also validated on creation.
 */
class UrlEncodingTest extends TestCase
{
    use RefreshDatabase;

    public function test_username_and_slug_are_url_encoded(): void
    {
        $account = Account::factory()->create(['slug' => 'ab/cd', 'api_token' => 'tok']);
        Http::fake(['*' => Http::response('{}', 500)]);   // status-only; the body is never read

        (new UpstreamClient)->fetch($account, 'a/../../x?y=1');

        Http::assertSent(function ($request) {
            $url = $request->url();

            // The slug's slash is encoded, the traversal is gone, and no raw query string leaked in.
            return str_contains($url, '/api/ab%2Fcd/profiles/')
                && str_contains($url, 'profiles/a%2F')
                && ! str_contains($url, 'profiles/a/../')
                && ! str_contains($url, '?y=1');
        });
    }

    public function test_fetch_command_rejects_an_invalid_username(): void
    {
        Account::factory()->create(['slug' => 'demo-agency', 'api_token' => 'tok']);

        $this->artisan('profiles:fetch', ['account' => 'demo-agency', 'username' => 'a/../x'])
            ->assertFailed();
    }
}
