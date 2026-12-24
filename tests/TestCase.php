<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The per-account cooldown lives in the cache store (array in tests); the concurrency funnel
        // lives in Redis (its own test db + prefix, see phpunit.xml). MySQL ids do NOT reset to 1
        // under RefreshDatabase (the autoincrement counter survives the rolled-back transaction), so
        // flushing the cache here is what keeps a cooldown from one test out of the next.
        Cache::flush();

        // Send the refresh log to its own file in tests, so the suite never truncates the real
        // storage/logs/refresh.log that `profiles:fetch` and the evidence files read.
        config(['logging.channels.refresh.path' => storage_path('logs/refresh-testing.log')]);
        app('log')->forgetChannel('refresh');
    }

    /**
     * A fixture body with its username swapped to $username, exactly as the fake upstream does for
     * every request. Tests that feed a raw fixture to Http::fake use this so the body describes the
     * profile under test; the username_mismatch test is the one place that deliberately does not.
     */
    protected function upstreamBody(string $fixture, string $username): string
    {
        $doc = json_decode((string) file_get_contents(__DIR__.'/Fixtures/upstream/'.$fixture), true);
        if (isset($doc['username'])) {
            $doc['username'] = $username;
        }
        if (isset($doc['profile']['username'])) {
            $doc['profile']['username'] = $username;
        }

        return (string) json_encode($doc);
    }

    /**
     * Run a refresh through the CONFIGURED handler (the seam, config/refresh.php).
     *
     * A queue worker catches an exception thrown by a job and marks the job failed; it does not
     * crash the worker. We simulate that here: a thrown job is returned, not re-thrown, so the test
     * can then assert on the stored data. That way every regression assertion is a real assertion,
     * never an uncaught error.
     */
    protected function runConfiguredRefresh(int $profileId): ?\Throwable
    {
        $class = config('refresh.handler');

        try {
            dispatch_sync(new $class($profileId));

            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }
}
