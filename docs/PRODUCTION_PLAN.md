# Production plan

How this change would go to production, and what to do if the incident were live right now.

## First 15 minutes

Confirm no deploy is mid-flight. Watch Horizon's wait and throughput, the upstream status mix per
account, and the count of profiles with `likes` 0/null since the incident
started; sample one raw upstream response to see what is actually coming back. Pausing the scheduler
is not enough on its own: jobs already queued keep running the old handler and keep writing zeros, so
pause the workers too (`php artisan horizon:pause`, or pause the `refresh` supervisor). Then snapshot
the affected rows, decide whether to drain or clear the backlog, and lower concurrency for the hot
account.

## Rollout

The job class is chosen where the job is dispatched, and here the scheduler always dispatches the
fixed job. For a canary I'd add a per-account flag to the scheduler's dispatch, turn it on for a few
accounts, watch valid refreshes, calls per refresh, the oldest wait and invalid responses, then turn
it on for everyone. It needs one additive migration (revision, the last_failure_* columns, consecutive_failures, refresh_queued_at and the refresh_attempts table), deployed before the code. Because it only adds, a rollback leaves it in place.

## Rollback triggers

`likes` 0/null climbing, valid-refresh ratio dropping, upstream `5xx`/`429` spiking beyond the
cooldown, or backlog growing faster than it drains.

Rolling back puts the old handler back, and that's the one that writes zeros, so the scheduler stays
paused for as long as we're rolled back.

## Repair

`refresh_attempts` stores no `likes`, so restore each zeroed `likes` from the latest database backup or
binlog point taken *before* the incident, then force-refresh those profiles first. Forward-only,
idempotent writes make the re-refresh safe.

## Verify recovery

The zero-likes count is back to baseline, the oldest wait is under target, and no profile is past its
24h/72h due time.
