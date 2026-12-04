# Gold price alerts

A Laravel 11 service for one-time gold price alerts in **whole Tomans**, using PostgreSQL, Redis and Horizon. Matched alerts are replaced atomically with outbox notifications, then delivered by queue workers.

The demo uses two seeded users, a simulated gold price and a [logging mailer](app/Services/Mailer.php). Each notification uses its alert owner's email. The mailer logs the recipient instead of sending external email.

## Run locally

Requires Docker Compose **2.24+**. [Compose](compose.yaml) uses [`.env.docker.example`](.env.docker.example) by default. Optional overrides go in `.env.docker`.

```bash
docker compose up -d
```

The stack includes PHP 8.3, PostgreSQL 16, Redis 7, migrations, the scheduler and Horizon. Check [health](http://127.0.0.1:8000/up) and [Horizon](http://127.0.0.1:8000/horizon), available with `APP_ENV=local`. The migration container exits after success.

The migration container seeds `test@example.com` and `second-demo@example.com`. Alert requests default to the first user. Pass `X-Demo-User: second` to create, list, or delete alerts as the second user. This selector is for the local demo and carries no authentication.

```bash
curl -H 'Content-Type: application/json' -d '{"target_price":25100000}' http://127.0.0.1:8000/api/alerts
curl -H 'X-Demo-User: second' -H 'Content-Type: application/json' -d '{"target_price":25100000}' http://127.0.0.1:8000/api/alerts
```

```bash
docker compose logs -f scheduler horizon
# After code changes
docker compose build app
docker compose up -d
```

`docker compose down` preserves the volumes. The image generates a development key. Set `APP_KEY` in `.env.docker` to retain it across rebuilds.

## Architecture

```text
Watcher → match alerts → commit matched-alert removal and outbox insert
Relay   → enqueue outbox IDs in Redis → mark dispatched
Worker  → execution lock → read unsent notification → deliver → mark sent
```

- **Exact prices.** PHP `int` and PostgreSQL `BIGINT` keep whole-Toman arithmetic exact. Expiry times use UTC.
- **Bounded work.** The [matcher](app/Services/AlertMatchingService.php) uses batches of 1,000 by default, indexed target ranges and `FOR UPDATE SKIP LOCKED`. Each run fixes the observed price and maximum alert ID, so concurrent inserts cannot extend it indefinitely.
- **Durable handoff.** Matching and outbox insertion commit together. The [relay](app/Services/AlertService.php) marks a batch as dispatched after all its queue pushes succeed. If a later push fails, earlier Redis pushes survive and the next relay run can enqueue those rows again while they remain unsent. `dispatched_at` tracks handoff and `sent_at` tracks completion.
- **Separate delivery.** Workers send through the [PriceAlertMailer contract](app/Contracts/PriceAlertMailer.php), keeping delivery outside database transactions and row locks.

The [job](app/Jobs/SendPriceAlertEmail.php) supports **at-least-once enqueue and idempotent delivery**. A 60-second execution lock per outbox ID prevents simultaneous sends. A competing job exits, leaving the lock holder responsible for completion and retries. Once `markSent` records a successful send, `findUnsent` skips the row on later attempts. Missing rows are also ignored.

Workers must share Redis and use `CACHE_STORE=redis`, because execution locking uses the default cache store. Keep the enforced job timeout below the lock expiry and queue `retry_after`. Current values are **30 < 60 < 90 seconds**, with five attempts and a ten-second backoff. Timeout enforcement requires `pcntl`. A real mailer needs a shorter network timeout.

A crash before saving `sent_at`, or an uncertain provider response, can repeat a send. The mailer receives the outbox ID for provider-side deduplication. Jobs recorded in `failed_jobs` can be retried through [Horizon](http://127.0.0.1:8000/horizon) or `php artisan queue:retry <id>`. A job lost from Redis must be re-dispatched using its outbox ID after confirming no worker is processing it. The relay skips rows with `dispatched_at` already set. Lock expiry alone does not requeue work.

This read-only query lists incomplete handoffs for inspection, including jobs still in progress.

```sql
SELECT id, dispatched_at FROM alert_outbox
WHERE dispatched_at IS NOT NULL AND sent_at IS NULL ORDER BY dispatched_at, id LIMIT 20;
```

The [mock price provider](app/Services/MockGoldPriceProvider.php) starts at 25,000,000 Tomans and changes by a random integer from −200,000 to +200,000 on each `current()` call. Matching uses sampled prices, so crossings between observations can be missed.

| Scheduled command | Interval |
| --- | --- |
| `alerts:watch` | 15 seconds |
| `alerts:dispatch` | 20 seconds |
| `alerts:cleanup-expired` | 5 minutes |
| `alerts:cleanup-outbox` | Daily at 00:00 UTC, retaining seven days of sent rows |

The [schedule](routes/console.php) prevents overlapping runs. Matching that exceeds 15 seconds can delay later observations.

## Benchmarks

The baseline run predates per-user recipient lookup. It used **2,000,000 alerts across 100,000 user IDs**, PHP 8.3, PostgreSQL 16, Redis 7 and k6 2.4.0, with 8 Docker CPUs and 3.77 GiB RAM. Scheduler and queue workers were stopped. These results exclude notification delivery.

[matching.php](benchmarks/matching.php) measures matching, commits and outbox inserts in batches of 1,000. Seeding is outside the timing.

| Matches | Elapsed | PHP peak |
| ---: | ---: | ---: |
| 0 | 40.57 ms | 20 MiB |
| 1,000 | 199.80 ms | 24 MiB |
| 10,000 | 554.70 ms | 26 MiB |
| 100,000 | 5.78 s | 26 MiB |
| 500,000 | 42.25 s | 26 MiB |

All cases passed count and repeat-price checks. The 500,000-match burst exceeded the watcher interval.

[api.js](benchmarks/api.js) measured HTTP traffic using `artisan serve` with four workers, one mock user and up to 100 k6 virtual users. Each load level ran for one minute after warmup.

| Target RPS | Reported RPS | P95 | P99 | Dropped iterations |
| ---: | ---: | ---: | ---: | ---: |
| 50 | 45.7 | 62 ms | 87 ms | 0 |
| 100 | 66.0 | 1.71 s | 4.08 s | 499 |
| 200 | 66.3 | 1.69 s | 4.15 s | 2,494 |
| 500 | 58.1 | 4.13 s | 5.39 s | 8,593 |

All completed requests passed. Dropped iterations never started. The development server, shared mock-price lock and single-user workload limit conclusions about production capacity.

### Reproduce

Use Bash and k6 with the local Docker image built. The separate Compose project isolates benchmark volumes. **The scripts truncate `alerts` and `alert_outbox` in `pricealert_benchmark`.**

```bash
bench() { docker compose -p goldbench "$@"; }
bench up -d --wait db redis
# Once per benchmark volume
bench exec -T db createdb -U pricealert pricealert_benchmark
bench run --rm --no-deps -e DB_DATABASE=pricealert_benchmark app php artisan migrate --force
bench run --rm --no-deps -e DB_DATABASE=pricealert_benchmark -e ALERT_BATCH_SIZE=1000 app php benchmarks/matching.php

# Restore the dataset and start the benchmark server
bench exec -T db psql -U pricealert -d pricealert_benchmark -v ON_ERROR_STOP=1 < benchmarks/seed.sql
bench run --rm --no-deps -p 127.0.0.1:8001:8000 \
  -e DB_DATABASE=pricealert_benchmark -e PHP_CLI_SERVER_WORKERS=4 app
```

In another terminal, run k6 from the project root.

```bash
export BASE_URL=http://127.0.0.1:8001
RPS=10 DURATION=30s k6 run benchmarks/api.js
for rate in 50 100 200 500; do
  RPS=$rate DURATION=1m k6 run benchmarks/api.js
done
```

Inspect each summary, including threshold failures at high load. Stop the server with Ctrl+C, then run `docker compose -p goldbench down`.

## Tests

Verified on PHP 8.3 and PostgreSQL 16. Running `php artisan test` with the default SQLite configuration runs the basic tests and skips the alert database tests. For the full suite, use PostgreSQL and a disposable database ending in `_test`. Feature tests run `migrate:fresh` and must run serially.

```bash
# Once per test volume
docker compose exec -T db createdb -U pricealert pricealert_test

docker compose run --rm --no-deps -T -e APP_ENV=testing -e DB_DATABASE=pricealert_test \
  -e ALERT_BATCH_SIZE=1000 -e CACHE_STORE=array -e SESSION_DRIVER=array -e MAIL_MAILER=array -e LOG_CHANNEL=null \
  app php vendor/bin/phpunit --do-not-cache-result
```

Coverage includes price validation, matching, batch rollback, row locking, outbox handoff, execution locks, retries and retention. Tests use an array cache and queue fakes. Redis concurrency requires a separate integration check.
