<?php

namespace App\Console\Commands;

use App\Jobs\LegacyRefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

#[Signature('incident:reproduce')]
#[Description('Run the legacy handler against each incident case and print what it does (evidence).')]
class ReproduceIncident extends Command
{
    public function handle(): int
    {
        $base = rtrim((string) config('refresh.upstream_base_url'), '/');

        // Each case gets its OWN account slug, so one Http::fake map routes each to its own response.
        // (Repeated Http::fake() calls accumulate rather than replace, so a single map is the safe way.)
        $cases = [
            ['slug' => 'repro-old', 'label' => 'old format rev10', 'fixture' => 'old_format_rev10.json', 'seq' => false, 'expected' => 'keep 120000, success (old format still valid)'],
            ['slug' => 'repro-new', 'label' => 'new format rev11', 'fixture' => 'new_format_rev11.json', 'seq' => false, 'expected' => 'store 121000 rev 11, success'],
            ['slug' => 'repro-429', 'label' => '429 no Retry-After', 'fixture' => null, 'status' => 429, 'seq' => false, 'expected' => 'keep 120000, NOT success (rate limited)'],
            ['slug' => 'repro-500', 'label' => '500 empty body', 'fixture' => null, 'status' => 500, 'seq' => false, 'expected' => 'keep 120000, NOT success (server error)'],
            ['slug' => 'repro-timeout', 'label' => 'timeout', 'timeout' => true, 'seq' => false, 'expected' => 'keep 120000, NOT success (timeout)'],
            ['slug' => 'repro-malformed', 'label' => 'malformed body', 'fixture' => 'malformed.txt', 'seq' => false, 'expected' => 'keep 120000, NOT success (invalid)'],
            ['slug' => 'repro-missing', 'label' => 'missing likes', 'fixture' => 'missing_likes_new.json', 'seq' => false, 'expected' => 'keep 120000, NOT success (missing likes is invalid)'],
            ['slug' => 'repro-late', 'label' => 'late rev10 after rev11', 'seq' => true, 'expected' => 'end at 121000 (ignore the older revision); legacy ends at 120000'],
        ];

        // One fake map, keyed by the per-case URL.
        $fakes = [];
        foreach ($cases as $c) {
            $key = "{$base}/api/{$c['slug']}/*";
            if (! empty($c['timeout'])) {
                $fakes[$key] = fn () => throw new ConnectionException('Connection timed out');
            } elseif (! empty($c['seq'])) {
                $fakes[$key] = Http::sequence()
                    ->push($this->fixture('old_format_rev11.json'), 200)
                    ->push($this->fixture('old_format_rev10.json'), 200);
            } elseif ($c['fixture'] !== null) {
                $fakes[$key] = Http::response($this->fixture($c['fixture']), 200);
            } else {
                $fakes[$key] = Http::response('', $c['status']);
            }
        }
        Http::fake($fakes);

        $rows = [];
        foreach ($cases as $c) {
            $rows[] = $this->runCase($c);
        }

        $this->table(
            ['case', 'http', 'likes before -> after', 'rev after', 'marked success?', 'correct behaviour'],
            $rows,
        );

        $this->line('');
        $this->line('"marked success?" = did the handler set last_success_at and record outcome=success.');
        $this->line('Every "YES" below the "old format" row, and every likes that moved to 0, is the bug.');

        return self::SUCCESS;
    }

    /**
     * Seed a fresh profile at likes 120000 rev 10, run the legacy handler, read what happened, then
     * delete the seeded rows (the account delete cascades to the profile and its attempts). No
     * surrounding transaction: dispatch_sync runs the job itself and a wrapping transaction would
     * hide its writes from this command.
     *
     * @param  array<string, mixed>  $c
     * @return array<int, string>
     */
    private function runCase(array $c): array
    {
        $account = Account::create([
            'slug' => $c['slug'],
            'name' => 'Repro Account',
            'api_token' => 'repro-token',
        ]);

        try {
            $profile = Profile::create([
                'account_id' => $account->id,
                'username' => 'demo_creator',
                'likes' => 120000,
                'revision' => 10,
                'last_success_at' => now()->subDay(),
            ]);
            $before = (int) $profile->likes;

            $dispatches = empty($c['seq']) ? 1 : 2;
            $threw = false;
            for ($i = 0; $i < $dispatches; $i++) {
                $threw = $this->dispatch($profile->id) || $threw;
                // For the out-of-order sequence, take the newer value (after rev 11) as the
                // "before", so the row reads 121000 -> 120000 when the older revision overwrites it.
                if (! empty($c['seq']) && $i === 0) {
                    $profile->refresh();
                    $before = (int) $profile->likes;
                }
            }

            $recorded = Http::recorded(fn ($request) => str_contains($request->url(), "/api/{$c['slug']}/"));
            $http = $threw
                ? 'threw'
                : $recorded->map(fn ($pair) => $pair[1]->status())->implode(',');

            $profile->refresh();
            $success = $profile->last_attempt_outcome === 'success' && ($profile->last_success_at?->isToday() ?? false);

            return [
                $c['label'],
                $http ?: '-',
                $before.' -> '.($profile->likes ?? 'null'),
                (string) ($profile->revision ?? 'null'),
                $success ? 'YES' : 'no',
                $c['expected'],
            ];
        } finally {
            $account->delete();   // cascades to profile + refresh_attempts; dev db left clean
        }
    }

    private function dispatch(int $profileId): bool
    {
        try {
            dispatch_sync(new LegacyRefreshProfile($profileId));

            return false;
        } catch (\Throwable $e) {
            return true;   // threw (e.g. a timeout the legacy handler never catches)
        }
    }

    private function fixture(string $file): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/upstream/{$file}"));
    }
}
