# EventGate: High-Throughput Webhook & Event Gateway
 
 [![tests](https://github.com/manishtwayana/EventGate/actions/workflows/tests.yml/badge.svg)](https://github.com/manishtwayana/EventGate/actions/workflows/tests.yml)

EventGate receives webhooks from third-party services, verifies and stores them, then reliably fans them out to your own servers with retries, rate limiting and a full audit trail. A real-time dashboard lets you inspect every event as it arrives.
 
> **Status:** early development. The infrastructure is in place; features below are tracked in the [Roadmap](#roadmap).
 
## Features
 
**Working today**
 
- **Fast ingestion:** `POST /api/v1/ingest/{source_uuid}` verifies the signature, stores the event and returns `202` without doing any outbound work in the request. Unguessable UUID URLs prevent endpoint enumeration.
- **Signature verification:** optional HMAC-SHA256 per source (configurable header, constant-time comparison, computed over the raw body).
- **Idempotency:** a fast Redis check (`SET NX`) rejects duplicates cheaply; a partial unique index on `(source_id, idempotency_key)` in PostgreSQL is the source of truth.
- **Fan-out:** one source can deliver to many destinations, each with its own custom headers, rate limit and retry budget.
- **Reliable delivery:** exponential backoff with jitter; retries on timeouts, `5xx`, `408` and `429`; every attempt is recorded. Events that exhaust their retries or hit a permanent error become `failed`, which acts as the dead-letter list.
- **Searchable payloads:** JSONB storage with a GIN index (`jsonb_path_ops`) for fast containment queries.
- **SSRF protection:** destination URLs that resolve to private or reserved addresses are blocked, and redirects are not followed.
- **Queue visibility:** Laravel Horizon for monitoring and worker auto-scaling.
 
**Planned**
 
- Real-time event inspector (Inertia + React) with a live feed over Laravel Reverb
- Workspace-scoped authentication, payload search and one-click replay of failed events
 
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
    OK -.-> W
    F -.-> W
    W -->|WebSocket| UI[Inertia + React dashboard]
```
 
Dotted lines (broadcasts and the dashboard) are wired on the backend; the dashboard itself is still to be built.
 
## Tech stack
 
| Layer | Technology |
| --- | --- |
| Backend | PHP 8.3+, Laravel 13 |
| Frontend | Inertia.js, React, Tailwind CSS (planned) |
| Database | PostgreSQL 16 (JSONB, GIN) |
| Queue / cache | Redis 7, Laravel Horizon |
| Real-time | Laravel Reverb (WebSockets) |
| Infrastructure | Docker Compose (Nginx, PHP-FPM, Postgres, Redis, Horizon, Reverb, Vite) |
| Testing / CI | PHPUnit feature tests, GitHub Actions |
 
## Quick start
 
Requirements: Docker and Docker Compose.
 
```bash
git clone https://github.com/manishtwayana/EventGate.git && cd EventGate
cp .env.example .env
 
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
```
 
Create a demo workspace, source and destination (demo values only, never use these in production):
 
```bash
docker compose exec app php artisan db:seed --class=DemoSeeder
```
 
It prints the source ID and ingest URL. The demo source signs with the secret `topsecret` and delivers to `https://httpbin.org/post`.
 
> All `artisan` and `composer` commands run inside the `app` container. PHP is not needed on the host.
 
Open **http://localhost:8081**. The dashboard is not implemented yet; the root page currently serves Laravel’s welcome page.
 
### Services and ports
 
| Service | Purpose | Port |
| --- | --- | --- |
| `nginx` | Web entry point; also proxies WebSockets at `/app` and `/apps` | 8081 |
| `app` | PHP-FPM | internal 9000 |
| `horizon` | Queue workers; dashboard at `/horizon` | none |
| `reverb` | WebSocket server, reached through Nginx | internal 8080 |
| `node` | Vite dev server | 5173 |
| `postgres` | PostgreSQL 16 | 5432 (localhost only) |
| `redis` | Queues, cache, rate limiter, idempotency | 6379 (localhost only) |
 
Horizon processes three queues: `default`, `deliveries` (outbound webhooks) and `broadcasts` (live-UI events), so slow customer endpoints never delay dashboard updates.
 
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
 
> The server-side `REVERB_*` values point at the `reverb` container, while the browser-side `VITE_REVERB_*` values go through Nginx on port 8081. That keeps the dashboard on a single origin (useful behind a reverse proxy or tunnel). The two must differ, because `localhost` inside the PHP container is the container itself.
 
## Sending a test webhook
 
Use the helper script with the source ID printed by the seeder:
 
```bash
# New event (unique idempotency key each run)
bash scripts/send-webhook.sh <source-uuid>
 
# Same key twice: the second request returns "duplicate"
bash scripts/send-webhook.sh <source-uuid> topsecret evt_123
bash scripts/send-webhook.sh <source-uuid> topsecret evt_123
 
# Wrong secret: 401
bash scripts/send-webhook.sh <source-uuid> wrong
```
 
Usage: `bash scripts/send-webhook.sh <source-uuid> [secret] [idempotency-key] [base-url]`.
 
Or with plain curl:
 
```bash
SOURCE_ID="<source-uuid>"
SECRET="topsecret"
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
| `404` | Unknown or inactive source |
| `413` | Body larger than 1 MB |
| `415` | Body is not valid UTF-8 |
| `422` | `Idempotency-Key` longer than 255 characters |
| `429` | Ingest rate limit exceeded |
 
## Data model
 
| Table | Purpose |
| --- | --- |
| `workspaces`, `workspace_user`, `users` | Multi-tenant ownership and membership |
| `sources` | Ingestion endpoints (`/api/v1/ingest/{source_uuid}`), optional encrypted signing secret |
| `destinations` | Delivery targets with custom headers, per-minute rate limit, max retries |
| `events` | Immutable log: JSONB `headers` and `payload` (GIN-indexed), original `raw_body`, status |
| `delivery_attempts` | Audit trail: status code, truncated response body, latency, error |
 
Public identifiers are random UUIDs (sources, destinations) or ULIDs (events, attempts) to prevent enumeration.
 
### Delivery behaviour
 
- **Success:** any `2xx` response.
- **Retried:** network errors, timeouts, `5xx`, `408`, `429`. Backoff: 10s, 60s, 5m, 30m, 2h (plus jitter), up to the destination's `max_retries`.
- **Not retried:** other `4xx` responses and blocked destinations, which are marked `failed` immediately.
- **Rate limiting:** when a destination is over its per-minute limit, the job is released back to the queue rather than dropped.
- **Event status:** `pending` → `retrying` → `delivered` (every destination succeeded) or `failed` (any destination failed permanently).
- **Dead-letter list:** `failed` events keep every attempt and can be replayed. This is a status, not a separate queue, so it stays searchable.
- **Recovery:** the `events:redispatch-pending` command re-queues events that were stored but never dispatched, for example if Redis was briefly down.
- **At-least-once:** an event can occasionally be delivered twice, so receivers should dedupe on the `X-Gateway-Event-Id` header.
 
## Design notes
 
- **The raw body is stored next to the JSONB payload.** JSONB normalizes key order and whitespace, so forwarding re-encoded JSON would break a receiver's own signature check. Deliveries forward the exact bytes received; JSONB is for searching.
- **Idempotency is checked twice.** Redis rejects most duplicates cheaply, and the PostgreSQL unique index guarantees correctness if Redis is flushed or a race slips through. If the insert fails, the Redis key is released so the sender's retry is not wrongly rejected.
- **Broadcasts carry metadata only.** Reverb limits message size (about 10 KB) and webhook bodies can reach 1 MB, so the dashboard fetches full payloads on demand.
- **Source and destination IDs are fully random v4 UUIDs,** because the source ID is the secret part of the ingest URL.
 
## Security notes
 
- Signatures are verified against the raw request body with `hash_equals`.
- `Authorization` and `Cookie` headers are never stored.
- Destination URLs are checked against private, loopback and link-local ranges before every request, and redirects are not followed (SSRF protection).
- Signing secrets are encrypted at rest using Laravel's `encrypted` cast.
- Postgres and Redis ports are bound to `127.0.0.1` in the default Compose file.

## Testing
 
Tests run against PostgreSQL, not SQLite, because the schema uses JSONB and GIN indexes.
 
```bash
docker compose exec postgres psql -U eventgate -d postgres -c "create database eventgate_test;"
docker compose exec app php artisan test
```
 
The suite has 24 feature tests: ingestion (signatures, idempotency, validation, header hygiene) and delivery (retries, backoff, SSRF blocking, multi-destination status rules). GitHub Actions runs it on every push and pull request against real Postgres 16 and Redis 7 services.
 
## Project structure
 
```
app/
  Http/Controllers/Api/IngestController.php   # verify, dedupe, store, fan out
  Jobs/DeliverWebhookJob.php                  # delivery, retries, rate limiting
  Support/SsrfGuard.php                       # blocks private/reserved destinations
  Console/Commands/RedispatchPendingEvents.php
  Models/                                     # Workspace, Source, Destination, Event, DeliveryAttempt
  Events/                                     # EventReceived, EventStatusChanged (broadcasts)
database/migrations/                          # schema, GIN and partial indexes
tests/Feature/                                # IngestTest, DeliveryTest
scripts/send-webhook.sh                       # signed test webhook sender
docker/nginx/default.conf                     # Nginx, including the Reverb proxy
```
 
## Roadmap
 
- [x] Docker Compose environment (Nginx, PHP-FPM, Postgres, Redis, Horizon, Reverb)
- [x] Database schema and models
- [x] Ingest endpoint with HMAC verification and idempotency
- [x] Delivery job with retries, backoff and rate limiting
- [x] SSRF guard for destination URLs
- [x] Sweeper command for events that were stored but never queued
- [x] Feature tests and CI workflow
- [ ] Run the sweeper on a schedule (scheduler service)
- [ ] Authentication and workspace scoping
- [ ] Event inspector (Inertia + React): list, detail, delivery timeline
- [ ] Live feed over Reverb
- [ ] JSONB payload search
- [ ] Manual replay of failed events
- [ ] Source and destination management UI
- [ ] Load test results (k6) documented below
- [ ] Monthly partitioning of `events`
 
## Performance
 
Load-test results will be added here once the ingest path is complete (target tool: k6).
 
## License
A license file has not been added yet. Add the project license before distributing or reusing this code.
 