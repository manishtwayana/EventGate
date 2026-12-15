# Performance

Load tests with [k6](https://k6.io) against a local Docker Compose stack. The method, scripts and
the load-test mode are described in [`loadtest/README.md`](../loadtest/README.md).

## Environment

| | |
| --- | --- |
| Machine | Intel Core i5-5300U @ 2.30 GHz (2 cores, 4 threads), 7.1 GiB RAM, Ubuntu |
| Stack | Nginx, PHP-FPM, PostgreSQL 16, Redis 7, Horizon, Reverb, scheduler, a local HTTP sink |
| Load generator | k6 in Docker **on the same machine**, so every number below is a floor |
| Mode | `docker-compose.loadtest.yml`: `APP_ENV=production`, debug off, 16 static PHP-FPM workers, OPcache without timestamp checks, config and route caches |
| Method | open model (`ramping-arrival-rate`): a fixed number of arrivals per second, so latency is measured under offered load and overload shows up as `dropped_iterations` |
| Payload | signed (HMAC-SHA256) JSON of about 150 bytes, unique idempotency key per request |

Only runs in which every request returned `202` are reported. Earlier runs against a stale Nginx
address returned errors and were discarded.

## Ingest latency and sustainable rate

`p95` is the 95th percentile of `http_req_duration`. Zero dropped iterations means the offered
rate was sustained.

| Offered rate | Background workers (Horizon) | Median | p95 | p99 | Dropped | Verdict |
| --- | --- | --- | --- | --- | --- | --- |
| 20 req/s | running | 41 ms | 77 ms | 119 ms | 0 | sustained |
| 30 req/s | running | 37 ms | 112 ms | 144 ms | 0 | sustained |
| 40 req/s | running | 41 to 48 ms | 242 to 589 ms (3 runs) | 338 to 887 ms | 0 | sustained, noisy tail |
| 60 req/s | running | 3.9 s | 7.2 s | 7.6 s | 310 | saturated |
| 60 req/s | paused | 42 ms | 75 ms | 145 ms | 0 | sustained |
| 100 req/s | paused | 4.2 s | 7.0 s | 7.4 s | 1,122 | saturated |

The best case for a single request is about 30 ms.

## Full pipeline: ingest, queue, delivery

All events were delivered to the sink with **0 failures and 0 duplicate attempts**.

| Scenario | Events | Result |
| --- | --- | --- |
| Concurrent: 100 req/s offered (ingest saturated at about 29 req/s), delivery running | 1,912 | all delivered, last one 3.4 s after the last request; **27.3 events/s** end to end |
| Backlog drain: 40 req/s into a stopped Horizon, then Horizon started cold | 1,799 | all delivered in 137 s; **13.1 events/s**, including Horizon scaling up from a cold start |

Each event costs three queue jobs: the delivery and two live-update broadcasts.

## Where the time goes

`docker stats` about 20 s into a 40 req/s run, Horizon running:

| Container | CPU |
| --- | --- |
| PHP-FPM | 95 to 104% (about one core, roughly 30 ms of CPU per request) |
| PostgreSQL | 54 to 66% |
| Horizon | 0.3 to 26% (bursty) |
| Redis | 11 to 20% |
| Reverb | 4 to 12% |
| Nginx | about 2% |

On two cores shared with the load generator, PHP and PostgreSQL use most of the machine. That
is why pausing the workers raises the sustainable rate from about 30 to at least 60 req/s: the
workers compete for the same cores as the request path.

## What load testing found

- **The sweeper scanned forever.** Events of a source without destinations never leave `pending`,
  and the sweeper re-examined every one of them each minute (33% CPU and 1.4 GB of network traffic
  in the scheduler container). It now skips sources without destinations and events older than 24
  hours. Covered by tests; the effect was not isolated in a comparable run.
- **Nginx kept a stale PHP address** after the app container was recreated, so every request
  failed. Nginx now re-resolves the address.
- **Running the test suite with a cached production config pointed it at the real database.** The
  base `TestCase` now refuses to run unless the environment is `testing` and the database name ends
  in `_test`.

## Caveats

- Everything shares one small machine, including k6, so absolute numbers are low and noisy. The
  40 req/s tail varied from 242 ms to 589 ms between runs.
- The first batch ran before the sweeper fix; later repeats ran after it.
- The 13.1 events/s figure is a cold-start backlog drain, not a ceiling.

## Next steps

- **Persistent PHP workers (for example Laravel Octane).** About 30 ms of CPU per request is mostly
  framework boot, so this is the largest lever on the request path.
- **Fewer queue jobs per event.** Coalesce live-update broadcasts instead of sending two per event.
- **Horizon tuning:** a higher minimum process count so a backlog drains at full speed immediately,
  and shorter retention of completed-job records in Redis.
- **Run k6 and the workers on separate machines** for numbers that reflect the gateway, not the
  laptop.
- **Partition `events` by month** once the table is large enough for index maintenance to matter.