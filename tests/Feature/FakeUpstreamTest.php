<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The fake upstream is test infrastructure for the whole job, so each mode gets a test.
 * It needs Redis (run state) but not MySQL. Tests use their own key prefix (see phpunit.xml).
 */
class FakeUpstreamTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Fixtures/upstream';

    private const TOKEN = 'fake-token-busy-agency';

    protected function setUp(): void
    {
        parent::setUp();
        $this->deleteJson('/_fake/run')->assertOk();   // clean state
    }

    protected function tearDown(): void
    {
        $this->deleteJson('/_fake/run');
        parent::tearDown();
    }

    private function start(array $accounts = [], array $extra = []): void
    {
        $this->postJson('/_fake/run', ['accounts' => $accounts] + $extra)->assertOk();
    }

    private function fetch(string $username = 'demo_creator', string $account = 'busy-agency', ?string $token = self::TOKEN)
    {
        return $this->get("/api/$account/profiles/$username", $token === null ? [] : ['Authorization' => "Bearer $token"]);
    }

    private function fixture(string $file): string
    {
        return file_get_contents(self::FIXTURES."/$file");
    }

    public function test_routes_exist_only_because_the_flag_is_on(): void
    {
        $this->assertTrue(filter_var(env('FAKE_UPSTREAM'), FILTER_VALIDATE_BOOLEAN));
        $this->assertSame('fake_upstream_test', config('fake_upstream.redis_prefix'));   // never touches dev run state
    }

    public function test_requires_the_right_bearer_token_for_the_account(): void
    {
        $this->fetch(token: null)->assertStatus(401);
        $this->fetch(token: 'wrong')->assertStatus(401);
        $this->fetch(token: 'fake-token-quiet-agency')->assertStatus(401);   // another account's token
        $this->fetch(account: 'nobody')->assertStatus(404);
        $this->fetch()->assertOk();
    }

    public function test_default_mode_serves_the_new_format_rev11_fixture_exactly(): void
    {
        $response = $this->fetch();

        $response->assertOk()->assertHeader('Content-Type', 'application/json');
        $this->assertSame($this->fixture('new_format_rev11.json'), $response->getContent());
        $this->assertSame(121000, $response->json('profile.likes'));
        $this->assertSame(11, $response->json('revision'));
    }

    #[DataProvider('fixtureNames')]
    public function test_fixture_mode_serves_each_fixture_byte_for_byte(string $name, string $file, string $contentType): void
    {
        $this->start(['busy-agency' => ['fixture' => $name]]);

        $response = $this->fetch();

        $response->assertOk();
        $this->assertStringStartsWith($contentType, $response->headers->get('Content-Type'));   // Laravel appends a charset to text types
        $this->assertSame($this->fixture($file), $response->getContent());
    }

    public static function fixtureNames(): array
    {
        $cases = [];
        foreach (glob(self::FIXTURES.'/*.*') as $path) {
            $file = basename($path);
            $type = ['json' => 'application/json', 'txt' => 'text/plain', 'html' => 'text/html'][pathinfo($path, PATHINFO_EXTENSION)];
            $cases[$file] = [pathinfo($file, PATHINFO_FILENAME), $file, $type];
        }

        return $cases;
    }

    public function test_the_old_format_fixture_uses_the_spec_numbers(): void
    {
        $this->start(['busy-agency' => ['fixture' => 'old_format_rev10']]);

        $this->assertSame(120000, $this->fetch()->json('likes'));
        $this->assertSame(10, $this->fetch()->json('revision'));
    }

    public function test_other_usernames_get_their_own_username_in_valid_json(): void
    {
        $body = $this->fetch('jules_art')->json();

        $this->assertSame('jules_art', $body['profile']['username']);
        $this->assertSame(121000, $body['profile']['likes']);
        $this->assertSame(11, $body['revision']);
    }

    public function test_rate_limit_window_returns_429_without_retry_after_then_recovers(): void
    {
        $this->start(['busy-agency' => ['rate_limit_for_seconds' => 20]]);

        $limited = $this->fetch();
        $limited->assertStatus(429);
        $this->assertFalse($limited->headers->has('Retry-After'));
        $this->fetch(account: 'quiet-agency', token: 'fake-token-quiet-agency')->assertOk();   // other account unaffected

        $this->travel(21)->seconds();   // the window has passed

        $this->fetch()->assertOk();
    }

    public function test_rate_limit_can_carry_a_retry_after_header(): void
    {
        $this->start(['busy-agency' => ['rate_limit_for_seconds' => 20, 'retry_after' => 7]]);

        $this->fetch()->assertStatus(429)->assertHeader('Retry-After', '7');
    }

    public function test_server_error_mode_returns_500_with_an_empty_body(): void
    {
        $this->start(['busy-agency' => ['error_500_percent' => 100]]);

        $response = $this->fetch();
        $response->assertStatus(500);
        $this->assertSame('', $response->getContent());

        $this->start(['busy-agency' => ['error_500_percent' => 0]]);
        $this->fetch()->assertOk();
    }

    public function test_slow_mode_delays_the_response(): void
    {
        $this->start(['busy-agency' => ['slow_percent' => 100, 'slow_seconds' => 0.4]]);

        $began = microtime(true);
        $response = $this->fetch();

        $this->assertGreaterThanOrEqual(0.4, microtime(true) - $began);
        $response->assertOk();   // slow, but valid
        $this->assertSame($this->fixture('new_format_rev11.json'), $response->getContent());
    }

    public function test_late_sequence_serves_rev11_then_a_late_rev10_then_normal(): void
    {
        $this->start(['busy-agency' => ['late_usernames' => ['demo_creator'], 'late_delay_ms' => 50]]);

        $this->assertSame(11, $this->fetch()->json('revision'));
        $late = $this->fetch();
        $this->assertSame(10, $late->json('revision'));
        $this->assertSame(120000, $late->json('profile.likes'));
        $this->assertSame(11, $this->fetch()->json('revision'));

        // Another username is not part of the sequence.
        $this->assertSame(11, $this->fetch('jules_art')->json('revision'));
        $this->assertSame(11, $this->fetch('jules_art')->json('revision'));
    }

    public function test_late_sequence_advances_only_on_served_2xx_responses(): void
    {
        // The sequence position is driven by how many 2xx responses were actually *served*, not by
        // how many requests arrived. Rate-limit the account first: the 429s must consume no slot, so
        // once the window passes the first served response is still position 1 (rev11), then the late
        // rev10, then normal. This is the incident: a 429 must not burn the fresh revision.
        $this->start(['busy-agency' => [
            'late_usernames' => ['demo_creator'],
            'late_delay_ms' => 50,
            'rate_limit_for_seconds' => 20,
        ]]);

        $this->fetch()->assertStatus(429);   // rate limited: nothing served
        $this->fetch()->assertStatus(429);   // still inside the window: still nothing served

        $this->travel(21)->seconds();   // the window has passed

        $this->assertSame(11, $this->fetch()->json('revision'), 'first served response must be position 1 (rev11), not consumed by the 429s');
        $this->assertSame(10, $this->fetch()->json('revision'), 'second served response is the late rev10');
        $this->assertSame(11, $this->fetch()->json('revision'), 'sequence returns to normal rev11');
    }

    public function test_random_modes_are_deterministic_for_a_seed(): void
    {
        $statuses = function (int $seed): array {
            $this->postJson('/_fake/run', ['seed' => $seed, 'accounts' => ['busy-agency' => ['error_500_percent' => 40]]])->assertOk();
            $out = [];
            foreach (range(1, 40) as $i) {
                $out[] = $this->fetch("user$i")->status();
            }
            // The same username asked again gets a new draw (the nth request is part of the seed).
            foreach (range(1, 30) as $i) {
                $out[] = $this->fetch('repeat')->status();
            }

            return $out;
        };

        $a = $statuses(42);
        $b = $statuses(42);
        $c = $statuses(7);

        $this->assertSame($a, $b);         // same seed, same answers
        $this->assertNotSame($a, $c);      // another seed, other answers
        $errors = count(array_filter($a, fn ($s) => $s === 500));
        $this->assertGreaterThan(10, $errors);   // about 40% of 70
        $this->assertLessThan(45, $errors);
        $this->assertContains(200, array_slice($a, 40));   // repeats are not stuck on one answer
        $this->assertContains(500, array_slice($a, 40));
    }

    public function test_state_reports_counters_and_never_exposes_tokens(): void
    {
        Log::spy();
        $this->start(['busy-agency' => ['rate_limit_for_seconds' => 20]]);
        $this->fetch();
        $this->fetch(token: 'wrong');                                           // unauthorised, not counted
        $this->fetch(account: 'quiet-agency', token: 'fake-token-quiet-agency');

        $state = $this->getJson('/_fake/state')->assertOk();

        $this->assertSame('1', $state->json('stats.busy-agency:rate_limited'));
        $this->assertSame('1', $state->json('stats.busy-agency:requests'));
        $this->assertSame('1', $state->json('stats.quiet-agency:served'));
        $this->assertSame('1', $state->json('requests_per_profile.busy-agency:demo_creator'));
        $this->assertStringNotContainsString('fake-token', $state->getContent());
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    public function test_starting_a_run_resets_state_and_rejects_bad_scenarios(): void
    {
        $this->start();
        $this->fetch();
        $this->assertSame('1', $this->getJson('/_fake/state')->json('stats.busy-agency:requests'));

        $this->start();   // new run = clean counters
        $this->assertSame([], $this->getJson('/_fake/state')->json('stats'));

        $this->postJson('/_fake/run', ['accounts' => ['busy-agency' => ['error_500_pct' => 10]]])->assertStatus(422);   // typo
        $this->postJson('/_fake/run', ['accounts' => ['nobody' => ['error_500_percent' => 10]]])->assertStatus(422);
        $this->postJson('/_fake/run', ['accounts' => ['busy-agency' => ['fixture' => '../../.env']]])->assertStatus(422);   // no path tricks
        $this->postJson('/_fake/run', ['accounts' => ['busy-agency' => ['error_500_percent' => 150]]])->assertStatus(422);
    }

    public function test_run_state_lives_in_redis_under_the_test_prefix(): void
    {
        $this->start();
        $this->fetch();

        $this->assertSame(1, (int) Redis::hget('fake_upstream_test:counts', 'busy-agency:demo_creator'));
        $this->deleteJson('/_fake/run')->assertOk();
        $this->assertSame(0, (int) Redis::exists('fake_upstream_test:counts'));
    }
}
