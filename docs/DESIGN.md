# Design

Full design notes behind the fix. The README has the summary; this is the detail.

## Data path

`App\Upstream\ProfileResponseParser` is pure (no IO): it turns an upstream status + raw body into a
validated `ParsedProfile`, or throws `InvalidUpstreamResponse` with a stable reason code. Validating
*before* touching stored data is what stops a format change or a garbage body from erasing a good
profile. Rules:

- `likes` may be top-level (old shape) or in `profile.likes` (new shape); both present and different →
  `ambiguous_format` (I do not guess), both equal → accepted.
- `likes` must be a JSON integer ≥ 0. Missing, null, negative, float, bool and strings (even numeric
  ones) are rejected: a type change upstream is a signal to alert on, not to silently coerce.
- `revision` is required and must be a positive integer.
- Decode with `JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING`, so a huge number becomes a string and
  then fails the integer check rather than being half-read as a float.
- A 2xx body that is not a JSON object is invalid.

Kept profile fields (the "full profile information" stored in `profiles.data`): `username`, `name`,
`about`, `avatar_url`, `header_url`, `posts_count`, `photos_count`, `videos_count`, `subscribe_price`,
`is_verified`, `location`, `joined_at`. `make demo` prints all of them.

`App\Upstream\UpstreamClient` makes one call per profile with header auth (never a token in the URL),
a 2s connect / 5s total timeout, and no internal retry. It asks the HTTP client not to buffer the
body (`stream => true`) and reads it with `readBounded()`: it rejects early if the declared
`Content-Length` is over 1 MB, otherwise reads the stream in 8 KB chunks and throws
`response_too_large` the moment the total crosses 1 MB, so an oversized body is never fully pulled
into memory. A non-2xx response is classified on its status alone and its body is never read.
`stream => true` sends the call through Guzzle's PHP stream handler: `timeout` (5s) bounds the wait
for the headers, `read_timeout` (5s) fails a body that goes silent for 5s (recorded as `timeout`), and
a body that keeps trickling bytes is bounded only by the 20s job timeout. A body read that raises a
transport error is classified as a retryable `timeout`, with stored data left untouched.

## Write path: compare-and-set

`App\Refresh\ProfileRefresher::apply()` writes the data and the attempt row in one transaction. The
data write is guarded on the revision:

```sql
UPDATE profiles
   SET likes = ?, revision = ?, data = ?, display_name = ?,
       last_attempt_at = ?, last_attempt_outcome = 'success',
       last_success_at = ?, consecutive_failures = 0,
       next_refresh_at = ?, refresh_queued_at = NULL, updated_at = ?
 WHERE id = ? AND (revision IS NULL OR revision < ?)   -- only ever move forward
```

If the guarded `UPDATE` affects 1 row → `success`. If it affects 0 rows, the incoming revision is a
duplicate (`= stored`) or stale (`< stored`): a second plain `UPDATE` records the no-op attempt and
reschedules the row, touching only `last_attempt_at`, `last_attempt_outcome`, `refresh_queued_at`
and `next_refresh_at`, never `likes`, `revision`, `data`, `last_success_at`, `updated_at` or
`consecutive_failures`. This is what makes a replay or a late/older delivery safe.

Three distinct questions, three distinct sets of columns: last attempt (any outcome), last success
(only a real success), last failure (reason + detail). The attempt row is written in the same
transaction as the data, so the audit trail can never disagree with the stored profile.

## Queue behaviour (`App\Jobs\RefreshProfile`)

Classifies every outcome and picks the action: `429` → cooldown the account + retry with jitter;
`5xx`/timeout → retry with full-jitter backoff; `404`/`410` → permanent (gone): stop retrying and
reschedule at the normal 24h/72h cadence; `401` → pause the account (every profile on it would fail
the same way), stop; `403` → fail only that profile, stop; invalid/oversized → permanent, stop;
`success` → CAS write. A paused account
records one `permanent_error` (`account_paused`) and stops without releasing.

Fairness is two Redis mechanisms keyed by account id: a cooldown (set on `429`) so a limited
account's jobs defer cheaply instead of hammering upstream, and a concurrency funnel
(`Illuminate\Redis\Limiters\ConcurrencyLimiter`, ≤2 in flight per account, 30s self-expiring slots) so
one busy account cannot occupy every worker. A job that cannot get a slot defers without calling
upstream. No in-worker sleeping: a worker records the outcome and `release()`s with a delay, freeing
itself at once.

Scheduling: `profiles:schedule-due` dispatches due profiles on a 24h/72h cadence (24h for > 100k
likes, 72h at or below, minus up to 5% jitter so same-age profiles do not bunch), claims each row atomically so two schedulers cannot double-dispatch, skips
paused accounts, and `ShouldBeUnique` + `WithoutOverlapping` stop duplicate in-flight work per profile.

## Decisions

1. **`likes` is nullable; 0 is a real value.** "Unknown" (never fetched) must differ from "really
   zero". The corruption check is "`likes` is 0 or null", and the parser rejects a missing `likes`
   rather than defaulting it to 0.
2. **Reject numeric strings.** `"120000"` is not `120000`; accepting it invites silent type drift.
3. **The guarded UPDATE is the real protection.** `WHERE revision IS NULL OR revision < ?` makes
   "highest revision wins" a property of the write itself, so two racing workers can't both apply. I
   also read the row with a short `SELECT ... FOR UPDATE` inside the same transaction, only so the
   no-op is labelled exactly (`duplicate_revision` when equal, `stale_revision` when older).
4. **`retryUntil` (a 30-minute horizon), not a fixed `tries`.** Backoff timing, not an attempt counter,
   decides when to give up.
5. **A hard 5-call upstream budget per refresh.** A bug or pathological upstream cannot turn one
   refresh into unbounded calls.
6. **Timeouts shorter than the job timeout, shorter than the worker-supervisor timeout.**
7. **The attempt row is written in the same transaction as the data**, so the audit trail cannot
   disagree with the stored profile.
8. **Both handlers stay in the codebase.** `REFRESH_HANDLER` points the regression tests at either
   handler, which is how the same 8 tests run red against the old one and green against the fix. The
   load runs choose with `workload:run --handler`.
9. **The legacy handler stays faithful to the incident spec** (top-level likes, missing → 0, every response
   marked success, in-worker sleeping retries). I shortened only the legacy sleep *duration*
   (1000–3000 ms → 500–1500 ms) so three timed-out attempts finish inside the 25s worker-supervisor
   timeout and the "before" run drains deterministically; the worker is still pinned (that is how one
   busy account starves the rest), and the data behaviour is unchanged: `make repro` is byte-identical
   to `docs/evidence/01-legacy-behaviour.txt`.

## Machine specs and workload parameters

Everything was built and run on one box:

| | |
|---|---|
| CPU | 2 vCPU, Intel Xeon Platinum 8488C |
| RAM / swap | 7.6 GiB / 2.0 GiB |
| OS / kernel | Ubuntu 24.04.5 LTS / 6.x aws |
| Docker / Compose | 29.10.2 / v5.8.1 |
| PHP (app container) | 8.3 |
| Laravel / Horizon / Scout | 13 / 5.52 / 11 (driver: database) |

**Workload (both handlers, `--seed 42`):** 55 profiles: busy-agency 40 (@120k likes), quiet-agency 10
(@120k), demo-agency 5 (@50k), all at revision 10. Fake defaults: 10% `500`, 5% slow. busy-agency adds
a 20s `429` window (no `Retry-After`) and 3 late-revision profiles. Horizon: 4 fixed workers on one
`refresh` queue, 128 MB each, recycled every 1000 jobs.

**Timing vs integrity.** The fixed handler's integrity numbers (corrupted, valid, stale refused,
duplicates, pending) held on every rerun at `--seed 42`; the legacy handler's do not always, because its
blocking in-worker retries can thrash: on one rerun a busy job hit the 180s run cap, leaving 54 of 55
corrupted and 1 pending. The committed 05 is a run that drained fully. Wall-clock timings (finish times,
p95 / oldest wait) vary run to run for both because worker scheduling is not seeded.

**Wait fields.** Each attempt logs two distinct quantities: `wait_since_eligible_ms` (time since the
attempt last became eligible, reset on every release) and `age_since_dispatch_ms` (time since first
dispatch, which grows across releases). The `refresh_attempts.wait_ms` column equals
`age_since_dispatch_ms`; the workload report's `p95 wait` and `oldest (elig)` columns use
`wait_since_eligible_ms`, and its `oldest (disp)` column uses `age_since_dispatch_ms`.
