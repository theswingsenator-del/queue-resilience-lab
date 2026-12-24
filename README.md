# queue-resilience-lab

[![tests](https://github.com/theswingsenator-del/queue-resilience-lab/actions/workflows/tests.yml/badge.svg)](https://github.com/theswingsenator-del/queue-resilience-lab/actions/workflows/tests.yml)

A Laravel 13 + Horizon service that keeps creator profiles fresh when the upstream API misbehaves.

It is a practice project. Failures are reproduced against a **simulated upstream**: a local fake that changes its response
shape, returns 429 without `Retry-After`, sends empty 500s, stalls, and delivers old revisions late.

**[Watch the replay](https://theswingsenator-del.github.io/queue-resilience-lab/)**: both handlers on the same outage, side by side.

**The lesson: a job marked "completed" is not proof that it worked.**

```mermaid
flowchart LR
  S[Scheduler] --> Q[(Redis queue)] --> H[Horizon workers]
  H --> L{Account cooldown<br/>and limit} --> U[Fake upstream]
  U --> V[Validate] --> C[Write only if newer] --> D[(MySQL)]
  H --> A[Attempt log]
```

## Try it on a real API

```bash
make live u=torvalds
```

Fetches that GitHub profile through the queue and stores followers as `likes`. Same validation,
ordering, retry and cooldown code as the simulation. No token needed (60 requests an hour; set
`GITHUB_TOKEN` for more). Sample output: [`docs/evidence/09-live-github.txt`](docs/evidence/09-live-github.txt).

## Results

55 profiles, 3 accounts, one of them rate limited for 20 seconds. Same seed for both handlers.

| | Naive handler | Fixed |
|---|---|---|
| Profiles corrupted | 55 of 55 | 0 of 55 |
| Profiles stored correctly | 0 of 55 | 55 of 55 |
| 429s taken from the upstream | 107 | 4 |
| Upstream calls | 130 | 71 |
| Quiet account fully refreshed at | 20.6s | 14.1s |
| Busy account finished at | 20.6s | 57.1s |

The busy account finishes later with the fix because it waits out the rate limit instead of writing
zeros. The fixed run also makes 3 extra calls to fetch late, older revisions, which it refuses.
Timings vary between runs. Raw output: [`docs/evidence/`](docs/evidence/).

## What makes it safe

- **Validate before writing.** A missing or malformed value never overwrites good data.
- **Only move forward.** The update applies only if the incoming revision is newer, so duplicates,
  replays and late responses are harmless.
- **No sleeping workers.** Waiting is a delayed release, with jittered backoff.
- **Noisy-neighbour isolation.** A cooldown and a concurrency limit per account.
- **Crash tested.** A worker is SIGKILLed after its commit; the redelivery changes nothing.

## Run it

Needs Docker with the compose plugin (on Windows, use WSL2).

```bash
make install && make up
make test             # full suite against MySQL
make repro            # the naive handler against each failure case
make workload-legacy  # before
make workload-fixed   # after
make crash-replay     # kill a worker mid-flight
make clean
```

## Limits

The failure scenarios use a simulated upstream; `make live` is the one real call path. The local runs show correctness and fairness, not throughput at scale.

More: [design](docs/DESIGN.md) · [timeouts](docs/TIMEOUTS.md) · [scaling](docs/SCALING.md) ·
[production plan](docs/PRODUCTION_PLAN.md)
