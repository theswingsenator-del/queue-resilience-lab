.PHONY: live install up down sh test test-red test-green demo horizon-logs repro workload-legacy workload-fixed report crash-replay clean

# Build the image as the host user so bind-mounted files stay owner-editable. bash does not
# export $UID, so set it here; docker-compose.yml reads ${UID}/${GID}.
export UID := $(shell id -u)
export GID := $(shell id -g)

# First run on a fresh clone: create .env, build the app image, install PHP deps into the
# bind-mounted vendor/, and generate the app key. Safe to re-run.
install:
	cp -n .env.example .env 2>/dev/null || true
	docker compose build app
	docker compose run --rm app composer install
	docker compose run --rm app php artisan key:generate
	docker compose run --rm app php artisan migrate --force
	docker compose run --rm app php artisan optimize:clear

up:
	docker compose up -d

down:
	docker compose down

sh:
	docker compose exec app bash

test:
	docker compose exec app php artisan test

# The 8 regression tests against each handler (the REFRESH_HANDLER seam is read only by the tests).
test-red:
	-docker compose exec -T -e REFRESH_HANDLER='App\Jobs\LegacyRefreshProfile' app php artisan test --filter=IncidentRegressionTest | tee docs/evidence/02-tests-red.txt

test-green:
	docker compose exec -T app php artisan test --filter=IncidentRegressionTest | tee docs/evidence/03-tests-green.txt

# Fetch the demo_creator fixture through Horizon and print the stored profile.
demo:
	docker compose restart horizon
	docker compose exec -T app php artisan demo:seed
	docker compose exec -T app php artisan profiles:fetch demo-agency demo_creator | tee docs/evidence/00-demo.txt

# A real profile from GitHub's public API, through Horizon. Override with: make live u=yourname
u ?= torvalds
live:
	docker compose restart horizon
	docker compose exec -T app php artisan github:fetch $(u)

horizon-logs:
	docker compose logs -f --tail=100 horizon

# ---- Before/after workload, numbers, crash replay ------------------------------------------------

repro:
	docker compose exec -T app php artisan incident:reproduce

# Same seed for both runs so legacy and fixed are directly comparable.
workload-legacy:
	docker compose exec -T app php artisan workload:run --handler=legacy --seed=42 --duration=180
	docker compose exec -T app php artisan workload:report | tee docs/evidence/05-workload-legacy.txt

workload-fixed:
	docker compose exec -T app php artisan workload:run --handler=fixed --seed=42 --duration=180
	docker compose exec -T app php artisan workload:report | tee docs/evidence/06-workload-fixed.txt

report:
	docker compose exec -T app php artisan workload:report

# Real crash: a worker SIGKILLs itself right after the commit (CRASH_AFTER_COMMIT=1). With
# retry_after=15 the reserved job is redelivered and the replay completes as duplicate_revision.
# Horizon is paused for the demo so the one armed worker (not a Horizon worker) picks up the seeded
# job; it is brought back up at the end.
crash-replay:
	docker compose stop horizon
	docker compose exec -T app php artisan workload:crash-seed | tee docs/evidence/07-crash-replay.txt
	-docker compose exec -T -e CRASH_AFTER_COMMIT=1 -e REDIS_QUEUE_RETRY_AFTER=15 app timeout 25 php artisan queue:work redis --queue=refresh --sleep=1 --tries=50 2>&1 | tee -a docs/evidence/07-crash-replay.txt
	docker compose exec -T -e REDIS_QUEUE_RETRY_AFTER=15 app timeout 50 php artisan queue:work redis --queue=refresh --sleep=1 --tries=50 2>&1 | tee -a docs/evidence/07-crash-replay.txt
	docker compose exec -T app php artisan profiles:attempts demo-agency | tee -a docs/evidence/07-crash-replay.txt
	docker compose start horizon

# Tear everything down INCLUDING volumes (fresh DB next time). make down keeps volumes.
clean:
	docker compose down -v
