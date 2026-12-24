<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Jobs\RefreshProfile;
use App\Refresh\AccountCooldown;
use App\Refresh\AccountFunnel;
use App\Refresh\Jitter;
use App\Refresh\ProfileRefresher;
use App\Upstream\ProfileResponseParser;
use App\Upstream\UpstreamClient;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response as ClientResponse;
use Tests\TestCase;

/**
 * A 200 whose body stalls mid-read must be treated as a retryable timeout: stored data is left
 * untouched and an attempt row is written, exactly like a connect/response timeout.
 *
 * stream => true sends the call through Guzzle's PHP stream handler. timeout (5s) bounds the wait
 * for the headers; read_timeout (5s) fails a body that goes silent for 5s, recorded as a timeout;
 * a body that keeps trickling bytes is bounded only by the 20s job timeout. If the read raises a
 * transport error the job must classify it as a timeout, not let it escape as a crash. The
 * stub below makes readBounded raise that error so the classification is what is under test.
 */
class BodyReadTimeoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_body_read_timeout_is_a_retryable_timeout_with_no_data_change(): void
    {
        $account = Account::create(['slug' => 'bt-agency', 'name' => 'BT Agency', 'api_token' => 'bt-token']);
        $profile = Profile::create([
            'account_id' => $account->id,
            'username' => 'demo_creator',
            'likes' => 120000,
            'revision' => 10,
            'last_success_at' => now()->subDay(),
        ]);

        $this->app->bind(UpstreamClient::class, fn () => new class extends UpstreamClient
        {
            public function fetch(Account $account, string $username): ClientResponse
            {
                return new ClientResponse(new GuzzleResponse(200, ['Content-Type' => 'application/json'], '{}'));
            }

            public function readBounded(ClientResponse $response): string
            {
                throw new \GuzzleHttp\Psr7\Exception\TimeoutException('Unable to read from stream: timed out');
            }
        });

        $job = new RefreshProfile($profile->id);
        $job->handle(
            app(UpstreamClient::class),
            app(ProfileResponseParser::class),
            app(ProfileRefresher::class),
            app(AccountCooldown::class),
            app(AccountFunnel::class),
            app(Jitter::class),
        );

        $this->assertSame('timeout', $job->lastOutcome, 'a stalled body read is classified as a timeout');

        $profile->refresh();
        $this->assertSame(120000, $profile->likes, 'likes must be untouched');
        $this->assertSame(10, $profile->revision, 'revision must be untouched');
        $this->assertFalse($profile->last_success_at->isToday(), 'last_success_at must not move');
        $this->assertTrue(
            RefreshAttempt::where('profile_id', $profile->id)->where('outcome', 'timeout')->exists(),
            'a timeout attempt row must be written',
        );
    }
}
