# Scaling to 50M jobs/day

50M/day is ≈ 579 refreshes/second on average, but the average is the wrong number to design for:
refreshes come due in clusters (everything on a 24h/72h cadence bunches at the hour it was first
seeded), so real peaks are several times higher. The scheduler already spreads `next_refresh_at` with
jitter; that smooths, it does not flatten.

## What to measure first

One line each:

- peak arrivals per second (not the daily average);
- job duration histogram (how long a refresh really takes);
- jobs in flight = arrival rate × duration (Little's law);
- retry amplification: attempts per success, broken down by account;
- deferral churn: released/re-queued jobs per success (the cooldown and the per-account funnel trade upstream calls for extra queue cycles, so this is the Redis and scheduler cost to watch at scale);
- DB writes per second and the row-growth rate of `refresh_attempts`;
- Redis ops per second and memory;
- upstream `429` rate per account;
- the share of all jobs coming from the largest accounts.

## Likely first bottleneck: one blocking PHP worker per HTTP call

A PHP worker is busy for the whole upstream call. Assuming ~0.5s per call (an assumption to replace
with the measured duration histogram), that is ≈ 290 workers in flight just to hold the average
(579 × 0.5), and ≈ 900 at an assumed 3× peak. At the memory a refresh worker holds here (see
`docs/evidence/00-demo.txt`, tens of MB), ≈ 900 workers is tens of GB of RAM, almost all of it
sitting idle waiting on network I/O.

**Evidence to collect:** Horizon's wait and runtime per queue, the duration histogram, and
attempts-per-success by account.

## Limits this design hits first

- The per-account concurrency cap of 2 limits one account to about `2 / call-time` upstream calls a
  second, roughly 4/s or ~345k/day at an assumed 0.5s. An account with more due profiles than that
  can never catch up, however many workers run; such accounts need a higher cap or batching.
- `profiles:schedule-due` claims and dispatches one row at a time, once a minute. At 579/s it would
  have to claim ~35k rows a minute and would overrun its window; the claim has to become a batched,
  set-based update (claim N due rows in one statement, dispatch in bulk).
- Every deferral writes a `refresh_attempts` row (169 deferral rows against 71 real calls in `06`),
  so at scale deferrals dominate the table's growth; a deferral should increment a per-account
  counter instead of inserting a row, keeping rows for real attempts only.

## First change: batch per account

One job refreshes up to N profiles of a single account using `Http::pool` for the concurrent calls
and a single bulk compare-and-set for the writes. That cuts the number of jobs, Redis operations and
workers by roughly N, keeps each account's rate limit in one place, and turns many tiny DB writes into
few.

This local run does not prove 50M/day. It proves the correctness and fairness properties
that have to hold at any scale; the numbers above are what I would measure and change next.
