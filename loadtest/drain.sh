#!/usr/bin/env bash
# After a load test against the "With delivery" source: wait until every load-test event of that
# source has been delivered (or has failed), then print how long the whole pipeline took.
#
# Usage: bash loadtest/drain.sh [source-id]
#   With a source ID, only that source's load-test events are counted. Use it: events of the
#   "Ingest only" source never get delivered, so without it the wait would never finish.
set -euo pipefail
cd "$(dirname "$0")/.."

SOURCE_FILTER=""
if [ -n "${1:-}" ]; then
  [[ "$1" =~ ^[0-9a-fA-F-]{36}$ ]] || { echo "That does not look like a source ID: $1" >&2; exit 1; }
  SOURCE_FILTER="and e.source_id = '$1'"
fi

DB_USER="${DB_USERNAME:-eventgate}"
DB_NAME="${DB_DATABASE:-eventgate}"

sql() {
  docker compose exec -T postgres psql -U "$DB_USER" -d "$DB_NAME" -At -F ' ' -c "$1"
}

echo "Waiting for the queue to drain (Ctrl+C to stop)..."

while true; do
  read -r waiting total < <(sql "select count(*) filter (where e.status in ('pending','retrying')), count(*) from events e where e.payload->>'type' = 'load.test' $SOURCE_FILTER;")
  echo "$(date +%T)  waiting: $waiting of $total"
  [ "$waiting" -eq 0 ] && break
  sleep 2
done

echo
echo "Summary:"
docker compose exec -T postgres psql -U "$DB_USER" -d "$DB_NAME" -c "
select
  count(distinct e.id)                                         as events,
  count(distinct e.id) filter (where e.status = 'delivered')   as delivered,
  count(distinct e.id) filter (where e.status = 'failed')      as failed,
  round(extract(epoch from (max(a.attempted_at) - min(e.received_at)))::numeric, 1) as seconds_first_in_to_last_delivered,
  round((count(distinct e.id) / nullif(extract(epoch from (max(a.attempted_at) - min(e.received_at))), 0))::numeric, 1) as end_to_end_events_per_second,
  count(a.id) - count(distinct e.id)                           as extra_attempts
from events e
left join delivery_attempts a on a.event_id = e.id
where e.payload->>'type' = 'load.test' $SOURCE_FILTER;"