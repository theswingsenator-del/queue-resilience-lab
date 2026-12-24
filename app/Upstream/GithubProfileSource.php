<?php

namespace App\Upstream;

use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A real upstream: GitHub's public users API, translated into the profile shape the rest of the
 * pipeline already understands, so validation, ordering, retries and cooldowns are unchanged.
 *
 *  - followers      -> likes (passed through untouched, so a missing value is still rejected)
 *  - Date header    -> revision. GitHub has no profile version, and updated_at does not move when
 *                      followers change, so the time GitHub served the answer orders responses.
 *  - rate limit     -> GitHub answers 403 or 429; both become 429 with Retry-After.
 */
class GithubProfileSource
{
    public function fetch(UpstreamClient $client, string $username): Response
    {
        $token = config('refresh.github_token');

        $response = Http::withHeaders(['User-Agent' => 'queue-resilience-lab', 'Accept' => 'application/vnd.github+json'])
            ->when($token, fn ($http) => $http->withToken($token))
            ->connectTimeout(2)
            ->timeout(5)
            ->maxRedirects(2)
            ->withOptions(['stream' => true, 'read_timeout' => 5])
            ->get(rtrim((string) config('refresh.github_url'), '/').'/users/'.rawurlencode($username));

        $status = $response->status();
        $exhausted = $response->header('X-RateLimit-Remaining') === '0';
        $retryAfter = $response->header('Retry-After');

        if ($status === 429 || ($status === 403 && ($exhausted || $retryAfter !== ''))) {
            $wait = $retryAfter !== '' ? $retryAfter : (string) max(1, (int) $response->header('X-RateLimit-Reset') - time());

            return new Response(new PsrResponse(429, ['Retry-After' => $wait]));
        }

        if (! $response->successful()) {
            return $response;
        }

        $user = json_decode($client->readBounded($response), true);
        if (! is_array($user)) {
            return new Response(new PsrResponse(200, [], 'not json'));
        }

        $profile = [
            'username' => $user['login'] ?? null,
            'name' => $user['name'] ?? null,
            'about' => $user['bio'] ?? null,
            'avatar_url' => $user['avatar_url'] ?? null,
            'posts_count' => $user['public_repos'] ?? null,
            'location' => $user['location'] ?? null,
            'joined_at' => $user['created_at'] ?? null,
        ];
        if (array_key_exists('followers', $user)) {
            $profile['likes'] = $user['followers'];
        }

        $served = strtotime($response->header('Date')) ?: time();

        return new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode(['profile' => $profile, 'revision' => $served])));
    }
}
