<?php

namespace App\Upstream;

use App\Models\Account;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * One call to the upstream for one profile. Header auth (never a token in the URL), short timeouts,
 * and no internal retry: retrying and backoff are the job's and the queue's job, not a blocking
 * wait inside a worker.
 */
class UpstreamClient
{
    /**
     * Response-size ceiling. A profile payload is a few KB; anything past 1 MB is treated as a
     * defective response rather than buffered and parsed. readBounded() enforces this while reading,
     * so an oversized body is never fully loaded into memory. The limit lives here so there is one
     * source of truth.
     */
    public const MAX_BODY_BYTES = 1_000_000;

    /** How much is read from the stream per chunk. */
    private const CHUNK_BYTES = 8192;

    public function fetch(Account $account, string $username): Response
    {
        // The "github" account is a real upstream; every other account talks to the local fake.
        if ($account->slug === 'github') {
            return app(GithubProfileSource::class)->fetch($this, $username);
        }

        $base = rtrim((string) config('refresh.upstream_base_url'), '/');

        return Http::withToken($account->api_token)
            ->acceptJson()
            ->connectTimeout(2)
            ->timeout(5)
            ->maxRedirects(2)
            // Do not let the HTTP client buffer the whole body into memory: we read it ourselves,
            // in chunks, and stop at the ceiling. A non-2xx response is classified on its status
            // alone and its body is never read, so a huge error page costs us nothing. stream => true
            // routes the call through Guzzle's PHP stream handler: timeout (5s) bounds the wait for the
            // headers, read_timeout (5s) fails a body that goes silent for 5s (recorded as a timeout),
            // and a body that keeps trickling bytes is bounded only by the 20s job timeout.
            ->withOptions(['stream' => true, 'read_timeout' => 5])
            // Encode both path segments so a username or slug with a slash, dot-segment or query
            // character cannot escape the path or inject a query string.
            ->get(sprintf('%s/api/%s/profiles/%s', $base, rawurlencode($account->slug), rawurlencode($username)));
    }

    /**
     * Read the response body as a stream and stop at MAX_BODY_BYTES, so an oversized response is
     * never fully pulled into memory. Rejects early (without reading a byte) when the upstream
     * declares a Content-Length over the ceiling. Throws InvalidUpstreamResponse('response_too_large')
     * in either case; the caller records an invalid/oversized attempt and leaves stored data alone.
     */
    public function readBounded(Response $response): string
    {
        $declared = $response->header('Content-Length');
        if (is_numeric($declared) && (int) $declared > self::MAX_BODY_BYTES) {
            throw new InvalidUpstreamResponse('response_too_large', "content-length {$declared} bytes");
        }

        $stream = $response->toPsrResponse()->getBody();
        // A real streamed body is read once from the socket (not seekable); rewind only applies to a
        // buffered/seekable body (e.g. a test double reused across calls), so repeated reads start at 0.
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $buffer = '';
        while (! $stream->eof()) {
            $buffer .= $stream->read(self::CHUNK_BYTES);
            if (strlen($buffer) > self::MAX_BODY_BYTES) {
                // Stop reading the moment we cross the ceiling; at most one extra chunk is buffered.
                throw new InvalidUpstreamResponse('response_too_large', 'body exceeded '.self::MAX_BODY_BYTES.' bytes');
            }
        }

        return $buffer;
    }
}
