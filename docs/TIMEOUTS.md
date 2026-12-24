# Timeouts, retries and the queue: how the numbers fit together

Every layer that can wait has a bound, and the bounds are ordered so the inner one always trips
before the outer one. Nothing in a worker ever sleeps: waiting is expressed as a delayed re-queue,
never as a blocked worker.

## The ladder (inner → outer)

| Setting | Value | Where | Why |
|---|---|---|---|
| HTTP connect timeout | 2s | `UpstreamClient` | A refused/slow connect fails fast; most of the budget belongs to the response, not the handshake. |
| HTTP total timeout | 5s | `UpstreamClient` | Bounds the wait for the response headers under the PHP stream handler. A body that goes silent for 5s is failed by `read_timeout` and recorded as a `timeout`; a body that keeps trickling bytes is bounded by the job timeout below, not this 5s. |
| Job `$timeout` | 20s | `RefreshProfile` | Whole-run ceiling, and what bounds a body that trickles after the headers (the worker aborts at 20s and the job retries). Comfortably above one 2s+5s call plus DB writes, but far below the supervisor timeout so the job, not the supervisor, owns the kill. |
| Horizon supervisor `timeout` | 25s | `config/horizon.php` | The ceiling only for a job with no `$timeout` of its own. Laravel uses a job's own `$timeout` (20s) when set (`Worker::timeoutForJob`), so for RefreshProfile the 20s applies and this 25s never bites; it sits above the job timeout only so a job without its own `$timeout` still gets a full budget. |
| Redis `retry_after` | 60s | `config/queue.php` | How long before the queue assumes a reserved job died and hands it to another worker. Must exceed every in-run bound (25s) so a still-running job is never double-processed. |

`stream => true` sends the call through Guzzle's PHP stream handler. `timeout` (5s) bounds the wait
for the headers. `read_timeout` (5s) fails a body that goes silent for 5s, recorded as a `timeout`. A
body that keeps trickling bytes is bounded only by the 20s job timeout (the worker aborts and the job
retries, data untouched). A transport failure is retryable and split by cause: a timeout (read from
the exception; this path doesn't use cURL) is `timeout`, while a refused connection, DNS failure or a
redirect to a dead host is `connection_error`. The
job's own `$timeout` (20s) replaces the worker's 25s for this job; the 25s only covers jobs without
their own. All stay below Redis `retry_after` (60s), or Redis would hand a still-running job to a
second worker.

## Retry horizon, not a retry count

`retryUntil()` returns first dispatch + 30 min and overrides `$tries` (while `retryUntil` is set, Laravel's worker doesn't consult `$tries` at all). A refresh keeps retrying its transient failures for up to 30 minutes, then
stops, whether that took 3 attempts or 15. `$maxExceptions = 3` is an independent escape hatch for
*uncaught* errors (a bug), so a crash-looping job dies quickly instead of burning the whole horizon.

## Backoff and the budget

- **Transient failures** (5xx, connection timeout) release with full-jitter exponential backoff:
  a random delay in `[1, min(60, 5 · 2^n)]` seconds, where `n` is the number of prior upstream calls
  for this refresh. Full jitter spreads a thundering herd after an upstream blip.
- **Rate limits** (429) use the per-account cooldown (see below), not the generic backoff.
- **Hard budget**: at most 5 real upstream calls per `refresh_id` (deferrals don't count). Once
  spent, the refresh is failed with `budget_exhausted`. This caps the load one profile can put on a
  struggling upstream even within the 30-minute horizon.

## Keeping one account from delaying the others

Fairness is three independent mechanisms, all keyed by account id:

1. **No worker ever sleeps.** A slow or limited account produces a recorded outcome and a delayed
   re-queue; the worker is free again immediately.
2. **Per-account cooldown** (`AccountCooldown`, cache/Redis). A 429 parks *that account* for a growing
   window: base 5s, doubling, but the self-escalation is capped at 20s so the
   account comes back soon after a limit lifts; a server-sent `Retry-After` (seconds or an HTTP-date)
   is honoured instead when present, up to a 60s hard cap. Jobs for the parked account defer cheaply,
   no upstream call, no budget spent, while every other account flows.
3. **Per-account concurrency funnel** (`AccountFunnel`, cache/Redis). At most
   `concurrency_per_account` (2) workers touch one account's upstream at once; the rest are turned
   away cheaply. One account can never occupy the whole pool.

## `WithoutOverlapping`

Keyed by profile id, `expireAfter(30)`, `releaseAfter(10)`: a second worker for the same profile
waits briefly and re-queues rather than running a duplicate; the lock self-expires if a worker dies.
It works alongside the scheduler's atomic claim and the revision compare-and-set: three
layers, so a duplicate run is both unlikely and harmless.

A `SIGKILL` right after the commit but before the ack exercises this: the killed run prints no result
line; after `REDIS_QUEUE_RETRY_AFTER` the job is redelivered, and both `RELEASED` lines in
`docs/evidence/07-crash-replay.txt` are that redelivered copy deferring on `WithoutOverlapping` until
the dead worker's lock expires. It then records `duplicate_revision`, one data change, idempotent.
`make crash-replay` sets `REDIS_QUEUE_RETRY_AFTER=15` (a demo value below the 20s job timeout;
production stays at 60s). That covers a killed worker, not a real host failure (power loss, partition,
Redis failover or lost writes, a kill mid-HTTP or mid-transaction) or exactly-once delivery; in
production I'd add Redis persistence/HA, reserved-job monitoring, and a staging chaos test.

A `WithoutOverlapping` deferral happens in the middleware, before `handle()` runs, so it writes no
`refresh_attempts` row and no `refresh.log` line: those `RELEASED` deferrals are visible only in the
queue worker's own output (as in `07`), not in the structured refresh log.
