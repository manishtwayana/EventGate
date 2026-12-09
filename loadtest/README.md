# Load testing

These tests measure the ingest endpoint (`POST /api/v1/ingest/{source}`) and the whole pipeline
(ingest → queue → delivery) with [k6](https://k6.io), which runs in Docker.

## What the load-test mode changes

`docker-compose.loadtest.yml` switches your stack to production-like settings. A development
stack (debug on, 5 PHP workers, timestamp checks) would measure the settings, not the gateway.

| Setting | Why |
| --- | --- |
| `APP_ENV=production`, `APP_DEBUG=false`, `LOG_LEVEL=warning` | No debug overhead or log noise; Horizon uses its production supervisor |
| PHP-FPM: 16 static workers (default pool: 5) | More than 5 concurrent requests |
| OPcache: no timestamp checks | Code is not re-read on every request |
| `INGEST_RATE_LIMIT_PER_MINUTE=600000` | The default limit (6000/min per source) would answer 429 above 100 requests/s |
| `ALLOW_PRIVATE_DESTINATIONS=true` + a `sink` container | A private, always-up destination that answers 200 instantly |

## Run it

```bash
# 1. Start the load-test stack and create the test data
docker compose -f docker-compose.yml -f docker-compose.loadtest.yml up -d
docker compose exec app php artisan db:seed --class=LoadTestSeeder    # prints both source IDs
docker compose exec app php artisan optimize                          # cache config, routes, views
docker compose restart horizon

# 2. Warm up, then measure the ingest path alone
bash loadtest/run.sh <ingest-only-id> 50 20s
bash loadtest/run.sh <ingest-only-id> 100 60s
bash loadtest/run.sh <ingest-only-id> 200 60s
bash loadtest/run.sh <ingest-only-id> 400 60s

# 3. Measure the whole pipeline (ingest + queue + delivery to the sink)
bash loadtest/run.sh <with-delivery-id> 100 60s
bash loadtest/drain.sh          # waits until everything is delivered and prints the total time
```

Raise the rate until a run fails its thresholds or reports dropped iterations. The highest
rate that passes is the sustainable throughput on your machine.

## Reading the output

- `http_reqs`: total requests and the achieved rate per second.
- `http_req_duration` p(95) / p(99): latency; the thresholds fail above 250 ms and 500 ms.
- `http_req_failed` and the `accepted (202)` check: anything but 202 counts as a failure.
- `dropped_iterations`: k6 wanted to send more than the gateway (or the load generator)
  could take. Any value above zero means the offered rate was not sustained.
- `drain.sh`: `end_to_end_events_per_second` is how fast events travelled from arrival to
  delivered, including the queue.

Summaries are also saved as JSON in `loadtest/results/` (ignored by git).

## Tips for honest numbers

- k6, Nginx, PHP, Postgres, Redis and Horizon all share one machine here, so the results are a
  floor. Run k6 from a second machine (`BASE_URL=http://<lan-ip>:8081 bash loadtest/run.sh ...`)
  for a cleaner picture.
- Record the hardware, `docker compose` version, PHP-FPM settings and the k6 version that k6
  prints at the start, next to the numbers.
- Repeat each rate two or three times and report the middle run.

## Back to normal

```bash
docker compose exec app php artisan optimize:clear     # drop the cached production config
docker compose up -d                                   # recreate containers without the override
docker compose rm -sf sink
docker compose exec postgres psql -U eventgate -d eventgate -c "delete from workspaces where slug = 'load-test';"
docker compose exec redis sh -c "redis-cli --scan --pattern '*idem:*' | xargs -r redis-cli del"
```

Do not run the PHPUnit suite while the load-test mode is active: it expects private destinations
to be blocked.
