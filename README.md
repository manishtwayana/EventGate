# EventGate: High-Throughput Webhook & Event Gateway
 
EventGate receives webhooks from third-party services, verifies and stores them, then reliably fans them out to your own servers with retries, rate limiting and a full audit trail. A real-time dashboard lets you inspect every event as it arrives.
 
> **Status:** early development. The infrastructure is in place; features below are tracked in the [Roadmap](#roadmap).
 
## Features
 
- **Fast ingestion:** `POST /api/v1/ingest/{source_uuid}` verifies the signature, stores the event and returns `202` without doing any outbound work in the request. Unguessable UUID URLs prevent endpoint enumeration.
- **Signature verification:** optional HMAC-SHA256 per source (configurable header, constant-time comparison, computed over the raw body).
- **Idempotency:** a fast Redis check (`SET NX`) rejects duplicates cheaply; a partial unique index on `(source_id, idempotency_key)` in PostgreSQL is the source of truth.
- **Fan-out:** one source can deliver to many destinations, each with its own custom headers, rate limit and retry budget.
- **Reliable delivery:** exponential backoff with jitter; retries on timeouts, `5xx`, `408` and `429`; every attempt is recorded. Events that exhaust their retries (or hit a permanent error) become `failed`, which acts as the dead-letter list and can be replayed from the dashboard.
- **Searchable payloads:** JSONB storage with a GIN index (`jsonb_path_ops`) for fast containment queries.
- **Live inspector:** Laravel Reverb streams incoming events and status changes to the dashboard.
- **Queue visibility:** Laravel Horizon for monitoring and worker auto-scaling.
- **Multi-tenant:** workspaces group sources by project or environment.
 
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
 
## Tech stack
 
| Layer | Technology |
| --- | --- |
| Backend | PHP 8.3+, Laravel 13 |
| Frontend | Inertia.js, React, Tailwind CSS |
| Database | PostgreSQL 16 (JSONB, GIN) |
| Queue / cache | Redis 7, Laravel Horizon |
| Real-time | Laravel Reverb (WebSockets) |
| Infrastructure | Docker Compose (Nginx, PHP-FPM, Postgres, Redis, Horizon, Reverb, Vite) |
 
## Quick start
 
Requirements: Docker and Docker Compose.
 
```bash
git clone <your-repo-url> eventgate && cd eventgate
cp .env.example .env
 
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
```
 
Open **http://localhost:8081**.
 
### Services and ports
 
| Service | Purpose | Port |
| --- | --- | --- |
| `nginx` | Web entry point (also proxies WebSockets at `/app`) | 8081 |
| `app` | PHP-FPM | internal 9000 |
| `horizon` | Queue workers and dashboard at `/horizon` | none |
| `reverb` | WebSocket server | 8080 (localhost only) |
| `node` | Vite dev server | 5173 |
| `postgres` | PostgreSQL 16 | 5432 (localhost only) |
| `redis` | Queues, cache, rate limiter | 6379 (localhost only) |
 
### Required `.env` values
 
```dotenv
APP_URL=http://localhost:8081
 
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=eventgate
DB_USERNAME=eventgate
DB_PASSWORD=change-me
 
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
 
```bash
SECRET="your-source-signing-secret"
BODY='{"type":"invoice.paid","id":"evt_123"}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | sed 's/^.* //')
 
curl -X POST http://localhost:8081/api/v1/ingest/<source-uuid> \
  -H "Content-Type: application/json" \
  -H "X-Hub-Signature-256: sha256=$SIG" \
  -H "Idempotency-Key: evt_123" \
  -d "$BODY"
```
 
Responses: `202` accepted, `200` duplicate (idempotency key already seen), `401` bad signature, `404` unknown or inactive source, `413` body too large.
 
## Data model
 
| Table | Purpose |
| --- | --- |
| `workspaces`, `users` | Multi-tenant ownership |
| `sources` | Ingestion endpoints (`/api/v1/ingest/{source_uuid}`), optional encrypted signing secret |
| `destinations` | Delivery targets with custom headers, per-minute rate limit, max retries |
| `events` | Immutable log: JSONB `headers` and `payload` (GIN-indexed), original `raw_body`, status |
| `delivery_attempts` | Audit trail: status code, truncated response body, latency, error |
 
Public identifiers are UUIDs (sources, destinations) or ULIDs (events, attempts) to prevent enumeration. The original `raw_body` is kept alongside the JSONB payload so deliveries forward the exact bytes that were received, which keeps downstream signature checks valid.
 
## Delivery behaviour
 
- **Success:** any `2xx` response.
- **Retried:** network errors, timeouts, `5xx`, `408`, `429`. Backoff: 10s, 60s, 5m, 30m, 2h (plus jitter), up to the destination's `max_retries`.
- **Not retried:** other `4xx` responses, which are marked `failed`.
- **Rate limiting:** when a destination is over its per-minute limit, the job is released back to the queue rather than dropped.
- **Event status:** `pending` → `retrying` → `delivered` (all destinations succeeded) or `failed`.
- **Dead-letter list:** `failed` events (retries exhausted or a permanent `4xx`) appear in the dashboard with every attempt and can be replayed manually. This is a status, not a separate queue, so it stays searchable.
- **Recovery:** a scheduled command (`events:redispatch-pending`) re-queues events that were stored but never dispatched, for example if Redis was briefly down. Delivery is at-least-once, so receivers should dedupe on the `X-Gateway-Event-Id` header.
 
## Security notes
 
- Signatures are verified against the raw request body with `hash_equals`.
- `Authorization` and `Cookie` headers are never stored.
- Destination URLs are checked against private, loopback and link-local ranges before every request (SSRF protection).
- Signing secrets are encrypted at rest using Laravel's `encrypted` cast.
- Postgres and Redis ports are bound to `127.0.0.1` in the default Compose file.
 
## Roadmap
 
- [x] Docker Compose environment (Nginx, PHP-FPM, Postgres, Redis, Horizon)
- [ ] Reverb service and Vite dev container wired up
- [ ] Database migrations and models
- [ ] Ingest endpoint with HMAC verification and idempotency
- [ ] Delivery job with retries, backoff and rate limiting
- [ ] Scheduled sweeper for events that were stored but never queued
- [ ] SSRF guard for destination URLs
- [ ] Workspace scoping and authentication
- [ ] Real-time event inspector (Inertia + React)
- [ ] JSONB payload search
- [ ] Manual event replay
- [ ] Load test results (k6) documented below
- [ ] Monthly partitioning of `events`
 
## Performance
 
Load-test results will be added here once the ingest path is complete (target tool: k6).
 
## License
 
MIT
 