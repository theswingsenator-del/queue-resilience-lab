<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * Reads what the last workload:run left behind (DB rows + the Redis sample series) and prints a
 * before/after report. The fake's "truth" for every profile is likes 121000, revision 11.
 */
class WorkloadReport extends Command
{
    protected $signature = 'workload:report';

    protected $description = 'Summarise the last workload run: successes, attempts/success, waits, recovery, data checks.';

    private const TRUTH_LIKES = 121000;

    private const TRUTH_REVISION = 11;

    private const TERMINAL = ['success', 'duplicate_revision', 'stale_revision', 'permanent_error', 'invalid_response', 'budget_exhausted'];

    /** Oldest queue wait past which an account's delay is clearly other accounts' work, not its own
     *  (its own is at most a ~6s slow response plus a ~5s backoff). */
    private const HELD_BEHIND_MS = 10000;

    public function handle(): int
    {
        $meta = Redis::hgetall('workload:meta');
        if ($meta === []) {
            $this->error('No workload run found. Run workload:run first.');

            return self::FAILURE;
        }
        $handler = $meta['handler'];
        $runStart = (float) $meta['run_start'];

        // The fake upstream's own request counters (the same numbers /_fake/state exposes), keyed
        // "<slug>:requests". This is how many HTTP calls each account really made to upstream --
        // independent of our attempt rows, so calls/success is measured at the source.
        $fakeStats = Redis::hgetall(config('fake_upstream.redis_prefix').':stats');

        $samples = array_map(fn ($s) => json_decode($s, true), Redis::lrange('workload:samples', 0, -1));
        $maxOldest = 0.0;
        $lastT = 0.0;
        $waitSeriesAll = [];                 // every per-tick oldest-ready age (ms), all accounts
        $waitSeries = [];                    // slug => list of per-tick oldest-ready ages (ms)
        foreach ($samples as $s) {
            $maxOldest = max($maxOldest, (float) $s['oldest_ready_age']);
            $lastT = max($lastT, (float) $s['t']);
            foreach ((array) ($s['accounts'] ?? []) as $slug => $age) {
                $ms = (int) round(((float) $age) * 1000);
                $waitSeries[$slug][] = $ms;
                if ($ms > 0) {
                    $waitSeriesAll[] = $ms;
                }
            }
        }

        $this->line(str_repeat('=', 78));
        $this->line("WORKLOAD REPORT: handler={$handler}  seed={$meta['seed']}  profiles={$meta['total']}");
        $this->line("fake truth: likes=".self::TRUTH_LIKES.", revision=".self::TRUTH_REVISION);
        $this->line(str_repeat('=', 78));

        // ---- Per-account + total ----
        // jobs_success    = distinct profiles with a success attempt (a job marked success).
        // valid           = profiles whose STORED likes AND revision equal the fake's truth now.
        // upstream_calls  = the fake's own request counter for the account (real HTTP hits).
        // calls/valid     = upstream_calls / valid; when none are valid, calls / claimed success,
        //                   marked "(0 valid)".
        // p95 / oldest (elig) = from the sampler's per-account oldest-ready-age series (wait since
        //                   each release), in ms. oldest (disp) = oldest age since first dispatch:
        //                   max(refresh_attempts.wait_ms) for fixed; for legacy (which never advances
        //                   eligibility) the sampler series already measures from dispatch.
        //                   finished = when the account's last job concluded.
        $rows = [];
        $accounts = Account::orderBy('id')->get();
        $totSucc = $totValid = $totCalls = $totProfiles = $totDef = 0;
        $gaps = [];
        foreach ($accounts as $account) {
            $profileCount = Profile::where('account_id', $account->id)->count();
            $succ = RefreshAttempt::where('account_id', $account->id)->where('outcome', 'success')->distinct('profile_id')->count('profile_id');
            $valid = Profile::where('account_id', $account->id)
                ->where('likes', self::TRUTH_LIKES)->where('revision', self::TRUTH_REVISION)->count();
            $calls = (int) ($fakeStats["{$account->slug}:requests"] ?? 0);
            $def = RefreshAttempt::where('account_id', $account->id)->where('outcome', 'deferred_cooldown')->count();
            $series = $waitSeries[$account->slug] ?? [];
            $finished = $this->finishedOffset($account->slug, $runStart);
            $dispatchMs = $handler === 'fixed'
                ? (int) (RefreshAttempt::where('account_id', $account->id)->max('wait_ms') ?? 0)
                : ($series === [] ? 0 : max($series));
            if ($finished !== null) {
                $gaps[$account->slug] = round($dispatchMs / 1000 - $finished, 1);
            }
            $rows[] = [
                $account->slug,
                $profileCount,
                $succ,
                $valid,
                $calls,
                $this->callsPer($calls, $valid, $succ),
                $def,
                $this->p95($series).' ms',
                ($series === [] ? 0 : max($series)).' ms',
                $dispatchMs.' ms',
                $finished !== null ? sprintf('%.1fs', $finished) : '-',
            ];
            $totSucc += $succ;
            $totValid += $valid;
            $totCalls += $calls;
            $totProfiles += $profileCount;
            $totDef += $def;
        }
        $totDispatch = $handler === 'fixed'
            ? (int) (RefreshAttempt::max('wait_ms') ?? 0)
            : ($waitSeriesAll === [] ? 0 : max($waitSeriesAll));
        $rows[] = ['TOTAL', $totProfiles, $totSucc, $totValid, $totCalls,
            $this->callsPer($totCalls, $totValid, $totSucc),
            $totDef, $this->p95($waitSeriesAll).' ms', ($waitSeriesAll === [] ? 0 : max($waitSeriesAll)).' ms', $totDispatch.' ms', ''];
        $this->table(
            ['account', 'profiles', 'jobs_success', 'valid', 'upstream_calls', 'calls/valid', 'deferrals', 'p95 wait', 'oldest (elig)', 'oldest (disp)', 'finished'],
            $rows
        );

        // Two reference clocks: 'finished' is measured from run start (captured before dispatch);
        // 'oldest (disp)' is each job's age from its own dispatch/eligible time (fixed) or the sampler's
        // last ready-age reading (legacy). Different origins, so 'oldest (disp)' can slightly exceed
        // 'finished' -- a reporting origin difference, not a handler bug.
        $maxSlug = null;
        $maxGap = 0.0;
        foreach ($gaps as $slug => $g) {
            if ($g > $maxGap) {
                $maxGap = $g;
                $maxSlug = $slug;
            }
        }
        $this->line('');
        $this->line("NOTE: 'finished' counts from run start; 'oldest (disp)' counts from each job's own dispatch/");
        $this->line("eligible time (fixed) or the sampler's last ready-age reading (legacy) -- different reference");
        $this->line('points, so oldest (disp) can exceed finished by a small margin'.($maxSlug !== null && $maxGap > 0 ? " (largest this run: {$maxSlug} {$maxGap}s).": '.'));

        // ---- Why each account finished when it did ----
        // The point of the run: an account's finish time is set by ITS OWN upstream trouble, not by
        // waiting behind another account. This is read from the fake's own stats (what upstream did
        // to the account), so it is accurate for BOTH handlers -- the legacy handler marks everything
        // "success" and records none of these outcomes itself, but upstream still threw the same mix.
        $this->line('');
        $this->line('NOTE: WHY EACH ACCOUNT FINISHED WHEN IT DID');
        foreach ($accounts as $account) {
            $oldest = ($waitSeries[$account->slug] ?? []) === [] ? 0 : max($waitSeries[$account->slug]);
            $def = (int) RefreshAttempt::where('account_id', $account->id)->where('outcome', 'deferred_cooldown')->count();
            $this->line('  '.$account->slug.': '.$this->finishReason($account->slug, $fakeStats, $handler, (int) $oldest, $def));
        }

        // ---- Timing ----
        $busyFirst = $this->firstSuccessOffset('busy-agency', $runStart);

        $this->line('');
        $this->line('TIMING');
        $this->line(sprintf('  run length (sampled)...............: %.1fs', $lastT));
        $this->line(sprintf('  oldest ready job age (max)........: %.2fs', $maxOldest));
        $this->line(sprintf('  p95 oldest-ready wait (all).......: %d ms', $this->p95($waitSeriesAll)));
        if ($handler === 'legacy') {
            $this->line('  busy-agency recovered at..........: n/a (the old handler records every response as a success)');
        } else {
            $this->line('  busy-agency recovered at..........: '.($busyFirst !== null ? sprintf('%.1fs (429 window ended at 20s)', $busyFirst) : 'NONE'));
        }

        // ---- Data check ----
        $likesBad = Profile::where(fn ($q) => $q->whereNull('likes')->orWhere('likes', 0))->count();
        $revRegress = Profile::whereNotNull('last_success_at')
            ->where('last_success_at', '>=', date('Y-m-d H:i:s', (int) $runStart))
            ->where(fn ($q) => $q->where('revision', '<', self::TRUTH_REVISION)->orWhere('likes', '!=', self::TRUTH_LIKES))
            ->count();
        $dupes = DB::table('profiles')->select('account_id', 'username', DB::raw('count(*) as c'))
            ->groupBy('account_id', 'username')->having('c', '>', 1)->get()->count();
        $pending = Profile::whereDoesntHave('attempts', fn ($q) => $q->whereIn('outcome', self::TERMINAL))->count();
        $stale = RefreshAttempt::where('outcome', 'stale_revision')->count();
        $dupRev = RefreshAttempt::where('outcome', 'duplicate_revision')->count();

        $this->line('');
        $this->line('DATA CHECK (vs the fake truth likes=121000 rev=11)');
        $this->line(sprintf('  profiles with likes 0 or null.....: %d', $likesBad));
        $this->line(sprintf('  revision/likes regressions........: %d  (refreshed but not at truth)', $revRegress));
        $this->line(sprintf('  out-of-order refused (stale rev)..: %d  (older revision arrived; data kept)', $stale));
        $this->line(sprintf('  duplicate revision refused........: %d', $dupRev));
        $this->line(sprintf('  duplicate profiles................: %d', $dupes));
        $this->line(sprintf('  profiles still pending............: %d', $pending));
        $this->line(str_repeat('=', 78));

        return self::SUCCESS;
    }

    /**
     * A one-line, data-driven reason for an account's finish time. It reads the fake upstream's own
     * stats (what upstream actually did to the account) AND the account's oldest queue wait from the
     * sampler, so it can tell apart three causes: the account's own rate-limit window, its own 5xx/slow
     * responses, and sitting behind OTHER accounts' work on the shared pool. Reading the fake's stats
     * (not our attempt rows) keeps it accurate for the legacy handler too, which records every outcome
     * as "success".
     *
     * An account's own upstream delay is at most a single slow response (~6s) plus one backoff (~5s);
     * an oldest wait well past that (HELD_BEHIND_MS) means its jobs waited behind other accounts.
     *
     * @param  array<string, string>  $fakeStats
     */
    private function finishReason(string $slug, array $fakeStats, string $handler, int $oldestWaitMs, int $deferrals = 0): string
    {
        $defClause = $deferrals > 0 ? " The fix's own limit of 2 in-flight calls per account deferred it {$deferrals}×." : '';
        $rl = (int) ($fakeStats["{$slug}:rate_limited"] ?? 0);
        $se = (int) ($fakeStats["{$slug}:server_error"] ?? 0);
        $slow = (int) ($fakeStats["{$slug}:slow"] ?? 0);
        $late = (int) ($fakeStats["{$slug}:late"] ?? 0);
        $tail = $late > 0 ? " A late (older) revision also arrived {$late}× (the fixed handler refuses it; the stored data is kept)." : '';
        $waitS = round($oldestWaitMs / 1000, 1);
        $heldBehind = $rl === 0 && $oldestWaitMs > self::HELD_BEHIND_MS;

        if ($rl > 0) {
            if ($handler === 'legacy') {
                // Legacy has no cooldown: it retried inside the worker (blocking) and wrote whatever
                // came back, so it corrupted data AND pinned the shared workers for the whole window.
                return "upstream rate-limited it ({$rl}× 429); the legacy handler retried inside the worker (blocking) and wrote bad data; no cooldown, so it also pinned the shared workers.";
            }

            return "upstream rate-limited it ({$rl}× 429) and it waited that window out on a per-account cooldown; other accounts kept flowing.".$defClause.$tail;
        }

        if ($heldBehind) {
            return "its jobs waited behind other accounts' work (oldest wait {$waitS}s, far past its own upstream delay of {$se}× 500 / {$slow} slow); the busy account's blocking retries held the shared workers.".$tail;
        }
        if ($se > 0 || $slow > 0) {
            return "paced by its own upstream trouble ({$se}× 500, {$slow} slow); it never queued behind another account.".$defClause.$tail;
        }

        return 'clean upstream responses, so it finished as fast as the workers could drain it.'.$defClause.$tail;
    }

    /** Calls per valid refresh; when nothing is valid, calls per claimed success, marked "(0 valid)". */
    private function callsPer(int $calls, int $valid, int $succ): string
    {
        if ($valid > 0) {
            return (string) round($calls / $valid, 2);
        }
        if ($succ > 0) {
            return round($calls / $succ, 2).' (0 valid)';
        }

        return 'n/a';
    }

    /** p95 of an already-sorted (or unsorted) list of integer waits, in the list's unit. */
    private function p95(array $waits): int
    {
        if ($waits === []) {
            return 0;
        }
        sort($waits);

        return $waits[(int) floor(0.95 * (count($waits) - 1))];
    }

    /** When the account's last job concluded: every profile reached a terminal outcome. */
    private function finishedOffset(string $slug, float $runStart): ?float
    {
        $account = Account::where('slug', $slug)->first();
        if (! $account) {
            return null;
        }
        $profiles = Profile::where('account_id', $account->id)->count();
        $concluded = RefreshAttempt::where('account_id', $account->id)
            ->whereIn('outcome', self::TERMINAL)->distinct('profile_id')->count('profile_id');
        if ($profiles === 0 || $concluded < $profiles) {
            return null;   // not everyone concluded
        }
        $last = RefreshAttempt::where('account_id', $account->id)
            ->whereIn('outcome', self::TERMINAL)->max('finished_at');

        return $last ? ((float) \Illuminate\Support\Carbon::parse($last)->format('U.u') - $runStart) : null;
    }

    private function firstSuccessOffset(string $slug, float $runStart): ?float
    {
        $account = Account::where('slug', $slug)->first();
        if (! $account) {
            return null;
        }
        $first = RefreshAttempt::where('account_id', $account->id)->where('outcome', 'success')->min('finished_at');

        return $first ? ((float) \Illuminate\Support\Carbon::parse($first)->format('U.u') - $runStart) : null;
    }
}
