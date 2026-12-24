<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;

/**
 * Local fake of the profile API. It writes nothing to the log (no tokens, no headers, no bodies).
 */
class FakeUpstreamController
{
    public function profile(Request $request, string $account, string $username): \Symfony\Component\HttpFoundation\Response
    {
        $tokens = config('fake_upstream.tokens');

        if (! isset($tokens[$account])) {
            return response()->json(['error' => 'unknown_account'], 404);
        }

        $given = $request->bearerToken();
        if (! is_string($given) || ! hash_equals($tokens[$account], $given)) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $scenario = $this->scenario($account);
        $seed = $this->seed();
        $nth = (int) Redis::hincrby($this->key('counts'), "$account:$username", 1);
        $this->stat($account, 'requests');

        // 1. Rate-limit window: 429 with no Retry-After (unless the scenario sets one).
        $startedAt = Redis::hget($this->key('run'), 'started_at');
        if ($scenario['rate_limit_for_seconds'] > 0 && $startedAt !== null && $startedAt !== false
            && ($this->now() - (float) $startedAt) < $scenario['rate_limit_for_seconds']) {
            $this->stat($account, 'rate_limited');
            $headers = $scenario['retry_after'] !== null ? ['Retry-After' => (string) $scenario['retry_after']] : [];

            return response()->json(['error' => 'rate_limited'], 429, $headers);
        }

        // 2. Server error with an empty body.
        if ($this->draw($seed, '500', $account, $username, $nth) < $scenario['error_500_percent']) {
            $this->stat($account, 'server_error');

            return response('', 500);
        }

        // 3. Which fixture: normal one, or the out-of-order sequence for chosen usernames.
        // The sequence advances on a counter that only moves when a 2xx fixture is actually
        // served (past the 429 window and the 500 draw above), never on a 429/500.
        $served = (int) Redis::hincrby($this->key('served'), "$account:$username", 1);
        $fixture = $scenario['fixture'];
        if (in_array($username, $scenario['late_usernames'], true)) {
            $index = $served - 1;
            if (isset($scenario['late_sequence'][$index])) {
                $fixture = $scenario['late_sequence'][$index];
                if ($index >= 1 && $scenario['late_delay_ms'] > 0) {
                    $this->stat($account, 'late');
                    usleep((int) ($scenario['late_delay_ms'] * 1000));
                }
            }
        }

        // 4. Slow response: longer than the client timeout.
        if ($this->draw($seed, 'slow', $account, $username, $nth) < $scenario['slow_percent']) {
            $this->stat($account, 'slow');
            usleep((int) ($scenario['slow_seconds'] * 1_000_000));
        }

        $this->stat($account, 'served');

        // Slow BODY: headers promptly, then stall before the body (distinct from slow_seconds,
        // which delays the whole response). Exercises a mid-body read timeout.
        if ((int) ($scenario['body_delay_ms'] ?? 0) > 0) {
            return $this->slowBodyResponse($fixture, $username, (int) $scenario['body_delay_ms']);
        }

        return $this->fixtureResponse($fixture, $username);
    }

    /** Headers now, then a pause, then the body: a trickling-body response. */
    private function slowBodyResponse(string $name, string $username, int $delayMs): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $resp = $this->fixtureResponse($name, $username);
        $body = (string) $resp->getContent();
        $type = (string) $resp->headers->get('Content-Type', 'application/json');

        return response()->stream(function () use ($body, $delayMs) {
            flush();
            usleep($delayMs * 1000);
            echo $body;
        }, $resp->getStatusCode(), ['Content-Type' => $type, 'X-Accel-Buffering' => 'no']);
    }

    /** Start (and reset) a run: sets the seed and scenario, and the clock for rate-limit windows. */
    public function start(Request $request): JsonResponse
    {
        $keys = array_keys(config('fake_upstream.defaults'));
        $rules = [
            'seed' => ['sometimes', 'integer'],
            'defaults' => ['sometimes', 'array'],
            'accounts' => ['sometimes', 'array'],
        ];
        foreach (['defaults', 'accounts.*'] as $scope) {
            $rules["$scope.fixture"] = ['sometimes', 'string'];
            $rules["$scope.rate_limit_for_seconds"] = ['sometimes', 'numeric', 'min:0'];
            $rules["$scope.retry_after"] = ['sometimes', 'nullable', 'integer', 'min:0'];
            $rules["$scope.error_500_percent"] = ['sometimes', 'numeric', 'between:0,100'];
            $rules["$scope.slow_percent"] = ['sometimes', 'numeric', 'between:0,100'];
            $rules["$scope.slow_seconds"] = ['sometimes', 'numeric', 'min:0'];
            $rules["$scope.late_usernames"] = ['sometimes', 'array'];
            $rules["$scope.late_usernames.*"] = ['string'];
            $rules["$scope.late_sequence"] = ['sometimes', 'array'];
            $rules["$scope.late_sequence.*"] = ['string'];
            $rules["$scope.late_delay_ms"] = ['sometimes', 'numeric', 'min:0'];
            $rules["$scope.body_delay_ms"] = ['sometimes', 'numeric', 'min:0'];
        }

        $validator = Validator::make($request->all(), $rules);
        $errors = $validator->errors()->toArray();

        // Reject unknown option names (typos) and unknown accounts or fixtures.
        foreach (array_merge([$request->input('defaults', [])], array_values($request->input('accounts', []))) as $overrides) {
            foreach (array_diff(array_keys((array) $overrides), $keys) as $unknown) {
                $errors['unknown_option'][] = $unknown;
            }
            foreach (array_merge([$overrides['fixture'] ?? null], $overrides['late_sequence'] ?? []) as $name) {
                if ($name !== null && ! in_array($name, $this->fixtureNames(), true)) {
                    $errors['unknown_fixture'][] = $name;
                }
            }
        }
        foreach (array_diff(array_keys($request->input('accounts', [])), array_keys(config('fake_upstream.tokens'))) as $slug) {
            $errors['unknown_account'][] = $slug;
        }
        if ($errors !== []) {
            return response()->json(['errors' => $errors], 422);
        }

        $this->clear();
        $seed = (int) $request->input('seed', config('fake_upstream.seed'));
        $scenario = [
            'defaults' => $request->input('defaults', []),
            'accounts' => $request->input('accounts', []),
        ];
        Redis::hmset($this->key('run'), [
            'started_at' => (string) $this->now(),
            'seed' => (string) $seed,
            'scenario' => json_encode($scenario),
        ]);

        return response()->json(['started' => true, 'seed' => $seed, 'scenario' => $scenario]);
    }

    public function reset(): JsonResponse
    {
        $this->clear();

        return response()->json(['reset' => true]);
    }

    /** Counters for the current run. Never contains tokens. */
    public function state(): JsonResponse
    {
        $run = Redis::hgetall($this->key('run'));

        return response()->json([
            'running' => $run !== [],
            'seed' => $this->seed(),
            'elapsed_seconds' => isset($run['started_at']) ? round($this->now() - (float) $run['started_at'], 3) : null,
            'scenario' => isset($run['scenario']) ? json_decode($run['scenario'], true) : null,
            'stats' => Redis::hgetall($this->key('stats')),
            'requests_per_profile' => Redis::hgetall($this->key('counts')),
        ]);
    }

    // ------------------------------------------------------------------------------------------

    /** config defaults < config account < run defaults < run account */
    private function scenario(string $account): array
    {
        $run = json_decode((string) Redis::hget($this->key('run'), 'scenario'), true) ?: [];

        return array_merge(
            config('fake_upstream.defaults'),
            config("fake_upstream.accounts.$account", []),
            $run['defaults'] ?? [],
            $run['accounts'][$account] ?? [],
        );
    }

    /** Deterministic pseudo-random number in [0, 100). Same inputs, same number, any request order. */
    private function draw(int $seed, string $kind, string $account, string $username, int $nth): float
    {
        return (crc32("$seed|$kind|$account|$username|$nth") % 10000) / 100;
    }

    private function seed(): int
    {
        $seed = Redis::hget($this->key('run'), 'seed');

        return ($seed === null || $seed === false) ? (int) config('fake_upstream.seed') : (int) $seed;
    }

    private function fixtureResponse(string $name, string $username): Response
    {
        $files = glob(config('fake_upstream.fixtures_path')."/$name.*");
        if (! in_array($name, $this->fixtureNames(), true) || $files === []) {
            return response()->json(['error' => 'unknown_fixture'], 500);
        }

        $path = $files[0];
        $body = file_get_contents($path);
        $type = ['json' => 'application/json', 'txt' => 'text/plain', 'html' => 'text/html'][pathinfo($path, PATHINFO_EXTENSION)] ?? 'text/plain';

        // Fixtures are written for "demo_creator". For any other username, swap the username field
        // (valid JSON only; broken fixtures are served byte for byte).
        if ($type === 'application/json' && is_array($doc = json_decode($body, true))) {
            $own = $doc['username'] ?? $doc['profile']['username'] ?? null;
            if ($own !== null && $own !== $username) {
                if (isset($doc['username'])) {
                    $doc['username'] = $username;
                }
                if (isset($doc['profile']['username'])) {
                    $doc['profile']['username'] = $username;
                }
                $body = json_encode($doc, JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return response($body, 200, ['Content-Type' => $type]);
    }

    /** @return list<string> */
    private function fixtureNames(): array
    {
        return array_map(
            fn (string $file) => pathinfo($file, PATHINFO_FILENAME),
            glob(config('fake_upstream.fixtures_path').'/*.*') ?: [],
        );
    }

    private function stat(string $account, string $what): void
    {
        Redis::hincrby($this->key('stats'), "$account:$what", 1);
    }

    private function clear(): void
    {
        Redis::del($this->key('run'), $this->key('counts'), $this->key('stats'), $this->key('served'));
    }

    private function key(string $name): string
    {
        return config('fake_upstream.redis_prefix').":$name";
    }

    /** Seconds with microseconds. Uses Laravel's clock so tests can travel in time. */
    private function now(): float
    {
        return (float) now()->format('U.u');
    }
}
