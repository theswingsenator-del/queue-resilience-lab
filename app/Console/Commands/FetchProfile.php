<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Console\Command;

/**
 * Fetch one profile the real way: dispatch RefreshProfile onto the "refresh" queue (processed by
 * Horizon, not run inline), wait for it to conclude, then print the stored profile -- every kept
 * field, not just likes/revision -- plus the memory_peak_mb the worker logged for that attempt.
 * Used by `make demo` for demo_creator.
 */
class FetchProfile extends Command
{
    protected $signature = 'profiles:fetch {account : account slug} {username} {--timeout=30}';

    protected $description = 'Dispatch a real refresh for one profile through Horizon, wait, and show the result.';

    private const TERMINAL = ['success', 'duplicate_revision', 'stale_revision', 'permanent_error', 'invalid_response', 'budget_exhausted'];

    public function handle(): int
    {
        $account = Account::where('slug', $this->argument('account'))->first();
        if (! $account) {
            $this->error("No account with slug '{$this->argument('account')}'. Run `make demo` to seed one.");

            return self::FAILURE;
        }

        $username = (string) $this->argument('username');
        if (! preg_match('/^[A-Za-z0-9._-]{1,100}$/', $username)) {
            $this->error("Invalid username '{$username}'. Allowed: letters, digits, dot, underscore, hyphen (1-100 chars).");

            return self::FAILURE;
        }
        $profile = Profile::createOrFirst(
            ['account_id' => $account->id, 'username' => $username],
            ['display_name' => $username],
        );

        $sinceId = (int) RefreshAttempt::where('profile_id', $profile->id)->max('id');
        $this->info("Dispatching a refresh for {$account->slug}/{$username} to the 'refresh' queue (Horizon)...");
        RefreshProfile::dispatch($profile->id, now()->toIso8601String())->onQueue('refresh');

        $deadline = microtime(true) + (float) $this->option('timeout');
        $attempt = null;
        while (microtime(true) < $deadline) {
            $attempt = RefreshAttempt::where('profile_id', $profile->id)
                ->where('id', '>', $sinceId)
                ->whereIn('outcome', self::TERMINAL)
                ->latest('id')->first();
            if ($attempt !== null) {
                break;
            }
            usleep(500_000);
        }

        if ($attempt === null) {
            $this->error('Timed out waiting for the job to conclude. Is Horizon running (make up)?');

            return self::FAILURE;
        }

        $profile->refresh();
        $this->line('');
        $this->line("Result: {$attempt->outcome}  (http ".($attempt->http_status ?? '-').")");

        // Core columns, then every kept field from the stored `data` (the full profile we keep),
        // then the bookkeeping timestamps and the logged memory peak.
        $rows = [
            ['id', $profile->id],
            ['account', $account->slug],
            ['username', $profile->username],
            ['display_name', $profile->display_name],
            ['likes', $profile->likes ?? 'null'],
            ['revision', $profile->revision ?? 'null'],
        ];
        foreach ((array) $profile->data as $key => $value) {
            if (in_array($key, ['likes', 'revision', 'username'], true)) {
                continue;   // already shown above (and username is the key, not a kept detail)
            }
            $rows[] = ['data.'.$key, $this->scalar($value)];
        }
        $rows[] = ['last_success_at', (string) $profile->last_success_at];
        $rows[] = ['last_attempt_at', (string) $profile->last_attempt_at];
        $rows[] = ['last_attempt_outcome', (string) $profile->last_attempt_outcome];
        $rows[] = ['next_refresh_at', (string) $profile->next_refresh_at];
        $rows[] = ['memory_peak_mb', $this->memoryPeakFromLog($profile->id) ?? 'n/a'];

        $this->table(['field', 'value'], $rows);

        return self::SUCCESS;
    }

    /** Render a stored value for the table (bools and nested values stay readable). */
    private function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value);
    }

    /** The memory_peak_mb the worker logged for the most recent line about this profile. */
    private function memoryPeakFromLog(int $profileId): ?string
    {
        $path = storage_path('logs/refresh.log');
        if (! is_file($path)) {
            return null;
        }
        $peak = null;
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && (int) ($row['context']['profile_id'] ?? 0) === $profileId) {
                $peak = $row['context']['memory_peak_mb'] ?? $peak;
            }
        }

        return $peak === null ? null : (string) $peak;
    }
}
