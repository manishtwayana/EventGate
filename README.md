# EventGate: High-Throughput Webhook & Event Gateway

[![tests](https://github.com/manishtwayana/EventGate/actions/workflows/tests.yml/badge.svg)](https://github.com/manishtwayana/EventGate/actions/workflows/tests.yml)

EventGate receives webhooks from third-party services, verifies and stores them, then reliably fans them out to your own servers with retries, rate limiting and a full audit trail. A real-time dashboard lets you manage sources and destinations, inspect every event as it arrives, search payloads and replay failed deliveries.

## Features

**Ingestion and delivery**

- **Fast ingestion:** `POST /api/v1/ingest/{source_uuid}` verifies the signature, stores the event and returns `202` without doing any outbound work in the request. Unguessable UUID URLs prevent endpoint enumeration, and each source is rate limited.
- **Signature verification:** optional HMAC-SHA256 per source (configurable header, constant-time comparison, computed over the raw body).
- **Idempotency:** a fast Redis check (`SET NX`) rejects duplicates cheaply; a partial unique index on `(source_id, idempotency_key)` in PostgreSQL is the source of truth.
- **Fan-out:** one source can deliver to many destinations, each with its own custom headers, rate limit and retry budget.
- **Reliable delivery:** exponential backoff with jitter; retries on timeouts, `5xx`, `408` and `429`; every attempt is recorded. Events that exhaust their retries or hit a permanent error become `failed`, which acts as the dead-letter list.
- **Replay:** failed events can be re-sent from the dashboard to the destinations that never received them.
- **Searchable payloads:** JSONB storage with a GIN index (`jsonb_path_ops`) powers payload search.
- **SSRF protection:** destination URLs that resolve to private or reserved addresses are refused when saved and blocked again at delivery time, and redirects are not followed.
- **Queue visibility:** Laravel Horizon for monitoring and worker auto-scaling.

**Dashboard** (Inertia + React, with accounts, workspaces and a live feed)

- **Event inspector:** newest-first list with cursor pagination, source and status filters, and a detail page with headers, pretty-printed payload, raw body and a delivery timeline (status code, latency, error and response body for every attempt).
- **Live feed:** new events and status changes stream in over Laravel Reverb without a refresh, with a connection indicator.
- **Payload search:** match fields with `type=invoice.paid`, nested paths with `data.object.id=cus_123`, combine up to five fields, paste a JSON fragment, or search by idempotency key or event ID (see [Search syntax](#search-syntax)).
- **Source and destination management:** create sources, copy ingest URLs, set or rotate signing secrets, pause a source, and add, edit or delete destinations with custom headers, retries and rate limits.
- **Multi-tenant workspaces:** members only ever see their own workspaces. Anything else returns `404`, so the existence of other workspaces is not revealed.

## Architecture

```mermaid
flowchart TD
    A[External provider] -->|POST /api/v1/ingest/source_uuid| B[Ingestion controller]
    B --> B1[1. Verify HMAC - optional per source]
    B1 --> B2[2. Idempotency check - Redis SET NX]
    B2 --> B3[3. Save headers, payload and raw body to PostgreSQL JSONB]
    B3 --> B4[4. Dispatch one DeliverWebhookJob per destination]
    B4 --> R[HTTP 202 Accepted]
    B4 --> Q[(Redis queue)]
    B3 -.-> W[Reverb broadcast]
    Q --> H[Horizon workers]
    H -->|HTTP POST| T[Destination server]
    T -->|2xx| OK[Mark delivered]
    T -->|timeout, 5xx, 408, 429| RT[Log attempt and retry with backoff]
    RT --> Q
    RT -->|max retries exceeded| F[Mark failed - dead-letter list]
    T -->|other 4xx| F
    F -->|Replay| Q
    OK -.-> W
    F -.-> W
    W -->|WebSocket| UI[Inertia + React dashboard]
```

## Tech stack

| Layer | Technology |
| --- | --- |
| Backend | PHP 8.3+, Laravel 13, Laravel Fortify (authentication) |
| Frontend | Inertia.js 3, React 19, TypeScript, Tailwind CSS 4, Vite (from the Laravel React starter kit) |
| Database | PostgreSQL 16 (JSONB, GIN) |
| Queue / cache | Redis 7, Laravel Horizon |
| Real-time | Laravel Reverb (WebSockets) |
| Infrastructure | Docker Compose (Nginx, PHP-FPM, Postgres, Redis, Horizon, Reverb, scheduler) |
| Testing / CI | PHPUnit feature tests, GitHub Actions |

## Quick start

Requirements: Docker and Docker Compose. PHP and Node are not needed on the host.

```bash
git clone https://github.com/manishtwayana/EventGate.git && cd EventGate
cp .env.example .env

docker compose up -d --build app postgres redis
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose exec app php artisan wayfinder:generate --with-form

# build the frontend (Node runs in a container)
docker compose run --rm node sh -c "npm ci && npm run build"

# start everything else
docker compose up -d
```

Open **http://localhost:8081**, register an account, then:

1. Go to **Sources → New source**. Paste the sender's signing secret, or click **Generate**.
2. On the source page, **Add destination** with a URL that is reachable from the internet (for example a [webhook.site](https://webhook.site) address).
3. Copy the **ingest URL** and send a test event (see below).
4. Watch it arrive on the **Events** tab.

For a ready-made demo instead, `docker compose exec app php artisan db:seed --class=DemoSeeder` creates `demo@example.com` (password `password`) with a sample source. Demo values only, never use them in production.

> All `artisan` and `composer` commands run inside the `app` container. After changing PHP code used by queued jobs or broadcasts, restart the long-running workers: `docker compose restart horizon reverb scheduler`.

### Services and ports

| Service | Purpose | Port |
| --- | --- | --- |
| `nginx` | Web entry point; also proxies WebSockets at `/app` and `/apps` | 8081 |
| `app` | PHP-FPM | internal 9000 |
| `horizon` | Queue workers; dashboard at `/horizon` | none |
| `reverb` | WebSocket server, reached through Nginx | internal 8080 |
| `scheduler` | Runs scheduled tasks (the pending-event sweeper, every minute) | none |
| `node` | Frontend tooling, only started on request (`frontend` profile) | 5173 |
| `postgres` | PostgreSQL 16 | 5432 (localhost only) |
| `redis` | Queues, cache, rate limiter, idempotency | 6379 (localhost only) |

Horizon processes three queues: `default`, `deliveries` (outbound webhooks) and `broadcasts` (live-UI events), so slow customer endpoints never delay dashboard updates. After editing the frontend, rebuild it with `docker compose run --rm node npm run build`.

### Required `.env` values

```dotenv
APP_URL=http://localhost:8081

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=eventgate
DB_USERNAME=eventgate
DB_PASSWORD=change-me

REDIS_CLIENT=phpredis
REDIS_HOST=redis
QUEUE_CONNECTION=redis
CACHE_STORE=redis
SESSION_DRIVER=redis

BROADCAST_CONNECTION=reverb

# Server side: Laravel publishes to Reverb inside the Docker network
REVERB_APP_ID=eventgate
REVERB_APP_KEY=change-me
REVERB_APP_SECRET=change-me
REVERB_HOST=reverb
REVERB_PORT=8080
REVERB_SCHEME=http

# Browser side: the dashboard connects through Nginx on port 8081
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST=localhost
VITE_REVERB_PORT=8081
VITE_REVERB_SCHEME=http
```

> The server-side `REVERB_*` values point at the `reverb` container, while the browser-side `VITE_REVERB_*` values go through Nginx on port 8081. That keeps the dashboard on a single origin (useful behind a reverse proxy or tunnel). The two must differ, because `localhost` inside the PHP container is the container itself. `VITE_*` values are baked in at build time, so rebuild the frontend after changing them.

## Sending a test webhook

Use the helper script with the source ID shown on the source page:

```bash
# New event (unique idempotency key each run)
bash scripts/send-webhook.sh <source-uuid> <secret>

# Same key twice: the second request returns "duplicate"
bash scripts/send-webhook.sh <source-uuid> <secret> evt_123
bash scripts/send-webhook.sh <source-uuid> <secret> evt_123

# Wrong secret: 401
bash scripts/send-webhook.sh <source-uuid> wrong
```

Usage: `bash scripts/send-webhook.sh <source-uuid> [secret] [idempotency-key] [base-url]`. For a source without a secret, the source page shows a ready-made `curl` command.

Or sign a request by hand:

```bash
SOURCE_ID="<source-uuid>"
SECRET="<your-signing-secret>"
BODY='{"type":"invoice.paid","id":"evt_123"}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | sed 's/^.* //')

curl -i -X POST "http://localhost:8081/api/v1/ingest/$SOURCE_ID" \
  -H "Content-Type: application/json" \
  -H "X-Hub-Signature-256: sha256=$SIG" \
  -H "Idempotency-Key: evt_123" \
  -d "$BODY"
```

| Response | Meaning |
| --- | --- |
| `202` | Accepted and queued for delivery |
| `200` | Duplicate: this idempotency key was already received |
| `401` | Missing or invalid signature |
| `404` | Unknown or paused source |
| `413` | Body larger than 1 MB |
| `415` | Body is not valid UTF-8 |
| `422` | `Idempotency-Key` longer than 255 characters |
| `429` | Ingest rate limit exceeded |

## Search syntax

The search box on the events page accepts:

| Input | Matches |
| --- | --- |
| `type=invoice.paid` | one field; dots walk into nested objects (`data.object.id=cus_123`) |
| `type=invoice.paid currency=usd` | up to five fields, all of which must match |
| `amount=100` | the number `100` and the string `"100"`; `amount="100"` matches strings only |
| `name="John Smith"` | quotes keep spaces in a value; `true`, `false` and `null` also work |
| `{"data":{"status":"failed"}}` | a raw JSON fragment (containment) |
| `evt_123` | plain text: an idempotency key or event ID, exactly |

Field and JSON searches use PostgreSQL's `@>` containment operator, which the GIN index on `events.payload` accelerates. Searches stay inside the current workspace and combine with the source and status filters.

## Data model

| Table | Purpose |
| --- | --- |
| `workspaces`, `workspace_user`, `users` | Multi-tenant ownership and membership |
| `sources` | Ingestion endpoints (`/api/v1/ingest/{source_uuid}`), optional encrypted signing secret |
| `destinations` | Delivery targets with custom headers, per-minute rate limit, max retries (soft-deleted) |
| `events` | Immutable log: JSONB `headers` and `payload` (GIN-indexed), original `raw_body`, status |
| `delivery_attempts` | Audit trail: status code, truncated response body, latency, error |

Public identifiers are random UUIDs (sources, destinations) or ULIDs (events, attempts) to prevent enumeration.

## Delivery behaviour

- **Success:** any `2xx` response.
- **Retried:** network errors, timeouts, `5xx`, `408`, `429`. Backoff: 10s, 60s, 5m, 30m, 2h (plus jitter), up to the destination's `max_retries`.
- **Not retried:** other `4xx` responses and blocked destinations, which are marked `failed` immediately.
- **Rate limiting:** when a destination is over its per-minute limit, the job is released back to the queue rather than dropped.
- **Event status:** `pending` → `retrying` → `delivered` (every live destination succeeded) or `failed` (any destination failed permanently).
- **Replay:** a failed event can be replayed from its detail page. It goes only to destinations that never answered with a `2xx`, continues the attempt numbering, gets a fresh retry budget, and is claimed atomically so a double click cannot send it twice.
- **Recovery:** the `events:redispatch-pending` command, run every minute by the scheduler, re-queues events that were stored but never dispatched (for example if Redis was briefly down).
- **At-least-once:** an event can occasionally be delivered twice, so receivers should dedupe on the `X-Gateway-Event-Id` header.

## Design notes

- **The raw body is stored next to the JSONB payload.** JSONB normalizes key order and whitespace, so forwarding re-encoded JSON would break a receiver's own signature check. Deliveries forward the exact bytes received; JSONB is for searching.
- **Idempotency is checked twice.** Redis rejects most duplicates cheaply, and the PostgreSQL unique index guarantees correctness if Redis is flushed or a race slips through. If the insert fails, the Redis key is released so the sender's retry is not wrongly rejected.
- **The ingest hot path caches plain data, never Eloquent models.** Laravel's cache refuses to unserialize arbitrary classes, so a cached model comes back as an incomplete object. The cached entry holds only IDs and flags, and the signing secret stays encrypted inside it. Saving or deleting a source or destination clears the entry immediately.
- **Broadcasts carry metadata only.** Reverb limits message size and payloads can hold sensitive data, so the dashboard fetches full payloads on demand.
- **Destinations are soft-deleted.** The delivery history that points at them is part of the audit trail, so it survives. Queued jobs for a deleted destination are dropped quietly, and deleted destinations never count towards an event's status.
- **Secrets are write-only.** Signing secrets and custom header values are encrypted or kept server-side and never sent to the browser; edit forms show only header names, and a blank value keeps the stored one.
- **Not-yours means not-found.** Workspaces, sources, destinations and events outside the user's memberships return `404`, not `403`.
- **Source and destination IDs are fully random v4 UUIDs,** because the source ID is the secret part of the ingest URL.

## Security notes

- Signatures are verified against the raw request body with `hash_equals`.
- `Authorization` and `Cookie` headers are never stored.
- Destination URLs are validated when saved and checked against private, loopback and link-local ranges before every request; redirects are not followed (SSRF protection).
- Custom headers cannot override headers the HTTP layer or the gateway controls, and values containing line breaks are rejected.
- Signing secrets are encrypted at rest using Laravel's `encrypted` cast.
- Private WebSocket channels are authorized against workspace membership.
- Postgres and Redis ports are bound to `127.0.0.1` in the default Compose file.
- Registration is open in this build. Before a public deployment, restrict it or make it invite-only, and set `APP_DEBUG=false`.

## Testing

Tests run against PostgreSQL, not SQLite, because the schema uses JSONB and GIN indexes.

```bash
docker compose exec postgres psql -U eventgate -d postgres -c "create database eventgate_test;"
docker compose exec app php artisan test
```

The suite has 130 tests (593 assertions) and covers ingestion (signatures, idempotency, validation, header hygiene, the serializing-cache regression), delivery (retries, backoff, SSRF blocking, multi-destination status rules, replay numbering), the dashboard (workspace isolation, filters, payload search, replay, live-broadcast payloads) and source and destination management (validation, secrecy, soft deletes, cache invalidation), plus the starter kit's authentication tests. GitHub Actions runs everything on every push and pull request against real Postgres 16 and Redis 7 services, after building the frontend.

## Project structure

```
app/
  Http/Controllers/
    Api/IngestController.php        # verify, dedupe, store, fan out
    EventController.php             # list, detail, search, replay
    SourceController.php            # source management
    DestinationController.php       # destination management
  Jobs/DeliverWebhookJob.php        # delivery, retries, rate limiting
  Support/
    SsrfGuard.php                   # blocks private/reserved destinations
    PayloadSearch.php               # search box syntax -> jsonb containment
    CurrentWorkspace.php            # remembers the workspace you last opened
  Console/Commands/RedispatchPendingEvents.php
  Models/                           # Workspace, Source, Destination, Event, DeliveryAttempt
  Events/                           # EventReceived, EventStatusChanged (broadcasts)
database/migrations/                # schema, GIN and partial indexes
resources/js/
  pages/events, pages/sources       # Inertia pages
  hooks/use-realtime.ts             # Reverb channel subscription
  echo.ts                           # Echo setup and channel authorization
routes/channels.php                 # workspace channel authorization
tests/Feature/                      # ingest, delivery, inspector, search, replay, sources, ...
scripts/send-webhook.sh             # signed test webhook sender
docker/nginx/default.conf           # Nginx, including the Reverb proxy
```

## Roadmap

- [x] Docker Compose environment (Nginx, PHP-FPM, Postgres, Redis, Horizon, Reverb, scheduler)
- [x] Database schema and models
- [x] Ingest endpoint with HMAC verification and idempotency
- [x] Delivery job with retries, backoff and rate limiting
- [x] SSRF guard for destination URLs
- [x] Sweeper for events that were stored but never queued, run on a schedule
- [x] Feature tests and CI workflow
- [x] Authentication and workspace scoping
- [x] Event inspector (list, detail, delivery timeline)
- [x] Live feed over Reverb
- [x] JSONB payload search
- [x] Manual replay of failed events
- [x] Source and destination management UI
- [x] Load test results (k6) documented below
- [ ] Monthly partitioning of `events`
- [ ] Workspace management: create, rename, invite members, and roles with permissions
- [ ] Invite-only registration for public deployments
- [ ] Hot-reload development server inside Docker
- [ ] Retention policy for old events and attempts

## Performance

Benchmarks were run with [k6](https://k6.io/) against a single-host Docker Compose deployment (`nginx`, `app` PHP-FPM, `horizon`, `reverb`, `scheduler`, `postgres` 16, `redis` 7). Because the test host uses a 2-core / 4-thread laptop-class CPU, these numbers reflect a constrained single-node baseline rather than a production ceiling.

## Test Environment

- **OS:** Ubuntu 26.04.1 LTS
- **CPU:** Intel(R) Core(TM) i5-5300U @ 2.30GHz (2 physical cores / 4 logical cores)
- **RAM:** 7.1 GiB
- **Stack:** Docker Compose (Nginx, PHP-FPM, Horizon, Reverb, Scheduler, PostgreSQL 16, Redis 7)

## Ingest-Only Benchmarks

Ingest-only runs target `POST /api/v1/ingest/{source_uuid}` (returning `202 Accepted` after signature check, Redis idempotency check, PostgreSQL write, and job dispatch).

| Target RPS | Duration | `http_reqs` (Total / Rate) | `http_req_duration` (avg / med / p90 / p95 / p99) | `dropped_iterations` | `http_req_failed` |
| --- | --- | --- | --- | --- | --- |
| 50 RPS | 20s | 1,610 (`34.52/s`) | avg=`1.69s` med=`1.29s` p(90)=`3.74s` p(95)=`3.93s` p(99)=`4.23s` | 115 (`2.47/s`) | `0.00%` |
| 100 RPS | 60s | 4,330 (`47.40/s`) | avg=`6.22s` med=`7.68s` p(90)=`8.41s` p(95)=`8.48s` p(99)=`8.65s` | 3,020 (`33.06/s`) | `0.00%` |
| 200 RPS | 60s | 4,404 (`48.02/s`) | avg=`6.93s` med=`7.95s` p(90)=`8.62s` p(95)=`8.97s` p(99)=`9.24s` | 10,195 (`111.16/s`) | `0.00%` |
| 400 RPS | 120s | 7,327 (`47.97/s`) | avg=`7.70s` med=`8.07s` p(90)=`9.18s` p(95)=`9.40s` p(99)=`9.99s` | 45,772 (`299.67/s`) | `0.00%` |

<details>
<summary>Raw k6 output (ingest-only runs)</summary>

**50 RPS (20s)**
```text
http_req_duration..............: avg=1.69s min=31.55ms med=1.29s max=4.42s p(90)=3.74s p(95)=3.93s p(99)=4.23s
http_req_failed................: 0.00%  0 out of 1610
http_reqs......................: 1610   34.51518/s
dropped_iterations.............: 115    2.46537/s
```

**100 RPS (60s)**
```text
http_req_duration..............: avg=6.22s min=30.42ms med=7.68s max=8.87s p(90)=8.41s p(95)=8.48s p(99)=8.65s
http_req_failed................: 0.00%  0 out of 4330
http_reqs......................: 4330   47.40143/s
dropped_iterations.............: 3020   33.060582/s
```

**200 RPS (60s)**
```text
http_req_duration..............: avg=6.93s min=30.69ms med=7.95s max=9.41s p(90)=8.62s p(95)=8.97s p(99)=9.24s
http_req_failed................: 0.00%  0 out of 4404
http_reqs......................: 4404   48.020345/s
dropped_iterations.............: 10195  111.164264/s
```

**400 RPS (120s)**
```text
http_req_duration..............: avg=7.7s min=31.21ms med=8.07s max=10.28s p(90)=9.18s p(95)=9.4s p(99)=9.99s
http_req_failed................: 0.00%  0 out of 7327
http_reqs......................: 7327   47.970652/s
dropped_iterations.............: 45772  299.674176/s
```

</details>

## End-to-End Delivery & Queue Drain (100 RPS target, 30s)

Measures simultaneous ingest and outbound webhook delivery via Horizon workers until all queued events finish draining (`drain.sh`).

```text
http_req_duration..............: avg=9.35s min=32.3ms med=12.64s max=14.54s p(90)=13.96s p(95)=14.14s p(99)=14.33s
http_req_failed................: 0.00%  0 out of 1912
http_reqs......................: 1912   28.725505/s
dropped_iterations.............: 2437   36.613/s
```

```text
Waiting for the queue to drain (Ctrl+C to stop)...
10:02:18  waiting: 0 of 1912

Summary (all load-test events):
 events | delivered | failed | seconds_first_in_to_last_delivered | end_to_end_events_per_second 
---------------------------------------------------------------------------------------------
   1912 |      1912 |      0 |                               70.0 |                         27.3
```


## License
 
MIT
